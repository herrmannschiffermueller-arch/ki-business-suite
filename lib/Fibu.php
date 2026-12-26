<?php
declare(strict_types=1);

/** FIBU-Modus je Organisation (EÜR oder Doppelte Buchführung), Kontenrahmen (SKR03/SKR04) und Grundausstattung. */
final class Fibu
{
    public const MODI = ['euer' => 'Einnahmen-Überschuss-Rechnung (EÜR)', 'doppik' => 'Doppelte Buchführung'];

    /** Modus mit Kontenrahmen als Text, z. B. „Doppelte Buchführung (SKR03)“. */
    public static function modusText(array $org): string
    {
        $modus = $org['fibu_modus'] ?? null;
        return $modus === null || !isset(self::MODI[$modus]) ? 'noch nicht eingerichtet'
            : self::MODI[$modus] . ' – ' . Kontenrahmen::name(Kontenrahmen::vonOrg($org));
    }

    /**
     * Zahlungen an das Finanzamt und Erstattungen: ohne Umsatzsteuer gebucht, sie zählen nicht zum Nettoergebnis,
     * sondern nur in der Überleitung (Euer::auswertung()) und in der Liquidität.
     */
    public const UST_KATEGORIEN = ['einnahme' => 'Umsatzsteuer-Erstattung', 'ausgabe' => 'Umsatzsteuer-Zahlung ans Finanzamt'];

    /** Kauf von Anlagevermögen in der EÜR: netto keine Betriebsausgabe (zählt über die AfA), die Vorsteuer zählt beim Bezahlen. */
    public const ANLAGE_KATEGORIE = 'Anschaffung Anlagevermögen';
    public const ANLAGE_ERLOES = 'Erlöse aus Anlagenverkäufen';

    /** Kategorie beider Hälften einer Umbuchung zwischen eigenen Konten (EÜR); entsteht bei der ersten Umbuchung. */
    public const UMBUCHUNG_KATEGORIE = 'Umbuchung zwischen eigenen Konten';

    public const EUER_KATEGORIEN = [
        'einnahme' => ['Umsatzerlöse', 'Sonstige Erlöse', 'Zinserträge', self::ANLAGE_ERLOES, self::UST_KATEGORIEN['einnahme']],
        'ausgabe' => ['Wareneinkauf und Material', 'Fremdleistungen', 'Personalkosten', 'Raumkosten', 'Telefon und Internet',
            'Software und IT', 'Bürobedarf', 'Reisekosten', 'Kfz-Kosten', 'Werbung und Marketing', 'Fortbildung',
            'Versicherungen und Beiträge', 'Rechts- und Beratungskosten', 'Bankgebühren', 'Geringwertige Wirtschaftsgüter', 'Sonstige Ausgaben',
            self::ANLAGE_KATEGORIE, self::UST_KATEGORIEN['ausgabe']],
    ];

    // ---------- Auswertungen für Workflows ----------

    /**
     * Buchungen (ohne Stornos und stornierte), Einnahmen und Ausgaben (netto, in Cent) eines Monats ($monat = JJJJ-MM) in EÜR oder Doppik.
     * @return array{buchungen:int,einnahmen:int,ausgaben:int}
     */
    public static function monatsSumme(PDO $pdo, int $orgId, string $modus, string $monat): array
    {
        $von = $monat . '-01';
        $bis = date('Y-m-t', strtotime($von));
        $jahr = (int)substr($monat, 0, 4);
        $m = (int)substr($monat, 5, 2);
        if ($modus === 'euer') {
            $n = $pdo->prepare('SELECT COUNT(*) FROM kbs_euer_buchungen b WHERE b.org_id = ? AND b.datum BETWEEN ? AND ? AND b.storno_von_id IS NULL AND b.umbuchung_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM kbs_euer_buchungen s WHERE s.storno_von_id = b.id)');
            $n->execute([$orgId, $von, $bis]);
            $e = (new Euer($pdo, $orgId))->monatsergebnisse($jahr)[$m];
            return ['buchungen' => (int)$n->fetchColumn(), 'einnahmen' => (int)$e['einnahmen'], 'ausgaben' => (int)$e['ausgaben']];
        }
        $n = $pdo->prepare('SELECT COUNT(*) FROM kbs_dp_buchungen b WHERE b.org_id = ? AND b.datum BETWEEN ? AND ? AND b.storno_von_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM kbs_dp_buchungen s WHERE s.storno_von_id = b.id)');
        $n->execute([$orgId, $von, $bis]);
        $j = (new DpJahre($pdo, $orgId))->nachJahr($jahr);
        $e = $j === null ? ['einnahmen' => 0, 'ausgaben' => 0] : (new DpAuswertung($pdo, $orgId))->monatsergebnisse((int)$j['id'])[$m];
        return ['buchungen' => (int)$n->fetchColumn(), 'einnahmen' => (int)$e['einnahmen'], 'ausgaben' => (int)$e['ausgaben']];
    }

