<?php
// E-Rechnung: beim Stellen festhalten und erzeugen
$pdo = Db::get();
[$o] = testOrg($pdo, 'est', 'doppik');
$pdo->exec("UPDATE kbs_organisationen SET telefon = '09861 1', iban = 'DE89370400440532013000', ust_id = 'DE123456789', bank = 'Testbank' WHERE id = $o");
$kon = new Kontakte($pdo, $o);
$daten = ['typ' => 'firma', 'firmenname' => 'Stadt X', 'plz' => '10115', 'ort' => 'Berlin', 'email' => 'post@stadt.test', 'erechnung' => '1'];
$firma = $kon->speichern(null, $daten);
$rech = new Rechnungen($pdo, $o);
$e = new ERechnung($pdo, $o);
$archiv = new Archiv($pdo, $o);
$pos = [['text' => 'Beratung', 'menge' => '2', 'einheit' => 'Std.', 'einzelpreis' => '100', 'ust_satz' => 19]];
$neu = fn(int $kontakt): int => $rech->entwurfSpeichern(null, ['kontakt_id' => $kontakt, 'datum' => date('Y-m-d'), 'leistungsdatum' => 'März 2026'], $pos);
$xmlDateien = fn(int $id): int => count(array_filter($archiv->zuBezug('rechnung', $id), fn($a) => str_ends_with($a['dateiname'], '.xml')));

$id = $neu($firma);
erwarteFehler(fn() => $rech->stellen($id), 'Straße', 'Fehlende Anschrift verhindert das Stellen');
$r = $rech->nachId($id);
pruefe($r['status'] === 'entwurf' && $r['nummer'] === null && $r['e_xml'] === null && $r['e_stand'] === null, 'Nichts gestellt');
pruefe($archiv->zuBezug('rechnung', $id) === [], 'Nichts archiviert');
$daten['strasse'] = 'Platz 2';
$kon->speichern($firma, $daten);
$id = $neu($firma); // Empfängerzeilen der Rechnung mit der nachgetragenen Anschrift
pruefe($rech->stellen($id) === 'RE-00001-' . date('Y'), 'Erste Nummer noch frei');
$r = $rech->nachId($id);
pruefe((string)$r['e_xml'] !== '' && (string)$r['e_stand'] !== '', 'XML und Stammdatenstand gespeichert');
$x = $e->xml($id);
pruefe(str_contains($x, '<ram:ID>RE-00001-' . date('Y') . '</ram:ID>') && str_contains($x, '<ram:GrandTotalAmount>238.00</ram:GrandTotalAmount>'), 'XML mit Nummer und Betrag');
$roh = (string)hex2bin((string)$pdo->query("SELECT HEX(e_xml) FROM kbs_rechnungen WHERE id = $id")->fetchColumn());
pruefe(str_starts_with($roh, 'kbs1:'), 'XML liegt verschlüsselt in der Datenbank');
pruefe($xmlDateien($id) === 1 && count($archiv->zuBezug('rechnung', $id)) === 2, 'PDF und XML im Archiv');
pruefe($e->dateiname($r) === 'RE-00001-Stadt-X-' . date('Y') . '.xml', 'Dateiname');
$kon->speichern($firma, ['ort' => 'Anderswo'] + $daten);
pruefe($e->xml($id) === $x, 'XML bleibt unverändert');
pruefe($xmlDateien($id) === 1, 'Wiederholter Abruf archiviert nicht erneut');
$kon->speichern($firma, $daten);

// PDF bleibt nach Änderungen an Bank und Kleinunternehmer gleich
$pdf = $rech->pdf($id);
$pdo->exec("UPDATE kbs_organisationen SET bank = 'Andere Bank', iban = 'DE02120300000000202051', kleinunternehmer = 1 WHERE id = $o");
pruefe($rech->pdf($id) === $pdf && str_contains($pdf, 'Testbank'), 'PDF bleibt beim festgehaltenen Stand');
$pdo->exec("UPDATE kbs_organisationen SET bank = 'Testbank', iban = 'DE89370400440532013000', kleinunternehmer = 0 WHERE id = $o");

// Kontakt ohne Häkchen: Stand ja, XML erst auf Abruf, auch wenn der Kontakt inzwischen gelöscht ist
$ohne = $kon->speichern(null, ['firmenname' => 'Ohne AG', 'strasse' => 'Gasse 3', 'erechnung' => '0'] + $daten);
$id2 = $neu($ohne);
$rech->stellen($id2);
$r2 = $rech->nachId($id2);
pruefe((string)$r2['e_stand'] !== '' && $r2['e_xml'] === null && $xmlDateien($id2) === 0, 'Ohne Häkchen nur der Stammdatenstand');
$pdo->exec("UPDATE kbs_rechnungen SET kontakt_id = NULL WHERE id = $id2");
$kon->loeschen($ohne);
pruefe(str_contains($e->xml($id2), 'Gasse 3'), 'XML aus dem festgehaltenen Stand trotz gelöschtem Kontakt');
pruefe($e->xml($id2) !== '' && $xmlDateien($id2) === 1, 'Später erzeugtes XML liegt genau einmal im Archiv');

// Gutschrift übernimmt den Stand der Rechnung und erhält ihr XML
$g = $rech->gutschriftAnlegen($id, 5000, 'Nachlass', date('Y-m-d'));
$rech->stellen($g);
$gx = $e->xml($g);
pruefe(str_contains($gx, '<ram:TypeCode>381</ram:TypeCode>') && str_contains($gx, '<ram:GrandTotalAmount>59.50</ram:GrandTotalAmount>')
    && str_contains($gx, 'RE-00001-' . date('Y')), 'Gutschrift als 381 mit positivem Betrag und Bezug');

// Vor dem Umstieg gestellte Rechnung (ohne Stand)
$id3 = $neu($firma);
$rech->stellen($id3);
$pdo->exec("UPDATE kbs_rechnungen SET e_stand = NULL, e_xml = NULL WHERE id = $id3");
erwarteFehler(fn() => $e->xml($id3), 'bestätigen', 'Ohne Stand keine E-Rechnung');
$g3 = $rech->gutschriftAnlegen($id3, 1000, 'Nachlass', date('Y-m-d'));
$rech->stellen($g3);
pruefe($rech->nachId($g3)['status'] !== 'entwurf' && str_contains($e->xml($g3), 'Platz 2'), 'Gutschrift zu alter Rechnung mit Stand von heute');

// 0 %: Grund steht im PDF, die Referenz in den Rechnungsdaten
$id4 = $rech->entwurfSpeichern(null, ['kontakt_id' => $firma, 'datum' => date('Y-m-d'), 'ust0_grund' => 'par4', 'ust0_paragraf' => '22', 'referenz' => 'BEST-9'],
    [['text' => 'Kurs', 'menge' => '1', 'einzelpreis' => '50', 'ust_satz' => 0]]);
$pdf4 = $rech->pdf($id4);
pruefe(str_contains($pdf4, 'BEST-9') && str_contains($pdf4, 'Nr. 22 UStG') && !str_contains($pdf4, 'nicht steuerbar bzw.'), 'PDF nennt Grund und Referenz');
