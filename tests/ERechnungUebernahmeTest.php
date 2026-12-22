<?php
// Übernahme einer gelesenen E-Rechnung: Formularwerte, Hinweise, Lieferant finden und anlegen
$pdo = Db::get();
[$org] = testOrg($pdo, 'erueb', 'euer');
[$fremd] = testOrg($pdo, 'eruebfremd', 'euer');
$ueb = new ERechnungUebernahme($pdo, $org);
$lief = new Lieferanten($pdo, $org);
$kontakte = new Kontakte($pdo, $org);
$er = new Eingangsrechnungen($pdo, $org);

$euL = fn(array $x = []): array => array_replace(['name' => 'Muster GmbH', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'land' => 'DE',
    'ust_id' => 'DE123456789', 'steuernummer' => '123/456/78901', 'email' => 'info@muster.test'], $x);
$euR = fn(array $x = []): array => array_replace(['nummer' => 'RE-77', 'datum' => '2026-12-01', 'faellig' => '2026-12-15', 'leistung' => '2026-11-30',
    'lieferant' => $euL(), 'steuer' => [['satz' => 19, 'netto' => 20000, 'ust' => 3800]], 'brutto' => 23800, 'iban' => 'DE89370400440532013000', 'zweck' => 'RE-77 Zweck',
    'skonto' => null, 'bedingungen' => '', 'positionen' => ['2 × Beratung: 200,00 EUR netto', '1 × Fahrt: 0,00 EUR netto'], 'hinweise' => []], $x);
// Speichert die Formularwerte und gibt die gespeicherte Zeile zurück
$euSpeichern = function (array $w, int $kontakt) use ($er): array {
    return $er->nachId($er->speichern(null, ['kontakt_id' => $kontakt] + $w));
};
$kontakt = $lief->anlegen(['firmenname' => 'Anderer Lieferant']);

// ---- Formularwerte
$w = $ueb->formular($euR());
pruefe($w['kontakt_id'] === 0, 'ohne Treffer: kontakt_id 0');
pruefe([$w['netto'], $w['ust_satz'], $w['brutto'], $w['netto_19'], $w['brutto_19']] === ['200,00', '19', '238,00', '', ''], 'eine Zeile: Einzelfelder');
pruefe([$w['rechnungsnummer'], $w['datum'], $w['faellig'], $w['skonto_prozent'], $w['skonto_tage']] === ['RE-77', '2026-12-01', '2026-12-15', '', ''], 'Nummer, Daten, ohne Skonto');
pruefe($w['rohtext'] === "2 × Beratung: 200,00 EUR netto\n1 × Fahrt: 0,00 EUR netto", 'Positionen im Rechnungstext');
pruefe(str_contains($w['notiz'], 'IBAN: DE89370400440532013000') && str_contains($w['notiz'], 'Verwendungszweck: RE-77 Zweck')
    && str_contains($w['notiz'], 'Leistungsdatum: 30.11.2026') && !str_contains($w['notiz'], "\n"), 'Notiz mit IBAN, Zweck, Leistungsdatum, einzeilig');
pruefe($ueb->hinweise($euR()) === [], 'glatte Rechnung ohne Hinweise');
$z = $euSpeichern($w, $kontakt);
pruefe($z['steuer'] === null && (int)$z['netto_cent'] === 20000 && (int)$z['brutto_cent'] === 23800, 'eine Zeile läuft durch speichern()');

$gemischt = $euR(['nummer' => 'RE-78', 'steuer' => [['satz' => 19, 'netto' => 20000, 'ust' => 3801], ['satz' => 7, 'netto' => 7500, 'ust' => 525], ['satz' => 0, 'netto' => 1000, 'ust' => 0]],
    'brutto' => 32826, 'hinweise' => ['Reverse Charge: bitte von Hand buchen.']]);
$w = $ueb->formular($gemischt);
pruefe([$w['netto'], $w['brutto']] === ['', ''], 'mehrere Sätze: Einzelfelder leer');
pruefe([$w['netto_19'], $w['brutto_19'], $w['netto_7'], $w['brutto_7'], $w['netto_0']] === ['200,00', '238,01', '75,00', '80,25', '10,00'], 'mehrere Sätze: Zeilen samt Steuer aus der Datei');
pruefe(str_starts_with($w['notiz'], 'Reverse Charge'), 'Hinweis steht vorn in der Notiz');
$z = $euSpeichern($w, $kontakt);
pruefe(Eingangsrechnungen::steuerzeilen($z) === [[19, 20000, 3801], [7, 7500, 525], [0, 1000, 0]] && (int)$z['brutto_cent'] === 32826, 'gespeichert wie in der Datei');

