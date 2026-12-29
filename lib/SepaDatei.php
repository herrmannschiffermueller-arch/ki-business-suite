<?php
declare(strict_types=1);

/**
 * SEPA-Überweisungsdatei pain.001.001.09 (Anlage 3 des DFÜ-Abkommens, GBIC_5) zum Hochladen bei der Bank.
 * Die Empfängerüberprüfung (Name gegen IBAN) macht die Bank; an der Datei ändert sie nichts.
 */
final class SepaDatei
{
    private const NAMENSRAUM = 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09';
    /** Häufige Zeichen außerhalb des zugelassenen Satzes; alles Übrige wird zu einem Punkt. */
    private const ERSATZ = ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Å' => 'A', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'E', 'È' => 'E',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o', 'Ó' => 'O', 'Ø' => 'O', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ç' => 'c', 'Ç' => 'C',
        'ñ' => 'n', 'ý' => 'y', 'č' => 'c', 'Č' => 'C', 'ć' => 'c', 'ě' => 'e', 'ř' => 'r', 'Ř' => 'R', 'š' => 's', 'Š' => 'S', 'ž' => 'z', 'Ž' => 'Z', 'ł' => 'l', 'Ł' => 'L', 'ś' => 's', 'Ś' => 'S',
        'ź' => 'z', 'ż' => 'z', 'Ż' => 'Z', 'ą' => 'a', 'ę' => 'e', 'ń' => 'n', 'ő' => 'o', 'ű' => 'u', 'ğ' => 'g', 'ş' => 's', 'ı' => 'i', 'İ' => 'I', 'æ' => 'ae', 'œ' => 'oe', '€' => 'EUR', '_' => '-', '–' => '-', '—' => '-'];

    /**
     * @param array{name:string,iban:string,bic:string} $auftraggeber
     * @param list<array{id:int,er_nummer?:string,empfaenger:string,iban:string,betrag_cent:int,zweck:string}> $posten
     */
    public static function xml(string $msgId, string $erstellt, array $auftraggeber, string $ausfuehrung, array $posten): string
    {
        $euro = static fn(int $c): string => intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
        $anzahl = (string)count($posten);
        $summe = $euro(array_sum(array_column($posten, 'betrag_cent')));
        $name = self::text($auftraggeber['name'], 70) ?: '.';

        $w = new XMLWriter();
        $w->openMemory();
        $w->setIndent(true);
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement('Document');
        $w->writeAttribute('xmlns', self::NAMENSRAUM);
        $w->startElement('CstmrCdtTrfInitn');
        $w->startElement('GrpHdr');
        $w->writeElement('MsgId', $msgId);
        $w->writeElement('CreDtTm', $erstellt);
        $w->writeElement('NbOfTxs', $anzahl);
        $w->writeElement('CtrlSum', $summe);
        self::verschachtelt($w, ['InitgPty', 'Nm'], $name);
        $w->endElement();
        $w->startElement('PmtInf');
        $w->writeElement('PmtInfId', $msgId);
        $w->writeElement('PmtMtd', 'TRF');
        $w->writeElement('NbOfTxs', $anzahl);
        $w->writeElement('CtrlSum', $summe);
        self::verschachtelt($w, ['PmtTpInf', 'SvcLvl', 'Cd'], 'SEPA');
        self::verschachtelt($w, ['ReqdExctnDt', 'Dt'], $ausfuehrung);
        self::verschachtelt($w, ['Dbtr', 'Nm'], $name);
        self::verschachtelt($w, ['DbtrAcct', 'Id', 'IBAN'], $auftraggeber['iban']);
        if ($auftraggeber['bic'] !== '') {
            self::verschachtelt($w, ['DbtrAgt', 'FinInstnId', 'BICFI'], $auftraggeber['bic']);
        } else {
            self::verschachtelt($w, ['DbtrAgt', 'FinInstnId', 'Othr', 'Id'], 'NOTPROVIDED');
        }
        $w->writeElement('ChrgBr', 'SLEV');
        foreach ($posten as $p) {
            $w->startElement('CdtTrfTxInf');
            self::verschachtelt($w, ['PmtId', 'EndToEndId'], self::text((string)($p['er_nummer'] ?? $p['id']), 35) ?: 'NOTPROVIDED');
            $w->startElement('Amt');
            $w->startElement('InstdAmt');
            $w->writeAttribute('Ccy', 'EUR');
            $w->text($euro((int)$p['betrag_cent']));
            $w->endElement();
            $w->endElement();
            self::verschachtelt($w, ['Cdtr', 'Nm'], self::text($p['empfaenger'], 70) ?: '.');
            self::verschachtelt($w, ['CdtrAcct', 'Id', 'IBAN'], $p['iban']);
            if (($zweck = self::text($p['zweck'], 140)) !== '') {
                self::verschachtelt($w, ['RmtInf', 'Ustrd'], $zweck);
            }
            $w->endElement();
        }
        $w->endElement();
        $w->endElement();
        $w->endElement();
        return $w->outputMemory();
    }

    /** @param list<string> $pfad */
    private static function verschachtelt(XMLWriter $w, array $pfad, string $wert): void
    {
        $letztes = array_pop($pfad);
        foreach ($pfad as $element) {
            $w->startElement($element);
        }
        $w->writeElement($letztes, $wert);
        foreach ($pfad as $element) {
            $w->endElement();
        }
    }

    /** Nur der in Anlage 3 zugelassene Zeichensatz, gekürzt auf die Feldlänge. */
    private static function text(string $s, int $laenge): string
    {
        $s = strtr((string)preg_replace('/\s+/u', ' ', $s), self::ERSATZ);
        $s = (string)preg_replace('#[^A-Za-z0-9ÄÖÜäöüß /?:().,\'+&*$%-]#u', '.', $s);
        return trim(mb_substr($s, 0, $laenge));
    }
}
