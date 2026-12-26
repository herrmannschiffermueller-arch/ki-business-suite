<?php
declare(strict_types=1);

/**
 * Import von Buchungen in die EÜR – für den Umstieg aus einem anderen Programm. Erkannt werden:
 *  - DATEV-Buchungsstapel (EXTF/DTVF oder nur mit DATEV-Kopfzeile): Umsatz, Soll/Haben-Kennzeichen, Konto,
 *    Gegenkonto, BU-Schlüssel, Belegdatum, Belegfeld 1, Buchungstext. Eines der beiden Konten muss Kasse oder Bank
 *    sein (die EÜR erfasst Zahlungen); das andere ist das Sachkonto im Kontenrahmen SKR03 oder SKR04.
 *  - Einfache CSV mit Kopfzeile (auch der CSV-Export der KBS): Datum, Text, Betrag/Brutto, optional Beleg, Art
 *    (Einnahme/Ausgabe, sonst Vorzeichen), Sachkonto, Kategorie, USt-Satz und Konto (Name des Bank-/Kassenkontos).
 *
 * Ablauf: lesen() → pruefen() (Vorschau: Kategorie je Zeile über das Sachkonto, neue Kategorien, Dubletten) →
 * importieren(). Bereits vorhandene Buchungen (gleiches Datum, Art, Betrag und Text) werden übersprungen.
 */
