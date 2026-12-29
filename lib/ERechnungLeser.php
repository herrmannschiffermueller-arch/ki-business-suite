<?php
declare(strict_types=1);

/**
 * Liest eine eingehende E-Rechnung (XRechnung in den Schreibweisen CII und UBL, ZUGFeRD/Factur-X als PDF mit
 * eingebettetem CII). Reine Funktion ohne Datenbank.
 * Beträge in Cent, Daten als Y-m-d. Die Steuerzeilen kommen aus der Steueraufschlüsselung, nicht aus den Positionen.
 */
final class ERechnungLeser
{
    private const NS_CII = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
    private const NS_UBL = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const NS_UBL_GUTSCHRIFT = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';
    private const NS = [
        'rsm' => self::NS_CII,
        'ram' => 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100',
        'udt' => 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100',
        'inv' => self::NS_UBL,
        'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
    ];

    /** Belegarten, bei denen nichts zu bezahlen ist (Gutschriften einschließlich Selbstabrechnung 389). */
    private const GUTSCHRIFTEN = ['81', '83', '261', '262', '296', '308', '381', '389', '396', '420', '458', '532'];
    private const SAETZE = [0, 7, 19];
    private const TOLERANZ = 2;
    // Grenzen für PDF-Dateien von Fremden: angesehene Streams, Größe je Stream entpackt, vollständig gelesene Kandidaten
    private const PDF_STREAMS = 10000;
    private const PDF_STREAM_BYTES = 5 * 1048576;
    private const PDF_KANDIDATEN = 5;
    // Grenzen für die Form des XML, bevor libxml es liest (echte Rechnungen liegen weit darunter): libxml prüft die Attribute
    // eines Elements quadratisch, und jedes Element kostet Speicher außerhalb des memory_limit von PHP
    private const XML_TAGS = 500000;
    // Namensräume: Teuer ist nicht ihre Zahl, sondern wie viele an einer Stelle zugleich gelten (Verschachtelung)
    private const XML_NAMENSRAEUME = 100000;
    private const XML_NAMENSRAEUME_GLEICHZEITIG = 200;
    private const XML_PRAEFIXE = 50;
    private const XML_ATTRIBUTE_JE_ELEMENT = 200;

    /**
     * @return array|null null, wenn der Inhalt keine E-Rechnung mit Steueraufschlüsselung ist; sonst nummer, datum, faellig,
     *   leistung, lieferant [name, strasse, plz, ort, land, ust_id, steuernummer, email], steuer [[satz, netto, ust]] (höchster
     *   Satz zuerst), brutto, iban, zweck, skonto null|[prozent, tage], bedingungen, positionen, hinweise
     * @throws ERechnungAbgelehnt erkannt, aber nicht übernehmbar
     */
    public static function lesen(string $inhalt): ?array
    {
        $dom = str_starts_with($inhalt, '%PDF-') ? self::ausPdf($inhalt) : self::xml($inhalt);
        $wurzel = $dom?->documentElement;
        if ($wurzel === null) {
            return null;
        }
        // false: Präfixe aus dem Dokument dürfen die eigenen Registrierungen nicht überschreiben (gilt für alle query()-Aufrufe)
        $x = new DOMXPath($dom, false);
        foreach (self::NS as $kurz => $ns) {
            $x->registerNamespace($kurz, $ns);
        }
        return match ([$wurzel->namespaceURI, $wurzel->localName]) {
            [self::NS_CII, 'CrossIndustryInvoice'] => self::pruefen(self::cii($x)),
            [self::NS_UBL, 'Invoice'] => self::pruefen(self::ubl($x)),
            [self::NS_UBL_GUTSCHRIFT, 'CreditNote'] => throw self::gutschrift(),
            default => null,
        };
    }

