<?php
// Verschlüsselte Ablage der Exportdateien nach der Kündigung (lib/ExportAblage.php)

/** Stream, der nach dem ersten MiB beim Lesen abbricht (für den gescheiterten ablegen-Lauf). */
if (!class_exists('KbsBruchStream')) {
    final class KbsBruchStream
    {
        public $context;
        private int $gelesen = 0;

        public function stream_open(string $pfad, string $modus, int $optionen, ?string &$geoeffnet): bool
        {
            return true;
        }

        public function stream_read(int $anzahl): string
        {
            if ($this->gelesen >= 2 * 1048576) {
                throw new RuntimeException('Lesefehler im Test');
            }
            $this->gelesen += $anzahl;
            return str_repeat('x', $anzahl);
        }

        public function stream_eof(): bool
        {
            return false;
        }
    }
}

$mib = 1048576;
$kopf = 38;              // Kennung (6) + Salz (32)
$satz = $mib + 16;       // Block + GCM-Prüfwert
$arbeit = sys_get_temp_dir() . '/kbs-ablage-quelle-' . getmypid();
@mkdir($arbeit);
$quelle = "$arbeit/klar.zip";
$ablage = ExportAblage::basis();

/** Liste aller Dateien im Ablageordner. */
$bestand = static fn(): array => glob($ablage . '/*') ?: [];
/** Gibt eine Ablagedatei aus. @return array{0:string,1:?Throwable,2:int} Ausgegebenes, Fehler, größter Block */
$ausgabe = static function (string $datei): array {
    $aus = '';
    $groesster = 0;
    try {
        ExportAblage::ausgeben($datei, static function (string $block) use (&$aus, &$groesster): void {
            $aus .= $block;
            $groesster = max($groesster, strlen($block));
        });
    } catch (Throwable $e) {
        return [$aus, $e, $groesster];
    }
    return [$aus, null, $groesster];
};
$wirft = static function (callable $f): bool {
    try {
        $f();
    } catch (RuntimeException) {
        return true;
    }
    return false;
};

pruefe($ablage !== KBS_WURZEL . '/daten/kuendigungen', 'Ablage: Tests nutzen einen eigenen Ordner');
ExportAblage::setzeBasis(null);
pruefe(ExportAblage::basis() === KBS_WURZEL . '/daten/kuendigungen', 'Ablage: Standardordner ist daten/kuendigungen');
ExportAblage::setzeBasis($ablage . '/');
pruefe(ExportAblage::basis() === $ablage, 'Ablage: Basisordner umstellbar');

// Hin und zurück mit 3,5 MiB
$klar = random_bytes(3 * $mib + intdiv($mib, 2));
file_put_contents($quelle, $klar);
$a = ExportAblage::ablegen($quelle);
$pfad = "$ablage/{$a['datei']}";
pruefe(preg_match('/^[a-f0-9]{32}\.bin$/D', $a['datei']) === 1 && is_file($pfad), 'Ablegen: zufälliger Dateiname, Datei vorhanden');
pruefe($a['sha256'] === hash('sha256', $klar), 'Ablegen: SHA-256 des Klartexts');
pruefe(file_get_contents($quelle) === $klar, 'Ablegen: Quelldatei bleibt unverändert');
$roh = (string)file_get_contents($pfad);
pruefe(strlen($roh) === $kopf + strlen($klar) + 4 * 16, 'Ablegen: Kopf und vier Blöcke mit Prüfwert');
$stueckFrei = true;
foreach ([0, $mib - 32, $mib, 2 * $mib + 1000, strlen($klar) - 64] as $ab) {
    $stueckFrei = $stueckFrei && !str_contains($roh, substr($klar, $ab, 64));
}
pruefe($stueckFrei, 'Ablegen: Datei enthält den Klartext nicht');
[$aus, $fehler, $groesster] = $ausgabe($a['datei']);
pruefe($fehler === null && $aus === $klar, 'Ausgeben: Inhalt identisch');
pruefe($groesster <= $mib, 'Ausgeben: höchstens 1 MiB je Aufruf');
pruefe(ExportAblage::pruefen($a['datei'], $a['sha256']), 'Prüfen: unveränderte Datei');
pruefe(!ExportAblage::pruefen($a['datei'], hash('sha256', 'anders')), 'Prüfen: falsche Prüfsumme');

