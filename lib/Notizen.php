<?php
declare(strict_types=1);

/** Die Notiz wurde inzwischen an anderer Stelle geändert; es wird nichts überschrieben. */
final class NotizKonflikt extends EingabeFehler
{
}

/**
 * Notizblock (Werkzeuge): private Notizen je Benutzer. JEDE Abfrage filtert nach Organisation UND Benutzer – auch
 * Administratoren sehen fremde Notizen nicht. Titel, Text, Schlagwörter, Dateinamen und Dateien sind mit dem
 * Datenschlüssel der Organisation verschlüsselt; gesucht wird deshalb in PHP über die eigenen Notizen.
 * Anhänge liegen unter daten/notiz-anhaenge/<Organisation>/. Gelöschtes bleibt 30 Tage im Papierkorb.
 */
final class Notizen
{
    public const MAX_NOTIZEN = 1000;
    public const MAX_TITEL = 200;
    public const MAX_TEXT = 50000;
    public const MAX_SCHLAGWOERTER = 10;
    public const MAX_SCHLAGWORT = 40;
    public const MAX_ANHAENGE = 10;
    public const MAX_BYTES = 5 * 1048576;
    public const PAPIERKORB_TAGE = 30;
    private const GIBT_ES_NICHT = 'Diese Notiz gibt es nicht (mehr).';
    private const KEIN_ANHANG = 'Diesen Anhang gibt es nicht (mehr).';
    private const IM_PAPIERKORB = 'Die Notiz liegt im Papierkorb. Stelle sie zuerst wieder her.';

