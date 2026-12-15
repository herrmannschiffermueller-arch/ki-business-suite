<?php
// CRM: Lokation einer Verkaufschance (Online, Inhouse, Hotel, Konferenzzentrum, Messe oder keine Angabe)
$pdo = Db::get();
[$org] = testOrg($pdo, 'crm-lokation', 'euer');
$crm = new Crm($pdo, $org);
$firma = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Lokation AG']);
$basis = ['titel' => 'Seminar', 'kontakt_id' => $firma, 'phase' => 'neu', 'wert' => '100'];
$id = $crm->speichern(null, $basis + ['lokation' => 'konferenzzentrum']);
pruefe($crm->nachId($id)['lokation'] === 'konferenzzentrum', 'Lokation wird gespeichert');
$crm->speichern($id, $basis + ['lokation' => 'messe']);
pruefe($crm->nachId($id)['lokation'] === 'messe', 'Lokation lässt sich ändern');
$crm->speichern($id, $basis);
pruefe($crm->nachId($id)['lokation'] === '', 'Ohne Angabe bleibt die Lokation leer');
foreach (['online', 'inhouse', 'hotel', 'konferenzzentrum', 'messe'] as $l) {
    pruefe(isset(Crm::LOKATIONEN[$l]), 'Lokation ' . $l . ' wählbar');
}
erwarteFehler(fn() => $crm->speichern($id, $basis + ['lokation' => 'mond']), 'Unbekannte Lokation', 'Unbekannte Lokation abgelehnt');
// Export
$csv = Crm::csv($crm->liste());
pruefe(str_contains($csv, 'Lokation') && str_contains($csv, ';Konferenzzentrum;') === false, 'CSV hat die Spalte Lokation');
$crm->speichern($id, $basis + ['lokation' => 'konferenzzentrum']);
$csv = Crm::csv($crm->liste());
pruefe(str_contains($csv, ';Konferenzzentrum;'), 'CSV nennt die Lokation');
if (method_exists('Crm', 'pdf')) {
    pruefe(str_starts_with(Crm::pdf($crm->liste(), 'Test GmbH'), '%PDF'), 'PDF mit Lokation wird erzeugt');
}
