<?php
// Vertriebssimulation: Jahresumsatz aus Ist-Umsatz und offenen Chancen
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'simv', 'euer', ['steuernummer' => '203/111/44444']);
[$fremd, $fremdAdmin] = testOrg($pdo, 'simv-fremd', 'euer');
$orgs = new Organisationen($pdo);
$heute = '2026-04-01';
$kunde = fn(int $o, string $n) => (new Kontakte($pdo, $o))->speichern(null, ['typ' => 'firma', 'firmenname' => $n, 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'kunde' => '1']);
$chancenVon = fn(int $o, int $benutzer) => fn(string $titel, string $wert, array $mehr = []) => (new Crm($pdo, $o))->speichern(null, ['titel' => $titel, 'phase' => 'angebot', 'wert' => $wert] + $mehr, $benutzer);
$chance = $chancenVon($org, $admin);
$sicher = $chance('Sicher', '10.000', ['wahrscheinlichkeit' => '100', 'erwartet_am' => '2026-06-15']);
$nie = $chance('Nie', '5.000', ['wahrscheinlichkeit' => '0', 'erwartet_am' => '2026-07-01']);
$chance('Ohne Termin', '1.000', ['wahrscheinlichkeit' => '100']);
$chance('Nächstes Jahr', '2.000', ['wahrscheinlichkeit' => '100', 'erwartet_am' => '2027-03-01']);
$abger = $chance('Schon abgerechnet', '3.000', ['wahrscheinlichkeit' => '100', 'erwartet_am' => '2026-08-01']);
$fremdeChance = $chancenVon($fremd, $fremdAdmin)('Fremde Chance', '9.000', ['wahrscheinlichkeit' => '100', 'erwartet_am' => '2026-06-15']);

$re = new Rechnungen($pdo, $org);
$rechnung = function (int $kontakt, string $datum, string $netto, array $mehr = []) use ($re): int {
    $id = $re->entwurfSpeichern(null, ['kontakt_id' => $kontakt, 'datum' => $datum, 'faellig_am' => $datum, 'betreff' => 'R'] + $mehr, [['text' => 'L', 'menge' => '1', 'einzelpreis' => $netto, 'ust_satz' => 19]]);
    $re->stellen($id);
    return $id;
};
$k1 = $kunde($org, 'Anker AG');
$rechnung($k1, '2026-01-25', '1.000');
$rechnung($k1, '2026-02-10', '500', ['chance_id' => $abger]);

$cv = new ControllingVertrieb($pdo, $org);
$sim = new ControllingSimulation($pdo, $orgs->nachId($org));
$opt = Simulation::optionen([]);
$still = ['faktor' => 0.0] + $opt; // ohne Streuung (nur direkt übergeben, optionen() lässt das nicht zu)

// ---------- Eingaben ----------
$e = $cv->simulationEingaben(2026, $heute);
pruefe($e['ist'] === 150000 && $e['ist_monate'][1] === 100000 && $e['ist_monate'][2] === 50000, 'Eingaben: Ist-Umsatz je Monat');
$ids = array_column($e['chancen'], 'id');
sort($ids);
pruefe($ids === [$sicher, $nie], 'Eingaben: ohne Termin, nächstes Jahr, abgerechnet und fremde Organisation zählen nicht');
pruefe($e['ziel'] === 0, 'Eingaben: ohne Jahresziel ist das Ziel 0');

