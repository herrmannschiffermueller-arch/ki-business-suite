<?php
declare(strict_types=1);

/**
 * Einnahmen-Überschuss-Rechnung je Organisation: Konten (Bank/Kasse), Kategorien, Buchungen, Auswertung.
 * Buchungen sind unveränderlich; Korrektur per Storno (Gegenbuchung mit negativen Beträgen).
 * Gewinn = Einnahmen netto − Ausgaben netto; die Umsatzsteuer wird getrennt als Zahllast gezeigt.
 */
final class Euer
{
    public const UST_SAETZE = [0, 7, 19];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Konten ----------

    public function konten(bool $nurAktive = false): array
    {
        $stmt = $this->pdo->prepare('SELECT k.* FROM kbs_euer_konten k WHERE k.org_id = ?' . ($nurAktive ? ' AND k.aktiv = 1' : '') . ' ORDER BY k.name');
        $stmt->execute([$this->orgId]);
        // Salden in PHP (Anfangsbestand und Beträge sind verschlüsselt)
        $bewegung = [];
        $b = $this->pdo->prepare('SELECT konto_id, typ, brutto FROM kbs_euer_buchungen WHERE org_id = ?');
        $b->execute([$this->orgId]);
        foreach ($b->fetchAll() as $z) {
            $bewegung[(int)$z['konto_id']] = ($bewegung[(int)$z['konto_id']] ?? 0) + Geld::ausDb($z['brutto']) * ($z['typ'] === 'einnahme' ? 1 : -1);
        }
        return array_map(function ($k) use ($bewegung) {
            $saldo = Geld::ausDb($k['anfangsbestand']) + ($bewegung[(int)$k['id']] ?? 0);
            return $k + ['saldo' => (string)$saldo, 'saldo_cent' => $saldo];
        }, $stmt->fetchAll());
    }