    /**
     * Die erste CII-Rechnung unter den Streams eines PDF (ungepackt oder FlateDecode). Verschlüsselte PDFs gelten als
     * PDF ohne XML. Jede Stelle wird nur einmal durchlaufen.
     */
    private static function ausPdf(string $pdf): ?DOMDocument
    {
        if (preg_match('~/Encrypt(?![A-Za-z])~', $pdf)) {
            return null;
        }
        $pos = $streams = $kandidaten = 0;
        while ($streams < self::PDF_STREAMS && $kandidaten < self::PDF_KANDIDATEN && ($pos = strpos($pdf, 'stream', $pos)) !== false) {
            $davor = substr($pdf, max(0, $pos - 64), min(64, $pos));
            $pos += 6;
            $eol = substr($pdf, $pos, 2) === "\r\n" ? 2 : (($pdf[$pos] ?? '') === "\n" ? 1 : 0);
            // Ein Stream beginnt nur hinter dem Ende seiner Angaben; das Wort kommt auch in Texten vor
            if ($eol === 0 || !str_ends_with(rtrim($davor), '>>')) {
                continue;
            }
            $start = $pos + $eol;
            $ende = strpos($pdf, 'endstream', $start);
            if ($ende === false) {
                break;
            }
            $pos = $ende + 9;
            $streams++;
            $daten = substr($pdf, $start, $ende - $start);
            if (self::gepackt($daten)) {
                if (!self::beginntMitXml($daten)) {
                    continue;
                }
                $kandidaten++;
                // false auch bei Überschreiten der Grenze; @: kaputte Daten sind hier kein Fehler
                $daten = @gzuncompress($daten, self::PDF_STREAM_BYTES);
                if ($daten === false || !str_contains($daten, 'CrossIndustryInvoice')) {
                    continue;
                }
            } elseif (str_contains($daten, 'CrossIndustryInvoice')) {
                $kandidaten++;
            } else {
                continue;
            }
            $dom = self::xml($daten);
            if ($dom?->documentElement?->namespaceURI === self::NS_CII && $dom->documentElement->localName === 'CrossIndustryInvoice') {
                return $dom;
            }
        }
        return null;
    }

    /** Hat der Stream einen zlib-Kopf? */
    private static function gepackt(string $daten): bool
    {
        return strlen($daten) > 2 && (ord($daten[0]) & 15) === 8 && (ord($daten[0]) * 256 + ord($daten[1])) % 31 === 0;
    }

    /**
     * Entpackt nur den Anfang in kleinen Stücken (64 Byte ergeben höchstens rund 64 KB). So kosten Bilder, Schriften und
     * Seiteninhalte fast nichts und zählen nicht zu den Kandidaten.
     */
    private static function beginntMitXml(string $daten): bool
    {
        $entpacker = inflate_init(ZLIB_ENCODING_DEFLATE);
        $anfang = '';
        for ($i = 0; $i < 4096 && $i < strlen($daten); $i += 64) {
            $teil = @inflate_add($entpacker, substr($daten, $i, 64));
            if ($teil === false) {
                return false;
            }
            // Gesammelt, weil ein Stück auch nur Teile des BOM enthalten kann
            $anfang .= $teil;
            $text = ltrim(str_starts_with($anfang, "\xEF\xBB\xBF") ? substr($anfang, 3) : $anfang);
            if ($text !== '' && !str_starts_with("\xEF\xBB\xBF", $text)) {
                return $text[0] === '<';
            }
            // Nur Leerraum: nicht beliebig lange weiterentpacken
            if (strlen($anfang) > 65536) {
                return false;
            }
        }
        return false;
    }

    /** Parst ohne Netzzugriff; E-Rechnungen mit DOCTYPE werden abgelehnt. Kein XML oder fremde Datei mit DOCTYPE: null. */
    private static function xml(string $inhalt): ?DOMDocument
    {
        if (str_starts_with($inhalt, "\xEF\xBB\xBF")) {
            $inhalt = substr($inhalt, 3);
        }
        $inhalt = ltrim($inhalt);
        // Nullbytes: UTF-16/32 würde die Suche nach DOCTYPE unterlaufen
        if (!str_starts_with($inhalt, '<') || str_contains($inhalt, "\0")) {
            return null;
        }
        $verboten = 'Die Datei enthält eine Dokumenttyp-Definition (DOCTYPE) und wird nicht gelesen.';
        if (stripos($inhalt, '<!DOCTYPE') !== false) {
            // Nur eine E-Rechnung gilt als „erkannt“; fremde Dateien (z. B. HTML) werden gar nicht erst geparst
            foreach ([self::NS_CII, self::NS_UBL, self::NS_UBL_GUTSCHRIFT] as $ns) {
                if (str_contains($inhalt, $ns)) {
                    throw new ERechnungAbgelehnt($verboten);
                }
            }
            return null;
        }
        if (!self::formZulaessig($inhalt)) {
            return null;
        }
        $vorher = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $gelesen = $dom->loadXML($inhalt, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);
        if (!$gelesen) {
            return null;
        }
        // Zweite Prüfung für Kodierungen, in denen der Text „<!DOCTYPE“ nicht wörtlich vorkommt
        if ($dom->doctype !== null) {
            return in_array($dom->documentElement->namespaceURI, [self::NS_CII, self::NS_UBL, self::NS_UBL_GUTSCHRIFT], true)
                ? throw new ERechnungAbgelehnt($verboten) : null;
        }
        return $dom;
    }

