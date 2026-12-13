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
            $sql .= ' AND aktiv = 1';
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY typ, name');
        $stmt->execute($p);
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
     * Bei Kleinunternehmern wird die Umsatzsteuer auf 0 gesetzt.
     */
    public function buchen(array $d, bool $kleinunternehmer = false, ?int $rechnungId = null): int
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
        $text = trim((string)($d['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 255) {
            throw new EingabeFehler('Bitte einen Buchungstext angeben (höchstens 255 Zeichen).');
        }
        $brutto = (int)($d['brutto'] ?? 0);
        if ($brutto <= 0 || $brutto > Geld::MAX_CENT) {
            throw new EingabeFehler('Der Betrag muss größer als 0 sein.');
        }
        $satz = $kleinunternehmer ? 0 : (int)($d['ust_satz'] ?? 0);
        if (!in_array($satz, self::UST_SAETZE, true)) {
            throw new EingabeFehler('Der Umsatzsteuersatz muss 0, 7 oder 19 % sein.');
        }
        [$netto, $ust] = Geld::ausBrutto($brutto, $satz);
        return $this->schreiben($datum, $typ, (int)$konto['id'], (int)$kat['id'], $text, $brutto, $satz, $netto, $ust, $rechnungId, null);
    }

    /**
     * Erlösminderung (Auszahlung einer Gutschrift bzw. Rest einer verrechneten Rechnung): eine negative Einnahme mit
     * Umsatzsteuersatz, damit Erlöse und Umsatzsteuer sinken und keine Vorsteuer entsteht. $d wie bei buchen(), ohne typ;
     * brutto ist der Betrag der Minderung (Cent > 0).
     */
    public function erloesminderung(array $d, bool $kleinunternehmer, int $rechnungId): int
    {
        $brutto = (int)($d['brutto'] ?? 0);
        if ($brutto <= 0 || $brutto > Geld::MAX_CENT) {
            throw new EingabeFehler('Der Betrag der Erlösminderung muss größer als 0 sein.');
        }
        $kat = $this->kategorie((int)($d['kategorie_id'] ?? 0));
        if ($kat === null || $kat['typ'] !== 'einnahme') {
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
        return $this->schreiben($datum, 'einnahme', (int)$konto['id'], (int)$kat['id'], $text, -$brutto, $satz, -$netto, -$ust, $rechnungId, null);
    }

    private function schreiben(string $datum, string $typ, int $kontoId, int $katId, string $text, int $brutto, int $satz, int $netto, int $ust, ?int $rechnungId, ?int $stornoVon): int
    {
        $jahr = (int)substr($datum, 0, 4);
        $beleg = sprintf('EB-%04d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'euer_beleg', $jahr), $jahr);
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
        return $this->schreiben($datum ?? date('Y-m-d'), $b['typ'], (int)$b['konto_id'], (int)$b['kategorie_id'], 'Storno zu ' . $b['belegnummer'],
            -Geld::ausDb($b['brutto']), (int)$b['ust_satz'], -Geld::ausDb($b['netto']), -Geld::ausDb($b['ust']), null, $id);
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

    public function auswertung(int $jahr): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.name, c.konto, b.typ, b.netto, b.ust FROM kbs_euer_buchungen b JOIN kbs_euer_kategorien c ON c.id = b.kategorie_id
             WHERE b.org_id = ? AND b.datum BETWEEN ? AND ?'
        );
        $stmt->execute([$this->orgId, "$jahr-01-01", "$jahr-12-31"]);
        // Summen je Kategorie in PHP (die Beträge sind verschlüsselt)
        $je = ['einnahme' => [], 'ausgabe' => []];
        $summe = ['einnahme' => 0, 'ausgabe' => 0];
        $ust = ['einnahme' => 0, 'ausgabe' => 0];
        foreach ($stmt->fetchAll() as $z) {
            $netto = Geld::ausDb($z['netto']);
            $je[$z['typ']][(int)$z['id']] ??= ['name' => $z['name'], 'konto' => $z['konto'], 'netto' => 0];
            $je[$z['typ']][(int)$z['id']]['netto'] += $netto;
            $summe[$z['typ']] += $netto;
            $ust[$z['typ']] += Geld::ausDb($z['ust']);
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
        ];
    }

    /** Einnahmen und Ausgaben netto je Monat 1–12. */
    public function monatsergebnisse(int $jahr): array
    {
        $stmt = $this->pdo->prepare('SELECT MONTH(datum) AS m, typ, netto FROM kbs_euer_buchungen WHERE org_id = ? AND datum BETWEEN ? AND ?');
        $stmt->execute([$this->orgId, "$jahr-01-01", "$jahr-12-31"]);
        $monate = array_fill(1, 12, ['einnahmen' => 0, 'ausgaben' => 0]);
        foreach ($stmt->fetchAll() as $z) {
            $monate[(int)$z['m']][$z['typ'] === 'einnahme' ? 'einnahmen' : 'ausgaben'] += Geld::ausDb($z['netto']);
        }
        return $monate;
    }

    public function liquiditaet(): int
    {
        return array_sum(array_column($this->konten(), 'saldo_cent'));
    }
}
