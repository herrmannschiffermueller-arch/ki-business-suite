<?php
// Rechnungsvorlage: Vergleichs-PDF der Standardvorlage, Speichern, Prüfen und Platzhalter
$pdo = Db::get();
[$o] = testOrg($pdo, 'vorlage-gold', extra: ['iban' => 'DE89370400440532013000', 'ust_id' => 'DE123456789']);
$firma = (new Kontakte($pdo, $o))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Muster AG', 'strasse' => 'Hauptstraße 5',
    'plz' => '90402', 'ort' => 'Nürnberg']);
$rechnungen = new Rechnungen($pdo, $o);
$entwurf = $rechnungen->entwurfSpeichern(null, ['kontakt_id' => $firma, 'datum' => '2026-03-02', 'faellig_am' => '2026-03-16'], [
    ['text' => 'Beratung Prozessanalyse', 'menge' => '3', 'einheit' => 'Std.', 'einzelpreis' => '120,00', 'ust_satz' => 19],
    ['text' => 'Schulungsunterlagen', 'menge' => '2', 'einheit' => 'Stk.', 'einzelpreis' => '45,50', 'ust_satz' => 19],
]);
$ausgabe = $rechnungen->pdf($entwurf);
$vergleich = __DIR__ . '/dateien/rechnung-standard.pdf';
// Die Vergleichs-PDFs stammen vom Stand vor der Rechnungsvorlage (b6f9c399) und werden nie neu erzeugt.
pruefe(is_file($vergleich), 'Vergleichs-PDF vorhanden');
pruefe($rechnungen->pdf($entwurf) === $ausgabe, 'Zweimal erzeugt: gleiche Ausgabe');
pruefe(is_file($vergleich) && $ausgabe === file_get_contents($vergleich), 'Ohne Einstellungen byte-gleich mit dem Vergleichs-PDF');

// ---------- Vorlage speichern und prüfen ----------
[$fremd] = testOrg($pdo, 'vorlage-fremd');
$v = new RechnungVorlage($pdo, $o);
$roh = function (string $sql) use ($pdo): mixed {
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    $wert = $pdo->query($sql)->fetchColumn();
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TresorStatement::class]);
    return $wert;
};
pruefe(RechnungVorlage::standard() === ['betreff' => '', 'einleitung' => '', 'schluss' => '', 'kopfband' => true, 'absenderzeile' => true,
    'fusszeile' => true, 'spalte_pos' => true, 'spalte_einheit' => true, 'fusszeile_bestaetigt' => false, 'logo' => 'rechts', 'schrift' => 'normal',
    'briefpapier_seite1' => null, 'briefpapier_folge' => null, 'rand_oben' => 45, 'rand_unten' => 35], 'Standardwerte');
pruefe($v->laden() === RechnungVorlage::standard(), 'Ohne Eintrag gilt der Standard');
$v->speichern(['betreff' => 'Unsere Rechnung {nummer}', 'logo' => 'links', 'kopfband' => '']);
pruefe($v->laden()['logo'] === 'links' && $v->laden()['kopfband'] === false, 'Gespeichert');
pruefe($v->laden()['betreff'] === 'Unsere Rechnung {nummer}' && $v->laden()['rand_oben'] === 45, 'Fehlende Angaben kommen aus dem Standard');
pruefe(str_starts_with((string)$roh("SELECT vorlage FROM kbs_rechnung_vorlagen WHERE org_id = $o"), 'kbs1:'), 'Vorlage ist verschlüsselt gespeichert');
pruefe((new RechnungVorlage($pdo, $fremd))->laden() === RechnungVorlage::standard(), 'Fremde Organisation lädt den Standard');
$v->speichern(['betreff' => ' Zweite Fassung ', 'kopfband' => '1', 'rand_oben' => '20', 'rand_unten' => '60', 'schrift' => 'gross', 'unsinn' => 'x']);
$g = $v->laden();
pruefe($g['betreff'] === 'Zweite Fassung' && $g['kopfband'] === true && $g['rand_oben'] === 20 && $g['rand_unten'] === 60 && $g['schrift'] === 'gross'
    && $g['logo'] === 'rechts' && !array_key_exists('unsinn', $g), 'Erneut speichern ersetzt die Vorlage, Formularwerte werden umgewandelt');

