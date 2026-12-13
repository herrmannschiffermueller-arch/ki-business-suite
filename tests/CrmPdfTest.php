<?php
// CRM: PDF-Export der Verkaufschancen (A4 quer, nach Startdatum, mit Summen; lange Listen über mehrere Seiten)
$pdo = Db::get();
[$org] = testOrg($pdo, 'crm-pdf', 'euer');
$crm = new Crm($pdo, $org);
$firma = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Prüf & Söhne AG']);
$neu = fn(string $titel, string $start) => $crm->speichern(null, ['titel' => $titel, 'kontakt_id' => $firma, 'phase' => 'bestaetigt', 'wert' => '1.000',
    'wahrscheinlichkeit' => '80', 'projektstart_am' => $start, 'erwartet_am' => $start, 'naechster_schritt' => 'Unterlagen erstellen und Reise buchen', 'naechster_schritt_am' => '2026-12-14']);
$neu('Seminar Spätling', '2027-03-19');
$neu('Seminar Frühling', '2027-01-13');
$w = fn(string $t) => iconv('UTF-8', 'Windows-1252', $t);
$pdf = Crm::pdf($crm->liste(), 'Testorganisation');
pruefe(str_starts_with($pdf, '%PDF-') && str_contains($pdf, '/MediaBox [0 0 842 595]'), 'PDF im Querformat');
pruefe(str_contains($pdf, $w('Prüf & Söhne AG')) && str_contains($pdf, 'Testorganisation') && str_contains($pdf, '13.01.2027') && str_contains($pdf, '14.12.2026'), 'Kontakt, Start und nächster Schritt stehen drin');
pruefe(strpos($pdf, $w('Seminar Frühling')) < strpos($pdf, $w('Seminar Spätling')), 'Reihenfolge nach Startdatum');
pruefe(str_contains($pdf, '2 Verkaufschancen') && str_contains($pdf, '2.000,00') && str_contains($pdf, '1.600,00'), 'Anzahl, Wert und gewichteter Wert');
pruefe(str_contains(Crm::pdf($crm->liste('Frühling'), 'T', 'Frühling'), $w('Suche: Frühling')), 'Suchbegriff wird genannt');
pruefe(str_contains(Crm::pdf([], 'T'), 'Keine Verkaufschancen.'), 'Leere Liste');
for ($i = 0; $i < 40; $i++) {
    $neu("Reihe $i", '2027-05-01');
}
$lang = Crm::pdf($crm->liste(), 'T');
pruefe(preg_match('#/Count ([0-9]+)#', $lang, $m) === 1 && (int)$m[1] >= 2 && substr_count($lang, '(Titel)') === (int)$m[1], 'Mehrere Seiten, Tabellenkopf auf jeder');
$o = (new Organisationen($pdo))->nachId($org);
pruefe(Crm::exportName($o, 'pdf', '2026-12-04') === 'verkaufschancen-' . $o['kennung'] . '-2026-12-04.pdf' && preg_match('/^verkaufschancen-KBS-\d{6}-/', Crm::exportName($o, 'csv')) === 1, 'Dateiname enthält die Organisations-ID');