// Rechnungsbetrag weicht um Rundungscent von der Summe der Zeilen ab
foreach (['eine Zeile' => $euR(['nummer' => 'RE-79', 'brutto' => 23801]), 'zwei Zeilen' => $euR(['nummer' => 'RE-80', 'brutto' => 31826,
    'steuer' => [['satz' => 19, 'netto' => 20000, 'ust' => 3800], ['satz' => 7, 'netto' => 7500, 'ust' => 525]]])] as $fall => $r) {
    $z = $euSpeichern($ueb->formular($r), $kontakt);
    pruefe((int)$z['brutto_cent'] === $r['brutto'], "Rundung ($fall): Zahlbetrag wie in der Datei");
    pruefe(count($ueb->hinweise($r)) === 1 && str_contains($ueb->hinweise($r)[0], 'Rundungscent') && str_contains((string)$z['notiz'], 'Rundungscent'), "Rundung ($fall): Hinweis");
}
// Lässt sich der Cent keiner Zeile zuschlagen, muss beides genannt werden
$r = $euR(['nummer' => 'RE-81', 'steuer' => [['satz' => 19, 'netto' => 20000, 'ust' => 3802], ['satz' => 7, 'netto' => 100, 'ust' => 7]], 'brutto' => 23911]);
$z = $euSpeichern($ueb->formular($r), $kontakt);
pruefe((int)$z['brutto_cent'] === 23909 && str_contains(implode(' ', $ueb->hinweise($r)), '239,11') && str_contains(implode(' ', $ueb->hinweise($r)), '239,09'), 'Abweichung wird mit beiden Beträgen genannt');

// Steuer, die nicht zum Satz passt, wird abgelehnt statt still verändert
foreach (['0 % mit Steuer' => [['satz' => 19, 'netto' => 20000, 'ust' => 3800], ['satz' => 0, 'netto' => 1000, 'ust' => 50]],
    '19 % daneben' => [['satz' => 19, 'netto' => 20000, 'ust' => 3900]]] as $fall => $zeilen) {
    try {
        $ueb->formular($euR(['steuer' => $zeilen]));
        pruefe(false, "$fall (kein Fehler)");
    } catch (ERechnungAbgelehnt $e) {
        pruefe(str_contains($e->getMessage(), 'Steuer'), "$fall: abgelehnt");
    }
}

// Skonto
$w = $ueb->formular($euR(['skonto' => ['prozent' => 2.0, 'tage' => 14], 'bedingungen' => "#SKONTO#TAGE=14#PROZENT=2.00#\nZahlbar ohne Abzug bis 15.12."]));
pruefe([$w['skonto_prozent'], $w['skonto_tage']] === ['2', '14'] && !str_contains($w['notiz'], '#SKONTO#') && str_contains($w['notiz'], 'Zahlbar ohne Abzug'), 'Skonto übernommen, Resttext in der Notiz');
pruefe($ueb->formular($euR(['skonto' => ['prozent' => 1.5, 'tage' => 10]]))['skonto_prozent'] === '1,5', 'Skonto mit Komma');
foreach ([['prozent' => 2.0, 'tage' => 400], ['prozent' => 12.0, 'tage' => 14], ['prozent' => 2.0, 'tage' => 0]] as $sk) {
    $w = $ueb->formular($euR(['skonto' => $sk, 'bedingungen' => "#SKONTO#TAGE={$sk['tage']}#PROZENT={$sk['prozent']}#"]));
    pruefe($w['skonto_prozent'] === '' && $w['skonto_tage'] === '' && str_contains($w['notiz'], '#SKONTO#'), "Skonto {$sk['prozent']} %/{$sk['tage']} Tage: nur in der Notiz");
}

// Fehlende und überlange Angaben
$r = $euR(['datum' => '', 'faellig' => '', 'nummer' => str_repeat('N', 80), 'zweck' => str_repeat('Z', 3000), 'bedingungen' => str_repeat('B ', 3000),
    'positionen' => [str_repeat('P', 25000)]]);