erwarteFehler(fn() => $v->speichern(['logo' => 'mitte']), 'Logo', 'Unbekannte Logo-Position');
erwarteFehler(fn() => $v->speichern(['schrift' => 'riesig']), 'Schriftgröße', 'Unbekannte Schriftgröße');
erwarteFehler(fn() => $v->speichern(['rand_oben' => 5]), 'Rand', 'Rand außerhalb der Grenzen');
erwarteFehler(fn() => $v->speichern(['rand_oben' => 81]), 'Rand', 'Oberer Rand zu groß');
erwarteFehler(fn() => $v->speichern(['rand_unten' => 9]), 'Rand', 'Unterer Rand zu klein');
erwarteFehler(fn() => $v->speichern(['rand_unten' => '35,5']), 'Rand', 'Rand nur in ganzen Millimetern');
erwarteFehler(fn() => $v->speichern(['betreff' => str_repeat('ä', 191)]), 'Betreff', 'Betreff zu lang');
erwarteFehler(fn() => $v->speichern(['einleitung' => str_repeat('ä', 2001)]), 'Einleitung', 'Einleitung zu lang');
erwarteFehler(fn() => $v->speichern(['schluss' => str_repeat('ä', 2001)]), 'Schlusstext', 'Schlusstext zu lang');
erwarteFehler(fn() => $v->speichern(['betreff' => ['x']]), 'Betreff', 'Betreff muss Text sein');
pruefe(mb_strlen($v->pruefen(['betreff' => str_repeat('ä', 190), 'einleitung' => str_repeat("a\r\n", 1000)])['einleitung']) <= 2000,
    'Grenzlängen erlaubt, Zeilenenden zählen einfach');
pruefe($v->laden() === $g, 'Abgelehnte Eingaben ändern nichts');

// Briefpapier: nur eigene Dateien; Fußzeile nur mit Briefpapier und Bestätigung abschaltbar
$briefpapier = function (int $org) use ($pdo): int {
    $pdo->prepare('INSERT INTO kbs_rechnung_briefpapier (org_id, datei, erstellt_am) VALUES (?, ?, NOW())')->execute([$org, bin2hex(random_bytes(16)) . '.jpg']);
    return (int)$pdo->lastInsertId();
};
$eigenes = $briefpapier($o);
$fremdes = $briefpapier($fremd);
erwarteFehler(fn() => $v->speichern(['fusszeile' => '']), 'Briefpapier', 'Fußzeile nur mit Briefpapier abschaltbar');
erwarteFehler(fn() => $v->speichern(['fusszeile' => '', 'fusszeile_bestaetigt' => '1']), 'Briefpapier', 'Bestätigung allein genügt nicht');
erwarteFehler(fn() => $v->speichern(['fusszeile' => '', 'briefpapier_seite1' => $eigenes]), 'Briefpapier', 'Briefpapier allein genügt nicht');
erwarteFehler(fn() => $v->speichern(['briefpapier_seite1' => $fremdes]), 'Briefpapier', 'Fremdes Briefpapier (erste Seite) abgelehnt');
erwarteFehler(fn() => $v->speichern(['briefpapier_folge' => $fremdes]), 'Briefpapier', 'Fremdes Briefpapier (Folgeseiten) abgelehnt');
erwarteFehler(fn() => $v->speichern(['briefpapier_seite1' => $eigenes . 'x']), 'Briefpapier', 'Ungültige Briefpapier-Angabe abgelehnt');
$b = $v->speichern(['briefpapier_seite1' => (string)$eigenes, 'briefpapier_folge' => '', 'fusszeile' => '', 'fusszeile_bestaetigt' => 'on']);
pruefe($b['fusszeile'] === false && $b['briefpapier_seite1'] === $eigenes && $b['briefpapier_folge'] === null && $v->laden() === $b,
    'Mit Briefpapier und Bestätigung ist die Fußzeile abschaltbar');

pruefe(RechnungVorlage::einsetzen('{nummer} {x}', ['{nummer}' => 'RE-1']) === 'RE-1 {x}', 'Unbekanntes bleibt stehen');
pruefe(RechnungVorlage::unbekannte('{nummer} {x}') === ['{x}'], 'Unbekannte benannt');
pruefe(RechnungVorlage::unbekannte('{datum} {faellig} {betrag} {empfaenger} {fällig} {fällig}') === ['{fällig}'], 'Bekannte Platzhalter, Unbekannte nur einmal');

$v->zuruecksetzen();
pruefe($v->laden() === RechnungVorlage::standard(), 'Zurückgesetzt');

