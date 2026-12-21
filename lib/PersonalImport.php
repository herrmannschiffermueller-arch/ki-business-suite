<?php
declare(strict_types=1);

/**
 * Import für die App „Personal“: Mitarbeiter aus einer Liste anlegen (CSV, Excel, Word, PDF, Foto – die Dateien liest
 * PersonalDateien, sie münden in dieselben Zeilen). Spalten werden über die Kopfzeile zugeordnet; Pflicht ist der
 * Nachname (oder ein Name, der sich in Vor- und Nachname teilen lässt). Der CSV-Export der App lässt sich wieder einlesen.
 * Ablauf: lesen() → pruefen() (Vorschau mit Status je Zeile) → importieren() (nur Zeilen mit Status „ok“).
 * Geprüft wird mit denselben Regeln wie im Formular (Personal::mitarbeiterPruefen).
 */
final class PersonalImport
{
    public const MAX_ZEILEN = 1000;

    /** Erkannte Spaltennamen (klein, ohne Leer- und Sonderzeichen, Umlaute ausgeschrieben) => Feld */
    private const SPALTEN = [
        'personalnummer' => 'nummer', 'personalnr' => 'nummer', 'persnr' => 'nummer', 'pnr' => 'nummer', 'mitarbeiternummer' => 'nummer',
        'mitarbeiternr' => 'nummer', 'nummer' => 'nummer',
        'vorname' => 'vorname',
        'nachname' => 'nachname', 'familienname' => 'nachname', 'name' => 'name', 'mitarbeiter' => 'name', 'mitarbeitername' => 'name',
        'geburtsdatum' => 'geburtsdatum', 'geburtstag' => 'geburtsdatum', 'geboren' => 'geburtsdatum', 'gebdatum' => 'geburtsdatum',
        'email' => 'email', 'emailadresse' => 'email', 'mail' => 'email',
        'telefon' => 'telefon', 'tel' => 'telefon', 'telefonnummer' => 'telefon', 'mobil' => 'telefon', 'handy' => 'telefon',
        'strasse' => 'strasse', 'strassehausnummer' => 'strasse', 'strasseundhausnummer' => 'strasse', 'anschrift' => 'strasse', 'adresse' => 'strasse',
        'plz' => 'plz', 'postleitzahl' => 'plz',
        'ort' => 'ort', 'wohnort' => 'ort', 'stadt' => 'ort',
        'iban' => 'iban',
        'position' => 'position', 'funktion' => 'position', 'stelle' => 'position', 'taetigkeit' => 'position', 'berufsbezeichnung' => 'position', 'jobtitel' => 'position',
        'abteilung' => 'abteilung', 'bereich' => 'abteilung', 'team' => 'abteilung',
        'vertragsart' => 'vertragsart', 'beschaeftigungsart' => 'vertragsart', 'anstellungsart' => 'vertragsart', 'vertrag' => 'vertragsart',
        'wochenstunden' => 'wochenstunden', 'stundenprowoche' => 'wochenstunden', 'arbeitszeit' => 'wochenstunden',
        'arbeitstage' => 'arbeitstage',
        'urlaubstage' => 'urlaubstage', 'urlaub' => 'urlaubstage', 'urlaubsanspruch' => 'urlaubstage', 'jahresurlaub' => 'urlaubstage',
        'eintritt' => 'eintritt', 'eintrittsdatum' => 'eintritt', 'eintrittam' => 'eintritt', 'einstellungsdatum' => 'eintritt', 'beschaeftigtseit' => 'eintritt',
        'probezeitbis' => 'probezeit_bis', 'probezeit' => 'probezeit_bis', 'probezeitende' => 'probezeit_bis',
        'befristetbis' => 'vertrag_bis', 'vertragsende' => 'vertrag_bis', 'befristungbis' => 'vertrag_bis', 'vertragbis' => 'vertrag_bis',
        'austritt' => 'austritt', 'austrittsdatum' => 'austritt', 'ausgeschiedenam' => 'austritt',
        'gehalt' => 'gehalt', 'bruttogehalt' => 'gehalt', 'brutto' => 'gehalt', 'monatsgehalt' => 'gehalt', 'verguetung' => 'gehalt',
        'notiz' => 'notiz', 'bemerkung' => 'notiz', 'anmerkung' => 'notiz', 'kommentar' => 'notiz',
    ];

