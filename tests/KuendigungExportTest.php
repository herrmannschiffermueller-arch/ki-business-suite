<?php
// Datenexport nach der Kündigung: CSV je Tabelle, Rechnungs-PDFs, ohne angemeldeten Benutzer (Cron)
$pdo = Db::get();

/** Liest ein von ZipSchreiber geschriebenes ZIP: Name => Inhalt (doppelte Namen bekommen ein „#2“). */
$entpacken = static function (string $pfad): array {
    $roh = (string)file_get_contents($pfad);
    $aus = [];
    $i = 0;
    while (substr($roh, $i, 4) === "PK\x03\x04") {
        $k = unpack('Vsig/vv/vf/vm/vt/vd/Vcrc/Vc/Vu/vn/ve', substr($roh, $i, 30));
        $name = substr($roh, $i + 30, $k['n']);
        $daten = substr($roh, $i + 30 + $k['n'] + $k['e'], $k['c']);
        $aus[isset($aus[$name]) ? "$name#2" : $name] = $k['m'] === 8 ? (string)gzinflate($daten) : $daten;
        $i += 30 + $k['n'] + $k['e'] + $k['c'];
    }
    return $aus;
};
/** CSV-Text (mit BOM) als Liste von Zeilen Spalte => Wert. */
$lesen = static function (string $csv): array {
    $f = fopen('php://temp', 'w+');
    fwrite($f, substr($csv, 3));
    rewind($f);
    $kopf = fgetcsv($f, null, ';', '"', '');
    $zeilen = [];
    while (($z = fgetcsv($f, null, ';', '"', '')) !== false) {
        $zeilen[] = array_combine($kopf, $z);
    }
    fclose($f);
    return $zeilen;
};

$anhangOrdner = sys_get_temp_dir() . '/kbs-export-anhang-test-' . getmypid();
RechnungAnhaenge::setzeBasis($anhangOrdner);

/** Organisation mit Kontakt, einer offenen, einer stornierten Rechnung, einem Entwurf und einem Anhang. */
$aufbauen = static function (string $kuerzel, string $marke) use ($pdo): array {
    [$org, $ben] = testOrg($pdo, $kuerzel, 'euer', ['ust_id' => 'DE123456789']);
    $kontakte = new Kontakte($pdo, $org);
    $kontakt = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => "$marke Kunde AG", 'email' => "kunde@$kuerzel.test"]);
    $re = new Rechnungen($pdo, $org);
    $neu = static fn(string $betreff): int => $re->entwurfSpeichern(null, ['kontakt_id' => $kontakt, 'datum' => '2026-11-02', 'betreff' => "$marke $betreff"],
        [['text' => "$marke Beratung", 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '100,00', 'ust_satz' => 19]]);
    $offen = $neu('offen');
    $storniert = $neu('storniert');
    $entwurf = $neu('Entwurf');
    $nrOffen = $re->stellen($offen);
    $nrStorniert = $re->stellen($storniert);
    $re->stornieren($storniert);
    $anhang = (new RechnungAnhaenge($pdo, $org))->speichern($offen, '', $ben, "$marke Anhanginhalt", 'Nachweis..2026.txt');
    return compact('org', 'ben', 'kontakt', 'offen', 'storniert', 'entwurf', 'nrOffen', 'nrStorniert', 'anhang');
};
$a = $aufbauen('kx-eigen', 'Ahorn');
$b = $aufbauen('kx-zweit', 'Zebrafremd');

$kontakte = new Kontakte($pdo, $a['org']);
$formel = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => '=1+1', 'ort' => '-5', 'strasse' => '-1+2', 'plz' => '@SUM',
    'telefon' => '+4915112345', 'land' => '-12,50', 'notiz' => "Zeile 1;\n\"Zeile\" 2 – Öl"]);

$ex = new OrgExport($pdo, $a['org']);

