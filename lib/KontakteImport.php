<?php
declare(strict_types=1);

/**
 * CSV-Import für die App „Kontakte“ (bestehende Kontaktliste aus Excel, Outlook, CRM usw. übernehmen).
 * Trennzeichen Semikolon, Komma oder Tabulator (aus der Kopfzeile erkannt), UTF-8 (mit oder ohne BOM) oder Windows-1252.
 * Spalten werden über die Kopfzeile zugeordnet. Pflicht je Zeile: Nachname (Person) oder Firmenname (Firma).
 * Ablauf: lesen() → pruefen() (Vorschau mit Status je Zeile) → importieren() (nur Zeilen mit Status „ok“, Firmen zuerst).
 */
final class KontakteImport
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ZEILEN = 3000;

    /** Erkannte Spaltennamen (klein, ohne Leer- und Sonderzeichen, Umlaute ausgeschrieben) => Feld */
    private const SPALTEN = [
        'art' => 'art', 'typ' => 'art', 'kontaktart' => 'art',
        'anrede' => 'anrede',
        'vorname' => 'vorname',
        'nachname' => 'nachname', 'familienname' => 'nachname', 'name' => 'name',
        'firma' => 'firmenname', 'firmenname' => 'firmenname', 'unternehmen' => 'firmenname', 'organisation' => 'firmenname',
        'position' => 'position', 'funktion' => 'position', 'titel' => 'position', 'jobtitel' => 'position',
        'email' => 'email', 'emailadresse' => 'email', 'mail' => 'email',
        'rechnungsmail' => 'rechnungsmail', 'rechnungsemail' => 'rechnungsmail',
        'telefon' => 'telefon', 'tel' => 'telefon', 'telefonnummer' => 'telefon', 'festnetz' => 'telefon',
        'mobil' => 'mobil', 'handy' => 'mobil', 'mobiltelefon' => 'mobil', 'mobilnummer' => 'mobil',
        'fax' => 'fax', 'faxnummer' => 'fax', 'telefax' => 'fax',
        'strasse' => 'strasse', 'strassehausnummer' => 'strasse', 'strasseundhausnummer' => 'strasse', 'anschrift' => 'strasse', 'adresse' => 'strasse',
        'plz' => 'plz', 'postleitzahl' => 'plz',
        'ort' => 'ort', 'stadt' => 'ort', 'wohnort' => 'ort',
        'land' => 'land',
        'website' => 'website', 'webseite' => 'website', 'homepage' => 'website', 'internet' => 'website', 'url' => 'website',
        'ustidnr' => 'ust_id', 'ustid' => 'ust_id', 'umsatzsteuerid' => 'ust_id', 'umsatzsteueridentifikationsnummer' => 'ust_id',
        'rolle' => 'rolle', 'kontaktrolle' => 'rolle',
        'kunde' => 'kunde', 'lieferant' => 'lieferant', 'partner' => 'partner', 'debitor' => 'kunde', 'kreditor' => 'lieferant',
        'letzterauftrag' => 'letzter_auftrag_am', 'letzterauftragam' => 'letzter_auftrag_am', 'letzterechnung' => 'letzter_auftrag_am',
        'letzterechnungam' => 'letzter_auftrag_am', 'letzterkauf' => 'letzter_auftrag_am',
        'notiz' => 'notiz', 'bemerkung' => 'notiz', 'anmerkung' => 'notiz', 'kommentar' => 'notiz', 'notizen' => 'notiz',
    ];

    /** Spaltenköpfe der Vorlage für Firmen („Firmen importieren“). */
    public const VORLAGE_FIRMEN = "Firma;E-Mail;Rechnungsmail;Telefon;Fax;Straße;PLZ;Ort;Land;Website;USt-IdNr.;Rolle;Debitor;Kreditor;Partner;Letzter Auftrag;Notiz\r\n"
        . "Muster GmbH;info@muster.example;;0981 12345;0981 12346;Hauptstraße 1;91541;Rothenburg;Deutschland;www.muster.example;DE123456789;;ja;nein;nein;14.10.2025;Wichtiger Kunde\r\n"
        . "Beispiel AG;kontakt@beispiel.example;;0911 5555;;Marktplatz 2;90402;Nürnberg;Deutschland;www.beispiel.example;;;nein;ja;nein;;\r\n";

    /** Spaltenköpfe der Vorlage für Personen („Kontakte importieren“). */
    public const VORLAGE_PERSONEN = "Anrede;Vorname;Nachname;Firma;Position;E-Mail;Rechnungsmail;Telefon;Mobil;Fax;Straße;PLZ;Ort;Land;Website;Rolle;Debitor;Kreditor;Partner;Letzter Auftrag;Notiz\r\n"
        . "Frau;Erika;Beispiel;Muster GmbH;Einkaufsleitung;erika@muster.example;rechnung@muster.example;0981 12347;0170 1234567;;;;;;;Rechnungskontakt;ja;nein;nein;;\r\n"
        . "Herr;Max;Solo;;;max@solo.example;;;0171 7654321;;Am Markt 2;91541;Rothenburg;Deutschland;;;ja;nein;nein;03.06.2025;Ohne Firma\r\n";

    /** Spaltenköpfe der gemischten Vorlage (Firmen und Personen in einer Datei, über die KI-Erkennung oder die Spalte „Art“). */
    public const VORLAGE = "Art;Anrede;Vorname;Nachname;Firma;Position;E-Mail;Rechnungsmail;Telefon;Mobil;Fax;Straße;PLZ;Ort;Land;Website;USt-IdNr.;Rolle;Debitor;Kreditor;Partner;Letzter Auftrag;Notiz\r\n"
        . "Firma;;;;Muster GmbH;;info@muster.example;;0981 12345;;0981 12346;Hauptstraße 1;91541;Rothenburg;Deutschland;www.muster.example;DE123456789;;ja;nein;nein;14.10.2025;Wichtiger Kunde\r\n"
        . "Person;Frau;Erika;Beispiel;Muster GmbH;Einkaufsleitung;erika@muster.example;rechnung@muster.example;0981 12347;0170 1234567;;;;;;;;Rechnungskontakt;ja;nein;nein;;\r\n";

    private static function schluessel(string $text): string
    {
        return (string)preg_replace('/[^a-z]/', '', strtr(mb_strtolower(trim($text)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']));
    }

    /**
     * Liest die Datei. @return array{zeilen: list<array<string,string>>, spalten: list<string>}
     * (je Zeile die erkannten Felder als Text plus „nr“ = Zeilennummer in der Datei)
     */
    public static function lesen(string $inhalt): array
    {
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler('Die CSV-Datei ist zu groß (höchstens 2 MB).');
        }
        $inhalt = (string)preg_replace('/^\xEF\xBB\xBF/', '', $inhalt);
        if (!mb_check_encoding($inhalt, 'UTF-8')) {
            $inhalt = mb_convert_encoding($inhalt, 'UTF-8', 'Windows-1252');
        }
        $inhalt = str_replace(["\r\n", "\r"], "\n", trim($inhalt));
        if ($inhalt === '') {
            throw new EingabeFehler('Die CSV-Datei ist leer.');
        }
        $kopfzeile = (string)strtok($inhalt, "\n");
        $trenner = ';';
        $max = -1;
        foreach ([';', ',', "\t"] as $t) {
            if (substr_count($kopfzeile, $t) > $max) {
                $max = substr_count($kopfzeile, $t);
                $trenner = $t;
            }
        }
        $h = fopen('php://memory', 'r+');
        fwrite($h, $inhalt);
        rewind($h);
        $kopf = (array)fgetcsv($h, null, $trenner, '"', '');
        $zuordnung = [];
        foreach ($kopf as $i => $name) {
            $s = self::schluessel((string)$name);
            if (isset(self::SPALTEN[$s]) && !in_array(self::SPALTEN[$s], $zuordnung, true)) {
                $zuordnung[$i] = self::SPALTEN[$s];
            }
        }
        if (!array_intersect($zuordnung, ['nachname', 'name', 'firmenname'])) {
            fclose($h);
            throw new EingabeFehler('In der Kopfzeile fehlt die Spalte „Nachname“, „Name“ oder „Firma“. Am besten die Vorlage verwenden.');
        }
        $zeilen = [];
        $nr = 1;
        while (($felder = fgetcsv($h, null, $trenner, '"', '')) !== false) {
            $nr++;
            if ($felder === [null] || implode('', array_map('trim', array_map('strval', $felder))) === '') {
                continue;
            }
            if (count($zeilen) >= self::MAX_ZEILEN) {
                fclose($h);
                throw new EingabeFehler('Die Datei hat mehr als ' . self::MAX_ZEILEN . ' Kontakte – bitte aufteilen.');
            }
            $z = ['nr' => (string)$nr];
            foreach ($zuordnung as $i => $feld) {
                // Hochkomma vor = + - @ schützt in Excel vor Formeln und wird entfernt
                $z[$feld] = (string)preg_replace("/^'(?=[=+\\-@])/", '', trim((string)($felder[$i] ?? '')));
            }
            $zeilen[] = $z;
        }
        fclose($h);
        if ($zeilen === []) {
            throw new EingabeFehler('Die Datei enthält keine Kontakte (nur die Kopfzeile).');
        }
        return ['zeilen' => $zeilen, 'spalten' => array_values(array_unique($zuordnung))];
    }

    /** Datum einer Importdatei (JJJJ-MM-TT oder T.M.JJJJ, auch mit Uhrzeit) als JJJJ-MM-TT; null, wenn es keines ist. */
    public static function datum(string $wert): ?string
    {
        $wert = (string)preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?$/', '', trim($wert));
        [$j, $m, $t] = match (true) {
            (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $wert, $x) => [(int)$x[1], (int)$x[2], (int)$x[3]],
            (bool)preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $wert, $x) => [(int)$x[3], (int)$x[2], (int)$x[1]],
            (bool)preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{2})$/', $wert, $x) => [2000 + (int)$x[3], (int)$x[2], (int)$x[1]],
            default => [0, 0, 0],
        };
        return checkdate($m, $t, $j) ? sprintf('%04d-%02d-%02d', $j, $m, $t) : null;
    }

    private static function ja(string $wert): ?bool
    {
        $s = self::schluessel($wert);
        if ($s === '') {
            return null;
        }
        return in_array($s, ['ja', 'j', 'x', 'true', 'wahr', 'yes', 'y'], true) || $wert === '1';
    }

    /** Freie Texte der Datei in die Felder der App übersetzen (Art, Name, Anrede, Rolle, Kunde/Lieferant). */
    public static function deuten(array $z, string $nur = ''): array
    {
        $d = $z;
        // „Firmen importieren“: Eine Spalte „Name“ ohne Firmenspalte ist der Firmenname (außer die Zeile ist ausdrücklich eine Person)
        $ausdruecklichPerson = (bool)preg_match('/person|privat/', self::schluessel((string)($d['art'] ?? '')));
        if ($nur === 'firma' && ($d['firmenname'] ?? '') === '' && ($d['name'] ?? '') !== '' && !$ausdruecklichPerson) {
            $d['firmenname'] = (string)$d['name'];
            $d['name'] = '';
        }
        if (($d['nachname'] ?? '') === '' && ($d['name'] ?? '') !== '') {
            $name = trim((string)$d['name']);
            if (($d['firmenname'] ?? '') === '' && in_array(self::schluessel((string)($d['art'] ?? '')), ['firma', 'unternehmen'], true)) {
                $d['firmenname'] = $name;
            } elseif (str_contains($name, ',')) {
                [$nach, $vor] = array_map('trim', explode(',', $name, 2));
                $d['nachname'] = $nach;
                $d['vorname'] = ($d['vorname'] ?? '') !== '' ? $d['vorname'] : $vor;
            } else {
                $teile = preg_split('/\s+/', $name) ?: [$name];
                $d['nachname'] = (string)array_pop($teile);
                $d['vorname'] = ($d['vorname'] ?? '') !== '' ? $d['vorname'] : implode(' ', $teile);
            }
        }
        $art = self::schluessel((string)($d['art'] ?? ''));
        $d['typ'] = match (true) {
            str_contains($art, 'firma') || str_contains($art, 'unternehmen') || str_contains($art, 'organisation') => 'firma',
            str_contains($art, 'person') || str_contains($art, 'privat') => 'person',
            ($d['nachname'] ?? '') === '' && ($d['firmenname'] ?? '') !== '' => 'firma',
            default => 'person',
        };
        $anrede = self::schluessel((string)($d['anrede'] ?? ''));
        $d['anrede'] = match ($anrede) { 'frau' => 'Frau', 'herr' => 'Herr', 'divers' => 'Divers', default => '' };

        $rolle = self::schluessel((string)($d['rolle'] ?? ''));
        // Debitor und Kreditor sind die neuen Namen für Kunde und Lieferant
        $rolle = ['debitor' => 'kunde', 'kreditor' => 'lieferant'][$rolle] ?? $rolle;
        $rollenSchluessel = '';
        foreach (Kontakte::ROLLEN as $schluessel => $bezeichnung) {
            if ($rolle !== '' && ($rolle === self::schluessel($schluessel) || $rolle === self::schluessel($bezeichnung))) {
                $rollenSchluessel = $schluessel;
            }
        }
        $d['kontakt_rolle'] = $rollenSchluessel;
        $d['rolle_unbekannt'] = $rolle !== '' && $rollenSchluessel === '' && !in_array($rolle, ['kunde', 'lieferant', 'partner'], true) ? (string)$d['rolle'] : '';
        $kunde = self::ja((string)($d['kunde'] ?? ''));
        $lieferant = self::ja((string)($d['lieferant'] ?? ''));
        $partner = self::ja((string)($d['partner'] ?? ''));
        // „Kunde“ und „Partner“ in der Spalte Rolle schalten das Kennzeichen ein
        if ($rolle === 'kunde') {
            $kunde = $kunde ?? true;
        } elseif ($rolle === 'lieferant') {
            $lieferant = $lieferant ?? true;
        } elseif ($rolle === 'partner') {
            $partner = $partner ?? true;
        }
        // Ohne Angabe gilt wie im Formular „Kunde“
        $d['kunde'] = $kunde === null && $lieferant === null && $partner === null ? 1 : (int)($kunde ?? false);
        $d['lieferant'] = (int)($lieferant ?? false);
        $d['partner'] = (int)($partner ?? false);
        if ($nur === 'firma' && $d['typ'] === 'firma') {
            // Nur die Firmendaten: Angaben zu Personen aus derselben Zeile werden nicht übernommen
            foreach (['anrede', 'vorname', 'nachname', 'position', 'mobil'] as $f) {
                $d[$f] = '';
            }
        }
        unset($d['name'], $d['art'], $d['rolle'], $d['nr']);
        return $d;
    }

    /** Merkmale zum Erkennen von Dubletten: E-Mail (falls vorhanden) und Name (bei Personen mit Firma). */
    private static function dublettenSchluessel(array $d): array
    {
        $schluessel = [];
        $email = mb_strtolower(trim((string)($d['email'] ?? '')));
        if ($email !== '') {
            $schluessel[] = 'mail:' . $email;
        }
        if ($d['typ'] === 'firma') {
            $schluessel[] = 'firma:' . mb_strtolower(trim((string)$d['firmenname']));
        } else {
            $schluessel[] = 'person:' . mb_strtolower(trim($d['vorname'] . ' ' . $d['nachname'])) . '|' . mb_strtolower(trim((string)($d['firmenname'] ?? '')));
        }
        return $schluessel;
    }

    /**
     * Vorschau: jede Zeile prüfen ($nur = „firma“: nur Firmen, „person“: nur Personen, leer: beides). Status „ok“ (wird importiert), „vorhanden“ (Dublette, wird übersprungen), „datum“ (vorhanden, bekommt nur das jüngere Datum des letzten Auftrags; „kontakt_id“) oder „fehler“ (mit Grund).
     * @return list<array{nr:int, status:string, grund:string, werte:array}>
     */
    public static function pruefen(Kontakte $kontakte, array $zeilen, string $nur = ''): array
    {
        $bekannt = [];
        $firmen = [];
        foreach ($kontakte->liste('', '', '', 100000) as $k) {
            foreach (self::dublettenSchluessel(['typ' => $k['typ'], 'firmenname' => $k['typ'] === 'firma' ? $k['firmenname'] : ($k['firma_name'] ?? ''),
                'vorname' => $k['vorname'], 'nachname' => $k['nachname'], 'email' => $k['email']]) as $schluessel) {
                $bekannt[$schluessel] = $k;
            }
            if ($k['typ'] === 'firma') {
                $firmen[mb_strtolower(trim((string)$k['firmenname']))] = true;
            }
        }
        $dateiFirmen = [];
        foreach ($nur === 'person' ? [] : $zeilen as $z) {
            if (self::deuten($z, $nur)['typ'] === 'firma' && trim((string)($z['firmenname'] ?? '')) !== '') {
                $dateiFirmen[mb_strtolower(trim((string)$z['firmenname']))] = true;
            }
        }
        // Steht ein Kunde mehrmals in der Datei (z. B. je Auftrag eine Zeile), zählt das jüngste Datum
        $juengstes = [];
        foreach ($zeilen as $z) {
            $datum = self::datum((string)($z['letzter_auftrag_am'] ?? ''));
            foreach ($datum === null || $datum > date('Y-m-d') ? [] : self::dublettenSchluessel(self::deuten($z, $nur) + ['vorname' => '', 'nachname' => '', 'firmenname' => '']) as $s) {
                $juengstes[$s] = max($juengstes[$s] ?? '', $datum);
            }
        }
        $aus = [];
        $inDatei = [];
        foreach ($zeilen as $z) {
            $nr = (int)$z['nr'];
            $d = self::deuten($z, $nur);
            $anzeige = ['typ' => $d['typ'], 'firmenname' => (string)($d['firmenname'] ?? ''), 'vorname' => (string)($d['vorname'] ?? ''), 'nachname' => (string)($d['nachname'] ?? ''),
                'email' => (string)($d['email'] ?? ''), 'ort' => (string)($d['ort'] ?? '')];
            try {
                if ($nur === 'firma' && $d['typ'] === 'person') {
                    throw new EingabeFehler('Das ist eine Person – bitte über „Kontakte importieren“ einlesen.');
                }
                if ($nur === 'person' && $d['typ'] === 'firma') {
                    throw new EingabeFehler('Das ist eine Firma – bitte über „Firmen importieren“ einlesen.');
                }
                if ($d['rolle_unbekannt'] !== '') {
                    throw new EingabeFehler('Rolle „' . $d['rolle_unbekannt'] . '“ ist unbekannt (erlaubt: ' . implode(', ', Kontakte::ROLLEN) . ').');
                }
                $pruefung = $d;
                $pruefung['firma_id'] = null; // Firma wird erst beim Import zugeordnet
                unset($pruefung['letzter_auftrag_am']); // eigene Prüfung unten: Ein unlesbares Datum hält den Kontakt nicht auf
                $kontakte->pruefen($pruefung);
                $schluessel = self::dublettenSchluessel($d);
                $angabe = trim((string)($d['letzter_auftrag_am'] ?? ''));
                $datum = self::datum($angabe);
                $hinweis = $angabe === '' || ($datum !== null && $datum <= date('Y-m-d')) ? ''
                    : 'Letzter Auftrag „' . $angabe . '“ ' . ($datum === null ? 'ist kein Datum' : 'liegt in der Zukunft') . ' und wird nicht übernommen';
                $d['letzter_auftrag_am'] = max(array_map(fn($s) => $juengstes[$s] ?? '', $schluessel));
                $inDateiDoppelt = array_filter($schluessel, fn($s) => isset($inDatei[$s])) !== [];
                // Name vor E-Mail: Eine Sammeladresse kann mehreren Kontakten gehören
                $da = array_values(array_filter(array_map(fn($s) => $bekannt[$s] ?? null, array_reverse($schluessel))))[0] ?? null;
                if (!$inDateiDoppelt && $da !== null && $d['letzter_auftrag_am'] > (string)$da['letzter_auftrag_am']) {
                    foreach ($schluessel as $s) {
                        $inDatei[$s] = true;
                    }
                    $aus[] = ['nr' => $nr, 'status' => 'datum', 'grund' => 'gibt es schon – letzter Auftrag wird ' . datumDe($d['letzter_auftrag_am']), 'kontakt_id' => (int)$da['id'], 'werte' => $anzeige + $d];
                    continue;
                }
                if ($inDateiDoppelt || array_filter($schluessel, fn($s) => isset($bekannt[$s])) !== []) {
                    $aus[] = ['nr' => $nr, 'status' => 'vorhanden', 'grund' => $inDateiDoppelt ? 'steht in der Datei doppelt' : 'gibt es schon', 'werte' => $anzeige + $d];
                    continue;
                }
                foreach ($schluessel as $s) {
                    $inDatei[$s] = true;
                }
                $grund = '';
                $firma = mb_strtolower(trim((string)($d['firmenname'] ?? '')));
                if ($d['typ'] === 'person' && $firma !== '' && !isset($firmen[$firma]) && !isset($dateiFirmen[$firma])) {
                    $grund = 'Firma „' . $d['firmenname'] . '“ gibt es nicht – ohne Firma anlegen';
                }
                $grund = implode('; ', array_filter([$grund, $hinweis]));
                $aus[] = ['nr' => $nr, 'status' => 'ok', 'grund' => $grund, 'werte' => $anzeige + $d];
            } catch (EingabeFehler $ex) {
                $aus[] = ['nr' => $nr, 'status' => 'fehler', 'grund' => $ex->getMessage(), 'werte' => $anzeige + $d];
            }
        }
        return $aus;
    }

    /** Legt die Zeilen mit Status „ok“ an und trägt bei „datum“ den letzten Auftrag nach (alles oder nichts, Firmen zuerst). Gibt die Anzahl der angelegten zurück. */
    public static function importieren(PDO $pdo, Kontakte $kontakte, array $geprueft): int
    {
        $anzahl = 0;
        $pdo->beginTransaction();
        try {
            foreach ($geprueft as $z) {
                if ($z['status'] === 'datum') {
                    $kontakte->auftragVermerken((int)$z['kontakt_id'], (string)$z['werte']['letzter_auftrag_am']);
                }
            }
            $firmenIds = [];
            foreach ($kontakte->liste('', 'firma', '', 100000) as $f) {
                $firmenIds[mb_strtolower(trim((string)$f['firmenname']))] = (int)$f['id'];
            }
            foreach (['firma', 'person'] as $typ) {
                foreach ($geprueft as $z) {
                    if ($z['status'] !== 'ok' || $z['werte']['typ'] !== $typ) {
                        continue;
                    }
                    $w = $z['werte'];
                    if ($typ === 'person') {
                        $w['firma_id'] = $firmenIds[mb_strtolower(trim((string)($w['firmenname'] ?? '')))] ?? null;
                        $w['firmenname'] = '';
                    }
                    $id = $kontakte->speichern(null, $w);
                    if ($typ === 'firma') {
                        $firmenIds[mb_strtolower(trim((string)$w['firmenname']))] = $id;
                    }
                    $anzahl++;
                }
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        return $anzahl;
    }
}
