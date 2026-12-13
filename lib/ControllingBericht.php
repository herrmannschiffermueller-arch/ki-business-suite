<?php
declare(strict_types=1);

/**
 * Controlling-Bericht je Bereich (Finanzen, Vertrieb, Projekte) für ein Jahr bis zu einem Monat: Kennzahlen mit Ampel,
 * Tabellen, einfache Diagramme und regelbasierte Hinweise. Daraus entstehen PDF, Textfassung (KI-Assistent) und die
 * Zusammenfassung für den KI-Kommentar. Die KI rechnet nichts: Sie bekommt nur fertige Summen, keine Personentabellen,
 * und statt Kunden- und Projektnamen Platzhalter, die erst hier wieder eingesetzt werden.
 */
final class ControllingBericht
{
    /** Kurzname => [App-Schlüssel, Titel] */
    public const BEREICHE = [
        'finanz' => ['finanzcontrolling', 'Finanzcontrolling'],
        'vertrieb' => ['vertriebscontrolling', 'Vertriebscontrolling'],
        'projekt' => ['projektcontrolling', 'Projektcontrolling'],
    ];

    private const MAX_ZEILEN = 25;
    private const AMPEL = ['gruen' => ['#0ca30c', 'gut'], 'gelb' => ['#fab219', 'beachten'], 'rot' => ['#d03b3b', 'kritisch']];
    private const PLATZHALTER = ['kunde' => 'Kunde', 'projekt' => 'Projekt', 'person' => 'Person'];

    public function __construct(private PDO $pdo, private array $org)
    {
    }

    private function orgId(): int
    {
        return (int)$this->org['id'];
    }

    // ---------- Inhalt ----------

    /**
     * @return array{bereich:string, titel:string, jahr:int, bis:int, zeitraum:string, kennzahlen:list<array>,
     *   tabellen:list<array>, diagramme:list<array>, hinweise:list<string>, namen:array<string,string>}
     */
    public function daten(string $bereich, int $jahr, int $bis, ?string $heute = null): array
    {
        if (!isset(self::BEREICHE[$bereich])) {
            throw new EingabeFehler('Diesen Controlling-Bereich gibt es nicht.');
        }
        ControllingFinanz::jahrPruefen($jahr);
        $heute ??= date('Y-m-d');
        $bis = max(1, min(12, $bis));
        $d = ['bereich' => $bereich, 'titel' => self::BEREICHE[$bereich][1], 'jahr' => $jahr, 'bis' => $bis,
            'zeitraum' => ($bis === 1 ? 'Januar ' : 'Januar bis ' . Ausgaben::MONAT[$bis] . ' ') . $jahr,
            'kennzahlen' => [], 'tabellen' => [], 'diagramme' => [], 'hinweise' => [], 'namen' => []];
        match ($bereich) {
            'finanz' => $this->finanz($d, $jahr, $bis, $heute),
            'vertrieb' => $this->vertrieb($d, $jahr, $bis, $heute),
            'projekt' => $this->projekt($d, $jahr, $bis, $heute),
        };
        $this->simulation($d, $bereich, $jahr, $heute);
        foreach ((new Benutzer($this->pdo, $this->orgId()))->liste() as $b) {
            self::merken($d, (string)$b['name'], 'person');
        }
        if ($d['hinweise'] === []) {
            $d['hinweise'][] = 'Keine Auffälligkeiten nach den hinterlegten Regeln.';
        }
        return $d;
    }

    private static function merken(array &$d, string $name, string $art): void
    {
        $name = trim($name);
        if (mb_strlen($name) >= 3 && !isset($d['namen'][$name])) {
            $d['namen'][$name] = $art;
        }
    }

    private static function kennzahl(string $name, string $wert, string $zusatz = '', string $ampel = ''): array
    {
        return ['name' => $name, 'wert' => $wert, 'zusatz' => $zusatz, 'ampel' => $ampel];
    }

    /** $art 'person': Die Tabelle geht nicht an die KI. */
    private static function tabelle(string $titel, array $kopf, array $zeilen, string $art = ''): array
    {
        return ['titel' => $titel, 'kopf' => $kopf, 'zeilen' => $zeilen, 'art' => $art];
    }

    private static function euro(int $cent): string
    {
        return Geld::format($cent, true);
    }

    private static function prozent(?float $wert): string
    {
        return $wert === null ? '–' : number_format($wert, 1, ',', '.') . ' %';
    }

    private static function stunden(float $wert): string
    {
        return number_format($wert, 1, ',', '.');
    }

    private static function mitVorzeichen(int $cent): string
    {
        return ($cent > 0 ? '+' : '') . self::euro($cent);
    }

