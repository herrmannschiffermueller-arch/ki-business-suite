<?php
// Eigenes Briefpapier: Hochladen und Prüfen, Seitenhintergrund und freie Ränder im PDF, Export und Löschen
require_once __DIR__ . '/vorlage-pdf.php';

$pdo = Db::get();
[$o] = testOrg($pdo, 'briefpapier', extra: ['iban' => 'DE89370400440532013000', 'ust_id' => 'DE123456789']);
[$fremd] = testOrg($pdo, 'briefpapier-fremd');
$bp = new RechnungBriefpapier($pdo, $o);
$bilder = __DIR__ . '/dateien/briefpapier';
$datei = fn(string $pfad, int $fehler = UPLOAD_ERR_OK): array => ['tmp_name' => $pfad, 'error' => $fehler, 'name' => basename($pfad)];
$hoch = fn(string $name) => $bp->speichern($datei("$bilder/$name"), false);
$zahl = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_rechnung_briefpapier WHERE org_id = $o")->fetchColumn();
$ordnerDateien = fn(int $org) => glob(RechnungBriefpapier::ordner($org) . '/*') ?: [];

// ---------- Hochladen und Prüfen ----------
pruefe($bp->speichern(null, false) === null && $bp->speichern($datei('', UPLOAD_ERR_NO_FILE), false) === null, 'Nichts hochgeladen: null');
$id = $hoch('gueltig.jpg');
$pfad = $bp->pfad($id);
pruefe(is_int($id) && $id > 0 && $pfad !== null && file_get_contents($pfad) === file_get_contents("$bilder/gueltig.jpg"), 'Gültiges JPG wird gespeichert');
pruefe($pfad !== null && preg_match('~/' . $o . '/[a-f0-9]{32}\.jpg$~', $pfad) === 1, 'Ablage je Organisation mit Zufallsnamen');
erwarteFehler(fn() => $hoch('png-als.jpg'), 'JPG-Bild', 'PNG mit Endung .jpg abgelehnt');
erwarteFehler(fn() => $hoch('quer.jpg'), 'Hochformat', 'Querformat abgelehnt');
erwarteFehler(fn() => $hoch('klein.jpg'), '1240 × 1754', 'Zu klein abgelehnt');
erwarteFehler(fn() => $hoch('letter.jpg'), '210 × 297', 'US Letter abgelehnt: nur A4 hoch');
erwarteFehler(fn() => $hoch('cmyk.jpg'), 'RGB', 'CMYK abgelehnt');
foreach (['Papier.PDF', 'papier.docx'] as $original) {
    erwarteFehler(fn() => $bp->speichern(['name' => $original] + $datei("$bilder/gueltig.jpg"), false), 'wandelt der Browser', "$original ohne Umwandlung im Browser: Hinweis statt Ablage");
}
foreach (['einstellungen/rechnungsvorlage.php', 'einstellungen/briefvorlage.php', 'rechnungen/_vorlage.php'] as $seite) {
    $quelltext = (string)file_get_contents(KBS_WURZEL . '/' . $seite) . ($seite === 'rechnungen/_vorlage.php' ? file_get_contents(KBS_WURZEL . '/rechnungen/bearbeiten.php') : '');
    pruefe(str_contains($quelltext, '.pdf,.docx" data-briefpapier') && str_contains($quelltext, "'js/briefpapier.js'"), "$seite: PDF und DOCX wählbar, Umwandlung eingebunden");
}
$gross = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($gross, file_get_contents("$bilder/gueltig.jpg") . str_repeat("\0", 3 * 1024 * 1024));
erwarteFehler(fn() => $bp->speichern($datei($gross), false), '3 MB', 'Größer als 3 MB abgelehnt');
unlink($gross);
erwarteFehler(fn() => $bp->speichern($datei('', UPLOAD_ERR_INI_SIZE), false), '3 MB', 'Vom Server abgewiesene Größe');
erwarteFehler(fn() => $bp->speichern($datei("$bilder/gueltig.jpg")), 'nicht hochgeladen', 'Ohne echten Upload abgelehnt');
erwarteFehler(fn() => $hoch('abgeschnitten.jpg'), 'unvollständig', 'Abgeschnittenes JPG abgelehnt');
// Vorschaubild im EXIF-Block: seine Endmarke zählt nicht für das abgeschnittene Hauptbild
$temp = tempnam(sys_get_temp_dir(), 'kbs');
$exif = "Exif\0\0\xFF\xD8\xFF\xD9";
$halb = file_get_contents("$bilder/abgeschnitten.jpg");
file_put_contents($temp, "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($halb, 2));
erwarteFehler(fn() => $bp->speichern($datei($temp), false), 'unvollständig', 'Abgeschnitten trotz Endmarke des Vorschaubilds abgelehnt');
pruefe($zahl() === 1 && count($ordnerDateien($o)) === 1, 'Abgelehnte Dateien werden nicht gespeichert');
// Manche Kameras hängen hinter der Endmarke noch Daten an
file_put_contents($temp, file_get_contents("$bilder/gueltig.jpg") . str_repeat('x', 60000));
pruefe(is_int($bp->speichern($datei($temp), false)), 'Daten hinter der Endmarke (bis 64 KB) werden angenommen');
file_put_contents($temp, file_get_contents("$bilder/gueltig.jpg") . str_repeat('x', 70000));
erwarteFehler(fn() => $bp->speichern($datei($temp), false), 'unvollständig', 'Endmarke nicht in den letzten 64 KB: abgelehnt');
unlink($temp);
for ($i = 3; $i <= 20; $i++) {
    $hoch('gueltig.jpg');
}
erwarteFehler(fn() => $hoch('gueltig.jpg'), '24 Stunden', '21. Datei innerhalb eines Tages abgelehnt');
pruefe($zahl() === 20 && count($ordnerDateien($o)) === 20, 'Höchstens 20 neue Dateien je Tag');
$pdo->prepare('UPDATE kbs_rechnung_briefpapier SET erstellt_am = NOW() - INTERVAL 2 DAY WHERE id = ? AND org_id = ?')->execute([$id, $o]);
pruefe(is_int($hoch('gueltig.jpg')) && $zahl() === 21 && count($ordnerDateien($o)) === 21, 'Ältere Dateien zählen nicht mit und bleiben erhalten');
erwarteFehler(fn() => $hoch('gueltig.jpg'), '24 Stunden', 'Danach ist die Tagesgrenze wieder erreicht');
pruefe((new RechnungBriefpapier($pdo, $fremd))->pfad($id) === null, 'Fremde Organisation: kein Pfad');
pruefe($bp->pfad(null) === null && $bp->pfad(999999) === null, 'Ohne bzw. mit unbekannter ID: kein Pfad');

// ---------- PDF mit Briefpapier ----------
$firma = (new Kontakte($pdo, $o))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Muster AG', 'strasse' => 'Hauptstraße 5',
    'plz' => '90402', 'ort' => 'Nürnberg']);
