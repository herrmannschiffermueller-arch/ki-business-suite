<?php
declare(strict_types=1);

/**
 * Monte-Carlo-Simulationen des Controllings: baut aus den Eingaben der drei Controlling-Klassen ein Modell, lässt es über
 * Simulation laufen und liefert Kennzahlen, Verteilungen, Fächer und Treiber für die Seiten und Berichte. Beträge in Cent.
 */
final class ControllingSimulation
{
    /** Läufe der Treiberanalyse (je Kandidat ein eigener Lauf): begrenzt, damit die Seite schnell bleibt. */
    private const LAEUFE_TREIBER = 1000;

    /** Faktor auf einen Betrag bei zufälliger Abweichung; ein Betrag wechselt dadurch nie das Vorzeichen. */
    public static function betragFaktor(float $faktor, float $streuung, float $zufall): float
    {
        return max(0.0, 1 + $faktor * $streuung * $zufall);
    }

    public function __construct(private PDO $pdo, private array $org)
    {
    }

    private function orgId(): int
    {
        return (int)$this->org['id'];
    }

    private static function tagNr(string $datum): int
    {
        return intdiv((int)strtotime($datum . ' 00:00:00 UTC'), 86400);
    }

    // ---------- Vertrieb ----------

    /**
     * Jahresumsatz: Ist-Umsatz plus offene Chancen. Jede Chance wird mit ihrer erfassten Wahrscheinlichkeit gewonnen; Wert und
     * Abschlusstermin streuen nach den Erfahrungen mit gewonnenen Chancen (sonst Standardannahmen). Chancen, die in ein anderes
     * Jahr rutschen, zählen nicht. Die Schwelle ist das Jahresziel, überschreibbar mit $opt['schwelle'].
     * @param array{laeufe:int, faktor:float, start:int, schwelle?:?int} $opt
     * @return array<string,mixed>
     */
    public function vertrieb(int $jahr, array $opt, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $e = (new ControllingVertrieb($this->pdo, $this->orgId()))->simulationEingaben($jahr, $heute);
        $schwelle = (int)($opt['schwelle'] ?? $e['ziel']);
        $erg = ['leer' => $e['chancen'] === [], 'jahr' => $jahr, 'ist' => $e['ist'], 'ziel' => $e['ziel'], 'schwelle' => $schwelle, 'opt' => $opt,
            'achse' => Diagramm::MONATE, 'zusammenfassung' => [], 'klassen' => [], 'faecher' => [], 'treiber' => [], 'annahmen' => [], 'p_ziel' => null];
        if ($erg['leer']) {
            return $erg;
        }
        $termin = Simulation::schaetzung($e['termin_tage'], 0.0, 21.0);
        $wert = Simulation::schaetzung($e['wert_abweichung'], 0.0, 0.10);
        $faktor = (float)$opt['faktor'];

        $grenzen = [];
        for ($m = 1; $m <= 12; $m++) {
            $grenzen[$m] = self::tagNr(sprintf('%04d-%02d-01', $jahr, $m));
        }
        $jahresEnde = self::tagNr(sprintf('%04d-01-01', $jahr + 1));
        $monatVon = function (int $tag) use ($grenzen, $jahresEnde): ?int {
            if ($tag < $grenzen[1] || $tag >= $jahresEnde) {
                return null;
            }
            for ($m = 12; $m >= 1; $m--) {
                if ($tag >= $grenzen[$m]) {
                    return $m;
                }
            }
            return null;
        };
        $heuteTag = self::tagNr($heute);
        $chancen = array_map(fn($c) => $c + ['tag' => self::tagNr($c['erwartet_am'])], $e['chancen']);
        $istMonate = $e['ist_monate'];

        $modell = function (Simulation $z, array $fix) use ($chancen, $istMonate, $termin, $wert, $faktor, $monatVon, $heuteTag): array {
            $monate = $istMonate;
            foreach ($chancen as $c) {
                // Immer alle Zufallszahlen ziehen, auch wenn die Chance festgehalten ist (gleiche Läufe für die Treiberanalyse)
                $u = $z->zufall();
                $nw = $z->normal();
                $nt = $z->normal();
                if (in_array((string)$c['id'], $fix, true)) {
                    $m = $monatVon(max($c['tag'], $heuteTag));
                    if ($m !== null) {
                        $monate[$m] += $c['wert'] * $c['wahrscheinlichkeit'] / 100;
                    }
                    continue;
                }
                if ($u >= $c['wahrscheinlichkeit'] / 100) {
                    continue;
                }
                $m = $monatVon(max($heuteTag, $c['tag'] + (int)round($termin['mittel'] + $faktor * $termin['streuung'] * $nt)));
                if ($m !== null) {
                    $monate[$m] += $c['wert'] * max(0.0, 1 + $wert['mittel'] + $faktor * $wert['streuung'] * $nw);
                }
            }
            $summe = 0.0;
            $kumuliert = [];
            for ($m = 1; $m <= 12; $m++) {
                $summe += $monate[$m];
                $kumuliert[] = $summe;
            }
            return ['jahr' => $summe, 'kumuliert' => $kumuliert];
        };

        $anzahl = Simulation::laeufeBegrenzt((int)$opt['laeufe'], count($chancen));
        $laeufe = Simulation::lauf($modell, $anzahl, (int)$opt['start']);
        $jahrWerte = Simulation::spalte($laeufe, 'jahr');
        $erg['zusammenfassung'] = Simulation::zusammenfassung($jahrWerte, $schwelle > 0 ? (float)$schwelle : null, 'unter');
        $erg['p_ziel'] = $erg['zusammenfassung']['wahrscheinlichkeit'] === null ? null : 1.0 - $erg['zusammenfassung']['wahrscheinlichkeit'];
        $erg['klassen'] = Simulation::klassen($jahrWerte, 20);
        $erg['faecher'] = Simulation::faecher(Simulation::spalte($laeufe, 'kumuliert'));

        $kandidaten = $chancen;
        usort($kandidaten, fn($a, $b) => $b['wert'] * $b['wahrscheinlichkeit'] <=> $a['wert'] * $a['wahrscheinlichkeit']);
        $namen = [];
        foreach (array_slice($kandidaten, 0, 8) as $c) {
            $namen[(string)$c['id']] = (string)$c['titel'];
        }
        $erg['treiber'] = Simulation::treiber($namen, $modell, 'jahr', min($anzahl, self::LAEUFE_TREIBER), (int)$opt['start']);

        $tage = fn(float $t): string => ($t >= 0 ? '+' : '−') . number_format(abs($t), 0, ',', '.');
        $erg['annahmen'] = [
            ['name' => 'Abschlusstermin: Abweichung vom erwarteten Termin', 'wert' => '± ' . number_format($termin['streuung'], 0, ',', '.') . ' Tage (Ø ' . $tage($termin['mittel']) . ' Tage)', 'aus_daten' => $termin['aus_daten']],
            ['name' => 'Auftragswert: Abweichung zwischen Angebot und Rechnung', 'wert' => '± ' . number_format($wert['streuung'] * 100, 1, ',', '.') . ' %', 'aus_daten' => $wert['aus_daten']],
            ['name' => 'Gewinnwahrscheinlichkeit je Chance', 'wert' => 'wie in der Chance erfasst', 'aus_daten' => true],
        ];
        if ($anzahl < (int)$opt['laeufe']) {
            $erg['annahmen'][] = ['name' => 'Durchläufe', 'wert' => number_format($anzahl, 0, ',', '.') . ' statt ' . number_format((int)$opt['laeufe'], 0, ',', '.') . ' (zu viele Eingänge für die gewählte Zahl)', 'aus_daten' => true];
        }
        return $erg;
    }

