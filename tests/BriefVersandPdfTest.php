<?php
// Versandfassung des Geschäftsbriefs für die Briefdienste: eingebettete Schrift, Sperrzonen
$pdo = Db::get();
[$org] = testOrg($pdo, 'brief-druck');
$o = (new Organisationen($pdo))->nachId($org);
$mm = 2.834645;
$brief = ['datum' => date('Y-m-d'), 'empfaenger' => "Eins\nZwei\nDrei\nVier\nFünf\nSechs", 'betreff' => 'Prüfung', 'anrede' => 'Hallo,',
    'text' => 'Text mit Umlauten äöüß und €.', 'gruss' => '', 'benutzer_id' => null];

$normal = BriefPdf::erzeugen($pdo, $o, $brief, 0);
$versand = BriefPdf::erzeugen($pdo, $o, $brief, 0, true);
pruefe(str_contains($normal, '/Subtype /Type1 /BaseFont /Helvetica ') && !str_contains($normal, '/FontFile2'), 'Selbstdruck bleibt bei der Kernschrift ohne Einbettung');
pruefe(str_contains($versand, '/FontFile2') && str_contains($versand, '/BaseFont /LiberationSans-Regular') && !str_contains($versand, '/Type1'), 'Versandfassung bettet alle benutzten Schriften ein');
pruefe(!str_contains($versand, 'LiberationSans-Italic'), 'Nicht benutzte Schnitte bleiben draußen');

$f = TrueType::lesen(KBS_WURZEL . '/assets/fonts/pdf/LiberationSans-Regular.ttf');
$breite = fn(string $z): int => $f['breiten'][ord(iconv('UTF-8', 'Windows-1252', $z)) - 32];
$mass = new MinimalPdf();
foreach (['A', 'a', 'i', 'W', 'm', '1', ' ', 'Ä', 'ö', 'ß', '€', '„', '–'] as $z) {
    pruefe($breite($z) === (int)round($mass->breite($z, 1000)), 'Zeichenbreite wie Helvetica: „' . $z . '“');
}

$y = fn(float $vonOben): string => number_format(842 - $vonOben * $mm, 2, '.', '');
pruefe(str_contains($versand, ' ' . $y(63.5) . ' Tm (Eins)') && str_contains($versand, ' ' . $y(63.5 + 4.23 * 5) . ' Tm (Sechs)'), 'Anschrift sitzt im Fenster, auch mit sechs Zeilen');
pruefe(!str_contains($versand, ' ' . $y(60) . ' Tm') && str_contains($normal, ' ' . $y(60) . ' Tm'), 'Absenderzeile nur im Selbstdruck');
$marke = number_format(3 * $mm, 2, '.', '') . ' ';
pruefe(str_contains($normal, $marke) && !str_contains($versand, $marke), 'Faltmarken nur im Selbstdruck');
pruefe(!str_contains($versand, ' 595.000 36.000 re'), 'Versandfassung ohne Kopfband am Blattrand');