// ---------- Spalte, Datensicherung, Export ----------
$pdo->prepare('UPDATE kbs_rechnungen SET vorlage = ? WHERE id = ?')->execute(['{"logo":"aus"}', $entwurf]);
Db::nachruesten($pdo);
pruefe(str_starts_with((string)$roh("SELECT vorlage FROM kbs_rechnungen WHERE id = $entwurf"), 'kbs1:'), 'Vorlage an der Rechnung wird verschlüsselt');
$v->speichern(['logo' => 'aus', 'briefpapier_seite1' => $eigenes]);
Db::nachruesten($pdo);
pruefe($v->laden()['logo'] === 'aus', 'Nachrüsten lässt die Vorlage lesbar');
$sicherung = new Datensicherung($pdo, $o);
$stand = $sicherung->sichern('Admin');
$v->zuruecksetzen();
$fehlend = $sicherung->zurueckspielen($stand['datei'], 'Admin', 0);
Datensicherung::fortsetzen($o);
pruefe($v->laden()['logo'] === 'aus' && $v->laden()['briefpapier_seite1'] === $eigenes, 'Zurückspielen stellt die Vorlage wieder her');
pruefe(in_array('Rechnungen: Briefpapier', $fehlend, true), 'Fehlende Briefpapierdatei wird benannt');
$tabellen = (new OrgExport($pdo, $o))->tabellen();
$rang = array_flip($tabellen);
pruefe(isset($rang['kbs_rechnung_briefpapier'], $rang['kbs_rechnung_vorlagen']) && $rang['kbs_organisationen'] < $rang['kbs_rechnung_briefpapier']
    && $rang['kbs_rechnung_briefpapier'] < $rang['kbs_rechnung_vorlagen'] && $rang['kbs_rechnung_vorlagen'] < $rang['kbs_euer_konten'], 'Export in Import-Reihenfolge');
$pdo->prepare('DELETE FROM kbs_organisationen WHERE id = ?')->execute([$fremd]);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_rechnung_briefpapier WHERE org_id = $fremd")->fetchColumn() === 0, 'Löschen der Organisation löscht ihr Briefpapier');

$export = (new OrgExport($pdo, $o))->sql('kbs_rechnung_vorlagen')['inhalt'];
pruefe(str_contains($export, 'briefpapier_seite1') && !str_contains($export, 'kbs1:'), 'Export enthält die Vorlage entschlüsselt');

// Aufräumen: nachfolgende Prüfungen starten wieder mit dem Standard
$v->zuruecksetzen();
$pdo->prepare('UPDATE kbs_rechnungen SET vorlage = NULL WHERE id = ?')->execute([$entwurf]);
$pdo->prepare('DELETE FROM kbs_rechnung_briefpapier WHERE org_id = ?')->execute([$o]);
pruefe($v->laden() === RechnungVorlage::standard() && $rechnungen->pdf($entwurf) === file_get_contents($vergleich), 'Ausgangsstand wiederhergestellt');

// ---------- PDF nach Vorlage: Aufbau und Texte ----------
require_once __DIR__ . '/vorlage-pdf.php';

$golden = file_get_contents($vergleich);
pruefe($rechnungen->pdf($entwurf, RechnungVorlage::standard()) === $golden, 'Übergebene Standardvorlage: byte-gleich');
$v->speichern([]);
pruefe($rechnungen->pdf($entwurf) === $golden, 'Gespeicherte Standardvorlage: byte-gleich');

$mit = fn(array $werte): array => array_replace(RechnungVorlage::standard(), $werte);
$texte = $mit(['betreff' => 'Rechnung {nummer} an {empfaenger} über {betrag}',
    'einleitung' => 'Vorlagen-Einleitung vom {datum}.', 'schluss' => 'Vorlagen-Schluss bis {faellig}.']);
$t = vorlagePdfText($rechnungen->pdf($entwurf, $texte));
pruefe(str_contains($t, '|ENTWURF – Rechnung ENTWURF an Muster AG über 536,69 €|'), 'Betreff der Vorlage ersetzt die Formularvorgabe „Rechnung“');
pruefe(str_contains($t, '|Vorlagen-Einleitung vom 02.03.2026.|') && str_contains($t, '|Vorlagen-Schluss bis 16.03.2026.|'),
    'Einleitung und Schluss der Vorlage bei leeren Feldern');
pruefe(!str_contains($t, 'vielen Dank') && !str_contains($t, 'Bitte überweisen'), 'Standardtexte sind ersetzt');
$v->speichern($texte);
pruefe($rechnungen->pdf($entwurf) === $rechnungen->pdf($entwurf, $texte) && $rechnungen->pdf($entwurf) !== $golden, 'Ohne Angabe gilt die gespeicherte Vorlage');
$v->zuruecksetzen();

