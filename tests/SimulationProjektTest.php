<?php
// Projektsimulation: Endkosten und Endtermin je laufendem Projekt
$pdo = Db::get();
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'simp', 'euer', ['steuernummer' => '203/111/66666']);
[$fremd] = testOrg($pdo, 'simp-fremd', 'euer');
$heute = '2026-02-20';
$projekt = fn(int $o, string $name, array $mehr = []) => (new Projekte($pdo, $o))->speichern(null, $mehr + ['name' => $name, 'projektart' => 'intern', 'stundensatz' => '0', 'budget' => '5.000',
    'kosten_ist' => '2.500', 'fortschritt' => '50', 'start' => '2026-01-01', 'ende' => '2026-04-11', 'status' => 'aktiv']);
$a = $projekt($org, 'Im Plan');                                                   // Ist 2.500 = Fertigstellungswert 2.500, Termin genau im Plan
$b = $projekt($org, 'Zu teuer', ['kosten_ist' => '5.000']);                       // Ist 5.000 bei 50 % → Kostenindex 0,5
$c = $projekt($org, 'Ohne Fortschritt', ['fortschritt' => '0', 'kosten_ist' => '0']);
$d = $projekt($org, 'Ohne Termine', ['start' => '', 'ende' => '']);
$f = $projekt($org, 'Zu spät', ['fortschritt' => '25', 'kosten_ist' => '1.250']); // nach 50 von 110 Tagen erst 25 %
$projekt($org, 'Ohne Plan und Budget', ['budget' => '0', 'kosten_ist' => '100']);
$projekt($org, 'Fertig', ['status' => 'abgeschlossen']);
$projekt($fremd, 'Fremdes Projekt', ['fortschritt' => '10']);

$cp = new ControllingProjekt($pdo, $org);
$sim = new ControllingSimulation($pdo, $orgs->nachId($org));
$opt = Simulation::optionen([]);
$still = ['faktor' => 0.0] + $opt; // ohne Streuung (nur direkt übergeben, optionen() lässt das nicht zu)

// ---------- Eingaben ----------
$e = $cp->simulationEingaben($heute);
$ids = array_column($e['projekte'], 'id');
sort($ids);
pruefe($ids === [$a, $b, $c, $d, $f], 'Eingaben: nur laufende Projekte mit Plankosten oder Budget der eigenen Organisation');
$ea = array_column($e['projekte'], null, 'id')[$a];
pruefe($ea['bac'] === 500000 && $ea['ist'] === 250000 && $ea['ev'] === 250000 && $ea['cpi'] === 1.0 && $ea['start'] === '2026-01-01' && $ea['ende'] === '2026-04-11', 'Eingaben: Plankosten, Ist, Fertigstellungswert, Index, Start und Ende');
pruefe(array_column($e['projekte'], null, 'id')[$d]['start'] === null, 'Eingaben: fehlendes Startdatum ist null');
pruefe($e['kosten_abweichung'] === [], 'Eingaben: ohne abgeschlossene Projekte mit Plan keine Vergleichswerte');

// ---------- Ergebnis ----------
$r1 = $sim->projekt($opt, $heute);
$r2 = $sim->projekt($opt, $heute);
pruefe($r1['leer'] === false && $r1['projekte'] === $r2['projekte'], 'Gleiche Optionen ergeben dasselbe Ergebnis');
$r = $sim->projekt($still, $heute);
$je = array_column($r['projekte'], null, 'id');
pruefe($je[$a]['kosten']['p10'] === $je[$a]['kosten']['p90'] && $je[$a]['kosten']['p50'] === 500000.0 && $je[$a]['p_kosten_ueber'] === 0.0, 'Im Plan, ohne Streuung: Endkosten = Plankosten, Überschreitung 0 % (Gleichheit zählt nicht)');
pruefe($je[$b]['p_kosten_ueber'] === 1.0 && $je[$b]['kosten']['p50'] === 1000000.0, 'Kostenindex 0,5: Endkosten das Doppelte, Überschreitung 100 %');
pruefe($je[$c]['termin'] === null && $je[$c]['p_termin_ueber'] === null && $je[$c]['kosten']['p50'] === 500000.0, 'Fortschritt 0: keine Terminaussage, Kosten mit Kostenindex 1');
pruefe($je[$d]['termin'] === null && $je[$d]['kosten']['p50'] === 500000.0, 'Ohne Start und Ende: keine Terminaussage, Kosten vorhanden');
pruefe($je[$a]['termin'] !== null && $je[$a]['p_termin_ueber'] === 0.0 && $je[$a]['termin']['p50'] === 50.0, 'Termin im Plan: noch 50 Tage, Überschreitung 0 %');
pruefe($je[$f]['p_termin_ueber'] === 1.0 && $je[$f]['termin']['p50'] === 150.0, 'Zu langsam: Restdauer 150 Tage, Überschreitung 100 %');
pruefe(count($je[$a]['klassen']) >= 1 && $je[$a]['ende'] === '2026-04-11' && $r['heute'] === $heute, 'Ergebnis trägt Klassen, Endtermin und Stichtag');
$stoerung = $sim->projekt($opt, $heute);
$jeS = array_column($stoerung['projekte'], null, 'id');
pruefe($jeS[$a]['kosten']['p10'] < $jeS[$a]['kosten']['p90'] && $jeS[$a]['p_kosten_ueber'] > 0.0 && $jeS[$a]['p_kosten_ueber'] < 1.0, 'Mit Streuung: Überschreitung ist eine echte Wahrscheinlichkeit');
pruefe($r1['annahmen'][0]['aus_daten'] === false && $r1['annahmen'][1]['aus_daten'] === false, 'Ohne Vergleichswerte: Standardannahmen gekennzeichnet');

// ---------- Leerzustand und Mandanten ----------
[$leerOrg] = testOrg($pdo, 'simp-leer', 'euer');
pruefe((new ControllingSimulation($pdo, $orgs->nachId($leerOrg)))->projekt($opt, $heute)['leer'] === true, 'Ohne laufende Projekte mit Plan: Leerzustand');
pruefe(!in_array('Fremdes Projekt', array_column($r1['projekte'], 'name'), true), 'Mandantentrennung');

// ---------- Schätzung aus abgeschlossenen Projekten ----------
[$aus] = testOrg($pdo, 'simp-aus', 'euer');
$cpA = new ControllingProjekt($pdo, $aus);
for ($i = 0; $i < 5; $i++) {
    $x = $projekt($aus, "Abgeschlossen $i", ['status' => 'abgeschlossen', 'kosten_ist' => '1.100', 'budget' => '0']);
    $cpA->planSpeichern($x, ['plansachkosten' => '1.000']);
}
$projekt($aus, 'Läuft noch');
$eA = $cpA->simulationEingaben($heute);
pruefe(count($eA['kosten_abweichung']) === 5 && abs($eA['kosten_abweichung'][0] - 0.1) < 1e-9, 'Abweichung Ist-Kosten zu Plankosten abgeschlossener Projekte');
$rA = (new ControllingSimulation($pdo, $orgs->nachId($aus)))->projekt($opt, $heute);
pruefe($rA['annahmen'][0]['aus_daten'] === true && $rA['annahmen'][1]['aus_daten'] === false, 'Ab fünf Vergleichswerten Kostenstreuung aus den Daten, Terminstreuung bleibt Standardannahme');