$rechnungen = new Rechnungen($pdo, $o);
$basis = ['kontakt_id' => $firma, 'datum' => '2026-03-02', 'faellig_am' => '2026-03-16'];
$viele = [];
for ($i = 1; $i <= 60; $i++) {
    $viele[] = ['text' => "Leistung $i", 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '10,00', 'ust_satz' => 19];
}
$kurz = $rechnungen->entwurfSpeichern(null, $basis, array_slice($viele, 0, 2));
$lang = $rechnungen->entwurfSpeichern(null, $basis + ['schluss' => str_repeat('Schlusswort ', 166) . 'Ende.'], $viele);
$mit = fn(array $werte): array => array_replace(RechnungVorlage::standard(), $werte);

$logoName = bin2hex(random_bytes(16)) . '.jpg';
if (!is_dir(Logo::ordner())) {
    mkdir(Logo::ordner(), 0775, true);
}
copy("$bilder/logo.jpg", Logo::ordner() . "/$logoName");
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$logoName, $o]);

/** Inhaltsströme der Seiten. */
$stroeme = function (string $pdf): array {
    preg_match_all('/<< \/Length \d+ >>\nstream\n(.*?)endstream/s', $pdf, $s);
    return $s[1];
};
$hintergrund = 'q 595.00 0 0 842.00 0.00 0.00 cm /Im1 Do Q';
$standard = $rechnungen->pdf($kurz);
$mitBrief = $rechnungen->pdf($kurz, $mit(['briefpapier_seite1' => $id]));
pruefe(substr_count($standard, ' Do Q') === 1 && substr_count($standard, ' re f Q') >= 2, 'Ausgangslage: Logo und Kopfband');
pruefe(str_starts_with($stroeme($mitBrief)[0], $hintergrund), 'Briefpapier liegt vor allem anderen auf der Seite');
pruefe(substr_count($mitBrief, ' Do Q') === 1 && str_contains($mitBrief, '/Width 1240 /Height 1754'), 'Nur das Briefpapier, kein Logo');
pruefe(substr_count($mitBrief, ' re f Q') === substr_count($standard, ' re f Q') - 2
    && substr_count(vorlagePdfText($mitBrief), '|Test briefpapier GmbH|') === 1, 'Kein Kopfband, Name nur in der Fußzeile');
