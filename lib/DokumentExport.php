<?php
declare(strict_types=1);

/**
 * Erzeugt aus dem Inhalt eines Dokuments (Formattext) eine TXT-, DOCX- oder ODT-Datei (ODF-Text). Ohne Fremdbibliothek:
 * DOCX und ODT sind ZIP-Dateien mit XML (ZipSchreiber). Seite A4.
 */
final class DokumentExport
{
    /** Endung => [Anzeigename, MIME-Typ] */
    public const FORMATE = [
        'docx' => ['Word (DOCX)', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'odt' => ['ODF-Text (ODT)', 'application/vnd.oasis.opendocument.text'],
        'txt' => ['Nur Text (TXT)', 'text/plain; charset=utf-8'],
    ];

    /** Der Dateiinhalt im gewünschten Format. @throws EingabeFehler */
    public static function erzeugen(string $format, string $html): string
    {
        $bloecke = Formattext::bloecke($html);
        return match ($format) {
            'txt' => self::txt($bloecke),
            'docx' => self::docx($bloecke),
            'odt' => self::odt($bloecke),
            default => throw new EingabeFehler('Dieses Format gibt es nicht.'),
        };
    }

    public static function dateiname(string $name, string $format): string
    {
        $name = trim((string)preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '-', $name), " .");
        return ($name !== '' ? $name : 'Dokument') . '.' . $format;
    }

    private static function txt(array $bloecke): string
    {
        if ($bloecke === []) {
            return '';
        }
        $text = implode("\n\n", array_map([Formattext::class, 'blockText'], $bloecke)) . "\n";
        return str_replace("\n", "\r\n", $text);
    }