    public function konto(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_euer_konten WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function kontoSpeichern(?int $id, string $name, string $art, string $anfangsbestand, bool $aktiv = true): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new EingabeFehler('Bitte einen Kontonamen angeben (höchstens 100 Zeichen).');
        }
        if (!in_array($art, ['bank', 'kasse'], true)) {
            throw new EingabeFehler('Unbekannte Kontoart.');
        }
        $cent = trim($anfangsbestand) === '' ? 0 : Geld::parse($anfangsbestand);
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_euer_konten (org_id, name, art, anfangsbestand, aktiv) VALUES (?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $name, $art, Tresor::zu($this->orgId, Geld::fuerDb($cent)), $aktiv ? 1 : 0]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->konto($id) ?? throw new EingabeFehler('Konto nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_euer_konten SET name = ?, art = ?, anfangsbestand = ?, aktiv = ? WHERE id = ? AND org_id = ?')
            ->execute([$name, $art, Tresor::zu($this->orgId, Geld::fuerDb($cent)), $aktiv ? 1 : 0, $id, $this->orgId]);
        return $id;
    }

    // ---------- Kategorien ----------

    public function kategorien(?string $typ = null, bool $nurAktive = false): array
    {
        $sql = 'SELECT * FROM kbs_euer_kategorien WHERE org_id = ?';
        $p = [$this->orgId];
        if ($typ !== null) {
            $sql .= ' AND typ = ?';
            $p[] = $typ;
        }
        if ($nurAktive) {
            // Auswahllisten: Umbuchungen entstehen nur paarweise über umbuchen()
            $sql .= ' AND aktiv = 1 AND name <> ?';
            $p[] = Fibu::UMBUCHUNG_KATEGORIE;
        }
        // Die Anlagen-Kategorien zuletzt: Sonst wären sie in den Auswahllisten vorausgewählt
        $stmt = $this->pdo->prepare($sql . ' ORDER BY typ, name IN (?, ?), name');
        $stmt->execute([...$p, Fibu::ANLAGE_KATEGORIE, Fibu::ANLAGE_ERLOES]);
        return $stmt->fetchAll();
    }

    public function kategorie(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_euer_kategorien WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Kategorie nach Name und Typ (für Rechnungen: „Umsatzerlöse“); legt sie bei Bedarf an. */
    public function kategorieNachName(string $name, string $typ): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM kbs_euer_kategorien WHERE org_id = ? AND typ = ? AND name = ?');
        $stmt->execute([$this->orgId, $typ, $name]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int)$id : $this->kategorieAnlegen($name, $typ);
    }

    /** Legt eine Kategorie an; $konto ist das optionale Sachkonto im Kontenrahmen (4 oder 5 Ziffern). */
    public function kategorieAnlegen(string $name, string $typ, string $konto = ''): int
    {
        $name = trim($name);
        $konto = trim($konto);
        if ($konto !== '' && !preg_match('/^\d{4,5}$/', $konto)) {
            throw new EingabeFehler('Das Sachkonto muss aus 4 oder 5 Ziffern bestehen (oder leer bleiben).');
        }
        if ($name === '' || mb_strlen($name) > 100) {
            throw new EingabeFehler('Bitte einen Kategorienamen angeben (höchstens 100 Zeichen).');
        }
        if (!in_array($typ, ['einnahme', 'ausgabe'], true)) {
            throw new EingabeFehler('Unbekannter Kategorietyp.');
        }
        try {
            $this->pdo->prepare('INSERT INTO kbs_euer_kategorien (org_id, name, typ, konto) VALUES (?, ?, ?, ?)')->execute([$this->orgId, $name, $typ, $konto === '' ? null : $konto]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new EingabeFehler("Die Kategorie „{$name}“ gibt es bereits.");
            }
            throw $e;
        }
        return (int)$this->pdo->lastInsertId();
    }

    public function kategorieAktiv(int $id, bool $aktiv): void
    {
        $this->pdo->prepare('UPDATE kbs_euer_kategorien SET aktiv = ? WHERE id = ? AND org_id = ?')->execute([$aktiv ? 1 : 0, $id, $this->orgId]);
    }

    // ---------- Buchungen ----------

    /**
     * $d: datum (JJJJ-MM-TT), typ (einnahme|ausgabe), konto_id, kategorie_id, text, brutto (Cent > 0), ust_satz (0|7|19).
     * Bei Kleinunternehmern wird die Umsatzsteuer auf 0 gesetzt. $beleg: Nummer der Rechnung (RE-…, ER-…), sonst EB-….
     */
    public function buchen(array $d, bool $kleinunternehmer = false, ?int $rechnungId = null, ?string $beleg = null, bool $ausApp = false): int
    {
        $datum = (string)($d['datum'] ?? '');
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Bitte ein gültiges Datum angeben.');
        }
        $typ = (string)($d['typ'] ?? '');
        if (!in_array($typ, ['einnahme', 'ausgabe'], true)) {
            throw new EingabeFehler('Bitte Einnahme oder Ausgabe wählen.');
        }
        $konto = $this->konto((int)($d['konto_id'] ?? 0));
        if ($konto === null || (int)$konto['aktiv'] !== 1) {
            throw new EingabeFehler('Bitte ein aktives Konto wählen.');
        }
        $kat = $this->kategorie((int)($d['kategorie_id'] ?? 0));
        if ($kat === null || $kat['typ'] !== $typ) {
            throw new EingabeFehler('Bitte eine passende Kategorie wählen.');
        }
        if ($kat['name'] === Fibu::UMBUCHUNG_KATEGORIE) {
            throw new EingabeFehler('Eine Umbuchung wird unter „Umbuchen“ erfasst, damit beide Seiten gebucht werden.');
        }
        $text = trim((string)($d['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 255) {
            throw new EingabeFehler('Bitte einen Buchungstext angeben (höchstens 255 Zeichen).');
        }
        $brutto = (int)($d['brutto'] ?? 0);
        if ($brutto <= 0 || $brutto > Geld::MAX_CENT) {
            throw new EingabeFehler('Der Betrag muss größer als 0 sein.');
        }
        // Zahlungen an das Finanzamt und Erstattungen sind selbst Umsatzsteuer und tragen keine
        $satz = $kleinunternehmer || self::istUstKategorie($typ, (string)$kat['name']) ? 0 : (int)($d['ust_satz'] ?? 0);
        if (!in_array($satz, self::UST_SAETZE, true)) {
            throw new EingabeFehler('Der Umsatzsteuersatz muss 0, 7 oder 19 % sein.');
        }
        if ($rechnungId === null && $typ === 'einnahme' && ($doppelt = RechnungGebucht::euerDoppelt($this->pdo, $this->orgId, $text, $brutto)) !== null) {
            throw new EingabeFehler($doppelt);
        }
        // Vorschuss, Erstattung oder Rückzahlung der Reisekosten nicht ein zweites Mal von Hand buchen
        if (!$ausApp && $rechnungId === null && ($doppelt = ReiseGebucht::doppelt($this->pdo, $this->orgId, $text, $brutto)) !== null) {
            throw new EingabeFehler($doppelt);
        }
        [$netto, $ust] = Geld::ausBrutto($brutto, $satz);
        return $this->schreiben($datum, $typ, (int)$konto['id'], (int)$kat['id'], $text, $brutto, $satz, $netto, $ust, $rechnungId, null, $beleg);
    }

    /**
     * Erlösminderung (Auszahlung einer Gutschrift bzw. Rest einer verrechneten Rechnung): eine negative Einnahme mit
     * Umsatzsteuersatz, damit Erlöse und Umsatzsteuer sinken und keine Vorsteuer entsteht. $d wie bei buchen(), ohne typ;
     * brutto ist der Betrag der Minderung (Cent > 0).
     */
    public function erloesminderung(array $d, bool $kleinunternehmer, int $rechnungId, ?string $beleg = null): int
    {
        $brutto = (int)($d['brutto'] ?? 0);
        if ($brutto <= 0 || $brutto > Geld::MAX_CENT) {
            throw new EingabeFehler('Der Betrag der Erlösminderung muss größer als 0 sein.');
        }
        $kat = $this->kategorie((int)($d['kategorie_id'] ?? 0));
        if ($kat === null || $kat['typ'] !== 'einnahme' || $kat['name'] === Fibu::UMBUCHUNG_KATEGORIE) {
            throw new EingabeFehler('Bitte eine Einnahme-Kategorie wählen.');
        }
        $konto = $this->konto((int)($d['konto_id'] ?? 0));
        if ($konto === null || (int)$konto['aktiv'] !== 1) {
            throw new EingabeFehler('Bitte ein aktives Konto wählen.');
        }
        $datum = (string)($d['datum'] ?? '');
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Bitte ein gültiges Datum angeben.');
        }
        $text = trim((string)($d['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 255) {
            throw new EingabeFehler('Bitte einen Buchungstext angeben (höchstens 255 Zeichen).');
        }
        $satz = $kleinunternehmer ? 0 : (int)($d['ust_satz'] ?? 0);
        if (!in_array($satz, self::UST_SAETZE, true)) {
            throw new EingabeFehler('Der Umsatzsteuersatz muss 0, 7 oder 19 % sein.');
        }
        [$netto, $ust] = Geld::ausBrutto($brutto, $satz);
        return $this->schreiben($datum, 'einnahme', (int)$konto['id'], (int)$kat['id'], $text, -$brutto, $satz, -$netto, -$ust, $rechnungId, null, $beleg);
    }

    /**
     * Umbuchung zwischen zwei eigenen Konten (z. B. Barabhebung): Abgang beim Quellkonto und Zugang beim Zielkonto,
     * gekoppelt über umbuchung_id. Zählt nicht zum Ergebnis. @return array{0:int,1:int} [Abgang, Zugang]
     */
    public function umbuchen(string $datum, int $vonKonto, int $nachKonto, int $brutto, string $text = ''): array
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Bitte ein gültiges Datum angeben.');
        }
        $von = $this->konto($vonKonto);
        $nach = $this->konto($nachKonto);
        if ($von === null || $nach === null || (int)$von['aktiv'] !== 1 || (int)$nach['aktiv'] !== 1) {
            throw new EingabeFehler('Bitte zwei aktive Konten wählen.');
        }
        if ($vonKonto === $nachKonto) {
            throw new EingabeFehler('Bitte zwei verschiedene Konten wählen.');
        }
        if ($brutto <= 0 || $brutto > Geld::MAX_CENT) {
            throw new EingabeFehler('Der Betrag muss größer als 0 sein.');
        }
        $text = trim($text) !== '' ? trim($text) : 'Umbuchung von ' . $von['name'] . ' nach ' . $nach['name'];
        if (mb_strlen($text) > 255) {
            throw new EingabeFehler('Der Buchungstext darf höchstens 255 Zeichen lang sein.');
        }
        return $this->zusammen(function () use ($datum, $vonKonto, $nachKonto, $brutto, $text): array {
            $abgang = $this->schreiben($datum, 'ausgabe', $vonKonto, $this->kategorieNachName(Fibu::UMBUCHUNG_KATEGORIE, 'ausgabe'), $text, $brutto, 0, $brutto, 0, null, null);
            $zugang = $this->schreiben($datum, 'einnahme', $nachKonto, $this->kategorieNachName(Fibu::UMBUCHUNG_KATEGORIE, 'einnahme'), $text, $brutto, 0, $brutto, 0, null, null);
            $this->pdo->prepare('UPDATE kbs_euer_buchungen SET umbuchung_id = ? WHERE id IN (?, ?) AND org_id = ?')->execute([$abgang, $abgang, $zugang, $this->orgId]);
            return [$abgang, $zugang];
        });
    }

    /** Führt mehrere Schreibvorgänge ganz oder gar nicht aus. */
    private function zusammen(callable $arbeit): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $arbeit();
        }
        $this->pdo->beginTransaction();
        try {
            $ergebnis = $arbeit();
            $this->pdo->commit();
            return $ergebnis;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Einziger Schreibweg für EÜR-Buchungen. Abgeschlossene Jahre werden hier abgelehnt; die Organisation bleibt so lange
     * lesend festgehalten, damit nicht gleichzeitig ein Jahresabschluss durchläuft.
     */
    private function schreiben(string $datum, string $typ, int $kontoId, int $katId, string $text, int $brutto, int $satz, int $netto, int $ust, ?int $rechnungId, ?int $stornoVon, ?string $beleg = null): int
    {
        return $this->zusammen(function () use ($datum, $typ, $kontoId, $katId, $text, $brutto, $satz, $netto, $ust, $rechnungId, $stornoVon, $beleg): int {
            $this->pdo->prepare('SELECT id FROM kbs_organisationen WHERE id = ? LOCK IN SHARE MODE')->execute([$this->orgId]);
            if (Jahresabschluss::euerGesperrt($this->pdo, $this->orgId, (int)substr($datum, 0, 4), true)) {
                throw new EingabeFehler(Jahresabschluss::euerMeldung((int)substr($datum, 0, 4)));
            }
            return $this->einfuegen($datum, $typ, $kontoId, $katId, $text, $brutto, $satz, $netto, $ust, $rechnungId, $stornoVon, $beleg);
        });
    }

    private function einfuegen(string $datum, string $typ, int $kontoId, int $katId, string $text, int $brutto, int $satz, int $netto, int $ust, ?int $rechnungId, ?int $stornoVon, ?string $beleg = null): int
    {
        $jahr = (int)substr($datum, 0, 4);
        $beleg = $beleg !== null ? Zaehler::belegZu($this->pdo, $this->orgId, 'kbs_euer_buchungen', $beleg)
            : sprintf('EB-%04d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'euer_beleg', $jahr), $jahr);
        $this->pdo->prepare('INSERT INTO kbs_euer_buchungen (org_id, belegnummer, datum, typ, konto_id, kategorie_id, `text`, brutto, ust_satz, netto, ust, rechnung_id, storno_von_id)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $beleg, $datum, $typ, $kontoId, $katId, Tresor::zu($this->orgId, $text), Tresor::zu($this->orgId, Geld::fuerDb($brutto)), $satz,
                Tresor::zu($this->orgId, Geld::fuerDb($netto)), Tresor::zu($this->orgId, Geld::fuerDb($ust)), $rechnungId, $stornoVon]);
        return (int)$this->pdo->lastInsertId();
    }

    public function buchung(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.*, k.name AS konto, c.name AS kategorie, c.konto AS sachkonto,
                    EXISTS(SELECT 1 FROM kbs_euer_buchungen s WHERE s.storno_von_id = b.id) AS storniert
             FROM kbs_euer_buchungen b JOIN kbs_euer_konten k ON k.id = b.konto_id JOIN kbs_euer_kategorien c ON c.id = b.kategorie_id
             WHERE b.id = ? AND b.org_id = ?'
        );
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Storno: Gegenbuchung mit negativen Beträgen am heutigen Tag. */
    public function stornieren(int $id, ?string $datum = null): int
    {
        $b = $this->buchung($id) ?? throw new EingabeFehler('Die Buchung wurde nicht gefunden.');
        if ($b['storno_von_id'] !== null) {
            throw new EingabeFehler('Eine Stornobuchung kann nicht storniert werden.');
        }
        if ((int)$b['storniert'] === 1) {
            throw new EingabeFehler('Die Buchung ' . $b['belegnummer'] . ' ist bereits storniert.');
        }
        if ($b['umbuchung_id'] === null) {
            return $this->gegenbuchung($b, $datum ?? date('Y-m-d'));
        }
        // Umbuchung: immer beide Hälften, egal welche gewählt wurde
        return $this->zusammen(function () use ($b, $datum): int {
            $stmt = $this->pdo->prepare('SELECT id FROM kbs_euer_buchungen WHERE org_id = ? AND umbuchung_id = ? AND storno_von_id IS NULL ORDER BY id');
            $stmt->execute([$this->orgId, $b['umbuchung_id']]);
            $gewaehlt = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $haelfte) {
                $storno = $this->gegenbuchung($this->buchung((int)$haelfte), $datum ?? date('Y-m-d'));
                $this->pdo->prepare('UPDATE kbs_euer_buchungen SET umbuchung_id = ? WHERE id = ? AND org_id = ?')->execute([$b['umbuchung_id'], $storno, $this->orgId]);
                if ((int)$haelfte === (int)$b['id']) {
                    $gewaehlt = $storno;
                }
            }
            return $gewaehlt;
        });
    }

    private function gegenbuchung(array $b, string $datum): int
    {
        return $this->schreiben($datum, $b['typ'], (int)$b['konto_id'], (int)$b['kategorie_id'], 'Storno zu ' . $b['belegnummer'],
            -Geld::ausDb($b['brutto']), (int)$b['ust_satz'], -Geld::ausDb($b['netto']), -Geld::ausDb($b['ust']), null, (int)$b['id']);
    }

    public function liste(int $jahr, string $typ = '', string $suche = '', int $grenze = 500): array
    {
        $sql = 'SELECT b.*, k.name AS konto, c.name AS kategorie, c.konto AS sachkonto,
                       EXISTS(SELECT 1 FROM kbs_euer_buchungen s WHERE s.storno_von_id = b.id) AS storniert
                FROM kbs_euer_buchungen b JOIN kbs_euer_konten k ON k.id = b.konto_id JOIN kbs_euer_kategorien c ON c.id = b.kategorie_id
                WHERE b.org_id = ? AND b.datum BETWEEN ? AND ?';
        $p = [$this->orgId, "$jahr-01-01", "$jahr-12-31"];
        if (in_array($typ, ['einnahme', 'ausgabe'], true)) {
            $sql .= ' AND b.typ = ?';
            $p[] = $typ;
        }
        $suchen = trim($suche) !== '';
        $stmt = $this->pdo->prepare($sql . ' ORDER BY b.datum DESC, b.id DESC' . ($suchen ? '' : ' LIMIT ' . max(1, $grenze)));
        $stmt->execute($p);
        if (!$suchen) {
            return $stmt->fetchAll();
        }
        // Suche in PHP (der Buchungstext ist verschlüsselt)
        $treffer = array_filter($stmt->fetchAll(), fn($b) => Tresor::passt($suche, $b['text'], $b['belegnummer'], $b['kategorie']));
        return array_slice(array_values($treffer), 0, max(1, $grenze));
    }

    // ---------- Auswertung ----------

    public static function istUstKategorie(string $typ, string $name): bool
    {
        return (Fibu::UST_KATEGORIEN[$typ] ?? null) === $name;
    }

    /** Kauf von Anlagevermögen: netto keine Ausgabe, anders als bei den USt-Kategorien bleibt die Vorsteuer. */
    public static function istAnlageKategorie(string $typ, string $name): bool
    {
        return $typ === 'ausgabe' && $name === Fibu::ANLAGE_KATEGORIE;
    }

    /**
     * Netto-Ergebnis je Kategorie samt Umsatzsteuer und Überleitung: gewinn_brutto = gewinn + Umsatzsteuer − Vorsteuer
     * − an das Finanzamt gezahlt + erstattet + AfA + Restbuchwerte − Anschaffungen Anlagevermögen (entspricht allen
     * Einnahmen brutto abzüglich aller Ausgaben brutto). Die Ausgaben enthalten AfA und Restbuchwerte aus dem Verzeichnis.
     */
    public function auswertung(int $jahr): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.name, c.konto, b.typ, b.brutto, b.netto, b.ust FROM kbs_euer_buchungen b JOIN kbs_euer_kategorien c ON c.id = b.kategorie_id
             WHERE b.org_id = ? AND b.datum BETWEEN ? AND ? AND b.umbuchung_id IS NULL'
        );
        $stmt->execute([$this->orgId, "$jahr-01-01", "$jahr-12-31"]);
        // Summen je Kategorie in PHP (die Beträge sind verschlüsselt)
        $je = ['einnahme' => [], 'ausgabe' => []];
        $summe = ['einnahme' => 0, 'ausgabe' => 0];
        $ust = ['einnahme' => 0, 'ausgabe' => 0];
        $finanzamt = ['einnahme' => 0, 'ausgabe' => 0];
        $anschaffungen = 0;
        foreach ($stmt->fetchAll() as $z) {
            if (self::istAnlageKategorie($z['typ'], $z['name'])) {
                $anschaffungen += Geld::ausDb($z['netto']);
                $ust['ausgabe'] += Geld::ausDb($z['ust']);
                continue;
            }
            if (self::istUstKategorie($z['typ'], $z['name'])) {
                $finanzamt[$z['typ']] += Geld::ausDb($z['brutto']);
                continue;
            }
            $netto = Geld::ausDb($z['netto']);
            $je[$z['typ']][(int)$z['id']] ??= ['name' => $z['name'], 'konto' => $z['konto'], 'netto' => 0];
            $je[$z['typ']][(int)$z['id']]['netto'] += $netto;
            $summe[$z['typ']] += $netto;
            $ust[$z['typ']] += Geld::ausDb($z['ust']);
        }
        $anlagen = (new Anlagen($this->pdo, $this->orgId))->euerPosten($jahr);
        foreach (['afa' => 'Absetzung für Abnutzung (AfA)', 'restbuchwert' => 'Restbuchwert abgegangener Anlagen'] as $k => $name) {
            if ($anlagen[$k] !== 0) {
                $je['ausgabe'][$k] = ['name' => $name, 'konto' => null, 'netto' => $anlagen[$k]];
                $summe['ausgabe'] += $anlagen[$k];
            }
        }
        $e = [];
        foreach ($je as $typ => $kategorien) {
            $liste = array_values($kategorien);
            usort($liste, fn($a, $b) => $b['netto'] <=> $a['netto']);
            $e[$typ] = $liste;
        }
        return [
            'einnahmen' => $e['einnahme'], 'ausgaben' => $e['ausgabe'],
            'summe_einnahmen' => $summe['einnahme'], 'summe_ausgaben' => $summe['ausgabe'],
            'gewinn' => $summe['einnahme'] - $summe['ausgabe'],
            'umsatzsteuer' => $ust['einnahme'], 'vorsteuer' => $ust['ausgabe'], 'zahllast' => $ust['einnahme'] - $ust['ausgabe'],
            'ust_gezahlt' => $finanzamt['ausgabe'], 'ust_erstattet' => $finanzamt['einnahme'],
            'gewinn_brutto' => $summe['einnahme'] - $summe['ausgabe'] + $ust['einnahme'] - $ust['ausgabe'] - $finanzamt['ausgabe'] + $finanzamt['einnahme']
                + $anlagen['afa'] + $anlagen['restbuchwert'] - $anschaffungen,
            'afa' => $anlagen['afa'], 'restbuchwert' => $anlagen['restbuchwert'], 'anschaffungen' => $anschaffungen,
        ];
    }

    /** Einnahmen und Ausgaben netto je Monat 1–12. */
    public function monatsergebnisse(int $jahr): array
    {
        $stmt = $this->pdo->prepare('SELECT MONTH(b.datum) AS m, b.typ, b.netto, c.name FROM kbs_euer_buchungen b
            JOIN kbs_euer_kategorien c ON c.id = b.kategorie_id WHERE b.org_id = ? AND b.datum BETWEEN ? AND ? AND b.umbuchung_id IS NULL');
        $stmt->execute([$this->orgId, "$jahr-01-01", "$jahr-12-31"]);
        $monate = array_fill(1, 12, ['einnahmen' => 0, 'ausgaben' => 0]);
        foreach ($stmt->fetchAll() as $z) {
            if (!self::istUstKategorie($z['typ'], $z['name']) && !self::istAnlageKategorie($z['typ'], $z['name'])) {
                $monate[(int)$z['m']][$z['typ'] === 'einnahme' ? 'einnahmen' : 'ausgaben'] += Geld::ausDb($z['netto']);
            }
        }
        // AfA zum Jahresende (wie in der Doppik), Restbuchwerte im Monat des Abgangs
        $anlagen = (new Anlagen($this->pdo, $this->orgId))->euerPosten($jahr);
        $monate[12]['ausgaben'] += $anlagen['afa'];
        foreach ($anlagen['restMonate'] as $m => $cent) {
            $monate[$m]['ausgaben'] += $cent;
        }
        return $monate;
    }

    public function liquiditaet(): int
    {
        return array_sum(array_column($this->konten(), 'saldo_cent'));
    }
}
