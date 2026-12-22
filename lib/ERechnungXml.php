<?php
declare(strict_types=1);

/**
 * XRechnung in der Schreibweise CII (UN/CEFACT Cross Industry Invoice). Reine Funktion ohne Datenbank: aus einem Beleg
 * (Aufbau siehe erzeugen()) wird die XML-Datei. Beträge in Cent, Länder als ISO-Code, Gutschrift und Storno mit positiven
 * Positionen.
 */
final class ERechnungXml
{
    public const SPEZIFIKATION = 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0';
    public const PROZESS = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

    private const NS_RSM = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
    private const NS_RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
    private const NS_UDT = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';
    private const NS_QDT = 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100';

    /** Grund für 0 % => [Steuerkategorie, Begründung]. */
    private const UST0 = [
        'par4' => ['E', 'Steuerfrei nach § 4 Nr. {paragraf} UStG'],
        'reverse' => ['AE', 'Steuerschuldnerschaft des Leistungsempfängers (§ 13b UStG)'],
        'ig' => ['K', 'Steuerfreie innergemeinschaftliche Lieferung'],
        'ausfuhr' => ['G', 'Steuerfreie Ausfuhrlieferung'],
        'nicht_steuerbar' => ['O', 'Nicht steuerbarer Umsatz'],
    ];

    /** Begründung für 0 % zum gewählten Grund (auch für das PDF); ohne Grund null. */
    public static function ust0Text(string $grund, string $paragraf): ?string
    {
        return isset(self::UST0[$grund]) ? str_replace('{paragraf}', trim($paragraf), self::UST0[$grund][1]) : null;
    }

    /** UN/ECE-Einheitencode zur frei eingegebenen Einheit. */
    public static function einheit(string $text): string
    {
        return match (rtrim(mb_strtolower(trim($text)), '.')) {
            'std', 'stunde', 'stunden' => 'HUR',
            'tag', 'tage' => 'DAY',
            'monat', 'monate' => 'MON',
            'stk', 'stück' => 'H87',
            'pauschal' => 'LS',
            'km' => 'KMT',
            'kg' => 'KGM',
            default => 'C62',
        };
    }