$position = [['text' => 'Beratung', 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '100,00', 'ust_satz' => 19]];
$basis = ['kontakt_id' => $firma, 'datum' => '2026-03-02', 'faellig_am' => '2026-03-16'];
$eigen = $rechnungen->entwurfSpeichern(null, $basis + ['betreff' => 'Eigener Betreff', 'einleitung' => 'Eigene Einleitung.', 'schluss' => 'Eigener Schluss.'], $position);
$t = vorlagePdfText($rechnungen->pdf($eigen, $texte));
pruefe(str_contains($t, '|ENTWURF – Eigener Betreff|') && str_contains($t, '|Eigene Einleitung.|') && str_contains($t, '|Eigener Schluss.|')
    && !str_contains($t, 'Vorlagen-'), 'Angaben der Rechnung gehen vor');
$gut = $rechnungen->entwurfSpeichern(null, $basis, $position);
$pdo->prepare("UPDATE kbs_rechnungen SET art = 'gutschrift' WHERE id = ?")->execute([$gut]);
pruefe($rechnungen->pdf($gut, $texte) === $rechnungen->pdf($gut, RechnungVorlage::standard()), 'Gutschriften nutzen keine Vorlagentexte');
$t = vorlagePdfText($rechnungen->pdf($entwurf, $mit(['betreff' => "Zwei\nZeilen " . str_repeat('sehr lang ', 16)])));
pruefe(str_contains($t, '|ENTWURF – Zwei Zeilen sehr lang') && !str_contains($t, "\n"), 'Betreff ohne Zeilenumbruch');
$zuBreit = array_filter(array_merge(...vorlagePdfTexte($rechnungen->pdf($entwurf, $mit(['betreff' => str_repeat('Leistungen ', 17)])))),
    fn($e) => str_contains($e['t'], 'Leistungen Leistungen') && $e['x'] + (new MinimalPdf())->breiteFett($e['t'], $e['g']) > 595);
pruefe($zuBreit === [], 'Langer Betreff wird umbrochen');

// Schalter
$std = vorlagePdfText($golden);
$kopf = 'Test vorlage-gold GmbH';
$absender = "$kopf · Weg 1 · 91541 Rothenburg";
$anzahl = fn(string $t, string $teil) => substr_count($t, "|$teil|");
pruefe($anzahl($std, $kopf) === 2 && $anzahl($std, $absender) === 1, 'Standard: Name im Kopfband und in der Fußzeile, Absenderzeile');
$aus = $rechnungen->pdf($entwurf, $mit(['kopfband' => false]));
pruefe($anzahl(vorlagePdfText($aus), $kopf) === 1 && substr_count($aus, ' re f Q') === substr_count($golden, ' re f Q') - 2, 'Ohne Kopfband: kein Band, kein Name oben');
$t = vorlagePdfText($rechnungen->pdf($entwurf, $mit(['absenderzeile' => false])));
pruefe($anzahl($t, $absender) === 0, 'Ohne Absenderzeile');
$t = vorlagePdfText($rechnungen->pdf($entwurf, $mit(['kopfband' => false, 'absenderzeile' => false])));
pruefe($anzahl($t, $kopf) === 1 && $anzahl($t, 'Weg 1') === 1 && $anzahl($t, '91541 Rothenburg') === 1, 'Aussteller steht weiter in der Fußzeile');
$pdfOhnePos = $rechnungen->pdf($entwurf, $mit(['spalte_pos' => false]));
$t = vorlagePdfText($pdfOhnePos);
pruefe($anzahl($std, 'Pos.') === 1 && $anzahl($std, '1') === 1 && $anzahl($t, 'Pos.') === 0 && $anzahl($t, '1') === 0 && $anzahl($t, '2') === 0, 'Ohne Pos.-Spalte');
pruefe((vorlagePdfElement($pdfOhnePos, 'Bezeichnung')['x'] ?? 0) === 56.0 && (vorlagePdfElement($pdfOhnePos, 'Schulungsunterlagen')['x'] ?? 0) === 56.0,
    'Ohne Pos.-Spalte beginnt die Bezeichnung links');
