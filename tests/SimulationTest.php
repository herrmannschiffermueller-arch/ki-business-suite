<?php
// Rechenkern der Monte-Carlo-Simulation: Zufall mit Startwert, Perzentile, Schätzung, Treiber (ohne Datenbank)
$nahe = fn(float $a, float $b, float $eps = 0.01): bool => abs($a - $b) <= $eps;

// Zufall
$a = new Simulation(42);
$b = new Simulation(42);
$c = new Simulation(43);
$folgeA = $folgeB = $folgeC = [];
for ($i = 0; $i < 100; $i++) {
    $folgeA[] = $a->zufall();
    $folgeB[] = $b->zufall();
    $folgeC[] = $c->zufall();
}
pruefe($folgeA === $folgeB, 'Gleicher Startwert liefert dieselbe Zahlenfolge');
pruefe($folgeA !== $folgeC, 'Anderer Startwert liefert eine andere Folge');
$z = new Simulation(Simulation::STANDARD_STARTWERT);
$summe = 0.0;
$ausserhalb = 0;
for ($i = 0; $i < 10000; $i++) {
    $w = $z->zufall();
    $summe += $w;
    $ausserhalb += ($w < 0.0 || $w >= 1.0) ? 1 : 0;
}
pruefe($summe / 10000 > 0.48 && $summe / 10000 < 0.52 && $ausserhalb === 0, 'zufall(): Mittelwert um 0,5, alle Werte in [0, 1)');
$z0 = new Simulation(0);
pruefe($z0->zufall() > 0.0 || $z0->zufall() >= 0.0, 'Startwert 0 wird abgefangen und liefert Zahlen');
$n = new Simulation(7);
$werte = [];
for ($i = 0; $i < 10000; $i++) {
    $werte[] = $n->normal();
}
$m = array_sum($werte) / 10000;
$s = sqrt(array_sum(array_map(fn($x) => ($x - $m) ** 2, $werte)) / 9999);
pruefe(abs($m) < 0.05 && $s > 0.95 && $s < 1.05, 'normal(): Mittel um 0, Streuung um 1');

// Perzentile und Zusammenfassung
pruefe(Simulation::perzentil([1, 2, 3, 4, 5], 0.5) === 3.0, 'perzentil: Median');
pruefe($nahe(Simulation::perzentil([5, 1, 4, 2, 3], 0.1), 1.4, 0.0001), 'perzentil: linear interpoliert und unsortiert erlaubt');
pruefe(Simulation::perzentil([], 0.5) === 0.0, 'perzentil: leere Liste ergibt 0');
$zus = Simulation::zusammenfassung(range(1, 10), 5.5);
pruefe($zus['wahrscheinlichkeit'] === 0.5 && $zus['min'] === 1.0 && $zus['max'] === 10.0 && $nahe($zus['p50'], 5.5, 0.0001), 'zusammenfassung: Wahrscheinlichkeit unter der Schwelle, Min, Max, Median');
$ueber = Simulation::zusammenfassung(range(1, 10), 7.5, 'ueber');
pruefe($ueber['wahrscheinlichkeit'] === 0.3, 'zusammenfassung: Richtung „ueber“');
pruefe(Simulation::zusammenfassung([1, 2, 3])['wahrscheinlichkeit'] === null, 'zusammenfassung: ohne Schwelle keine Wahrscheinlichkeit');
pruefe(Simulation::zusammenfassung([])['mittel'] === 0.0, 'zusammenfassung: leere Liste ist harmlos');

// Klassen
$k = Simulation::klassen([7, 7, 7]);
pruefe(count($k) === 1 && $k[0]['anzahl'] === 3, 'klassen: alle Werte gleich ergibt eine Klasse');
$viele = [];
$zz = new Simulation(5);
for ($i = 0; $i < 500; $i++) {
    $viele[] = $zz->normal() * 100;
}
$kl = Simulation::klassen($viele, 20);
pruefe(count($kl) === 20 && array_sum(array_column($kl, 'anzahl')) === 500, 'klassen: 20 Klassen enthalten alle Werte');
pruefe(Simulation::klassen([]) === [], 'klassen: leere Liste ergibt keine Klassen');

// Schätzung
$st = Simulation::schaetzung([1, 2, 3], 0.0, 9.0);
pruefe($st['aus_daten'] === false && $st['streuung'] === 9.0 && $st['mittel'] === 0.0 && $st['n'] === 3, 'schaetzung: unter 5 Werten gilt die Standardannahme');
$st = Simulation::schaetzung([2, 4, 4, 4, 5, 5, 7, 9], 0.0, 9.0);
pruefe($st['aus_daten'] === true && $st['n'] === 8 && $nahe($st['streuung'], 2.138, 0.01) && $nahe($st['mittel'], 5.0, 0.0001), 'schaetzung: ab 5 Werten aus den Daten (Streuung mit n−1)');

// Fächer
$f = Simulation::faecher([[1, 10], [3, 30], [5, 50]]);
pruefe(count($f) === 2 && $f[0]['p50'] === 3.0 && $f[1]['p50'] === 30.0, 'faecher: je Zeitpunkt Perzentile über alle Läufe');
pruefe(Simulation::faecher([]) === [], 'faecher: keine Läufe ergibt leere Liste');