$b = ExportAblage::ablegen($quelle);
$rohB = (string)file_get_contents("$ablage/{$b['datei']}");
pruefe($b['datei'] !== $a['datei'] && substr($rohB, 6, 32) !== substr($roh, 6, 32) && substr($rohB, $kopf, 64) !== substr($roh, $kopf, 64),
    'Ablegen: je Datei neuer Name, neues Salz, anderer Geheimtext');

// Veränderungen: $erwartet ist der Klartext, der vor dem Fehler höchstens ausgegeben worden sein darf
$veraendert = static function (string $neu, int $erwartet, string $text) use ($pfad, $a, $ausgabe, $klar): void {
    file_put_contents($pfad, $neu);
    [$aus, $fehler] = $ausgabe($a['datei']);
    pruefe($fehler instanceof RuntimeException, "$text: Fehler beim Ausgeben");
    pruefe($aus === substr($klar, 0, $erwartet), "$text: nur geprüfte Blöcke ausgegeben ($erwartet Bytes)");
    pruefe(!ExportAblage::pruefen($a['datei'], $a['sha256']), "$text: Prüfen meldet false");
};
$kippen = static function (string $s, int $stelle): string {
    $s[$stelle] = chr(ord($s[$stelle]) ^ 1);
    return $s;
};
$block = static fn(int $i): string => substr($roh, $kopf + $i * $satz, $satz);
$anfang = substr($roh, 0, $kopf);

$veraendert($kippen($roh, $kopf + 10), 0, 'Gekipptes Byte im ersten Block');
$veraendert($kippen($roh, $kopf + 2 * $satz + 10), 2 * $mib, 'Gekipptes Byte im dritten Block');
$veraendert($kippen($roh, strlen($roh) - 1), 0, 'Gekippter Prüfwert des letzten Blocks');
$veraendert($kippen($roh, 20), 0, 'Gekipptes Byte im Salz');
$veraendert($kippen($roh, 0), 0, 'Falsche Kennung');
$veraendert(substr($roh, 0, $kopf + 3 * $satz), 0, 'Letzter Block fehlt');
$veraendert(substr($roh, 0, -1), 0, 'Letztes Byte fehlt');
$veraendert(substr($roh, 0, $kopf + $satz + 5), 0, 'Mitten im Block abgeschnitten');
$veraendert($anfang, 0, 'Nur der Kopf');
$veraendert('', 0, 'Leere Ablagedatei');
$veraendert($roh . 'x', 0, 'Angehängtes Byte');
$veraendert($roh . $block(3), 0, 'Letzter Block doppelt');
$veraendert($anfang . $block(1) . $block(0) . $block(2) . $block(3), 0, 'Vertauschte Blöcke');
$veraendert($anfang . $block(0) . $block(2) . $block(1) . $block(3), $mib, 'Vertauschte Blöcke weiter hinten');
$veraendert($anfang . $block(0) . $block(1) . $block(3), 0, 'Block in der Mitte entfernt');
$veraendert(substr($rohB, 0, $kopf) . substr($roh, $kopf), 0, 'Kopf einer anderen Datei');
$veraendert(substr($roh, 0, $kopf + $satz) . substr($rohB, $kopf + $satz), 0, 'Blöcke ab dem zweiten aus anderer Datei');
file_put_contents($pfad, $roh);
pruefe(ExportAblage::pruefen($a['datei'], $a['sha256']), 'Prüfen: wiederhergestellte Datei');

// Fehler des Empfängers kommt unverändert an
$eigener = new LogicException('Empfänger weg');
$gefangen = null;
try {
    ExportAblage::ausgeben($a['datei'], static function () use ($eigener): void {
        throw $eigener;
    });
} catch (Throwable $e) {
    $gefangen = $e;
}
pruefe($gefangen === $eigener, 'Ausgeben: Fehler aus $schreiben wird durchgereicht');

// Randgrößen: leer, genau ein Block, ein Byte mehr, genau zwei Blöcke
foreach ([0, 1, $mib, $mib + 1, 2 * $mib] as $groesse) {
    $inhalt = $groesse > 0 ? random_bytes($groesse) : '';
    file_put_contents($quelle, $inhalt);
    $r = ExportAblage::ablegen($quelle);
    [$aus, $fehler] = $ausgabe($r['datei']);
    $bloecke = max(1, intdiv($groesse + $mib - 1, $mib));
    pruefe($fehler === null && $aus === $inhalt && filesize("$ablage/{$r['datei']}") === $kopf + $groesse + 16 * $bloecke
        && ExportAblage::pruefen($r['datei'], hash('sha256', $inhalt)), "Randgröße $groesse Bytes: hin und zurück");
    ExportAblage::entfernen($r['datei']);
}