$p = $rechnungen->pdf($lang, $mit(['briefpapier_seite1' => $id]));
$s = $stroeme($p);
pruefe(count($s) >= 2 && str_starts_with($s[0], $hintergrund) && !str_contains($s[1], ' Do '), 'Ohne Folgeblatt bleibt Seite 2 ohne Bild');
$p = $rechnungen->pdf($lang, $mit(['briefpapier_seite1' => $id, 'briefpapier_folge' => $id]));
pruefe(array_filter($stroeme($p), fn($x) => !str_starts_with($x, $hintergrund)) === [], 'Mit Folgeblatt: Hintergrund auf jeder Seite');
pruefe($rechnungen->pdf($kurz, $mit(['briefpapier_folge' => $id])) === $standard, 'Folgeblatt allein ohne erste Seite wirkt nicht');
$v = new RechnungVorlage($pdo, $o);
$v->speichern(['briefpapier_seite1' => $id]);
pruefe($rechnungen->pdf($kurz) === $mitBrief, 'Gespeicherte Vorlage mit Briefpapier wirkt');
$v->zuruecksetzen();
pruefe(str_starts_with($stroeme($rechnungen->musterPdf($mit(['briefpapier_seite1' => $id])))[0], $hintergrund), 'Vorschau zeigt das Briefpapier');
$fremdId = (new RechnungBriefpapier($pdo, $fremd))->speichern($datei("$bilder/gueltig.jpg"), false);
pruefe($rechnungen->pdf($kurz, $mit(['briefpapier_seite1' => $fremdId])) === $standard, 'Fremdes Briefpapier wird nicht gedruckt');

