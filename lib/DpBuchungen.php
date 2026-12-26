<?php
declare(strict_types=1);

/** Buchungskern der Doppelten Buchführung (übernommen aus Ki-Tools/Doppelte-Buchführung, um org_id erweitert). */
final class DpBuchungen
{
    public const UST_SAETZE = ['vst19' => 19, 'vst7' => 7, 'ust19' => 19, 'ust7' => 7];
    public const UST_BEZEICHNUNG = ['vst19' => 'Vorsteuer 19 %', 'vst7' => 'Vorsteuer 7 %', 'ust19' => 'Umsatzsteuer 19 %', 'ust7' => 'Umsatzsteuer 7 %'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /**
     * Legt einen Buchungssatz an. $zeilen: ['konto' => Kontonummer, 'soll' => Cent, 'haben' => Cent, 'ust' => ?Schlüssel].
     * Mit Steuerschlüssel gilt der Betrag als Brutto; die Steuerzeile wird ergänzt.
     * $beleg: Nummer der Rechnung (RE-…, ER-…), sonst BU-….
     */
    public function buchen(string $datum, string $text, array $zeilen, ?int $rechnungId = null, ?string $beleg = null, bool $ausApp = false): int
    {
        [$jahr, $datum, $text, $aufgeloest] = $this->aufloesen($datum, $text, $zeilen);
        if ($rechnungId === null && ($doppelt = RechnungGebucht::doppikDoppelt($this->pdo, $this->orgId, $text, $aufgeloest)) !== null) {
            throw new EingabeFehler($doppelt);
        }
        if (!$ausApp && $rechnungId === null && ($doppelt = ReiseGebucht::doppelt($this->pdo, $this->orgId, $text, (int)array_sum(array_column($aufgeloest, 'soll')))) !== null) {
            throw new EingabeFehler($doppelt);
        }
        return $this->schreiben($jahr, $datum, $text, $aufgeloest, null, $rechnungId, $beleg);
    }

    /**
     * Bucht die Zeilen mit vertauschten Seiten (wie ein Storno, aber ohne Bezug auf eine Buchung): Die Zeilen werden wie
     * bei buchen() angegeben und geprüft, danach tauschen Soll und Haben, die Steuerschlüssel bleiben. So mindert eine
     * Gutschrift Erlöse und Umsatzsteuer, ohne dass Vorsteuer entsteht.
     */
    public function buchenUmgekehrt(string $datum, string $text, array $zeilen, ?int $rechnungId = null, ?string $beleg = null): int
    {
        [$jahr, $datum, $text, $aufgeloest] = $this->aufloesen($datum, $text, $zeilen);
        $getauscht = array_map(fn(array $z) => ['soll' => $z['haben'], 'haben' => $z['soll']] + $z, $aufgeloest);
        return $this->schreiben($jahr, $datum, $text, $getauscht, null, $rechnungId, $beleg);
    }

    /**
     * Anfangsbestände (nur für DpVortrag): Zeilen mit konto_id, ohne Steuerschlüssel. Anders als buchen() auch auf
     * stillgelegte Konten, denn deren Restbestand geht mit ins neue Jahr.
     * @param list<array{konto_id:int, soll:int, haben:int}> $zeilen
     */
    public function vortragen(string $datum, string $text, array $zeilen): int
    {
        if (array_sum(array_column($zeilen, 'soll')) !== array_sum(array_column($zeilen, 'haben'))) {
            throw new RuntimeException('Der Vortrag ist nicht ausgeglichen.');
        }
        return $this->schreiben($this->offenesJahr($this->pruefeDatum($datum)), $datum, $text,
            array_map(fn($z) => $z + ['ust' => null, 'automatisch' => 0], $zeilen), null, null);
    }

    /** Prüft einen Buchungssatz und löst Steuerschlüssel in Netto- und Steuerzeilen auf. @return array{0: array, 1: string, 2: string, 3: list<array>} */
    private function aufloesen(string $datum, string $text, array $zeilen): array
    {
        $datum = $this->pruefeDatum($datum);
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 255) {
            throw new EingabeFehler('Der Buchungstext darf nicht leer und höchstens 255 Zeichen lang sein.');
        }
        if (count($zeilen) < 2) {
            throw new EingabeFehler('Ein Buchungssatz braucht mindestens zwei Zeilen.');
        }
        $jahr = $this->offenesJahr($datum);
        $konten = new DpKonten($this->pdo, $this->orgId);
        $aufgeloest = [];
        foreach (array_values($zeilen) as $i => $z) {
            $nr = $i + 1;
            $nummer = trim((string)($z['konto'] ?? ''));
            $konto = $konten->nachNummer($nummer);
            if ($konto === null) {
                throw new EingabeFehler("Zeile {$nr}: Das Konto „{$nummer}“ gibt es nicht.");
            }
            if ((int)$konto['aktiv'] !== 1) {
                throw new EingabeFehler("Zeile {$nr}: Das Konto {$nummer} ist nicht aktiv.");
            }
            $soll = (int)($z['soll'] ?? 0);
            $haben = (int)($z['haben'] ?? 0);
            if ($soll < 0 || $haben < 0) {
                throw new EingabeFehler("Zeile {$nr}: Beträge müssen positiv sein.");
            }
            if ($soll > Geld::MAX_CENT || $haben > Geld::MAX_CENT) {
                throw new EingabeFehler("Zeile {$nr}: Der Betrag ist zu groß.");
            }
            if (($soll > 0) === ($haben > 0)) {
                throw new EingabeFehler("Zeile {$nr}: Genau eine Seite (Soll oder Haben) braucht einen Betrag größer 0.");
            }
            $ust = isset($z['ust']) && $z['ust'] !== '' ? (string)$z['ust'] : null;
            foreach ($this->zeileAufloesen($nr, $konto, $soll, $haben, $ust, $konten) as $r) {
                $aufgeloest[] = $r;
            }
        }
        $summeSoll = array_sum(array_column($aufgeloest, 'soll'));
        $summeHaben = array_sum(array_column($aufgeloest, 'haben'));
        if ($summeSoll !== $summeHaben) {
            throw new EingabeFehler('Der Buchungssatz ist nicht ausgeglichen: Soll ' . Geld::format($summeSoll) . ' ≠ Haben ' . Geld::format($summeHaben) . '.');
        }
        return [$jahr, $datum, $text, $aufgeloest];
    }

