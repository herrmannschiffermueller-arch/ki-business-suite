<?php
// E-Rechnung: Storno einer herausgegebenen E-Rechnung erzeugt eine Stornorechnung
$pdo = Db::get();
[$o, $admin] = testOrg($pdo, 'esto', 'doppik');
$pdo->exec("UPDATE kbs_organisationen SET telefon = '09861 1', iban = 'DE89370400440532013000', ust_id = 'DE123456789' WHERE id = $o");
$kon = new Kontakte($pdo, $o);
$daten = ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Platz 2', 'plz' => '10115', 'ort' => 'Berlin', 'email' => 'k@kunde.test', 'erechnung' => '1'];
$kunde = $kon->speichern(null, $daten);
$rech = new Rechnungen($pdo, $o);
$e = new ERechnung($pdo, $o);
$pos = [['text' => 'Beratung', 'menge' => '2', 'einheit' => 'Std.', 'einzelpreis' => '100', 'ust_satz' => 19]];
$gestellt = function () use ($rech, $kunde, $pos): int {
    $id = $rech->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => date('Y-m-d'), 'referenz' => 'B-1'], $pos);
    $rech->stellen($id);
    return $id;
};
$buchungen = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_dp_buchungen WHERE org_id = $o")->fetchColumn();
$anzahl = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_rechnungen WHERE org_id = $o")->fetchColumn();

$still = $gestellt();
$vorher = $anzahl();
pruefe($rech->stornieren($still) === null && $anzahl() === $vorher, 'Nicht herausgegeben: Storno wie bisher, ohne Beleg');

$id = $gestellt();
$nr = $rech->nachId($id)['nummer'];
$e->geladen($id);
$kon->speichern($kunde, ['ort' => 'Hamburg'] + $daten);
$b = $buchungen();
$k = $rech->kennzahlen();
$sid = $rech->stornieren($id);
pruefe(is_int($sid), 'Heruntergeladen: Stornorechnung entsteht');
$s = $rech->nachId($sid);
pruefe($s['art'] === 'storno' && $s['status'] === 'storniert' && (int)$s['bezug_id'] === $id && $s['nummer'] !== null && $s['nummer'] !== $nr, 'Art, Status, Bezug, eigene Nummer');
pruefe(Rechnungen::statusText($s) === 'Stornorechnung' && $rech->nachId($id)['status'] === 'storniert', 'Status-Text, Ursprung storniert');
pruefe($buchungen() === $b + 1, 'Nur die Rückbuchung, keine neue Forderung');
$n = $rech->kennzahlen();
pruefe($n['offen_anzahl'] === $k['offen_anzahl'] - 1 && $n['umsatz_jahr'] === $k['umsatz_jahr'] - 20000 && $n['entwuerfe'] === $k['entwuerfe'], 'Kennzahlen: nur die stornierte Rechnung fällt heraus');
$x = $e->xml($sid);
pruefe(str_contains($x, '<ram:TypeCode>381</ram:TypeCode>') && str_contains($x, $nr) && str_contains($x, '<ram:GrandTotalAmount>238.00</ram:GrandTotalAmount>')
    && !str_contains($x, '>-'), 'XML: 381 mit Bezug und positiven Beträgen');
pruefe(str_contains($x, 'Berlin') && !str_contains($x, 'Hamburg') && str_contains($x, 'B-1'), 'Käufer und Referenz wie beim Original');
$pdf = $rech->pdf($sid);
pruefe(str_contains($pdf, 'Stornorechnung') && str_contains($pdf, '238,00') && !str_contains($pdf, '-238,00') && str_contains($pdf, $nr), 'PDF: Stornorechnung mit positiven Beträgen');
$archiv = array_column((new Archiv($pdo, $o))->zuBezug('rechnung', $sid), 'dateiname');
sort($archiv);
pruefe($archiv === [Rechnungen::dateiname($s), Rechnungen::dateiname($s, 'xml')], 'PDF und XML im Archiv');
erwarteFehler(fn() => $rech->bezahlt($sid, date('Y-m-d')), 'offene', 'Stornorechnung lässt sich nicht bezahlen');
erwarteFehler(fn() => $rech->stornieren($sid), 'offene', 'Stornorechnung lässt sich nicht stornieren');

$mv = $rech->mailVorgabe($s);
pruefe(str_contains($mv['betreff'], 'Stornorechnung') && str_contains($mv['text'], $nr) && $mv['an'] === 'k@kunde.test', 'Mailvorschlag');
$mails = [];
MarketingMail::$abfangen = function (array $m) use (&$mails): void {
    $mails[] = $m;
};
$rech->perMailSenden($sid, $mv['an'], $mv['betreff'], $mv['text'], $admin, 'Admin');
pruefe(array_column($mails[0]['anhaenge'], 'name') === [Rechnungen::dateiname($s), Rechnungen::dateiname($s, 'xml')], 'Stornorechnung geht mit XML raus');
pruefe($rech->nachId($sid)['status'] === 'storniert' && $rech->nachId($sid)['versendet_am'] !== null, 'Versand vermerkt, Status bleibt');
MarketingMail::$abfangen = null;

// Storno einer herausgegebenen Gutschrift belastet wieder: Belegart 380 mit positiven Beträgen
$id2 = $gestellt();
$rech->bezahlt($id2, date('Y-m-d'));
$g = $rech->gutschriftAnlegen($id2, 5000, 'Nachlass', date('Y-m-d'));
$rech->stellen($g);
$e->geladen($g);
$sg = $rech->stornieren($g);
$xg = $e->xml((int)$sg);
pruefe(str_contains($xg, '<ram:TypeCode>380</ram:TypeCode>') && str_contains($xg, '<ram:GrandTotalAmount>59.50</ram:GrandTotalAmount>') && !str_contains($xg, '>-')
    && str_contains($xg, $rech->nachId($g)['nummer']), 'Storno einer Gutschrift: 380 mit Bezug auf sie');

$zip = tempnam(sys_get_temp_dir(), "kbs");
$namen = (new OrgExport($pdo, $o))->zipSchreiben($zip)['rechnungen'];
unlink($zip);
pruefe(in_array('rechnungen-pdf/' . Rechnungen::dateiname($s), $namen, true) && in_array('rechnungen-pdf/' . substr(Rechnungen::dateiname($rech->nachId($id)), 0, -4) . '_storniert.pdf', $namen, true), 'Export: Stornorechnung ohne Zusatz');