// CSV einer Tabelle
$csv = $ex->csv('kbs_kontakte');
pruefe(str_starts_with($csv, "\xEF\xBB\xBF") && str_starts_with(substr($csv, 3), 'id;') && str_contains(strtok($csv, "\n"), ';org_id;'), 'CSV: UTF-8 mit BOM, Semikolon, Kopfzeile');
$z = array_column($lesen($csv), null, 'id')[$formel];
pruefe($z['firmenname'] === "'=1+1" && $z['strasse'] === "'-1+2" && $z['plz'] === "'@SUM" && $z['telefon'] === "'+4915112345", 'CSV: Formelzellen entschärft');
pruefe($z['ort'] === '-5' && $z['land'] === '-12,50', 'CSV: reine Zahlen (negativ, mit Komma) unverändert');
pruefe($z['notiz'] === "Zeile 1;\n\"Zeile\" 2 – Öl", 'CSV: Semikolon, Zeilenumbruch, Anführungszeichen und Umlaute bleiben erhalten');
pruefe(str_contains($csv, 'Ahorn Kunde AG') && !str_contains($csv, 'Zebrafremd') && !str_contains($csv, Tresor::PRAEFIX), 'CSV: entschlüsselt, nur die eigene Organisation');
$csvBen = $lesen($ex->csv('kbs_benutzer'));
pruefe(count($csvBen) === 1 && $csvBen[0]['passwort_hash'] === '' && $csvBen[0]['email'] === 'admin@kx-eigen.test', 'CSV: Benutzer ohne Passwort-Hash');
KiModelle::zugangSpeichern($pdo, $a['org'], 'bedrock', 'export-schluessel-1', ['anthropic.claude-opus-5-5'], 'eu-west-1', null, ['kennung' => 'AKIAEXAMPLE1234567890', 'geheim' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY']);
$csvKi = $lesen($ex->csv('kbs_agent_zugaenge'))[0];
pruefe($csvKi['anbieter'] === 'bedrock' && $csvKi['schluessel'] === '' && $csvKi['aws_zugang'] === '', 'CSV: KI-Zugang ohne API-Schlüssel und ohne AWS-Zugang');
$csvOrg = $lesen($ex->csv('kbs_organisationen'))[0];
pruefe($csvOrg['daten_schluessel'] === '' && $csvOrg['freigabe_schluessel'] === '' && $csvOrg['agent_schluessel'] === '' && $csvOrg['mkt_smtp'] === ''
    && $csvOrg['name'] === 'Test kx-eigen GmbH', 'CSV: interne Schlüssel fehlen, Stammdaten lesbar');
$leer = $ex->csv('kbs_fahrten');
pruefe(str_starts_with($leer, "\xEF\xBB\xBF") && str_contains($leer, ';org_id;') && substr_count($leer, "\n") === 1, 'CSV: leere Tabelle hat nur die Kopfzeile');
pruefe(count($lesen($ex->csv('kbs_rechnung_positionen'))) === 3, 'CSV: Kindtabelle ohne org_id nur mit eigenen Zeilen');

// ZIP ohne angemeldeten Benutzer (wie im Cron), zweite Organisation vorhanden
$sitzungVorher = $_SESSION ?? null;
unset($_SESSION);
try {
    Tresor::vergessen();
    $ziel = tempnam(sys_get_temp_dir(), 'kbs-export-');
    $u = $ex->zipSchreiben($ziel);
    pruefe(!isset($_SESSION), 'Export ohne Sitzung, es wird auch keine angelegt');
} finally {
    if ($sitzungVorher !== null) {
        $_SESSION = $sitzungVorher;
    }
}
$zip = $entpacken($ziel);
$alleDa = true;
foreach ($ex->tabellen() as $i => $t) {
    $nr = sprintf('%02d_%s', $i + 1, $t);
    $alleDa = $alleDa && isset($zip["sql/$nr.sql"], $zip["csv/$nr.csv"]) && str_starts_with($zip["csv/$nr.csv"], "\xEF\xBB\xBF");
}
pruefe($alleDa, 'ZIP enthält je Tabelle SQL und CSV');
$pdfs = array_values(array_filter(array_keys($zip), static fn($n) => str_starts_with($n, 'rechnungen-pdf/')));
$mitKunde = static fn(string $nr): string => substr($nr, 0, -5) . '-Ahorn-Kunde-AG' . substr($nr, -5);
$soll = ["rechnungen-pdf/{$mitKunde($a['nrOffen'])}.pdf", "rechnungen-pdf/{$mitKunde($a['nrStorniert'])}_storniert.pdf"];
pruefe($pdfs === $soll && $u['rechnungen'] === $soll, 'PDF der gestellten und der stornierten (Zusatz „_storniert“) Rechnung, kein Entwurf');
pruefe(str_starts_with($zip[$soll[0]] ?? '', '%PDF') && str_starts_with($zip[$soll[1]] ?? '', '%PDF')
    && str_contains($zip[$soll[0]], 'Ahorn') && str_contains($zip[$soll[1]], 'Ahorn'), 'Die PDFs sind echte PDFs der eigenen Rechnungen');
$fremd = array_filter($zip, static fn($inhalt, $name) => str_contains($inhalt, 'Zebrafremd') || str_contains($inhalt, 'kx-zweit') || str_contains($name, 'kx-zweit'), ARRAY_FILTER_USE_BOTH);
pruefe($b['nrOffen'] === $a['nrOffen'] && $fremd === [], 'Nirgends Daten der zweiten Organisation (trotz gleicher Rechnungsnummern)');
$anhangPfad = "dateien/rechnungen/{$a['nrOffen']}/{$a['anhang']}_Nachweis.2026.txt";
pruefe(($zip[$anhangPfad] ?? '') === 'Ahorn Anhanginhalt' && in_array($anhangPfad, $u['dateien'], true), 'Dateiname mit „..“ bricht den Export nicht ab');
pruefe(array_diff([...$u['dateien'], ...$u['rechnungen']], array_keys($zip)) === [] && $u['fehlend'] === [], 'Übersicht nennt nur vorhandene Einträge, nichts fehlt');
$lm = $zip['LIESMICH.txt'] ?? '';
pruefe(str_contains($lm, 'csv/') && str_contains($lm, 'rechnungen-pdf/') && str_contains($lm, 'Aufbewahrung') && str_contains($lm, $soll[0])
    && str_contains($lm, 'Storniert: ' . $a['nrStorniert']) && str_contains($lm, '_storniert') && !str_contains($lm, 'Nicht exportiert'), 'LIESMICH nennt csv/, rechnungen-pdf/, Aufbewahrung und Stornos');
@unlink($ziel);

// Unsichere und gleich lautende Rechnungsnummern, auch mit dem Zusatz der Stornos
$nummer = $pdo->prepare('UPDATE kbs_rechnungen SET nummer = ?, status = ? WHERE id = ?');
$nummer->execute(['_RE_1_storniert', 'offen', $a['offen']]);
$nummer->execute(['../re/1', 'storniert', $a['storniert']]);
$nummer->execute(['/RE/1_storniert', 'offen', $a['entwurf']]);
$ziel = tempnam(sys_get_temp_dir(), 'kbs-export-');
$u = $ex->zipSchreiben($ziel);
$zip = $entpacken($ziel);
@unlink($ziel);
$klein = array_map('strtolower', $u['rechnungen']);
pruefe(count($u['rechnungen']) === 3 && count(array_unique($klein)) === 3
    && preg_grep('~^rechnungen-pdf/[A-Za-z0-9_-][A-Za-z0-9._-]*\.pdf$~', $u['rechnungen']) === $u['rechnungen']
    && !str_contains(implode('', $u['rechnungen']), '..') && array_diff($u['rechnungen'], array_keys($zip)) === [], 'Rechnungsnummern als Dateinamen sicher und ohne Kollision');
pruefe(($u['rechnungen'][1] ?? '') === "rechnungen-pdf/_re_1-{$a['storniert']}_storniert.pdf", 'Storno behält den Zusatz am Ende, auch bei einer Kollision');
$nummer->execute([$a['nrOffen'], 'offen', $a['offen']]);
$nummer->execute([$a['nrStorniert'], 'storniert', $a['storniert']]);
$nummer->execute([null, 'entwurf', $a['entwurf']]);

// Gleich lautende Profilbilder: der Ausweichname kann selbst schon vergeben sein
$png = KBS_WURZEL . '/assets/img/favicon.png';
$benutzer = [];
foreach (['eins', 'zwei', 'drei'] as $n) {
    $id = (new Benutzer($pdo, $a['org']))->anlegen(['name' => "Bild $n", 'email' => "$n@kx-eigen.test", 'benutzername' => "kx-bild-$n",
        'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
    Profilbild::hochladen($pdo, $a['org'], $id, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $png, 'size' => filesize($png)], false);
    $benutzer[] = $id;
}
$umbenennen = $pdo->prepare('UPDATE kbs_benutzer SET benutzername = ? WHERE id = ?');
$umbenennen->execute(["kx.n-{$benutzer[2]}", $benutzer[0]]);
$umbenennen->execute(['kx.n', $benutzer[1]]);
$umbenennen->execute(['kx..n', $benutzer[2]]);
$ziel = tempnam(sys_get_temp_dir(), 'kbs-export-');
$u = $ex->zipSchreiben($ziel);
$zip = $entpacken($ziel);
@unlink($ziel);
$bilder = preg_grep('~^dateien/profilbilder/~', array_keys($zip));
pruefe(count($bilder) === 3 && preg_grep('~#2$~', $bilder) === [] && count(preg_grep('~^dateien/profilbilder/~', $u['dateien'])) === 3,
    'Profilbilder mit gleich lautenden Namen überschreiben sich nicht');
foreach ($benutzer as $id) {
    Profilbild::entfernen($pdo, $a['org'], $id);
}

// Fehlende Datei: wird wie bisher übersprungen, aber ausgewiesen
$datei = (string)$pdo->query('SELECT datei FROM kbs_rechnung_anhaenge WHERE id = ' . (int)$a['anhang'])->fetchColumn();
unlink("$anhangOrdner/{$a['org']}/$datei");
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([str_repeat('0', 32) . '.png', $a['org']]);
$pdo->prepare('UPDATE kbs_benutzer SET profilbild = ? WHERE id = ?')->execute([str_repeat('1', 32) . '.bin', $a['ben']]);
$ziel = tempnam(sys_get_temp_dir(), 'kbs-export-');
$u = $ex->zipSchreiben($ziel);
$zip = $entpacken($ziel);
@unlink($ziel);
$fehlt = implode("\n", $u['fehlend']);
pruefe(count($u['fehlend']) === 3 && str_contains($fehlt, 'Logo') && str_contains($fehlt, 'admin-kx-eigen') && str_contains($fehlt, $a['nrOffen']),
    'Fehlende Dateien (Logo, Profilbild, Anhang) stehen in der Übersicht');
pruefe(str_contains($zip['LIESMICH.txt'], 'Nicht exportiert') && str_contains($zip['LIESMICH.txt'], $u['fehlend'][0]), 'LIESMICH nennt die fehlenden Dateien');
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = NULL WHERE id = ?')->execute([$a['org']]);
$pdo->prepare('UPDATE kbs_benutzer SET profilbild = NULL WHERE id = ?')->execute([$a['ben']]);

// Fehlt eine Archivdatei, wird auch das ausgewiesen
$archiv = $pdo->query("SELECT id, archivnummer, datei FROM kbs_archiv WHERE org_id = {$a['org']} AND status = 'aktiv' ORDER BY id LIMIT 1")->fetch();
pruefe((bool)$archiv, 'Vorbedingung: gestellte Rechnung liegt im Archiv');
if ($archiv) {
    $pdo->prepare('UPDATE kbs_archiv SET datei = ? WHERE id = ?')->execute(['0/2026/01/' . str_repeat('2', 32) . '.bin', $archiv['id']]);
    $ziel = tempnam(sys_get_temp_dir(), 'kbs-export-');
    $u = $ex->zipSchreiben($ziel);
    @unlink($ziel);
    pruefe(str_contains(implode("\n", $u['fehlend']), $archiv['archivnummer']), 'Fehlende Archivdatei steht in der Übersicht');
    $pdo->prepare('UPDATE kbs_archiv SET datei = ? WHERE id = ?')->execute([$archiv['datei'], $archiv['id']]);
}

// Lässt sich ein PDF nicht erzeugen, bricht der Export ab und hinterlässt kein halbes ZIP
$pdo->prepare('DELETE FROM kbs_rechnung_positionen WHERE rechnung_id = ?')->execute([$a['storniert']]);
$ziel = tempnam(sys_get_temp_dir(), 'kbs-export-');
$meldung = '';
try {
    $ex->zipSchreiben($ziel);
} catch (RuntimeException $e) {
    $meldung = $e->getMessage();
}
clearstatcache();
pruefe(str_contains($meldung, $a['nrStorniert']) && !is_file($ziel), 'PDF-Fehler bricht den Export mit der Rechnungsnummer ab, kein halbes ZIP');
@unlink($ziel);

// Grenzen des ZIP-Formats (ohne ZIP64): lieber abbrechen als ein kaputtes ZIP als gelungen melden
$grenze = static function (callable $f): string {
    try {
        $f();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
};
$ziel = tempnam(sys_get_temp_dir(), 'kbs-zip-');
$voll = new ZipSchreiber($ziel);
for ($i = 1; $i <= 0xFFFE; $i++) {
    $voll->hinzufuegen("e/$i", '');
}
pruefe(str_contains($grenze(static fn() => $voll->hinzufuegen('e/zuviel', '')), 'Einträge'), 'ZIP: der 65.535. Eintrag wird abgelehnt');
$voll->schliessen();
$ende = unpack('Vsig/vd/vds/vn/vgesamt/Vgroesse/Vstart/vk', (string)file_get_contents($ziel, false, null, filesize($ziel) - 22));
pruefe($ende['gesamt'] === 0xFFFE, 'ZIP: 65.534 Einträge sind noch richtig gezählt');
unset($voll);
@unlink($ziel);

// Position kurz vor 4 GiB vortäuschen, statt Gigabytes zu schreiben
$position = new ReflectionProperty(ZipSchreiber::class, 'position');
$ziel = tempnam(sys_get_temp_dir(), 'kbs-zip-');
$gross = new ZipSchreiber($ziel);
$position->setValue($gross, 0xFFFFFFFF - 10);
pruefe(str_contains($grenze(static fn() => $gross->hinzufuegen('a.txt', 'Hallo')), '4 GiB'), 'ZIP: Eintrag jenseits von 4 GiB wird abgelehnt');
clearstatcache();
pruefe(filesize($ziel) === 0, 'ZIP: dabei wird nichts geschrieben');
$position->setValue($gross, 0);
$gross->hinzufuegen('a.txt', 'Hallo');
$position->setValue($gross, 0xFFFFFFFF - 10);
pruefe(str_contains($grenze(static fn() => $gross->schliessen()), '4 GiB'), 'ZIP: auch das Inhaltsverzeichnis darf 4 GiB nicht überschreiten');
pruefe($grenze(static fn() => $gross->schliessen()) === '' && @unlink($ziel), 'ZIP: nach dem Abbruch ist die Datei geschlossen und löschbar');

// Die Größen eines Eintrags: die Prüfung selbst, ohne einen 4-GiB-Text anzulegen
$groessen = new ReflectionMethod(ZipSchreiber::class, 'groessePruefen');
pruefe($grenze(static fn() => $groessen->invoke(null, 'a', 0xFFFFFFFF, 0xFFFFFFFF)) === ''
    && str_contains($grenze(static fn() => $groessen->invoke(null, 'a', 0x100000000, 10)), '4 GiB')
    && str_contains($grenze(static fn() => $groessen->invoke(null, 'a', 10, 0x100000000)), '4 GiB'), 'ZIP: Größe roh oder gepackt über 4 GiB wird abgelehnt');

foreach ([$a['org'], $b['org']] as $o) {
    RechnungAnhaenge::dateienDerOrganisationLoeschen($o);
}
@rmdir($anhangOrdner);
RechnungAnhaenge::setzeBasis(null);