// ---------- Ergebnis ----------
$r1 = $sim->vertrieb(2026, $opt, $heute);
$r2 = $sim->vertrieb(2026, $opt, $heute);
pruefe($r1['zusammenfassung'] === $r2['zusammenfassung'] && $r1['leer'] === false, 'Gleiche Optionen ergeben dasselbe Ergebnis');
$r = $sim->vertrieb(2026, $still, $heute);
pruefe($r['zusammenfassung']['p10'] === $r['zusammenfassung']['p90'] && $r['zusammenfassung']['p50'] === 1150000.0, 'Ohne Streuung: sichere Chance 100 %, Chance mit 0 % trägt nichts bei, Ist kommt dazu');
pruefe($r['p_ziel'] === null && $r['schwelle'] === 0, 'Ohne Jahresziel keine Zielaussage');
$cv->zieleSpeichern(2026, [0 => ['jahr' => '20.000', 'monate' => array_fill(1, 12, '')]]);
$r = $sim->vertrieb(2026, $still, $heute);
pruefe($r['ziel'] === 2000000 && $r['schwelle'] === 2000000 && $r['p_ziel'] === 0.0, 'Jahresziel über dem Erwartbaren: Wahrscheinlichkeit 0 %');
$r = $sim->vertrieb(2026, ['schwelle' => 1000000] + $still, $heute);
pruefe($r['schwelle'] === 1000000 && $r['p_ziel'] === 1.0, 'Eigene Schwelle unter dem Erwartbaren: Wahrscheinlichkeit 100 %');
$fa = $r1['faecher'];
pruefe(count($fa) === 12 && $fa[11]['p50'] === $r1['zusammenfassung']['p50'], 'Fächer: zwölf Monate, Dezember = Jahresergebnis');
$monoton = true;
for ($m = 1; $m < 12; $m++) {
    $monoton = $monoton && $fa[$m]['p50'] >= $fa[$m - 1]['p50'];
}
pruefe($monoton, 'Fächer: kumulierter Umsatz fällt nie');
pruefe($r1['annahmen'][0]['aus_daten'] === false && $r1['annahmen'][1]['aus_daten'] === false, 'Ohne Vergleichswerte: Standardannahmen gekennzeichnet');

// ---------- Leerzustand, Mandanten ----------
[$leerOrg] = testOrg($pdo, 'simv-leer', 'euer');
$leer = (new ControllingSimulation($pdo, $orgs->nachId($leerOrg)))->vertrieb(2026, $opt, $heute);
pruefe($leer['leer'] === true, 'Ohne einrechenbare Chancen: Leerzustand');
pruefe((new ControllingVertrieb($pdo, $fremd))->simulationEingaben(2026, $heute)['chancen'][0]['id'] === $fremdeChance, 'Mandantentrennung der Eingaben');

// ---------- Schätzung aus den eigenen Daten ----------
[$aus, $ausAdmin] = testOrg($pdo, 'simv-aus', 'euer');
$cA = $chancenVon($aus, $ausAdmin);
$crmA = new Crm($pdo, $aus);
for ($i = 0; $i < 5; $i++) {
    $c = $cA("Gewonnen $i", '1.000', ['erwartet_am' => '2026-01-10']);
    $crmA->setzePhase($c, 'gewonnen', $ausAdmin);
    $pdo->exec("UPDATE kbs_crm_phasen SET zeitpunkt = '2026-01-20 10:00:00' WHERE chance_id = $c AND nach = 'gewonnen'");
}
$cA('Offen', '4.000', ['wahrscheinlichkeit' => '50', 'erwartet_am' => '2026-09-01']);
$eA = (new ControllingVertrieb($pdo, $aus))->simulationEingaben(2026, $heute);
pruefe($eA['termin_tage'] === [10, 10, 10, 10, 10], 'Terminabweichung gewonnener Chancen in Tagen');
$rA = (new ControllingSimulation($pdo, $orgs->nachId($aus)))->vertrieb(2026, $opt, $heute);
pruefe($rA['annahmen'][0]['aus_daten'] === true && $rA['annahmen'][1]['aus_daten'] === false, 'Ab fünf Vergleichswerten aus den Daten, sonst Standardannahme');

// ---------- Treiber ----------
[$tr, $trAdmin] = testOrg($pdo, 'simv-t', 'euer');
$cT = $chancenVon($tr, $trAdmin);
$cT('Große Chance', '50.000', ['wahrscheinlichkeit' => '50', 'erwartet_am' => '2026-06-01']);
$cT('Kleine Chance', '1.000', ['wahrscheinlichkeit' => '50', 'erwartet_am' => '2026-06-01']);
$rT = (new ControllingSimulation($pdo, $orgs->nachId($tr)))->vertrieb(2026, $opt, $heute);
pruefe(count($rT['treiber']) === 2 && $rT['treiber'][0]['name'] === 'Große Chance', 'Tornado: die größte Chance treibt das Risiko');