    /** Spaltenköpfe der Vorlage (wie der CSV-Export, dazu IBAN und Bruttogehalt). */
    public const VORLAGE = "Personalnummer;Vorname;Nachname;Geburtsdatum;E-Mail;Telefon;Straße;PLZ;Ort;IBAN;Position;Abteilung;Vertragsart;Wochenstunden;Arbeitstage;Urlaubstage;Eintritt;Probezeit bis;Befristet bis;Austritt;Bruttogehalt\r\n"
        . ";Erika;Muster;05.03.1985;erika@example.de;0981 12345;Hauptstraße 1;91541;Rothenburg;DE02120300000000202051;Buchhaltung;Verwaltung;Unbefristet;40;Mo Di Mi Do Fr;30;01.04.2020;;;;3200,00\r\n"
        . ";Max;Beispiel;12.07.2001;;;Am Markt 2;91541;Rothenburg;;Auszubildender;Verkauf;Azubi;38,5;Mo Di Mi Do Fr;28;01.09.2025;;31.08.2028;;1100,00\r\n";

    private static function schluessel(string $text): string
    {
        return (string)preg_replace('/[^a-z]/', '', strtr(mb_strtolower(trim($text)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']));
    }

    /**
     * Liest eine CSV-Datei. @return array{zeilen: list<array<string,string>>, spalten: list<string>}
     * (je Zeile die erkannten Felder als Text plus „nr“ = Zeilennummer in der Datei)
     */
    public static function lesen(string $inhalt): array
    {
        return self::ausTabelle(MitgliederImport::csvTabelle($inhalt), 1);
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
                throw new EingabeFehler('Die Datei hat mehr als ' . self::MAX_ZEILEN . ' Mitarbeiter – bitte aufteilen.');
            }
            $z = ['nr' => (string)$nr];
            foreach ($zuordnung as $i => $feld) {
                // Hochkomma vor = + - @ stammt aus dem CSV-Export (Schutz vor Formeln) und wird entfernt
                $z[$feld] = (string)preg_replace("/^'(?=[=+\\-@])/", '', trim((string)($felder[$i] ?? '')));
            }
            $zeilen[] = $z;
        }
        if ($zeilen === []) {
            throw new EingabeFehler('Die Datei enthält keine Mitarbeiter (nur die Kopfzeile).');
        }
        return ['zeilen' => $zeilen, 'spalten' => array_values(array_unique($zuordnung))];
    }

    /** Datum aus „TT.MM.JJJJ“ oder „JJJJ-MM-TT“ als JJJJ-MM-TT; leer = ''. */
    private static function datum(string $wert, string $bezeichnung): string
    {
        $wert = trim($wert);
        if ($wert === '') {
            return '';
        }
        foreach (['Y-m-d', 'd.m.Y', 'j.n.Y'] as $format) {
            $d = DateTimeImmutable::createFromFormat('!' . $format, $wert);
            if ($d !== false && $d->format($format) === $wert) {
                return $d->format('Y-m-d');
            }
        }
        throw new EingabeFehler("„{$bezeichnung}“ ist kein gültiges Datum (erwartet: TT.MM.JJJJ).");
    }

    /** Arbeitstage aus „Mo Di Mi“, „Mo-Fr“ oder „Mo, Mi, Fr“ (leer = Montag bis Freitag). @return list<int> */
    private static function arbeitstage(string $text): array
    {
        $kurz = ['mo' => 1, 'di' => 2, 'mi' => 3, 'do' => 4, 'fr' => 5, 'sa' => 6, 'so' => 7];
        $t = mb_strtolower(trim($text));
        if ($t === '') {
            return [1, 2, 3, 4, 5];
        }
        $tage = [];
        if (preg_match('/^(mo|di|mi|do|fr|sa|so)\s*(?:-|–|bis)\s*(mo|di|mi|do|fr|sa|so)$/u', $t, $m) && $kurz[$m[1]] <= $kurz[$m[2]]) {
            $tage = range($kurz[$m[1]], $kurz[$m[2]]);
        } else {
            preg_match_all('/\b(mo|di|mi|do|fr|sa|so)[a-z]*\b/u', $t, $m);
            foreach ($m[1] as $k) {
                $tage[] = $kurz[$k];
            }
        }
        $tage = array_values(array_unique($tage));
        sort($tage);
        if ($tage === []) {
            throw new EingabeFehler('Die Arbeitstage „' . trim($text) . '“ sind nicht lesbar (z. B. „Mo Di Mi Do Fr“ oder „Mo-Fr“).');
        }
        return $tage;
    }

    /**
     * Freie Texte der Datei in die Angaben des Formulars übersetzen (Name, Vertragsart, Zahlen, Datum) und Lücken füllen:
     * Wochenstunden 40, Urlaubstage aus den Einstellungen, Arbeitstage Montag bis Freitag, Eintritt heute.
     * @param array{urlaubstage:int} $einstellungen
     * @return array{0: array<string,mixed>, 1: list<string>} Angaben und Hinweise auf gesetzte Vorgaben
     */
    public static function deuten(array $z, array $einstellungen, ?string $heute = null): array
    {
        $d = $z;
        $hinweise = [];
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
        $d['personalnummer'] = trim((string)($d['nummer'] ?? ''));
        unset($d['nummer']);
        foreach (['geburtsdatum' => 'Geburtsdatum', 'eintritt' => 'Eintritt', 'probezeit_bis' => 'Probezeit bis', 'vertrag_bis' => 'Befristet bis', 'austritt' => 'Austritt'] as $feld => $name) {
            $d[$feld] = self::datum((string)($d[$feld] ?? ''), $name);
        }
        if ($d['eintritt'] === '') {
            $d['eintritt'] = $heute ?? date('Y-m-d');
            $hinweise[] = 'Eintritt fehlte: heute gesetzt';
        }
        $art = self::schluessel((string)($d['vertragsart'] ?? ''));
        $d['vertragsart'] = match (true) {
            // Vollzeit und Teilzeit sagen nichts über die Befristung: dann gilt wie bei leerer Angabe „befristet“ nur mit Enddatum
            $art === '' || $art === 'vollzeit' || $art === 'teilzeit' => $d['vertrag_bis'] !== '' ? 'befristet' : 'unbefristet',
            str_contains($art, 'unbefrist') || str_contains($art, 'festanstellung') => 'unbefristet',
            str_contains($art, 'befrist') => 'befristet',
            str_contains($art, 'mini') || str_contains($art, 'geringfuegig') || str_contains($art, 'euro') => 'minijob',
            str_contains($art, 'werkstud') => 'werkstudent',
            str_contains($art, 'azubi') || str_contains($art, 'ausbild') || str_contains($art, 'auszubild') || str_contains($art, 'lehrling') => 'azubi',
            str_contains($art, 'praktik') => 'praktikum',
            default => 'unbekannt:' . $d['vertragsart'],
        };
        $stunden = trim((string)preg_replace('/[^\d,.]/', '', (string)($d['wochenstunden'] ?? '')));
        $d['wochenstunden'] = $stunden !== '' ? $stunden : '40';
        $urlaub = trim((string)preg_replace('/[^\d]/', '', explode(',', (string)($d['urlaubstage'] ?? ''))[0]));
        $d['urlaubstage'] = $urlaub !== '' ? $urlaub : (string)$einstellungen['urlaubstage'];
        $d['arbeitstage'] = self::arbeitstage((string)($d['arbeitstage'] ?? ''));
        $d['gehalt'] = trim(str_replace(['€', 'EUR', 'eur'], '', (string)($d['gehalt'] ?? '')));
        return [$d, $hinweise];
    }

    /**
     * Vorschau: jede Zeile prüfen. Status „ok“ (wird importiert, evtl. mit Hinweis auf gesetzte Vorgaben), „vorhanden“
     * (Personalnummer vergeben oder Mitarbeiter mit gleichem Namen und Geburtsdatum gibt es schon, wird übersprungen) oder
     * „fehler“ (mit Grund).
     * @return list<array{nr:int, status:string, grund:string, werte:array}>
     */
    public static function pruefen(Personal $personal, array $zeilen): array
    {
        $einstellungen = $personal->einstellungen();
        $bekannt = [];
        foreach ($personal->mitarbeiterListe('') as $m) {
            $bekannt[mb_strtolower(trim($m['vorname'] . ' ' . $m['nachname']))][] = (string)$m['geburtsdatum'];
        }
        $aus = [];
        $nummernDatei = [];
        foreach ($zeilen as $z) {
            $nr = (int)$z['nr'];
            try {
                [$d, $hinweise] = self::deuten($z, $einstellungen);
                if (str_starts_with((string)$d['vertragsart'], 'unbekannt:')) {
                    throw new EingabeFehler('Die Vertragsart „' . substr((string)$d['vertragsart'], 10) . '“ ist unbekannt (möglich: ' . implode(', ', Personal::VERTRAGSARTEN) . ').');
                }
                $nummer = (string)$d['personalnummer'];
                if ($nummer !== '' && isset($nummernDatei[$nummer])) {
                    throw new EingabeFehler("Die Personalnummer „{$nummer}“ steht doppelt in der Datei.");
                }
                if ($nummer !== '') {
                    $nummernDatei[$nummer] = true;
                }
                if ($nummer !== '' && $personal->personalnummerVergeben($nummer)) {
                    $aus[] = ['nr' => $nr, 'status' => 'vorhanden', 'grund' => "Personalnummer {$nummer} gibt es schon", 'werte' => $d];
                    continue;
                }
                $personal->mitarbeiterPruefen($d);
                $schluessel = mb_strtolower(trim($d['vorname'] . ' ' . $d['nachname']));
                foreach ($bekannt[$schluessel] ?? [] as $geburt) {
                    if ($geburt === '' || $d['geburtsdatum'] === '' || $geburt === $d['geburtsdatum']) {
                        $aus[] = ['nr' => $nr, 'status' => 'vorhanden', 'grund' => 'Ein Mitarbeiter mit diesem Namen ist schon angelegt', 'werte' => $d];
                        continue 2;
                    }
                }
                $aus[] = ['nr' => $nr, 'status' => 'ok', 'grund' => implode('; ', $hinweise), 'werte' => $d];
            } catch (EingabeFehler $ex) {
                $aus[] = ['nr' => $nr, 'status' => 'fehler', 'grund' => $ex->getMessage(),
                    'werte' => ['nachname' => (string)($z['nachname'] ?? $z['name'] ?? ''), 'vorname' => (string)($z['vorname'] ?? ''), 'personalnummer' => (string)($z['nummer'] ?? '')]];
            }
        }
        return $aus;
    }

    /**
     * Legt die Zeilen mit Status „ok“ an (alles oder nichts). Mitarbeiter ohne Personalnummer bekommen die nächste freie.
     * Eigene Workflows („Mitarbeiter angelegt“) werden hier bewusst nicht ausgelöst: Ein Import bestehender Belegschaft
     * soll keine Willkommensmails oder Aufgaben für alle erzeugen. Gibt die Anzahl zurück.
     */
    public static function importieren(PDO $pdo, Personal $personal, array $geprueft): int
    {
        $anzahl = 0;
        $pdo->beginTransaction();
        try {
            foreach ($geprueft as $z) {
                if ($z['status'] !== 'ok') {
                    continue;
                }
                $personal->mitarbeiterSpeichern(null, $z['werte']);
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