final class EuerImport
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ZEILEN = 2000;

    /** DATEV-BU-Schlüssel => USt-Satz */
    private const BU_SATZ = ['2' => 7, '3' => 19, '8' => 7, '9' => 19];

    /** Spaltennamen (klein, nur Buchstaben/Ziffern) => Feld der einfachen CSV */
    private const SPALTEN = [
        'datum' => 'datum', 'belegdatum' => 'datum', 'buchungsdatum' => 'datum', 'date' => 'datum', 'valuta' => 'datum', 'wertstellung' => 'datum',
        'beleg' => 'beleg', 'belegnummer' => 'beleg', 'belegnr' => 'beleg', 'belegfeld1' => 'beleg', 'rechnungsnummer' => 'beleg',
        'text' => 'text', 'buchungstext' => 'text', 'beschreibung' => 'text', 'verwendungszweck' => 'text', 'bezeichnung' => 'text',
        'brutto' => 'betrag', 'betrag' => 'betrag', 'bruttobetrag' => 'betrag', 'umsatz' => 'betrag', 'betrageur' => 'betrag', 'summe' => 'betrag',
        'art' => 'art', 'typ' => 'art', 'einnahmeausgabe' => 'art',
        'sachkonto' => 'sachkonto', 'gegenkonto' => 'sachkonto', 'kontonummer' => 'sachkonto', 'erloeskonto' => 'sachkonto', 'aufwandskonto' => 'sachkonto',
        'kategorie' => 'kategorie', 'category' => 'kategorie', 'kostenart' => 'kategorie',
        'konto' => 'konto', 'zahlungskonto' => 'konto', 'bankkonto' => 'konto', 'geldkonto' => 'konto',
        'ustsatz' => 'satz', 'steuersatz' => 'satz', 'mwstsatz' => 'satz', 'ustprozent' => 'satz',
    ];

    private static function schluessel(string $name): string
    {
        return (string)preg_replace('/[^a-z0-9]/', '', strtr(mb_strtolower(trim($name)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']));
    }

    /**
     * Liest die Datei. Gibt ['format' => 'datev'|'csv', 'zeilen' => list<array>] zurück; jede Zeile hat nr, datum,
     * text, beleg, brutto (Cent > 0), typ, sachkonto, kategorie, satz (?int), konto (Name oder ''), geld_art
     * (bank|kasse|null) und fehler (?string).
     */
    public static function lesen(string $inhalt, string $rahmen): array
    {
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler('Die Datei ist zu groß (höchstens 2 MB).');
        }
        $inhalt = (string)preg_replace('/^\xEF\xBB\xBF/', '', $inhalt);
        if (!mb_check_encoding($inhalt, 'UTF-8')) {
            $inhalt = mb_convert_encoding($inhalt, 'UTF-8', 'Windows-1252');
        }
        $zeilen = array_values(array_filter(explode("\n", str_replace(["\r\n", "\r"], "\n", trim($inhalt))), fn($z) => trim($z) !== ''));
        if ($zeilen === []) {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        // DATEV: erste Zeile „EXTF“/„DTVF“ mit Metadaten (Feld 13: Beginn des Wirtschaftsjahres JJJJMMTT)
        $jahr = null;
        if (preg_match('/^"?(EXTF|DTVF)"?;/', $zeilen[0])) {
            $meta = str_getcsv(array_shift($zeilen), ';', '"', '');
            $jahr = preg_match('/^(\d{4})\d{4}$/', trim((string)($meta[12] ?? ''))) ? (int)substr(trim((string)$meta[12]), 0, 4) : null;
        }
        if ($zeilen === []) {
            throw new EingabeFehler('Die Datei enthält keine Kopfzeile mit Spaltennamen.');
        }
        $trenner = ';';
        $max = -1;
        foreach ([';', ',', "\t"] as $t) {
            if (substr_count($zeilen[0], $t) > $max) {
                $max = substr_count($zeilen[0], $t);
                $trenner = $t;
            }
        }
        $kopf = array_map(fn($s) => self::schluessel((string)$s), str_getcsv(array_shift($zeilen), $trenner, '"', ''));
        if (count($zeilen) > self::MAX_ZEILEN) {
            throw new EingabeFehler('Höchstens ' . self::MAX_ZEILEN . ' Buchungen je Import – bitte die Datei aufteilen (z. B. je Jahr).');
        }
        $daten = array_map(fn($z) => str_getcsv($z, $trenner, '"', ''), $zeilen);

        $istDatev = in_array('sollhabenkennzeichen', $kopf, true) && (bool)array_filter($kopf, fn($k) => str_starts_with($k, 'gegenkonto'));
        $ergebnis = [];
        foreach ($daten as $i => $z) {
            $wert = [];
            foreach ($kopf as $j => $k) {
                $wert[$k] ??= trim((string)($z[$j] ?? ''));
            }
            try {
                $zeile = $istDatev ? self::datevZeile($wert, $rahmen, $jahr) : self::csvZeile($wert, $kopf);
                $zeile['fehler'] = null;
            } catch (EingabeFehler $ex) {
                $zeile = ['datum' => '', 'text' => (string)($wert['buchungstext'] ?? $wert['text'] ?? ''), 'beleg' => '', 'brutto' => 0, 'typ' => '',
                    'sachkonto' => '', 'kategorie' => '', 'satz' => null, 'konto' => '', 'geld_art' => null, 'fehler' => $ex->getMessage()];
            }
            $ergebnis[] = ['nr' => $i + 1] + $zeile;
        }
        if (!$istDatev && $ergebnis !== [] && !in_array('datum', array_map(fn($k) => self::SPALTEN[$k] ?? '', $kopf), true)) {
            throw new EingabeFehler('Die Kopfzeile wurde nicht erkannt. Nötig sind mindestens die Spalten Datum, Text und Betrag (oder ein DATEV-Buchungsstapel).');
        }
        return ['format' => $istDatev ? 'datev' : 'csv', 'zeilen' => $ergebnis];
    }

    private static function datevZeile(array $w, string $rahmen, ?int $jahr): array
    {
        $betrag = Geld::parse($w['umsatzohnesollhabenkz'] ?? $w['umsatz'] ?? '');
        $sh = strtoupper($w['sollhabenkennzeichen'] ?? '');
        if ($betrag <= 0 || !in_array($sh, ['S', 'H'], true)) {
            throw new EingabeFehler('Umsatz oder Soll/Haben-Kennzeichen fehlt.');
        }
        $gegen = '';
        foreach ($w as $k => $v) {
            if (str_starts_with($k, 'gegenkonto')) {
                $gegen = $v;
                break;
            }
        }
        $konto = $w['konto'] ?? '';
        $art = fn(string $n) => self::geldArt($n, $rahmen);
        if ($art($konto) !== null && $art($gegen) === null) {
            [$geld, $sach, $rein] = [$konto, $gegen, $sh === 'S'];       // Bank im Soll = Geld kommt herein
        } elseif ($art($gegen) !== null && $art($konto) === null) {
            [$geld, $sach, $rein] = [$gegen, $konto, $sh === 'H'];       // Sachkonto im Haben = Ertrag
        } else {
            throw new EingabeFehler("Keine Zahlung über Kasse oder Bank (Konto $konto / Gegenkonto $gegen) – die EÜR übernimmt nur Zahlungen.");
        }
        if (!preg_match('/^\d{4,8}$/', $sach)) {
            throw new EingabeFehler('Ungültiges Sachkonto „' . $sach . '“.');
        }
        $bu = substr(preg_replace('/\D/', '', $w['buschluessel'] ?? '') ?? '', -1);
        return [
            'datum' => self::datum($w['belegdatum'] ?? '', $jahr),
            'text' => $w['buchungstext'] ?? '',
            'beleg' => $w['belegfeld1'] ?? '',
            'brutto' => $betrag,
            'typ' => $rein ? 'einnahme' : 'ausgabe',
            'sachkonto' => $sach,
            'kategorie' => '',
            'satz' => self::BU_SATZ[$bu] ?? null,
            'konto' => '',
            'geld_art' => $art($geld),
        ];
    }

    private static function csvZeile(array $w, array $kopf): array
    {
        $f = [];
        foreach ($w as $k => $v) {
            $feld = self::SPALTEN[$k] ?? (str_starts_with($k, 'sachkonto') ? 'sachkonto' : null);
            if ($feld !== null && !isset($f[$feld])) {
                $f[$feld] = $v;
            }
        }
        $betrag = Geld::parse($f['betrag'] ?? '');
        $artText = mb_strtolower($f['art'] ?? '');
        $typ = match (true) {
            str_starts_with($artText, 'ein') || $artText === 'h' => 'einnahme',
            str_starts_with($artText, 'aus') || $artText === 's' => 'ausgabe',
            default => $betrag >= 0 ? 'einnahme' : 'ausgabe',
        };
        if ($betrag === 0) {
            throw new EingabeFehler('Der Betrag ist 0.');
        }
        // „Konto“ mit Kontonummer ist ein Sachkonto, sonst der Name des Bank-/Kassenkontos (wie im KBS-Export)
        $konto = $f['konto'] ?? '';
        $sach = preg_replace('/\s.*$/', '', $f['sachkonto'] ?? '') ?? '';
        if ($sach === '' && preg_match('/^\d{4,8}$/', $konto)) {
            [$sach, $konto] = [$konto, ''];
        }
        if ($sach !== '' && !preg_match('/^\d{4,8}$/', $sach)) {
            throw new EingabeFehler('Ungültiges Sachkonto „' . $sach . '“.');
        }
        $satz = null;
        if (($f['satz'] ?? '') !== '') {
            $satz = (int)preg_replace('/\D.*$/', '', str_replace(',', '.', $f['satz']));
        }
        return [
            'datum' => self::datum($f['datum'] ?? '', null),
            'text' => $f['text'] ?? '',
            'beleg' => $f['beleg'] ?? '',
            'brutto' => abs($betrag),
            'typ' => $typ,
            'sachkonto' => $sach,
            'kategorie' => $f['kategorie'] ?? '',
            'satz' => $satz,
            'konto' => $konto,
            'geld_art' => null,
        ];
    }

    /** Datum aus TT.MM.JJJJ, TT.MM.JJ, JJJJ-MM-TT, TTMMJJJJ oder DATEV-TTMM (Jahr aus dem Kopf). */
    public static function datum(string $text, ?int $jahr): string
    {
        $t = trim($text);
        $d = null;
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{2}|\d{4})$/', $t, $m)) {
            $d = [(int)(strlen($m[3]) === 2 ? '20' . $m[3] : $m[3]), (int)$m[2], (int)$m[1]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m)) {
            $d = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } elseif (preg_match('/^(\d{1,2})(\d{2})(\d{4})$/', $t, $m)) {
            $d = [(int)$m[3], (int)$m[2], (int)$m[1]];
        } elseif (preg_match('/^(\d{1,2})(\d{2})$/', $t, $m) && $jahr !== null) {
            $d = [$jahr, (int)$m[2], (int)$m[1]];
        }
        if ($d === null || !checkdate($d[1], $d[2], $d[0])) {
            throw new EingabeFehler('Ungültiges Datum „' . $t . '“' . (preg_match('/^\d{3,4}$/', $t) ? ' (Jahr fehlt im DATEV-Kopf)' : '') . '.');
        }
        return sprintf('%04d-%02d-%02d', ...$d);
    }

    /** bank, kasse oder null: liegt die Kontonummer im Bereich der liquiden Mittel des Kontenrahmens? */
    public static function geldArt(string $nummer, string $rahmen): ?string
    {
        if (!preg_match('/^\d{4,8}$/', $nummer)) {
            return null;
        }
        $n = substr($nummer, 0, 4);
        [$von, $bis] = Kontenrahmen::liquide($rahmen);
        if ($n < $von || $n > $bis) {
            return null;
        }
        $kasse = Kontenrahmen::konto($rahmen, 'kasse');
        return substr($n, 0, 2) === substr($kasse, 0, 2) ? 'kasse' : 'bank';
    }

    /**
     * Ordnet jeder gelesenen Zeile Kategorie, Konto und USt-Satz zu und erkennt Dubletten. $rahmen ist der
     * Kontenrahmen der Datei; $standardKontoId das Bank-/Kassenkonto, wenn die Zeile keines nennt.
     * Jede Zeile bekommt status (ok|doppelt|fehler), kategorie_id oder kategorie_neu (Name), konto_id, satz und hinweis.
     */
    public static function pruefen(PDO $pdo, int $orgId, array $zeilen, string $rahmen, int $standardKontoId): array
    {
        $euer = new Euer($pdo, $orgId);
        $orgRahmen = Kontenrahmen::fuerOrgId($pdo, $orgId);
        $konten = $euer->konten(true);
        $standard = $euer->konto($standardKontoId);
        if ($standard === null || (int)$standard['aktiv'] !== 1) {
            throw new EingabeFehler('Bitte ein aktives Bank- oder Kassenkonto für den Import wählen.');
        }
        $kategorien = $euer->kategorien();
        $namen = array_column(Kontenrahmen::konten($rahmen), 1, 0);
        $vorhanden = [];
        foreach (array_unique(array_filter(array_map(fn($z) => (int)substr($z['datum'], 0, 4), $zeilen))) as $jahr) {
            foreach ($euer->liste($jahr, '', '', 100000) as $b) {
                $vorhanden[self::fingerabdruck($b['datum'], $b['typ'], Geld::ausDb($b['brutto']), (string)$b['text'])] = true;
            }
        }
        $neu = [];
        $gesehen = [];
        $gesperrt = [];
        foreach ($zeilen as &$z) {
            $z += ['status' => 'ok', 'kategorie_id' => null, 'kategorie_neu' => null, 'konto_id' => null, 'hinweis' => ''];
            if ($z['fehler'] !== null) {
                $z['status'] = 'fehler';
                $z['hinweis'] = $z['fehler'];
                continue;
            }
            if (mb_strtolower(trim($z['kategorie'])) === mb_strtolower(Fibu::UMBUCHUNG_KATEGORIE)) {
                $z['status'] = 'fehler';
                $z['hinweis'] = 'Umbuchung zwischen eigenen Konten: bitte unter „Umbuchen“ erfassen.';
                continue;
            }
            if ($gesperrt[(int)substr($z['datum'], 0, 4)] ??= Jahresabschluss::euerGesperrt($pdo, $orgId, (int)substr($z['datum'], 0, 4))) {
                $z['status'] = 'fehler';
                $z['hinweis'] = 'Das Jahr ' . substr($z['datum'], 0, 4) . ' ist abgeschlossen und gesperrt.';
                continue;
            }
            // Text: Originalbeleg anhängen, damit er nach dem Umstieg auffindbar bleibt
            $text = trim($z['text']) !== '' ? trim($z['text']) : ($z['sachkonto'] !== '' ? ($namen[$z['sachkonto']] ?? 'Import') : 'Import');
            if (trim($z['beleg']) !== '' && !str_contains($text, trim($z['beleg']))) {
                $text .= ' (Beleg ' . trim($z['beleg']) . ')';
            }
            $z['text'] = mb_substr($text, 0, 255);
            // Kategorie: Sachkonto (gleicher Kontenrahmen), Standard-Kategorie, Name, sonst neu anlegen
            $kat = null;
            foreach ($kategorien as $k) {
                if ($k['typ'] === $z['typ'] && $z['sachkonto'] !== '' && $rahmen === $orgRahmen && $k['konto'] === $z['sachkonto']) {
                    $kat = $k;
                    break;
                }
            }
            if ($kat === null && $z['sachkonto'] !== '') {
                // Nur Kategorien der passenden Art: Umsatzsteuer-Zahlung und -Erstattung teilen sich ein Sachkonto
                $passend = array_intersect_key(Kontenrahmen::EUER_KONTEN, array_flip(Fibu::EUER_KATEGORIEN[$z['typ']]));
                $std = array_search($z['sachkonto'], array_map(fn($p) => $p[$rahmen === 'skr03' ? 0 : 1], $passend), true);
                $z['kategorie'] = $z['kategorie'] !== '' ? $z['kategorie'] : ($std !== false ? (string)$std : '');
            }
            if ($kat === null && $z['kategorie'] !== '') {
                foreach ($kategorien as $k) {
                    if ($k['typ'] === $z['typ'] && mb_strtolower($k['name']) === mb_strtolower(trim($z['kategorie']))) {
                        $kat = $k;
                        break;
                    }
                }
            }
            if ($kat !== null) {
                $z['kategorie_id'] = (int)$kat['id'];
                $z['kategorie_name'] = $kat['name'];
            } else {
                $name = trim($z['kategorie']) !== '' ? trim($z['kategorie'])
                    : ($z['sachkonto'] !== '' ? ($namen[$z['sachkonto']] ?? 'Sachkonto ' . $z['sachkonto']) : ($z['typ'] === 'einnahme' ? 'Sonstige Erlöse' : 'Sonstige Ausgaben'));
                $z['kategorie_neu'] = mb_substr($name, 0, 100);
                $z['kategorie_name'] = $z['kategorie_neu'];
                $z['kategorie_konto'] = $rahmen === $orgRahmen && preg_match('/^\d{4,5}$/', $z['sachkonto']) ? $z['sachkonto'] : null;
                $neu[$z['typ'] . '|' . mb_strtolower($z['kategorie_neu'])] = [$z['kategorie_neu'], $z['typ']];
            }
            // USt-Satz: Spalte bzw. BU-Schlüssel, sonst aus der Bezeichnung des Sachkontos („Erlöse 19 % USt“)
            if (!in_array($z['satz'], Euer::UST_SAETZE, true)) {
                $bez = $namen[$z['sachkonto']] ?? '';
                $z['satz'] = str_contains($bez, '19 %') ? 19 : (str_contains($bez, '7 %') ? 7 : 0);
            }
            // Bank-/Kassenkonto: Name aus der Datei, Art aus DATEV, sonst Standard
            $konto = null;
            foreach ($konten as $k) {
                if (($z['konto'] !== '' && mb_strtolower($k['name']) === mb_strtolower($z['konto'])) || ($z['konto'] === '' && $z['geld_art'] !== null && $k['art'] === $z['geld_art'])) {
                    $konto = $k;
                    break;
                }
            }
            $z['konto_id'] = (int)($konto['id'] ?? $standard['id']);
            $z['konto_name'] = $konto['name'] ?? $standard['name'];
            // Dubletten: schon gebucht oder doppelt in der Datei
            $fp = self::fingerabdruck($z['datum'], $z['typ'], $z['brutto'], $z['text']);
            if (isset($vorhanden[$fp])) {
                $z['status'] = 'doppelt';
                $z['hinweis'] = 'Schon gebucht – wird übersprungen.';
            } elseif ($z['typ'] === 'einnahme' && ($doppelt = RechnungGebucht::euerDoppelt($pdo, $orgId, $z['text'], $z['brutto'])) !== null) {
                $z['status'] = 'doppelt';
                $z['hinweis'] = $doppelt;
            } elseif (($doppelt = ReiseGebucht::doppelt($pdo, $orgId, $z['text'], $z['brutto'])) !== null) {
                $z['status'] = 'doppelt';
                $z['hinweis'] = $doppelt;
            } elseif (isset($gesehen[$fp])) {
                $z['hinweis'] = 'Gleiche Buchung steht mehrfach in der Datei.';
            }
            $gesehen[$fp] = true;
        }
        unset($z);
        return ['zeilen' => $zeilen, 'neue_kategorien' => array_values($neu)];
    }

    private static function fingerabdruck(string $datum, string $typ, int $brutto, string $text): string
    {
        return $datum . '|' . $typ . '|' . $brutto . '|' . mb_strtolower(trim($text));
    }

    /**
     * Bucht alle Zeilen mit Status ok (in einer Transaktion; neue Kategorien werden angelegt).
     * Gibt die Anzahl der Buchungen zurück.
     */
    public static function importieren(PDO $pdo, int $orgId, array $zeilen, bool $kleinunternehmer): int
    {
        $euer = new Euer($pdo, $orgId);
        $anzahl = 0;
        $pdo->beginTransaction();
        try {
            $neueIds = [];
            foreach ($zeilen as $z) {
                if (($z['status'] ?? '') !== 'ok') {
                    continue;
                }
                $katId = $z['kategorie_id'];
                if ($katId === null) {
                    $schluessel = $z['typ'] . '|' . mb_strtolower($z['kategorie_neu']);
                    $katId = $neueIds[$schluessel] ??= $euer->kategorieNachName($z['kategorie_neu'], $z['typ']);
                    if (!empty($z['kategorie_konto'])) {
                        $pdo->prepare('UPDATE kbs_euer_kategorien SET konto = ? WHERE id = ? AND org_id = ? AND konto IS NULL')->execute([$z['kategorie_konto'], $katId, $orgId]);
                    }
                }
                try {
                    $euer->buchen(['datum' => $z['datum'], 'typ' => $z['typ'], 'konto_id' => $z['konto_id'], 'kategorie_id' => $katId,
                        'text' => $z['text'], 'brutto' => $z['brutto'], 'ust_satz' => $z['satz']], $kleinunternehmer);
                } catch (EingabeFehler $ex) {
                    throw new EingabeFehler('Zeile ' . $z['nr'] . ': ' . $ex->getMessage());
                }
                $anzahl++;
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        return $anzahl;
    }
}