    private function finanz(array &$d, int $jahr, int $bis, string $heute): void
    {
        $cf = new ControllingFinanz($this->pdo, $this->org);
        $si = $cf->sollIst($jahr, $bis);
        $k = $cf->kennzahlen($jahr, $bis);
        $l = $cf->liquiditaet($this->org, $heute);
        $op = $cf->offenePosten($heute);
        $s = $si['summen'];
        $geplant = array_values(array_filter($si['zeilen'], fn($z) => $z['geplant']));
        $mitPlan = $geplant !== [];
        foreach (['ertrag' => 'Erträge', 'aufwand' => 'Aufwendungen', 'ergebnis' => 'Ergebnis'] as $typ => $name) {
            $abw = $s[$typ]['ist_bis'] - $s[$typ]['plan_bis'];
            $gut = $typ === 'aufwand' ? $abw <= 0 : $abw >= 0;
            $d['kennzahlen'][] = self::kennzahl($name, self::euro($s[$typ]['ist_bis']),
                $mitPlan ? 'Plan ' . self::euro($s[$typ]['plan_bis']) . ', Abweichung ' . self::mitVorzeichen($abw) : 'ohne Budget', $mitPlan ? ($gut ? 'gruen' : 'rot') : '');
        }
        $d['kennzahlen'][] = self::kennzahl('Umsatzrendite', self::prozent($k['rendite']), '', $k['rendite'] === null ? '' : ($k['rendite'] < 0 ? 'rot' : 'gruen'));
        $tief = min(array_column($l['wochen'], 'saldo'));
        $warnwochen = count(array_filter($l['wochen'], fn($w) => $w['warnung']));
        $d['kennzahlen'][] = self::kennzahl('Liquide Mittel heute', self::euro($l['start']), 'niedrigster Stand in 13 Wochen ' . self::euro($tief), $warnwochen > 0 ? 'rot' : 'gruen');
        $d['kennzahlen'][] = self::kennzahl('Offene Forderungen', self::euro($op['summe']), 'davon überfällig ' . self::euro($op['ueberfaellig']), $op['ueberfaellig'] > 0 ? 'gelb' : 'gruen');

        $zeilen = array_values(array_filter($si['zeilen'], fn($z) => $z['plan_jahr'] !== 0 || $z['ist_bis'] !== 0));
        usort($zeilen, fn($a, $b) => [$a['gut'], -abs($a['abw'])] <=> [$b['gut'], -abs($b['abw'])]);
        if ($zeilen !== []) {
            $d['tabellen'][] = self::tabelle('Soll-Ist-Vergleich', ['Posten', 'Plan bis', 'Ist bis', 'Abweichung', 'Prognose Jahr'],
                array_map(fn($z) => [$z['name'], $z['geplant'] ? self::euro($z['plan_bis']) : '–', self::euro($z['ist_bis']),
                    $z['geplant'] ? self::mitVorzeichen($z['abw']) : '–', self::euro($z['prognose'])], $zeilen));
        }
        $d['tabellen'][] = self::tabelle('Liquiditätsvorschau ab ' . datumDe($heute), ['Woche ab', 'Einzahlungen', 'Auszahlungen', 'Stand'],
            array_map(fn($w) => [datumDe($w['von']), self::euro($w['ein']), self::euro($w['aus']), self::euro($w['saldo']) . ($w['warnung'] ? ' !' : '')], $l['wochen']));
        if ($op['kunden'] !== []) {
            foreach ($op['kunden'] as $o) {
                self::merken($d, (string)$o['name'], 'kunde');
            }
            $d['tabellen'][] = self::tabelle('Offene Posten je Kunde', ['Kunde', 'Offen', 'Überfällig', 'Tage'],
                array_map(fn($o) => [$o['name'], self::euro($o['offen']), self::euro($o['ueberfaellig']), (string)$o['max_tage']], $op['kunden']), 'kunde');
        }
        foreach (['aufwand' => 'Aufwendungen: Plan und Ist je Monat', 'ertrag' => 'Erträge: Plan und Ist je Monat'] as $typ => $titel) {
            $verlauf = $cf->monatsverlauf($jahr, $typ);
            $d['diagramme'][] = ['titel' => $titel, 'serien' => ['Plan', 'Ist'],
                'gruppen' => array_map(fn($m) => [Diagramm::MONATE[$m - 1], $verlauf[$m]['plan'], $verlauf[$m]['ist']], range(1, 12))];
        }

        if (!$mitPlan) {
            $d['hinweise'][] = "Für {$jahr} gibt es noch kein Budget; ohne Planwerte gibt es keinen Soll-Ist-Vergleich.";
        } else {
            $schlecht = array_slice(array_values(array_filter($zeilen, fn($z) => $z['geplant'] && !$z['gut'] && $z['abw'] !== 0)), 0, 3);
            foreach ($schlecht as $z) {
                $d['hinweise'][] = $z['name'] . ': ' . self::mitVorzeichen($z['abw']) . ' gegenüber dem Plan bis ' . Ausgaben::MONAT[$bis] . '.';
            }
            $d['hinweise'][] = 'Prognose Jahresergebnis ' . self::euro($s['ergebnis']['prognose']) . ' bei geplanten ' . self::euro($s['ergebnis']['plan_jahr']) . '.';
        }
        if ($warnwochen > 0) {
            $d['hinweise'][] = "In {$warnwochen} der nächsten 13 Wochen liegt der Kontostand unter dem Mindestbestand von " . self::euro($l['mindestbestand']) . '.';
        }
        if ($op['ueberfaellig'] > 0) {
            $d['hinweise'][] = 'Überfällige Forderungen: ' . self::euro($op['ueberfaellig']) . ' – Mahnlauf prüfen.';
        }
        if ($l['fehlt'] !== []) {
            $d['hinweise'][] = 'Die Liquiditätsvorschau enthält nicht: ' . implode(', ', $l['fehlt']) . '.';
        }
    }

