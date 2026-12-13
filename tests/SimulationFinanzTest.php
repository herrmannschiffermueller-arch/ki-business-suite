<?php
// Finanzsimulation: Liquidität über 13 Wochen mit Zahlungsverzug, Ausfall und streuenden Posten
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$heute = '2026-04-01';
$leer = array_fill(1, 12, '');

/** Legt eine Organisation mit Bank (10.000 €) an. @return array{0:int, 1:array, 2:int, 3:Euer} */
$neueOrg = function (string $kuerzel) use ($pdo, $orgs): array {
    [$o] = testOrg($pdo, $kuerzel, 'euer', ['steuernummer' => '203/111/55555']);
    $euer = new Euer($pdo, $o);
    $konto = $euer->kontoSpeichern(null, 'Bank', 'bank', '10.000,00');
    return [$o, $orgs->nachId($o), $konto, $euer];
};
$kontakt = fn(int $o, string $name, bool $lieferant = false) => (new Kontakte($pdo, $o))->speichern(null, ['typ' => 'firma', 'firmenname' => $name, 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg'] + ($lieferant ? ['lieferant' => 1] : ['kunde' => 1]));
$rechnungVon = function (int $o, int $kunde) use ($pdo): callable {
    $re = new Rechnungen($pdo, $o);
    return function (string $datum, string $faellig, string $netto, ?string $bezahlt = null, ?int $konto = null) use ($re, $kunde): int {
        $id = $re->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => $datum, 'faellig_am' => $faellig, 'betreff' => 'R'], [['text' => 'L', 'menge' => '1', 'einzelpreis' => $netto, 'ust_satz' => 0]]);
        $re->stellen($id);
        if ($bezahlt !== null) {
            $re->bezahlt($id, $bezahlt, $konto);
        }
        return $id;
    };
};
$eingang = fn(int $o, int $lieferant, string $nr, string $faellig, int $cent) => $pdo->prepare('INSERT INTO kbs_einkauf_eingangsrechnungen (org_id, kontakt_id, rechnungsnummer, datum, faellig, netto_cent, ust_satz, brutto_cent, status) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)')
    ->execute([$o, $lieferant, $nr, '2026-03-20', $faellig, $cent, $cent, 'erfasst']);

// Hauptorganisation: Start 10.000 €, Rechnung 5.000 € fällig am 10.04., Eingangsrechnung 12.000 € fällig am 20.04.
[$org, $orgZeile, $konto] = $neueOrg('simf');
$rechnung = $rechnungVon($org, $kontakt($org, 'Zahler AG'));
$rechnung('2026-03-25', '2026-04-10', '5.000');
$eingang($org, $kontakt($org, 'Lieferant AG', true), 'E1', '2026-04-20', 1200000);
[$fremd, $fremdZeile] = $neueOrg('simf-fremd');
$rechnungVon($fremd, $kontakt($fremd, 'Fremd AG'))('2026-03-25', '2026-04-05', '99.000');

$sim = new ControllingSimulation($pdo, $orgZeile);
$cf = new ControllingFinanz($pdo, $orgZeile);
$ce = new ControllingEinstellungen($pdo, $org);
$opt = Simulation::optionen([]);
$still = ['faktor' => 0.0] + $opt; // ohne Streuung: kein Ausfall, Verzug = Mittelwert (5 Tage), Beträge exakt

// ---------- Ergebnis ----------
$r1 = $sim->finanz($opt, $heute);
$r2 = $sim->finanz($opt, $heute);
pruefe($r1['leer'] === false && $r1['zusammenfassung'] === $r2['zusammenfassung'], 'Gleiche Optionen ergeben dasselbe Ergebnis');
pruefe($r1['start'] === 1000000 && count($r1['wochen']) === 13, 'Start beim Kontostand, 13 Wochen');
pruefe(count($r1['faecher']) === 13, 'Fächer: 13 Zeitpunkte');
$geordnet = true;
foreach ($r1['faecher'] as $f) {
    $geordnet = $geordnet && $f['p10'] <= $f['p50'] && $f['p50'] <= $f['p90'];
}
pruefe($geordnet, 'Fächer: P10 ≤ P50 ≤ P90');
$r = $sim->finanz($still, $heute);
pruefe($r['zusammenfassung']['p10'] === $r['zusammenfassung']['p90'] && $r['zusammenfassung']['p50'] === 300000.0, 'Ohne Streuung: Tiefststand 3.000 € (10.000 + 5.000 − 12.000), fremde Rechnung bleibt außen vor');
pruefe($r['schwelle'] === 0 && $r['wahrscheinlichkeit_unter_null'] === 0.0 && $r['wahrscheinlichkeit_unter_schwelle'] === $r['wahrscheinlichkeit_unter_null'], 'Mindestbestand 0: beide Aussagen sind gleich');
$ce->speichern(['zuschlag' => '21', 'mindestbestand' => '2.000']);
$r = $sim->finanz($still, $heute);
pruefe($r['schwelle'] === 200000 && $r['wahrscheinlichkeit_unter_schwelle'] === 0.0 && $r['kritische_woche'] === null, 'Mindestbestand unter dem Tiefststand: Wahrscheinlichkeit 0 %, keine kritische Woche');
$ce->speichern(['zuschlag' => '21', 'mindestbestand' => '4.000']);
$r = $sim->finanz($still, $heute);
pruefe($r['schwelle'] === 400000 && $r['wahrscheinlichkeit_unter_schwelle'] === 1.0 && $r['wahrscheinlichkeit_unter_null'] === 0.0 && $r['kritische_woche'] === 3, 'Mindestbestand über dem Tiefststand: Wahrscheinlichkeit 100 %, kritisch in Woche 3');
$r = $sim->finanz(['schwelle' => 200000] + $still, $heute);
pruefe($r['schwelle'] === 200000 && $r['wahrscheinlichkeit_unter_schwelle'] === 0.0, 'Eigene Schwelle überschreibt den Mindestbestand');
$namen = implode('|', array_column($r1['treiber'], 'name'));
pruefe(str_contains($namen, 'Lieferant AG E1'), 'Tornado: die große Eingangsrechnung ist ein Treiber');

