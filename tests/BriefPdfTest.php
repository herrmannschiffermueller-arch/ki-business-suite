<?php
// Geschäftsbrief als PDF nach DIN 5008 Form B
$pdo = Db::get();
[$o, $adminId] = testOrg($pdo, 'briefpdf', extra: ['iban' => 'DE89370400440532013000', 'bank' => 'Testbank']);
$orgs = new Organisationen($pdo);
$org = $orgs->nachId($o);
$anna = (new Benutzer($pdo, $o))->einladen(['name' => 'Anna Autor', 'email' => 'anna@briefpdf.test', 'benutzername' => 'anna'], 'mitglied', $org, 'u', fn() => null);
$briefe = new Briefe($pdo, $o, $anna, false);
$eingabe = ['empfaenger' => "Muster AG\nHauptstraße 5\n90402 Nürnberg", 'betreff' => 'Angebot Oktober', 'anrede' => 'Guten Tag,', 'text' => 'Ein kurzer Text.',
    'gruss' => 'Bis bald', 'datum' => '2026-03-02', 'unterschrift' => '1'];
$id = $briefe->speichern(null, $eingabe);
$pdf = BriefPdf::erzeugen($pdo, $org, $briefe->finden($id), $anna);
/** Grundlinie eines Textstücks: [x, y] oder null. */
$lage = function (string $pdf, string $text): ?array {
    return preg_match('/1 0 0 1 ([\d.]+) ([\d.]+) Tm \(' . preg_quote($text, '/') . '/', $pdf, $m) ? [(float)$m[1], (float)$m[2]] : null;
};
pruefe(str_starts_with($pdf, '%PDF'), 'PDF erzeugt');
pruefe(BriefPdf::erzeugen($pdo, $org, $briefe->finden($id), $anna) === $pdf, 'Zweimal erzeugt: gleiche Ausgabe');
pruefe(abs(($lage($pdf, 'Angebot Oktober')[1] ?? 0) - 548.62) < 0.5, 'Betreff bei 103,5 mm');
pruefe(abs(($lage($pdf, 'Muster AG')[0] ?? 0) - 70.87) < 0.5, 'Anschrift bei 25 mm');
pruefe(!str_contains($pdf, 'IBAN'), 'Ohne Schalter keine Bankverbindung');
pruefe($lage($pdf, 'Datum: 02.03.2026') !== null && !str_contains($pdf, 'Ihr Zeichen'), 'Infoblock ohne leere Angaben');
$gruss = $lage($pdf, 'Bis bald');
$name = $lage($pdf, 'Anna Autor');
pruefe($gruss !== null && $name !== null && $gruss[1] - $name[1] >= 51 && !str_contains($pdf, '/Im'), 'Ohne Bild bleibt Platz zum Unterschreiben');