    private function vertrieb(array &$d, int $jahr, int $bis, string $heute): void
    {
        $cv = new ControllingVertrieb($this->pdo, $this->orgId());
        $z = $cv->zielerreichung($jahr, $bis);
        $p = $cv->prognose($jahr, $heute);
        $t = $cv->trichter($jahr, $heute);
        $k = $cv->kunden($jahr);
        $f = $z['firma'];
        $ampel = fn(?float $q) => $q === null ? '' : ($q >= 100 ? 'gruen' : ($q >= 85 ? 'gelb' : 'rot'));
        $d['kennzahlen'][] = self::kennzahl('Umsatz (netto)', self::euro($f['ist_bis']), $f['ziel_bis'] > 0 ? 'Ziel ' . self::euro($f['ziel_bis']) : 'ohne Ziel', $ampel($f['quote']));
        $d['kennzahlen'][] = self::kennzahl('Zielerreichung', self::prozent($f['quote']), 'Auftragseingang ' . self::euro($f['auftrag_bis']), $ampel($f['quote']));
        $d['kennzahlen'][] = self::kennzahl('Jahresprognose', self::euro($p['prognose']), $p['ziel'] > 0 ? 'Jahresziel ' . self::euro($p['ziel']) . ', Deckung ' . self::prozent($p['deckung']) : 'ohne Jahresziel', $ampel($p['deckung']));
        $d['kennzahlen'][] = self::kennzahl('Abschlussquote', self::prozent($t['quote']), $t['gewonnen'] . ' gewonnen, ' . $t['verloren'] . ' verloren');

        $d['tabellen'][] = self::tabelle('Verkaufstrichter (offene Chancen)', ['Phase', 'Anzahl', 'Wert', 'Gewichtet', 'Ø Tage'],
            array_map(fn($x) => [$x['name'], (string)$x['anzahl'], self::euro($x['wert']), self::euro($x['gewichtet']), $x['tage'] === null ? '–' : (string)(int)round($x['tage'])], array_values($t['phasen'])));
        if ($k['kunden'] !== []) {
            foreach ([...$k['kunden'], ...$k['verloren']] as $c) {
                self::merken($d, (string)$c['name'], 'kunde');
            }
            $d['tabellen'][] = self::tabelle('Kunden nach Umsatz (ABC)', ['Kunde', 'Klasse', 'Umsatz', 'Anteil', 'Vorjahr'],
                array_map(fn($c) => [$c['name'], $c['klasse'], self::euro($c['umsatz']), self::prozent($c['anteil']), $c['vorjahr'] > 0 ? self::euro($c['vorjahr']) : '–'], $k['kunden']), 'kunde');
        }
        if ($p['chancen'] !== []) {
            foreach ($p['chancen'] as $c) {
                self::merken($d, (string)$c['kunde'], 'kunde');
                self::merken($d, (string)$c['titel'], 'projekt');
            }
            $d['tabellen'][] = self::tabelle('Größte offene Chancen', ['Chance', 'Kunde', 'Wert', 'Gewichtet', 'Erwartet'],
                array_map(fn($c) => [$c['titel'], $c['kunde'], self::euro($c['wert']), self::euro($c['gewichtet']), datumDe($c['erwartet_am'])], array_slice($p['chancen'], 0, 10)), 'kunde');
        }
        if (count($z['zeilen']) > 0) {
            $d['tabellen'][] = self::tabelle('Zielerreichung je Person', ['Person', 'Ziel bis', 'Umsatz bis', 'Quote', 'Auftragseingang'],
                array_map(fn($x) => [$x['name'], $x['ziel_bis'] > 0 ? self::euro($x['ziel_bis']) : '–', self::euro($x['ist_bis']), self::prozent($x['quote']), self::euro($x['auftrag_bis'])], $z['zeilen']), 'person');
        }
        $d['diagramme'][] = ['titel' => 'Umsatz: Ziel und Ist je Monat', 'serien' => ['Ziel', 'Ist'],
            'gruppen' => array_map(fn($m) => [Diagramm::MONATE[$m - 1], $z['monate'][$m]['ziel'], $z['monate'][$m]['ist']], range(1, 12))];

        if ($f['quote'] === null) {
            $d['hinweise'][] = "Für {$jahr} ist kein Umsatzziel hinterlegt.";
        } else {
            $d['hinweise'][] = 'Das Umsatzziel bis ' . Ausgaben::MONAT[$bis] . ' ist zu ' . self::prozent($f['quote']) . ' erreicht.';
        }
        if ($p['deckung'] !== null && $p['deckung'] < 100) {
            $d['hinweise'][] = 'Ist-Umsatz und gewichtete Pipeline decken das Jahresziel nur zu ' . self::prozent($p['deckung']) . '.';
        }
        if ($k['top3'] !== null && $k['top3'] > 60) {
            $d['hinweise'][] = 'Klumpenrisiko: Die drei größten Kunden bringen ' . self::prozent($k['top3']) . ' des Umsatzes.';
        }
        if (count($t['liegen']) > 0) {
            $d['hinweise'][] = count($t['liegen']) . ' offene Chancen haben sich seit ' . ControllingVertrieb::LIEGT_TAGE . ' Tagen nicht bewegt.';
        }
        if (count($t['schritte']) > 0) {
            $d['hinweise'][] = count($t['schritte']) . ' nächste Schritte sind überfällig.';
        }
        if (count($k['verloren']) > 0) {
            $d['hinweise'][] = count($k['verloren']) . " Kunden aus dem Vorjahr haben {$jahr} noch keine Rechnung erhalten.";
        }
    }

