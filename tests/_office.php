<?php
// Gemeinsame Helfer der Import-Tests: Excel- und Word-Dateien im Speicher bauen (nicht als *Test.php, damit der Testlauf sie nicht ausführt)

/** @param array<string,string> $teile Pfad => XML */
function testZip(array $teile): string
{
    $pfad = tempnam(sys_get_temp_dir(), 'kbs-zip');
    $zip = new ZipSchreiber($pfad);
    foreach ($teile as $name => $inhalt) {
        $zip->hinzufuegen($name, $inhalt);
    }
    $zip->schliessen();
    $daten = (string)file_get_contents($pfad);
    unlink($pfad);
    return $daten;
}

/** @param list<array{0:string,1:string}> $blaetter Name und sheetData-Inhalt */
function testXlsx(array $blaetter, array $texte = []): string
{
    $sheets = $rels = '';
    $teile = [];
    foreach ($blaetter as $i => [$name, $daten]) {
        $n = $i + 1;
        $sheets .= '<sheet name="' . $name . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $rels .= '<Relationship Id="rId' . $n . '" Type="x" Target="worksheets/sheet' . $n . '.xml"/>';
        $teile["xl/worksheets/sheet$n.xml"] = '<worksheet><sheetData>' . $daten . '</sheetData></worksheet>';
    }
    return testZip($teile + [
        'xl/workbook.xml' => '<workbook><sheets>' . $sheets . '</sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<Relationships>' . $rels . '</Relationships>',
        'xl/sharedStrings.xml' => '<sst>' . implode('', array_map(fn($t) => '<si><t>' . htmlspecialchars($t, ENT_XML1) . '</t></si>', $texte)) . '</sst>',
        'xl/styles.xml' => '<styleSheet><numFmts><numFmt numFmtId="164" formatCode="00000"/></numFmts>'
            . '<cellXfs><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="164"/></cellXfs></styleSheet>',
    ]);
}

function testZelle(string $ref, string $wert, int $stil = 0): string
{
    return is_numeric($wert) ? "<c r=\"$ref\" s=\"$stil\"><v>$wert</v></c>" : "<c r=\"$ref\" t=\"inlineStr\"><is><t>$wert</t></is></c>";
}

function testDocx(array $tabellen, string $text = ''): string
{
    $p = fn(string $t) => '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($t, ENT_XML1) . '</w:t></w:r></w:p>';
    $xml = $text === '' ? '' : implode('', array_map($p, explode("\n", $text)));
    foreach ($tabellen as $zeilen) {
        $xml .= '<w:tbl><w:tblPr/>' . implode('', array_map(fn($z) => '<w:tr><w:trPr/>' . implode('', array_map(fn($c) => '<w:tc><w:tcPr/>' . $p($c) . '</w:tc>', $z)) . '</w:tr>', $zeilen)) . '</w:tbl>';
    }
    return testZip(['word/document.xml' => '<w:document><w:body>' . $xml . '</w:body></w:document>']);
}