    private static function formZulaessig(string $inhalt): bool
    {
        // Andere Kodierungen (z. B. UTF-7) könnten die Zeichen verstecken, die hier gezählt werden
        if (preg_match('/^<\?xml\s[^>]*?encoding\s*=\s*["\']([^"\']*)/', $inhalt, $t)
            && !preg_match('/^(utf-?8|us-ascii|iso-8859-15?|windows-1252)$/i', $t[1])) {
            return false;
        }
        if (substr_count($inhalt, '<') > self::XML_TAGS || substr_count($inhalt, 'xmlns') > self::XML_NAMENSRAEUME) {
            return false;
        }
        if (str_contains($inhalt, 'xmlns') && !self::namensraeumeZulaessig($inhalt)) {
            return false;
        }
        // Possessiv und ohne „<“ in Werten, damit die Suche selbst linear bleibt; auch ein Fehler der Suche lehnt ab
        return preg_match('/<[^\s<>\/]++(?:\s++[^\s<>=\/]++\s*+=\s*+(?:"[^"<]*+"|\'[^\'<]*+\')){' . self::XML_ATTRIBUTE_JE_ELEMENT . '}/', $inhalt) === 0;
    }

    /**
     * Geht die Tags einmal durch und zählt, wie viele Namensraum-Deklarationen in den offenen Elementen zugleich gelten,
     * denn libxml sucht sie für jedes Element von innen nach außen ab. Was nicht wohlgeformt aussieht, wird abgelehnt.
     */
    private static function namensraeumeZulaessig(string $inhalt): bool
    {
        $offen = $praefixe = [];
        $gleichzeitig = $pos = 0;
        while (($pos = strpos($inhalt, '<', $pos)) !== false) {
            $zweites = $inhalt[$pos + 1] ?? '';
            if ($zweites === '!' || $zweites === '?') {
                // Kommentar, CDATA oder Verarbeitungsanweisung: Tags darin zählen nicht
                $schluss = substr($inhalt, $pos, 4) === '<!--' ? '-->' : (substr($inhalt, $pos, 9) === '<![CDATA[' ? ']]>' : ($zweites === '?' ? '?>' : null));
                $ende = $schluss === null ? false : strpos($inhalt, $schluss, $pos + 2);
                if ($ende === false) {
                    return false;
                }
                $pos = $ende + strlen($schluss);
            } elseif ($zweites === '/') {
                $gleichzeitig -= array_pop($offen) ?? 0;
                $pos += 2;
            } else {
                if (preg_match('/\G<[^\s<>\/]++(?:\s++[^\s<>=\/]++\s*+=\s*+(?:"[^"<]*+"|\'[^\'<]*+\'))*+\s*+(\/?)>/', $inhalt, $tag, 0, $pos) !== 1) {
                    return false;
                }
                $pos += strlen($tag[0]);
                $hier = str_contains($tag[0], 'xmlns') ? (int)preg_match_all('/\sxmlns(?::([^\s=]++))?\s*+=/', $tag[0], $d) : 0;
                if ($hier > 0) {
                    $praefixe += array_flip($d[1]);
                    if ($gleichzeitig + $hier > self::XML_NAMENSRAEUME_GLEICHZEITIG || count($praefixe) > self::XML_PRAEFIXE) {
                        return false;
                    }
                }
                if ($tag[1] !== '/') {
                    $offen[] = $hier;
                    $gleichzeitig += $hier;
                }
            }
        }
        return true;
    }