    /**
     * @param array $beleg nummer, art (rechnung|gutschrift|storno), datum, faellig_am, leistung_von, leistung_bis, referenz,
     *   leitweg_id, kleinunternehmer, ust0 [grund, paragraf], bezug null|[nummer, datum],
     *   positionen [[text, menge, einheit, einzelpreis, ust_satz]],
     *   verkaeufer [name, strasse, plz, ort, land, ust_id, steuernummer, kontakt, telefon, email, iban, bic, handelsregister],
     *   kaeufer [name, zusatz, strasse, plz, ort, land, ust_id, email]
     */
    public static function erzeugen(array $beleg): string
    {
        $zeilen = [];
        $steuern = []; // "Kategorie|Satz" => [kategorie, satz, grund, netto]
        foreach ($beleg['positionen'] as $p) {
            $satz = (int)$p['ust_satz'];
            [$kategorie, $grund] = self::kategorie($beleg, $satz);
            $menge = (float)$p['menge'];
            $preis = (int)$p['einzelpreis'];
            $netto = (int)round($menge * $preis);
            // Negative Einzelpreise sind nicht erlaubt: Das Vorzeichen wandert auf die Menge
            if ($preis < 0) {
                $preis = -$preis;
                $menge = -$menge;
            }
            $zeilen[] = ['text' => (string)$p['text'], 'menge' => $menge, 'einheit' => self::einheit((string)$p['einheit']), 'preis' => $preis,
                'netto' => $netto, 'kategorie' => $kategorie, 'satz' => $satz];
            $schluessel = $kategorie . '|' . $satz;
            $steuern[$schluessel] ??= ['kategorie' => $kategorie, 'satz' => $satz, 'grund' => $grund, 'netto' => 0];
            $steuern[$schluessel]['netto'] += $netto;
        }
        $kategorien = array_column($steuern, 'kategorie');
        if (in_array('O', $kategorien, true) && count($steuern) > 1) {
            throw new EingabeFehler('Eine E-Rechnung kann nicht steuerbare und andere Umsätze nicht mischen – bitte zwei Rechnungen erstellen.');
        }
        $netto = array_sum(array_column($zeilen, 'netto'));
        $ust = 0;
        foreach ($steuern as &$s) {
            $s['ust'] = (int)round($s['netto'] * $s['satz'] / 100, 0, PHP_ROUND_HALF_UP);
            $ust += $s['ust'];
        }
        unset($s);

        $w = new XMLWriter();
        $w->openMemory();
        $w->setIndent(true);
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement('rsm:CrossIndustryInvoice');
        foreach (['rsm' => self::NS_RSM, 'ram' => self::NS_RAM, 'udt' => self::NS_UDT, 'qdt' => self::NS_QDT] as $kurz => $ns) {
            $w->writeAttribute('xmlns:' . $kurz, $ns);
        }

        $w->startElement('rsm:ExchangedDocumentContext');
        $w->startElement('ram:BusinessProcessSpecifiedDocumentContextParameter');
        self::el($w, 'ram:ID', self::PROZESS);
        $w->endElement();
        $w->startElement('ram:GuidelineSpecifiedDocumentContextParameter');
        self::el($w, 'ram:ID', self::SPEZIFIKATION);
        $w->endElement();
        $w->endElement();

        $w->startElement('rsm:ExchangedDocument');
        self::el($w, 'ram:ID', (string)$beleg['nummer']);
        self::el($w, 'ram:TypeCode', $beleg['art'] === 'rechnung' ? '380' : '381');
        self::datum($w, 'ram:IssueDateTime', (string)$beleg['datum']);
        $w->endElement();

        $w->startElement('rsm:SupplyChainTradeTransaction');
        foreach ($zeilen as $i => $z) {
            self::zeile($w, $i + 1, $z);
        }

        $w->startElement('ram:ApplicableHeaderTradeAgreement');
        $referenz = trim((string)$beleg['leitweg_id']) ?: (trim((string)$beleg['referenz']) ?: (string)$beleg['nummer']);
        self::el($w, 'ram:BuyerReference', $referenz);
        // Nicht steuerbare Umsätze dürfen keine Umsatzsteuer-Identnummern tragen
        $ohneUstId = in_array('O', $kategorien, true);
        self::verkaeufer($w, $beleg['verkaeufer'], $ohneUstId);
        self::kaeufer($w, $beleg['kaeufer'], $ohneUstId);
        $w->endElement();

        $w->startElement('ram:ApplicableHeaderTradeDelivery');
        if (in_array('K', $kategorien, true)) {
            $w->startElement('ram:ShipToTradeParty');
            self::anschrift($w, $beleg['kaeufer']);
            $w->endElement();
        }
        $von = (string)($beleg['leistung_von'] ?? '');
        $bis = (string)($beleg['leistung_bis'] ?? '');
        $zeitraum = $von !== '' && $bis !== '' && $bis !== $von;
        if (!$zeitraum) {
            $w->startElement('ram:ActualDeliverySupplyChainEvent');
            self::datum($w, 'ram:OccurrenceDateTime', $von !== '' ? $von : (string)$beleg['datum']);
            $w->endElement();
        }
        $w->endElement();

        $w->startElement('ram:ApplicableHeaderTradeSettlement');
        self::el($w, 'ram:PaymentReference', (string)$beleg['nummer']);
        self::el($w, 'ram:InvoiceCurrencyCode', 'EUR');
        $v = $beleg['verkaeufer'];
        $w->startElement('ram:SpecifiedTradeSettlementPaymentMeans');
        self::el($w, 'ram:TypeCode', '58');
        $w->startElement('ram:PayeePartyCreditorFinancialAccount');
        self::el($w, 'ram:IBANID', (string)$v['iban']);
        $w->endElement();
        if (trim((string)$v['bic']) !== '') {
            $w->startElement('ram:PayeeSpecifiedCreditorFinancialInstitution');
            self::el($w, 'ram:BICID', (string)$v['bic']);
            $w->endElement();
        }
        $w->endElement();
        foreach ($steuern as $s) {
            $w->startElement('ram:ApplicableTradeTax');
            self::el($w, 'ram:CalculatedAmount', self::betrag($s['ust']));
            self::el($w, 'ram:TypeCode', 'VAT');
            if ($s['grund'] !== '') {
                self::el($w, 'ram:ExemptionReason', $s['grund']);
            }
            self::el($w, 'ram:BasisAmount', self::betrag($s['netto']));
            self::el($w, 'ram:CategoryCode', $s['kategorie']);
            // XRechnung verlangt den Satz auch bei „nicht steuerbar“ (BR-DE-14); an der Position darf er dort nicht stehen
            self::el($w, 'ram:RateApplicablePercent', (string)$s['satz']);
            $w->endElement();
        }
        if ($zeitraum) {
            $w->startElement('ram:BillingSpecifiedPeriod');
            self::datum($w, 'ram:StartDateTime', $von);
            self::datum($w, 'ram:EndDateTime', $bis);
            $w->endElement();
        }
        $w->startElement('ram:SpecifiedTradePaymentTerms');
        if ($beleg['art'] === 'rechnung') {
            self::datum($w, 'ram:DueDateDateTime', (string)$beleg['faellig_am']);
        } else {
            self::el($w, 'ram:Description', ($beleg['art'] === 'storno' ? 'Stornorechnung' : 'Gutschrift') . ' zur genannten Rechnung.');
        }
        $w->endElement();
        $w->startElement('ram:SpecifiedTradeSettlementHeaderMonetarySummation');
        self::el($w, 'ram:LineTotalAmount', self::betrag($netto));
        self::el($w, 'ram:TaxBasisTotalAmount', self::betrag($netto));
        self::el($w, 'ram:TaxTotalAmount', self::betrag($ust), ['currencyID' => 'EUR']);
        self::el($w, 'ram:GrandTotalAmount', self::betrag($netto + $ust));
        self::el($w, 'ram:DuePayableAmount', self::betrag($netto + $ust));
        $w->endElement();
        if ($beleg['bezug'] !== null) {
            $w->startElement('ram:InvoiceReferencedDocument');
            self::el($w, 'ram:IssuerAssignedID', (string)$beleg['bezug']['nummer']);
            $w->startElement('ram:FormattedIssueDateTime');
            self::el($w, 'qdt:DateTimeString', str_replace('-', '', (string)$beleg['bezug']['datum']), ['format' => '102']);
            $w->endElement();
            $w->endElement();
        }
        $w->endElement(); // Settlement

        $w->endElement(); // Transaction
        $w->endElement(); // Invoice
        $w->endDocument();
        return $w->outputMemory();
    }