    private function projekt(array &$d, int $jahr, int $bis, string $heute): void
    {
        $cp = new ControllingProjekt($this->pdo, $this->orgId());
        $n = $cp->nachkalkulation('');
        $p = $cp->prognose($heute);
        $o = $cp->offeneLeistungen();
        $a = $cp->auslastung($this->org, $jahr, $bis);
        $d['zeitraum'] = 'Projekte Stand ' . datumDe($heute) . ', Auslastung ' . $d['zeitraum'];
        $label = fn(array $z) => trim(($z['kuerzel'] ?? '') . ' ' . $z['name']);
        foreach ([...$n['zeilen'], ...$p['zeilen'], ...$p['ohne'], ...$o['zeilen']] as $z) {
            self::merken($d, $label($z), 'projekt');
            self::merken($d, (string)($z['name'] ?? ''), 'projekt');
            self::merken($d, (string)($z['kunde'] ?? ''), 'kunde');
        }
        $s = $n['summe'];
        $warnungen = array_values(array_filter($p['zeilen'], fn($z) => $z['warnung']));
        $d['kennzahlen'][] = self::kennzahl('Erlöse aller Projekte', self::euro($s['erloes']), 'Kosten ' . self::euro($s['stundenkosten'] + $s['sachkosten']));
        $d['kennzahlen'][] = self::kennzahl('Deckungsbeitrag', self::euro($s['db']), $s['erloes'] > 0 ? 'Marge ' . self::prozent(round($s['db'] * 100 / $s['erloes'], 1)) : '', $s['db'] < 0 ? 'rot' : 'gruen');
        $d['kennzahlen'][] = self::kennzahl('Kostenwarnungen', (string)count($warnungen), 'von ' . count($p['zeilen']) . ' Projekten mit Prognose', $warnungen === [] ? 'gruen' : 'rot');
        $d['kennzahlen'][] = self::kennzahl('Nicht abgerechnet', self::euro($o['summe']), self::stunden($o['stunden']) . ' Stunden', $o['summe'] > 0 ? 'gelb' : 'gruen');

        if ($n['zeilen'] !== []) {
            $d['tabellen'][] = self::tabelle('Nachkalkulation', ['Projekt', 'Erlös', 'Stunden', 'Kosten', 'Deckungsbeitrag'],
                array_map(fn($z) => [$label($z), self::euro($z['erloes']), self::stunden((float)$z['stunden']), self::euro($z['stundenkosten'] + $z['sachkosten']), self::euro($z['db'])], $n['zeilen']), 'projekt');
        }
        if ($p['zeilen'] !== []) {
            $d['tabellen'][] = self::tabelle('Endkostenprognose', ['Projekt', 'Fortschritt', 'Plankosten', 'Ist-Kosten', 'Endkosten erwartet'],
                array_map(fn($z) => [$label($z), $z['fortschritt'] . ' %', self::euro($z['bac']), self::euro($z['ist']), $z['eac'] === null ? '–' : self::euro($z['eac']) . ($z['warnung'] ? ' !' : '')], $p['zeilen']), 'projekt');
        }
        if ($o['zeilen'] !== []) {
            $d['tabellen'][] = self::tabelle('Nicht abgerechnete Leistungen', ['Projekt', 'Kunde', 'Stunden', 'Betrag netto', 'Älteste'],
                array_map(fn($z) => [$label($z), $z['kunde'], self::stunden((float)$z['stunden']), self::euro($z['betrag']), datumDe($z['aelteste'])], $o['zeilen']), 'projekt');
        }
        if ($a['zeilen'] !== []) {
            $d['tabellen'][] = self::tabelle('Auslastung', ['Person', 'Projektstunden', 'Kapazität', 'Auslastung', 'Abrechenbar'],
                array_map(fn($z) => [$z['name'], self::stunden((float)$z['stunden']), $z['kapazitaet'] === null ? '–' : self::stunden((float)$z['kapazitaet']),
                    self::prozent($z['auslastung']), self::prozent($z['abrechenbar'])], $a['zeilen']), 'person');
        }
        $gross = $n['zeilen'];
        usort($gross, fn($x, $y) => $y['erloes'] <=> $x['erloes']);
        if ($gross !== []) {
            $d['diagramme'][] = ['titel' => 'Erlös und Kosten der größten Projekte', 'serien' => ['Erlös', 'Kosten'],
                'gruppen' => array_map(fn($z) => [mb_substr($z['kuerzel'] !== '' && $z['kuerzel'] !== null ? $z['kuerzel'] : $z['name'], 0, 9), $z['erloes'], $z['stundenkosten'] + $z['sachkosten']], array_slice($gross, 0, 8))];
        }

        foreach (array_slice($warnungen, 0, 5) as $z) {
            $d['hinweise'][] = $label($z) . ': erwartete Endkosten ' . ($z['eac'] === null ? 'nicht berechenbar, Plankosten bereits überschritten' : self::euro($z['eac']) . ' bei Plankosten von ' . self::euro($z['bac'])) . '.';
        }
        $minus = count(array_filter($n['zeilen'], fn($z) => $z['db'] < 0));
        if ($minus > 0) {
            $d['hinweise'][] = "{$minus} Projekte haben einen negativen Deckungsbeitrag.";
        }
        if ($o['summe'] > 0) {
            $d['hinweise'][] = 'Noch nicht abgerechnet sind ' . self::euro($o['summe']) . ' – Zeiten in den Projekten abrechnen.';
        }
        if ($n['ohne_satz']) {
            $d['hinweise'][] = 'Für einen Teil der Stunden fehlt ein interner Kostensatz; die Kosten sind zu niedrig.';
        }
    }

    // ---------- Simulation ----------

    /** Ampel nach Wahrscheinlichkeit eines erwünschten Ausgangs: ab 70 % grün, ab 40 % gelb, sonst rot. */
    private static function ampelGut(float $p): string
    {
        return $p >= 0.7 ? 'gruen' : ($p >= 0.4 ? 'gelb' : 'rot');
    }

    /** Ampel nach Wahrscheinlichkeit eines unerwünschten Ausgangs: unter 20 % grün, unter 50 % gelb, sonst rot. */
    private static function ampelRisiko(float $p): string
    {
        return $p < 0.2 ? 'gruen' : ($p < 0.5 ? 'gelb' : 'rot');
    }