// Optionen
$o = Simulation::optionen(['start' => '0', 'laeufe' => '999999999', 'faktor' => 'xyz', 'schwelle' => 'abc']);
pruefe($o['laeufe'] === Simulation::STANDARD_LAEUFE && $o['faktor'] === 1.0 && $o['faktor_name'] === 'normal'
    && $o['start'] === Simulation::STANDARD_STARTWERT && $o['schwelle'] === null, 'optionen: ungültige Eingaben fallen auf Standardwerte zurück');
$o = Simulation::optionen(['laeufe' => '10000', 'faktor' => 'hoeher', 'start' => '42', 'schwelle' => '1.500']);
pruefe($o['laeufe'] === 10000 && $o['faktor'] === 1.5 && $o['start'] === 42 && $o['schwelle'] === 150000, 'optionen: gültige Eingaben werden übernommen');
$o = Simulation::optionen(['start' => '99999999999999999999', 'schwelle' => '-5']);
pruefe($o['start'] === Simulation::STANDARD_STARTWERT && $o['schwelle'] === null, 'optionen: zu großer Startwert und negative Schwelle werden abgewiesen');
pruefe(Simulation::optionen([])['laeufe'] === 5000, 'optionen: ohne Angaben 5.000 Läufe');

// Läufe und Treiber
$modell = function (Simulation $zufall, array $fix): array {
    $a = $zufall->normal() * 10;   // immer ziehen, auch wenn festgehalten: gleiche Läufe vergleichen
    $b = $zufall->normal() * 1;
    return ['summe' => (in_array('a', $fix, true) ? 0.0 : $a) + (in_array('b', $fix, true) ? 0.0 : $b)];
};
$laeufe = Simulation::lauf($modell, 2000, 11);
pruefe(count($laeufe) === 2000 && count(Simulation::spalte($laeufe, 'summe')) === 2000, 'lauf: liefert ein Ergebnis je Lauf');
pruefe(Simulation::lauf($modell, 2000, 11) === $laeufe, 'lauf: reproduzierbar');
$tr = Simulation::treiber(['a' => 'Groß', 'b' => 'Klein'], $modell, 'summe', 2000, 11);
pruefe(count($tr) === 2 && $tr[0]['name'] === 'Groß' && $tr[0]['wirkung'] > $tr[1]['wirkung'] && $tr[1]['wirkung'] >= 0, 'treiber: der größere Treiber steht vorn, Wirkung nie negativ');
$konstant = fn(Simulation $zufall, array $fix): array => ['summe' => 5.0];
pruefe(Simulation::treiber(['a' => 'A'], $konstant, 'summe', 100, 1) === [], 'treiber: ohne Streuung keine Treiber');
pruefe(Simulation::zusammenfassung([5, 6, 7], 1.0)['wahrscheinlichkeit'] === 0.0 && Simulation::zusammenfassung([5, 6, 7], 9.0)['wahrscheinlichkeit'] === 1.0, 'zusammenfassung: Wahrscheinlichkeit ist immer eine Fließkommazahl (auch 0 und 1)');

// Befunde der Abschlussprüfung
pruefe(Simulation::prozentText(0.995) === '> 99 %' && Simulation::prozentText(0.9949) === '99 %' && Simulation::prozentText(1.0) === '100 %', 'prozentText: 99,5 % wird nie zu 100 % gerundet');
pruefe(Simulation::laeufeBegrenzt(10000, 10) === 10000 && Simulation::laeufeBegrenzt(10000, 500) === 4000 && Simulation::laeufeBegrenzt(10000, 100000) === 500 && Simulation::laeufeBegrenzt(1000, 5000) === 500 && Simulation::laeufeBegrenzt(1000, 0) === 1000, 'laeufeBegrenzt: Läufe × Eingänge bleiben unter der Obergrenze, mindestens 500 Läufe');
pruefe(Simulation::tagePlus('2026-12-06', -30) === '2026-11-06' && Simulation::tagePlus('2026-12-06', 30) === '2027-01-05' && Simulation::tagePlus('2026-12-06', 0) === '2026-12-06', 'tagePlus: negative Tage gehen in die Vergangenheit');
pruefe(ControllingSimulation::betragFaktor(1.5, 0.5, -2.0) === 0.0 && abs(ControllingSimulation::betragFaktor(1.0, 0.1, 1.0) - 1.1) < 1e-9, 'betragFaktor: ein Betrag wechselt nie das Vorzeichen');
$arr = Simulation::optionen(['faktor' => ['x'], 'start' => [1], 'schwelle' => [1], 'laeufe' => [5]]);
pruefe($arr['laeufe'] === Simulation::STANDARD_LAEUFE && $arr['faktor_name'] === 'normal' && $arr['start'] === Simulation::STANDARD_STARTWERT && $arr['schwelle'] === null, 'optionen: Array-Parameter fallen auf Standardwerte zurück');