    /**
     * Umsatzsteuer-Zahllast (positiv) bzw. -Erstattung (negativ) in Cent für einen Zeitraum: Doppik aus der Voranmeldung, EÜR aus der Umsatzsteuer
     * der Einnahmen abzüglich der Vorsteuer der Ausgaben. Null bei fehlendem Geschäftsjahr.
     */
    public static function ustZahllast(PDO $pdo, int $orgId, string $modus, string $von, string $bis): int
    {
        if ($modus === 'euer') {
            $stmt = $pdo->prepare('SELECT typ, ust FROM kbs_euer_buchungen WHERE org_id = ? AND datum BETWEEN ? AND ?');
            $stmt->execute([$orgId, $von, $bis]);
            $summe = 0;
            foreach ($stmt->fetchAll() as $z) {
                $summe += ($z['typ'] === 'einnahme' ? 1 : -1) * Geld::ausDb($z['ust']);
            }
            return $summe;
        }
        $j = (new DpJahre($pdo, $orgId))->nachJahr((int)substr($von, 0, 4));
        return $j === null ? 0 : (int)(new DpAuswertung($pdo, $orgId))->ustva((int)$j['id'], $von, $bis)['zahllast'];
    }

    /**
     * Fällige Voranmeldungszeiträume zu einem Datum: [Anlass, Beschriftung, Ende, Frist, von, bis]. Frist = 10. des Monats nach Zeitraumende plus
     * Fristverschiebung; gemeldet wird von „Tage vorher“ bis zur Frist. $monate: 1 = monatlich, sonst vierteljährlich. Feiertage und Wochenenden bleiben unberücksichtigt.
     * @return list<array{0:string,1:string,2:string,3:string,4:string,5:string}>
     */
    public static function ustFristen(string $heute, int $tageVorher, int $monate, int $verschiebung): array
    {
        $aus = [];
        $namen = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
        $erster = date('Y-m-01', strtotime($heute));
        for ($i = 0; $i <= 5; $i++) {
            $ende = date('Y-m-t', strtotime("$erster -$i months"));
            $m = (int)date('n', strtotime($ende));
            $j = (int)date('Y', strtotime($ende));
            if ($monate !== 1 && $m % 3 !== 0) {
                continue;
            }
            $von = $monate === 1 ? date('Y-m-01', strtotime($ende)) : date('Y-m-01', strtotime(date('Y-m-01', strtotime($ende)) . ' -2 months'));
            $frist = date('Y-m-10', strtotime(date('Y-m-01', strtotime($ende)) . ' +' . (1 + max(0, min(1, $verschiebung))) . ' months'));
            if ($heute < date('Y-m-d', strtotime("$frist -$tageVorher days")) || $heute > $frist || $ende >= $heute) {
                continue;
            }
            $v = $verschiebung === 1 ? 'v1' : '';
            $aus[] = $monate === 1
                ? ['um' . $j . '-' . sprintf('%02d', $m) . $v, $namen[$m] . ' ' . $j, $ende, $frist, $von, $ende]
                : ['uq' . $j . '-' . intdiv($m, 3) . $v, intdiv($m, 3) . '. Quartal ' . $j, $ende, $frist, $von, $ende];
        }
        return $aus;
    }

    public static function anzahlBuchungen(PDO $pdo, int $orgId): int
    {
        $a = $pdo->prepare('SELECT (SELECT COUNT(*) FROM kbs_euer_buchungen WHERE org_id = ?) + (SELECT COUNT(*) FROM kbs_dp_buchungen WHERE org_id = ?)');
        $a->execute([$orgId, $orgId]);
        return (int)$a->fetchColumn();
    }