    /** Rohwerte einer CII-Rechnung; null ohne Steueraufschlüsselung (z. B. ZUGFeRD MINIMUM). */
    private static function cii(DOMXPath $x): ?array
    {
        $transaktion = '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction';
        $abrechnung = "$transaktion/ram:ApplicableHeaderTradeSettlement";
        $steuern = [];
        foreach ($x->query("$abrechnung/ram:ApplicableTradeTax[ram:BasisAmount]") as $s) {
            $steuern[] = [
                'kategorie' => self::wert($x, 'ram:CategoryCode', $s), 'satz' => self::wert($x, 'ram:RateApplicablePercent', $s),
                'netto' => self::wert($x, 'ram:BasisAmount', $s), 'ust' => self::wert($x, 'ram:CalculatedAmount', $s),
            ];
        }
        if ($steuern === []) {
            return null;
        }

        $kopf = '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument';
        $lieferung = "$transaktion/ram:ApplicableHeaderTradeDelivery";
        $v = "$transaktion/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty";
        $adresse = "$v/ram:PostalTradeAddress";
        $summen = "$abrechnung/ram:SpecifiedTradeSettlementHeaderMonetarySummation";

        $positionen = [];
        foreach ($x->query("$transaktion/ram:IncludedSupplyChainTradeLineItem") as $z) {
            $positionen[] = self::position(
                self::wert($x, 'ram:SpecifiedLineTradeDelivery/ram:BilledQuantity', $z),
                self::wert($x, 'ram:SpecifiedTradeProduct/ram:Name', $z),
                self::wert($x, 'ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount', $z)
            );
        }

        $datum = fn(string $pfad): string => self::datum(self::wert($x, "$pfad/udt:DateTimeString"));
        return [
            'art' => self::wert($x, "$kopf/ram:TypeCode"),
            'waehrung' => self::wert($x, "$abrechnung/ram:InvoiceCurrencyCode"),
            'nummer' => self::wert($x, "$kopf/ram:ID"),
            'datum' => $datum("$kopf/ram:IssueDateTime"),
            'faellig' => $datum("$abrechnung/ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime"),
            'leistung' => $datum("$lieferung/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime")
                ?: ($datum("$abrechnung/ram:BillingSpecifiedPeriod/ram:EndDateTime")
                    ?: $datum("$abrechnung/ram:BillingSpecifiedPeriod/ram:StartDateTime")),
            'lieferant' => [
                'name' => self::wert($x, "$v/ram:Name"),
                'strasse' => self::wert($x, "$adresse/ram:LineOne") ?: self::wert($x, "$adresse/ram:LineTwo"),
                'plz' => self::wert($x, "$adresse/ram:PostcodeCode"),
                'ort' => self::wert($x, "$adresse/ram:CityName"),
                'land' => self::wert($x, "$adresse/ram:CountryID"),
                'ust_id' => self::wert($x, "$v/ram:SpecifiedTaxRegistration/ram:ID[@schemeID='VA']"),
                'steuernummer' => self::wert($x, "$v/ram:SpecifiedTaxRegistration/ram:ID[@schemeID='FC']"),
                'email' => self::wert($x, "$v/ram:DefinedTradeContact/ram:EmailURIUniversalCommunication/ram:URIID")
                    ?: self::wert($x, "$v/ram:URIUniversalCommunication/ram:URIID[@schemeID='EM']"),
            ],
            'steuern' => $steuern,
            'brutto' => self::wert($x, "$summen/ram:GrandTotalAmount"),
            'zahlbetrag' => self::wert($x, "$summen/ram:DuePayableAmount"),
            'anzahlung' => self::wert($x, "$summen/ram:TotalPrepaidAmount"),
            'iban' => self::wert($x, "$abrechnung/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeePartyCreditorFinancialAccount/ram:IBANID"),
            'zahlart' => self::wert($x, "$abrechnung/ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode"),
            'zweck' => self::wert($x, "$abrechnung/ram:PaymentReference"),
            'bedingungen' => self::texte($x, "$abrechnung/ram:SpecifiedTradePaymentTerms/ram:Description"),
            'positionen' => $positionen,
        ];
    }