    // ---------- Finanzen ----------

    /**
     * Liquidität über die 13 Wochen der Vorschau (ControllingFinanz::liquiditaet): Offene Rechnungen werden verspätet oder gar
     * nicht bezahlt, Eingangsrechnungen, Gehälter und Verträge streuen im Betrag. Ergebnis ist der Kontostand je Woche und der
     * Tiefststand. Die Schwelle ist der Mindestbestand, überschreibbar mit $opt['schwelle']. Wochen sind 1-basiert.
     * @param array{laeufe:int, faktor:float, start:int, schwelle?:?int} $opt
     * @return array<string,mixed>
     */
    public function finanz(array $opt, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $cf = new ControllingFinanz($this->pdo, $this->org);
        $l = $cf->liquiditaet($this->org, $heute);
        $schwelle = (int)($opt['schwelle'] ?? $l['mindestbestand']);
        $achse = array_map(fn($w) => substr($w['von'], 8, 2) . '.' . substr($w['von'], 5, 2) . '.', $l['wochen']);
        $erg = ['leer' => $l['posten'] === [], 'start' => $l['start'], 'schwelle' => $schwelle, 'opt' => $opt, 'wochen' => $achse, 'fehlt' => $l['fehlt'],
            'zusammenfassung' => [], 'klassen' => [], 'faecher' => [], 'treiber' => [], 'annahmen' => [], 'kritische_woche' => null,
            'wahrscheinlichkeit_unter_schwelle' => null, 'wahrscheinlichkeit_unter_null' => null];
        if ($erg['leer']) {
            return $erg;
        }
        $jahr = (int)substr($heute, 0, 4);
        $verzug = Simulation::schaetzung($cf->zahlungsverzuege($heute), 5.0, 10.0);
        $quote = $cf->ausfallquote($heute);
        $ausfallDaten = $quote['n'] >= Simulation::MINDEST_WERTE;
        $ausfall = $ausfallDaten ? $quote['anteil'] : 0.02;
        $betrag = Simulation::schaetzung($cf->budgetAbweichungen($jahr, $heute), 0.0, 0.10);
        $faktor = (float)$opt['faktor'];
        $ausfallWirkung = min(0.5, $ausfall * $faktor);
        $heuteTag = self::tagNr($heute);
        $posten = [];
        foreach ($l['posten'] as $i => $p) {
            $posten[] = $p + ['nr' => (string)$i, 'tag' => self::tagNr($p['datum']) - $heuteTag];
        }
        $start = (float)$l['start'];
        $wochenAnzahl = count($l['wochen']);

        $modell = function (Simulation $z, array $fix) use ($posten, $start, $wochenAnzahl, $verzug, $betrag, $faktor, $ausfallWirkung): array {
            $wochen = array_fill(0, $wochenAnzahl, 0.0);
            foreach ($posten as $p) {
                // Immer beide Zufallszahlen ziehen, auch bei festgehaltenem Posten (gleiche Läufe für die Treiberanalyse)
                $u = $z->zufall();
                $n = $z->normal();
                $fest = in_array($p['nr'], $fix, true);
                $summe = (float)$p['betrag'];
                $tag = $p['tag'];
                if ($p['art'] === 'rechnung' && $summe > 0) {
                    if (!$fest) {
                        if ($u < $ausfallWirkung) {
                            continue;
                        }
                        $tag += max(0, (int)round($verzug['mittel'] + $faktor * $verzug['streuung'] * $n));
                    }
                } elseif (!$fest) {
                    $summe *= self::betragFaktor($faktor, $betrag['streuung'], $n);
                }
                $woche = intdiv(max(0, $tag), 7);
                if ($woche < $wochenAnzahl) {
                    $wochen[$woche] += $summe;
                }
            }
            $saldo = $start;
            $reihe = [];
            foreach ($wochen as $w) {
                $saldo += $w;
                $reihe[] = $saldo;
            }
            return ['saldo' => $reihe, 'tief' => min($reihe)];
        };

        $anzahl = Simulation::laeufeBegrenzt((int)$opt['laeufe'], count($posten));
        $laeufe = Simulation::lauf($modell, $anzahl, (int)$opt['start']);
        $tief = Simulation::spalte($laeufe, 'tief');
        $erg['zusammenfassung'] = Simulation::zusammenfassung($tief, (float)$schwelle, 'unter');
        $erg['wahrscheinlichkeit_unter_schwelle'] = $erg['zusammenfassung']['wahrscheinlichkeit'];
        $erg['wahrscheinlichkeit_unter_null'] = Simulation::zusammenfassung($tief, 0.0, 'unter')['wahrscheinlichkeit'];
        $erg['klassen'] = Simulation::klassen($tief, 20);
        $reihen = Simulation::spalte($laeufe, 'saldo');
        $erg['faecher'] = Simulation::faecher($reihen);
        $erstmals = array_fill(0, $wochenAnzahl, 0);
        foreach ($reihen as $reihe) {
            foreach ($reihe as $w => $wert) {
                if ($wert < $schwelle) {
                    $erstmals[$w]++;
                    break;
                }
            }
        }
        if (max($erstmals) > 0) {
            $erg['kritische_woche'] = (int)array_search(max($erstmals), $erstmals, true) + 1;
        }

        $kandidaten = array_filter($posten, fn($p) => in_array($p['art'], ['rechnung', 'eingang'], true));
        usort($kandidaten, fn($a, $b) => abs($b['betrag']) <=> abs($a['betrag']));
        $namen = [];
        foreach (array_slice($kandidaten, 0, 8) as $p) {
            $namen[$p['nr']] = (string)$p['name'];
        }
        $erg['treiber'] = Simulation::treiber($namen, $modell, 'tief', min($anzahl, self::LAEUFE_TREIBER), (int)$opt['start']);

        $erg['annahmen'] = [
            ['name' => 'Zahlungsverzug offener Rechnungen', 'wert' => '± ' . number_format($verzug['streuung'], 0, ',', '.') . ' Tage (Ø ' . number_format($verzug['mittel'], 0, ',', '.') . ' Tage nach Fälligkeit)', 'aus_daten' => $verzug['aus_daten']],
            ['name' => 'Ausfall offener Rechnungen', 'wert' => number_format($ausfall * 100, 1, ',', '.') . ' %', 'aus_daten' => $ausfallDaten],
            ['name' => 'Streuung der Ausgaben und Gehälter', 'wert' => '± ' . number_format($betrag['streuung'] * 100, 1, ',', '.') . ' %', 'aus_daten' => $betrag['aus_daten']],
        ];
        if ($anzahl < (int)$opt['laeufe']) {
            $erg['annahmen'][] = ['name' => 'Durchläufe', 'wert' => number_format($anzahl, 0, ',', '.') . ' statt ' . number_format((int)$opt['laeufe'], 0, ',', '.') . ' (zu viele Eingänge für die gewählte Zahl)', 'aus_daten' => true];
        }
        return $erg;
    }

