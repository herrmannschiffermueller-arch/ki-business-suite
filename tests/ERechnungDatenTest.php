<?php
// E-Rechnung: festgehaltener Stammdatenstand und Pflichtangaben
$org = ['name' => 'Muster GmbH', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'land' => 'Deutschland', 'ust_id' => 'DE123456789', 'steuernummer' => '',
    'geschaeftsfuehrung' => '', 'telefon' => '09861 1', 'email' => 'info@muster.test', 'iban' => 'DE89370400440532013000', 'bic' => '', 'handelsregister' => '',
    'bank' => 'Testbank', 'website' => 'https://muster.test', 'kleinunternehmer' => 0];
$firma = ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Platz 2', 'plz' => '10115', 'ort' => 'Berlin', 'land' => 'Deutschland – Berlin', 'ust_id' => 'DE987654321', 'erechnung' => 1, 'leitweg_id' => ''];
$person = ['typ' => 'person', 'firma_id' => 5, 'anrede' => 'Frau', 'vorname' => 'Eva', 'nachname' => 'Klein', 'firmenname' => '', 'strasse' => '', 'plz' => '', 'ort' => '', 'land' => '', 'ust_id' => '', 'erechnung' => 0, 'leitweg_id' => ''];
$solo = ['firma_id' => null] + $person;

pruefe(ERechnungDaten::erhaelt($person, $firma), 'Person mit Firma erbt die Einstellung');
pruefe(!ERechnungDaten::erhaelt($solo, null) && ERechnungDaten::erhaelt(['erechnung' => 1] + $solo, null), 'Person ohne Firma entscheidet selbst');
pruefe(ERechnungDaten::erhaelt(['leitweg_id' => '991-1'] + $solo, null), 'Leitweg-ID schaltet ein');
pruefe(!ERechnungDaten::erhaelt(null, null), 'Ohne Kontakt keine E-Rechnung');

$s = ERechnungDaten::stand($org, $person, $firma, 'eva@kunde.test');
pruefe($s['kaeufer'] === ['name' => 'Kunde AG', 'zusatz' => 'Frau Eva Klein', 'strasse' => 'Platz 2', 'plz' => '10115', 'ort' => 'Berlin', 'land' => 'DE', 'ust_id' => 'DE987654321', 'email' => 'eva@kunde.test'], 'Käufer aus Firma und Person');
pruefe($s['verkaeufer']['kontakt'] === 'Muster GmbH' && $s['verkaeufer']['bank'] === 'Testbank' && $s['verkaeufer']['website'] === 'https://muster.test', 'Verkäufer samt Fußzeilenangaben, Ansprechpartner ersatzweise der Name');
pruefe(ERechnungDaten::stand(['geschaeftsfuehrung' => 'Max Muster'] + $org, $firma, null, '')['verkaeufer']['kontakt'] === 'Max Muster', 'Ansprechpartner: Geschäftsführung');

$beleg = fn(array $st, array $x = []) => $st + $x + ['positionen' => [['ust_satz' => 19]], 'ust0' => ['grund' => '', 'paragraf' => ''], 'leistungsdatum' => '', 'leistung_von' => null];
pruefe(ERechnungDaten::fehlt($beleg($s)) === [], 'Vollständig');
$faelle = [['verkaeufer', 'telefon', 'Telefon'], ['verkaeufer', 'email', 'E-Mail'], ['verkaeufer', 'iban', 'IBAN'], ['kaeufer', 'strasse', 'Straße des Empfängers'],
    ['kaeufer', 'plz', 'PLZ des Empfängers'], ['kaeufer', 'ort', 'Ort des Empfängers'], ['kaeufer', 'email', 'E-Mail-Adresse des Empfängers'], ['kaeufer', 'land', 'Land des Empfängers']];
foreach ($faelle as [$wer, $feld, $text]) {
    $kaputt = $s;
    $kaputt[$wer][$feld] = '';
    $f = ERechnungDaten::fehlt($beleg($kaputt));
    pruefe(count($f) === 1 && str_starts_with($f[0], $text) && str_ends_with($f[0], ')'), "Fehlt: $text");
}
pruefe(ERechnungDaten::stand($org, ['land' => 'Atlantis'] + $firma, null, 'a@b.test')['kaeufer']['land'] === '', 'Unbekanntes Land bleibt leer');
$null = ['positionen' => [['ust_satz' => 0]]];
pruefe(str_starts_with(ERechnungDaten::fehlt($beleg($s, $null))[0] ?? '', 'Grund für 0 %'), '0 % braucht einen Grund');
pruefe(ERechnungDaten::fehlt($beleg(['kleinunternehmer' => true] + $s, $null)) === [], 'Kleinunternehmer braucht keinen Grund');
pruefe(str_starts_with(ERechnungDaten::fehlt($beleg($s, $null + ['ust0' => ['grund' => 'par4', 'paragraf' => '']]))[0] ?? '', 'Nummer zu § 4'), 'par4 braucht die Nummer');
$ohne = $s;
$ohne['kaeufer']['ust_id'] = '';
foreach (['reverse', 'ig'] as $g) {
    pruefe(str_starts_with(ERechnungDaten::fehlt($beleg($ohne, $null + ['ust0' => ['grund' => $g, 'paragraf' => '']]))[0] ?? '', 'USt-IdNr. des Empfängers'), "$g braucht die USt-IdNr. des Empfängers");
}
pruefe(str_starts_with(ERechnungDaten::fehlt($beleg($s, $null + ['ust0' => ['grund' => 'nicht_steuerbar', 'paragraf' => '']]))[0] ?? '', 'Steuernummer'), 'Nicht steuerbar braucht die Steuernummer');
pruefe(str_starts_with(ERechnungDaten::fehlt($beleg($s, ['leistungsdatum' => 'KW 12']))[0] ?? '', 'Leistungszeitraum'), 'Unlesbarer Zeitraum wird gemeldet');

$alt = $s;
$alt['verkaeufer']['telefon'] = '';
$neu = ERechnungDaten::stand(['iban' => 'DE02120300000000202051', 'telefon' => '030 2'] + $org, $person, $firma, 'neu@kunde.test');
$e = ERechnungDaten::ergaenzen($alt, $neu);
pruefe($e['verkaeufer']['telefon'] === '030 2' && $e['verkaeufer']['iban'] === 'DE89370400440532013000' && $e['kaeufer']['email'] === 'eva@kunde.test' && $e['kleinunternehmer'] === false, 'Nur leere Felder werden ergänzt');
