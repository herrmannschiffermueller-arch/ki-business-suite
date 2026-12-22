<?php
// E-Rechnung, XML-Erzeuger (CII), ohne Datenbank
$pos = fn(int $satz, int $preis = 10000): array => ['text' => 'Leistung', 'menge' => 1.0, 'einheit' => 'Std.', 'einzelpreis' => $preis, 'ust_satz' => $satz];
$beleg = fn(array $x = []): array => array_replace([
    'nummer' => 'RE-0001-2026', 'art' => 'rechnung', 'datum' => '2026-12-22', 'faellig_am' => '2027-01-05', 'leistung_von' => '2026-12-01', 'leistung_bis' => '2026-12-15',
    'referenz' => '', 'leitweg_id' => '', 'kleinunternehmer' => false, 'ust0' => ['grund' => '', 'paragraf' => ''], 'bezug' => null, 'positionen' => [$pos(19)],
    'verkaeufer' => ['name' => 'Muster GmbH', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'land' => 'DE', 'ust_id' => 'DE123456789', 'steuernummer' => '123/456/78901',
        'kontakt' => 'Erika Muster', 'telefon' => '09861 1234', 'email' => 'info@muster.test', 'iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'handelsregister' => 'HRB 1'],
    'kaeufer' => ['name' => 'Kunde AG', 'zusatz' => '', 'strasse' => 'Platz 2', 'plz' => '10115', 'ort' => 'Berlin', 'land' => 'DE', 'ust_id' => 'DE987654321', 'email' => 'rechnung@kunde.test'],
], $x);
$lade = function (string $xml): DOMXPath {
    $d = new DOMDocument();
    pruefe($d->loadXML($xml, LIBXML_NONET) === true, 'XML ist wohlgeformt');
    $x = new DOMXPath($d);
    $x->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
    $x->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
    return $x;
};
$alle = fn(DOMXPath $x, string $q): array => array_map(fn($n) => $n->nodeValue, iterator_to_array($x->query($q)));
$wert = fn(DOMXPath $x, string $q): string => (string)($alle($x, $q)[0] ?? '');

$x = $lade(ERechnungXml::erzeugen($beleg(['positionen' => [
    ['text' => "A & <B> \"C\"\x07\nZeile 2", 'menge' => 1.5, 'einheit' => 'Std.', 'einzelpreis' => 3333, 'ust_satz' => 19],
    ['text' => 'Rabatt', 'menge' => 1.0, 'einheit' => 'pauschal', 'einzelpreis' => -500, 'ust_satz' => 19]]])));
pruefe($wert($x, '//ram:GrandTotalAmount') === '53.55', 'Brutto wie in KBS: 45,00 netto + 8,55 USt');
pruefe($alle($x, '//ram:NetPriceProductTradePrice/ram:ChargeAmount') === ['33.33', '5.00'], 'Keine negativen Einzelpreise');
pruefe($alle($x, '//ram:BilledQuantity') === ['1.5', '-1'], 'Vorzeichen auf der Menge');
pruefe($alle($x, '//ram:BilledQuantity/@unitCode') === ['HUR', 'LS'], 'Einheitencodes');
pruefe($wert($x, '//ram:SpecifiedTradeProduct/ram:Name') === "A & <B> \"C\"\nZeile 2", 'Sonderzeichen bleiben, Steuerzeichen fallen weg');
pruefe($wert($x, '//ram:BuyerReference') === 'RE-0001-2026', 'Referenz ersatzweise die Nummer');
pruefe($wert($x, '//ram:TypeCode') === '380', 'Rechnung als 380');
pruefe($wert($x, '//ram:GuidelineSpecifiedDocumentContextParameter/ram:ID') === 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0', 'Spezifikationskennung XRechnung');
pruefe($alle($x, '//ram:URIUniversalCommunication/ram:URIID/@schemeID') === ['EM', 'EM'], 'Elektronische Adressen als E-Mail');
pruefe($wert($x, '//ram:PayeePartyCreditorFinancialAccount/ram:IBANID') === 'DE89370400440532013000', 'IBAN');
pruefe($wert($x, '//ram:BillingSpecifiedPeriod/ram:StartDateTime/*') === '20261201' && $wert($x, '//ram:BillingSpecifiedPeriod/ram:EndDateTime/*') === '20261215', 'Leistungszeitraum');
$x = $lade(ERechnungXml::erzeugen($beleg(['leistung_bis' => null])));
pruefe($wert($x, '//ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/*') === '20261201' && $alle($x, '//ram:BillingSpecifiedPeriod') === [], 'Einzelner Leistungstag');
$x = $lade(ERechnungXml::erzeugen($beleg(['leistung_von' => null, 'leistung_bis' => null])));
pruefe($wert($x, '//ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/*') === '20261222', 'Ohne Leistungsangabe das Rechnungsdatum');

pruefe($wert($lade(ERechnungXml::erzeugen($beleg(['referenz' => 'B-7']))), '//ram:BuyerReference') === 'B-7', 'Eingegebene Referenz');
pruefe($wert($lade(ERechnungXml::erzeugen($beleg(['leitweg_id' => '991-1', 'referenz' => 'B-7']))), '//ram:BuyerReference') === '991-1', 'Leitweg-ID geht vor');
$x = $lade(ERechnungXml::erzeugen($beleg(['art' => 'storno', 'bezug' => ['nummer' => 'RE-0001-2026', 'datum' => '2026-12-01']])));
pruefe($wert($x, '//ram:TypeCode') === '381' && $wert($x, '//ram:InvoiceReferencedDocument/ram:IssuerAssignedID') === 'RE-0001-2026', 'Storno als 381 mit Bezug');

erwarteFehler(fn() => ERechnungXml::erzeugen($beleg(['ust0' => ['grund' => 'nicht_steuerbar', 'paragraf' => ''], 'positionen' => [$pos(19), $pos(0)]])),
    'nicht steuerbar', 'Nicht steuerbar lässt sich nicht mischen');
erwarteFehler(fn() => ERechnungXml::erzeugen($beleg(['positionen' => [$pos(0)]])), '0 %', '0 % ohne Grund wird abgelehnt');
foreach (['par4' => 'E', 'reverse' => 'AE', 'ig' => 'K', 'ausfuhr' => 'G', 'nicht_steuerbar' => 'O'] as $grund => $kat) {
    $x = $lade(ERechnungXml::erzeugen($beleg(['ust0' => ['grund' => $grund, 'paragraf' => '22'], 'positionen' => [$pos(0)]])));
    pruefe($alle($x, '//ram:ApplicableTradeTax/ram:CategoryCode') === [$kat, $kat] && $wert($x, '//ram:ExemptionReason') !== '', "0 %: $grund ist $kat mit Begründung");
    if ($grund === 'par4') {
        pruefe($wert($x, '//ram:ExemptionReason') === 'Steuerfrei nach § 4 Nr. 22 UStG', 'Nummer in der Begründung');
    }
    if ($grund === 'nicht_steuerbar') {
        pruefe($alle($x, '//ram:IncludedSupplyChainTradeLineItem//ram:RateApplicablePercent') === [] && $alle($x, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent') === ['0']
            && $alle($x, '//ram:SpecifiedTaxRegistration/ram:ID/@schemeID') === ['FC'], 'Kategorie O: Satz 0 nur in der Zusammenfassung (BR-DE-14), ohne USt-IdNr.');
    }
    if ($grund === 'ig') {
        pruefe($wert($x, '//ram:ShipToTradeParty//ram:CountryID') === 'DE', 'Innergemeinschaftlich mit Bestimmungsland');
    }
}
$x = $lade(ERechnungXml::erzeugen($beleg(['kleinunternehmer' => true, 'positionen' => [$pos(0)]])));
pruefe($wert($x, '//ram:ExemptionReason') === 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', 'Kleinunternehmer');

// Ohne USt-IdNr. und Handelsregister braucht der Verkäufer eine andere Kennung (BR-CO-26)
$ohneHr = ['handelsregister' => '', 'ust_id' => ''] + $beleg()['verkaeufer'];
pruefe($alle($lade(ERechnungXml::erzeugen($beleg(['verkaeufer' => $ohneHr]))), '//ram:SellerTradeParty/ram:ID') === ['123/456/78901'], 'Verkäuferkennung: Steuernummer');
$nurUstId = ['handelsregister' => '', 'steuernummer' => ''] + $beleg()['verkaeufer'];
$o = ['ust0' => ['grund' => 'nicht_steuerbar', 'paragraf' => ''], 'positionen' => [$pos(0)]];
pruefe($alle($lade(ERechnungXml::erzeugen($beleg($o + ['verkaeufer' => $nurUstId]))), '//ram:SellerTradeParty/ram:ID') === ['DE123456789'], 'Nicht steuerbar ohne Steuernummer: Kennung trotzdem vorhanden');
pruefe($alle($lade(ERechnungXml::erzeugen($beleg())), '//ram:SellerTradeParty/ram:ID') === [], 'Mit Handelsregister keine zusätzliche Kennung');

foreach (['Std.' => 'HUR', 'Tage' => 'DAY', 'Monate' => 'MON', 'Stk.' => 'H87', 'Stück' => 'H87', 'pauschal' => 'LS', 'km' => 'KMT', 'kg' => 'KGM', 'Lektion' => 'C62'] as $text => $code) {
    pruefe(ERechnungXml::einheit($text) === $code, "Einheit $text");
}
foreach (['' => 'DE', 'Deutschland' => 'DE', 'Deutschland – Bayern' => 'DE', 'Schweiz – Zug' => 'CH', 'Österreich' => 'AT', 'USA' => 'US', 'Atlantis' => null,
    'DE' => 'DE', 'at' => 'AT', 'deutschland' => 'DE', 'ÖSTERREICH' => 'AT', 'Germany' => 'DE', 'D' => 'DE', 'XX' => null] as $land => $iso) {
    pruefe(Laender::iso($land) === $iso, "ISO zu „{$land}“");
}