// ---------- Freie Ränder ----------
$pt = 2.834645;
/** Alle Texte liegen zwischen den freien Rändern; Fußzeile und Seitenzahl an ihrer Stelle. */
$raender = function (string $pdf, int $oben, int $unten, bool $fuss) use ($pt, $stroeme): array {
    $u = $unten * $pt;
    $o = 842 - $oben * $pt;
    $falsch = [];
    foreach (vorlagePdfTexte($pdf) as $i => $seite) {
        foreach ($seite as $e) {
            $zahl = str_starts_with($e['t'], 'Seite ');
            $gut = $e['y'] <= $o + 0.01 && ($fuss
                ? $e['y'] >= $u + 95.99 || ($e['g'] <= 8.25 && $e['y'] >= $u - 0.01 && $e['y'] <= $u + 36.01) || ($zahl && abs($e['y'] - $u - 52) < 0.01)
                // ohne Fußzeile hat die Seitenzahl eine eigene Zeile ganz unten, rechtsbündig am Satzspiegel
                : ($zahl ? abs($e['y'] - $u) < 0.01 && abs($e['x'] + (new MinimalPdf())->breite($e['t'], $e['g']) - 539) < 0.02
                    : $e['y'] >= $u + 13.99));
            if (!$gut) {
                $falsch[] = "Seite $i: {$e['t']} y={$e['y']}";
            }
        }
    }
    foreach ($stroeme($pdf) as $i => $strom) {
        preg_match_all('/rg [\d.]+ (-?[\d.]+) [\d.]+ [\d.]+ re f Q/', $strom, $flaechen);
        preg_match_all('/w [\d.]+ (-?[\d.]+) m /', $strom, $linien);
        foreach ([...$flaechen[1], ...$linien[1]] as $y) {
            if ((float)$y < $u - 0.01) {
                $falsch[] = "Seite $i: Fläche oder Linie y=$y";
            }
        }
    }
    return $falsch;
};
foreach ([[45, 60], [80, 60], [20, 10]] as [$oben, $unten]) {
    foreach (['klein', 'gross'] as $schrift) {
        $p = $rechnungen->pdf($lang, $mit(['briefpapier_seite1' => $id, 'rand_oben' => $oben, 'rand_unten' => $unten, 'schrift' => $schrift]));
        $falsch = $raender($p, $oben, $unten, true);
        pruefe(count($stroeme($p)) >= 2 && $falsch === [], "Ränder $oben/$unten mm ($schrift): nichts außerhalb " . implode('; ', array_slice($falsch, 0, 3)));
    }
}
$p = $rechnungen->pdf($kurz, $mit(['briefpapier_seite1' => $id, 'rand_oben' => 60, 'rand_unten' => 40]));
pruefe(abs((vorlagePdfElement($p, 'Rechnungsnummer')['y'] ?? 0) - (842 - 60 * $pt - 12)) < 0.02
    && abs((vorlagePdfElement($p, 'Muster AG')['y'] ?? 0) - (842 - 60 * $pt - 18)) < 0.02, 'Kopfblock als Ganzes verschoben');
pruefe(str_contains($p, sprintf('%.2f m ', 40 * $pt + 48)) && abs((vorlagePdfElement($p, 'Test briefpapier GmbH')['y'] ?? 0) - (40 * $pt + 36)) < 0.02,
    'Fußzeile: Linie unten + 48, Text ab unten + 36');

$ohne = $mit(['briefpapier_seite1' => $id, 'fusszeile' => false, 'fusszeile_bestaetigt' => true, 'rand_unten' => 60]);
$p = $rechnungen->pdf($lang, $ohne);
$t = vorlagePdfText($p);
$seiten = count($stroeme($p));
pruefe(!str_contains($t, 'IBAN') && !str_contains($t, '|Test briefpapier GmbH|') && !str_contains($p, sprintf('%.2f m ', 60 * $pt + 48)),
    'Fußzeile aus: weder Text noch Linie');
pruefe($seiten >= 2 && str_contains($t, "|Seite 1 von $seiten|") && str_contains($t, "|Seite $seiten von $seiten|"), 'Seitenzahl bleibt');
$aufSeite1 = fn(string $pdf) => count(array_filter(vorlagePdfTexte($pdf)[0], fn($e) => str_starts_with($e['t'], 'Leistung ')));
pruefe($aufSeite1($p) > $aufSeite1($rechnungen->pdf($lang, $mit(['briefpapier_seite1' => $id, 'rand_unten' => 60]))), 'Ohne Fußzeile passt mehr auf die Seite');
$fehler = [];
for ($n = 12; $n <= 40; $n++) {
    $nr = $rechnungen->entwurfSpeichern(null, $basis, array_slice($viele, 0, $n));
    foreach (['klein', 'gross'] as $schrift) {
        if ($raender($rechnungen->pdf($nr, ['schrift' => $schrift] + $ohne), 45, 60, false) !== []) {
            $fehler[] = "$n $schrift";
        }
    }
    $rechnungen->entwurfLoeschen($nr);
}
pruefe($raender($p, 45, 60, false) === [] && $fehler === [], 'Fußzeile aus: nichts unter dem unteren Rand ' . implode(', ', $fehler));

