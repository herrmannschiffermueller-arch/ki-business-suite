<?php
// Kontakte: Rechnungsmail beim Rechnungskontakt und ihre Wirkung auf den Empfänger der Rechnungsmail
$pdo = Db::get();
[$o] = testOrg($pdo, 'rechnungsmail', 'doppik', ['kontenrahmen' => 'skr04']);
$kon = new Kontakte($pdo, $o);
$rech = new Rechnungen($pdo, $o);

$firma = $kon->speichern(null, ['typ' => 'firma', 'firmenname' => 'Muster GmbH', 'email' => 'info@muster.test']);
$max = $kon->speichern(null, ['typ' => 'person', 'anrede' => 'Herr', 'nachname' => 'Chef', 'firma_id' => $firma, 'email' => 'max@muster.test']);
$pos = [['text' => 'Beratung', 'menge' => '1', 'einzelpreis' => '100', 'ust_satz' => 19]];
$an = function (int $kontakt, ?int $chance = null) use ($rech, $pos): array {
    $id = $rech->entwurfSpeichern(null, ['kontakt_id' => $kontakt, 'datum' => date('Y-m-d'), 'chance_id' => $chance], $pos);
    return $rech->mailVorgabe($rech->nachId($id));
};

pruefe($an($firma)['an'] === 'info@muster.test', 'Ohne Rechnungsmail wie bisher: E-Mail der Firma');

$erikaDaten = ['typ' => 'person', 'anrede' => 'Frau', 'vorname' => 'Erika', 'nachname' => 'Zahl', 'firma_id' => $firma, 'email' => 'erika@muster.test', 'kontakt_rolle' => 'rechnungskontakt'];
$erika = $kon->speichern(null, $erikaDaten);
pruefe($an($firma)['an'] === 'info@muster.test', 'Rechnungskontakt ohne Rechnungsmail ändert nichts');
erwarteFehler(fn() => $kon->speichern($erika, $erikaDaten + ['rechnungsmail' => 'keine-adresse']), 'Rechnungsmail', 'Ungültige Rechnungsmail abgelehnt');
$kon->speichern($erika, $erikaDaten + ['rechnungsmail' => 'buchhaltung@muster.test']);
pruefe($kon->nachId($erika)['rechnungsmail'] === 'buchhaltung@muster.test', 'Rechnungsmail gespeichert');
$roh = (string)$pdo->query("SELECT HEX(rechnungsmail) FROM kbs_kontakte WHERE id = $erika")->fetchColumn();
pruefe(str_starts_with((string)hex2bin($roh), 'kbs1:'), 'Rechnungsmail liegt verschlüsselt in der Datenbank');

$m = $an($erika);
pruefe($m['an'] === 'buchhaltung@muster.test', 'Rechnung an die Person selbst: an die Rechnungsmail');
$m = $an($firma);
pruefe($m['an'] === 'buchhaltung@muster.test' && $m['an_name'] === 'Erika Zahl' && str_starts_with($m['text'], 'Sehr geehrte Frau Zahl,'), 'Rechnung an die Firma: Rechnungsmail, Name und Anrede des Rechnungskontakts');
pruefe($an($max)['an'] === 'buchhaltung@muster.test', 'Rechnung an eine andere Person der Firma: Rechnungsmail der Firma');

$chance = (new Crm($pdo, $o))->speichern(null, ['titel' => 'Auftrag', 'kontakt_id' => $firma, 'ansprechpartner_id' => $max]);
pruefe($an($firma, $chance)['an'] === 'buchhaltung@muster.test', 'Aus einer Verkaufschance: Rechnungsmail vor dem Ansprechpartner');

$firmaDaten = ['typ' => 'firma', 'firmenname' => 'Muster GmbH', 'email' => 'info@muster.test', 'kontakt_rolle' => 'rechnungskontakt', 'rechnungsmail' => 'rechnung@muster.test'];
$kon->speichern($firma, $firmaDaten);
pruefe($an($firma)['an'] === 'rechnung@muster.test' && $an($max)['an'] === 'rechnung@muster.test', 'Die Rechnungsmail der Firma geht vor der einer Person der Firma');
pruefe($an($erika)['an'] === 'buchhaltung@muster.test', 'Die eigene Rechnungsmail des Empfängers geht vor der Firma');

$g = $rech->mailVorgabe(['art' => 'gutschrift', 'bezug_id' => null] + $rech->nachId($rech->entwurfSpeichern(null, ['kontakt_id' => $firma, 'datum' => date('Y-m-d')], $pos)));
pruefe($g['an'] === 'rechnung@muster.test', 'Gutschriften gehen an dieselbe Adresse');

$kon->speichern($firma, ['rechnungsmail' => ''] + $firmaDaten);
pruefe($kon->nachId($firma)['rechnungsmail'] === '' && $an($firma)['an'] === 'buchhaltung@muster.test', 'Leere Rechnungsmail der Firma: es gilt wieder die des Rechnungskontakts');

$solo = $kon->speichern(null, ['typ' => 'person', 'nachname' => 'Solo', 'email' => 'solo@solo.test']);
pruefe($an($solo)['an'] === 'solo@solo.test', 'Ohne Firma keine fremde Rechnungsmail');

[$o2] = testOrg($pdo, 'rechnungsmail-2');
pruefe((new Kontakte($pdo, $o2))->nachId($erika) === null, 'Fremde Organisation sieht den Rechnungskontakt nicht');

$zeilen = KontakteImport::deuten(['nr' => 1, 'nachname' => 'Import', 'rolle' => 'Rechnungskontakt', 'rechnungsmail' => 'r@import.test'], 'person');
pruefe(($zeilen['rechnungsmail'] ?? '') === 'r@import.test', 'CSV-Import übernimmt die Rechnungsmail');