$w = $ueb->formular($r);
pruefe($w['datum'] === '' && mb_strlen($w['rechnungsnummer']) === 60 && mb_strlen($w['notiz']) <= 2000 && mb_strlen($w['rohtext']) === 20000, 'Längen auf die Spalten begrenzt, Datum bleibt leer');
pruefe(str_contains($w['notiz'], 'IBAN: DE89370400440532013000'), 'IBAN wird nie abgeschnitten');
pruefe(str_contains(implode(' ', $ueb->hinweise($r)), 'gekürzt') && str_contains(implode(' ', $ueb->hinweise($r)), 'Rechnungsdatum'), 'Hinweise zu Nummer und Datum');

// ---- Lieferant finden
$muster = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Ganz anders AG', 'ust_id' => 'DE 123 456 789', 'kunde' => 1, 'telefon' => '0815', 'notiz' => 'Bleibt',
    'erechnung' => 1]);
(new Kontakte($pdo, $fremd))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Nur Fremd GmbH', 'ust_id' => 'DE555555555', 'lieferant' => 1]);
pruefe($ueb->lieferantFinden($euL()) === $muster, 'Treffer über USt-ID trotz anderem Namen');
pruefe($ueb->lieferantFinden($euL(['name' => 'Nur Fremd GmbH', 'ust_id' => 'DE555555555'])) === null, 'fremde Organisation wird nie getroffen');
pruefe($ueb->lieferantFinden($euL(['name' => 'anderer lieferant e.K.', 'ust_id' => ''])) === $kontakt, 'Treffer über den Namen ohne Rechtsform');
pruefe($ueb->lieferantFinden($euL(['name' => 'Ganz anders GmbH', 'ust_id' => 'DE999999999'])) === null, 'gleicher Name mit anderer USt-ID ist kein Treffer');
pruefe($ueb->lieferantFinden($euL(['name' => '', 'ust_id' => ''])) === null, 'ohne Angaben kein Treffer');
pruefe($ueb->formular($euR())['kontakt_id'] === $muster, 'formular() nennt den gefundenen Kontakt');

// Kontakt ohne Rolle bekommt sie, ohne Dublette
$vorher = $kontakte->anzahl()['firma'];
pruefe($ueb->lieferantUebernehmen($euL()) === $muster && $kontakte->anzahl()['firma'] === $vorher, 'vorhandener Kontakt, keine Dublette');
$k = $lief->lieferant($muster);
pruefe($k !== null && $k['lieferantennummer'] !== '' && $k['lieferantennummer'] !== null, 'Rolle Lieferant samt Lieferantennummer');
pruefe($k['firmenname'] === 'Ganz anders AG' && $k['telefon'] === '0815' && $k['notiz'] === 'Bleibt' && (int)$k['kunde'] === 1 && (int)$k['erechnung'] === 1, 'übrige Angaben bleiben');

// Neu anlegen
$id = $ueb->lieferantUebernehmen($euL(['name' => 'Neu & Söhne KG', 'ust_id' => 'DE111111111', 'land' => 'AT']));
$k = $lief->lieferant($id);
pruefe($k !== null && $k['firmenname'] === 'Neu & Söhne KG' && $k['land'] === 'Österreich' && $k['email'] === 'info@muster.test' && $k['ust_id'] === 'DE111111111'
    && str_contains((string)$k['notiz'], '123/456/78901'), 'neuer Lieferant mit den Angaben der Datei, Steuernummer in der Notiz');
$id = $ueb->lieferantUebernehmen($euL(['name' => str_repeat('L', 300), 'ust_id' => str_repeat('9', 40), 'land' => 'BR', 'email' => 'keine adresse', 'plz' => '123456789012345',
    'strasse' => str_repeat('S', 300), 'ort' => str_repeat('O', 300), 'steuernummer' => '']));
$k = $lief->lieferant($id);
pruefe($k !== null && mb_strlen($k['firmenname']) === 150 && $k['ust_id'] === '' && $k['email'] === '' && $k['plz'] === '' && $k['land'] === 'BR'
    && str_contains((string)$k['notiz'], str_repeat('9', 40)) && str_contains((string)$k['notiz'], 'keine adresse'), 'zu lange und ungültige Angaben landen in der Notiz');