    // ---------- Projekte ----------

    /**
     * Endkosten und Endtermin je laufendem Projekt (mit Plankosten oder Budget). Endkosten = Ist + Restplan ÷ Kostenindex,
     * mit streuendem Kostenindex; Endtermin = heute + Restdauer, hochgerechnet aus dem bisherigen Fortschritt (nur mit Start,
     * Ende und Fortschritt über 0), mit streuender Restdauer. „Überschreitung“ heißt strikt größer als Plankosten bzw. Plan-Ende.
     * @param array{laeufe:int, faktor:float, start:int} $opt
     * @return array<string,mixed>
     */
    public function projekt(array $opt, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $e = (new ControllingProjekt($this->pdo, $this->orgId()))->simulationEingaben($heute);
        $kosten = Simulation::schaetzung($e['kosten_abweichung'], 0.0, 0.20);
        $terminStreuung = 0.25;
        $erg = ['leer' => $e['projekte'] === [], 'opt' => $opt, 'heute' => $heute, 'projekte' => [], 'annahmen' => [
            ['name' => 'Kosten: Streuung des Kostenindex', 'wert' => '± ' . number_format($kosten['streuung'] * 100, 1, ',', '.') . ' %', 'aus_daten' => $kosten['aus_daten']],
            ['name' => 'Termin: Streuung der Restdauer', 'wert' => '± ' . number_format($terminStreuung * 100, 0, ',', '.') . ' %', 'aus_daten' => false],
        ]];
        if ($erg['leer']) {
            return $erg;
        }
        $faktor = (float)$opt['faktor'];
        $heuteTag = self::tagNr($heute);
        foreach ($e['projekte'] as $p) {
            $bisher = $p['start'] !== null ? $heuteTag - self::tagNr($p['start']) : 0;
            $mitTermin = $p['start'] !== null && $p['ende'] !== null && $p['fortschritt'] > 0 && $bisher > 0;
            $cpi = $p['cpi'] !== null && $p['cpi'] > 0 ? (float)$p['cpi'] : 1.0;
            $modell = function (Simulation $z, array $fix) use ($p, $cpi, $kosten, $terminStreuung, $faktor, $mitTermin, $bisher): array {
                $nk = $z->normal();
                $nt = $z->normal();
                $rest = ($p['bac'] - $p['ev']) * max(0.2, (1 / $cpi) * (1 + $faktor * $kosten['streuung'] * $nk));
                $erg = ['kosten' => $p['ist'] + $rest];
                if ($mitTermin) {
                    $erg['termin'] = (float)ceil($bisher / $p['fortschritt'] * (100 - $p['fortschritt']) * max(0.2, 1 + $faktor * $terminStreuung * $nt));
                }
                return $erg;
            };
            $laeufe = Simulation::lauf($modell, (int)$opt['laeufe'], (int)$opt['start']);
            $kostenWerte = Simulation::spalte($laeufe, 'kosten');
            $zeile = ['id' => $p['id'], 'kuerzel' => $p['kuerzel'], 'name' => $p['name'], 'bac' => $p['bac'], 'ist' => $p['ist'], 'fortschritt' => $p['fortschritt'], 'ende' => $p['ende'],
                'kosten' => Simulation::zusammenfassung($kostenWerte, (float)$p['bac'], 'ueber'), 'klassen' => Simulation::klassen($kostenWerte, 20),
                'termin' => null, 'termin_klassen' => null, 'p_termin_ueber' => null, 'plan_tage' => null];
            $zeile['p_kosten_ueber'] = $zeile['kosten']['wahrscheinlichkeit'];
            if ($mitTermin) {
                $planTage = self::tagNr($p['ende']) - $heuteTag;
                $terminWerte = Simulation::spalte($laeufe, 'termin');
                $zeile['termin'] = Simulation::zusammenfassung($terminWerte, (float)$planTage, 'ueber');
                $zeile['termin_klassen'] = Simulation::klassen($terminWerte, 20);
                $zeile['p_termin_ueber'] = $zeile['termin']['wahrscheinlichkeit'];
                $zeile['plan_tage'] = $planTage;
            }
            $erg['projekte'][] = $zeile;
        }
        return $erg;
    }
}
