<?php
declare(strict_types=1);

/**
 * Portfolio-Kennzahlen und Diagrammdaten über die Projekte einer Organisation (aus hsc-ppm: PortfolioReport).
 * Dashboard (projekte/index.php) und Portfoliobericht (projekte/bericht.php) nutzen dieselben Methoden.
 * Gerechnet wird in PHP, weil Namen und Beträge verschlüsselt sind. Beträge in Cent.
 * $umfang: „laufend“ (ohne abgeschlossene Projekte) oder „alle“.
 */
final class Portfolio
{
    private ?array $projekte = null;
    private string $heute;

    public function __construct(private PDO $pdo, private int $orgId, private string $umfang = 'laufend', ?string $heute = null)
    {
        $this->umfang = $umfang === 'alle' ? 'alle' : 'laufend';
        $this->heute = $heute ?? date('Y-m-d');
    }

    public function umfang(): string
    {
        return $this->umfang;
    }

    public function heute(): string
    {
        return $this->heute;
    }

    /** Projekte im Umfang, nach Kürzel sortiert. */
    public function projekte(): array
    {
        if ($this->projekte === null) {
            $this->projekte = (new Projekte($this->pdo, $this->orgId))->liste($this->umfang === 'alle' ? '' : 'laufend', '', null, ['sort' => 'kuerzel']);
        }
        return $this->projekte;
    }

    /** IDs der Projekte im Umfang (für Abfragen auf Meilensteine, Risiken, Ressourcen). */
    private function ids(): array
    {
        return array_map(fn($p) => (int)$p['id'], $this->projekte());
    }

