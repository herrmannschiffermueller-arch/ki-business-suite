<?php
declare(strict_types=1);

// Leser für eingehende E-Rechnungen (CII und UBL), ohne Datenbank
$elPos = fn(int $satz, int $preis = 10000, string $text = 'Beratung', string $einheit = 'Std.', float $menge = 2.0): array
    => ['text' => $text, 'menge' => $menge, 'einheit' => $einheit, 'einzelpreis' => $preis, 'ust_satz' => $satz];
$elBeleg = fn(array $x = []): array => array_replace([
    'nummer' => 'RE-0001-2026', 'art' => 'rechnung', 'datum' => '2026-12-22', 'faellig_am' => '2027-01-05',
    'leistung_von' => '2026-12-01', 'leistung_bis' => '2026-12-15', 'referenz' => '', 'leitweg_id' => '', 'kleinunternehmer' => false,
    'ust0' => ['grund' => '', 'paragraf' => ''], 'bezug' => null, 'positionen' => [$elPos(19)],
    'verkaeufer' => ['name' => 'Muster GmbH', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'land' => 'DE',
        'ust_id' => 'DE123456789', 'steuernummer' => '123/456/78901', 'kontakt' => 'Erika Muster', 'telefon' => '09861 1234',
        'email' => 'info@muster.test', 'iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'handelsregister' => 'HRB 1'],
    'kaeufer' => ['name' => 'Kunde AG', 'zusatz' => 'Einkauf', 'strasse' => 'Platz 2', 'plz' => '10115', 'ort' => 'Berlin', 'land' => 'DE',
        'ust_id' => 'DE987654321', 'email' => 'rechnung@kunde.test'],
], $x);
$elCii = fn(array $x = []): string => ERechnungXml::erzeugen($elBeleg($x));
// Ersetzt in einer Datei und bricht ab, wenn die Stelle fehlt (sonst würde die unveränderte Datei geprüft)
$elErsetze = function (string $xml, string $suche, string $neu): string {
    $ergebnis = str_replace($suche, $neu, $xml, $anzahl);
    if ($anzahl === 0) {
        throw new RuntimeException("Testvorbereitung: „{$suche}“ nicht gefunden");
    }
    return $ergebnis;
};
$elAbgelehnt = function (string $xml, string $teiltext, string $text): void {
    try {
        ERechnungLeser::lesen($xml);
        pruefe(false, $text . ' (kein Fehler)');
    } catch (ERechnungAbgelehnt $e) {
        pruefe(str_contains($e->getMessage(), $teiltext), $text . ' – ' . $e->getMessage());
    }
};

$r = ERechnungLeser::lesen($elCii());
pruefe($r['nummer'] === 'RE-0001-2026' && $r['datum'] === '2026-12-22' && $r['faellig'] === '2027-01-05', 'ust19: Nummer, Datum, Fälligkeit');
pruefe($r['leistung'] === '2026-12-15', 'ust19: Leistungsdatum ist das Ende des Zeitraums');
pruefe($r['steuer'] === [['satz' => 19, 'netto' => 20000, 'ust' => 3800]] && $r['brutto'] === 23800, 'ust19: Steuerzeile und Brutto');
pruefe($r['iban'] === 'DE89370400440532013000' && $r['zweck'] === 'RE-0001-2026', 'ust19: IBAN und Verwendungszweck');
pruefe($r['lieferant'] === ['name' => 'Muster GmbH', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'land' => 'DE',
    'ust_id' => 'DE123456789', 'steuernummer' => '', 'email' => 'info@muster.test'], 'ust19: Lieferant');
pruefe($r['positionen'] === ['2 × Beratung: 200,00 EUR netto'], 'ust19: Positionen');
pruefe($r['skonto'] === null && $r['bedingungen'] === '' && $r['hinweise'] === [], 'ust19: ohne Skonto, Bedingungen und Hinweise');

$r = ERechnungLeser::lesen($elCii(['leistung_bis' => null]));
pruefe($r['leistung'] === '2026-12-01', 'Einzelnes Leistungsdatum');

$r = ERechnungLeser::lesen($elCii(['verkaeufer' => ['ust_id' => ''] + $elBeleg()['verkaeufer']]));
pruefe($r['lieferant']['ust_id'] === '' && $r['lieferant']['steuernummer'] === '123/456/78901', 'Steuernummer ohne USt-ID');

$gemischt = ERechnungLeser::lesen($elCii(['positionen' => [$elPos(7, 2500, 'Buch', 'Stk.', 3.0), $elPos(19)]]));
pruefe($gemischt['steuer'] === [['satz' => 19, 'netto' => 20000, 'ust' => 3800], ['satz' => 7, 'netto' => 7500, 'ust' => 525]]
    && $gemischt['brutto'] === 31825, 'gemischt: zwei Zeilen, 19 vor 7');

$gemischt = ERechnungLeser::lesen($elCii(['positionen' => [$elPos(19), $elPos(7, 2500, 'Buch', 'Stk.', 3.0)]]));
// Zeilenenden vereinheitlichen (Git kann unter Windows CRLF auschecken)
$ubl = str_replace("\r", '', (string)file_get_contents(__DIR__ . '/daten/ubl-gemischt.xml'));
$u = ERechnungLeser::lesen($ubl);
unset($gemischt['bedingungen'], $u['bedingungen']);
pruefe($u === $gemischt, 'UBL liefert dasselbe Array wie CII');
$andere = strtr($ubl, ['xmlns:cac=' => 'xmlns:b=', 'xmlns:cbc=' => 'xmlns:a=', '<cac:' => '<b:', '</cac:' => '</b:', '<cbc:' => '<a:', '</cbc:' => '</a:']);
$u = ERechnungLeser::lesen($andere);
unset($u['bedingungen']);
pruefe($andere !== $ubl && $u === $gemischt, 'UBL mit anderen Präfixen wird gleich gelesen');
$u = ERechnungLeser::lesen($elErsetze($ubl, '<cbc:ID>VAT</cbc:ID></cac:TaxScheme>' . "\n      </cac:PartyTaxScheme>",
    '<cbc:ID>FC</cbc:ID></cac:TaxScheme>' . "\n      </cac:PartyTaxScheme>"));
pruefe($u['lieferant']['steuernummer'] === 'DE123456789' && $u['lieferant']['ust_id'] === '', 'UBL: anderes Steuerschema ist die Steuernummer');

// Präfixe aus dem Dokument dürfen die eigene Namespace-Registrierung nicht überschreiben
$ohneBedingungen = function (string $xml): ?array {
    try {
        $e = ERechnungLeser::lesen($xml);
    } catch (ERechnungAbgelehnt) {
        return null;
    }
    unset($e['bedingungen']);
    return $e;
};
$vertauscht = strtr($ubl, ['xmlns:cac=' => 'xmlns:cbc=', 'xmlns:cbc=' => 'xmlns:cac=', '<cac:' => '<cbc:', '</cac:' => '</cbc:',
    '<cbc:' => '<cac:', '</cbc:' => '</cac:']);
pruefe($ohneBedingungen($vertauscht) === $gemischt, 'UBL mit vertauschten Präfixen cac/cbc');
pruefe($ohneBedingungen($elErsetze($ubl, '<Invoice ', '<Invoice xmlns:inv="urn:fremd" ')) === $gemischt, 'UBL mit fremd gebundenem Präfix inv');
// Köder: cbc ist fremd gebunden, die echten Elemente heißen a: und b:
$koeder = strtr($ubl, ['xmlns:cac=' => 'xmlns:b=', 'xmlns:cbc=' => 'xmlns:a=', '<cac:' => '<b:', '</cac:' => '</b:', '<cbc:' => '<a:', '</cbc:' => '</a:']);
$koeder = $elErsetze($koeder, '<Invoice ', '<Invoice xmlns:cbc="urn:fremd" ');
$koeder = $elErsetze($koeder, '<b:TaxSubtotal>', '<b:TaxSubtotal><cbc:TaxableAmount>1.00</cbc:TaxableAmount><cbc:TaxAmount>0.19</cbc:TaxAmount>');
$koeder = $elErsetze($koeder, '<b:PayeeFinancialAccount>', '<b:PayeeFinancialAccount><cbc:ID>DE00KOEDER</cbc:ID>');
$koeder = $elErsetze($koeder, '<b:InvoiceLine>', '<b:InvoiceLine><cbc:InvoicedQuantity>99</cbc:InvoicedQuantity><cbc:LineExtensionAmount>1.00</cbc:LineExtensionAmount>');
pruefe($ohneBedingungen($koeder) === $gemischt, 'UBL: Köder unter fremd gebundenem cbc werden nicht gelesen');

$cii = $elCii(['positionen' => [$elPos(19), $elPos(7, 2500, 'Buch', 'Stk.', 3.0)]]);
$vertauscht = strtr($cii, ['xmlns:ram=' => 'xmlns:udt=', 'xmlns:udt=' => 'xmlns:ram=', '<ram:' => '<udt:', '</ram:' => '</udt:',
    '<udt:' => '<ram:', '</udt:' => '</ram:']);
pruefe($ohneBedingungen($vertauscht) === $gemischt, 'CII mit vertauschten Präfixen ram/udt');
$koeder = strtr($cii, ['xmlns:ram=' => 'xmlns:r=', '<ram:' => '<r:', '</ram:' => '</r:']);
$koeder = $elErsetze($koeder, '<rsm:CrossIndustryInvoice ', '<rsm:CrossIndustryInvoice xmlns:ram="urn:fremd" ');
$koeder = $elErsetze($koeder, '<r:ApplicableTradeTax>', '<r:ApplicableTradeTax><ram:BasisAmount>1.00</ram:BasisAmount><ram:CalculatedAmount>0.19</ram:CalculatedAmount>');
$koeder = $elErsetze($koeder, '<r:PayeePartyCreditorFinancialAccount>', '<r:PayeePartyCreditorFinancialAccount><ram:IBANID>DE00KOEDER</ram:IBANID>');
$koeder = $elErsetze($koeder, '<r:SpecifiedTradeProduct>', '<r:SpecifiedTradeProduct><ram:Name>Köder</ram:Name>');
pruefe($ohneBedingungen($koeder) === $gemischt, 'CII: Köder unter fremd gebundenem ram werden nicht gelesen');

// Rechnungskorrektur (Belegart 384): übernehmen, aber vor Doppelzahlung warnen (CII und UBL, auch neben Reverse Charge)
$korr = fn(string $xml): array => ERechnungLeser::lesen($xml)['hinweise'];
$h = $korr($elErsetze($elCii(), '<ram:TypeCode>380</ram:TypeCode>', '<ram:TypeCode>384</ram:TypeCode>'));
pruefe(count($h) === 1 && str_contains($h[0], 'Rechnungskorrektur') && str_contains($h[0], 'doppelt'), 'CII 384: Hinweis auf Doppelzahlung');
$ublText = str_replace("\r", '', (string)file_get_contents(__DIR__ . '/daten/ubl-gemischt.xml'));
$h = $korr($elErsetze($ublText, '<cbc:InvoiceTypeCode>380<', '<cbc:InvoiceTypeCode>384<'));
pruefe(in_array('Rechnungskorrektur', array_map(fn(string $t) => mb_substr($t, 0, 18), $h), true), 'UBL 384: Hinweis');
$h = $korr($elErsetze($elCii(['ust0' => ['grund' => 'reverse', 'paragraf' => '13b'], 'positionen' => [$elPos(0)], 'kaeufer' => ['land' => 'FR'] + $elBeleg()['kaeufer']]),
    '<ram:TypeCode>380</ram:TypeCode>', '<ram:TypeCode>384</ram:TypeCode>'));
pruefe(count($h) === 2, '384 mit Reverse Charge: beide Hinweise');

// Steuerkategorie: 7 und 19 % nur als normale Umsatzsteuer (S)
foreach (['L', 'M', 'E'] as $kategorie) {
    $elAbgelehnt($elErsetze($elCii(), '<ram:CategoryCode>S</ram:CategoryCode>', "<ram:CategoryCode>$kategorie</ram:CategoryCode>"),
        'Steuerkategorie', "Kategorie $kategorie bei 19 %");
}

foreach (['reverse' => 'FR', 'ig' => 'AT', 'par4' => 'DE'] as $grund => $land) {
    $r = ERechnungLeser::lesen($elCii(['ust0' => ['grund' => $grund, 'paragraf' => '22'], 'positionen' => [$elPos(0)],
        'kaeufer' => ['land' => $land] + $elBeleg()['kaeufer']]));
    pruefe($r['steuer'] === [['satz' => 0, 'netto' => 20000, 'ust' => 0]], "ust0-$grund: eine 0-%-Zeile");
    pruefe($grund === 'par4' ? $r['hinweise'] === [] : count($r['hinweise']) === 1 && str_contains($r['hinweise'][0], 'Umsatzsteuer'),
        "ust0-$grund: Hinweis");
}

// Skonto: XRechnung-Schreibweise in den Zahlungsbedingungen
$elTerms = fn(string $text): string => $elErsetze($elCii(), '<ram:DueDateDateTime>', "<ram:Description>$text</ram:Description><ram:DueDateDateTime>");
$r = ERechnungLeser::lesen($elTerms("#SKONTO#TAGE=14#PROZENT=2.00#\n"));
pruefe($r['skonto'] === ['prozent' => 2.0, 'tage' => 14] && $r['bedingungen'] === '#SKONTO#TAGE=14#PROZENT=2.00#', 'Skonto gelesen');
foreach (['zwei Stufen' => "#SKONTO#TAGE=7#PROZENT=3.00#\n#SKONTO#TAGE=14#PROZENT=2.00#",
    'Basisbetrag' => '#SKONTO#TAGE=14#PROZENT=2.00#BASISBETRAG=100.00#',
    'zwei Nachkommastellen' => '#SKONTO#TAGE=14#PROZENT=2.25#'] as $fall => $text) {
    $r = ERechnungLeser::lesen($elTerms($text . "\n"));
    pruefe($r['skonto'] === null && $r['bedingungen'] === $text, "Skonto mit $fall wird nicht übernommen, Text bleibt");
}
$r = ERechnungLeser::lesen($elErsetze($ubl, '<cac:TaxTotal>', "<cac:PaymentTerms><cbc:Note>#SKONTO#TAGE=10#PROZENT=1.5#\n</cbc:Note></cac:PaymentTerms><cac:TaxTotal>"));
pruefe($r['skonto'] === ['prozent' => 1.5, 'tage' => 10], 'UBL: Skonto gelesen');

// Ablehnungen
$elAbgelehnt($elErsetze($elCii(), '<ram:TypeCode>380</ram:TypeCode>', '<ram:TypeCode>381</ram:TypeCode>'), 'Gutschrift', 'CII Belegart 381');
$elAbgelehnt((string)file_get_contents(__DIR__ . '/daten/ubl-gutschrift.xml'), 'Gutschrift', 'UBL CreditNote');
$elAbgelehnt($elErsetze($ubl, 'InvoiceTypeCode>380<', 'InvoiceTypeCode>381<'), 'Gutschrift', 'UBL Belegart 381');
$elAbgelehnt($elErsetze($elCii(), '>EUR</ram:InvoiceCurrencyCode>', '>USD</ram:InvoiceCurrencyCode>'), 'Euro', 'CII in USD');
$elAbgelehnt($elErsetze($ubl, '>EUR</cbc:DocumentCurrencyCode>', '>USD</cbc:DocumentCurrencyCode>'), 'Euro', 'UBL in USD');
$elAbgelehnt($elCii(['positionen' => [$elPos(16)]]), 'Steuersatz', 'Satz 16');
$elAbgelehnt($elErsetze($elCii(), '>19</ram:RateApplicablePercent>', '>7.5</ram:RateApplicablePercent>'), 'Steuersatz', 'Satz 7,5 wird nicht abgeschnitten');
$elAbgelehnt($elErsetze($elCii(), '<ram:DuePayableAmount>', '<ram:TotalPrepaidAmount>50.00</ram:TotalPrepaidAmount><ram:DuePayableAmount>'), 'Anzahlung', 'CII mit Anzahlung');
$elAbgelehnt($elErsetze($ubl, '<cbc:PayableAmount', '<cbc:PrepaidAmount currencyID="EUR">50.00</cbc:PrepaidAmount><cbc:PayableAmount'), 'Anzahlung', 'UBL mit Anzahlung');
$elAbgelehnt($elErsetze($elCii(), '<ram:DuePayableAmount>238.00', '<ram:DuePayableAmount>138.00'), 'Anzahlung', 'Zahlbetrag weicht vom Brutto ab');
$elAbgelehnt($elErsetze($elErsetze($elCii(), '<ram:GrandTotalAmount>238.00', '<ram:GrandTotalAmount>240.00'),
    '<ram:DuePayableAmount>238.00', '<ram:DuePayableAmount>240.00'), 'passen nicht', 'Steuerzeilen passen nicht zum Brutto');
$r = ERechnungLeser::lesen($elErsetze($elErsetze($elCii(), '<ram:GrandTotalAmount>238.00', '<ram:GrandTotalAmount>238.02'),
    '<ram:DuePayableAmount>238.00', '<ram:DuePayableAmount>238.02'));
pruefe($r['brutto'] === 23802, 'Abweichung von 2 Cent wird hingenommen');
$elAbgelehnt($elErsetze($elCii(), '>200.00</ram:BasisAmount>', '>2,00</ram:BasisAmount>'), 'Betrag', 'Unlesbarer Betrag wird nicht zu 0');
$elAbgelehnt($elCii(['positionen' => [$elPos(19, -10000)]]), 'Gutschrift', 'Negativer Gesamtbetrag');
try {
    ERechnungLeser::lesen($elCii(['positionen' => [$elPos(19), $elPos(7, -100)]]));
    pruefe(false, 'Negative Steuerzeile (kein Fehler)');
} catch (ERechnungAbgelehnt $e) {
    pruefe(str_contains($e->getMessage(), 'negative Steuerzeile') && !str_contains($e->getMessage(), 'Gutschrift'),
        'Negative Steuerzeile heißt nicht Gutschrift – ' . $e->getMessage());
}

// Keine E-Rechnung
pruefe(ERechnungLeser::lesen('') === null && ERechnungLeser::lesen('Hallo Welt') === null, 'Text: null');
pruefe(ERechnungLeser::lesen('<bestellung><nr>1</nr></bestellung>') === null && ERechnungLeser::lesen('<kaputt') === null, 'Beliebiges XML: null');
pruefe(ERechnungLeser::lesen((string)preg_replace('~<ram:BasisAmount>[^<]*</ram:BasisAmount>~', '', $elCii())) === null, 'CII ohne Basisbeträge (MINIMUM): null');

pruefe(ERechnungLeser::lesen('<!DOCTYPE html><html></html>') === null
    && ERechnungLeser::lesen('<!DOCTYPE x [<!ENTITY a "b">]><x>&a;</x>') === null, 'Fremde Datei mit DOCTYPE: null');
$elAbgelehnt($elErsetze($elCii(), '<ram:DuePayableAmount>238.00</ram:DuePayableAmount>', ''), 'Betrag', 'Fehlender Zahlbetrag');

// Schreibweisen der Datei
$ohne = (string)preg_replace('~^<\?xml[^>]*\?>\s*~', '', $elCii());
pruefe(ERechnungLeser::lesen($ohne)['nummer'] === 'RE-0001-2026', 'XML ohne Deklaration');
pruefe(ERechnungLeser::lesen("\xEF\xBB\xBF" . $elCii())['nummer'] === 'RE-0001-2026', 'XML mit BOM');
pruefe(ERechnungLeser::lesen("\xEF\xBB\xBF" . $ohne)['nummer'] === 'RE-0001-2026', 'XML mit BOM ohne Deklaration');
$elAbgelehnt($elErsetze($elCii(), '<rsm:CrossIndustryInvoice', '<!DOCTYPE rsm:CrossIndustryInvoice [<!ENTITY a "b">]><rsm:CrossIndustryInvoice'), 'DOCTYPE', 'DOCTYPE wird abgelehnt');
pruefe(ERechnungLeser::lesen((string)mb_convert_encoding('<!DOCTYPE x [<!ENTITY a "b">]><x>&a;</x>', 'UTF-16LE', 'UTF-8')) === null, 'UTF-16 wird nicht gelesen');

// ---------- ZUGFeRD: PDF mit eingebettetem XML ----------
$elStrom = fn(string $daten, string $eol = "\n"): string => "<< /Length " . strlen($daten) . " >>\nstream$eol$daten\nendstream";
$elPdf = function (array $objekte, string $trailer = '<< /Root 1 0 R >>'): string {
    $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
    foreach ($objekte as $i => $o) {
        $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n";
    }
    return $pdf . "trailer\n$trailer\n%%EOF\n";
};
// Liest und sammelt Warnungen, die nicht mit @ unterdrückt sind
$elStill = function (string $inhalt): array {
    $warnungen = [];
    set_error_handler(function (int $nr, string $text) use (&$warnungen): bool {
        if (error_reporting() & $nr) {
            $warnungen[] = $text;
        }
        return true;
    });
    try {
        $ergebnis = ERechnungLeser::lesen($inhalt);
    } finally {
        restore_error_handler();
    }
    return [$ergebnis, $warnungen];
};
$xml = $elCii();
$soll = ERechnungLeser::lesen($xml);
$gepackt = $elStrom((string)gzcompress($xml));

pruefe($elStill($elPdf(['<< /Type /Catalog >>', $gepackt])) === [$soll, []], 'PDF: gepackter Stream liefert dasselbe wie das XML');
pruefe($elStill($elPdf([$elStrom($xml)])) === [$soll, []], 'PDF: ungepackter Stream');
pruefe($elStill($elPdf([$elStrom((string)gzcompress($xml), "\r\n")])) === [$soll, []], 'PDF: stream mit CRLF');
$davor = [
    '<< /Title (Upstream and stream) >>',
    "<< /T (stream\n) >>",
    $elStrom("\xFF\xD8\xFF\xE0" . str_repeat("\0stream\x01", 50)),
    $elStrom('<?xpacket begin=""?><x:xmpmeta xmlns:x="adobe:ns:meta/">CrossIndustryInvoice</x:xmpmeta>'),
    $elStrom((string)gzcompress('BT (Rechnung) Tj ET')),
];
pruefe($elStill($elPdf([...$davor, $gepackt])) === [$soll, []], 'PDF: andere Streams und das Wort „stream“ davor stören nicht');

// Jede Packstufe, auch ungepackt gespeichert (Stufe 0), mit und ohne BOM
foreach ([0, 1, 9] as $stufe) {
    pruefe($elStill($elPdf([$elStrom((string)gzcompress("\xEF\xBB\xBF" . $xml, $stufe))])) === [$soll, []], "PDF: XML mit BOM, Packstufe $stufe");
}

pruefe($elStill($elPdf(['<< /Type /Catalog >>', $elStrom((string)gzcompress('BT ET'))])) === [null, []], 'PDF ohne XML: null');
pruefe($elStill('%PDF-1.4') === [null, []] && $elStill("%PDF-1.4\nstream\n") === [null, []], 'PDF ohne Stream-Ende: null');
pruefe($elStill($elPdf([$elStrom("\x78\x9C" . str_repeat("\xAB", 100))])) === [null, []], 'PDF mit kaputtem Stream: null, ohne Warnung');
pruefe($elStill($elPdf([$elStrom(substr((string)gzcompress($xml), 0, 200))])) === [null, []], 'PDF mit abgeschnittenem Stream: null, ohne Warnung');
pruefe($elStill($elPdf([$elStrom("\x78"), $elStrom(''), $gepackt])) === [$soll, []], 'PDF: leere und zu kurze Streams werden übergangen');
pruefe($elStill($elPdf([$gepackt], '<< /Root 1 0 R /Encrypt 9 0 R >>')) === [null, []], 'Verschlüsseltes PDF: null');
pruefe($elStill($elPdf([$elStrom((string)gzcompress($elPdf([$gepackt])))])) === [null, []], 'PDF im PDF wird nicht geöffnet');
pruefe($elStill($elPdf([$elStrom((string)gzcompress((string)file_get_contents(__DIR__ . '/daten/ubl-gemischt.xml')))])) === [null, []], 'PDF mit UBL ist kein ZUGFeRD: null');
pruefe($elStill($elPdf([$elStrom((string)gzcompress('<!-- ' . str_repeat('x', 6 * 1048576) . ' -->' . $ohne))])) === [null, []], 'Stream über 5 MB entpackt: null, ohne Warnung');
$elAbgelehnt($elPdf([$elStrom((string)gzcompress($elErsetze($elCii(), '<ram:TypeCode>380</ram:TypeCode>', '<ram:TypeCode>381</ram:TypeCode>')))]), 'Gutschrift', 'PDF mit Gutschrift');
$elAbgelehnt($elPdf([$elStrom((string)gzcompress($elErsetze($elCii(), '<rsm:CrossIndustryInvoice', '<!DOCTYPE rsm:CrossIndustryInvoice []><rsm:CrossIndustryInvoice')))]), 'DOCTYPE', 'PDF mit DOCTYPE im XML');

// Entpack-Bomben: Speicher und Laufzeit bleiben begrenzt
foreach (['Nullen' => str_repeat("\0", 8 * 1048576), 'XML-Anfang' => '<' . str_repeat(' ', 8 * 1048576),
    'XML knapp unter der Grenze' => '<a>CrossIndustryInvoice' . str_repeat(' ', 4 * 1048576)] as $fall => $inhalt) {
    $bombe = $elPdf(array_fill(0, 600, $elStrom((string)gzcompress($inhalt, 9))));
    memory_reset_peak_usage();
    $vorher = memory_get_usage();
    $start = microtime(true);
    $ergebnis = $elStill($bombe);
    pruefe($ergebnis === [null, []] && microtime(true) - $start < 5 && memory_get_peak_usage() - $vorher < 40 * 1048576,
        "Viele große Streams ($fall): begrenzt (" . round(microtime(true) - $start, 2) . ' s, ' . round((memory_get_peak_usage() - $vorher) / 1048576) . ' MB)');
}
$start = microtime(true);
pruefe($elStill($elPdf(array_fill(0, 100000, $elStrom((string)gzcompress('a'))))) === [null, []] && microtime(true) - $start < 5, 'Sehr viele kleine Streams: begrenzt');

// ---------- MIME-Typ ----------
foreach (['mit Deklaration' => $xml, 'ohne Deklaration' => $ohne, 'mit BOM' => "\xEF\xBB\xBF" . $xml, 'mit BOM ohne Deklaration' => "\xEF\xBB\xBF" . $ohne,
    'UBL ohne Deklaration' => (string)preg_replace('~^<\?xml[^>]*\?>\s*~', '', $ubl), 'mit Kommentar am Anfang' => "<!-- a -->\n" . $ohne] as $fall => $inhalt) {
    pruefe(Archiv::mimeTyp($inhalt, 'Rechnung.XML') === 'application/xml', "mimeTyp: XML $fall");
}
pruefe(Archiv::mimeTyp($ohne, 'rechnung.txt') === 'text/plain', 'mimeTyp: andere Endung bleibt wie bisher');
foreach (['Text' => 'Hallo', 'HTML' => '<html><body>x</body></html>', 'PHP' => '<?php echo 1;', 'SVG' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>'] as $fall => $inhalt) {
    pruefe(Archiv::mimeTyp($inhalt, 'x.xml') !== 'application/xml', "mimeTyp: $fall mit Endung .xml gilt nicht als XML");
}

// ---------- Speichern als Eingangsrechnungsdatei ----------
$elOrdner = sys_get_temp_dir() . '/kbs-er-leser-test-' . getmypid();
EingangsrechnungDateien::setzeBasis($elOrdner);
$pdo = Db::get();
[$elOrg, $elAdmin] = testOrg($pdo, 'erxml', 'euer');
$elDateien = new EingangsrechnungDateien($pdo, $elOrg);
pruefe(EingangsrechnungDateien::istXml('application/xml') && EingangsrechnungDateien::istXml('text/xml') && !EingangsrechnungDateien::istXml('application/pdf'), 'istXml');
pruefe(!isset(EingangsrechnungDateien::TYPEN['application/xml']) && !isset(EingangsrechnungDateien::TYPEN['text/xml']), 'XML steht nicht in der KI-Liste');
foreach (['mit' => $xml, 'ohne' => $ohne] as $fall => $inhalt) {
    $id = $elDateien->speichern($elAdmin, $inhalt, 'rechnung.xml');
    pruefe($elDateien->info($id)['mime'] === 'application/xml' && $elDateien->lesen($id)['inhalt'] === $inhalt, "E-Rechnung $fall Deklaration gespeichert");
}
$id = $elDateien->speichern($elAdmin, (string)file_get_contents(__DIR__ . '/daten/ubl-gutschrift.xml'), 'gutschrift.xml');
pruefe($elDateien->info($id) !== null, 'Nicht übernehmbare E-Rechnung wird trotzdem gespeichert');
erwarteFehler(fn() => $elDateien->speichern($elAdmin, '<?xml version="1.0"?><bestellung/>', 'bestellung.xml'), 'PDF, Bild oder E-Rechnung', 'Fremdes XML abgelehnt');
erwarteFehler(fn() => $elDateien->speichern($elAdmin, '<kaputt', 'kaputt.xml'), 'PDF, Bild oder E-Rechnung', 'Kaputtes XML abgelehnt');
pruefe(count(glob("$elOrdner/$elOrg/*.bin") ?: []) === 3, 'Abgelehnte Dateien liegen nicht auf der Platte');

// XML startet keinen KI-Workflow
erwarteFehler(fn() => (new WorkflowRechnungHochladen($pdo, $elOrg))->ausloesen($id, $elAdmin), 'XML', 'Workflow weist XML ab');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $elOrg")->fetchColumn() === 0, 'Dabei entsteht kein Lauf');
EingangsrechnungDateien::dateienDerOrganisationLoeschen($elOrg);
@rmdir($elOrdner);
EingangsrechnungDateien::setzeBasis(null);

// ---------- Kosten beim Parsen: Form des XML begrenzt ----------
$elMessen = function (string $inhalt) use ($elStill): array {
    $start = microtime(true);
    $ergebnis = $elStill($inhalt);
    return [$ergebnis, microtime(true) - $start];
};
$attribute = implode('', array_map(fn(int $i): string => " a$i=\"\"", range(1, 80000)));
$namensraeume = str_repeat('<a ' . implode(' ', array_map(fn(int $i): string => "xmlns:n$i=\"u\"", range(1, 150))) . '>', 200);
foreach ([
    'viele Attribute an einem Element' => '<a x="CrossIndustryInvoice"' . $attribute . '/>',
    'Attribute mit einfachen Anführungszeichen und Umbrüchen' => '<a x="CrossIndustryInvoice"' . strtr($attribute, ['=""' => "\n= ''"]) . '/>',
    'sehr viele Elemente' => '<a>CrossIndustryInvoice' . str_repeat('<b/>', 1300000) . '</a>',
    'sehr viele verschiedene Präfixe' => $namensraeume . 'CrossIndustryInvoice' . str_repeat('<b/>', 100000) . str_repeat('</a>', 200),
    // Wenige Präfixe, aber auf jeder Ebene erneut deklariert: Die Kosten entstehen durch die Verschachtelung
    'tief verschachtelte Namensräume' => str_repeat('<a ' . implode(' ', array_map(fn(int $i): string => "xmlns:n$i=\"u\"", range(1, 40))) . '>', 250)
        . 'CrossIndustryInvoice' . str_repeat('<b/>', 400000) . str_repeat('</a>', 250),
    'Verschachtelung hinter Kommentar und CDATA' => '<a><!-- </a> --><![CDATA[</a>]]>' . str_repeat('<a xmlns:n="u" xmlns:m="u">', 200)
        . 'CrossIndustryInvoice' . str_repeat('</a>', 201),
    'UTF-7 versteckt die Form' => '<?xml version="1.0" encoding="UTF-7"?><a>CrossIndustryInvoice</a>',
] as $fall => $inhalt) {
    [$direkt, $zeitDirekt] = $elMessen($inhalt);
    [$imPdf, $zeitPdf] = $elMessen($elPdf(array_fill(0, 40, $elStrom((string)gzcompress($inhalt)))));
    pruefe($direkt === [null, []] && $imPdf === [null, []] && $zeitDirekt < 2 && $zeitPdf < 5,
        "Parsen begrenzt: $fall (" . round($zeitDirekt, 2) . ' s, als PDF ' . round($zeitPdf, 2) . ' s)');
}
$gross = $elCii(['positionen' => array_map(fn(int $i): array => $elPos(19, 100, "Pos $i"), range(1, 2000))]);
pruefe(count($elStill($gross)[0]['positionen'] ?? []) === 2000 && $elStill($elPdf([$elStrom((string)gzcompress($gross))]))[0] !== null,
    'Große echte Rechnung mit 2.000 Positionen wird gelesen');
// Manche Programme deklarieren den Namensraum an jedem Element neu (nebeneinander, nicht verschachtelt)
$position = substr($ubl, (int)strpos($ubl, '<cac:InvoiceLine>'), (int)strpos($ubl, '</cac:InvoiceLine>') + 18 - (int)strpos($ubl, '<cac:InvoiceLine>'));
$viele = $elErsetze($ubl, $position, str_repeat($position, 200));
foreach (['cac' => 'CommonAggregateComponents-2', 'cbc' => 'CommonBasicComponents-2'] as $kurz => $teil) {
    $viele = (string)preg_replace("~<$kurz:\\w+~", "\$0 xmlns:$kurz=\"urn:oasis:names:specification:ubl:schema:xsd:$teil\"", $viele);
}
$r = $elStill($viele)[0];
pruefe(substr_count($viele, 'xmlns') > 2000 && count($r['positionen'] ?? []) > 200, 'UBL mit xmlns an jedem Element und über 200 Positionen wird gelesen');
pruefe((ERechnungLeser::lesen((string)str_replace('encoding="UTF-8"', 'encoding="utf8"', $xml))['nummer'] ?? '') === 'RE-0001-2026', 'encoding="utf8" wird gelesen');
pruefe(ERechnungLeser::lesen((string)str_replace('encoding="UTF-8"', "encoding='iso-8859-1'", $xml))['nummer'] === 'RE-0001-2026', 'ISO-8859-1 bleibt lesbar');

// ---------- Archiv: XML ohne Deklaration bleibt als Text durchsuchbar ----------
pruefe(str_contains((string)WissenText::auslesen('<liste><name>Muster</name></liste>', 'application/xml', 'liste.xml'), 'Muster'), 'XML ohne Deklaration: Text wie bisher');
pruefe(WissenText::auslesen('<?xml version="1.0"?><liste/>', 'application/xml', 'liste.xml') === null, 'XML mit Deklaration: wie bisher kein Text');

// Lastschrifteinzug (Zahlungsart 59 oder 49): deutlicher Hinweis vorn, damit nicht zusätzlich überwiesen wird
foreach (['59', '49'] as $code) {
    $r = ERechnungLeser::lesen($elErsetze($elCii(), '<ram:TypeCode>58</ram:TypeCode>', "<ram:TypeCode>{$code}</ram:TypeCode>"));
    pruefe(str_contains($r['hinweise'][0] ?? '', 'Lastschrift eingezogen'), "Zahlungsart {$code}: Hinweis Lastschrift");
}
