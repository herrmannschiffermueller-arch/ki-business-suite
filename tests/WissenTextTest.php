<?php
// Wissensdatenbank: Text aus Anhängen auslesen (TXT, MD, CSV, DOCX, ODT, XLSX, PDF), Grenzen, nie ein Fehler
$d = __DIR__ . '/dateien/wissen/';
$lies = fn(string $n) => (string)file_get_contents($d . $n);
$text = fn(string $n, string $mime) => WissenText::auslesen($lies($n), $mime, $n);

pruefe(str_contains((string)$text('probe.txt', 'text/plain'), 'Überblick'), 'TXT (UTF-8) gelesen');
pruefe(str_contains((string)$text('probe-win1252.txt', 'text/plain'), 'Rückerstattung für Käufer'), 'TXT (Windows-1252) gelesen');
pruefe(str_contains((string)$text('probe.csv', 'text/csv'), 'Gartenschlauch'), 'CSV gelesen');
$docx = (string)$text('probe.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
pruefe(str_contains($docx, 'Urlaubsantrag stellen') && str_contains($docx, 'Personalabteilung & Geschäftsführung') && !str_contains($docx, '<w:'), 'DOCX: Absätze, Entitäten, keine Tags');
pruefe(str_contains($docx, "\n"), 'DOCX: Absatzgrenzen als Zeilenumbruch');
$xlsx = (string)$text('probe.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
pruefe(str_contains($xlsx, 'Lieferantenliste') && str_contains($xlsx, 'Müller Schrauben') && str_contains($xlsx, '4711') && str_contains($xlsx, 'Kundennummer'), 'XLSX: Texte, Zahlen, Inline-Texte');
$pdf = (string)$text('probe.pdf', 'application/pdf');
pruefe(str_contains($pdf, 'Brandschutzordnung für alle Mitarbeiter') && str_contains($pdf, 'Fluchtwege müssen frei bleiben'), 'PDF mit WinAnsi-Schrift gelesen');
$cid = (string)$text('probe-cid.pdf', 'application/pdf');
pruefe(str_contains($cid, 'Wissen') && str_contains($cid, 'abcd') && str_contains($cid, 'üe'), 'PDF mit ToUnicode-Zuordnung und Objektstrom gelesen: ' . json_encode($cid, JSON_UNESCAPED_UNICODE));

// Markdown, ODT, Seitenmarken
$md = (string)$text('probe.md', 'text/markdown');
pruefe(str_contains($md, 'Reisekostenrichtlinie') && str_contains($md, '14 Tagen'), 'MD gelesen');
pruefe(str_contains((string)WissenText::auslesen($lies('probe.md'), 'application/octet-stream', 'x.md'), 'Reisekosten'), 'MD auch nur an der Endung erkannt');
$odt = (string)$text('probe.odt', 'application/vnd.oasis.opendocument.text');
pruefe(str_contains($odt, 'Dienstreiseantrag') && str_contains($odt, 'Abteilungsleitung & die') && str_contains($odt, 'Buchhaltung') && !str_contains($odt, '<text:') && str_contains($odt, "\n"), 'ODT: Absätze, Entitäten, Leerzeichen, keine Tags');
pruefe(WissenText::auslesen('PK garbage', 'application/vnd.oasis.opendocument.text', 'x.odt') === null, 'Kaputtes ODT: null');
$ohneMarken = (string)WissenText::auslesen($lies('probe-seiten.pdf'), 'application/pdf', 'probe-seiten.pdf');
$mitMarken = (string)WissenText::auslesen($lies('probe-seiten.pdf'), 'application/pdf', 'probe-seiten.pdf', true);
pruefe(!str_contains($ohneMarken, "\f") && str_contains($ohneMarken, 'Zweite Seite') && substr_count($mitMarken, "\f") === 2, 'PDF: Seitenmarken nur auf Wunsch, drei Seiten ergeben zwei Seitenvorschübe');
pruefe(explode("\f", $mitMarken)[1] !== '' && str_contains(explode("\f", $mitMarken)[1], 'Kündigungsfrist'), 'PDF: zweite Seite enthält ihren Text');
pruefe($text('kaputt.pdf', 'application/pdf') === null, 'Kaputtes PDF: null');
pruefe($text('leer.txt', 'text/plain') === null, 'Leere Datei: null');
pruefe($text('scan.png', 'image/png') === null, 'Scan (Bild): null');
pruefe(WissenText::auslesen('PK garbage', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'x.docx') === null, 'Kaputtes DOCX: null');
pruefe(WissenText::auslesen(random_bytes(500), 'application/pdf', 'x.pdf') === null, 'Zufallsbytes als PDF: null');
pruefe(WissenText::auslesen('abc', 'application/unbekannt', 'x.bin') === null, 'Unbekanntes Format: null');
pruefe(WissenText::auslesen("  \n\t ", 'text/plain', 'x.txt') === null, 'Nur Leerraum: null');

// Begrenzung der Textlänge
$lang = WissenText::auslesen(str_repeat("Wort äöü ", 400000), 'text/plain', 'lang.txt');
pruefe($lang !== null && strlen($lang) <= 2 * 1024 * 1024 && mb_check_encoding($lang, 'UTF-8'), 'Text höchstens 2 MB und gültiges UTF-8');

// Zip-Bombe: entpackt weit über 20 MB, gepackt winzig
$tmp = sys_get_temp_dir() . '/bombe-' . getmypid() . '.docx';
$z = new ZipSchreiber($tmp);
$z->hinzufuegen('word/document.xml', str_repeat('a', 30 * 1024 * 1024));
$z->schliessen();
$start = microtime(true);
pruefe(WissenText::auslesen((string)file_get_contents($tmp), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'bombe.docx') === null && microtime(true) - $start < 10, 'Zip-Bombe: null in unter 10 Sekunden');
@unlink($tmp);
// Zu viele Einträge
$z = new ZipSchreiber($tmp);
for ($i = 0; $i < 600; $i++) {
    $z->hinzufuegen("x/$i.txt", 'a');
}
$z->hinzufuegen('word/document.xml', '<w:p><w:t>da</w:t></w:p>');
$z->schliessen();
pruefe(WissenText::auslesen((string)file_get_contents($tmp), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'viele.docx') === null, 'Mehr als 500 Einträge im Zip: null');
@unlink($tmp);
// Zlib-Bombe im PDF
$strom = gzcompress(str_repeat('BT (a) Tj ET ', 3000000));
$pdfBombe = "%PDF-1.4\n1 0 obj\n<< /Filter /FlateDecode >>\nstream\n$strom\nendstream\nendobj\n";
$start = microtime(true);
pruefe(WissenText::auslesen($pdfBombe, 'application/pdf', 'b.pdf') === null && microtime(true) - $start < 10, 'PDF-Bombe: null in unter 10 Sekunden');