    /** Abschnitt „Simulation“ mit Standardeinstellungen (fester Startwert: vergleichbar und nachvollziehbar); ohne Datenbasis entfällt er. */
    private function simulation(array &$d, string $bereich, int $jahr, string $heute): void
    {
        $sim = new ControllingSimulation($this->pdo, $this->org);
        $opt = Simulation::optionen([]);
        match ($bereich) {
            'vertrieb' => $this->simulationVertrieb($d, $sim->vertrieb($jahr, $opt, $heute)),
            'finanz' => $this->simulationFinanz($d, $sim->finanz($opt, $heute)),
            'projekt' => $this->simulationProjekt($d, $sim->projekt($opt, $heute)),
        };
    }

    /** Tabellen „Perzentile“ und „Annahmen“ sowie die Treibertabelle; Namen der Treiber werden für die KI maskiert. */
    private function simulationTabellen(array &$d, string $name, array $r, array $zeilen, string $treiberKopf, string $namensart): void
    {
        $d['tabellen'][] = self::tabelle("Simulation: $name", ['Kennzahl', 'Wert'], $zeilen);
        if ($r['treiber'] !== []) {
            foreach ($r['treiber'] as $t) {
                self::merken($d, (string)$t['name'], $namensart);
            }
            $d['tabellen'][] = self::tabelle('Simulation: größte Treiber', [$treiberKopf, 'Wirkung auf die Streuung'],
                array_map(fn($t) => [$t['name'], self::euro((int)round($t['wirkung']))], $r['treiber']), $namensart);
        }
        $annahmen = [['Läufe', number_format((int)$r['opt']['laeufe'], 0, ',', '.'), 'Einstellung'], ['Startwert', (string)$r['opt']['start'], 'Einstellung']];
        foreach ($r['annahmen'] as $a) {
            $annahmen[] = [$a['name'], $a['wert'], $a['aus_daten'] ? 'aus Ihren Daten' : 'Standardannahme'];
        }
        $d['tabellen'][] = self::tabelle('Simulation: Annahmen', ['Annahme', 'Wert', 'Herkunft'], $annahmen);
    }

    private function simulationVertrieb(array &$d, array $r): void
    {
        if ($r['leer']) {
            return;
        }
        $z = $r['zusammenfassung'];
        $spanne = 'Spanne ' . self::euro((int)round($z['p10'])) . ' bis ' . self::euro((int)round($z['p90']));
        if ($r['p_ziel'] !== null) {
            $d['kennzahlen'][] = self::kennzahl('Zielwahrscheinlichkeit (Simulation)', Simulation::prozentText($r['p_ziel']), 'Jahresumsatz erwartet ' . self::euro((int)round($z['p50'])) . ', ' . $spanne, self::ampelGut($r['p_ziel']));
            $d['hinweise'][] = 'Simulation: Mit ' . Simulation::prozentText($r['p_ziel']) . ' Wahrscheinlichkeit wird der Jahresumsatz von ' . self::euro($r['schwelle'])
                . ' erreicht (erwartet ' . self::euro((int)round($z['p50'])) . ', ' . $spanne . ').';
        } else {
            $d['kennzahlen'][] = self::kennzahl('Jahresumsatz erwartet (Simulation)', self::euro((int)round($z['p50'])), $spanne);
            $d['hinweise'][] = 'Simulation: Erwarteter Jahresumsatz ' . self::euro((int)round($z['p50'])) . ' (' . $spanne . '); ohne Jahresziel keine Zielaussage.';
        }
        if ($r['treiber'] !== []) {
            self::merken($d, (string)$r['treiber'][0]['name'], 'projekt');
            $d['hinweise'][] = 'Simulation: Größter Einfluss auf das Jahresergebnis: ' . $r['treiber'][0]['name'] . '.';
        }
        $this->simulationTabellen($d, 'Jahresumsatz', $r, [['Umsatz bisher (netto)', self::euro($r['ist'])], ['Niedrig (P10)', self::euro((int)round($z['p10']))],
            ['Erwartet (P50)', self::euro((int)round($z['p50']))], ['Hoch (P90)', self::euro((int)round($z['p90']))]], 'Chance', 'projekt');
        $marken = [['wert' => $z['p10'], 'name' => 'P10'], ['wert' => $z['p50'], 'name' => 'P50'], ['wert' => $z['p90'], 'name' => 'P90']];
        if ($r['schwelle'] > 0) {
            $marken[] = ['wert' => (float)$r['schwelle'], 'name' => 'Ziel', 'warnung' => true];
        }
        $d['diagramme'][] = ['titel' => 'Simulation: Verteilung des Jahresumsatzes', 'art' => 'histogramm', 'klassen' => $r['klassen'], 'marken' => $marken];
    }