$t = vorlagePdfText($rechnungen->pdf($entwurf, $mit(['spalte_einheit' => false])));
pruefe($anzahl($std, '3 Std.') === 1 && $anzahl($t, '3 Std.') === 0 && $anzahl($t, '3') >= 1 && !str_contains($t, 'Stk.'), 'Ohne Einheit');
$gross = $rechnungen->pdf($entwurf, $mit(['schrift' => 'gross']));
$klein = $rechnungen->pdf($entwurf, $mit(['schrift' => 'klein']));
$t = vorlagePdfText($gross);
pruefe($gross !== $golden && $klein !== $golden && $gross !== $klein, 'Schriftgröße wirkt');
pruefe((vorlagePdfElement($gross, 'Bezeichnung')['g'] ?? 0) === 9.35 && (vorlagePdfElement($klein, 'Bezeichnung')['g'] ?? 0) === 7.65, 'Faktor 1,1 bzw. 0,9');
foreach (['360,00 €', '91,00 €', '451,00 €', '85,69 €', '536,69 €'] as $betrag) {
    pruefe(str_contains($t, "|$betrag|"), "Große Schrift: Betrag $betrag vollständig");
}
$teuer = $rechnungen->entwurfSpeichern(null, $basis, [['text' => 'Anlage', 'menge' => '1', 'einheit' => 'Stk.', 'einzelpreis' => '12.345.678,00', 'ust_satz' => 19]]);
$pdfTeuer = $rechnungen->pdf($teuer, $mit(['schrift' => 'gross']));
$links = vorlagePdfElement($pdfTeuer, 'zzgl. 19 % USt auf 12.345.678,00 €');
$rechtsEl = vorlagePdfElement($pdfTeuer, '2.345.678,82 €');
pruefe($links !== null && $rechtsEl !== null && $links['x'] + (new MinimalPdf())->breite($links['t'], $links['g']) < $rechtsEl['x'], 'Große Schrift: Summenzeile überdeckt den Betrag nicht');

// Logo
$logoName = bin2hex(random_bytes(16)) . '.png';
if (!is_dir(Logo::ordner())) {
    mkdir(Logo::ordner(), 0775, true);
}
$png = fn(string $typ, string $d) => pack('N', strlen($d)) . $typ . $d . pack('N', crc32($typ . $d));
file_put_contents(Logo::ordner() . "/$logoName", "\x89PNG\r\n\x1a\n" . $png('IHDR', pack('NNCCCCC', 40, 20, 8, 2, 0, 0, 0))
    . $png('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x80", 120), 20))) . $png('IEND', ''));
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$logoName, $o]);
$logoX = fn(string $pdf): ?float => preg_match('/q [\d.]+ 0 0 [\d.]+ ([\d.]+) [\d.]+ cm \/Im1 Do Q/', $pdf, $m) ? (float)$m[1] : null;
$r = $rechnungen->pdf($entwurf);
pruefe(($logoX($r) ?? 0) > 400 && (vorlagePdfElement($r, $kopf)['x'] ?? 0) === 56.0, 'Logo rechts: Name links im Kopfband');
$l = $rechnungen->pdf($entwurf, $mit(['logo' => 'links']));
pruefe($logoX($l) === 56.0 && (vorlagePdfElement($l, $kopf)['x'] ?? 0) > 300, 'Logo links: Name rückt nach rechts');
$a = $rechnungen->pdf($entwurf, $mit(['logo' => 'aus']));
pruefe($logoX($a) === null && !str_contains($a, '/XObject'), 'Logo aus');

// Muster-PDF für die Vorschau
if (method_exists($rechnungen, 'musterPdf')) {
    $zahl = fn() => (int)$pdo->query('SELECT COUNT(*) FROM kbs_rechnungen')->fetchColumn()
        + (int)$pdo->query('SELECT COUNT(*) FROM kbs_rechnung_positionen')->fetchColumn();
    $vorher = $zahl();
    $muster = $rechnungen->musterPdf($texte);
    $t = vorlagePdfText($muster);
    pruefe($zahl() === $vorher, 'Muster-PDF speichert nichts');
    pruefe(str_contains($t, '|Beispiel AG|') && str_contains($t, '|RE-00001-' . date('Y') . '|') && !str_contains($t, 'ENTWURF')
        && str_contains($t, '|Rechnung RE-00001-' . date('Y') . ' an Beispiel AG über '), 'Muster: Empfänger, Nummer, Vorlagentexte');
    pruefe(vorlagePdfElement($muster, '1') !== null && vorlagePdfElement($muster, '2') !== null && vorlagePdfElement($muster, '3') === null, 'Muster: zwei Positionen');
    pruefe($logoX($rechnungen->musterPdf($mit(['logo' => 'links']))) === 56.0, 'Muster folgt der übergebenen Vorlage');
    // Unbekannte Platzhalter nennt nur das Muster, auch viele lange bleiben auf der Seite
    pruefe(!str_contains(vorlagePdfText($muster), 'Hinweis zur Vorschau'), 'Muster ohne unbekannte Platzhalter: kein Hinweis');
    $falsch = $rechnungen->musterPdf($mit(['betreff' => '{foo}', 'schluss' => 'Gruß {bar} {nummer}']));
    pruefe(str_contains(vorlagePdfText($falsch), '|Hinweis zur Vorschau – unbekannte Platzhalter: {foo}, {bar}.'), 'Muster nennt unbekannte Platzhalter');
    $viele = implode(' ', array_map(fn($i) => '{' . str_repeat('x', 150) . $i . '}', range(1, 12))) . ' {letzter}';
    $lang = $rechnungen->musterPdf($mit(['schluss' => $viele, 'schrift' => 'gross']));
    $seiten = vorlagePdfTexte($lang);
    $alle = array_merge(...$seiten);
    pruefe(str_contains(implode('', array_column($alle, 't')), '{letzter}. Sie stehen')
        && array_filter($alle, fn($e) => $e['y'] < 96 && !($e['g'] <= 8.25 && $e['y'] <= 80)) === [], 'Langer Hinweis bricht um und bleibt über der Fußzeile');
} else {
    pruefe(false, 'musterPdf() fehlt');
}

