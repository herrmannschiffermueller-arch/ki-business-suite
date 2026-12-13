<?php
declare(strict_types=1);

/**
 * Einkauf, strategisch: Ausgabenanalyse aus der FIBU (EÜR: Ausgaben netto je Kategorie; Doppik: Aufwandskonten der GuV).
 * Liefert Posten mit Anteil und ABC-Klasse (A bis 80 % der Ausgaben, B bis 95 %, C Rest), Vorjahresvergleich, Monatsverlauf
 * mit Auffälligkeiten und regelbasierte Hinweise; die KI (EinkaufAgent::ausgabenKommentar()) fasst das als Einkaufsempfehlung zusammen.
 */
final class Ausgaben
{
    public function __construct(private PDO $pdo, private int $orgId, private string $modus)
    {
    }

    /** Geschäftsjahre, für die es Daten gibt (absteigend). */
    public function jahre(): array
    {
        if ($this->modus === 'doppik') {
            $jahre = array_map('intval', array_column((new DpJahre($this->pdo, $this->orgId))->liste(), 'jahr'));
        } else {
            $stmt = $this->pdo->prepare('SELECT DISTINCT YEAR(datum) FROM kbs_euer_buchungen WHERE org_id = ?');
            $stmt->execute([$this->orgId]);
            $jahre = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        rsort($jahre);
        return $jahre;
    }

    /** Ausgabenposten eines Jahres, größte zuerst. @return list<array{name:string, betrag:int}> Beträge in Cent */
    public function posten(int $jahr): array
    {
        $liste = [];
        if ($this->modus === 'doppik') {
            $dp = new DpJahre($this->pdo, $this->orgId);
            foreach ($dp->liste() as $j) {
                if ((int)$j['jahr'] === $jahr) {
                    foreach ((new DpAuswertung($this->pdo, $this->orgId))->guv((int)$j['id'])['gruppen'] as $g) {
                        if ($g['art'] === 'aufwand') {
                            foreach ($g['konten'] as $k) {
                                $liste[] = ['name' => $k['nummer'] . ' ' . $k['bezeichnung'], 'betrag' => (int)$k['betrag']];
                            }
                        }
                    }
                }
            }
        } else {
            foreach ((new Euer($this->pdo, $this->orgId))->auswertung($jahr)['ausgaben'] as $k) {
                $liste[] = ['name' => (string)$k['name'], 'betrag' => (int)$k['netto']];
            }
        }
        $liste = array_values(array_filter($liste, fn($p) => $p['betrag'] > 0));
        usort($liste, fn($a, $b) => $b['betrag'] <=> $a['betrag']);
        return $liste;
    }

    /** Ausgaben je Monat 1 bis 12 in Cent. */
    public function monate(int $jahr): array
    {
        if ($this->modus === 'doppik') {
            foreach ((new DpJahre($this->pdo, $this->orgId))->liste() as $j) {
                if ((int)$j['jahr'] === $jahr) {
                    return array_map(fn($m) => (int)$m['ausgaben'], (new DpAuswertung($this->pdo, $this->orgId))->monatsergebnisse((int)$j['id']));
                }
            }
            return array_fill(1, 12, 0);
        }
        return array_map(fn($m) => (int)$m['ausgaben'], (new Euer($this->pdo, $this->orgId))->monatsergebnisse($jahr));
    }

    /**
     * Analyse eines Jahres. @return array{summe:int, posten:list<array>, monate:array<int,int>, auffaellig:list<int>, hinweise:list<string>, vorjahr:int}
     * Posten mit Anteil in Prozent, ABC-Klasse und Veränderung zum Vorjahr in Prozent (null ohne Vorjahreswert).
     */
    public function analyse(int $jahr): array
    {
        $posten = $this->posten($jahr);
        $summe = array_sum(array_column($posten, 'betrag'));
        $vorjahr = [];
        foreach ($this->posten($jahr - 1) as $p) {
            $vorjahr[$p['name']] = $p['betrag'];
        }
        $summeVorjahr = array_sum($vorjahr);
        $kumuliert = 0;
        foreach ($posten as &$p) {
            $vorher = $kumuliert;
            $kumuliert += $p['betrag'];
            $p['anteil'] = $summe > 0 ? round($p['betrag'] * 100 / $summe, 1) : 0.0;
            $p['klasse'] = $summe > 0 && $vorher * 100 / $summe >= 95 ? 'C' : ($summe > 0 && $vorher * 100 / $summe >= 80 ? 'B' : 'A');
            $v = $vorjahr[$p['name']] ?? null;
            $p['veraenderung'] = $v !== null && $v > 0 ? round(($p['betrag'] - $v) * 100 / $v, 1) : null;
        }
        unset($p);
        $monate = $this->monate($jahr);
        $mitDaten = array_filter($monate, fn($m) => $m > 0);
        $schnitt = $mitDaten !== [] ? array_sum($mitDaten) / count($mitDaten) : 0;
        $auffaellig = array_keys(array_filter($monate, fn($m) => $schnitt > 0 && count($mitDaten) >= 4 && $m > 1.5 * $schnitt));

        $hinweise = [];
        if ($summe === 0) {
            $hinweise[] = 'Für ' . $jahr . ' sind keine Ausgaben gebucht.';
        } else {
            $a = array_filter($posten, fn($p) => $p['klasse'] === 'A');
            $hinweise[] = count($a) . ' von ' . count($posten) . ' Posten (A-Posten) machen rund 80 % der Ausgaben aus – dort lohnt sich Verhandeln am meisten.';
            if ($posten[0]['anteil'] >= 40) {
                $hinweise[] = '„' . $posten[0]['name'] . '“ allein ist ' . number_format($posten[0]['anteil'], 1, ',', '') . ' % der Ausgaben: Abhängigkeit prüfen, Alternativangebote einholen.';
            }
            foreach ($posten as $p) {
                if ($p['veraenderung'] !== null && $p['veraenderung'] >= 20 && $p['betrag'] >= $summe / 20) {
                    $hinweise[] = '„' . $p['name'] . '“ ist um ' . number_format($p['veraenderung'], 1, ',', '') . ' % gegenüber ' . ($jahr - 1) . ' gestiegen: Preise und Mengen prüfen.';
                }
            }
            $c = array_filter($posten, fn($p) => $p['klasse'] === 'C');
            if (count($c) >= 5) {
                $hinweise[] = count($c) . ' kleine Posten (C-Posten) zusammen: Bündeln oder über einen Rahmenvertrag beziehen spart Aufwand.';
            }
            if ($auffaellig !== []) {
                $hinweise[] = 'Auffällig hohe Monate: ' . implode(', ', array_map(fn($m) => self::MONAT[$m], $auffaellig)) . ' (über 150 % des Monatsdurchschnitts).';
            }
        }
        return ['summe' => $summe, 'posten' => $posten, 'monate' => $monate, 'auffaellig' => $auffaellig, 'hinweise' => $hinweise, 'vorjahr' => $summeVorjahr];
    }

    public const MONAT = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    /** Kurzfassung der Analyse als Text für die KI (nur Summen, keine Buchungstexte). */
    public static function zusammenfassung(int $jahr, array $a): string
    {
        $zeilen = ["Ausgaben {$jahr} gesamt: " . Geld::format($a['summe']) . ' €' . ($a['vorjahr'] > 0 ? ' (Vorjahr ' . Geld::format($a['vorjahr']) . ' €)' : '')];
        foreach (array_slice($a['posten'], 0, 15) as $p) {
            $zeilen[] = '- ' . $p['name'] . ': ' . Geld::format($p['betrag']) . ' € (' . number_format($p['anteil'], 1, ',', '') . ' %, Klasse ' . $p['klasse']
                . ($p['veraenderung'] !== null ? ', Vorjahr ' . ($p['veraenderung'] >= 0 ? '+' : '') . number_format($p['veraenderung'], 1, ',', '') . ' %' : '') . ')';
        }
        return implode("\n", $zeilen);
    }
}