    private static ?string $basis = null;

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId)
    {
    }

    /** Für Tests: ein anderes Verzeichnis (null = Standard daten/notiz-anhaenge). */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    private static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/notiz-anhaenge';
    }

    private static function pfad(int $orgId, string $datei): ?string
    {
        return preg_match('/^[a-f0-9]{32}\.bin$/D', $datei) ? self::basis() . "/$orgId/$datei" : null;
    }

    // ---------- Lesen ----------

    /**
     * Eigene Notizen, angeheftete zuerst, dann die zuletzt geänderten. Die Suche verlangt jedes Wort in Titel, Text
     * oder Schlagwörtern.
     * @return list<array{id:int, titel:string, text:string, schlagwoerter:list<string>, angeheftet:bool, verborgen:bool,
     *   erinnerung_am:?string, faellig:bool, geaendert_am:string, geloescht_am:?string}>
     */
    public function liste(string $suche = '', string $schlagwort = '', bool $papierkorb = false): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_notizen WHERE org_id = ? AND benutzer_id = ? AND geloescht_am IS ' . ($papierkorb ? 'NOT NULL' : 'NULL')
            . ($papierkorb ? ' ORDER BY geloescht_am DESC, id DESC' : ' ORDER BY angeheftet DESC, geaendert_am DESC, id DESC'));
        $stmt->execute([$this->orgId, $this->benutzerId]);
        $woerter = preg_split('/\s+/u', mb_strtolower(trim($suche)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $schlagwort = mb_strtolower(trim($schlagwort));
        $treffer = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $z) {
            $notiz = self::aufbereiten($z);
            if ($schlagwort !== '' && !in_array($schlagwort, array_map('mb_strtolower', $notiz['schlagwoerter']), true)) {
                continue;
            }
            $heuhaufen = mb_strtolower($notiz['titel'] . "\n" . $notiz['text'] . "\n" . implode("\n", $notiz['schlagwoerter']));
            foreach ($woerter as $wort) {
                if (!str_contains($heuhaufen, $wort)) {
                    continue 2;
                }
            }
            $treffer[] = $notiz;
        }
        return $treffer;
    }

    /** Eine eigene Notiz samt Version und Anhängen. @throws EingabeFehler */
    public function laden(int $id): array
    {
        $z = $this->zeile($id);
        $stmt = $this->pdo->prepare('SELECT id, name, groesse FROM kbs_notiz_anhaenge WHERE org_id = ? AND benutzer_id = ? AND notiz_id = ? ORDER BY id');
        $stmt->execute([$this->orgId, $this->benutzerId, $id]);
        return self::aufbereiten($z) + ['anhaenge' => array_map(static fn(array $a): array => ['id' => (int)$a['id'], 'name' => (string)Tresor::auf($a['name']), 'groesse' => (int)$a['groesse']],
            $stmt->fetchAll(PDO::FETCH_ASSOC))];
    }

    /** Alle Schlagwörter der eigenen Notizen, alphabetisch. @return list<string> */
    public function schlagwoerter(): array
    {
        $alle = [];
        foreach ($this->liste() as $n) {
            foreach ($n['schlagwoerter'] as $s) {
                $alle[mb_strtolower($s)] ??= $s;
            }
        }
        ksort($alle, SORT_LOCALE_STRING);
        return array_values($alle);
    }

    /** Fällige Erinnerungen (Datum heute oder früher), ohne Entschlüsseln. */
    public function faelligAnzahl(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_notizen WHERE org_id = ? AND benutzer_id = ? AND geloescht_am IS NULL AND erinnerung_am IS NOT NULL AND erinnerung_am <= ?');
        $stmt->execute([$this->orgId, $this->benutzerId, date('Y-m-d')]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Für den KI-Assistenten: eigene, nicht verborgene und nicht gelöschte Notizen, höchstens 10, ohne Anhänge.
     * @return list<array{titel:string, text:string, schlagwoerter:string, erinnerung:string, url:string}>
     */
    public function fuerAssistent(string $begriff): array
    {
        $sichtbar = array_values(array_filter($this->liste($begriff), static fn(array $n): bool => !$n['verborgen']));
        return array_map(static fn(array $n): array => ['titel' => $n['titel'] !== '' ? $n['titel'] : 'Ohne Titel', 'text' => mb_substr($n['text'], 0, 4000),
            'schlagwoerter' => implode(', ', $n['schlagwoerter']), 'erinnerung' => datumDe($n['erinnerung_am']), 'url' => url('notizen/index.php', ['id' => $n['id']])],
            array_slice($sichtbar, 0, 10));
    }

    // ---------- Ändern ----------

    public function anlegen(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_notizen WHERE org_id = ? AND benutzer_id = ?');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        if ((int)$stmt->fetchColumn() >= self::MAX_NOTIZEN) {
            throw new EingabeFehler('Du hast schon ' . self::MAX_NOTIZEN . ' Notizen (samt Papierkorb). Bitte räume zuerst auf.');
        }
        $jetzt = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO kbs_notizen (org_id, benutzer_id, titel, `text`, schlagwoerter, erstellt_am, geaendert_am) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $this->benutzerId, Tresor::zu($this->orgId, ''), Tresor::zu($this->orgId, ''), Tresor::zu($this->orgId, ''), $jetzt, $jetzt]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Speichert die übergebenen Felder (titel, text, schlagwoerter, erinnerung_am, ki_verborgen), wenn $version noch
     * stimmt, und gibt die neue Version zurück. Nicht übergebene Felder bleiben.
     * @throws EingabeFehler|NotizKonflikt
     */
    public function speichern(int $id, array $daten, int $version): int
    {
        $z = $this->zeile($id);
        if ($z['geloescht_am'] !== null) {
            throw new EingabeFehler(self::IM_PAPIERKORB);
        }
        $spalten = [];
        if (array_key_exists('titel', $daten)) {
            $titel = trim((string)preg_replace('/\s+/u', ' ', (string)$daten['titel']));
            if (mb_strlen($titel) > self::MAX_TITEL) {
                throw new EingabeFehler('Der Titel hat höchstens ' . self::MAX_TITEL . ' Zeichen.');
            }
            $spalten['titel'] = Tresor::zu($this->orgId, $titel);
        }
        if (array_key_exists('text', $daten)) {
            $text = str_replace(["\r\n", "\r"], "\n", (string)$daten['text']);
            if (mb_strlen($text) > self::MAX_TEXT) {
                throw new EingabeFehler('Der Text hat höchstens ' . number_format(self::MAX_TEXT, 0, ',', '.') . ' Zeichen.');
            }
            $spalten['text'] = Tresor::zu($this->orgId, $text);
        }
        if (array_key_exists('schlagwoerter', $daten)) {
            $liste = [];
            foreach (explode(',', (string)$daten['schlagwoerter']) as $s) {
                $s = trim((string)preg_replace('/\s+/u', ' ', $s));
                if ($s !== '') {
                    $liste[mb_strtolower($s)] ??= $s;
                }
            }
            if (count($liste) > self::MAX_SCHLAGWOERTER) {
                throw new EingabeFehler('Eine Notiz hat höchstens ' . self::MAX_SCHLAGWOERTER . ' Schlagwörter.');
            }
            foreach ($liste as $s) {
                if (mb_strlen($s) > self::MAX_SCHLAGWORT) {
                    throw new EingabeFehler('Ein Schlagwort hat höchstens ' . self::MAX_SCHLAGWORT . ' Zeichen.');
                }
            }
            $spalten['schlagwoerter'] = Tresor::zu($this->orgId, implode(', ', $liste));
        }
        if (array_key_exists('erinnerung_am', $daten)) {
            $spalten['erinnerung_am'] = datumEingabe((string)$daten['erinnerung_am'], 'Erinnerung');
        }
        if (array_key_exists('ki_verborgen', $daten)) {
            $spalten['ki_verborgen'] = $daten['ki_verborgen'] ? 1 : 0;
        }
        $spalten['geaendert_am'] = date('Y-m-d H:i:s');
        $setzen = implode(', ', array_map(static fn(string $s): string => "`$s` = ?", array_keys($spalten)));
        $stmt = $this->pdo->prepare("UPDATE kbs_notizen SET $setzen, version = version + 1 WHERE id = ? AND org_id = ? AND benutzer_id = ? AND version = ?");
        $stmt->execute([...array_values($spalten), $id, $this->orgId, $this->benutzerId, $version]);
        if ($stmt->rowCount() !== 1) {
            throw new NotizKonflikt('Diese Notiz wurde inzwischen an anderer Stelle geändert. Lade die Seite neu, bevor du weiterschreibst.');
        }
        return $version + 1;
    }

    public function anheften(int $id, bool $an): void
    {
        $this->zeile($id);
        $this->setzen($id, 'angeheftet = ' . ($an ? 1 : 0));
    }

    /** Erinnerung abhaken; die Version steigt, damit ein älterer offener Stand das Datum nicht zurückschreibt. */
    public function erledigt(int $id): void
    {
        $this->zeile($id);
        $this->setzen($id, 'erinnerung_am = NULL, version = version + 1');
    }

    /** In den Papierkorb. */
    public function loeschen(int $id): void
    {
        $this->zeile($id);
        $this->setzen($id, 'geloescht_am = COALESCE(geloescht_am, NOW())');
    }

    public function wiederherstellen(int $id): void
    {
        $this->zeile($id);
        $this->setzen($id, 'geloescht_am = NULL');
    }

    public function endgueltigLoeschen(int $id): void
    {
        if ($this->zeile($id)['geloescht_am'] === null) {
            throw new EingabeFehler('Endgültig löschen lässt sich nur, was im Papierkorb liegt.');
        }
        self::entfernen($this->pdo, 'org_id = ? AND benutzer_id = ? AND id = ?', [$this->orgId, $this->benutzerId, $id]);
    }

    /** Leert den eigenen Papierkorb von allem, was länger als 30 Tage darin liegt. */
    public function aufraeumen(): void
    {
        self::entfernen($this->pdo, 'org_id = ? AND benutzer_id = ? AND geloescht_am < DATE_SUB(NOW(), INTERVAL ' . self::PAPIERKORB_TAGE . ' DAY)',
            [$this->orgId, $this->benutzerId]);
    }

    // ---------- Anhänge ----------

    public static function zuGross(): string
    {
        return 'Die Datei ist zu groß (höchstens ' . (self::MAX_BYTES / 1048576) . ' MB je Datei).';
    }

    public function anhaengen(int $notizId, string $inhalt, string $name): int
    {
        if ($this->zeile($notizId)['geloescht_am'] !== null) {
            throw new EingabeFehler(self::IM_PAPIERKORB);
        }
        if ($inhalt === '') {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler(self::zuGross());
        }
        if (count($this->laden($notizId)['anhaenge']) >= self::MAX_ANHAENGE) {
            throw new EingabeFehler('Eine Notiz hat höchstens ' . self::MAX_ANHAENGE . ' Anhänge.');
        }
        $datei = bin2hex(random_bytes(16)) . '.bin';
        $pfad = (string)self::pfad($this->orgId, $datei);
        if (!is_dir(dirname($pfad)) && !@mkdir(dirname($pfad), 0775, true) && !is_dir(dirname($pfad))) {
            throw new RuntimeException('Der Ordner für Notiz-Anhänge konnte nicht angelegt werden.');
        }
        // Das vorangestellte Byte stellt sicher, dass Tresor immer verschlüsselt (wie bei den Rechnungsanhängen)
        if (@file_put_contents($pfad, Tresor::zu($this->orgId, "\0" . $inhalt)) === false) {
            throw new RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }
        $this->pdo->prepare('INSERT INTO kbs_notiz_anhaenge (org_id, benutzer_id, notiz_id, name, groesse, datei, erstellt_am) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $this->benutzerId, $notizId, Tresor::zu($this->orgId, Archiv::sichererDateiname($name)), strlen($inhalt), $datei, date('Y-m-d H:i:s')]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @return array{name:string, inhalt:string} */
    public function anhang(int $id): array
    {
        $z = $this->anhangZeile($id);
        $pfad = self::pfad($this->orgId, (string)$z['datei']);
        if ($pfad === null || !is_file($pfad)) {
            throw new EingabeFehler(self::KEIN_ANHANG);
        }
        return ['name' => (string)Tresor::auf($z['name']), 'inhalt' => substr((string)Tresor::auf((string)file_get_contents($pfad)), 1)];
    }

    public function anhangEntfernen(int $id): void
    {
        $z = $this->anhangZeile($id);
        if ($this->zeile((int)$z['notiz_id'])['geloescht_am'] !== null) {
            throw new EingabeFehler(self::IM_PAPIERKORB);
        }
        self::dateiEntfernen($this->orgId, (string)$z['datei']);
        $this->pdo->prepare('DELETE FROM kbs_notiz_anhaenge WHERE id = ?')->execute([$id]);
    }

    // ---------- PDF und Download ----------

    /** Die Notiz als PDF im Thema der Organisation. */
    public function pdf(int $id): string
    {
        $n = $this->laden($id);
        $stmt = $this->pdo->prepare('SELECT name, thema, thema_primaer, thema_akzent FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$this->orgId]);
        $org = $stmt->fetch(PDO::FETCH_ASSOC);
        $farben = Themen::werte((string)$org['thema'], $org['thema_primaer'], $org['thema_akzent']);
        $pdf = new MinimalPdf();
        $pdf->addPage();
        $links = 56.0;
        $breite = 483.0;
        $pdf->farbFlaeche(0, 806, 595, 36, $farben['primaer']);
        $pdf->farbFlaeche(0, 803, 595, 3, $farben['akzent']);
        $pdf->textFarbe(Themen::textFarbe($farben['primaer']));
        $pdf->text((string)$org['name'], $links, 819, 12, true);
        $pdf->textFarbe('#1f2430');
        $pdf->setzeY(764);
        // Zeile für Zeile, damit lange Texte auf weitere Seiten laufen
        $schreiben = function (string $text, float $groesse, bool $fett = false) use ($pdf, $links, $breite): void {
            foreach ($pdf->umbrechen($text, $breite, $groesse) as $zeile) {
                $pdf->ensureSpace($groesse * 1.45);
                $pdf->text($zeile, $links, $pdf->y(), $groesse, $fett);
                $pdf->moveDown($groesse * 1.45);
            }
        };
        $schreiben($n['titel'] !== '' ? $n['titel'] : 'Ohne Titel', 16, true);
        $angaben = array_filter(['Geändert am ' . datumDe($n['geaendert_am']), $n['erinnerung_am'] !== null ? 'Erinnerung am ' . datumDe($n['erinnerung_am']) : '',
            $n['schlagwoerter'] !== [] ? 'Schlagwörter: ' . implode(', ', $n['schlagwoerter']) : '']);
        $pdf->textFarbe('#6b7280');
        $schreiben(implode('   ', $angaben), 9);
        $pdf->textFarbe('#1f2430');
        $pdf->moveDown(10);
        $schreiben($n['text'], 11);
        if ($n['anhaenge'] !== []) {
            $pdf->moveDown(12);
            $schreiben('Anhänge', 11, true);
            foreach ($n['anhaenge'] as $a) {
                $schreiben($a['name'], 10);
            }
        }
        return $pdf->alsString();
    }

    /** Alle eigenen Notizen (ohne Papierkorb) als ZIP: eine Textdatei je Notiz, Anhänge im Ordner daneben. */
    public function zip(string $ziel): void
    {
        $zip = new ZipSchreiber($ziel);
        $liste = $this->liste();
        if ($liste === []) {
            $zip->hinzufuegen('keine-notizen.txt', "Es gibt keine Notizen.\n");
        }
        foreach ($liste as $n) {
            $stamm = $n['id'] . ' ' . Archiv::sichererDateiname($n['titel'] !== '' ? mb_substr($n['titel'], 0, 60) : 'Ohne Titel');
            $zip->hinzufuegen("$stamm.txt", $n['titel'] . "\n"
                . ($n['schlagwoerter'] !== [] ? 'Schlagwörter: ' . implode(', ', $n['schlagwoerter']) . "\n" : '')
                . ($n['erinnerung_am'] !== null ? 'Erinnerung: ' . datumDe($n['erinnerung_am']) . "\n" : '')
                . "\n" . $n['text'] . "\n");
            foreach ($this->laden($n['id'])['anhaenge'] as $a) {
                try {
                    $zip->hinzufuegen("$stamm/{$a['id']}_{$a['name']}", $this->anhang($a['id'])['inhalt']);
                } catch (EingabeFehler) {
                    $zip->hinzufuegen("$stamm/{$a['id']}_FEHLT.txt", 'Die Datei ' . $a['name'] . " liegt nicht mehr lesbar auf dem Server.\n");
                }
            }
        }
        $zip->schliessen();
    }

    // ---------- Löschen von Benutzern und Organisationen ----------

    public static function benutzerLoeschen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        self::entfernen($pdo, 'org_id = ? AND benutzer_id = ?', [$orgId, $benutzerId]);
    }

    /** Beim endgültigen Löschen der Organisation (die Zeilen löscht die Datenbank). */
    public static function dateienDerOrganisationLoeschen(int $orgId): void
    {
        $ordner = self::basis() . '/' . $orgId;
        foreach (glob($ordner . '/*.bin') ?: [] as $pfad) {
            @unlink($pfad);
        }
        if (is_dir($ordner)) {
            @rmdir($ordner);
        }
    }

    // ---------- intern ----------

    private static function aufbereiten(array $z): array
    {
        $schlagwoerter = (string)Tresor::auf($z['schlagwoerter']);
        $erinnerung = $z['erinnerung_am'] === null ? null : (string)$z['erinnerung_am'];
        return ['id' => (int)$z['id'], 'titel' => (string)Tresor::auf($z['titel']), 'text' => (string)Tresor::auf($z['text']),
            'schlagwoerter' => $schlagwoerter === '' ? [] : explode(', ', $schlagwoerter), 'angeheftet' => (bool)$z['angeheftet'],
            'verborgen' => (bool)$z['ki_verborgen'], 'erinnerung_am' => $erinnerung, 'faellig' => $erinnerung !== null && $erinnerung <= date('Y-m-d'),
            'version' => (int)$z['version'], 'geaendert_am' => (string)$z['geaendert_am'], 'geloescht_am' => $z['geloescht_am'] === null ? null : (string)$z['geloescht_am']];
    }

    private function zeile(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_notizen WHERE id = ? AND org_id = ? AND benutzer_id = ?');
        $stmt->execute([$id, $this->orgId, $this->benutzerId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new EingabeFehler(self::GIBT_ES_NICHT);
    }

    private function anhangZeile(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT notiz_id, name, datei FROM kbs_notiz_anhaenge WHERE id = ? AND org_id = ? AND benutzer_id = ?');
        $stmt->execute([$id, $this->orgId, $this->benutzerId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new EingabeFehler(self::KEIN_ANHANG);
    }

    private function setzen(int $id, string $setzen): void
    {
        $this->pdo->prepare("UPDATE kbs_notizen SET $setzen WHERE id = ? AND org_id = ? AND benutzer_id = ?")->execute([$id, $this->orgId, $this->benutzerId]);
    }

    private static function dateiEntfernen(int $orgId, string $datei): void
    {
        $pfad = self::pfad($orgId, $datei);
        if ($pfad !== null && is_file($pfad)) {
            @unlink($pfad);
        }
    }

    /** Löscht Notizen samt Anhang-Dateien (die Anhang-Zeilen gehen über den Fremdschlüssel mit). */
    private static function entfernen(PDO $pdo, string $bedingung, array $werte): void
    {
        $stmt = $pdo->prepare("SELECT id, org_id FROM kbs_notizen WHERE $bedingung");
        $stmt->execute($werte);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $n) {
            $a = $pdo->prepare('SELECT datei FROM kbs_notiz_anhaenge WHERE notiz_id = ?');
            $a->execute([$n['id']]);
            foreach ($a->fetchAll(PDO::FETCH_COLUMN) as $datei) {
                self::dateiEntfernen((int)$n['org_id'], (string)$datei);
            }
            $pdo->prepare('DELETE FROM kbs_notizen WHERE id = ?')->execute([$n['id']]);
        }
    }
}