erwarteFehler(fn() => $ueb->lieferantUebernehmen($euL(['name' => '', 'ust_id' => ''])), 'Namen', 'ohne Namen verständliche Meldung');

// ---- Erkennen
pruefe(ERechnungUebernahme::erkennen('%PDF-1.4 ohne XML') === null, 'PDF ohne XML ist keine E-Rechnung');
$e = ERechnungUebernahme::erkennen((string)file_get_contents(__DIR__ . '/daten/ubl-gemischt.xml'));
pruefe($e !== null && $e['rechnung'] !== null && $e['ablehnung'] === '', 'UBL wird erkannt');
$e = ERechnungUebernahme::erkennen((string)file_get_contents(__DIR__ . '/daten/ubl-gutschrift.xml'));
pruefe($e !== null && $e['rechnung'] === null && str_contains($e['ablehnung'], 'Gutschrift') && !str_contains($e['ablehnung'], 'von Hand'), 'Gutschrift: Grund ohne Rat zum Erfassen');
$e = ERechnungUebernahme::erkennen(str_replace('>EUR</cbc:DocumentCurrencyCode>', '>USD</cbc:DocumentCurrencyCode>', (string)file_get_contents(__DIR__ . '/daten/ubl-gemischt.xml')));
pruefe($e !== null && $e['rechnung'] === null && str_contains($e['ablehnung'], 'Euro') && str_contains($e['ablehnung'], 'von Hand'), 'andere Ablehnung: Grund mit Rat');

// Datei ohne Lieferantennamen: Der Treffer über die USt-ID bekommt trotzdem die Rolle
$ohneName = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Nur Kennung GmbH', 'ust_id' => 'DE222222222']);
pruefe($ueb->lieferantUebernehmen($euL(['name' => '', 'ust_id' => 'DE222222222'])) === $ohneName && $lief->lieferant($ohneName) !== null, 'ohne Namen: Treffer über USt-ID bekommt die Rolle');


// ---- Werte aus der Datei dürfen nie wie ein verschlüsselter Wert beginnen (sonst sind die Listen nicht mehr lesbar)
[$orgK] = testOrg($pdo, 'eruebkbs', 'euer');
$uebK = new ERechnungUebernahme($pdo, $orgK);
$erK = new Eingangsrechnungen($pdo, $orgK);
$boese = 'kbs1:999:AAAA';
$lk = ['name' => " \n$boese", 'strasse' => $boese, 'plz' => 'kbs1:x', 'ort' => "\t$boese", 'land' => $boese, 'ust_id' => 'kbs1:kbs1:x', 'email' => $boese, 'steuernummer' => $boese];
$w = $uebK->formular($euR(['nummer' => " $boese", 'lieferant' => $lk, 'positionen' => ["  $boese"], 'zweck' => $boese, 'iban' => $boese, 'bedingungen' => $boese]));
pruefe(!str_starts_with($w['rechnungsnummer'], 'kbs1:') && !str_starts_with($w['rohtext'], 'kbs1:') && !str_starts_with($w['notiz'], 'kbs1:'), 'kbs1: in den Formularwerten entschärft');
try {
    $kid = $uebK->lieferantUebernehmen($lk);
    $neu = $erK->speichern(null, ['kontakt_id' => $kid, 'rechnungsnummer' => "\x0B $boese", 'datum' => '2026-12-01', 'netto' => '1,00', 'ust_satz' => '19', 'rohtext' => "\n$boese", 'notiz' => " $boese"]);
    $z = $erK->liste()[0];
    $k = (new Kontakte($pdo, $orgK))->liste()[0];
    pruefe((int)$z['id'] === $neu && str_contains($z['rechnungsnummer'], '999:AAAA') && str_contains($z['rohtext'], '999:AAAA') && str_contains($z['notiz'], '999:AAAA'), 'Rechnung mit kbs1: lässt sich speichern und wieder lesen');
    pruefe((int)$k['id'] === $kid && str_contains($k['firmenname'], '999:AAAA') && str_contains($k['ort'], '999:AAAA'), 'Lieferant mit kbs1: lässt sich anlegen und wieder lesen');
} catch (Throwable $e) {
    pruefe(false, 'kbs1: speichern und lesen: ' . get_class($e) . ' ' . $e->getMessage());
}

