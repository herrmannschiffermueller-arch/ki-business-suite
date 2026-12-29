<?php
// E-Rechnung: Versand, Herunterladen, Nachtragen bei alten Rechnungen
$pdo = Db::get();
[$o, $admin] = testOrg($pdo, 'evs');
$pdo->exec("UPDATE kbs_organisationen SET telefon = '09861 1', iban = 'DE89370400440532013000', ust_id = 'DE123456789' WHERE id = $o");
$kon = new Kontakte($pdo, $o);
$daten = ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Platz 2', 'plz' => '10115', 'ort' => 'Berlin', 'email' => 'k@kunde.test', 'erechnung' => '1'];
$kunde = $kon->speichern(null, $daten);
$rech = new Rechnungen($pdo, $o);
$e = new ERechnung($pdo, $o);
$pos = [['text' => 'Beratung', 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '100', 'ust_satz' => 19]];
$gestellt = function (int $kontakt, array $extra = [], ?array $positionen = null) use ($rech, $pos): int {
    $id = $rech->entwurfSpeichern(null, $extra + ['kontakt_id' => $kontakt, 'datum' => date('Y-m-d')], $positionen ?? $pos);
    $rech->stellen($id);
    return $id;
};
$mails = [];
MarketingMail::$abfangen = function (array $m) use (&$mails): void {
    $mails[] = $m;
};
$senden = function (int $id, ?bool $xml = null) use ($rech, $admin, &$mails): array {
    $mails = [];
    $rech->perMailSenden($id, 'k@kunde.test', 'Rechnung', 'Anbei.', $admin, 'Admin', null, $xml);
    return array_column($mails[0]['anhaenge'], 'name');
};
$r = fn(int $id): array => $rech->nachId($id);

$id = $gestellt($kunde);
$nr = $r($id)['nummer'];
pruefe($senden($id, false) === [Rechnungen::dateiname($r($id))], 'Abgewählt: nur das PDF, auch wenn der Kontakt E-Rechnungen erhält');
pruefe($r($id)['e_geladen_am'] === null, 'Ohne XML gilt die E-Rechnung nicht als herausgegeben');
pruefe($senden($id) === [Rechnungen::dateiname($r($id)), Rechnungen::dateiname($r($id), 'xml')], 'Ohne Angabe zählt der Kontakt: XML direkt hinter dem PDF');
pruefe($mails[0]['anhaenge'][1]['mime'] === 'application/xml' && $mails[0]['anhaenge'][1]['inhalt'] === $e->xml($id), 'Anhang ist die gespeicherte Datei');
pruefe($r($id)['e_geladen_am'] !== null, 'Mit XML versendet: als herausgegeben vermerkt');

$ohne = $kon->speichern(null, ['firmenname' => 'Ohne AG', 'erechnung' => '0'] + $daten);
$id2 = $gestellt($ohne);
pruefe($senden($id2) === [Rechnungen::dateiname($r($id2))] && $r($id2)['e_xml'] === null, 'Kontakt ohne Häkchen: kein XML');
pruefe($senden($id2, true) === [Rechnungen::dateiname($r($id2)), Rechnungen::dateiname($r($id2), 'xml')], 'Angekreuzt: XML auch ohne Häkchen am Kontakt');

// Fehlende Angaben: nichts wird gesendet
$luecke = $kon->speichern(null, ['firmenname' => 'Lücke AG', 'erechnung' => '0', 'strasse' => ''] + $daten);
$id3 = $gestellt($luecke);
erwarteFehler(fn() => $senden($id3, true), 'Straße', 'Fehlende Angabe verhindert den Versand');
pruefe($mails === [] && $r($id3)['versendet_am'] === null, 'Nichts gesendet, nicht als versendet vermerkt');

// Gestellt mit Stand, 0 % ohne Grund und unlesbarer Zeitraum: nachfragen
$id4 = $gestellt($ohne, ['leistungsdatum' => 'KW 12'], [['text' => 'Kurs', 'menge' => '1', 'einzelpreis' => '50', 'ust_satz' => 0]]);
erwarteFehler(fn() => $e->xml($id4), 'Grund für 0 %', '0 % ohne Grund: Fehler');
pruefe($e->offen($r($id4)) === ['brauchtGrund' => true, 'brauchtZeitraum' => true], 'Ansicht fragt Grund und Zeitraum ab');
erwarteFehler(fn() => $e->bestaetigen($id4, 'par4', '', '2026-03-16', '2026-03-20'), 'Nummer zu § 4', 'Unvollständige Bestätigung scheitert');
pruefe($r($id4)['ust0_grund'] === '' && $r($id4)['leistung_von'] === null, 'Gescheiterte Bestätigung hält keinen Grund fest');
$e->bestaetigen($id4, 'par4', '22', '2026-03-16', '2026-03-20');
$x = $e->xml($id4);
pruefe(str_contains($x, 'Nr. 22 UStG') && str_contains($x, '20260316') && $r($id4)['ust0_grund'] === 'par4', 'Nach der Bestätigung liegt das XML vor');
$e->bestaetigen($id4, 'ausfuhr');
pruefe($r($id4)['ust0_grund'] === 'par4' && $e->xml($id4) === $x, 'Danach ändert sich nichts mehr');

// Vor dem Umstieg gestellt (ohne Stand)
$alt = $gestellt($kunde);
$pdo->exec("UPDATE kbs_rechnungen SET e_stand = NULL, e_xml = NULL WHERE id = $alt");
$v = $e->vorschau($alt);
pruefe($v !== null && $v['stand']['kaeufer']['ort'] === 'Berlin' && $v['brauchtGrund'] === false && $v['brauchtZeitraum'] === false, 'Vorschau der übernommenen Daten');
erwarteFehler(fn() => $senden($alt), 'bestätigen', 'Alte Rechnung wird nicht stillschweigend nur als PDF gesendet');
pruefe($r($alt)['versendet_am'] === null && $senden($alt, false) === [Rechnungen::dateiname($r($alt))], 'Abgewählt geht das PDF');
$kon->speichern($kunde, ['ort' => 'Hamburg'] + $daten);
pruefe($e->vorschau($alt) === null, 'Abweichende Anschrift: keine E-Rechnung');
erwarteFehler(fn() => $e->bestaetigen($alt), 'Anschrift', 'Dann auch keine Bestätigung');
$kon->speichern($kunde, $daten);
$e->bestaetigen($alt);
pruefe(str_contains($e->xml($alt), 'Platz 2') && $e->vorschau($alt) === null, 'Nach der Bestätigung liefert xml()');

$alt0 = $gestellt($ohne, [], [['text' => 'Kurs', 'menge' => '1', 'einzelpreis' => '50', 'ust_satz' => 0]]);
$pdo->exec("UPDATE kbs_rechnungen SET e_stand = NULL, ust0_grund = '' WHERE id = $alt0");
pruefe($e->vorschau($alt0)['brauchtGrund'] === true, 'Alte 0-%-Rechnung braucht einen Grund');
erwarteFehler(fn() => $e->bestaetigen($alt0), 'Grund für 0 %', 'Ohne Grund keine E-Rechnung');
$e->bestaetigen($alt0, 'ausfuhr');
pruefe(str_contains($e->xml($alt0), 'Ausfuhrlieferung'), 'Mit Grund erzeugt');

$entwurf = $rech->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => date('Y-m-d')], $pos);
erwarteFehler(fn() => $e->bestaetigen($entwurf), 'gestellten', 'Entwürfe werden nicht bestätigt');
MarketingMail::$abfangen = null;