    private function simulationFinanz(array &$d, array $r): void
    {
        if ($r['leer']) {
            return;
        }
        $z = $r['zusammenfassung'];
        $p = $r['wahrscheinlichkeit_unter_schwelle'];
        $grenze = $r['schwelle'] > 0 ? 'unter den Mindestbestand von ' . self::euro($r['schwelle']) : 'unter 0 €';
        $woche = $r['kritische_woche'] === null ? '' : ', am wahrscheinlichsten in Woche ' . $r['kritische_woche'];
        $d['kennzahlen'][] = self::kennzahl('Liquiditätsrisiko (Simulation)', Simulation::prozentText($p),
            'Tiefststand erwartet ' . self::euro((int)round($z['p50'])) . ($r['kritische_woche'] === null ? '' : ', kritisch in Woche ' . $r['kritische_woche']), self::ampelRisiko((float)$p));
        $d['hinweise'][] = 'Simulation: Mit ' . Simulation::prozentText($p) . ' Wahrscheinlichkeit fällt der Kontostand in den nächsten 13 Wochen ' . $grenze . $woche
            . ($r['schwelle'] > 0 ? ' (unter 0 €: ' . Simulation::prozentText($r['wahrscheinlichkeit_unter_null']) . ')' : '') . '.';
        if ($r['treiber'] !== []) {
            self::merken($d, (string)$r['treiber'][0]['name'], 'kunde');
            $d['hinweise'][] = 'Simulation: Größter Einfluss auf den Tiefststand: ' . $r['treiber'][0]['name'] . '.';
        }
        $this->simulationTabellen($d, 'Tiefststand der Liquidität', $r, [['Kontostand heute', self::euro($r['start'])], ['Niedrig (P10)', self::euro((int)round($z['p10']))],
            ['Erwartet (P50)', self::euro((int)round($z['p50']))], ['Hoch (P90)', self::euro((int)round($z['p90']))],
            ['Unter 0 €', Simulation::prozentText($r['wahrscheinlichkeit_unter_null'])]], 'Posten', 'kunde');
        $marken = [['wert' => $z['p10'], 'name' => 'P10'], ['wert' => $z['p50'], 'name' => 'P50'], ['wert' => $z['p90'], 'name' => 'P90']];
        if ($r['schwelle'] > 0) {
            $marken[] = ['wert' => (float)$r['schwelle'], 'name' => 'Mindestbestand', 'warnung' => true];
        }
        $d['diagramme'][] = ['titel' => 'Simulation: Verteilung des Tiefststands der Liquidität', 'art' => 'histogramm', 'klassen' => $r['klassen'], 'marken' => $marken];
    }

    private function simulationProjekt(array &$d, array $r): void
    {
        if ($r['leer']) {
            return;
        }
        $hoch = array_values(array_filter($r['projekte'], fn($p) => ($p['p_kosten_ueber'] ?? 0) >= 0.5 || ($p['p_termin_ueber'] ?? 0) >= 0.5));
        $d['kennzahlen'][] = self::kennzahl('Projektrisiko (Simulation)', (string)count($hoch), 'Projekte mit hoher Überschreitungswahrscheinlichkeit, von ' . count($r['projekte']) . ' simulierten',
            $hoch === [] ? 'gruen' : 'rot');
        $label = fn(array $p) => trim(($p['kuerzel'] ?? '') . ' ' . $p['name']);
        foreach ($r['projekte'] as $p) {
            self::merken($d, $label($p), 'projekt');
            self::merken($d, (string)$p['name'], 'projekt');
        }
        foreach (array_slice($hoch, 0, 5) as $p) {
            $d['hinweise'][] = 'Simulation: ' . $label($p) . ' überschreitet die Plankosten mit ' . Simulation::prozentText($p['p_kosten_ueber'])
                . ' Wahrscheinlichkeit' . ($p['p_termin_ueber'] === null ? '' : ' und den Termin mit ' . Simulation::prozentText($p['p_termin_ueber'])) . '.';
        }
        if ($hoch === []) {
            $d['hinweise'][] = 'Simulation: Kein Projekt überschreitet Plankosten oder Termin mit mindestens 50 % Wahrscheinlichkeit.';
        }
        $d['tabellen'][] = self::tabelle('Simulation: Überschreitungsrisiko je Projekt', ['Projekt', 'Plankosten', 'Endkosten (P50)', 'Kosten über Plan', 'Termin über Plan'],
            array_map(fn($p) => [$label($p), self::euro($p['bac']), self::euro((int)round($p['kosten']['p50'])), Simulation::prozentText($p['p_kosten_ueber']), Simulation::prozentText($p['p_termin_ueber'])], $r['projekte']), 'projekt');
        $annahmen = [['Läufe', number_format((int)$r['opt']['laeufe'], 0, ',', '.'), 'Einstellung'], ['Startwert', (string)$r['opt']['start'], 'Einstellung']];
        foreach ($r['annahmen'] as $a) {
            $annahmen[] = [$a['name'], $a['wert'], $a['aus_daten'] ? 'aus Ihren Daten' : 'Standardannahme'];
        }
        $d['tabellen'][] = self::tabelle('Simulation: Annahmen', ['Annahme', 'Wert', 'Herkunft'], $annahmen);
    }

    // ---------- Texte ----------

    /** Kommentar ohne KI-Modell: die regelbasierten Hinweise als Stichpunkte. */
    public static function regelKommentar(array $d): string
    {
        return implode("\n", array_map(fn($h) => '- ' . $h, $d['hinweise']));
    }

    /** Textfassung des Berichts. $ohnePersonen lässt die Personentabellen weg. */
    public function text(array $d, bool $ohnePersonen = false): string
    {
        $zeilen = [$d['titel'] . ', ' . $d['zeitraum'], '', 'Kennzahlen'];
        foreach ($d['kennzahlen'] as $k) {
            $zeilen[] = '- ' . $k['name'] . ': ' . $k['wert'] . ($k['zusatz'] !== '' ? ' (' . $k['zusatz'] . ')' : '') . ($k['ampel'] !== '' ? ' [' . self::AMPEL[$k['ampel']][1] . ']' : '');
        }
        foreach ($d['tabellen'] as $t) {
            if ($ohnePersonen && $t['art'] === 'person') {
                continue;
            }
            array_push($zeilen, '', $t['titel'], implode(' | ', $t['kopf']));
            foreach (array_slice($t['zeilen'], 0, self::MAX_ZEILEN) as $z) {
                $zeilen[] = implode(' | ', $z);
            }
        }
        array_push($zeilen, '', 'Hinweise', self::regelKommentar($d));
        return implode("\n", $zeilen);
    }