    /** Zeilen einer Untertabelle für die Projekte im Umfang. */
    private function zeilen(string $sql): array
    {
        $ids = $this->ids();
        if ($ids === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(str_replace('{ids}', implode(',', array_fill(0, count($ids), '?')), $sql));
        $stmt->execute([$this->orgId, ...$ids]);
        return $stmt->fetchAll();
    }

    private function kuerzelJeId(): array
    {
        return array_column($this->projekte(), 'kuerzel', 'id');
    }

    public function kpis(): array
    {
        $p = $this->projekte();
        $plan = array_sum(array_column($p, 'budget_cent'));
        $ist = array_sum(array_column($p, 'ist_cent'));
        $ampel = array_count_values(array_column($p, 'ampel_gesamt'));
        $ueberfaellig = count(array_filter($this->meilensteineAlle(), fn($m) => $m['ueberfaellig']));
        $risiken = $this->zeilen("SELECT COUNT(*) AS n FROM kbs_ppm_risiken WHERE org_id = ? AND status = 'offen' AND projekt_id IN ({ids})");
        return [
            'projekte' => count($p),
            'aktiv' => count(array_filter($p, fn($x) => $x['status'] === 'aktiv')),
            'budget_plan' => $plan,
            'budget_ist' => $ist,
            'ausschoepfung' => $plan > 0 ? round($ist / $plan * 100, 1) : 0.0,
            'rot' => $ampel['rot'] ?? 0,
            'gelb' => $ampel['gelb'] ?? 0,
            'gruen' => $ampel['gruen'] ?? 0,
            'meilensteine_ueberfaellig' => $ueberfaellig,
            'risiken_offen' => (int)($risiken[0]['n'] ?? 0),
        ];
    }

    /** Projekte nach Gesamtampel (rot zuerst), dann Kürzel. */
    public function ampelMatrix(): array
    {
        $rang = ['rot' => 0, 'gelb' => 1, 'gruen' => 2];
        $p = $this->projekte();
        usort($p, fn($a, $b) => ($rang[$a['ampel_gesamt']] <=> $rang[$b['ampel_gesamt']]) ?: strnatcasecmp((string)$a['kuerzel'], (string)$b['kuerzel']));
        return $p;
    }

    /** Plan- und Ist-Kosten je Projekt (Euro), größtes Budget zuerst. */
    public function budgetJeProjekt(): array
    {
        $p = $this->projekte();
        usort($p, fn($a, $b) => ($b['budget_cent'] <=> $a['budget_cent']) ?: strnatcasecmp((string)$a['kuerzel'], (string)$b['kuerzel']));
        return array_map(fn($x) => ['id' => (int)$x['id'], 'kuerzel' => $x['kuerzel'], 'name' => $x['name'],
            'plan' => $x['budget_cent'] / 100, 'ist' => $x['ist_cent'] / 100], $p);
    }

    /** Portfolio-Matrix: x = Risiko, y = strategische Bedeutung, r = Blasengröße nach Budget. */
    public function blasen(): array
    {
        $p = $this->projekte();
        $max = max([0, ...array_column($p, 'budget_cent')]);
        return array_map(fn($x) => ['id' => (int)$x['id'], 'kuerzel' => $x['kuerzel'], 'name' => $x['name'], 'x' => (int)$x['risiko'], 'y' => (int)$x['bedeutung'],
            'r' => $max > 0 ? round(6 + 24 * sqrt($x['budget_cent'] / $max), 1) : 8.0, 'budget' => $x['budget_cent'] / 100, 'ampel' => $x['ampel_gesamt']], $p);
    }

    /** Budget (Euro) je Geschäftsfeld, größtes zuerst; Projekte ohne Geschäftsfeld gesammelt. */
    public function verteilungBereich(): array
    {
        $summe = [];
        foreach ($this->projekte() as $x) {
            $name = (string)($x['bereich'] ?? '') !== '' ? (string)$x['bereich'] : 'Ohne Geschäftsfeld';
            $summe[$name] = ($summe[$name] ?? 0) + $x['budget_cent'];
        }
        $summe = array_filter($summe, fn($c) => $c > 0);
        uksort($summe, fn($a, $b) => ($summe[$b] <=> $summe[$a]) ?: strnatcasecmp($a, $b));
        return array_map(fn($name) => ['label' => $name, 'wert' => $summe[$name] / 100], array_keys($summe));
    }

    /** Anzahl Projekte je Projektart. */
    public function verteilungArt(): array
    {
        $anzahl = array_count_values(array_column($this->projekte(), 'projektart'));
        arsort($anzahl);
        return array_map(fn($art) => ['label' => Projekte::PROJEKTARTEN[$art] ?? $art, 'wert' => $anzahl[$art]], array_keys($anzahl));
    }

    /** Alle Meilensteine der Projekte im Umfang, mit Kürzel und Kennzeichen „überfällig“. */
    private function meilensteineAlle(): array
    {
        $k = $this->kuerzelJeId();
        return array_map(fn($m) => $m + ['kuerzel' => $k[$m['projekt_id']] ?? '', 'ueberfaellig' => $m['status'] !== 'erreicht' && $m['plan_datum'] < $this->heute],
            $this->zeilen('SELECT * FROM kbs_ppm_meilensteine WHERE org_id = ? AND projekt_id IN ({ids}) ORDER BY plan_datum, id'));
    }

    /** Laufzeiten (nur Projekte mit Start und Ende) mit ihren Meilensteinen. */
    public function roadmap(): array
    {
        $ms = [];
        foreach ($this->meilensteineAlle() as $m) {
            $ms[(int)$m['projekt_id']][] = ['titel' => $m['titel'], 'datum' => $m['plan_datum'], 'status' => $m['status'], 'ueberfaellig' => $m['ueberfaellig']];
        }
        $p = array_filter($this->projekte(), fn($x) => $x['start'] && $x['ende']);
        usort($p, fn($a, $b) => strcmp($a['start'], $b['start']) ?: strnatcasecmp((string)$a['kuerzel'], (string)$b['kuerzel']));
        return array_map(fn($x) => ['id' => (int)$x['id'], 'kuerzel' => $x['kuerzel'], 'name' => $x['name'], 'start' => $x['start'], 'ende' => $x['ende'],
            'ampel' => $x['ampel_gesamt'], 'fortschritt' => (int)$x['fortschritt'], 'meilensteine' => $ms[(int)$x['id']] ?? []], $p);
    }

    /** Offene Meilensteine der nächsten $tage Tage und alle überfälligen. */
    public function anstehendeMeilensteine(int $tage = 60): array
    {
        $bis = date('Y-m-d', strtotime($this->heute . " +$tage days"));
        return array_values(array_filter($this->meilensteineAlle(), fn($m) => $m['status'] !== 'erreicht' && $m['plan_datum'] <= $bis));
    }

    /** Offene Risiken mit dem höchsten Score (Wahrscheinlichkeit × Auswirkung). */
    public function topRisiken(int $n = 5): array
    {
        $k = $this->kuerzelJeId();
        $r = $this->zeilen("SELECT *, wahrscheinlichkeit * auswirkung AS score FROM kbs_ppm_risiken WHERE org_id = ? AND status = 'offen' AND projekt_id IN ({ids})
            ORDER BY score DESC, id LIMIT " . max(1, $n));
        return array_map(fn($x) => ['score' => (int)$x['score'], 'kuerzel' => $k[$x['projekt_id']] ?? ''] + $x, $r);
    }

    /**
     * FTE-Bedarf je Geschäftsfeld und Quartal gegen die Kapazität; Überlastungen je Geschäftsfeld und Quartal.
     * Quartale: alle mit geplantem Bedarf, ab dem Vorquartal des heutigen Tages.
     */
    public function ressourcenAuslastung(): array
    {
        $bereiche = (new ProjektPlanung($this->pdo, $this->orgId))->bereiche();
        $ab = ProjektPlanung::quartale(date('Y-m-d', strtotime($this->heute . ' -3 months')), null)[0];
        $bedarf = [];
        $quartale = [];
        foreach ($this->zeilen('SELECT bereich_id, quartal, fte FROM kbs_ppm_ressourcen WHERE org_id = ? AND projekt_id IN ({ids})') as $z) {
            if ($z['quartal'] < $ab) {
                continue;
            }
            $bedarf[(int)$z['bereich_id']][$z['quartal']] = ($bedarf[(int)$z['bereich_id']][$z['quartal']] ?? 0) + (float)$z['fte'];
            $quartale[$z['quartal']] = true;
        }
        $quartale = array_keys($quartale);
        sort($quartale);
        $ergebnis = ['quartale' => $quartale, 'felder' => [], 'kapazitaet_gesamt' => 0.0, 'ueberlastungen' => []];
        foreach ($bereiche as $b) {
            $kap = (float)$b['kapazitaet_fte'];
            $werte = [];
            foreach ($quartale as $q) {
                $werte[$q] = round($bedarf[(int)$b['id']][$q] ?? 0, 1);
                if ($werte[$q] > $kap) {
                    $ergebnis['ueberlastungen'][] = ['bereich' => $b['name'], 'quartal' => $q, 'bedarf' => $werte[$q], 'kapazitaet' => $kap];
                }
            }
            $ergebnis['felder'][] = ['name' => $b['name'], 'kapazitaet' => $kap, 'bedarf' => $werte];
            $ergebnis['kapazitaet_gesamt'] += $kap;
        }
        usort($ergebnis['ueberlastungen'], fn($a, $b) => [$a['quartal'], $a['bereich']] <=> [$b['quartal'], $b['bereich']]);
        return $ergebnis;
    }

    /** Alle Diagrammdaten als ein Block (JSON für assets/js/portfolio.js). */
    public function diagrammDaten(): array
    {
        return ['heute' => $this->heute, 'budget' => $this->budgetJeProjekt(), 'blasen' => $this->blasen(), 'bereich' => $this->verteilungBereich(),
            'art' => $this->verteilungArt(), 'roadmap' => $this->roadmap(), 'ressourcen' => $this->ressourcenAuslastung()];
    }
}
