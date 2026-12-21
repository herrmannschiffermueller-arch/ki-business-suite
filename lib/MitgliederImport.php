<?php
declare(strict_types=1);

/**
 * Import für die App „Mitglieder“ (Umstieg aus Excel oder einer anderen Vereinssoftware). Andere Formate als CSV
 * liest MitgliederDateien; sie münden in dieselben Zeilen. CSV: Trennzeichen Semikolon, Komma oder Tabulator (aus der Kopfzeile erkannt), UTF-8 (mit oder ohne BOM) oder
 * Windows-1252. Spalten werden über die Kopfzeile zugeordnet; Pflicht ist der Nachname (oder ein Name, der sich in
 * Vor- und Nachname teilen lässt). Der CSV-Export der App lässt sich wieder einlesen.
 * Ablauf: lesen() → pruefen() (Vorschau mit Status je Zeile) → importieren() (nur Zeilen mit Status „ok“).
 */
final class MitgliederImport
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ZEILEN = 3000;

    /** Erkannte Spaltennamen (klein, ohne Leer- und Sonderzeichen, Umlaute ausgeschrieben) => Feld */
    private const SPALTEN = [
        'mitgliedsnummer' => 'nummer', 'mitgliedsnr' => 'nummer', 'mitgliednr' => 'nummer', 'nummer' => 'nummer', 'nr' => 'nummer', 'mglnr' => 'nummer',
        'anrede' => 'anrede',
        'vorname' => 'vorname',
        'nachname' => 'nachname', 'familienname' => 'nachname', 'name' => 'name',
        'geburtsdatum' => 'geburtsdatum', 'geburtstag' => 'geburtsdatum', 'geboren' => 'geburtsdatum', 'gebdatum' => 'geburtsdatum',
        'email' => 'email', 'emailadresse' => 'email', 'mail' => 'email',
        'telefon' => 'telefon', 'tel' => 'telefon', 'telefonnummer' => 'telefon', 'mobil' => 'telefon', 'handy' => 'telefon',
        'strasse' => 'strasse', 'strassehausnummer' => 'strasse', 'strasseundhausnummer' => 'strasse', 'anschrift' => 'strasse', 'adresse' => 'strasse',
        'plz' => 'plz', 'postleitzahl' => 'plz',
        'ort' => 'ort', 'wohnort' => 'ort', 'stadt' => 'ort',
        'mitgliedsart' => 'art', 'art' => 'art', 'mitgliedschaft' => 'art', 'status' => 'art',
        'eintritt' => 'eintritt', 'eintrittsdatum' => 'eintritt', 'mitgliedseit' => 'eintritt',
        'austritt' => 'austritt', 'austrittsdatum' => 'austritt',
        'beitrag' => 'beitrag', 'mitgliedsbeitrag' => 'beitrag', 'betrag' => 'beitrag',
        'turnus' => 'turnus', 'zahlungsrhythmus' => 'turnus', 'intervall' => 'turnus', 'zahlweise' => 'turnus',
        'zahlart' => 'zahlart', 'zahlungsart' => 'zahlart',
        'iban' => 'iban',
        'mandatsreferenz' => 'mandat', 'mandat' => 'mandat', 'sepamandat' => 'mandat',
        'notiz' => 'notiz', 'bemerkung' => 'notiz', 'anmerkung' => 'notiz', 'kommentar' => 'notiz',
    ];

    /** Spaltenköpfe der Vorlage (gleich dem CSV-Export der App). */
    public const VORLAGE = "Mitgliedsnummer;Anrede;Vorname;Nachname;Geburtsdatum;E-Mail;Telefon;Straße;PLZ;Ort;Mitgliedsart;Eintritt;Austritt;Beitrag;Turnus;Zahlart;IBAN;Mandatsreferenz\r\n"
        . ";Frau;Erika;Muster;05.03.1980;erika@example.de;0981 12345;Hauptstraße 1;91541;Rothenburg;Aktives Mitglied;01.01.2020;;60,00;jährlich;SEPA-Lastschrift;DE02120300000000202051;M-0001\r\n"
        . ";Herr;Max;Beispiel;12.07.2010;;;Am Markt 2;91541;Rothenburg;Jugendmitglied;01.09.2022;;2,50;monatlich;Überweisung;;\r\n";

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
        return self::ausTabelle(self::csvTabelle($inhalt), 1);
    }

    /** CSV-Text als Tabelle (Zeilennummer => Zellen); auch vom Import der Mitarbeiter genutzt. */
    public static function csvTabelle(string $inhalt): array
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
        $tabelle = [];
        $nr = 0;
        while (($felder = fgetcsv($h, null, $trenner, '"', '')) !== false) {
            $tabelle[++$nr] = $felder;
        }
        fclose($h);
        return $tabelle;
    }

    /** Spaltennummer => Feld, aus den Zellen einer Kopfzeile. */
    private static function zuordnung(array $kopf): array
    {
        $zuordnung = [];
        foreach ($kopf as $i => $name) {
            $s = self::schluessel((string)$name);
            if (isset(self::SPALTEN[$s]) && !in_array(self::SPALTEN[$s], $zuordnung, true)) {
                $zuordnung[$i] = self::SPALTEN[$s];
            }
        }
        return $zuordnung;
    }

    /** Felder, die eine Kopfzeile benennt; leer, wenn sie keine ist (ohne „Nachname“ bzw. „Name“). @return list<string> */
    public static function kopfFelder(array $kopf): array
    {
        $felder = array_values(self::zuordnung($kopf));
        return in_array('nachname', $felder, true) || in_array('name', $felder, true) ? $felder : [];
    }

    /**
     * Zeilen einer Tabelle (Zeilennummer => Zellen); die Zeile $kopf nennt die Spalten.
     * @return array{zeilen: list<array<string,string>>, spalten: list<string>}
     */
    public static function ausTabelle(array $tabelle, int $kopf): array
    {
        if (self::kopfFelder($tabelle[$kopf] ?? []) === []) {
            throw new EingabeFehler('In der Kopfzeile fehlt die Spalte „Nachname“ (oder „Name“). Am besten die Vorlage verwenden.');
        }
        $zuordnung = self::zuordnung($tabelle[$kopf]);
        $zeilen = [];
        foreach ($tabelle as $nr => $felder) {
            if ($nr <= $kopf || $felder === [null] || implode('', array_map('trim', array_map('strval', $felder))) === '') {
                continue;
            }
            if (count($zeilen) >= self::MAX_ZEILEN) {
                throw new EingabeFehler('Die Datei hat mehr als ' . self::MAX_ZEILEN . ' Mitglieder – bitte aufteilen.');
            }
            $z = ['nr' => (string)$nr];
            foreach ($zuordnung as $i => $feld) {
                // Hochkomma vor = + - @ stammt aus dem CSV-Export (Schutz vor Formeln) und wird entfernt
                $z[$feld] = (string)preg_replace("/^'(?=[=+\\-@])/", '', trim((string)($felder[$i] ?? '')));
            }
            $zeilen[] = $z;
        }
        if ($zeilen === []) {
            throw new EingabeFehler('Die Datei enthält keine Mitglieder (nur die Kopfzeile).');
        }
        return ['zeilen' => $zeilen, 'spalten' => array_values(array_unique($zuordnung))];
    }

    /** Freie Texte der Datei in die Schlüssel der App übersetzen (Mitgliedsart, Turnus, Zahlart, Anrede, Name). */
    public static function deuten(array $z): array
    {
        $d = $z;
        if (($d['nachname'] ?? '') === '' && ($d['name'] ?? '') !== '') {
            $name = trim((string)$d['name']);
            if (str_contains($name, ',')) {
                [$nach, $vor] = array_map('trim', explode(',', $name, 2));
            } else {
                $teile = preg_split('/\s+/', $name) ?: [$name];
                $nach = (string)array_pop($teile);
                $vor = implode(' ', $teile);
            }
            $d['nachname'] = $nach;
            $d['vorname'] = ($d['vorname'] ?? '') !== '' ? $d['vorname'] : $vor;
        }
        unset($d['name'], $d['nr']);
        $art = self::schluessel((string)($d['art'] ?? ''));
        $d['art'] = match (true) {
            $art === '' => 'aktiv',
            str_contains($art, 'ehren') => 'ehren',
            str_contains($art, 'jugend') || str_contains($art, 'kind') || str_contains($art, 'schueler') => 'jugend',
            str_contains($art, 'foerder') || str_contains($art, 'unterstuetz') => 'foerder',
            str_contains($art, 'passiv') => 'passiv',
            str_contains($art, 'aktiv') || str_contains($art, 'ordentlich') || str_contains($art, 'erwachsen') || str_contains($art, 'vollmitglied') => 'aktiv',
            default => 'unbekannt:' . $d['art'],
        };
        $turnus = self::schluessel((string)($d['turnus'] ?? ''));
        $d['turnus'] = match (true) {
            $turnus === '' => 'jaehrlich',
            str_contains($turnus, 'halb') => 'halbjaehrlich',
            str_contains($turnus, 'viertel') || str_contains($turnus, 'quartal') => 'vierteljaehrlich',
            str_contains($turnus, 'monat') => 'monatlich',
            str_contains($turnus, 'jaehr') || str_contains($turnus, 'jahr') => 'jaehrlich',
            default => 'unbekannt:' . $d['turnus'],
        };
        $zahlart = self::schluessel((string)($d['zahlart'] ?? ''));
        $d['zahlart'] = match (true) {
            $zahlart === '' => ($d['iban'] ?? '') !== '' && ($d['mandat'] ?? '') !== '' ? 'lastschrift' : 'ueberweisung',
            str_contains($zahlart, 'lastschrift') || str_contains($zahlart, 'sepa') || str_contains($zahlart, 'einzug') || str_contains($zahlart, 'abbuchung') => 'lastschrift',
            str_contains($zahlart, 'bar') => 'bar',
            str_contains($zahlart, 'ueberweis') || str_contains($zahlart, 'rechnung') => 'ueberweisung',
            default => 'unbekannt:' . $d['zahlart'],
        };
        $anrede = self::schluessel((string)($d['anrede'] ?? ''));
        $d['anrede'] = match ($anrede) { 'frau' => 'Frau', 'herr' => 'Herr', 'divers' => 'Divers', default => '' };
        $d['beitrag'] = trim(str_replace(['€', 'EUR', 'eur'], '', (string)($d['beitrag'] ?? '')));
        return $d;
    }

    /**
     * Vorschau: jede Zeile prüfen. Status „ok“ (wird importiert), „vorhanden“ (Mitgliedsnummer schon vergeben,
     * wird übersprungen) oder „fehler“ (mit Grund).
     * @return list<array{nr:int, status:string, grund:string, werte:array}>
     */
    public static function pruefen(Mitglieder $mitglieder, array $zeilen): array
    {
        $aus = [];
        $nummernDatei = [];
        foreach ($zeilen as $z) {
            $nr = (int)$z['nr'];
            try {
                $d = self::deuten($z);
                foreach (['art' => 'Mitgliedsart', 'turnus' => 'Turnus', 'zahlart' => 'Zahlart'] as $feld => $name) {
                    if (str_starts_with((string)$d[$feld], 'unbekannt:')) {
                        throw new EingabeFehler($name . ' „' . substr((string)$d[$feld], 10) . '“ ist unbekannt.');
                    }
                }
                $werte = Mitglieder::werte($mitglieder->mitStandardbeitrag($d));
                $nummer = (string)$werte['nummer'];
                if ($nummer !== '' && isset($nummernDatei[$nummer])) {
                    throw new EingabeFehler("Die Mitgliedsnummer „{$nummer}“ steht doppelt in der Datei.");
                }
                if ($nummer !== '') {
                    $nummernDatei[$nummer] = true;
                }
                if ($nummer !== '' && $mitglieder->nummerVergeben($nummer)) {
                    $aus[] = ['nr' => $nr, 'status' => 'vorhanden', 'grund' => "Mitgliedsnummer {$nummer} gibt es schon", 'werte' => $werte];
                    continue;
                }
                $aus[] = ['nr' => $nr, 'status' => 'ok', 'grund' => '', 'werte' => $werte];
            } catch (EingabeFehler $ex) {
                $aus[] = ['nr' => $nr, 'status' => 'fehler', 'grund' => $ex->getMessage(),
                    'werte' => ['nachname' => (string)($z['nachname'] ?? $z['name'] ?? ''), 'vorname' => (string)($z['vorname'] ?? ''), 'nummer' => (string)($z['nummer'] ?? '')]];
            }
        }
        return $aus;
    }

    /** Legt die Zeilen mit Status „ok“ an (alles oder nichts). Mitglieder ohne Nummer bekommen die nächste freie. Gibt die Anzahl zurück. */
    public static function importieren(PDO $pdo, Mitglieder $mitglieder, array $geprueft): int
    {
        $anzahl = 0;
        $pdo->beginTransaction();
        try {
            foreach ($geprueft as $z) {
                if ($z['status'] !== 'ok') {
                    continue;
                }
                $w = $z['werte'];
                $w['beitrag'] = Geld::format((int)$w['beitrag']);
                $mitglieder->speichern(null, $w);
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