    private static function buchstaben(int $n): string
    {
        $s = '';
        for ($n++; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    }

    /**
     * Zusammenfassung für die KI: ohne Personentabellen, Namen durch Platzhalter ersetzt.
     * @return array{0:string, 1:array<string,string>} Text und [Platzhalter => Name]
     */
    public function fuerKi(array $d): array
    {
        $ersatz = $zurueck = $anzahl = [];
        foreach ($d['namen'] as $name => $art) {
            $name = (string)$name;
            $n = $anzahl[$art] ?? 0;
            $anzahl[$art] = $n + 1;
            $platz = self::PLATZHALTER[$art] . ' ' . ($art === 'kunde' ? self::buchstaben($n) : $n + 1);
            $ersatz[$name] = $platz;
            $zurueck[$platz] = $name;
        }
        $text = $this->text($d, true);
        return [$ersatz === [] ? $text : strtr($text, $ersatz), $zurueck];
    }

    /** @param array<string,string> $namen [Platzhalter => Name] */
    public static function namenEinsetzen(string $text, array $namen): string
    {
        return preg_replace_callback('/\b(?:Kunde [A-Z]{1,2}|Projekt \d+|Person \d+)\b/u', fn($m) => $namen[$m[0]] ?? $m[0], $text) ?? $text;
    }

    /** „Abweichungen erklären“: Kommentar des KI-Modells, ohne KI-Modell die regelbasierten Hinweise. */
    public function kommentar(array $d, ?KiModell $modell = null): string
    {
        if (!EinkaufAgent::verfuegbar($this->org)) {
            return self::regelKommentar($d);
        }
        [$text, $namen] = $this->fuerKi($d);
        return self::namenEinsetzen((new EinkaufAgent($this->pdo, $this->orgId(), $modell))->controllingKommentar($text), $namen);
    }

    // ---------- PDF und Archiv ----------

    public function dateiname(array $d): string
    {
        return sprintf('%s-%d-bis-%02d.pdf', self::BEREICHE[$d['bereich']][0], $d['jahr'], $d['bis']);
    }

    private static function kuerzen(MinimalPdf $pdf, string $text, float $breite, float $groesse): string
    {
        if ($pdf->breite($text, $groesse) <= $breite) {
            return $text;
        }
        while ($text !== '' && $pdf->breite($text . '...', $groesse) > $breite) {
            $text = mb_substr($text, 0, -1);
        }
        return $text . '...';
    }

    private static function absatz(MinimalPdf $pdf, string $text, float $einzug = 0): void
    {
        foreach ($pdf->umbrechen($text, $pdf->contentWidth() - $einzug, 10) as $zeile) {
            $pdf->zeile([['text' => $zeile, 'x' => 50 + $einzug, 'breite' => $pdf->contentWidth() - $einzug, 'align' => 'left']], 14);
        }
    }

    private static function ueberschrift(MinimalPdf $pdf, string $titel, float $platz = 60): void
    {
        $pdf->ensureSpace($platz);
        $pdf->moveDown(8);
        $pdf->heading($titel, 12);
    }

    public function pdf(array $d, string $kommentar = ''): string
    {
        $pdf = new MinimalPdf();
        $pdf->addPage();
        $pdf->heading($d['titel'] . ' – Bericht', 17);
        self::absatz($pdf, ($this->org['name'] ?? '') . ' · ' . $d['zeitraum'] . ' · erstellt am ' . date('d.m.Y'));
        $pdf->hr();

        self::ueberschrift($pdf, 'Kennzahlen');
        foreach ($d['kennzahlen'] as $k) {
            $pdf->ensureSpace(32);
            $y = $pdf->y();
            if ($k['ampel'] !== '') {
                $pdf->farbFlaeche(50, $y - 1, 9, 9, self::AMPEL[$k['ampel']][0]);
                $pdf->text(self::AMPEL[$k['ampel']][1], 63, $y, 8);
            }
            $pdf->text($k['name'], 115, $y, 10);
            $pdf->textRechts($k['wert'], 545, $y, 11, true);
            if ($k['zusatz'] !== '') {
                $pdf->text(self::kuerzen($pdf, $k['zusatz'], 430, 8), 115, $y - 11, 8);
            }
            $pdf->moveDown($k['zusatz'] !== '' ? 28 : 18);
        }

        self::ueberschrift($pdf, 'Hinweise');
        foreach ($d['hinweise'] as $h) {
            self::absatz($pdf, '- ' . $h);
        }
        if (trim($kommentar) !== '') {
            self::ueberschrift($pdf, 'Kommentar');
            self::absatz($pdf, str_replace("\r", '', trim($kommentar)));
        }

        foreach ($d['diagramme'] as $dia) {
            $this->zeichneDiagramm($pdf, $dia);
        }

        foreach ($d['tabellen'] as $t) {
            self::ueberschrift($pdf, $t['titel']);
            $spalten = count($t['kopf']);
            $erste = 175.0;
            $breite = ($pdf->contentWidth() - $erste) / max(1, $spalten - 1);
            $zeile = function (array $werte, bool $fett) use ($pdf, $erste, $breite): void {
                $zellen = [];
                foreach (array_values($werte) as $i => $w) {
                    $b = $i === 0 ? $erste : $breite;
                    $zellen[] = ['text' => self::kuerzen($pdf, (string)$w, $b - 6, 8.5), 'x' => $i === 0 ? 50 : 50 + $erste + ($i - 1) * $breite,
                        'breite' => $b, 'align' => $i === 0 ? 'left' : 'right', 'groesse' => 8.5, 'fett' => $fett];
                }
                $pdf->zeile($zellen, 13);
            };
            $zeile($t['kopf'], true);
            $pdf->linie(50, $pdf->y() + 9, 545, $pdf->y() + 9);
            foreach (array_slice($t['zeilen'], 0, self::MAX_ZEILEN) as $z) {
                $zeile($z, false);
            }
            if (count($t['zeilen']) > self::MAX_ZEILEN) {
                self::absatz($pdf, '... und ' . (count($t['zeilen']) - self::MAX_ZEILEN) . ' weitere Zeilen (vollständig als CSV auf der jeweiligen Seite).');
            }
        }

        for ($i = 0, $n = $pdf->seitenAnzahl(); $i < $n; $i++) {
            $pdf->waehleSeite($i);
            $pdf->textRechts('Seite ' . ($i + 1) . ' von ' . $n, 545, 28, 8);
        }
        return $pdf->alsString();
    }

    /** Säulendiagramm mit zwei Reihen und einer Achse; die Zahlen stehen zusätzlich in den Tabellen. */
    private function zeichneDiagramm(MinimalPdf $pdf, array $dia): void
    {
        if (($dia['art'] ?? '') === 'histogramm') {
            $this->zeichneHistogramm($pdf, $dia);
            return;
        }
        $max = 0;
        foreach ($dia['gruppen'] as $g) {
            $max = max($max, $g[1], $g[2]);
        }
        if ($max <= 0) {
            return;
        }
        $hoehe = 90.0;
        self::ueberschrift($pdf, $dia['titel'], $hoehe + 75);
        $y = $pdf->y();
        $farben = [Diagramm::FARBE_EIN, Diagramm::FARBE_AUS];
        foreach ($dia['serien'] as $i => $name) {
            $pdf->farbFlaeche(50 + $i * 70, $y, 8, 8, $farben[$i]);
            $pdf->text($name, 62 + $i * 70, $y, 8);
        }
        $pdf->textRechts('Höchstwert ' . self::euro($max), 545, $y, 8);
        $boden = $y - 12 - $hoehe;
        $schritt = $pdf->contentWidth() / max(8, count($dia['gruppen']));
        $saeule = min(16.0, ($schritt - 8) / 2);
        foreach ($dia['gruppen'] as $n => $g) {
            $x = 50 + $n * $schritt + 4;
            foreach ([0, 1] as $i) {
                $h = max(0, $g[$i + 1]) / $max * $hoehe;
                if ($h > 0) {
                    $pdf->farbFlaeche($x + $i * ($saeule + 2), $boden, $saeule, $h, $farben[$i]);
                }
            }
            $pdf->text(self::kuerzen($pdf, (string)$g[0], $schritt - 4, 7.5), $x, $boden - 11, 7.5);
        }
        $pdf->linie(50, $boden, 545, $boden);
        $pdf->setzeY($boden - 28);
    }

    /** Histogramm der Simulation mit Marken (P10/P50/P90, Schwelle) als Säulen und dünnen Linien. */
    private function zeichneHistogramm(MinimalPdf $pdf, array $dia): void
    {
        $klassen = $dia['klassen'];
        if ($klassen === []) {
            return;
        }
        $marken = $dia['marken'];
        [$von, $bis] = Diagramm::histogrammBereich($klassen, $marken);
        $maxAnzahl = max(1, ...array_column($klassen, 'anzahl'));
        $hoehe = 90.0;
        $breite = $pdf->contentWidth();
        self::ueberschrift($pdf, $dia['titel'], $hoehe + 75);
        $boden = $pdf->y() - 4 - $hoehe;
        $x = fn(float $w): float => 50 + (max($von, min($bis, $w)) - $von) / ($bis - $von) * $breite;
        foreach ($klassen as $k) {
            $h = $k['anzahl'] / $maxAnzahl * $hoehe;
            if ($h > 0) {
                $pdf->farbFlaeche($k['bis'] > $k['von'] ? $x((float)$k['von']) : $x((float)$k['von']) - 6, $boden, $k['bis'] > $k['von'] ? max(1.0, $x((float)$k['bis']) - $x((float)$k['von']) - 1) : 12.0, $h, Diagramm::FARBE_EIN);
            }
        }
        $beschriftung = [];
        foreach ($marken as $m) {
            $pdf->farbFlaeche($x((float)$m['wert']) - 0.5, $boden, 1.2, $hoehe + 4, !empty($m['warnung']) ? Diagramm::FARBE_WARNUNG : '#1d2433');
            $beschriftung[] = $m['name'] . ' ' . self::euro((int)round($m['wert']));
        }
        $pdf->linie(50, $boden, 545, $boden);
        $pdf->text(self::euro((int)round($von)), 50, $boden - 11, 8);
        $pdf->textRechts(self::euro((int)round($bis)), 545, $boden - 11, 8);
        $pdf->text(self::kuerzen($pdf, implode('   ·   ', $beschriftung), 495, 8), 50, $boden - 24, 8);
        $pdf->setzeY($boden - 38);
    }

    /** Legt den Bericht im Archiv ab (dort nur für Administratoren sichtbar). */
    public function archivieren(array $d, string $kommentar, int $benutzerId): int
    {
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId(), $benutzerId)
            ?? throw new EingabeFehler('Die App „Archiv“ ist für die Organisation nicht freigeschaltet.');
        return $archiv->ablegen($this->pdf($d, $kommentar), $this->dateiname($d), 'controlling', 'sonstiges', null, null,
            date('Y-m-d'), null, ['schlagwoerter' => 'Controlling ' . $d['jahr'], 'beschreibung' => $d['titel'] . ', ' . $d['zeitraum']]);
    }
}