    /** Für XML maskieren; Steuerzeichen, die XML verbietet, fallen weg (sonst meldet Word eine beschädigte Datei). */
    private static function x(string $text): string
    {
        $text = (string)preg_replace('/[^\x09\x0A\x0D\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function zip(array $dateien): string
    {
        $pfad = tempnam(sys_get_temp_dir(), 'kbsdok');
        try {
            $zip = new ZipSchreiber($pfad);
            foreach ($dateien as $name => $inhalt) {
                $zip->hinzufuegen($name, $inhalt);
            }
            $zip->schliessen();
            return (string)file_get_contents($pfad);
        } finally {
            @unlink($pfad);
        }
    }

    private static function docx(array $bloecke): string
    {
        $absaetze = '';
        foreach ($bloecke as $b) {
            $stil = ['h2' => 'Heading1', 'zitat' => 'Quote'][$b['art']] ?? null;
            $ausrichtung = ['m' => 'center', 'r' => 'right'][$b['a']] ?? null;
            $eigenschaften = ($stil !== null ? '<w:pStyle w:val="' . $stil . '"/>' : '') . ($ausrichtung !== null ? '<w:jc w:val="' . $ausrichtung . '"/>' : '');
            $laeufe = '';
            foreach ($b['runs'] as $r) {
                if (isset($r['br'])) {
                    $laeufe .= '<w:r><w:br/></w:r>';
                    continue;
                }
                $format = ($r['b'] ? '<w:b/>' : '') . ($r['i'] ? '<w:i/>' : '');
                $laeufe .= '<w:r>' . ($format !== '' ? '<w:rPr>' . $format . '</w:rPr>' : '') . '<w:t xml:space="preserve">' . self::x($r['t']) . '</w:t></w:r>';
            }
            $absaetze .= '<w:p>' . ($eigenschaften !== '' ? '<w:pPr>' . $eigenschaften . '</w:pPr>' : '') . $laeufe . '</w:p>';
        }
        $kopf = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
        $absatzStil = static fn(string $id, string $name, string $absatz, string $schrift): string => '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $name
            . '"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/><w:pPr>' . $absatz . '</w:pPr><w:rPr>' . $schrift . '</w:rPr></w:style>';
        return self::zip([
            '[Content_Types].xml' => $kopf . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>',
            '_rels/.rels' => $kopf . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/_rels/document.xml.rels' => $kopf . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'word/styles.xml' => $kopf . '<w:styles ' . $w . '><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/><w:sz w:val="22"/><w:lang w:val="de-DE"/></w:rPr></w:rPrDefault>'
                . '<w:pPrDefault><w:pPr><w:spacing w:after="160" w:line="264" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
                . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
                . $absatzStil('Heading1', 'heading 1', '<w:keepNext/><w:spacing w:before="240" w:after="120"/><w:outlineLvl w:val="0"/>', '<w:b/><w:sz w:val="32"/>')
                . $absatzStil('Quote', 'Quote', '<w:ind w:left="567" w:right="567"/>', '<w:i/>')
                . '</w:styles>',
            'word/document.xml' => $kopf . '<w:document ' . $w . '><w:body>' . ($absaetze !== '' ? $absaetze : '<w:p/>')
                . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1417" w:right="1417" w:bottom="1134" w:left="1417" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr></w:body></w:document>',
        ]);
    }

    private static function odt(array $bloecke): string
    {
        $absaetze = '';
        foreach ($bloecke as $b) {
            $laeufe = '';
            foreach ($b['runs'] as $r) {
                if (isset($r['br'])) {
                    $laeufe .= '<text:line-break/>';
                    continue;
                }
                $t = self::x($r['t']);
                if ($r['i']) {
                    $t = '<text:span text:style-name="Kursiv">' . $t . '</text:span>';
                }
                if ($r['b']) {
                    $t = '<text:span text:style-name="Fett">' . $t . '</text:span>';
                }
                $laeufe .= $t;
            }
            $basis = ['h2' => 'Heading_20_1', 'zitat' => 'Quotations'][$b['art']] ?? 'Standard';
            $stil = $b['a'] === 'l' ? $basis : $basis . '_' . $b['a'];
            $absaetze .= $b['art'] === 'h2'
                ? '<text:h text:style-name="' . $stil . '" text:outline-level="1">' . $laeufe . '</text:h>'
                : '<text:p text:style-name="' . $stil . '">' . $laeufe . '</text:p>';
        }
        $kopf = '<?xml version="1.0" encoding="UTF-8"?>';
        $ns = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" '
            . 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" office:version="1.3"';
        // Zentrierte und rechtsbündige Fassungen der drei Absatzarten
        $ausgerichtet = '';
        foreach (['Standard', 'Heading_20_1', 'Quotations'] as $basis) {
            foreach (['m' => 'center', 'r' => 'end'] as $k => $wert) {
                $ausgerichtet .= '<style:style style:name="' . $basis . '_' . $k . '" style:family="paragraph" style:parent-style-name="' . $basis . '">'
                    . '<style:paragraph-properties fo:text-align="' . $wert . '"/></style:style>';
            }
        }
        $stil = static fn(string $name, string $anzeige, string $absatz, string $schrift): string => '<style:style style:name="' . $name . '" style:display-name="' . $anzeige
            . '" style:family="paragraph" style:parent-style-name="Standard"><style:paragraph-properties ' . $absatz . '/><style:text-properties ' . $schrift . '/></style:style>';
        return self::zip([
            'mimetype' => self::FORMATE['odt'][1], // muss der erste Eintrag sein und ungepackt bleiben
            'META-INF/manifest.xml' => $kopf . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.3">'
                . '<manifest:file-entry manifest:full-path="/" manifest:version="1.3" manifest:media-type="' . self::FORMATE['odt'][1] . '"/>'
                . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
                . '<manifest:file-entry manifest:full-path="styles.xml" manifest:media-type="text/xml"/></manifest:manifest>',
            'styles.xml' => $kopf . '<office:document-styles ' . $ns . '><office:styles>'
                . '<style:style style:name="Standard" style:family="paragraph"><style:paragraph-properties fo:margin-bottom="0.28cm" fo:line-height="110%"/>'
                . '<style:text-properties fo:font-family="Calibri" fo:font-size="11pt" fo:language="de" fo:country="DE"/></style:style>'
                . $stil('Heading_20_1', 'Heading 1', 'fo:margin-top="0.42cm" fo:margin-bottom="0.21cm" fo:keep-with-next="always"', 'fo:font-size="16pt" fo:font-weight="bold"')
                . $stil('Quotations', 'Quotations', 'fo:margin-left="1cm" fo:margin-right="1cm"', 'fo:font-style="italic"')
                . '</office:styles><office:automatic-styles><style:page-layout style:name="A4"><style:page-layout-properties fo:page-width="21cm" fo:page-height="29.7cm" '
                . 'fo:margin-top="2.5cm" fo:margin-bottom="2cm" fo:margin-left="2.5cm" fo:margin-right="2.5cm"/></style:page-layout></office:automatic-styles>'
                . '<office:master-styles><style:master-page style:name="Standard" style:page-layout-name="A4"/></office:master-styles></office:document-styles>',
            'content.xml' => $kopf . '<office:document-content ' . $ns . '><office:automatic-styles>' . $ausgerichtet
                . '<style:style style:name="Fett" style:family="text"><style:text-properties fo:font-weight="bold"/></style:style>'
                . '<style:style style:name="Kursiv" style:family="text"><style:text-properties fo:font-style="italic"/></style:style>'
                . '</office:automatic-styles><office:body><office:text>' . ($absaetze !== '' ? $absaetze : '<text:p text:style-name="Standard"/>')
                . '</office:text></office:body></office:document-content>',
        ]);
    }
}