    /** Rohwerte einer UBL-Rechnung; null ohne Steueraufschlüsselung. */
    private static function ubl(DOMXPath $x): ?array
    {
        $steuern = [];
        foreach ($x->query('/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal[cbc:TaxableAmount]') as $s) {
            $steuern[] = [
                'kategorie' => self::wert($x, 'cac:TaxCategory/cbc:ID', $s), 'satz' => self::wert($x, 'cac:TaxCategory/cbc:Percent', $s),
                'netto' => self::wert($x, 'cbc:TaxableAmount', $s), 'ust' => self::wert($x, 'cbc:TaxAmount', $s),
            ];
        }
        if ($steuern === []) {
            return null;
        }

        $v = '/inv:Invoice/cac:AccountingSupplierParty/cac:Party';
        $adresse = "$v/cac:PostalAddress";
        $summen = '/inv:Invoice/cac:LegalMonetaryTotal';
        // Steuerschema „VAT“ ist die USt-IdNr., jedes andere die Steuernummer
        $ustId = $steuernummer = '';
        foreach ($x->query("$v/cac:PartyTaxScheme") as $s) {
            if (strtoupper(self::wert($x, 'cac:TaxScheme/cbc:ID', $s)) === 'VAT') {
                $ustId = self::wert($x, 'cbc:CompanyID', $s);
            } else {
                $steuernummer = self::wert($x, 'cbc:CompanyID', $s);
            }
        }

        $positionen = [];
        foreach ($x->query('/inv:Invoice/cac:InvoiceLine') as $z) {
            $positionen[] = self::position(
                self::wert($x, 'cbc:InvoicedQuantity', $z),
                self::wert($x, 'cac:Item/cbc:Name', $z),
                self::wert($x, 'cbc:LineExtensionAmount', $z)
            );
        }

        return [
            'art' => self::wert($x, '/inv:Invoice/cbc:InvoiceTypeCode'),
            'waehrung' => self::wert($x, '/inv:Invoice/cbc:DocumentCurrencyCode'),
            'nummer' => self::wert($x, '/inv:Invoice/cbc:ID'),
            'datum' => self::datum(self::wert($x, '/inv:Invoice/cbc:IssueDate')),
            'faellig' => self::datum(self::wert($x, '/inv:Invoice/cbc:DueDate')
                ?: self::wert($x, '/inv:Invoice/cac:PaymentMeans/cbc:PaymentDueDate')),
            'leistung' => self::datum(self::wert($x, '/inv:Invoice/cac:Delivery/cbc:ActualDeliveryDate'))
                ?: (self::datum(self::wert($x, '/inv:Invoice/cac:InvoicePeriod/cbc:EndDate'))
                    ?: self::datum(self::wert($x, '/inv:Invoice/cac:InvoicePeriod/cbc:StartDate'))),
            'lieferant' => [
                // RegistrationName ist der rechtliche Name, PartyName nur ein Handelsname
                'name' => self::wert($x, "$v/cac:PartyLegalEntity/cbc:RegistrationName") ?: self::wert($x, "$v/cac:PartyName/cbc:Name"),
                'strasse' => self::wert($x, "$adresse/cbc:StreetName") ?: self::wert($x, "$adresse/cbc:AdditionalStreetName"),
                'plz' => self::wert($x, "$adresse/cbc:PostalZone"),
                'ort' => self::wert($x, "$adresse/cbc:CityName"),
                'land' => self::wert($x, "$adresse/cac:Country/cbc:IdentificationCode"),
                'ust_id' => $ustId,
                'steuernummer' => $steuernummer,
                'email' => self::wert($x, "$v/cac:Contact/cbc:ElectronicMail") ?: self::wert($x, "$v/cbc:EndpointID[@schemeID='EM']"),
            ],
            'steuern' => $steuern,
            'brutto' => self::wert($x, "$summen/cbc:TaxInclusiveAmount"),
            'zahlbetrag' => self::wert($x, "$summen/cbc:PayableAmount"),
            'anzahlung' => self::wert($x, "$summen/cbc:PrepaidAmount"),
            'iban' => self::wert($x, '/inv:Invoice/cac:PaymentMeans/cac:PayeeFinancialAccount/cbc:ID'),
            'zahlart' => self::wert($x, '/inv:Invoice/cac:PaymentMeans/cbc:PaymentMeansCode'),
            'zweck' => self::wert($x, '/inv:Invoice/cac:PaymentMeans/cbc:PaymentID'),
            'bedingungen' => self::texte($x, '/inv:Invoice/cac:PaymentTerms/cbc:Note'),
            'positionen' => $positionen,
        ];
    }