// ---- Rechnungstext: 20.000 Zeichen zu 3 Byte passen verschlüsselt nicht in die Spalte
try {
    $neu = $er->speichern(null, ['kontakt_id' => $kontakt, 'rechnungsnummer' => 'LANG-1', 'datum' => '2026-12-01', 'netto' => '1,00', 'ust_satz' => '19',
        'rohtext' => str_repeat('€', 20000), 'notiz' => str_repeat('😀', 2000)]);
    $z = $er->nachId($neu);
    pruefe(strlen($z['rohtext']) <= 45000 && mb_check_encoding($z['rohtext'], 'UTF-8') && mb_strlen($z['rohtext']) > 14000 && mb_strlen($z['notiz']) === 2000, 'Rechnungstext nach Bytes gekürzt, Notiz vollständig');
} catch (Throwable $e) {
    pruefe(false, 'langer Rechnungstext: ' . mb_substr($e->getMessage(), 0, 120));
}

// ---- Gleicher Name, andere USt-ID
$kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Vetter GmbH', 'ust_id' => 'DE 333 333 333', 'kunde' => 1]);
(new Kontakte($pdo, $fremd))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Vetter GmbH', 'ust_id' => 'DE000000000']);
$v = $ueb->namensvettern($euL(['name' => 'Vetter AG', 'ust_id' => 'DE444444444']));
pruefe(count($v) === 1 && [$v[0]['name'], $v[0]['ust_id'], $v[0]['lieferant']] === ['Vetter GmbH', 'DE 333 333 333', false], 'Namensvetter mit anderer USt-ID, auch ohne Lieferantenrolle, nie aus fremder Organisation');
pruefe($ueb->namensvettern($euL(['name' => 'Vetter AG', 'ust_id' => 'DE333333333'])) === [] && $ueb->namensvettern($euL(['name' => 'Vetter AG', 'ust_id' => ''])) === [], 'bei Treffer oder ohne USt-ID keine Namensvettern');

// ---- Fremdtexte in Ablehnungsgründen kurz halten
$e = ERechnungUebernahme::erkennen(str_replace('>EUR</cbc:DocumentCurrencyCode>', '>' . str_repeat('X', 5000) . '</cbc:DocumentCurrencyCode>', (string)file_get_contents(__DIR__ . '/daten/ubl-gemischt.xml')));
pruefe($e !== null && mb_strlen($e['ablehnung']) <= 260 && str_contains($e['ablehnung'], 'von Hand'), 'Ablehnungsgrund gekürzt, Rat bleibt');

// Namensvetter ohne Rolle aus der Liste gewählt: Er bekommt die Rolle, jede andere ID bleibt unberührt
$vl = $euL(['name' => 'Vetter AG', 'ust_id' => 'DE444444444']);
$vetterId = $ueb->namensvettern($vl)[0]['id'];
$nurKunde = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Unbeteiligt GmbH', 'kunde' => 1]);
$fremdId = (int)$pdo->query("SELECT id FROM kbs_kontakte WHERE org_id = $fremd AND lieferant = 0 LIMIT 1")->fetchColumn();
$ueb->vetterUebernehmen($vl, $nurKunde);
$ueb->vetterUebernehmen($vl, $fremdId);
pruefe($fremdId > 0 && $lief->lieferant($nurKunde) === null && (new Lieferanten($pdo, $fremd))->lieferant($fremdId) === null, 'fremde und unbeteiligte Kontakte bekommen keine Rolle');
$ueb->vetterUebernehmen($vl, $vetterId);
$k = $lief->lieferant($vetterId);
pruefe($k !== null && $k['ust_id'] === 'DE 333 333 333' && (int)$k['kunde'] === 1 && $k['lieferantennummer'] !== '', 'Namensvetter bekommt die Rolle, übrige Angaben bleiben');

