<?php
declare(strict_types=1);

/**
 * App „Personal“: Mitarbeiterstamm, Urlaub und Abwesenheiten, monatliche Lohnbuchung, Fristen.
 *
 * - Mitarbeiter: Stammdaten (Namen, Anschrift, IBAN, Gehalt usw. verschlüsselt), Arbeitstage der Woche, Jahresurlaub,
 *   Ein- und Austritt, Probezeit, befristetes Vertragsende, optional mit einem Benutzer der Suite verknüpft.
 * - Abwesenheiten: Urlaub, Krankheit usw. von–bis mit halben Tagen; gezählt werden Arbeitstage des Mitarbeiters ohne
 *   gesetzliche Feiertage des eingestellten Bundeslands. Mitglieder (verknüpfter Benutzer) beantragen Urlaub, Sonderurlaub,
 *   Fortbildung und Überstundenabbau; Administratoren genehmigen oder lehnen ab (mit Mail) und tragen alles direkt ein.
 * - Urlaubskonto je Jahr: Anspruch anteilig nach vollen Beschäftigungsmonaten (§ 5 BUrlG, ab halbem Tag aufgerundet),
 *   genehmigt, beantragt, Rest. Kein automatischer Übertrag ins Folgejahr.
 * - Lohn: Werte aus der externen Lohnabrechnung je Mitarbeiter und Monat (Brutto, Lohnsteuer inkl. Soli/KiSt,
 *   SV-Arbeitnehmer- und -Arbeitgeberanteil), Netto = Brutto − Lohnsteuer − SV-AN. Ist die FIBU freigeschaltet, wird zum
 *   Monatsletzten gebucht: doppelte Buchführung Gehälter + gesetzliche soziale Aufwendungen an Verbindlichkeiten
 *   Lohnsteuer, soziale Sicherheit und Lohn/Gehalt; EÜR als Ausgabe „Personalkosten“ (Brutto + SV-AG, ohne USt).
 *   Ändern storniert und bucht neu, Löschen storniert.
 * - Fristen: Probezeitende, Vertragsende, Geburtstage, runde Dienstjubiläen und „gültig bis“ von Dokumenten.
 */