    /**
     * Setzt Modus und Kontenrahmen und legt die Grundausstattung an (EÜR: Bank-/Kassenkonto und Kategorien mit
     * Sachkonten; Doppik: Kontenplan des Kontenrahmens und laufendes Jahr). Ohne Kontenrahmen bleibt der bisherige.
     * Nur möglich, solange es keine Buchungen gibt. Ein Wechsel des Kontenrahmens ersetzt den Kontenplan der Doppik
     * und die Sachkonten der Standard-Kategorien. Läuft in einer vorhandenen Transaktion mit.
     */
    public static function einrichten(PDO $pdo, int $orgId, string $modus, ?string $kontenrahmen = null): void
    {
        if (!isset(self::MODI[$modus])) {
            throw new EingabeFehler('Bitte EÜR oder Doppelte Buchführung wählen.');
        }
        $bisher = Kontenrahmen::fuerOrgId($pdo, $orgId);
        $rahmen = $kontenrahmen === null ? $bisher : Kontenrahmen::pruefen($kontenrahmen);
        if ($rahmen === null) {
            throw new EingabeFehler('Bitte den Kontenrahmen SKR03 oder SKR04 wählen.');
        }
        if (self::anzahlBuchungen($pdo, $orgId) > 0) {
            throw new EingabeFehler('Art der Buchführung und Kontenrahmen lassen sich nur ändern, solange es noch keine Buchungen gibt.');
        }
        $alt = $pdo->prepare('SELECT fibu_modus FROM kbs_organisationen WHERE id = ?');
        $alt->execute([$orgId]);
        if (($modus !== $alt->fetchColumn() || $rahmen !== $bisher) && Anlagen::anzahl($pdo, $orgId) > 0) {
            throw new EingabeFehler('Im Anlagenverzeichnis sind Anlagen erfasst. Bitte zuerst dort löschen.');
        }
        $pdo->prepare('UPDATE kbs_organisationen SET fibu_modus = ?, kontenrahmen = ? WHERE id = ?')->execute([$modus, $rahmen, $orgId]);
        if ($rahmen !== $bisher) {
            // Kein Konto ist bebucht (siehe oben): Kontenplan neu aus dem gewählten Kontenrahmen.
            $pdo->prepare('DELETE FROM kbs_dp_konten WHERE org_id = ?')->execute([$orgId]);
        }
        if ($modus === 'euer') {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM kbs_euer_konten WHERE org_id = ?');
            $stmt->execute([$orgId]);
            if ((int)$stmt->fetchColumn() === 0) {
                $pdo->prepare("INSERT INTO kbs_euer_konten (org_id, name, art, anfangsbestand) VALUES (?, 'Geschäftskonto', 'bank', ?), (?, 'Kasse', 'kasse', ?)")
                    ->execute([$orgId, Tresor::zu($orgId, '0.00'), $orgId, Tresor::zu($orgId, '0.00')]);
            }
            $kat = $pdo->prepare('INSERT IGNORE INTO kbs_euer_kategorien (org_id, name, typ) VALUES (?, ?, ?)');
            $konto = $pdo->prepare('UPDATE kbs_euer_kategorien SET konto = ? WHERE org_id = ? AND typ = ? AND name = ?');
            foreach (self::EUER_KATEGORIEN as $typ => $namen) {
                foreach ($namen as $name) {
                    $kat->execute([$orgId, $name, $typ]);
                    $konto->execute([Kontenrahmen::euerKonto($rahmen, $name), $orgId, $typ, $name]);
                }
            }
        } else {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM kbs_dp_konten WHERE org_id = ?');
            $stmt->execute([$orgId]);
            if ((int)$stmt->fetchColumn() === 0) {
                $ins = $pdo->prepare('INSERT INTO kbs_dp_konten (org_id, nummer, bezeichnung, klasse, art, ust_schluessel) VALUES (?, ?, ?, ?, ?, ?)');
                foreach (Kontenrahmen::konten($rahmen) as [$nummer, $bez, $art, $ust]) {
                    $ins->execute([$orgId, $nummer, $bez, (int)$nummer[0], $art, $ust]);
                }
            }
            $jahre = new DpJahre($pdo, $orgId);
            $jahr = (int)date('Y');
            if ($jahre->nachJahr($jahr) === null) {
                $jahre->anlegen($jahr);
            }
        }
    }
}