// Der Tabellenkopf samt Hinterlegung bleibt ebenfalls über dem freien Rand, egal wo die Einleitung endet
$fehler = [];
$kopfTest = $rechnungen->entwurfSpeichern(null, $basis, array_slice($viele, 0, 2));
for ($n = 40; $n <= 100; $n++) {
    $vorlage = ['einleitung' => str_repeat("Zeile\n", $n) . 'Ende', 'rand_unten' => 35] + $ohne;
    foreach (['klein', 'normal', 'gross'] as $schrift) {
        if ($raender($rechnungen->pdf($kopfTest, ['schrift' => $schrift] + $vorlage), 45, 35, false) !== []) {
            $fehler[] = "$n $schrift";
        }
    }
}
pruefe($fehler === [], 'Fußzeile aus: Tabellenkopf nicht im unteren Rand ' . implode(', ', array_slice($fehler, 0, 5)));

$t = str_replace('|', ' ', vorlagePdfText($rechnungen->pdf($kurz, $ohne)));
pruefe(str_contains($t, 'auf das genannte Konto.') && !str_contains($t, 'unten genannte'), 'Fußzeile aus: Schlusstext verweist nicht nach unten');
$t = str_replace('|', ' ', vorlagePdfText($rechnungen->pdf($kurz, $mit(['briefpapier_seite1' => $id]))));
pruefe(str_contains($t, 'auf das unten genannte Konto.'), 'Mit Fußzeile: Schlusstext wie bisher');

// ---------- Datei fehlt ----------
$weg = $bp->pfad($id);
rename($weg, "$weg.weg");
pruefe($bp->pfad($id) === null, 'Gelöschte Datei: kein Pfad');
pruefe($rechnungen->pdf($kurz, $mit(['briefpapier_seite1' => $id])) === $standard, 'Gelöschte Datei: Standard-Kopf, ohne Ausnahme');
pruefe($rechnungen->pdf($kurz, $ohne) === $standard, 'Gelöschte Datei: Fußzeile wird trotz ausgeschaltetem Schalter gedruckt');
$zip = OrgExport::tempDatei();
$uebersicht = (new OrgExport($pdo, $o))->zipSchreiben($zip);
pruefe(in_array("Briefpapier $id", $uebersicht['fehlend'], true), 'Export benennt die fehlende Datei');
rename("$weg.weg", $weg);

// ---------- Export und Löschen ----------
$eintraege = (new OrgExport($pdo, $o))->dateien();
pruefe(($eintraege["dateien/briefpapier/$id.jpg"] ?? '') === file_get_contents("$bilder/gueltig.jpg") && !isset($eintraege["dateien/briefpapier/$fremdId.jpg"]),
    'Export enthält das eigene Briefpapier');
RechnungBriefpapier::dateienDerOrganisationLoeschen($o);
pruefe(!is_dir(RechnungBriefpapier::ordner($o)) && $bp->pfad($id) === null && count($ordnerDateien($fremd)) === 1, 'Löschen entfernt nur die eigenen Dateien');

// ---------- Gleiche Datei nicht doppelt ablegen (Einstellungsseite) ----------
$pdo->prepare('DELETE FROM kbs_rechnung_briefpapier WHERE org_id = ?')->execute([$o]);
$erste = $bp->speichern(['tmp_name' => "$bilder/gueltig.jpg", 'error' => UPLOAD_ERR_OK], false);
pruefe($bp->vorhandene("$bilder/gueltig.jpg") === $erste && $bp->vorhandene("$bilder/logo.jpg") === null, 'Gleicher Inhalt wird wiedererkannt, anderer nicht');
pruefe($bp->erstelltAm($erste) !== '' && (new RechnungBriefpapier($pdo, $fremd))->erstelltAm($erste) === '', 'Zeitpunkt nur für die eigene Organisation');
RechnungBriefpapier::dateienDerOrganisationLoeschen($o);
pruefe($bp->vorhandene("$bilder/gueltig.jpg") === null, 'Ohne Datei auf dem Server gilt sie nicht als vorhanden');

// Aufräumen
RechnungBriefpapier::dateienDerOrganisationLoeschen($fremd);
$pdo->prepare('DELETE FROM kbs_rechnung_briefpapier WHERE org_id IN (?, ?)')->execute([$o, $fremd]);
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = NULL WHERE id = ?')->execute([$o]);
unlink(Logo::ordner() . "/$logoName");