    /** @return array{0:string,1:string} Steuerkategorie und Begründung (leer bei steuerpflichtigen Umsätzen) */
    private static function kategorie(array $beleg, int $satz): array
    {
        if ($satz > 0) {
            return ['S', ''];
        }
        if ($beleg['kleinunternehmer']) {
            return ['E', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.'];
        }
        $grund = (string)$beleg['ust0']['grund'];
        $text = self::ust0Text($grund, (string)$beleg['ust0']['paragraf']) ?? throw new EingabeFehler('Für Positionen mit 0 % fehlt der Grund.');
        return [self::UST0[$grund][0], $text];
    }

    private static function zeile(XMLWriter $w, int $nr, array $z): void
    {
        $w->startElement('ram:IncludedSupplyChainTradeLineItem');
        $w->startElement('ram:AssociatedDocumentLineDocument');
        self::el($w, 'ram:LineID', (string)$nr);
        $w->endElement();
        $w->startElement('ram:SpecifiedTradeProduct');
        self::el($w, 'ram:Name', $z['text']);
        $w->endElement();
        $w->startElement('ram:SpecifiedLineTradeAgreement');
        $w->startElement('ram:NetPriceProductTradePrice');
        self::el($w, 'ram:ChargeAmount', self::betrag($z['preis']));
        $w->endElement();
        $w->endElement();
        $w->startElement('ram:SpecifiedLineTradeDelivery');
        self::el($w, 'ram:BilledQuantity', rtrim(rtrim(number_format($z['menge'], 2, '.', ''), '0'), '.'), ['unitCode' => $z['einheit']]);
        $w->endElement();
        $w->startElement('ram:SpecifiedLineTradeSettlement');
        $w->startElement('ram:ApplicableTradeTax');
        self::el($w, 'ram:TypeCode', 'VAT');
        self::el($w, 'ram:CategoryCode', $z['kategorie']);
        if ($z['kategorie'] !== 'O') {
            self::el($w, 'ram:RateApplicablePercent', (string)$z['satz']);
        }
        $w->endElement();
        $w->startElement('ram:SpecifiedTradeSettlementLineMonetarySummation');
        self::el($w, 'ram:LineTotalAmount', self::betrag($z['netto']));
        $w->endElement();
        $w->endElement();
        $w->endElement();
    }

    private static function verkaeufer(XMLWriter $w, array $v, bool $ohneUstId): void
    {
        $w->startElement('ram:SellerTradeParty');
        // Ohne USt-IdNr. und Handelsregister braucht der Verkäufer eine andere Kennung (BR-CO-26)
        if (($ohneUstId || trim((string)$v['ust_id']) === '') && trim((string)$v['handelsregister']) === '') {
            self::el($w, 'ram:ID', trim((string)$v['steuernummer']) ?: trim((string)$v['ust_id']));
        }
        self::el($w, 'ram:Name', (string)$v['name']);
        if (trim((string)$v['handelsregister']) !== '') {
            $w->startElement('ram:SpecifiedLegalOrganization');
            self::el($w, 'ram:ID', (string)$v['handelsregister']);
            $w->endElement();
        }
        $w->startElement('ram:DefinedTradeContact');
        self::el($w, 'ram:PersonName', (string)$v['kontakt']);
        $w->startElement('ram:TelephoneUniversalCommunication');
        self::el($w, 'ram:CompleteNumber', (string)$v['telefon']);
        $w->endElement();
        $w->startElement('ram:EmailURIUniversalCommunication');
        self::el($w, 'ram:URIID', (string)$v['email']);
        $w->endElement();
        $w->endElement();
        self::anschrift($w, $v);
        self::elektronisch($w, (string)$v['email']);
        if (!$ohneUstId && trim((string)$v['ust_id']) !== '') {
            self::steuernummer($w, (string)$v['ust_id'], 'VA');
        }
        // Die Steuernummer steht immer dann dabei, wenn die USt-IdNr. fehlt oder nicht genannt werden darf
        if (trim((string)$v['steuernummer']) !== '' && ($ohneUstId || trim((string)$v['ust_id']) === '')) {
            self::steuernummer($w, (string)$v['steuernummer'], 'FC');
        }
        $w->endElement();
    }

    private static function kaeufer(XMLWriter $w, array $k, bool $ohneUstId): void
    {
        $w->startElement('ram:BuyerTradeParty');
        self::el($w, 'ram:Name', (string)$k['name']);
        self::anschrift($w, $k);
        self::elektronisch($w, (string)$k['email']);
        if (!$ohneUstId && trim((string)$k['ust_id']) !== '') {
            self::steuernummer($w, (string)$k['ust_id'], 'VA');
        }
        $w->endElement();
    }

    private static function anschrift(XMLWriter $w, array $a): void
    {
        $w->startElement('ram:PostalTradeAddress');
        self::el($w, 'ram:PostcodeCode', (string)$a['plz']);
        self::el($w, 'ram:LineOne', (string)$a['strasse']);
        if (trim((string)($a['zusatz'] ?? '')) !== '') {
            self::el($w, 'ram:LineTwo', (string)$a['zusatz']);
        }
        self::el($w, 'ram:CityName', (string)$a['ort']);
        self::el($w, 'ram:CountryID', (string)$a['land']);
        $w->endElement();
    }

    private static function elektronisch(XMLWriter $w, string $email): void
    {
        $w->startElement('ram:URIUniversalCommunication');
        self::el($w, 'ram:URIID', $email, ['schemeID' => 'EM']);
        $w->endElement();
    }

    private static function steuernummer(XMLWriter $w, string $nummer, string $art): void
    {
        $w->startElement('ram:SpecifiedTaxRegistration');
        self::el($w, 'ram:ID', $nummer, ['schemeID' => $art]);
        $w->endElement();
    }

    private static function datum(XMLWriter $w, string $name, string $datum): void
    {
        $w->startElement($name);
        self::el($w, 'udt:DateTimeString', str_replace('-', '', $datum), ['format' => '102']);
        $w->endElement();
    }

    private static function el(XMLWriter $w, string $name, string $wert, array $attribute = []): void
    {
        $w->startElement($name);
        foreach ($attribute as $k => $v) {
            $w->writeAttribute($k, $v);
        }
        // In XML nicht erlaubte Steuerzeichen entfernen (Zeilenumbruch und Tabulator bleiben)
        $w->text((string)preg_replace('/[^\x09\x0A\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', str_replace("\r", '', $wert)));
        $w->endElement();
    }

    private static function betrag(int $cent): string
    {
        return number_format($cent / 100, 2, '.', '');
    }
}