// ---------- Leerzustand ----------
[$leerOrg, $leerZeile] = $neueOrg('simf-leer');
pruefe((new ControllingSimulation($pdo, $leerZeile))->finanz($opt, $heute)['leer'] === true, 'Ohne Posten in der Vorschau: Leerzustand');

// ---------- Schätzung aus den eigenen Daten ----------
[$aus, $ausZeile, $ausKonto, $ausEuer] = $neueOrg('simf-aus');
$rA = $rechnungVon($aus, $kontakt($aus, 'Spät AG'));
for ($i = 0; $i < 5; $i++) {
    $rA('2026-01-20', '2026-02-01', '100', '2026-02-11', $ausKonto);
}
$rA('2025-09-15', '2025-10-01', '300');
$rA('2026-03-25', '2026-04-10', '700');
$cfA = new ControllingFinanz($pdo, $ausZeile);
pruefe($cfA->zahlungsverzuege($heute) === [10, 10, 10, 10, 10], 'Zahlungsverzug der in den letzten zwölf Monaten bezahlten Rechnungen');
$q = $cfA->ausfallquote($heute);
pruefe($q['n'] === 7 && abs($q['anteil'] - 1 / 7) < 1e-9, 'Ausfallquote: offen und über 90 Tage überfällig, bezogen auf alle Rechnungen der letzten zwölf Monate');
$ausEuer->kategorieAnlegen('Miete SIM', 'ausgabe');
$rAus = (new ControllingSimulation($pdo, $ausZeile))->finanz($opt, $heute);
$flags = array_column($rAus['annahmen'], 'aus_daten', 'name');
pruefe($rAus['leer'] === false && $flags['Zahlungsverzug offener Rechnungen'] === true && $flags['Ausfall offener Rechnungen'] === true && $flags['Streuung der Ausgaben und Gehälter'] === false, 'Annahmen: Verzug und Ausfall aus den Daten, Ausgaben ohne Budget als Standardannahme');
pruefe($cf->zahlungsverzuege($heute) === [] && $cf->ausfallquote($heute)['n'] === 1, 'Schätzung nutzt nur die eigene Organisation');

// ---------- Budgetabweichung ----------
[$bo, $boZeile, $bk, $bEuer] = $neueOrg('simf-bud');
$miete = $bEuer->kategorieAnlegen('Miete SIM', 'ausgabe');
$buche = fn(string $d, int $cent) => $bEuer->buchen(['datum' => $d, 'typ' => 'ausgabe', 'konto_id' => $bk, 'kategorie_id' => $miete, 'text' => 'x', 'brutto' => $cent, 'ust_satz' => 0]);
$cfB = new ControllingFinanz($pdo, $boZeile);
$plan = ["k:$miete" => ['jahr' => '', 'monate' => [1 => '1.000', 2 => '1.000', 3 => '1.000'] + $leer]];
$cfB->budgetSpeichern(2026, $plan);
$cfB->budgetSpeichern(2025, $plan);
foreach ([2026, 2025] as $j) {
    $buche("$j-01-05", 110000);
    $buche("$j-02-05", 90000);
    $buche("$j-03-05", 100000);
}
$abw = $cfB->budgetAbweichungen(2026, $heute);
sort($abw);
pruefe(count($abw) === 6 && abs($abw[0] + 0.1) < 1e-9 && abs($abw[5] - 0.1) < 1e-9, 'Budgetabweichung: Aufwand gegen Budget je abgeschlossenem Monat, laufendes und Vorjahr');
pruefe($cfB->budgetAbweichungen(2026, '2026-02-15') !== $abw && count($cfB->budgetAbweichungen(2026, '2026-02-15')) === 4, 'Nur abgeschlossene Monate zählen');
pruefe($cf->budgetAbweichungen(2026, $heute) === [], 'Ohne Budget keine Abweichungen');