$bild = tempnam(sys_get_temp_dir(), 'kbs');
$teil = fn(string $art, string $daten) => pack('N', strlen($daten)) . $art . $daten . pack('N', crc32($art . $daten));
file_put_contents($bild, "\x89PNG\r\n\x1a\n" . $teil('IHDR', pack('NNCCCCC', 120, 40, 8, 2, 0, 0, 0))
    . $teil('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x20", 360), 40))) . $teil('IEND', ''));
Unterschrift::hochladen($pdo, $o, $anna, ['tmp_name' => $bild, 'error' => UPLOAD_ERR_OK], false);
pruefe(str_contains(BriefPdf::erzeugen($pdo, $org, $briefe->finden($id), $anna), '/Im'), 'Eigene Unterschrift wird eingesetzt');
pruefe(!str_contains(BriefPdf::erzeugen($pdo, $org, $briefe->finden($id), $adminId), '/Im'), 'Ein anderer bekommt die Unterschrift nicht');
pruefe(!str_contains(BriefPdf::erzeugen($pdo, $org, ['unterschrift' => false] + $briefe->finden($id), $anna), '/Im'), 'Abgewählt: keine Unterschrift');

$lang = $briefe->speichern(null, ['text' => str_repeat("Ein Absatz mit etwas Text.\n\n", 150)] + $eingabe);
$pdfLang = BriefPdf::erzeugen($pdo, $org, $briefe->finden($lang), $adminId);
$seiten = preg_split('/\bstream\n/', $pdfLang);
$letzte = array_values(array_filter($seiten, fn($s) => str_contains($s, '(Bis bald)')));
pruefe(preg_match('/Seite 1 von ([3-9])/', $pdfLang) === 1 && count($letzte) === 1 && str_contains($letzte[0], '(Anna Autor)'), 'Mehrere Seiten; Gruß und Name bleiben zusammen');

$exot = $briefe->speichern(null, ['betreff' => 'Angebot für Łukasz 😀', 'empfaenger' => "Łukasz Żak\nWeg 1\n90402 Nürnberg"] + $eingabe);
pruefe(str_contains(BriefPdf::erzeugen($pdo, $org, $briefe->finden($exot), $anna), '(Angebot'), 'Zeichen außerhalb von WinAnsi brechen das PDF nicht');
$misch = $briefe->speichern(null, ['betreff' => 'Grüße für Łukasz 😀'] + $eingabe);
pruefe(str_contains(BriefPdf::erzeugen($pdo, $org, $briefe->finden($misch), $anna), "(Gr\xFC\xDFe f\xFCr "), 'Umlaute bleiben neben Zeichen außerhalb von WinAnsi erhalten');
// Ein Bild, das der PDF-Code nicht lesen kann (verschachteltes PNG), darf den Brief nicht verhindern
Unterschrift::hochladen($pdo, $o, $anna, ['tmp_name' => $bild, 'error' => UPLOAD_ERR_OK], false);
$ablage = Unterschrift::ordner() . '/' . $pdo->query("SELECT unterschrift FROM kbs_benutzer WHERE id = $anna")->fetchColumn();
file_put_contents($ablage, Tresor::zu($o, "\x89PNG\r\n\x1a\n" . $teil('IHDR', pack('NNCCCCC', 120, 40, 8, 2, 0, 0, 1)) . $teil('IDAT', gzcompress('x')) . $teil('IEND', '')));
try {
    $ohne = BriefPdf::erzeugen($pdo, $org, $briefe->finden($id), $anna);
} catch (Throwable) {
    $ohne = '';
}
pruefe(str_starts_with($ohne, '%PDF') && !str_contains($ohne, '/Im'), 'Unlesbares Unterschriftbild wird ausgelassen');
$v = new BriefVorlage($pdo, $o);
$v->speichern(['bankverbindung' => '1', 'gruss' => 'Herzlichst']);
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute(['fehlt.png', $o]);
$ohneGruss = $briefe->speichern(null, ['gruss' => ''] + $eingabe);
$p = BriefPdf::erzeugen($pdo, $orgs->nachId($o), $briefe->finden($ohneGruss), $anna);
pruefe(str_contains($p, 'IBAN') && str_contains($p, '(Herzlichst)'), 'Bankverbindung und Gruß aus der Vorlage; fehlendes Logo stört nicht');
$pdo->prepare('UPDATE kbs_organisationen SET geschaeftsfuehrung = ?, strasse = ?, name = ? WHERE id = ?')
    ->execute(['Dr. Hans-Peter Mustermann und Erika Musterfrau-Beispielhausen', 'Hauptstraße 123', 'Musterfirma Gesellschaft für Informationstechnik mbH', $o]);
$breitOrg = $orgs->nachId($o);
$p = BriefPdf::erzeugen($pdo, $breitOrg, $briefe->finden($id), $adminId);
$mess = new MinimalPdf();
preg_match_all('/BT \/F1 ([\d.]+) Tf 1 0 0 1 ([\d.]+) ([\d.]+) Tm \(((?:\\\\.|[^\\\\)])*)\) Tj/', $p, $teile, PREG_SET_ORDER);
$ende = fn(array $t): float => (float)$t[2] + $mess->breite(mb_convert_encoding($t[4], 'UTF-8', 'Windows-1252'), (float)$t[1]);
$absender = array_values(array_filter($teile, fn($t) => abs((float)$t[3] - 671.92) < 0.5));
pruefe(count($absender) === 1 && str_starts_with($absender[0][4], 'Musterfirma'), 'Absenderzeile gefunden');
pruefe($absender !== [] && $ende($absender[0]) <= 70.87 + 226.78, 'Absenderzeile passt ins Fenster');
$fuss = array_filter($teile, fn($t) => (float)$t[3] < 100 && abs((float)$t[2] - 70.87) < 1);
pruefe($fuss !== [] && max(array_map($ende, $fuss)) <= 70.87 + 160 && min(array_map(fn($t) => (float)$t[3], $fuss)) > 5, 'Fußzeile: erste Spalte läuft nicht in die zweite');

$muster = BriefPdf::muster($pdo, $org, ['gruss' => 'Adieu', 'briefpapier_seite1' => 999999] + BriefVorlage::standard());
pruefe(str_starts_with($muster, '%PDF') && str_contains($muster, '(Adieu)'), 'Musterbrief mit der übergebenen Vorlage, fehlendes Briefpapier stört nicht');
pruefe(BriefPdf::dateiname($briefe->finden($id)) === 'Brief-2026-03-02-Angebot Oktober.pdf'
    || str_ends_with(BriefPdf::dateiname($briefe->finden($id)), '.pdf'), 'Dateiname endet auf .pdf');
pruefe(str_starts_with(BriefPdf::dateiname($briefe->finden($id)), 'Brief-2026-03-02-Angebot'), 'Dateiname mit Datum und Betreff');

// Bild wieder entfernen: UnterschriftTest erwartet im Gesamtlauf einen leeren Ordner
Unterschrift::entfernen($pdo, $o, $anna);