// Plattform-Abrechnung: immer Standard, auch bei übergebener oder gespeicherter Vorlage
$pdo->prepare("INSERT INTO kbs_plattform_abrechnungen (kunde_org_id, art, schluessel, zeitraum_von, zeitraum_bis, rechnung_id)
    VALUES (?, 'monat', 'vorlage-test', '2026-03-01', '2026-03-31', ?)")->execute([$fremd, $eigen]);
$anders = $mit(['logo' => 'aus', 'kopfband' => false, 'schrift' => 'gross']);
pruefe($rechnungen->pdf($eigen, $anders) === $rechnungen->pdf($eigen, RechnungVorlage::standard())
    && str_contains(vorlagePdfText($rechnungen->pdf($eigen, $anders)), '|KI Business Suite|'), 'Plattform-Rechnung ignoriert die Vorlage');
$pdo->exec("DELETE FROM kbs_plattform_abrechnungen WHERE schluessel = 'vorlage-test'");
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = NULL WHERE id = ?')->execute([$o]);
unlink(Logo::ordner() . "/$logoName");

// Seitenumbrüche: nichts außer Fußzeile und Seitenzahl unter y = 100
$zuTief = function (string $pdf): array {
    $tief = [];
    foreach (vorlagePdfTexte($pdf) as $seite) {
        foreach ($seite as $e) {
            // Fußzeile: 7.5 pt (bzw. skaliert) auf y <= 80, Seitenzahl auf y = 40
            if ($e['y'] < 96 && !($e['g'] <= 8.25 && $e['y'] <= 80)) {
                $tief[] = $e;
            }
        }
    }
    return $tief;
};
$seiteMit = function (string $pdf, string $teil): array {
    $seiten = [];
    foreach (vorlagePdfTexte($pdf) as $i => $seite) {
        foreach ($seite as $e) {
            if (str_starts_with($e['t'], $teil)) {
                $seiten[] = $i;
            }
        }
    }
    return $seiten;
};
$viele = [];
for ($i = 1; $i <= 60; $i++) {
    $viele[] = ['text' => "Leistung $i", 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '10,00', 'ust_satz' => 19];
}
$lang = $rechnungen->entwurfSpeichern(null, $basis + ['schluss' => str_repeat('Schlusswort ', 166) . 'Ende.'], $viele);
foreach (['klein', 'normal', 'gross'] as $schrift) {
    $p = $rechnungen->pdf($lang, $mit(['schrift' => $schrift]));
    $seiten = vorlagePdfTexte($p);
    pruefe(count($seiten) >= 2 && $zuTief($p) === [], "60 Positionen und langer Schluss ($schrift): umbrochen, nichts in der Fußzeile");
}
$p = $rechnungen->pdf($entwurf, $mit(['einleitung' => str_repeat("Zeile\n", 120) . 'Ende', 'schluss' => str_repeat("Schluss\n", 120) . 'Ende', 'schrift' => 'gross']));
pruefe(count(vorlagePdfTexte($p)) >= 3 && $zuTief($p) === [], 'Lange Einleitung und viele Schlusszeilen: umbrochen');
$fehler = [];
for ($n = 12; $n <= 34; $n++) {
    $id = $rechnungen->entwurfSpeichern(null, $basis, array_slice($viele, 0, $n));
    $p = $rechnungen->pdf($id, $mit(['schrift' => 'gross']));
    if ($zuTief($p) !== [] || $seiteMit($p, 'Summe netto') !== $seiteMit($p, 'Rechnungsbetrag')) {
        $fehler[] = $n;
    }
    $rechnungen->entwurfLoeschen($id);
}
pruefe($fehler === [], 'Summenblock bleibt zusammen und über der Fußzeile (12 bis 34 Positionen) ' . implode(',', $fehler));
foreach ([$eigen, $gut, $teuer, $lang] as $id) {
    $pdo->prepare("UPDATE kbs_rechnungen SET art = 'rechnung' WHERE id = ?")->execute([$id]);
    $rechnungen->entwurfLoeschen($id);
}
pruefe($rechnungen->pdf($entwurf) === $golden, 'Nach den Vorlagen-Prüfungen wieder byte-gleich');

// Ohne Vorlage unverändert: gestellte Rechnung mit 17 einzeiligen Positionen und langem Betreff (über den Satzrand, aber auf der Seite)
[$ol] = testOrg($pdo, 'vorlage-lang', extra: ['iban' => 'DE89370400440532013000', 'ust_id' => 'DE123456789']);
$firmaL = (new Kontakte($pdo, $ol))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Muster AG', 'strasse' => 'Hauptstraße 5',
    'plz' => '90402', 'ort' => 'Nürnberg']);
