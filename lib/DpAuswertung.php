<?php
declare(strict_types=1);

/** Kontoblatt, Summen- und Saldenliste, GuV, Bilanz und UStVA der Doppelten Buchführung je Organisation. */
final class DpAuswertung
{
    // Soll und Haben sind verschlüsselt: SQL liefert die Zeilen, die Summen rechnet PHP.

    // GuV- und Bilanzgliederung sowie liquide Mittel hängen vom Kontenrahmen der Organisation ab (Kontenrahmen).

    private ?string $rahmen = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Kontenrahmen der Organisation (skr03|skr04). */
    public function rahmen(): string
    {
        return $this->rahmen ??= Kontenrahmen::fuerOrgId($this->pdo, $this->orgId);
    }

    public function kontoblatt(int $kontoId, int $jahrId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.datum, b.belegnummer, b.`text`, z.soll, z.haben
             FROM kbs_dp_zeilen z JOIN kbs_dp_buchungen b ON b.id = z.buchung_id
             WHERE z.konto_id = ? AND b.jahr_id = ? AND b.org_id = ? ORDER BY b.datum, b.id, z.id'
        );
        $stmt->execute([$kontoId, $jahrId, $this->orgId]);
        $saldo = $summeSoll = $summeHaben = 0;
        $zeilen = [];
        foreach ($stmt->fetchAll() as $z) {
            $soll = Geld::ausDb($z['soll']);
            $haben = Geld::ausDb($z['haben']);
            $saldo += $soll - $haben;
            $summeSoll += $soll;
            $summeHaben += $haben;
            $zeilen[] = ['datum' => $z['datum'], 'belegnummer' => $z['belegnummer'], 'text' => $z['text'], 'soll' => $soll, 'haben' => $haben, 'saldo' => $saldo];
        }
        return ['zeilen' => $zeilen, 'soll' => $summeSoll, 'haben' => $summeHaben, 'saldo' => $saldo];
    }

    public function susa(int $jahrId, ?string $von = null, ?string $bis = null): array
    {
        $sql = 'SELECT k.id, k.nummer, k.bezeichnung, k.art, z.soll, z.haben
                FROM kbs_dp_zeilen z JOIN kbs_dp_buchungen b ON b.id = z.buchung_id JOIN kbs_dp_konten k ON k.id = z.konto_id
                WHERE b.jahr_id = ? AND b.org_id = ?';
        $p = [$jahrId, $this->orgId];
        if ($von !== null && $bis !== null) {
            $sql .= ' AND b.datum BETWEEN ? AND ?';
            array_push($p, $von, $bis);
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY k.nummer');
        $stmt->execute($p);
        $je = [];
        foreach ($stmt->fetchAll() as $z) {
            $id = (int)$z['id'];
            $je[$id] ??= ['id' => $id, 'nummer' => $z['nummer'], 'bezeichnung' => $z['bezeichnung'], 'art' => $z['art'], 'soll' => 0, 'haben' => 0];
            $je[$id]['soll'] += Geld::ausDb($z['soll']);
            $je[$id]['haben'] += Geld::ausDb($z['haben']);
        }
        $zeilen = [];
        $summeSoll = $summeHaben = 0;
        foreach ($je as $z) {
            $z['saldo'] = $z['soll'] - $z['haben'];
            $zeilen[] = $z;
            $summeSoll += $z['soll'];
            $summeHaben += $z['haben'];
        }
        return ['zeilen' => $zeilen, 'soll' => $summeSoll, 'haben' => $summeHaben];
    }

    /** Konten in den Bereichen [[von, bis], …], optional nur einer Kontoart. */
    private function gruppe(array $salden, array $bereiche, ?string $art, bool $sollPositiv): array
    {
        $konten = [];
        $summe = 0;
        foreach ($salden as $z) {
            $n = substr($z['nummer'], 0, 4);
            $drin = false;
            foreach ($bereiche as [$von, $bis]) {
                $drin = $drin || ($n >= $von && $n <= $bis);
            }
            if (!$drin || ($art !== null && $z['art'] !== $art)) {
                continue;
            }
            $betrag = $sollPositiv ? $z['soll'] - $z['haben'] : $z['haben'] - $z['soll'];
            if ($betrag === 0) {
                continue;
            }
            $konten[] = ['nummer' => $z['nummer'], 'bezeichnung' => $z['bezeichnung'], 'betrag' => $betrag];
            $summe += $betrag;
        }
        return ['konten' => $konten, 'summe' => $summe];
    }

    public function guv(int $jahrId, ?string $von = null, ?string $bis = null): array
    {
        $salden = $this->susa($jahrId, $von, $bis)['zeilen'];
        $gruppen = [];
        $ertrag = $aufwand = 0;
        foreach (Kontenrahmen::guv($this->rahmen()) as [$titel, $bereiche, $filter, $art]) {
            $g = $this->gruppe($salden, $bereiche, $filter, $art === 'aufwand');
            $gruppen[] = ['titel' => $titel, 'art' => $art, 'summe' => $g['summe'], 'konten' => $g['konten']];
            $art === 'ertrag' ? $ertrag += $g['summe'] : $aufwand += $g['summe'];
        }
        return ['gruppen' => $gruppen, 'ertrag' => $ertrag, 'aufwand' => $aufwand, 'ergebnis' => $ertrag - $aufwand];
    }

    public function bilanz(int $jahrId): array
    {
        $salden = $this->susa($jahrId)['zeilen'];
        $ergebnis = $this->guv($jahrId)['ergebnis'];
        $aktiva = [];
        $aktivaSumme = 0;
        foreach (Kontenrahmen::aktiva($this->rahmen()) as [$titel, $bereiche, $filter]) {
            $g = $this->gruppe($salden, $bereiche, $filter, true);
            $aktiva[] = ['titel' => $titel, 'summe' => $g['summe'], 'konten' => $g['konten']];
            $aktivaSumme += $g['summe'];
        }
        $passiva = [];
        $passivaSumme = 0;
        foreach (Kontenrahmen::passiva($this->rahmen()) as $i => [$titel, $bereiche, $filter]) {
            $g = $this->gruppe($salden, $bereiche, $filter, false);
            if ($i === 0) {
                $g['konten'][] = ['nummer' => '', 'bezeichnung' => 'Jahresergebnis', 'betrag' => $ergebnis];
                $g['summe'] += $ergebnis;
            }
            $passiva[] = ['titel' => $titel, 'summe' => $g['summe'], 'konten' => $g['konten']];
            $passivaSumme += $g['summe'];
        }
        return ['aktiva' => $aktiva, 'aktiva_summe' => $aktivaSumme, 'passiva' => $passiva, 'passiva_summe' => $passivaSumme,
            'ergebnis' => $ergebnis, 'differenz' => $aktivaSumme - $passivaSumme];
    }

    public function ustva(int $jahrId, string $von, string $bis): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT z.ust_schluessel AS schluessel, z.automatisch AS auto, z.soll, z.haben
             FROM kbs_dp_zeilen z JOIN kbs_dp_buchungen b ON b.id = z.buchung_id
             WHERE b.jahr_id = ? AND b.org_id = ? AND b.datum BETWEEN ? AND ? AND z.ust_schluessel IS NOT NULL'
        );
        $stmt->execute([$jahrId, $this->orgId, $von, $bis]);
        $posten = [];
        foreach (array_keys(DpBuchungen::UST_SAETZE) as $s) {
            $posten[$s] = ['bemessung' => 0, 'steuer' => 0];
        }
        foreach ($stmt->fetchAll() as $z) {
            $soll = Geld::ausDb($z['soll']);
            $haben = Geld::ausDb($z['haben']);
            $betrag = str_starts_with($z['schluessel'], 'ust') ? $haben - $soll : $soll - $haben;
            $posten[$z['schluessel']][(int)$z['auto'] === 1 ? 'steuer' : 'bemessung'] += $betrag;
        }
        $ust = $posten['ust19']['steuer'] + $posten['ust7']['steuer'];
        $vst = $posten['vst19']['steuer'] + $posten['vst7']['steuer'];
        return ['posten' => $posten, 'ust_summe' => $ust, 'vst_summe' => $vst, 'zahllast' => $ust - $vst];
    }

    /** Ergebnis (Ertrag − Aufwand) je Monat 1–12 für das Dashboard. */
    public function monatsergebnisse(int $jahrId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT MONTH(b.datum) AS m, k.art, z.soll, z.haben
             FROM kbs_dp_zeilen z JOIN kbs_dp_buchungen b ON b.id = z.buchung_id JOIN kbs_dp_konten k ON k.id = z.konto_id
             WHERE b.jahr_id = ? AND b.org_id = ? AND k.art IN (\'ertrag\', \'aufwand\')'
        );
        $stmt->execute([$jahrId, $this->orgId]);
        $monate = array_fill(1, 12, ['einnahmen' => 0, 'ausgaben' => 0]);
        foreach ($stmt->fetchAll() as $z) {
            $soll = Geld::ausDb($z['soll']);
            $haben = Geld::ausDb($z['haben']);
            if ($z['art'] === 'ertrag') {
                $monate[(int)$z['m']]['einnahmen'] += $haben - $soll;
            } else {
                $monate[(int)$z['m']]['ausgaben'] += $soll - $haben;
            }
        }
        return $monate;
    }

    /** Bereich der Finanzkonten als Text, z. B. „1600–1899“ (SKR04) bzw. „1000–1299“ (SKR03). */
    public function liquideText(): string
    {
        return implode('–', Kontenrahmen::liquide($this->rahmen()));
    }

    /**
     * Saldo der Finanzkonten (Kasse/Bank, Bereich je Kontenrahmen) über alle Jahre. Anfangsbestände (Buchungen gegen 9000)
     * zählen je Konto nur im ersten bebuchten Jahr: danach stecken sie schon in den Bewegungen der Vorjahre.
     */
    public function liquiditaet(): int
    {
        [$von, $bis] = Kontenrahmen::liquide($this->rahmen());
        $stmt = $this->pdo->prepare(
            "SELECT z.konto_id, j.jahr, z.soll, z.haben,
                    EXISTS(SELECT 1 FROM kbs_dp_zeilen v JOIN kbs_dp_konten vk ON vk.id = v.konto_id WHERE v.buchung_id = b.id AND vk.nummer = '9000') AS vortrag
             FROM kbs_dp_zeilen z JOIN kbs_dp_buchungen b ON b.id = z.buchung_id JOIN kbs_dp_jahre j ON j.id = b.jahr_id JOIN kbs_dp_konten k ON k.id = z.konto_id
             WHERE b.org_id = ? AND k.nummer BETWEEN ? AND ? ORDER BY j.jahr, b.id"
        );
        $stmt->execute([$this->orgId, $von, $bis]);
        $saldo = 0;
        $erstes = [];
        foreach ($stmt->fetchAll() as $z) {
            $erstes[$z['konto_id']] ??= (int)$z['jahr'];
            if ((int)$z['vortrag'] === 1 && (int)$z['jahr'] !== $erstes[$z['konto_id']]) {
                continue;
            }
            $saldo += Geld::ausDb($z['soll']) - Geld::ausDb($z['haben']);
        }
        return $saldo;
    }

    public static function zeitraum(int $jahr, string $art, int $nummer): array
    {
        if ($art === 'monat' && $nummer >= 1 && $nummer <= 12) {
            $von = new DateTimeImmutable(sprintf('%04d-%02d-01', $jahr, $nummer));
            return [$von->format('Y-m-d'), $von->modify('last day of this month')->format('Y-m-d')];
        }
        if ($art === 'quartal' && $nummer >= 1 && $nummer <= 4) {
            $von = new DateTimeImmutable(sprintf('%04d-%02d-01', $jahr, ($nummer - 1) * 3 + 1));
            return [$von->format('Y-m-d'), $von->modify('+2 months')->modify('last day of this month')->format('Y-m-d')];
        }
        if ($art === 'jahr') {
            return ["$jahr-01-01", "$jahr-12-31"];
        }
        throw new EingabeFehler('Ungültiger Zeitraum.');
    }
}