    /** Gemeinsame Prüfungen und das Ergebnis für beide Schreibweisen. */
    private static function pruefen(?array $roh): ?array
    {
        if ($roh === null) {
            return null;
        }
        if (in_array($roh['art'], self::GUTSCHRIFTEN, true)) {
            throw self::gutschrift();
        }
        if ($roh['waehrung'] !== 'EUR') {
            throw new ERechnungAbgelehnt('Die Rechnung lautet nicht auf Euro' . ($roh['waehrung'] !== '' ? " (Währung: {$roh['waehrung']})" : '') . '.');
        }

        $brutto = self::cent($roh['brutto']);
        $steuern = [];
        foreach ($roh['steuern'] as $s) {
            $steuern[] = ['netto' => self::cent($s['netto']), 'ust' => self::cent($s['ust'])] + $s;
        }
        if ($brutto < 0) {
            throw new ERechnungAbgelehnt('Die Rechnung enthält negative Beträge (Gutschrift) und wird nicht übernommen.');
        }
        if (min(array_column($steuern, 'netto')) < 0 || min(array_column($steuern, 'ust')) < 0) {
            throw new ERechnungAbgelehnt('Die Rechnung enthält eine negative Steuerzeile (z. B. Leergut oder Rückgabe) und wird nicht übernommen.');
        }

        $zeilen = [];
        $empfaengerSchuldet = false;
        foreach ($steuern as $s) {
            // „Nicht steuerbar“ (O) darf ohne Satz kommen
            $text = $s['satz'] === '' && $s['kategorie'] === 'O' ? '0' : $s['satz'];
            $satz = self::istZahl($text) ? (float)$text : null;
            if ($satz === null || !in_array($satz, array_map('floatval', self::SAETZE), true)) {
                throw new ERechnungAbgelehnt('Die Rechnung enthält einen Steuersatz, der nicht unterstützt wird'
                    . ($s['satz'] !== '' ? " ({$s['satz']} %)" : '') . '; möglich sind 0, 7 und 19 %.');
            }
            $satz = (int)$satz;
            // L, M u. a. sind keine deutsche Vorsteuer
            if ($satz > 0 && $s['kategorie'] !== 'S') {
                throw new ERechnungAbgelehnt("Die Rechnung enthält eine Steuerkategorie, die nicht unterstützt wird ({$s['kategorie']}); "
                    . 'bei 7 und 19 % wird nur die normale Umsatzsteuer (S) übernommen.');
            }
            $zeilen[$satz] ??= ['satz' => $satz, 'netto' => 0, 'ust' => 0];
            $zeilen[$satz]['netto'] += $s['netto'];
            $zeilen[$satz]['ust'] += $s['ust'];
            $empfaengerSchuldet = $empfaengerSchuldet || ($satz === 0 && in_array($s['kategorie'], ['AE', 'K'], true));
        }
        krsort($zeilen);
        // Leere Zeilen weglassen, solange eine mit Betrag bleibt
        $zeilen = array_values(array_filter($zeilen, fn(array $z): bool => $z['netto'] !== 0 || $z['ust'] !== 0) ?: $zeilen);

        // Sonst würde beim Bezahlen zu viel (oder zu wenig) überwiesen
        if (($roh['anzahlung'] !== '' && self::cent($roh['anzahlung']) !== 0)
            || self::cent($roh['zahlbetrag']) !== $brutto) {
            throw new ERechnungAbgelehnt('Auf die Rechnung wurde eine Anzahlung geleistet oder der Zahlbetrag weicht vom Rechnungsbetrag ab.');
        }
        if (abs(array_sum(array_column($zeilen, 'netto')) + array_sum(array_column($zeilen, 'ust')) - $brutto) > self::TOLERANZ) {
            throw new ERechnungAbgelehnt('Steuerzeilen und Rechnungsbetrag passen nicht zusammen.');
        }

        $hinweise = [];
        // UNCL4461: 59 SEPA-Lastschrift, 49 Lastschrift – dieser Betrag wird eingezogen und darf nicht zusätzlich überwiesen werden
        if (in_array(trim((string)($roh['zahlart'] ?? '')), ['49', '59'], true)) {
            $hinweise[] = 'Wird per Lastschrift eingezogen – nicht überweisen.';
        }
        if ($empfaengerSchuldet) {
            $hinweise[] = 'Reverse Charge oder innergemeinschaftliche Lieferung: Die Umsatzsteuer schuldet meist der Empfänger – bitte von Hand buchen.';
        }
        if ($roh['art'] === '384') {
            $hinweise[] = 'Rechnungskorrektur (Belegart 384): Bitte die ursprüngliche Rechnung prüfen, damit nicht doppelt gezahlt wird.';
        }

        return [
            'nummer' => $roh['nummer'], 'datum' => $roh['datum'], 'faellig' => $roh['faellig'], 'leistung' => $roh['leistung'],
            'lieferant' => $roh['lieferant'],
            'steuer' => $zeilen,
            'brutto' => $brutto,
            'iban' => (string)preg_replace('/\s+/', '', $roh['iban']),
            'zweck' => $roh['zweck'],
            'skonto' => self::skonto($roh['bedingungen']),
            'bedingungen' => $roh['bedingungen'],
            'positionen' => $roh['positionen'],
            'hinweise' => $hinweise,
        ];
    }