    public function stornieren(int $id): int
    {
        $original = $this->buchung($id) ?? throw new EingabeFehler('Die Buchung wurde nicht gefunden.');
        if ($original['storno_von_id'] !== null) {
            throw new EingabeFehler('Eine Stornobuchung kann nicht storniert werden.');
        }
        if ($original['storniert']) {
            throw new EingabeFehler('Die Buchung ' . $original['belegnummer'] . ' ist bereits storniert.');
        }
        $jahr = $this->offenesJahr($original['datum']);
        $zeilen = [];
        foreach ($original['zeilen'] as $z) {
            $zeilen[] = ['konto_id' => $z['konto_id'], 'soll' => $z['haben'], 'haben' => $z['soll'], 'ust' => $z['ust_schluessel'], 'automatisch' => $z['automatisch']];
        }
        return $this->schreiben($jahr, $original['datum'], 'Storno zu ' . $original['belegnummer'], $zeilen, $id, null);
    }

    private function zeileAufloesen(int $nr, array $konto, int $soll, int $haben, ?string $ust, DpKonten $konten): array
    {
        if ($ust === null) {
            return [['konto_id' => (int)$konto['id'], 'soll' => $soll, 'haben' => $haben, 'ust' => null, 'automatisch' => 0]];
        }
        if (!isset(self::UST_SAETZE[$ust])) {
            throw new EingabeFehler("Zeile {$nr}: Unbekannter Steuerschlüssel „{$ust}“.");
        }
        if ($konto['ust_schluessel'] !== null) {
            throw new EingabeFehler("Zeile {$nr}: Auf einem Steuerkonto ({$konto['nummer']}) ist kein Steuerschlüssel möglich.");
        }
        $seite = str_starts_with($ust, 'vst') ? 'soll' : 'haben';
        if (($seite === 'soll' && $soll === 0) || ($seite === 'haben' && $haben === 0)) {
            throw new EingabeFehler("Zeile {$nr}: Der Schlüssel {$ust} gehört auf die " . ($seite === 'soll' ? 'Soll' : 'Haben') . '-Seite.');
        }
        $steuerkonto = $konten->nachUstSchluessel($ust) ?? throw new EingabeFehler("Zeile {$nr}: Für den Schlüssel {$ust} gibt es kein Steuerkonto.");
        [$netto, $steuer] = Geld::ausBrutto($soll + $haben, self::UST_SAETZE[$ust]);
        $zeile = fn(int $kontoId, int $betrag, int $auto) => [
            'konto_id' => $kontoId, 'soll' => $seite === 'soll' ? $betrag : 0, 'haben' => $seite === 'haben' ? $betrag : 0,
            'ust' => $ust, 'automatisch' => $auto,
        ];
        $ergebnis = [$zeile((int)$konto['id'], $netto, 0)];
        if ($steuer > 0) {
            $ergebnis[] = $zeile((int)$steuerkonto['id'], $steuer, 1);
        }
        return $ergebnis;
    }

    private function offenesJahr(string $datum): array
    {
        $jahr = (new DpJahre($this->pdo, $this->orgId))->fuerDatum($datum);
        if ($jahr === null) {
            throw new EingabeFehler('Für das Datum ' . date('d.m.Y', strtotime($datum)) . ' gibt es kein Geschäftsjahr. Bitte zuerst unter „Geschäftsjahre“ anlegen.');
        }
        if ((int)$jahr['gesperrt'] === 1) {
            throw new EingabeFehler(self::gesperrt((int)$jahr['jahr']));
        }
        return $jahr;
    }