// ---- Mailanhang: Wann gibt es den Knopf, und was wird abgelegt
$anhangOrdner = sys_get_temp_dir() . '/kbs-er-anhang-test-' . getmypid();
EingangsrechnungDateien::setzeBasis($anhangOrdner);
$anh = fn(string $name, string $inhalt, string $typ = 'application/octet-stream'): array => ['name' => $name, 'typ' => $typ, 'inhalt' => $inhalt];
$ublText = (string)file_get_contents(__DIR__ . '/daten/ubl-gemischt.xml');
$pdfText = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
$pngText = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
pruefe(ERechnungUebernahme::anhangMoeglich($anh('Rechnung.pdf', $pdfText)) && ERechnungUebernahme::anhangMoeglich($anh('ohne-endung', $pdfText, 'text/plain')), 'PDF ja, unabhängig von Name und gemeldetem Typ');
pruefe(ERechnungUebernahme::anhangMoeglich($anh('xrechnung.xml', $ublText)) && ERechnungUebernahme::anhangMoeglich($anh('gutschrift.xml', (string)file_get_contents(__DIR__ . '/daten/ubl-gutschrift.xml'))), 'E-Rechnung ja, auch eine abgelehnte');
pruefe(!ERechnungUebernahme::anhangMoeglich($anh('fremd.xml', '<?xml version="1.0"?><bestellung><pos>1</pos></bestellung>', 'application/xml')), 'fremdes XML nein');
pruefe(!ERechnungUebernahme::anhangMoeglich($anh('brief.docx', "PK\x03\x04word/document.xml", 'application/pdf')), 'DOCX nein, auch wenn die Mail „PDF“ behauptet');
pruefe(!ERechnungUebernahme::anhangMoeglich($anh('foto.png', $pngText, 'image/png')) && !ERechnungUebernahme::anhangMoeglich($anh('leer.pdf', '')), 'Bild und leerer Anhang nein');
pruefe(!ERechnungUebernahme::anhangMoeglich($anh('riesig.pdf', '%PDF-1.4' . str_repeat(' ', EingangsrechnungDateien::MAX_BYTES))), 'über 10 MB nein');

// Teures Prüfen ist je Mail begrenzt; darüber hinaus entscheidet der Namensraum, geprüft wird dann beim Übernehmen
$ohneSteuer = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><ID>1</ID></Invoice>';
$rest = ERechnungUebernahme::PRUEF_BYTES;
pruefe(!ERechnungUebernahme::anhangMoeglich($anh('a.xml', $ohneSteuer), $rest) && $rest === ERechnungUebernahme::PRUEF_BYTES - strlen($ohneSteuer), 'XML im Budget wird wirklich gelesen');
$rest = 10;
pruefe(ERechnungUebernahme::anhangMoeglich($anh('b.xml', $ohneSteuer), $rest) && $rest === 10, 'ohne Budget nicht gelesen, Knopf trotzdem');
$rest = 0;
pruefe(!ERechnungUebernahme::anhangMoeglich($anh('c.xml', '<bestellung/>'), $rest), 'ohne Budget bleibt fremdes XML ohne Knopf');

[$orgA, $adminA] = testOrg($pdo, 'eruebanh', 'euer');
$uebA = new ERechnungUebernahme($pdo, $orgA);
$dateienA = new EingangsrechnungDateien($pdo, $orgA);
foreach (['XML' => ['xrechnung.xml', $ublText], 'PDF' => ['..\\..\\Rechnung 5.pdf', $pdfText]] as $fall => [$name, $inhalt]) {
    $id = $uebA->anhangAblegen($anh($name, $inhalt), $adminA);
    $info = $dateienA->info($id);
    pruefe($info !== null && $info['rechnung_id'] === null && $dateienA->lesen($id)['inhalt'] === $inhalt && !str_contains($info['name'], '\\'), "anhangAblegen ($fall): freie Datei mit gleichem Inhalt");
}
foreach (['Bild' => ['foto.png', $pngText], 'fremdes XML' => ['fremd.xml', '<?xml version="1.0"?><a/>'], 'zu groß' => ['riesig.pdf', '%PDF-1.4' . str_repeat(' ', EingangsrechnungDateien::MAX_BYTES)]] as $fall => [$name, $inhalt]) {
    erwarteFehler(fn() => $uebA->anhangAblegen($anh($name, $inhalt), $adminA), $fall === 'zu groß' ? 'zu groß' : 'E-Rechnung', "anhangAblegen lehnt ab: $fall");
}
EingangsrechnungDateien::dateienDerOrganisationLoeschen($orgA);
@rmdir($anhangOrdner);
EingangsrechnungDateien::setzeBasis(null);