$rl = new Rechnungen($pdo, $ol);
$basisL = ['kontakt_id' => $firmaL, 'datum' => '2026-03-02', 'faellig_am' => '2026-03-16'];
$betreffL = 'Leistungen für die Teilprojekte Einkauf und Logistik, Stufe 1 (März 26)';
$id17 = $rl->entwurfSpeichern(null, $basisL + ['betreff' => $betreffL], array_slice($viele, 0, 17));
$rl->stellen($id17);
// Das Vergleichs-PDF trägt eine vierstellige Nummer aus der Zeit vor RE-00001: Solche Rechnungen bleiben unverändert
$pdo->exec("UPDATE kbs_rechnungen SET nummer = 'RE-0001-2026' WHERE id = $id17");
$vergleich17 = __DIR__ . '/dateien/rechnung-17-positionen.pdf';
pruefe(is_file($vergleich17), 'Vergleichs-PDF mit 17 Positionen vorhanden');
pruefe(is_file($vergleich17) && $rl->pdf($id17) === file_get_contents($vergleich17), '17 Positionen, langer Betreff: byte-gleich mit dem alten Stand');
foreach ([16 => 1, 17 => 1, 18 => 1, 19 => 2, 20 => 2] as $n => $soll) {
    $id = $rl->entwurfSpeichern(null, $basisL, array_slice($viele, 0, $n));
    $p = $rl->pdf($id);
    pruefe(count(vorlagePdfTexte($p)) === $soll && $zuTief($p) === [], "$n einzeilige Positionen: $soll Seite(n), nichts in der Fußzeile");
}

// ---------- Gestellte Rechnungen behalten ihre Vorlage ----------
[$of, $ofAdmin] = testOrg($pdo, 'vorlage-fest', extra: ['iban' => 'DE89370400440532013000', 'ust_id' => 'DE123456789']);
$firmaF = (new Kontakte($pdo, $of))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Muster AG', 'strasse' => 'Hauptstraße 5',
    'plz' => '90402', 'ort' => 'Nürnberg']);
$rf = new Rechnungen($pdo, $of);
$vf = new RechnungVorlage($pdo, $of);
$basisF = ['kontakt_id' => $firmaF, 'datum' => '2026-03-02', 'faellig_am' => '2026-03-16'];
$standard = RechnungVorlage::standard();
$archivF = Archiv::fuerOrg($pdo, $of, $ofAdmin);
pruefe($archivF !== null, 'Archiv ist für die Test-Organisation aktiv');
$kopie = function (int $id) use (&$archivF): ?string {
    $eintraege = $archivF?->zuBezug('rechnung', $id) ?? [];
    return count($eintraege) === 1 ? $archivF->inhalt($eintraege[0]) : null;
};