// Nur Namen der eigenen Form
file_put_contents("$arbeit/fremd.bin", $roh);
$hex = str_repeat('a', 32);
$schlecht = ['../' . basename($arbeit) . '/fremd.bin', "../$hex.bin", "..\\$hex.bin", "$arbeit/fremd.bin", "x/{$a['datei']}", "./{$a['datei']}",
    "{$a['datei']}\n", "{$a['datei']}\0", strtoupper($hex) . '.bin', "$hex.tmp", 'klar.zip', '', '..'];
$alleAbgelehnt = true;
foreach ($schlecht as $name) {
    [$aus, $fehler] = $ausgabe($name);
    $alleAbgelehnt = $alleAbgelehnt && $fehler instanceof RuntimeException && str_contains($fehler->getMessage(), 'Dateiname') && $aus === ''
        && !ExportAblage::pruefen($name, $a['sha256']) && $wirft(static fn() => ExportAblage::entfernen($name));
}
pruefe($alleAbgelehnt, 'Dateiname: ../, Pfade und fremde Formen abgelehnt');
pruefe(is_file("$arbeit/fremd.bin") && is_file($pfad), 'Dateiname: nichts außerhalb gelöscht');

// Fehlende Datei
[$aus, $fehler] = $ausgabe("$hex.bin");
pruefe($fehler instanceof RuntimeException && $aus === '' && !ExportAblage::pruefen("$hex.bin", $a['sha256']), 'Fehlende Datei: Fehler bzw. false');

// Gescheitertes Ablegen hinterlässt nichts
$vorher = $bestand();
pruefe($wirft(static fn() => ExportAblage::ablegen("$arbeit/gibt-es-nicht.zip")) && $bestand() === $vorher, 'Ablegen: fehlende Quelle, keine Datei');
stream_wrapper_register('kbsbruch', KbsBruchStream::class);
pruefe($wirft(static fn() => ExportAblage::ablegen('kbsbruch://quelle')) && $bestand() === $vorher, 'Ablegen: Abbruch beim Lesen, keine Teildatei');
stream_wrapper_unregister('kbsbruch');

// Entfernen
ExportAblage::entfernen($b['datei']);
pruefe(!is_file("$ablage/{$b['datei']}"), 'Entfernen: Datei gelöscht');
pruefe(!$wirft(static fn() => ExportAblage::entfernen($b['datei'])) && !$wirft(static fn() => ExportAblage::entfernen(null)),
    'Entfernen: schon gelöscht und null ohne Fehler');
ExportAblage::entfernen($a['datei']);

// Konstanter Speicher: 20 MiB, blockweise geschrieben und gelesen
unset($klar, $roh, $rohB, $aus, $inhalt, $block, $anfang, $veraendert);
$f = fopen($quelle, 'wb');
$summe = hash_init('sha256');
for ($i = 0; $i < 20; $i++) {
    $stueck = random_bytes($mib);
    hash_update($summe, $stueck);
    fwrite($f, $stueck);
}
fclose($f);
unset($stueck);
$erwartet = hash_final($summe);
/** Zuwachs des Spitzenverbrauchs während $f (PHP < 8.2 kann die Spitze nicht zurücksetzen). */
$spitze = static function (callable $f): int {
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $vor = memory_get_usage();
    $f();
    return memory_get_peak_usage() - $vor;
};
$g = [];
$zuwachs = $spitze(static function () use (&$g, $quelle): void {
    $g = ExportAblage::ablegen($quelle);
});
pruefe($g['sha256'] === $erwartet && $zuwachs < 8 * $mib, 'Speicher: Ablegen von 20 MiB wächst um weniger als 8 MiB');
$summe = hash_init('sha256');
$zuwachs = $spitze(static function () use ($g, $summe): void {
    ExportAblage::ausgeben($g['datei'], static function (string $b) use ($summe): void {
        hash_update($summe, $b);
    });
});
pruefe(hash_final($summe) === $erwartet && $zuwachs < 8 * $mib, 'Speicher: Ausgeben von 20 MiB wächst um weniger als 8 MiB');
ExportAblage::entfernen($g['datei']);

pruefe($bestand() === [], 'Ablage: am Ende leer');
@unlink($quelle);
@unlink("$arbeit/fremd.bin");
@rmdir($arbeit);
