<?php
// SVG-Diagramme der Simulation: Histogramm, Fächer, Tornado (ohne Datenbank)
$euro = fn(float $w): string => Geld::format((int)round($w), true);
$werte = [];
$z = new Simulation(3);
for ($i = 0; $i < 400; $i++) {
    $werte[] = 1000000 + $z->normal() * 200000;
}
$klassen = Simulation::klassen($werte, 20);
$marken = [['wert' => 800000.0, 'name' => 'P10'], ['wert' => 1000000.0, 'name' => 'P50'], ['wert' => 1200000.0, 'name' => 'P90'], ['wert' => 1500000.0, 'name' => 'Ziel', 'warnung' => true]];

$h = Diagramm::histogramm($klassen, $marken, 'Jahresumsatz', $euro);
pruefe(str_contains($h, '<svg') && str_contains($h, 'aria-label="Jahresumsatz"') && str_contains($h, 'role="img"'), 'histogramm: SVG mit Titel und Rolle');
pruefe(str_contains($h, 'P50') && str_contains($h, 'Ziel') && str_contains($h, Diagramm::FARBE_WARNUNG), 'histogramm: Marken stehen im Diagramm, die Schwelle in Warnfarbe');
pruefe(str_contains($h, '<title>') && str_contains($h, 'Als Tabelle zeigen'), 'histogramm: Hover-Hinweise und Tabellenansicht');
$einzel = Diagramm::histogramm(Simulation::klassen([5000, 5000, 5000]), [], 'Einzeln', $euro);
pruefe(str_contains($einzel, '<svg'), 'histogramm: eine einzige Klasse ohne Marken wirft nicht');
pruefe(Diagramm::histogramm([], [], 'Leer', $euro) === '', 'histogramm: ohne Klassen nichts');
$weit = Diagramm::histogramm($klassen, [['wert' => 99999999.0, 'name' => 'Weit weg']], 'Weit', $euro);
pruefe(str_contains($weit, 'Weit weg') && !str_contains($weit, 'NAN') && !str_contains($weit, 'INF'), 'histogramm: Marke weit außerhalb der Verteilung bleibt sichtbar und rechnet sauber');
pruefe(str_contains($weit, 'Weit weg →'), 'histogramm: Marke weit außerhalb steht am Rand mit Pfeil, die Achse wird nicht auseinandergezogen');
[$bv, $bb] = Diagramm::histogrammBereich($klassen, [['wert' => 99999999.0, 'name' => 'x'], ['wert' => -99999999.0, 'name' => 'y']]);
pruefe($bv === $klassen[0]['von'] && $bb === $klassen[count($klassen) - 1]['bis'], 'histogrammBereich: weit entfernte Marken verändern den Bereich nicht');
[$bv, $bb] = Diagramm::histogrammBereich($klassen, [['wert' => 1500000.0, 'name' => 'nah']]);
pruefe($bb >= 1500000.0, 'histogrammBereich: nahe Marken liegen im Bereich');

$zeit = [];
for ($t = 0; $t < 13; $t++) {
    $zeit[] = ['p10' => 100000 + $t * 1000 - 50000, 'p25' => 100000 + $t * 1000 - 20000, 'p50' => 100000 + $t * 1000, 'p75' => 100000 + $t * 1000 + 20000, 'p90' => 100000 + $t * 1000 + 50000];
}
$achse = array_map(fn($t) => 'W' . ($t + 1), range(0, 12));
$f = Diagramm::faecher($zeit, $achse, 90000, 'Kontostand', 'Mindestbestand');
pruefe(str_contains($f, '<svg') && str_contains($f, 'aria-label="Kontostand"') && str_contains($f, '<polygon') && str_contains($f, '<polyline'), 'faecher: Bänder und Mittellinie');
pruefe(str_contains($f, Diagramm::FARBE_WARNUNG) && str_contains($f, 'Mindestbestand') && str_contains($f, 'Als Tabelle zeigen'), 'faecher: Schwelle als Linie, Tabellenansicht');
pruefe(str_contains(Diagramm::faecher($zeit, $achse, null, 'Ohne Linie'), '<svg') && !str_contains(Diagramm::faecher($zeit, $achse, null, 'Ohne Linie'), Diagramm::FARBE_WARNUNG), 'faecher: ohne Schwelle keine Warnlinie');
pruefe(Diagramm::faecher([], [], null, 'Leer') === '', 'faecher: ohne Daten nichts');
$neg = $zeit;
$neg[3]['p10'] = -250000;
pruefe(!str_contains(Diagramm::faecher($neg, $achse, null, 'Negativ'), 'NAN'), 'faecher: negative Werte rechnen sauber');

$t = Diagramm::tornado([['name' => 'Rechnung <script>alert(1)</script> & Co', 'wirkung' => 500000.0], ['name' => 'Klein', 'wirkung' => 50000.0]], 'Treiber');
pruefe(str_contains($t, '<svg') && str_contains($t, 'aria-label="Treiber"') && str_contains($t, 'Klein'), 'tornado: SVG mit Balken');
pruefe(!str_contains($t, '<script>') && str_contains($t, '&lt;script&gt;'), 'tornado: Namen werden maskiert');
pruefe(str_contains($t, 'Als Tabelle zeigen'), 'tornado: Tabellenansicht');
pruefe(Diagramm::tornado([], 'Leer') === '', 'tornado: ohne Treiber nichts');