    private static function gesperrt(int $jahr): string
    {
        return "Das Geschäftsjahr $jahr ist gesperrt. Ein Administrator kann es unter FIBU → Jahresabschluss wieder öffnen.";
    }

    private function pruefeDatum(string $datum): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if ($d === false || $d->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('„' . $datum . '“ ist kein gültiges Datum.');
        }
        return $datum;
    }

    private function schreiben(array $jahr, string $datum, string $text, array $zeilen, ?int $stornoVon, ?int $rechnungId, ?string $beleg = null): int
    {
        $eigene = !$this->pdo->inTransaction();
        if ($eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            // Hält das Jahr fest: Ein gleichzeitig laufender Abschluss ist entweder fertig (dann abgelehnt) oder wartet
            $offen = $this->pdo->prepare('SELECT gesperrt FROM kbs_dp_jahre WHERE id = ? AND org_id = ? LOCK IN SHARE MODE');
            $offen->execute([$jahr['id'], $this->orgId]);
            if ((int)$offen->fetchColumn() === 1) {
                throw new EingabeFehler(self::gesperrt((int)$jahr['jahr']));
            }
            $beleg = $beleg !== null ? Zaehler::belegZu($this->pdo, $this->orgId, 'kbs_dp_buchungen', $beleg)
                : sprintf('BU-%04d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'dp_beleg', (int)$jahr['jahr']), (int)$jahr['jahr']);
            $this->pdo->prepare('INSERT INTO kbs_dp_buchungen (org_id, jahr_id, belegnummer, datum, `text`, storno_von_id, rechnung_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $jahr['id'], $beleg, $datum, Tresor::zu($this->orgId, $text), $stornoVon, $rechnungId]);
            $id = (int)$this->pdo->lastInsertId();
            $ins = $this->pdo->prepare('INSERT INTO kbs_dp_zeilen (buchung_id, konto_id, soll, haben, ust_schluessel, automatisch) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($zeilen as $z) {
                $ins->execute([$id, $z['konto_id'], Tresor::zu($this->orgId, Geld::fuerDb($z['soll'])), Tresor::zu($this->orgId, Geld::fuerDb($z['haben'])),
                    $z['ust'], $z['automatisch']]);
            }
            if ($eigene) {
                $this->pdo->commit();
            }
            return $id;
        } catch (Throwable $e) {
            if ($eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function buchung(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.id, b.jahr_id, b.belegnummer, b.datum, b.`text`, b.storno_von_id, b.rechnung_id,
                    EXISTS(SELECT 1 FROM kbs_dp_buchungen s WHERE s.storno_von_id = b.id) AS storniert
             FROM kbs_dp_buchungen b WHERE b.id = ? AND b.org_id = ?'
        );
        $stmt->execute([$id, $this->orgId]);
        $b = $stmt->fetch();
        if (!$b) {
            return null;
        }
        $b['storniert'] = (bool)$b['storniert'];
        $b['zeilen'] = $this->zeilenZu([$id])[$id] ?? [];
        return $b;
    }

    public function journal(int $jahrId, int $grenze = 0): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.id, b.jahr_id, b.belegnummer, b.datum, b.`text`, b.storno_von_id, b.rechnung_id,
                    EXISTS(SELECT 1 FROM kbs_dp_buchungen s WHERE s.storno_von_id = b.id) AS storniert
             FROM kbs_dp_buchungen b WHERE b.jahr_id = ? AND b.org_id = ? ORDER BY b.datum DESC, b.id DESC' . ($grenze > 0 ? ' LIMIT ' . $grenze : '')
        );
        $stmt->execute([$jahrId, $this->orgId]);
        $buchungen = $stmt->fetchAll();
        $zeilen = $this->zeilenZu(array_map(fn($b) => (int)$b['id'], $buchungen));
        foreach ($buchungen as &$b) {
            $b['storniert'] = (bool)$b['storniert'];
            $b['zeilen'] = $zeilen[(int)$b['id']] ?? [];
        }
        return $buchungen;
    }

    private function zeilenZu(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $platzhalter = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT z.buchung_id, z.id, z.konto_id, k.nummer, k.bezeichnung, z.soll, z.haben, z.ust_schluessel, z.automatisch
             FROM kbs_dp_zeilen z JOIN kbs_dp_konten k ON k.id = z.konto_id
             WHERE z.buchung_id IN (' . $platzhalter . ') AND k.org_id = ? ORDER BY z.id'
        );
        $stmt->execute([...$ids, $this->orgId]);
        $je = [];
        foreach ($stmt->fetchAll() as $z) {
            $je[(int)$z['buchung_id']][] = [
                'id' => (int)$z['id'], 'konto_id' => (int)$z['konto_id'], 'nummer' => $z['nummer'], 'bezeichnung' => $z['bezeichnung'],
                'soll' => Geld::ausDb($z['soll']), 'haben' => Geld::ausDb($z['haben']), 'ust_schluessel' => $z['ust_schluessel'], 'automatisch' => (int)$z['automatisch'],
            ];
        }
        return $je;
    }
}
