<?php
// App „Personal“: PDF-Export der Mitarbeiter (A4 quer, ohne Gehalt und IBAN) und Dateinamen mit Organisations-ID
$pdo = Db::get();
[$org] = testOrg($pdo, 'pers-pdf', 'euer');
$p = new Personal($pdo, $org);
$neu = fn(string $vor, string $nach, array $mehr = []) => $p->mitarbeiterSpeichern(null, $mehr + ['vorname' => $vor, 'nachname' => $nach, 'email' => '', 'eintritt' => '2026-04-01',
    'urlaubstage' => '30', 'wochenstunden' => '40', 'arbeitstage' => ['1', '2', '3', '4', '5'], 'gehalt' => '3.500,00', 'iban' => 'DE89 3704 0044 0532 0130 00',
    'geburtsdatum' => '', 'probezeit_bis' => '']);
$neu('Mia', 'Müller', ['position' => 'Buchhaltung', 'abteilung' => 'Verwaltung', 'email' => 'mia.mueller@beispiel-organisation.test']);
$neu('Zoe', 'Zander');
$w = fn(string $t) => iconv('UTF-8', 'Windows-1252', $t);
$pdf = Personal::pdf($p->mitarbeiterListe(), 'Testorganisation');
pruefe(str_starts_with($pdf, '%PDF-') && str_contains($pdf, '/MediaBox [0 0 842 595]'), 'PDF im Querformat');
pruefe(str_contains($pdf, 'Testorganisation') && str_contains($pdf, $w('Müller')) && str_contains($pdf, 'Buchhaltung') && str_contains($pdf, '01.04.2026') && str_contains($pdf, '2 Mitarbeiter'), 'Organisation, Namen, Position, Eintritt und Anzahl stehen drin');
pruefe(!str_contains($pdf, '3.500') && !str_contains($pdf, 'DE89'), 'Ohne Gehalt und IBAN');
pruefe(strpos($pdf, $w('Müller')) < strpos($pdf, 'Zander'), 'Reihenfolge wie in der Liste');
pruefe(str_contains(Personal::pdf($p->mitarbeiterListe(), 'T', 'Aktive · Abteilung Verwaltung'), $w('Aktive · Abteilung Verwaltung')), 'Auswahl wird genannt');
pruefe(str_contains(Personal::pdf([], 'T'), 'Keine Mitarbeiter.'), 'Leere Liste');
for ($i = 0; $i < 45; $i++) {
    $neu('Reihe', "Nummer $i");
}
$lang = Personal::pdf($p->mitarbeiterListe(), 'T');
pruefe(preg_match('#/Count ([0-9]+)#', $lang, $m) === 1 && (int)$m[1] >= 2 && substr_count($lang, '(Eintritt)') === (int)$m[1], 'Mehrere Seiten, Tabellenkopf auf jeder');
$o = (new Organisationen($pdo))->nachId($org);
pruefe(Personal::exportName($o, 'pdf', '2026-12-04') === 'mitarbeiter-' . $o['kennung'] . '-2026-12-04.pdf' && preg_match('/^mitarbeiter-KBS-\d{6}-.*\.csv$/', Personal::exportName($o, 'csv')) === 1, 'Dateiname enthält die Organisations-ID');
