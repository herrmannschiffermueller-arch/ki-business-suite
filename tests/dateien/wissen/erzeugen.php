<?php
// Erzeugt die Beispieldateien für WissenTextTest und WissenAnhangTest neu: php tests/dateien/wissen/erzeugen.php
declare(strict_types=1);
require __DIR__ . '/../../../lib/ZipSchreiber.php';
require __DIR__ . '/../../../lib/MinimalPdf.php';
$d = __DIR__;

file_put_contents("$d/probe.txt", "Reklamationsprozess im Überblick\nDer Kunde meldet die Reklamation per Mail.\n");
file_put_contents("$d/probe-win1252.txt", mb_convert_encoding("Rückerstattung für Käufer\nGrößenänderung", 'Windows-1252', 'UTF-8'));
file_put_contents("$d/probe.csv", "Nummer;Bezeichnung;Preis\n1;Gartenschlauch;19,90\n2;Spritzdüse;4,50\n");
file_put_contents("$d/leer.txt", '');
file_put_contents("$d/probe.md", "# Reisekostenrichtlinie\n\nBelege sind **innerhalb von 14 Tagen** einzureichen.\n");
file_put_contents("$d/kaputt.pdf", "%PDF-1.4\n1 0 obj << /Length 99 >> stream\nxxxx\xff\xfe\x00garbage");

$docx = fn(string $pfad, array $dateien) => (function () use ($pfad, $dateien) {
    $z = new ZipSchreiber($pfad);
    foreach ($dateien as $n => $inhalt) {
        $z->hinzufuegen($n, $inhalt, 1700000000);
    }
    $z->schliessen();
})();
$docx("$d/probe.docx", [
    '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
    '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
    'word/_rels/document.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
    'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
        . '<w:p><w:r><w:t>Urlaubsantrag stellen</w:t></w:r></w:p><w:p><w:r><w:t xml:space="preserve">Das Formular geht an die </w:t></w:r><w:r><w:t>Personalabteilung &amp; Geschäftsführung.</w:t></w:r></w:p></w:body></w:document>',
]);
$docx("$d/probe.odt", [
    'mimetype' => 'application/vnd.oasis.opendocument.text',
    'content.xml' => '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:text>'
        . '<text:h>Dienstreiseantrag</text:h><text:p>Der Antrag geht an die<text:s/>Abteilungsleitung &amp; die<text:tab/>Buchhaltung.</text:p></office:text></office:body></office:document-content>',
]);
$docx("$d/probe.xlsx", [
    '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
    'xl/sharedStrings.xml' => '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Lieferantenliste</t></si><si><t>Müller Schrauben</t></si></sst>',
    'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . '<row r="1"><c r="A1" t="s"><v>0</v></c></row><row r="2"><c r="A2" t="s"><v>1</v></c><c r="B2"><v>4711</v></c><c r="C2" t="inlineStr"><is><t>Kundennummer</t></is></c></row></sheetData></worksheet>',
]);

// PDF 1: Helvetica, WinAnsi, Flate-Strom (so schreiben es einfache Programme)
$pdf = new MinimalPdf();
$pdf->addPage();
$pdf->text('Brandschutzordnung für alle Mitarbeiter', 50, 780, 14);
$pdf->text('Fluchtwege müssen frei bleiben.', 50, 760, 10);
$inhalt = $pdf->alsString();
file_put_contents("$d/probe.pdf", $inhalt);
// PDF mit drei Seiten (für die Seitenzahlen der Dokumentensuche)
$pdf3 = new MinimalPdf();
foreach (["Erste Seite Einleitung", "Zweite Seite Kündigungsfrist", "Dritte Seite Anhang"] as $zeilenText) {
    $pdf3->addPage();
    $pdf3->text($zeilenText, 50, 780, 14);
}
file_put_contents("$d/probe-seiten.pdf", $pdf3->alsString());

// PDF 2: Schrift mit zweibyte-Codes und ToUnicode (so schreiben Word und Office), Objekte im Objektstrom
$cmap = "/CIDInit /ProcSet findresource begin 12 dict begin begincmap\n1 begincodespacerange <0000> <FFFF> endcodespacerange\n"
    . "5 beginbfchar <0001> <0057> <0002> <0069> <0003> <0073> <0004> <0065> <0005> <006E> endbfchar
"
    . "1 beginbfrange <0010> <0016> <0061> endbfrange\n"
    . "1 beginbfchar <0020> <00FC> endbfchar\nendcmap end end";
// Codes: 1=W 2=i 3=s 4=e 5=n; 0x10..0x16 = a..g; 0x20 = ü. Ergebnis: „Wissen“ und „abcd üe“
$inhaltStrom = "BT /F1 12 Tf 50 700 Td <000100020003000300040005> Tj 0 -14 Td <0010001100120013> Tj [<0020> 20 <0004>] TJ ET";
$obj = [
    1 => '<< /Type /Catalog /Pages 2 0 R >>',
    2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 6 0 R >>',
    4 => '<< /Type /Font /Subtype /Type0 /BaseFont /Test /Encoding /Identity-H /ToUnicode 5 0 R >>',
];
$teile = '';
$kopf = '';
foreach ($obj as $n => $text) {
    $kopf .= $n . ' ' . strlen($teile) . ' ';
    $teile .= $text . "\n";
}
$objstm = gzcompress($kopf . $teile);
$pdf2 = "%PDF-1.5\n";
$pdf2 .= "7 0 obj\n<< /Type /ObjStm /N 4 /First " . strlen($kopf) . " /Filter /FlateDecode /Length " . strlen($objstm) . " >>\nstream\n$objstm\nendstream\nendobj\n";
$c = gzcompress($cmap);
$pdf2 .= "5 0 obj\n<< /Filter /FlateDecode /Length " . strlen($c) . " >>\nstream\n$c\nendstream\nendobj\n";
$s = gzcompress($inhaltStrom);
$pdf2 .= "6 0 obj\n<< /Filter /FlateDecode /Length " . strlen($s) . " >>\nstream\n$s\nendstream\nendobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
file_put_contents("$d/probe-cid.pdf", $pdf2);

// Scan: PNG ohne Text
file_put_contents("$d/scan.png", base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
echo "Beispieldateien erzeugt.\n";