$vf->speichern(['betreff' => 'Alte Fassung {nummer}', 'einleitung' => 'Alte Einleitung.', 'logo' => 'aus', 'kopfband' => '']);
$fest = $rf->entwurfSpeichern(null, $basisF, $position);
$offenerEntwurf = $rf->entwurfSpeichern(null, $basisF, $position);
pruefe($roh("SELECT vorlage FROM kbs_rechnungen WHERE id = $fest") === null, 'Entwurf hält keine Vorlage fest');
$nrFest = $rf->stellen($fest);
$beimStellen = $rf->pdf($fest);
$entwurfAlt = $rf->pdf($offenerEntwurf);
pruefe($beimStellen !== $rf->pdf($fest, $standard) && str_contains(vorlagePdfText($beimStellen), "|Alte Fassung $nrFest|"), 'Gestellt: mit der gültigen Vorlage');
pruefe(str_starts_with((string)$roh("SELECT vorlage FROM kbs_rechnungen WHERE id = $fest"), 'kbs1:'), 'Festgehaltene Vorlage ist verschlüsselt');

$vf->speichern(['betreff' => 'Neue Fassung {nummer}', 'einleitung' => 'Neue Einleitung.', 'schrift' => 'gross']);
pruefe($rf->pdf($fest) === $beimStellen, 'Vorlage geändert: gestellte Rechnung bleibt gleich');
pruefe($rf->pdf($offenerEntwurf) !== $entwurfAlt && str_contains(vorlagePdfText($rf->pdf($offenerEntwurf)), '|Neue Einleitung.|'),
    'Vorlage geändert: Entwurf ändert sich');
pruefe($kopie($fest) === $rf->pdf($fest), 'Archivkopie entspricht pdf()');
pruefe(str_contains(vorlagePdfText($rf->pdf($fest, $vf->laden())), '|Neue Einleitung.|'), 'Übergebene Vorlage geht auch bei gestellten Rechnungen vor');

$rf->stornieren($fest);
pruefe(str_contains(vorlagePdfText($rf->pdf($fest)), '|Alte Einleitung.|'), 'Stornierte Rechnung behält ihre Vorlage');

$pdo->prepare('UPDATE kbs_rechnungen SET vorlage = NULL WHERE id = ?')->execute([$fest]);
pruefe($rf->pdf($fest) === $rf->pdf($fest, $standard), 'Gestellt ohne festgehaltenen Stand: Standardvorlage');
$pdo->prepare('UPDATE kbs_rechnungen SET vorlage = ? WHERE id = ?')->execute([Tresor::zu($of, '{"logo":"aus","unsinn":1}'), $fest]);
pruefe($rf->pdf($fest) === $rf->pdf($fest, $mit(['logo' => 'aus'])), 'Älterer, unvollständiger Stand wird mit dem Standard ergänzt');

// Betreiber mit eigener Vorlage: Plattform-Rechnung (Verknüpfung entsteht wie in PlattformAbrechnung vor dem Stellen)
$platt = $rf->entwurfSpeichern(null, $basisF, $position);
$pdo->prepare("INSERT INTO kbs_plattform_abrechnungen (kunde_org_id, art, schluessel, zeitraum_von, zeitraum_bis, rechnung_id)
    VALUES (?, 'monat', 'vorlage-fest', '2026-03-01', '2026-03-31', ?)")->execute([$of, $platt]);
$rf->stellen($platt);
$t = vorlagePdfText((string)$kopie($platt));
pruefe($kopie($platt) === $rf->pdf($platt) && str_contains($t, '|KI Business Suite|') && !str_contains($t, 'Neue Einleitung.') && !str_contains($t, 'Neue Fassung'),
    'Plattform-Rechnung und Archivkopie ohne Vorlagentexte');
$pdo->exec("DELETE FROM kbs_plattform_abrechnungen WHERE schluessel = 'vorlage-fest'");
pruefe(!str_contains(vorlagePdfText($rf->pdf($platt)), 'Neue Einleitung.'), 'Plattform-Rechnung hält auch keine Kundenvorlage fest');

// ---------- Nachrüsten einer bestehenden Datenbank ohne Spalte und Tabellen ----------
$pdo->exec('ALTER TABLE kbs_rechnungen DROP COLUMN vorlage');
$pdo->exec('DROP TABLE kbs_rechnung_vorlagen');
$pdo->exec('DROP TABLE kbs_rechnung_briefpapier');
Db::nachruesten($pdo);
Db::nachruesten($pdo);
$da = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME IN ('kbs_rechnung_vorlagen', 'kbs_rechnung_briefpapier')")->fetchColumn();
$typ = $pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_rechnungen' AND COLUMN_NAME = 'vorlage'")->fetchColumn();
pruefe($da === 2 && strtolower((string)$typ) === 'mediumtext', 'Nachrüsten legt Spalte und Tabellen an');
