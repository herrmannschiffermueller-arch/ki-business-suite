<?php
// E-Rechnung: Befunde der Abschlussprüfung
$pdo = Db::get();
$org = function (string $kuerzel, ?string $fibu = 'euer') use ($pdo): array {
    [$o, $admin] = testOrg($pdo, $kuerzel, $fibu, ['steuernummer' => '1/2/3']);
    $pdo->exec("UPDATE kbs_organisationen SET telefon = '09861 1', iban = 'DE89370400440532013000', ust_id = 'DE123456789' WHERE id = $o");
    return [$o, $admin];
};
[$o, $admin] = $org('erv');
$kon = new Kontakte($pdo, $o);
$daten = ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'plz' => '10115', 'ort' => 'Berlin', 'email' => 'k@kunde.test', 'erechnung' => '1'];
$kunde = $kon->speichern(null, $daten);
$rech = new Rechnungen($pdo, $o);
$e = new ERechnung($pdo, $o);
$pos = [['text' => 'A', 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '100', 'ust_satz' => 19]];
$neu = fn(array $x = [], ?array $p = null): int => $rech->entwurfSpeichern(null, $x + ['kontakt_id' => $kunde, 'datum' => date('Y-m-d')], $p ?? $pos);

// 1: Derselbe Entwurf, Anschrift nachgetragen: PDF und XML nennen dieselbe
$id = $neu();
erwarteFehler(fn() => $rech->stellen($id), 'Straße', 'Ohne Straße nicht gestellt');
$daten['strasse'] = 'Neuweg 9';
$kon->speichern($kunde, $daten);
$rech->stellen($id);
pruefe(str_contains($rech->nachId($id)['empfaenger'], 'Neuweg 9') && str_contains($rech->pdf($id), 'Neuweg 9') && str_contains($e->xml($id), 'Neuweg 9'), 'Anschrift in PDF und XML gleich');

// 2: § 4 UStG
$ohne = $kon->speichern(null, ['typ' => 'firma', 'firmenname' => 'Ohne E', 'strasse' => 'W 1', 'plz' => '1', 'ort' => 'O']);
$null = [['text' => 'Kurs', 'menge' => '1', 'einzelpreis' => '10', 'ust_satz' => 0]];
$n = $neu(['kontakt_id' => $ohne, 'ust0_grund' => 'par4'], $null);
erwarteFehler(fn() => $rech->stellen($n), 'Nummer zu § 4', '§ 4 ohne Nummer wird nicht gestellt');
foreach (['§ 4 Nr. 21', 'Nr. 21', '§4 Nr.21 UStG', 'Nummer 21', '21'] as $eingabe) {
    $rech->entwurfSpeichern($n, ['kontakt_id' => $ohne, 'datum' => date('Y-m-d'), 'ust0_grund' => 'par4', 'ust0_paragraf' => $eingabe], $null);
    pruefe($rech->nachId($n)['ust0_paragraf'] === '21', "Nummer aus „{$eingabe}“");
}

// 3: Archiv-Übernahme legt PDF und XML je für sich ab
$pdo->exec("DELETE FROM kbs_archiv WHERE org_id = $o AND bezug_typ = 'rechnung' AND bezug_id = $id");
$archiv = new Archiv($pdo, $o);
$namen = function () use ($archiv, $id): array {
    $n = array_column($archiv->zuBezug('rechnung', $id), 'dateiname');
    sort($n);
    return $n;
};
$nr = $rech->nachId($id)['nummer'];
Archiv::ablegenFallsAktiv($pdo, $o, $e->xml($id), $nr . '.xml', 'rechnungen', 'buchungsbeleg', 'rechnung', $id, date('Y-m-d'));
$archiv->bestandUebernehmen();
// Die XML unter dem früheren Namen bleibt, das PDF kommt unter dem neuen dazu
$pdfName = Rechnungen::dateiname($rech->nachId($id));
$xmlName = Rechnungen::dateiname($rech->nachId($id), 'xml');
pruefe($namen() === [$nr . '.xml', $pdfName], 'Nur XML vorhanden: PDF kommt dazu');
$pdo->exec("DELETE FROM kbs_archiv WHERE org_id = $o AND bezug_typ = 'rechnung' AND bezug_id = $id");
$archiv->bestandUebernehmen();
$archiv->bestandUebernehmen();
pruefe($namen() === [$pdfName, $xmlName], 'Nichts vorhanden: beide, ohne Dubletten');

// 4: Stornorechnung nimmt die Daten der ursprünglichen Rechnung
$e->geladen($id);
$kon->speichern($kunde, ['leitweg_id' => '991-1-1', 'ust_id' => 'DE987654321'] + $daten);
$sid = (int)$rech->stornieren($id);
$sx = $e->xml($sid);
pruefe(!str_contains($sx, '991-1-1') && !str_contains($sx, 'DE987654321'), 'Storno ohne später ergänzte Daten');
$kon->speichern($kunde, $daten);

// 5: Nach einem Bankwechsel nennt die Mail die IBAN der Rechnung
$b = $neu();
$rech->stellen($b);
$pdo->exec("UPDATE kbs_organisationen SET iban = 'DE02120300000000202051' WHERE id = $o");
$text = $rech->mailVorgabe($rech->nachId($b))['text'];
pruefe(str_contains($text, 'DE89370400440532013000') && !str_contains($text, 'DE02120300000000202051'), 'Mailtext mit der IBAN der Rechnung');

// Minor 1: Nur das PDF verschickt: kein Stornobeleg
$pdo->exec("UPDATE kbs_rechnungen SET versendet_am = NOW() WHERE id = $b");
pruefe($rech->stornieren($b) === null, 'E-Rechnung nie herausgegeben: keine Stornorechnung');

// 6: Eine gescheiterte Bestätigung friert nichts ein
[$a] = $org('erv-alt');
$ak = new Kontakte($pdo, $a);
$akunde = $ak->speichern(null, ['typ' => 'firma', 'firmenname' => 'Alt AG', 'strasse' => 'W 1', 'plz' => '10115', 'ort' => 'Berlin', 'email' => 'a@alt.test', 'erechnung' => '0']);
$ar = new Rechnungen($pdo, $a);
$alt = $ar->entwurfSpeichern(null, ['kontakt_id' => $akunde, 'datum' => date('Y-m-d')], $pos);
$ar->stellen($alt);
$pdo->exec("UPDATE kbs_rechnungen SET e_stand = NULL WHERE id = $alt");
$pdo->exec("UPDATE kbs_organisationen SET telefon = '' WHERE id = $a");
erwarteFehler(fn() => (new ERechnung($pdo, $a))->bestaetigen($alt), 'Telefon', 'Bestätigen ohne Telefon scheitert');
pruefe($ar->nachId($alt)['e_stand'] === null, 'Stand bleibt offen');