final class Personal
{
    public const VERTRAGSARTEN = ['unbefristet' => 'Unbefristet', 'befristet' => 'Befristet', 'minijob' => 'Minijob',
        'werkstudent' => 'Werkstudent', 'azubi' => 'Auszubildende/r', 'praktikum' => 'Praktikum'];
    public const ARTEN = ['urlaub' => 'Urlaub', 'krank' => 'Krankheit', 'kind_krank' => 'Kind krank', 'sonderurlaub' => 'Sonderurlaub',
        'fortbildung' => 'Fortbildung', 'unbezahlt' => 'Unbezahlter Urlaub', 'ueberstunden' => 'Überstundenabbau'];
    /** Arten, die ein Mitarbeiter selbst beantragen darf (Krankheit trägt der Administrator ein). */
    public const ANTRAGS_ARTEN = ['urlaub', 'sonderurlaub', 'fortbildung', 'ueberstunden'];
    public const STATUS = ['beantragt' => 'Beantragt', 'genehmigt' => 'Genehmigt', 'abgelehnt' => 'Abgelehnt', 'storniert' => 'Storniert'];
    public const WOCHENTAGE = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];
    public const BUNDESLAENDER = ['BW' => 'Baden-Württemberg', 'BY' => 'Bayern', 'BE' => 'Berlin', 'BB' => 'Brandenburg', 'HB' => 'Bremen',
        'HH' => 'Hamburg', 'HE' => 'Hessen', 'MV' => 'Mecklenburg-Vorpommern', 'NI' => 'Niedersachsen', 'NW' => 'Nordrhein-Westfalen',
        'RP' => 'Rheinland-Pfalz', 'SL' => 'Saarland', 'SN' => 'Sachsen', 'ST' => 'Sachsen-Anhalt', 'SH' => 'Schleswig-Holstein', 'TH' => 'Thüringen'];
    public const STANDARD = ['bundesland' => 'BY', 'urlaubstage' => 30, 'euer_konto_id' => null, 'frist_tage' => 30];
    /** Spalten des Mitarbeiterstamms, die verschlüsselt gespeichert werden. */
    private const TEXTE = ['vorname', 'nachname', 'email', 'telefon', 'strasse', 'plz', 'ort', 'iban', 'position', 'abteilung', 'gehalt', 'notiz'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Einstellungen ----------

    /** @return array{bundesland:string, urlaubstage:int, euer_konto_id:?int, frist_tage:int} */
    public function einstellungen(): array
    {
        $stmt = $this->pdo->prepare('SELECT bundesland, urlaubstage, euer_konto_id, frist_tage FROM kbs_personal_einstellungen WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $z = $stmt->fetch();
        if (!$z) {
            return self::STANDARD;
        }
        return ['bundesland' => (string)$z['bundesland'], 'urlaubstage' => (int)$z['urlaubstage'],
            'euer_konto_id' => $z['euer_konto_id'] !== null ? (int)$z['euer_konto_id'] : null, 'frist_tage' => (int)$z['frist_tage']];
    }

    public function einstellungenSpeichern(array $d): void
    {
        $land = (string)($d['bundesland'] ?? '');
        if (!isset(self::BUNDESLAENDER[$land])) {
            throw new EingabeFehler('Bitte das Bundesland wählen (bestimmt die gesetzlichen Feiertage).');
        }
        $urlaub = self::ganzeZahl($d['urlaubstage'] ?? '', 'Urlaubstage', 0, 60);
        $frist = self::ganzeZahl($d['frist_tage'] ?? '', 'Vorlauf für Fristen', 1, 365);
        $konto = (int)($d['euer_konto_id'] ?? 0);
        if ($konto > 0 && (new Euer($this->pdo, $this->orgId))->konto($konto) === null) {
            throw new EingabeFehler('Das gewählte Konto der EÜR gibt es nicht.');
        }
        $this->pdo->prepare('INSERT INTO kbs_personal_einstellungen (org_id, bundesland, urlaubstage, euer_konto_id, frist_tage) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE bundesland = VALUES(bundesland), urlaubstage = VALUES(urlaubstage), euer_konto_id = VALUES(euer_konto_id), frist_tage = VALUES(frist_tage)')
            ->execute([$this->orgId, $land, $urlaub, $konto > 0 ? $konto : null, $frist]);
    }

    private static function ganzeZahl(mixed $wert, string $name, int $min, int $max): int
    {
        $t = trim((string)$wert);
        if (!preg_match('/^\d{1,4}$/', $t) || (int)$t < $min || (int)$t > $max) {
            throw new EingabeFehler("„{$name}“ muss eine ganze Zahl zwischen {$min} und {$max} sein.");
        }
        return (int)$t;
    }

    // ---------- Feiertage und Arbeitstage ----------

    /** Ostersonntag (gregorianisch, Algorithmus nach Meeus/Jones/Butcher). */
    public static function ostersonntag(int $jahr): DateTimeImmutable
    {
        $a = $jahr % 19;
        $b = intdiv($jahr, 100);
        $c = $jahr % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $monat = intdiv($h + $l - 7 * $m + 114, 31);
        $tag = (($h + $l - 7 * $m + 114) % 31) + 1;
        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $jahr, $monat, $tag));
    }

    /**
     * Gesetzliche Feiertage eines Bundeslands: ['JJJJ-MM-TT' => Name]. Mariä Himmelfahrt zählt in Bayern mit (gilt dort in
     * den meisten Gemeinden); nur örtlich geltende Feiertage (Fronleichnam in Teilen Sachsens und Thüringens, Augsburger
     * Friedensfest) fehlen.
     */
    public static function feiertage(int $jahr, string $land): array
    {
        $o = self::ostersonntag($jahr);
        $os = fn(int $tage) => $o->modify(($tage >= 0 ? '+' : '') . $tage . ' days')->format('Y-m-d');
        $f = [
            "$jahr-01-01" => 'Neujahr', $os(-2) => 'Karfreitag', $os(1) => 'Ostermontag', "$jahr-05-01" => 'Tag der Arbeit',
            $os(39) => 'Christi Himmelfahrt', $os(50) => 'Pfingstmontag', "$jahr-10-03" => 'Tag der Deutschen Einheit',
            "$jahr-12-25" => '1. Weihnachtstag', "$jahr-12-26" => '2. Weihnachtstag',
        ];
        $in = fn(string ...$laender) => in_array($land, $laender, true);
        if ($in('BW', 'BY', 'ST')) {
            $f["$jahr-01-06"] = 'Heilige Drei Könige';
        }
        if ($in('BE') && $jahr >= 2019 || $in('MV') && $jahr >= 2023) {
            $f["$jahr-03-08"] = 'Internationaler Frauentag';
        }
        if ($in('BB')) {
            $f[$os(0)] = 'Ostersonntag';
            $f[$os(49)] = 'Pfingstsonntag';
        }
        if ($in('BW', 'BY', 'HE', 'NW', 'RP', 'SL')) {
            $f[$os(60)] = 'Fronleichnam';
        }
        if ($in('SL', 'BY')) {
            $f["$jahr-08-15"] = 'Mariä Himmelfahrt';
        }
        if ($in('TH') && $jahr >= 2019) {
            $f["$jahr-09-20"] = 'Weltkindertag';
        }
        if ($in('BB', 'MV', 'SN', 'ST', 'TH') || ($in('HB', 'HH', 'NI', 'SH') && $jahr >= 2018) || $jahr === 2017) {
            $f["$jahr-10-31"] = 'Reformationstag';
        }
        if ($in('BW', 'BY', 'NW', 'RP', 'SL')) {
            $f["$jahr-11-01"] = 'Allerheiligen';
        }
        if ($in('SN')) {
            // Buß- und Bettag: Mittwoch vor dem 23. November
            $d = new DateTimeImmutable("$jahr-11-22");
            $f[$d->modify('-' . (((int)$d->format('N') - 3 + 7) % 7) . ' days')->format('Y-m-d')] = 'Buß- und Bettag';
        }
        ksort($f);
        return $f;
    }

    /** Arbeitstage als Liste von ISO-Wochentagen aus „1,2,3,4,5“. */
    public static function arbeitstageListe(string $wert): array
    {
        $t = array_values(array_unique(array_filter(array_map('intval', explode(',', $wert)), fn($n) => $n >= 1 && $n <= 7)));
        sort($t);
        return $t;
    }

    /**
     * Arbeitstage zwischen $von und $bis (einschließlich): nur Wochentage aus $arbeitstage, ohne Feiertage des Lands.
     * Halber erster bzw. letzter Tag zählt 0,5 (ist von = bis, zählt der Tag halb, wenn eins von beiden gesetzt ist).
     */
    public static function arbeitstage(string $von, string $bis, array $arbeitstage, string $land, bool $halbBeginn = false, bool $halbEnde = false): float
    {
        $tag = new DateTimeImmutable($von);
        $ende = new DateTimeImmutable($bis);
        $feiertage = [];
        $summe = 0.0;
        while ($tag <= $ende) {
            $j = (int)$tag->format('Y');
            $feiertage[$j] ??= self::feiertage($j, $land);
            $datum = $tag->format('Y-m-d');
            if (in_array((int)$tag->format('N'), $arbeitstage, true) && !isset($feiertage[$j][$datum])) {
                $halb = ($datum === $von && $halbBeginn) || ($datum === $bis && $halbEnde);
                $summe += $halb ? 0.5 : 1.0;
            }
            $tag = $tag->modify('+1 day');
        }
        return $summe;
    }

    // ---------- Mitarbeiter ----------

    /** Mitarbeiter, sortiert nach Nachname; $nur: 'aktiv' (ohne Austritt bzw. Austritt heute oder später), 'ausgetreten' oder ''. */
    public function mitarbeiterListe(string $nur = 'aktiv'): array
    {
        $sql = 'SELECT * FROM kbs_mitarbeiter WHERE org_id = ?';
        if ($nur === 'aktiv') {
            $sql .= ' AND (austritt IS NULL OR austritt >= CURDATE())';
        } elseif ($nur === 'ausgetreten') {
            $sql .= ' AND austritt < CURDATE()';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->orgId]);
        return Tresor::sortieren($stmt->fetchAll(), fn($m) => $m['nachname'] . ' ' . $m['vorname']);
    }

    public function mitarbeiter(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mitarbeiter WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Mitarbeiter, der mit dem Benutzer verknüpft ist (Selbstbedienung). */
    public function mitarbeiterVonBenutzer(int $benutzerId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mitarbeiter WHERE org_id = ? AND benutzer_id = ? ORDER BY id LIMIT 1');
        $stmt->execute([$this->orgId, $benutzerId]);
        return $stmt->fetch() ?: null;
    }

    public static function name(array $m): string
    {
        return trim($m['vorname'] . ' ' . $m['nachname']);
    }

    public static function istAktiv(array $m, ?string $heute = null): bool
    {
        return $m['austritt'] === null || $m['austritt'] >= ($heute ?? date('Y-m-d'));
    }

    /** Gehalt aus dem Stamm in Cent. */
    public static function gehalt(array $m): int
    {
        return (int)($m['gehalt'] !== '' ? $m['gehalt'] : 0);
    }

    /** Prüft die Angaben für einen neuen Mitarbeiter wie beim Speichern, schreibt aber nichts (Vorschau beim Import). */
    public function mitarbeiterPruefen(array $d): void
    {
        $this->zeileAus(null, null, $d);
    }

    /** Ob die Personalnummer in der Organisation schon vergeben ist. */
    public function personalnummerVergeben(string $nummer): bool
    {
        return $this->nummerVergeben($nummer, 0);
    }

    /** Legt einen Mitarbeiter an oder ändert ihn. */
    public function mitarbeiterSpeichern(?int $id, array $d): int
    {
        $alt = $id !== null ? ($this->mitarbeiter($id) ?? throw new EingabeFehler('Mitarbeiter nicht gefunden.')) : null;
        $zeile = $this->zeileAus($alt, $id, $d);
        if ($alt === null) {
            $spalten = array_keys($zeile);
            $this->pdo->prepare('INSERT INTO kbs_mitarbeiter (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                ->execute([$this->orgId, ...array_values($zeile)]);
            return (int)$this->pdo->lastInsertId();
        }
        $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($zeile)));
        $this->pdo->prepare("UPDATE kbs_mitarbeiter SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($zeile), $id, $this->orgId]);
        return (int)$id;
    }

    /** Prüft die Angaben und liefert die Zeile für die Datenbank (Textfelder verschlüsselt). Wirft EingabeFehler. */
    private function zeileAus(?array $alt, ?int $id, array $d): array
    {
        $text = function (string $feld, string $name, int $max, bool $pflicht = false) use ($d): string {
            $w = trim((string)($d[$feld] ?? ''));
            if ($pflicht && $w === '') {
                throw new EingabeFehler("Bitte „{$name}“ angeben.");
            }
            if (mb_strlen($w) > $max) {
                throw new EingabeFehler("„{$name}“ ist zu lang (höchstens {$max} Zeichen).");
            }
            return $w;
        };
        $w = [
            'vorname' => $text('vorname', 'Vorname', 80, true),
            'nachname' => $text('nachname', 'Nachname', 80, true),
            'email' => $text('email', 'E-Mail', 190),
            'telefon' => $text('telefon', 'Telefon', 40),
            'strasse' => $text('strasse', 'Straße', 120),
            'plz' => $text('plz', 'PLZ', 10),
            'ort' => $text('ort', 'Ort', 80),
            'position' => $text('position', 'Position', 100),
            'abteilung' => $text('abteilung', 'Abteilung', 80),
            'notiz' => $text('notiz', 'Notiz', 4000),
        ];
        if ($w['email'] !== '' && !filter_var($w['email'], FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Die E-Mail-Adresse ist ungültig.');
        }
        $iban = strtoupper(preg_replace('/\s+/', '', (string)($d['iban'] ?? '')) ?? '');
        if ($iban !== '' && !Organisationen::ibanGueltig($iban)) {
            throw new EingabeFehler('Die IBAN ist ungültig.');
        }
        $w['iban'] = $iban;
        $gehaltText = trim((string)($d['gehalt'] ?? ''));
        $gehalt = $gehaltText === '' ? 0 : Geld::parse($gehaltText);
        if ($gehalt < 0 || $gehalt > 100000000) {
            throw new EingabeFehler('Bitte ein Bruttogehalt zwischen 0,00 und 1.000.000,00 € angeben.');
        }
        $w['gehalt'] = (string)$gehalt;
        $nummer = $text('personalnummer', 'Personalnummer', 20);
        if ($nummer === '') {
            $nummer = $alt['personalnummer'] ?? $this->naechsteNummer();
        } elseif ($this->nummerVergeben($nummer, $id ?? 0)) {
            throw new EingabeFehler("Die Personalnummer „{$nummer}“ ist schon vergeben.");
        }
        $vertragsart = (string)($d['vertragsart'] ?? 'unbefristet');
        if (!isset(self::VERTRAGSARTEN[$vertragsart])) {
            throw new EingabeFehler('Bitte die Vertragsart wählen.');
        }
        $stundenText = str_replace(',', '.', trim((string)($d['wochenstunden'] ?? '40')));
        if (!preg_match('/^\d{1,2}(\.\d)?$/', $stundenText) || (float)$stundenText > 80) {
            throw new EingabeFehler('Bitte die Wochenstunden angeben (0 bis 80, z. B. 38,5).');
        }
        $tage = self::arbeitstageListe(implode(',', array_map('strval', (array)($d['arbeitstage'] ?? []))));
        if ($tage === []) {
            throw new EingabeFehler('Bitte mindestens einen Arbeitstag der Woche ankreuzen.');
        }
        $urlaub = self::ganzeZahl($d['urlaubstage'] ?? '', 'Urlaubstage im Jahr', 0, 60);
        $eintritt = datumEingabe((string)($d['eintritt'] ?? ''), 'Eintritt', true);
        $geburt = datumEingabe((string)($d['geburtsdatum'] ?? ''), 'Geburtsdatum');
        $probe = datumEingabe((string)($d['probezeit_bis'] ?? ''), 'Probezeit bis');
        $vertragBis = datumEingabe((string)($d['vertrag_bis'] ?? ''), 'Befristet bis');
        $austritt = datumEingabe((string)($d['austritt'] ?? ''), 'Austritt');
        foreach (['Probezeit bis' => $probe, 'Befristet bis' => $vertragBis, 'Austritt' => $austritt] as $name => $datum) {
            if ($datum !== null && $datum < $eintritt) {
                throw new EingabeFehler("„{$name}“ darf nicht vor dem Eintritt liegen.");
            }
        }
        if ($geburt !== null && $geburt >= $eintritt) {
            throw new EingabeFehler('Das Geburtsdatum muss vor dem Eintritt liegen.');
        }
        if ($vertragsart === 'befristet' && $vertragBis === null) {
            throw new EingabeFehler('Bei einem befristeten Vertrag bitte „Befristet bis“ angeben.');
        }
        $benutzerId = (int)($d['benutzer_id'] ?? 0);
        if ($benutzerId > 0) {
            if ((new Benutzer($this->pdo, $this->orgId))->nachId($benutzerId) === null) {
                throw new EingabeFehler('Den gewählten Benutzer gibt es nicht.');
            }
            $schon = $this->mitarbeiterVonBenutzer($benutzerId);
            if ($schon !== null && (int)$schon['id'] !== (int)$id) {
                throw new EingabeFehler('Der Benutzer ist schon mit „' . self::name($schon) . '“ verknüpft.');
            }
        }
        $zeile = Tresor::werteZu($this->orgId, 'kbs_mitarbeiter', $w) + [
            'personalnummer' => $nummer, 'geburtsdatum' => $geburt, 'vertragsart' => $vertragsart, 'wochenstunden' => $stundenText,
            'arbeitstage' => implode(',', $tage), 'urlaubstage' => $urlaub, 'eintritt' => $eintritt, 'probezeit_bis' => $probe,
            'vertrag_bis' => $vertragBis, 'austritt' => $austritt, 'benutzer_id' => $benutzerId > 0 ? $benutzerId : null,
        ];
        return $zeile;
    }

    private function naechsteNummer(): string
    {
        $stmt = $this->pdo->prepare("SELECT MAX(CAST(personalnummer AS UNSIGNED)) FROM kbs_mitarbeiter WHERE org_id = ? AND personalnummer REGEXP '^[0-9]+$'");
        $stmt->execute([$this->orgId]);
        return (string)((int)$stmt->fetchColumn() + 1);
    }

    private function nummerVergeben(string $nummer, int $ohneId): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_mitarbeiter WHERE org_id = ? AND personalnummer = ? AND id <> ?');
        $stmt->execute([$this->orgId, $nummer, $ohneId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /** Löscht einen Mitarbeiter samt Abwesenheiten und Dokumenten; mit Lohnbuchungen nicht möglich (dann Austritt eintragen). */
    public function mitarbeiterLoeschen(int $id): void
    {
        $this->mitarbeiter($id) ?? throw new EingabeFehler('Mitarbeiter nicht gefunden.');
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_lohnlaeufe WHERE org_id = ? AND mitarbeiter_id = ?');
        $stmt->execute([$this->orgId, $id]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new EingabeFehler('Für diesen Mitarbeiter gibt es Lohnwerte – er kann nicht gelöscht werden. Tragt stattdessen den Austritt ein.');
        }
        PersonalDokument::alleLoeschen($this->pdo, $this->orgId, $id);
        $this->pdo->prepare('DELETE FROM kbs_mitarbeiter WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Abwesenheiten ----------

    public function abwesenheit(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_abwesenheiten WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Abwesenheiten (optional eines Mitarbeiters, eines Status, die den Zeitraum berühren), neueste zuerst. */
    public function abwesenheiten(int $mitarbeiterId = 0, string $status = '', ?string $von = null, ?string $bis = null): array
    {
        $sql = 'SELECT * FROM kbs_abwesenheiten WHERE org_id = ?';
        $p = [$this->orgId];
        if ($mitarbeiterId > 0) {
            $sql .= ' AND mitarbeiter_id = ?';
            $p[] = $mitarbeiterId;
        }
        if (isset(self::STATUS[$status])) {
            $sql .= ' AND status = ?';
            $p[] = $status;
        }
        if ($von !== null) {
            $sql .= ' AND bis >= ?';
            $p[] = $von;
        }
        if ($bis !== null) {
            $sql .= ' AND von <= ?';
            $p[] = $bis;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY von DESC, id DESC');
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    /** Prüft eine Abwesenheit und berechnet die Arbeitstage (ohne Schreiben). */
    public function abwesenheitPruefen(array $d, bool $alsAntrag, int $ohneId = 0): array
    {
        $m = $this->mitarbeiter((int)($d['mitarbeiter_id'] ?? 0)) ?? throw new EingabeFehler('Bitte einen Mitarbeiter wählen.');
        $art = (string)($d['art'] ?? 'urlaub');
        if (!isset(self::ARTEN[$art]) || ($alsAntrag && !in_array($art, self::ANTRAGS_ARTEN, true))) {
            throw new EingabeFehler('Bitte die Art der Abwesenheit wählen.');
        }
        $von = datumEingabe((string)($d['von'] ?? ''), 'Von', true);
        $bis = datumEingabe((string)($d['bis'] ?? ''), 'Bis', true);
        if ($bis < $von) {
            throw new EingabeFehler('„Bis“ darf nicht vor „Von“ liegen.');
        }
        if ((int)substr($bis, 0, 4) - (int)substr($von, 0, 4) > 1) {
            throw new EingabeFehler('Eine Abwesenheit darf höchstens zwei Kalenderjahre berühren.');
        }
        if ($von < $m['eintritt'] || ($m['austritt'] !== null && $bis > $m['austritt'])) {
            throw new EingabeFehler('Die Abwesenheit liegt außerhalb der Beschäftigung (Eintritt ' . date('d.m.Y', strtotime($m['eintritt']))
                . ($m['austritt'] !== null ? ', Austritt ' . date('d.m.Y', strtotime($m['austritt'])) : '') . ').');
        }
        $bemerkung = trim((string)($d['bemerkung'] ?? ''));
        if (mb_strlen($bemerkung) > 1000) {
            throw new EingabeFehler('Die Bemerkung ist zu lang (höchstens 1000 Zeichen).');
        }
        $halbBeginn = !empty($d['halb_beginn']);
        $halbEnde = !empty($d['halb_ende']) && $von !== $bis;
        $tage = self::arbeitstage($von, $bis, self::arbeitstageListe($m['arbeitstage']), $this->einstellungen()['bundesland'], $halbBeginn, $halbEnde);
        if ($tage <= 0) {
            throw new EingabeFehler('Im gewählten Zeitraum liegt kein Arbeitstag (Wochenende oder Feiertag).');
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_abwesenheiten WHERE org_id = ? AND mitarbeiter_id = ? AND id <> ?
            AND status IN ('beantragt','genehmigt') AND von <= ? AND bis >= ?");
        $stmt->execute([$this->orgId, $m['id'], $ohneId, $bis, $von]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new EingabeFehler('In diesem Zeitraum gibt es schon eine beantragte oder genehmigte Abwesenheit.');
        }
        if ($alsAntrag && $art === 'urlaub') {
            foreach ($this->tageJeJahr($von, $bis, $m, $halbBeginn, $halbEnde) as $jahr => $imJahr) {
                $konto = $this->urlaubskonto($m, $jahr);
                if ($imJahr > $konto['verfuegbar']) {
                    throw new EingabeFehler('Für ' . $jahr . ' sind nur noch ' . self::tageText($konto['verfuegbar']) . ' Urlaub verfügbar.');
                }
            }
        }
        return ['mitarbeiter_id' => (int)$m['id'], 'art' => $art, 'von' => $von, 'bis' => $bis, 'halb_beginn' => $halbBeginn ? 1 : 0,
            'halb_ende' => $halbEnde ? 1 : 0, 'tage' => $tage, 'bemerkung' => $bemerkung, 'mitarbeiter' => $m];
    }

    /** Arbeitstage einer Abwesenheit aufgeteilt nach Kalenderjahren. */
    private function tageJeJahr(string $von, string $bis, array $m, bool $halbBeginn, bool $halbEnde): array
    {
        $land = $this->einstellungen()['bundesland'];
        $tage = self::arbeitstageListe($m['arbeitstage']);
        $aus = [];
        for ($j = (int)substr($von, 0, 4); $j <= (int)substr($bis, 0, 4); $j++) {
            $a = max($von, "$j-01-01");
            $b = min($bis, "$j-12-31");
            $aus[$j] = self::arbeitstage($a, $b, $tage, $land, $halbBeginn && $a === $von, $halbEnde && $b === $bis);
        }
        return $aus;
    }

    /** Antrag eines Mitarbeiters (Status „beantragt“); Mail an alle aktiven Administratoren. */
    public function beantragen(array $d, int $benutzerId): int
    {
        $w = $this->abwesenheitPruefen($d, true);
        $id = $this->abwesenheitEinfuegen($w, 'beantragt', $benutzerId);
        $m = $w['mitarbeiter'];
        $org = $this->org();
        foreach ($this->admins() as $admin) {
            $this->senden((string)$admin['email'], (string)$admin['name'], [
                'betreff' => 'Antrag auf ' . self::ARTEN[$w['art']] . ': ' . self::name($m),
                'anrede' => 'Guten Tag ' . $admin['name'] . ',',
                'text' => self::name($m) . ' hat in der KI Business Suite eine Abwesenheit beantragt. Bitte genehmigen oder lehnen Sie den Antrag in der App „Personal“ ab.',
                'angaben' => $this->antragAngaben($w),
                'knopf' => ['text' => 'Antrag ansehen', 'url' => absoluteUrl('personal/abwesenheiten.php')],
                'gruss' => 'Viele Grüße', 'absender' => 'Ihre KI Business Suite', 'von' => Mail::noreply(), 'stil' => MailVorlage::stilFuerOrg($org),
            ]);
        }
        return $id;
    }

    /** Eintrag durch einen Administrator (jede Art, sofort genehmigt). */
    public function eintragen(array $d, int $benutzerId): int
    {
        $w = $this->abwesenheitPruefen($d, false);
        return $this->abwesenheitEinfuegen($w, 'genehmigt', $benutzerId, $benutzerId);
    }

    private function abwesenheitEinfuegen(array $w, string $status, int $beantragtVon, ?int $entschiedenVon = null): int
    {
        $this->pdo->prepare('INSERT INTO kbs_abwesenheiten (org_id, mitarbeiter_id, art, von, bis, halb_beginn, halb_ende, tage, status, bemerkung, antwort,
            beantragt_von, entschieden_von, entschieden_am) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $w['mitarbeiter_id'], $w['art'], $w['von'], $w['bis'], $w['halb_beginn'], $w['halb_ende'], $w['tage'], $status,
                Tresor::zu($this->orgId, $w['bemerkung']), '', $beantragtVon, $entschiedenVon, $entschiedenVon !== null ? date('Y-m-d H:i:s') : null]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Genehmigt oder lehnt einen offenen Antrag ab; Mail an den Mitarbeiter (E-Mail des Stamms, sonst des Benutzers). */
    public function entscheiden(int $id, bool $genehmigt, string $antwort, int $benutzerId): void
    {
        $a = $this->abwesenheit($id) ?? throw new EingabeFehler('Antrag nicht gefunden.');
        $antwort = trim($antwort);
        if (mb_strlen($antwort) > 1000) {
            throw new EingabeFehler('Die Antwort ist zu lang (höchstens 1000 Zeichen).');
        }
        if (!$genehmigt && $antwort === '') {
            throw new EingabeFehler('Bitte bei einer Ablehnung kurz den Grund angeben.');
        }
        $stmt = $this->pdo->prepare("UPDATE kbs_abwesenheiten SET status = ?, antwort = ?, entschieden_von = ?, entschieden_am = ?
            WHERE id = ? AND org_id = ? AND status = 'beantragt'");
        $stmt->execute([$genehmigt ? 'genehmigt' : 'abgelehnt', Tresor::zu($this->orgId, $antwort), $benutzerId, date('Y-m-d H:i:s'), $id, $this->orgId]);
        if ($stmt->rowCount() !== 1) {
            throw new EingabeFehler('Über diesen Antrag wurde schon entschieden.');
        }
        $m = $this->mitarbeiter((int)$a['mitarbeiter_id']);
        [$email, $name] = $this->empfaenger($m, $a['beantragt_von'] !== null ? (int)$a['beantragt_von'] : null);
        if ($email === '') {
            return;
        }
        $angaben = $this->antragAngaben($a);
        if ($antwort !== '') {
            $angaben[] = ['Antwort', $antwort];
        }
        $this->senden($email, $name, [
            'betreff' => 'Ihr Antrag auf ' . self::ARTEN[$a['art']] . ' wurde ' . ($genehmigt ? 'genehmigt' : 'abgelehnt'),
            'anrede' => 'Guten Tag ' . $name . ',',
            'text' => 'Ihr Antrag in der KI Business Suite wurde ' . ($genehmigt ? 'genehmigt.' : 'leider abgelehnt.'),
            'angaben' => $angaben,
            'knopf' => ['text' => 'Mein Bereich in „Personal“', 'url' => absoluteUrl('personal/index.php')],
            'gruss' => 'Viele Grüße', 'absender' => 'Ihre KI Business Suite', 'von' => Mail::noreply(), 'stil' => MailVorlage::stilFuerOrg($this->org()),
        ]);
    }

    /**
     * Storniert eine Abwesenheit. Mitarbeiter (nicht Admin) nur eigene, noch nicht begonnene; Administratoren jede offene
     * oder genehmigte.
     */
    public function stornieren(int $id, bool $alsAdmin, ?int $eigenerMitarbeiterId = null): void
    {
        $a = $this->abwesenheit($id) ?? throw new EingabeFehler('Abwesenheit nicht gefunden.');
        if (!$alsAdmin && ((int)$a['mitarbeiter_id'] !== (int)$eigenerMitarbeiterId || $a['von'] <= date('Y-m-d'))) {
            throw new EingabeFehler('Nur eigene, noch nicht begonnene Abwesenheiten lassen sich stornieren.');
        }
        $stmt = $this->pdo->prepare("UPDATE kbs_abwesenheiten SET status = 'storniert' WHERE id = ? AND org_id = ? AND status IN ('beantragt','genehmigt')");
        $stmt->execute([$id, $this->orgId]);
        if ($stmt->rowCount() !== 1) {
            throw new EingabeFehler('Die Abwesenheit ist schon abgelehnt oder storniert.');
        }
    }

    /** Löscht eine Abwesenheit endgültig (nur Administratoren, z. B. Fehleintrag). */
    public function abwesenheitLoeschen(int $id): void
    {
        $this->abwesenheit($id) ?? throw new EingabeFehler('Abwesenheit nicht gefunden.');
        $this->pdo->prepare('DELETE FROM kbs_abwesenheiten WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /**
     * Summe der genehmigten Krankheits-Arbeitstage eines Mitarbeiters aus den zwölf Monaten bis einschließlich $bis
     * (Eintragsbeginn von $bis − 364 Tagen bis $bis; „Kind krank“ zählt nicht).
     */
    public function krankSumme(int $mitarbeiterId, string $bis): float
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(tage), 0) FROM kbs_abwesenheiten WHERE org_id = ? AND mitarbeiter_id = ? AND art = 'krank' AND status = 'genehmigt'
            AND von >= ? AND von <= ?");
        $stmt->execute([$this->orgId, $mitarbeiterId, date('Y-m-d', strtotime($bis . ' -364 days')), $bis]);
        return (float)$stmt->fetchColumn();
    }

    /**
     * Beginndaten der Krankheitseinträge, mit denen die Summe der Arbeitstage aus den zwölf Monaten bis zum Eintragsbeginn die Schwelle
     * erreicht, nachdem sie beim Eintrag davor noch darunter lag. $eintraege: je ['von' => JJJJ-MM-TT, 'tage' => Arbeitstage], nach Beginn sortiert.
     * @return list<string>
     */
    public static function krankUeberschreitungen(array $eintraege, float $schwelle): array
    {
        $summe = function (int $bis) use ($eintraege): float {
            $ab = date('Y-m-d', strtotime($eintraege[$bis]['von'] . ' -364 days'));
            $s = 0.0;
            for ($j = 0; $j <= $bis; $j++) {
                $s += $eintraege[$j]['von'] >= $ab ? (float)$eintraege[$j]['tage'] : 0.0;
            }
            return $s;
        };
        $aus = [];
        foreach (array_keys($eintraege) as $i) {
            // Summe samt diesem Eintrag und Summe ohne ihn (beide im Zwölfmonatsfenster dieses Eintrags): Er „erreicht“ die Schwelle, wenn erst er sie überschreitet
            $jetzt = $summe($i);
            if ($jetzt >= $schwelle && $jetzt - (float)$eintraege[$i]['tage'] < $schwelle) {
                $aus[] = (string)$eintraege[$i]['von'];
            }
        }
        return $aus;
    }

    private function antragAngaben(array $a): array
    {
        $zeitraum = date('d.m.Y', strtotime($a['von'])) . ((int)$a['halb_beginn'] === 1 ? ' (halber Tag)' : '')
            . ($a['bis'] !== $a['von'] ? ' – ' . date('d.m.Y', strtotime($a['bis'])) . ((int)$a['halb_ende'] === 1 ? ' (halber Tag)' : '') : '');
        $angaben = [['Art', self::ARTEN[$a['art']]], ['Zeitraum', $zeitraum], ['Arbeitstage', self::tageText((float)$a['tage'])]];
        if (trim((string)$a['bemerkung']) !== '') {
            $angaben[] = ['Bemerkung', (string)$a['bemerkung']];
        }
        return $angaben;
    }

    /** „1 Tag“, „2,5 Tage“. */
    public static function tageText(float $tage): string
    {
        $zahl = fmod($tage, 1.0) === 0.0 ? (string)(int)$tage : number_format($tage, 1, ',', '');
        return $zahl . ($tage === 1.0 ? ' Tag' : ' Tage');
    }

    // ---------- Urlaubskonto ----------

    /**
     * Urlaubskonto eines Jahres: anspruch (anteilig nach vollen Beschäftigungsmonaten, ab halbem Tag aufgerundet),
     * genehmigt, beantragt (offene Anträge), rest = anspruch − genehmigt, verfuegbar = rest − beantragt.
     * @return array{anspruch:float, genehmigt:float, beantragt:float, rest:float, verfuegbar:float}
     */
    public function urlaubskonto(array $m, int $jahr): array
    {
        $anspruch = self::anspruch($m, $jahr);
        $summe = ['genehmigt' => 0.0, 'beantragt' => 0.0];
        foreach ($this->abwesenheiten((int)$m['id'], '', "$jahr-01-01", "$jahr-12-31") as $a) {
            if ($a['art'] !== 'urlaub' || !isset($summe[$a['status']])) {
                continue;
            }
            $summe[$a['status']] += $this->tageJeJahr($a['von'], $a['bis'], $m, (int)$a['halb_beginn'] === 1, (int)$a['halb_ende'] === 1)[$jahr] ?? 0.0;
        }
        $rest = $anspruch - $summe['genehmigt'];
        return ['anspruch' => $anspruch, 'genehmigt' => $summe['genehmigt'], 'beantragt' => $summe['beantragt'], 'rest' => $rest, 'verfuegbar' => $rest - $summe['beantragt']];
    }

    /** Urlaubsanspruch eines Jahres: volle Monate der Beschäftigung × Jahresurlaub / 12 (Bruchteile ab 0,5 aufgerundet). */
    public static function anspruch(array $m, int $jahr): float
    {
        $monate = 0;
        for ($mo = 1; $mo <= 12; $mo++) {
            $anfang = sprintf('%04d-%02d-01', $jahr, $mo);
            $ende = date('Y-m-t', strtotime($anfang));
            if ($m['eintritt'] <= $anfang && ($m['austritt'] === null || $m['austritt'] >= $ende)) {
                $monate++;
            }
        }
        if ($monate === 12) {
            return (float)$m['urlaubstage'];
        }
        $wert = (int)$m['urlaubstage'] * $monate / 12;
        return fmod($wert, 1.0) >= 0.5 ? ceil($wert) : floor($wert);
    }

    // ---------- Monatsübersicht ----------

    /**
     * Raster eines Monats: tage = [Tag => ['datum', 'wochentag', 'feiertag' => Name|null]], zeilen = [['mitarbeiter', 'tage' => [Tag => Abwesenheit]]].
     * Abgelehnte und stornierte Abwesenheiten fehlen. $nurMitarbeiter > 0: nur dieser Mitarbeiter.
     */
    public function monat(int $jahr, int $monat, int $nurMitarbeiter = 0): array
    {
        $anfang = sprintf('%04d-%02d-01', $jahr, $monat);
        $ende = date('Y-m-t', strtotime($anfang));
        $feiertage = self::feiertage($jahr, $this->einstellungen()['bundesland']);
        $tage = [];
        for ($t = 1; $t <= (int)date('t', strtotime($anfang)); $t++) {
            $datum = sprintf('%04d-%02d-%02d', $jahr, $monat, $t);
            $tage[$t] = ['datum' => $datum, 'wochentag' => (int)date('N', strtotime($datum)), 'feiertag' => $feiertage[$datum] ?? null];
        }
        $mitarbeiter = array_filter($this->mitarbeiterListe(''), fn($m) => $m['eintritt'] <= $ende && ($m['austritt'] === null || $m['austritt'] >= $anfang)
            && ($nurMitarbeiter === 0 || (int)$m['id'] === $nurMitarbeiter));
        $zeilen = [];
        foreach ($mitarbeiter as $m) {
            $zeilen[(int)$m['id']] = ['mitarbeiter' => $m, 'tage' => []];
        }
        foreach ($this->abwesenheiten($nurMitarbeiter, '', $anfang, $ende) as $a) {
            if (!isset($zeilen[(int)$a['mitarbeiter_id']]) || !in_array($a['status'], ['beantragt', 'genehmigt'], true)) {
                continue;
            }
            foreach ($tage as $t => $info) {
                if ($info['datum'] >= $a['von'] && $info['datum'] <= $a['bis']) {
                    $zeilen[(int)$a['mitarbeiter_id']]['tage'][$t] = $a;
                }
            }
        }
        return ['tage' => $tage, 'zeilen' => array_values($zeilen)];
    }

    /** Mitarbeiter, die an einem Tag (genehmigt) abwesend sind: [[Mitarbeiter, Abwesenheit], …]. */
    public function abwesendAm(string $datum): array
    {
        $aus = [];
        foreach ($this->abwesenheiten(0, 'genehmigt', $datum, $datum) as $a) {
            $m = $this->mitarbeiter((int)$a['mitarbeiter_id']);
            if ($m !== null) {
                $aus[] = [$m, $a];
            }
        }
        return $aus;
    }

    // ---------- Lohn ----------

    public function lohnlauf(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_lohnlaeufe WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Lohnwerte (optional eines Monats bzw. Mitarbeiters), neueste zuerst; Beträge als int. */
    public function lohnliste(string $monat = '', int $mitarbeiterId = 0): array
    {
        $sql = 'SELECT * FROM kbs_lohnlaeufe WHERE org_id = ?';
        $p = [$this->orgId];
        if ($monat !== '') {
            $sql .= ' AND monat = ?';
            $p[] = $monat;
        }
        if ($mitarbeiterId > 0) {
            $sql .= ' AND mitarbeiter_id = ?';
            $p[] = $mitarbeiterId;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY monat DESC, id');
        $stmt->execute($p);
        return array_map(self::lohnZahlen(...), $stmt->fetchAll());
    }

    private static function lohnZahlen(array $l): array
    {
        foreach (['brutto', 'lohnsteuer', 'sv_an', 'sv_ag', 'netto'] as $k) {
            $l[$k] = (int)($l[$k] !== '' ? $l[$k] : 0);
        }
        return $l;
    }

    /**
     * Vorschlag für den Lohnlauf eines Monats: alle in dem Monat beschäftigten Mitarbeiter mit den gespeicherten Werten,
     * sonst den Werten des letzten Vormonats, sonst dem Bruttogehalt aus dem Stamm. Jede Zeile: mitarbeiter, lohn (gespeichert oder null),
     * brutto, lohnsteuer, sv_an, sv_ag.
     */
    public function vorschlag(string $monat): array
    {
        self::monatPruefen($monat);
        $anfang = $monat . '-01';
        $ende = date('Y-m-t', strtotime($anfang));
        $aus = [];
        foreach ($this->mitarbeiterListe('') as $m) {
            if ($m['eintritt'] > $ende || ($m['austritt'] !== null && $m['austritt'] < $anfang)) {
                continue;
            }
            $gespeichert = $this->lohnliste($monat, (int)$m['id'])[0] ?? null;
            $basis = $gespeichert;
            if ($basis === null) {
                $stmt = $this->pdo->prepare('SELECT * FROM kbs_lohnlaeufe WHERE org_id = ? AND mitarbeiter_id = ? AND monat < ? ORDER BY monat DESC LIMIT 1');
                $stmt->execute([$this->orgId, $m['id'], $monat]);
                $vor = $stmt->fetch();
                $basis = $vor ? self::lohnZahlen($vor) : ['brutto' => self::gehalt($m), 'lohnsteuer' => 0, 'sv_an' => 0, 'sv_ag' => 0];
            }
            $aus[] = ['mitarbeiter' => $m, 'lohn' => $gespeichert, 'brutto' => $basis['brutto'], 'lohnsteuer' => $basis['lohnsteuer'],
                'sv_an' => $basis['sv_an'], 'sv_ag' => $basis['sv_ag']];
        }
        return $aus;
    }

    private static function monatPruefen(string $monat): void
    {
        if (!preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $monat)) {
            throw new EingabeFehler('Bitte einen gültigen Monat wählen.');
        }
    }

    /**
     * Speichert die Lohnwerte eines Mitarbeiters für einen Monat (anlegen oder ändern) und bucht sie in die FIBU;
     * ändern sich die Beträge, wird die alte Buchung storniert und neu gebucht. Gibt die ID zurück.
     */
    public function lohnSpeichern(string $monat, int $mitarbeiterId, array $d, ?int $benutzerId = null): int
    {
        self::monatPruefen($monat);
        $m = $this->mitarbeiter($mitarbeiterId) ?? throw new EingabeFehler('Mitarbeiter nicht gefunden.');
        $betrag = function (string $feld, string $name) use ($d, $m): int {
            $t = trim((string)($d[$feld] ?? ''));
            $c = $t === '' ? 0 : Geld::parse($t);
            if ($c < 0 || $c > 100000000) {
                throw new EingabeFehler("„{$name}“ bei " . self::name($m) . ' muss zwischen 0,00 und 1.000.000,00 € liegen.');
            }
            return $c;
        };
        $w = ['brutto' => $betrag('brutto', 'Brutto'), 'lohnsteuer' => $betrag('lohnsteuer', 'Lohnsteuer'),
            'sv_an' => $betrag('sv_an', 'SV Arbeitnehmer'), 'sv_ag' => $betrag('sv_ag', 'SV Arbeitgeber')];
        $w['netto'] = $w['brutto'] - $w['lohnsteuer'] - $w['sv_an'];
        if ($w['netto'] < 0) {
            throw new EingabeFehler('Bei ' . self::name($m) . ' sind Lohnsteuer und SV-Arbeitnehmeranteil höher als das Brutto.');
        }
        $alt = $this->lohnliste($monat, $mitarbeiterId)[0] ?? null;
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $verschluesselt = Tresor::werteZu($this->orgId, 'kbs_lohnlaeufe', array_map('strval', $w));
            if ($alt === null) {
                $this->pdo->prepare('INSERT INTO kbs_lohnlaeufe (org_id, mitarbeiter_id, monat, brutto, lohnsteuer, sv_an, sv_ag, netto, erstellt_von) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$this->orgId, $mitarbeiterId, $monat, ...array_values($verschluesselt), $benutzerId]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $id = (int)$alt['id'];
                $this->pdo->prepare('UPDATE kbs_lohnlaeufe SET brutto = ?, lohnsteuer = ?, sv_an = ?, sv_ag = ?, netto = ? WHERE id = ? AND org_id = ?')
                    ->execute([...array_values($verschluesselt), $id, $this->orgId]);
            }
            $gleich = $alt !== null && array_intersect_key($alt, $w) == $w;
            if (!$gleich || ($alt['buchungen'] === '' && $w['brutto'] > 0)) {
                if ($alt !== null) {
                    $this->lohnStornieren($alt);
                }
                [$art, $ids] = $this->lohnBuchen($monat, $m, $w);
                $this->pdo->prepare('UPDATE kbs_lohnlaeufe SET buchung_art = ?, buchungen = ? WHERE id = ? AND org_id = ?')
                    ->execute([$art, implode(',', $ids), $id, $this->orgId]);
            }
            if ($eigene) {
                $this->pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
        return $id;
    }

    /** Speichert den Lohnlauf eines Monats für mehrere Mitarbeiter in einer Transaktion: $zeilen = [mitarbeiter_id => [brutto, …]]. */
    public function lohnlaufSpeichern(string $monat, array $zeilen, ?int $benutzerId = null): int
    {
        $this->pdo->beginTransaction();
        try {
            $n = 0;
            foreach ($zeilen as $mid => $d) {
                $this->lohnSpeichern($monat, (int)$mid, (array)$d, $benutzerId);
                $n++;
            }
            $this->pdo->commit();
            return $n;
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
    }

    /** Löscht die Lohnwerte eines Monats für einen Mitarbeiter und storniert die Buchung. */
    public function lohnLoeschen(int $id): void
    {
        $alt = $this->lohnlauf($id) ?? throw new EingabeFehler('Lohnwerte nicht gefunden.');
        $this->pdo->beginTransaction();
        try {
            $this->lohnStornieren($alt);
            $this->pdo->prepare('DELETE FROM kbs_lohnlaeufe WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
            $this->pdo->commit();
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
    }

    /** Summen einer Lohnliste. */
    public static function lohnSummen(array $liste): array
    {
        $s = ['brutto' => 0, 'lohnsteuer' => 0, 'sv_an' => 0, 'sv_ag' => 0, 'netto' => 0];
        foreach ($liste as $l) {
            foreach ($s as $k => $_) {
                $s[$k] += (int)$l[$k];
            }
        }
        $s['kosten'] = $s['brutto'] + $s['sv_ag'];
        return $s;
    }

    /** Bucht die Lohnwerte zum Monatsletzten (nur mit freigeschalteter FIBU). @return array{0:?string, 1:list<int>} */
    private function lohnBuchen(string $monat, array $m, array $w): array
    {
        $org = $this->org();
        $modus = Apps::an($org, 'fibu') ? ($org['fibu_modus'] ?? null) : null;
        if ($modus === null || $w['brutto'] + $w['sv_ag'] === 0) {
            return [null, []];
        }
        $datum = date('Y-m-t', strtotime($monat . '-01'));
        $text = mb_substr('Personal: Lohn ' . substr($monat, 5, 2) . '/' . substr($monat, 0, 4) . ' ' . self::name($m), 0, 255);
        if ($modus === 'euer') {
            $euer = new Euer($this->pdo, $this->orgId);
            $e = $this->einstellungen();
            $konto = $e['euer_konto_id'] !== null ? $euer->konto($e['euer_konto_id']) : null;
            if ($konto === null || (int)$konto['aktiv'] !== 1) {
                $aktive = $euer->konten(true);
                $konto = array_values(array_filter($aktive, fn($k) => $k['art'] === 'bank'))[0] ?? $aktive[0]
                    ?? throw new EingabeFehler('In der EÜR gibt es kein aktives Konto für die Lohnzahlung. Bitte zuerst in der FIBU ein Konto anlegen.');
            }
            $id = $euer->buchen(['datum' => $datum, 'typ' => 'ausgabe', 'konto_id' => (int)$konto['id'],
                'kategorie_id' => $euer->kategorieNachName('Personalkosten', 'ausgabe'), 'text' => $text, 'brutto' => $w['brutto'] + $w['sv_ag'], 'ust_satz' => 0]);
            return ['euer', [$id]];
        }
        $jahre = new DpJahre($this->pdo, $this->orgId);
        if ($jahre->fuerDatum($datum) === null) {
            $jahre->anlegen((int)substr($datum, 0, 4));
        }
        $r = Kontenrahmen::vonOrg($org);
        $zeilen = array_values(array_filter([
            ['konto' => Kontenrahmen::konto($r, 'gehaelter'), 'soll' => $w['brutto']],
            ['konto' => Kontenrahmen::konto($r, 'soziale_abgaben'), 'soll' => $w['sv_ag']],
            ['konto' => Kontenrahmen::konto($r, 'verb_lohnsteuer'), 'haben' => $w['lohnsteuer']],
            ['konto' => Kontenrahmen::konto($r, 'verb_sv'), 'haben' => $w['sv_an'] + $w['sv_ag']],
            ['konto' => Kontenrahmen::konto($r, 'verb_lohn'), 'haben' => $w['netto']],
        ], fn($z) => ($z['soll'] ?? $z['haben'] ?? 0) > 0));
        return ['doppik', [(new DpBuchungen($this->pdo, $this->orgId))->buchen($datum, $text, $zeilen)]];
    }

    private function lohnStornieren(array $l): void
    {
        $ids = array_filter(array_map('intval', explode(',', (string)$l['buchungen'])));
        foreach ($ids as $bid) {
            try {
                if ($l['buchung_art'] === 'euer') {
                    (new Euer($this->pdo, $this->orgId))->stornieren($bid);
                } elseif ($l['buchung_art'] === 'doppik') {
                    (new DpBuchungen($this->pdo, $this->orgId))->stornieren($bid);
                }
            } catch (EingabeFehler $ex) {
                if (!str_contains($ex->getMessage(), 'bereits storniert') && !str_contains($ex->getMessage(), 'nicht gefunden')) {
                    throw $ex;
                }
            }
        }
        if ($ids !== []) {
            $this->pdo->prepare("UPDATE kbs_lohnlaeufe SET buchung_art = NULL, buchungen = '' WHERE id = ? AND org_id = ?")->execute([$l['id'], $this->orgId]);
        }
    }

    // ---------- Fristen ----------

    /**
     * Fristen von $heute bis $heute + Vorlauf (Einstellung), nach Datum: [['datum', 'art', 'text', 'mitarbeiter_id', 'schluessel'], …].
     * Probezeitende, Vertragsende, Geburtstag, Dienstjubiläum (5, 10, 15 … Jahre) aktiver Mitarbeiter, „gültig bis“ von Dokumenten.
     */
    public function fristen(?string $heute = null, ?int $tage = null): array
    {
        $heute ??= date('Y-m-d');
        $grenze = date('Y-m-d', strtotime($heute . ' +' . ($tage ?? $this->einstellungen()['frist_tage']) . ' days'));
        $imFenster = fn(?string $d) => $d !== null && $d >= $heute && $d <= $grenze;
        $aus = [];
        $mitarbeiter = [];
        foreach ($this->mitarbeiterListe('') as $m) {
            $mitarbeiter[(int)$m['id']] = $m;
            if (!self::istAktiv($m, $heute)) {
                continue;
            }
            $id = (int)$m['id'];
            $name = self::name($m);
            if ($imFenster($m['probezeit_bis'])) {
                $aus[] = ['datum' => $m['probezeit_bis'], 'art' => 'Probezeit', 'text' => "Probezeit von {$name} endet", 'mitarbeiter_id' => $id, 'schluessel' => "probe:$id:{$m['probezeit_bis']}"];
            }
            if ($imFenster($m['vertrag_bis'])) {
                $aus[] = ['datum' => $m['vertrag_bis'], 'art' => 'Vertragsende', 'text' => "Befristeter Vertrag von {$name} endet", 'mitarbeiter_id' => $id, 'schluessel' => "vertrag:$id:{$m['vertrag_bis']}"];
            }
            foreach ([(int)substr($heute, 0, 4), (int)substr($heute, 0, 4) + 1] as $j) {
                if ($m['geburtsdatum'] !== null) {
                    $tag = self::jahrestag($m['geburtsdatum'], $j);
                    if ($imFenster($tag)) {
                        $alter = $j - (int)substr($m['geburtsdatum'], 0, 4);
                        $aus[] = ['datum' => $tag, 'art' => 'Geburtstag', 'text' => "{$name} wird {$alter}", 'mitarbeiter_id' => $id, 'schluessel' => "geburt:$id:$tag"];
                    }
                }
                $jahre = $j - (int)substr($m['eintritt'], 0, 4);
                $tag = self::jahrestag($m['eintritt'], $j);
                if ($jahre > 0 && $jahre % 5 === 0 && $imFenster($tag)) {
                    $aus[] = ['datum' => $tag, 'art' => 'Jubiläum', 'text' => "{$name}: {$jahre} Jahre im Unternehmen", 'mitarbeiter_id' => $id, 'schluessel' => "jubi:$id:$tag"];
                }
            }
        }
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_personal_dokumente WHERE org_id = ? AND gueltig_bis BETWEEN ? AND ?');
        $stmt->execute([$this->orgId, $heute, $grenze]);
        foreach ($stmt->fetchAll() as $dok) {
            $m = $mitarbeiter[(int)$dok['mitarbeiter_id']] ?? null;
            if ($m !== null && self::istAktiv($m, $heute)) {
                $aus[] = ['datum' => $dok['gueltig_bis'], 'art' => 'Dokument', 'text' => '„' . $dok['titel'] . '“ von ' . self::name($m) . ' läuft ab',
                    'mitarbeiter_id' => (int)$m['id'], 'schluessel' => "dok:{$dok['id']}:{$dok['gueltig_bis']}"];
            }
        }
        usort($aus, fn($a, $b) => [$a['datum'], $a['text']] <=> [$b['datum'], $b['text']]);
        return $aus;
    }

    /** Jahrestag eines Datums in einem Jahr (29. Februar außerhalb von Schaltjahren am 28.). */
    private static function jahrestag(string $datum, int $jahr): string
    {
        $md = substr($datum, 5);
        if ($md === '02-29' && !checkdate(2, 29, $jahr)) {
            $md = '02-28';
        }
        return sprintf('%04d-%s', $jahr, $md);
    }

    /**
     * Cronjob: schickt je Organisation mit freigeschalteter App eine Sammelmail mit neuen Fristen an alle aktiven
     * Administratoren; jede Frist nur einmal. Gibt [verschickt, gescheitert] zurück.
     */
    public static function fristenErinnern(PDO $pdo, ?string $heute = null): array
    {
        $ok = 0;
        $fehler = 0;
        $heute ??= date('Y-m-d');
        foreach ($pdo->query("SELECT * FROM kbs_organisationen WHERE freigabe_status = 'freigegeben' ORDER BY id")->fetchAll() as $org) {
            if (!Apps::an($org, 'personal') || Datensicherung::pausiert((int)$org['id'])) {
                continue;
            }
            $p = new self($pdo, (int)$org['id']);
            $schon = $pdo->prepare('SELECT schluessel FROM kbs_personal_erinnert WHERE org_id = ?');
            $schon->execute([$org['id']]);
            $bekannt = array_flip($schon->fetchAll(PDO::FETCH_COLUMN));
            $neu = array_values(array_filter($p->fristen($heute), fn($f) => !isset($bekannt[$f['schluessel']])));
            if ($neu === []) {
                continue;
            }
            try {
                foreach ($p->admins() as $admin) {
                    Mail::senden((string)$admin['email'], (string)$admin['name'], self::fristenMail($org, $admin, $neu));
                }
                $merken = $pdo->prepare('INSERT IGNORE INTO kbs_personal_erinnert (org_id, schluessel, erinnert_am) VALUES (?, ?, ?)');
                foreach ($neu as $f) {
                    $merken->execute([$org['id'], $f['schluessel'], date('Y-m-d H:i:s')]);
                }
                $ok++;
            } catch (Throwable $ex) {
                $fehler++;
                error_log('[KBS] Fristerinnerung Personal für Organisation ' . $org['id'] . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
        return [$ok, $fehler];
    }

    public static function fristenMail(array $org, array $admin, array $fristen): array
    {
        return [
            'betreff' => 'Personal: ' . count($fristen) . (count($fristen) === 1 ? ' anstehende Frist' : ' anstehende Fristen') . ' – ' . $org['name'],
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => 'in der App „Personal“ Ihrer Organisation stehen diese Fristen an:',
            'angaben' => array_map(fn($f) => [date('d.m.Y', strtotime($f['datum'])) . ' · ' . $f['art'], $f['text']], $fristen),
            'knopf' => ['text' => 'Personal öffnen', 'url' => absoluteUrl('personal/index.php')],
            'gruss' => 'Viele Grüße', 'absender' => 'Ihre KI Business Suite', 'von' => Mail::noreply(), 'stil' => MailVorlage::stilFuerOrg($org),
        ];
    }

    // ---------- Export ----------

    /** CSV der Mitarbeiter (ohne Gehalt und IBAN) für Excel. */
    public static function csv(array $mitarbeiter): string
    {
        $f = fopen('php://temp', 'r+');
        fwrite($f, "\xEF\xBB\xBF");
        $sicher = fn($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $v : $v;
        $datum = fn(?string $d) => $d !== null ? date('d.m.Y', strtotime($d)) : '';
        fputcsv($f, ['Personalnummer', 'Vorname', 'Nachname', 'Geburtsdatum', 'E-Mail', 'Telefon', 'Straße', 'PLZ', 'Ort', 'Position', 'Abteilung',
            'Vertragsart', 'Wochenstunden', 'Arbeitstage', 'Urlaubstage', 'Eintritt', 'Probezeit bis', 'Befristet bis', 'Austritt'], ';', '"', '');
        foreach ($mitarbeiter as $m) {
            fputcsv($f, array_map($sicher, [$m['personalnummer'], $m['vorname'], $m['nachname'], $datum($m['geburtsdatum']), $m['email'], $m['telefon'],
                $m['strasse'], $m['plz'], $m['ort'], $m['position'], $m['abteilung'], self::VERTRAGSARTEN[$m['vertragsart']] ?? $m['vertragsart'],
                str_replace('.', ',', (string)(float)$m['wochenstunden']), implode(' ', array_map(fn($t) => self::WOCHENTAGE[$t], self::arbeitstageListe($m['arbeitstage']))),
                (string)$m['urlaubstage'], $datum($m['eintritt']), $datum($m['probezeit_bis']), $datum($m['vertrag_bis']), $datum($m['austritt'])]), ';', '"', '');
        }
        rewind($f);
        return (string)stream_get_contents($f);
    }

    /** PDF (A4 quer) der Mitarbeiter aus mitarbeiterListe(), ohne Gehalt und IBAN. $auswahl beschreibt den Filter. */
    public static function pdf(array $liste, string $organisation, string $auswahl = ''): string
    {
        // Spalten: Überschrift => Breite (zusammen die Textbreite im Querformat)
        $spalten = ['Nr.' => 30, 'Name' => 100, 'Position' => 90, 'Abteilung' => 80, 'Vertrag' => 76, 'Eintritt' => 54, 'Austritt' => 54, 'E-Mail' => 174, 'Telefon' => 84];
        $groesse = 8.5;
        $pdf = new MinimalPdf(true);
        $rechts = 50 + $pdf->contentWidth();
        $zeile = function (array $werte, bool $fett) use ($pdf, $spalten, $groesse): void {
            $teile = [];
            foreach (array_values($spalten) as $i => $breite) {
                $teile[] = $pdf->umbrechen((string)$werte[$i], $breite - 8, $groesse);
            }
            $hoehe = max(array_map('count', $teile));
            for ($n = 0; $n < $hoehe; $n++) {
                $x = 50.0;
                $zellen = [];
                foreach (array_values($spalten) as $i => $breite) {
                    $zellen[] = ['text' => $teile[$i][$n] ?? '', 'x' => $x, 'breite' => $breite - 8, 'align' => 'left', 'groesse' => $groesse, 'fett' => $fett];
                    $x += $breite;
                }
                $pdf->zeile($zellen, 11);
            }
        };
        $linie = function () use ($pdf, $rechts): void {
            $pdf->linie(50, $pdf->y() + 5, $rechts, $pdf->y() + 5);
            $pdf->moveDown(8);
        };
        $kopf = function () use ($zeile, $linie, $spalten): void {
            $zeile(array_keys($spalten), true);
            $linie();
        };

        $pdf->addPage();
        $pdf->heading('Mitarbeiter', 17);
        $pdf->zeile([['text' => $organisation . ' · Stand ' . date('d.m.Y') . ($auswahl !== '' ? ' · ' . $auswahl : ''), 'x' => 50, 'breite' => 700, 'align' => 'left']], 15);
        $pdf->zeile([['text' => count($liste) . ' Mitarbeiter', 'x' => 50, 'breite' => 700, 'align' => 'left']], 22);
        if ($liste === []) {
            $pdf->zeile([['text' => 'Keine Mitarbeiter.', 'x' => 50, 'breite' => 700, 'align' => 'left']]);
            return $pdf->alsString();
        }
        $kopf();
        foreach ($liste as $m) {
            $werte = [(string)$m['personalnummer'], self::name($m), (string)$m['position'], (string)$m['abteilung'],
                (self::VERTRAGSARTEN[$m['vertragsart']] ?? $m['vertragsart']) . ($m['vertrag_bis'] !== null ? ' bis ' . datumDe($m['vertrag_bis']) : ''),
                datumDe($m['eintritt']), datumDe($m['austritt']) ?: '–', (string)$m['email'], (string)$m['telefon']];
            $zeilen = 1;
            foreach (array_values($spalten) as $i => $breite) {
                $zeilen = max($zeilen, count($pdf->umbrechen($werte[$i], $breite - 8, $groesse)));
            }
            // Eine Person wird nicht über zwei Seiten geteilt; auf der neuen Seite steht der Tabellenkopf wieder.
            if ($pdf->y() - $zeilen * 11 - 8 < 50) {
                $pdf->addPage();
                $kopf();
            }
            $zeile($werte, false);
            $linie();
        }
        for ($i = 0, $n = $pdf->seitenAnzahl(); $i < $n; $i++) {
            $pdf->waehleSeite($i);
            $pdf->textRechts('Seite ' . ($i + 1) . ' von ' . $n, $rechts, 28, 8);
        }
        return $pdf->alsString();
    }

    /** Dateiname der Exporte, durch die Organisations-ID eindeutig: mitarbeiter-KBS-123456-JJJJ-MM-TT.pdf */
    public static function exportName(array $org, string $endung, ?string $datum = null): string
    {
        return 'mitarbeiter-' . $org['kennung'] . '-' . ($datum ?? date('Y-m-d')) . '.' . $endung;
    }

    // ---------- Hilfen ----------

    private function org(): array
    {
        return (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
    }

    /** Alle aktiven Administratoren mit E-Mail. */
    public function admins(): array
    {
        $stmt = $this->pdo->prepare("SELECT id, name, email FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id");
        $stmt->execute([$this->orgId]);
        return array_values(array_filter($stmt->fetchAll(), fn($b) => trim((string)$b['email']) !== ''));
    }

    /** Empfänger einer Antwort: E-Mail aus dem Stamm, sonst die des Benutzers. @return array{0:string, 1:string} */
    private function empfaenger(?array $m, ?int $benutzerId): array
    {
        $name = $m !== null ? self::name($m) : '';
        if ($m !== null && trim((string)$m['email']) !== '') {
            return [(string)$m['email'], $name];
        }
        $b = $benutzerId !== null ? (new Benutzer($this->pdo, $this->orgId))->nachId($benutzerId) : null;
        return $b !== null ? [(string)$b['email'], $name !== '' ? $name : (string)$b['name']] : ['', $name];
    }

    /** Versand einer Benachrichtigung; ein Fehler beim Versand bricht den Vorgang nicht ab (wird protokolliert). */
    private function senden(string $email, string $name, array $m): void
    {
        try {
            Mail::senden($email, $name, $m);
        } catch (Throwable $ex) {
            error_log('[KBS] Personal-Mail an ' . $email . ' nicht verschickt: ' . $ex->getMessage());
        }
    }
}