    /**
     * Skonto in der XRechnung-Schreibweise „#SKONTO#TAGE=14#PROZENT=2.00#“. Nur genau eine Stufe ohne eigenen Basisbetrag
     * mit höchstens einer Nachkommastelle wird übernommen.
     * @return array{prozent:float,tage:int}|null
     */
    private static function skonto(string $bedingungen): ?array
    {
        if (substr_count($bedingungen, '#SKONTO#') !== 1
            || !preg_match('/^[ \t]*#SKONTO#TAGE=(\d{1,3})#PROZENT=(\d{1,2}(?:\.\d+)?)#[ \t]*$/m', $bedingungen, $t)) {
            return null;
        }
        $prozent = (float)$t[2];
        if ($prozent <= 0 || abs($prozent * 10 - round($prozent * 10)) > 1e-9) {
            return null;
        }
        return ['prozent' => $prozent, 'tage' => (int)$t[1]];
    }

    private static function gutschrift(): ERechnungAbgelehnt
    {
        return new ERechnungAbgelehnt('Das ist eine Gutschrift; Gutschriften werden nicht übernommen.');
    }

    /** Text des ersten Treffers, sonst ''. */
    private static function wert(DOMXPath $x, string $pfad, ?DOMNode $ab = null): string
    {
        return trim((string)$x->query($pfad, $ab)->item(0)?->textContent);
    }

    /** Alle Treffer untereinander. */
    private static function texte(DOMXPath $x, string $pfad): string
    {
        $texte = [];
        foreach ($x->query($pfad) as $knoten) {
            $texte[] = trim(str_replace("\r", '', $knoten->textContent));
        }
        return implode("\n", array_filter($texte, fn(string $t): bool => $t !== ''));
    }

    /** CII (JJJJMMTT) oder UBL (JJJJ-MM-TT, ggf. mit Zeitzone) nach Y-m-d; ungültig: ''. */
    private static function datum(string $text): string
    {
        if (!preg_match('/^(\d{4})(-?)(\d{2})\2(\d{2})(?:Z|[+-]\d{2}:\d{2})?$/', $text, $t)
            || !checkdate((int)$t[3], (int)$t[4], (int)$t[1])) {
            return '';
        }
        return "$t[1]-$t[3]-$t[4]";
    }

    private static function istZahl(string $text): bool
    {
        return preg_match('/^[+-]?(\d{1,12}(\.\d*)?|\.\d+)$/', $text) === 1;
    }

    /** Dezimalzahl mit Punkt in Cent; ein fehlender oder unlesbarer Pflichtbetrag wird nie zu 0. */
    private static function cent(string $text): int
    {
        if (!self::istZahl($text)) {
            throw new ERechnungAbgelehnt('Ein Betrag der Rechnung fehlt oder ist nicht lesbar.');
        }
        return (int)round((float)$text * 100);
    }

    /** Eine Rechnungsposition als lesbare Zeile, z. B. „2 × Beratung: 200,00 EUR netto“. */
    private static function position(string $menge, string $name, string $betrag): string
    {
        if (str_contains($menge, '.')) {
            $menge = rtrim(rtrim($menge, '0'), '.');
        }
        $text = trim((string)preg_replace('/\s+/u', ' ', $name));
        if ($menge !== '') {
            $text = str_replace('.', ',', $menge) . ' × ' . $text;
        }
        if (self::istZahl($betrag)) {
            $text .= ': ' . number_format((float)$betrag, 2, ',', '.') . ' EUR netto';
        }
        return $text;
    }
}
