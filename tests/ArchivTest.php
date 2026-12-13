<?php
// App „Archiv“: Freischaltung und Paket, Menü, Ablage (verschlüsselt, Nummer, Frist), Mandantentrennung, Personal nur für
// Administratoren, Suche über verschlüsselte Angaben, Versionen, Quelle entfernt, Vernichtung, Integritätsprüfung mit
// Manipulation, Prüfer-Export, automatische Ablage aus Rechnungen, Personal und FIBU, Bestand übernehmen, Export, Löschen.
$pdo = Db::get();

// ---------- App, Paket und Menü ----------
pruefe(isset(Apps::SCHALTBAR['archiv']) && Apps::ausPfad('archiv/eintrag.php') === 'archiv' && in_array('archiv', Apps::PAKETE['finanzen'][2], true)
    && array_key_exists('archiv', Apps::preise($pdo)), 'Archiv gehört zum Paket Finanzen und hat einen Preis als Zusatz');
pruefe(!in_array('archiv', Apps::paketOhne('verein'), true) && !in_array('archiv', Apps::PAKETE['verein'][2], true),
    'Zur Vereinsverwaltung zusätzlich buchbar, aber nicht im Paketpreis');
$verein = ['apps_aus' => '', 'testzeitraum' => 0, 'paket' => 'verein'];
pruefe(Apps::an($verein, 'archiv') && !Apps::an(['apps_aus' => 'archiv'] + $verein, 'archiv') && !Apps::an($verein, 'crm'),
    'Mit Vereinsverwaltung: Archiv nach Buchung an, CRM bleibt aus');
pruefe(Apps::auswahlPruefen(['verein'], ['archiv', 'crm']) === [['verein'], ['archiv']], 'Auswahl mit Vereinsverwaltung behält das Archiv');
$test = ['apps_aus' => '', 'testzeitraum' => 1, 'freigegeben_am' => date('Y-m-d H:i:s')];
pruefe(Apps::an($test, 'archiv') && !Apps::an($test + ['paket' => 'verein'], 'archiv'), 'Testzeitraum: Archiv frei, mit Vereinsverwaltung nur die Apps des Pakets');
$k = Apps::kosten(['paket_verein' => 5000, 'archiv' => 900], ['verein'], ['archiv']);
pruefe($k['netto'] === 5900 && in_array('archiv', array_column($k['apps'], 0), true), 'Kosten: Paketpreis plus Archiv einzeln');
$gruppen = array_column(menueGruppen(['fibu_modus' => 'euer']), 3, 0);
$finanzen = array_column(array_slice($gruppen['finanzen'], 0, 3), 2);
pruefe($finanzen === ['fibu', 'archiv', 'rechnungen'], 'Menü Finanzen: FIBU, Archiv, Rechnungen (EÜR-Auswertung über die FIBU), danach der Abschnitt Einkauf');
$vg = array_column(menueGruppen(['fibu_modus' => 'doppik', 'paket' => 'verein']), 3, 0);
pruefe(in_array('archiv', array_column($vg['verein'], 2), true), 'Pull-Down Vereinsverwaltung enthält das Archiv');

// ---------- Ablage ----------
[$org, $adminId] = testOrg($pdo, 'arch-a', 'euer', ['steuernummer' => '203/111/22222']);
[$fremd, $fremdAdmin] = testOrg($pdo, 'arch-b', 'euer');
$a = Archiv::fuerOrg($pdo, $org, $adminId);
pruefe($a !== null, 'Archiv für die Organisation freigeschaltet (alle Apps an)');
$pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$id = $a->ablegen($pdf, 'Miete Januar.pdf', 'manuell', 'buchungsbeleg', null, null, '2026-01-15', null, ['schlagwoerter' => 'Miete Büro', 'beschreibung' => 'Mietvertrag Marktplatz']);
$e = $a->finden($id);
pruefe($e['archivnummer'] === 'AR-000001-' . date('Y') && $e['dateiname'] === 'Miete Januar.pdf' && $e['mime'] === 'application/pdf'
    && $e['sha256'] === hash('sha256', $pdf) && $e['aufbewahren_bis'] === '2034-12-31', 'Abgelegt: Nummer, Name, Typ, Prüfsumme, Frist 8 Jahre ab Belegjahr');
$roh = $pdo->query("SELECT CONCAT('#', dateiname), CONCAT('#', schlagwoerter) FROM kbs_archiv WHERE id = $id")->fetch(PDO::FETCH_NUM);
$aufPlatte = (string)file_get_contents(Archiv::basis() . '/' . $e['datei']);
pruefe(!str_contains($roh[0], 'Miete') && !str_contains($roh[1], 'Büro') && !str_contains($aufPlatte, '%PDF') && $a->inhalt($e) === $pdf,
    'Name, Schlagwörter und Datei verschlüsselt, Inhalt unverändert lesbar');
pruefe(!is_writable(Archiv::basis() . '/' . $e['datei']), 'Archivdatei schreibgeschützt');
$id2 = $a->ablegen("Kontoauszug\n", 'auszug.txt', 'manuell', 'sonstiges');
pruefe($a->finden($id2)['archivnummer'] === 'AR-000002-' . date('Y') && $a->finden($id2)['aufbewahren_bis'] === (date('Y') + 10) . '-12-31', 'Fortlaufende Nummer, Frist ohne Belegdatum ab Ablagejahr');
erwarteFehler(fn() => $a->ablegen('<?php echo 1;', 'boese.php', 'manuell', 'sonstiges'), 'nicht erlaubtes Format', 'PHP-Datei abgelehnt');
erwarteFehler(fn() => $a->ablegen('', 'leer.pdf', 'manuell', 'sonstiges'), 'leer', 'Leere Datei abgelehnt');
erwarteFehler(fn() => $a->ablegen($pdf, 'x.pdf', 'manuell', 'gibtsnicht'), 'Dokumentart', 'Unbekannte Dokumentart abgelehnt');
$tmp = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($tmp, "Datum;Text;Betrag\n01.01.2026;Miete;-500,00\n");
[$inhalt, $name] = Archiv::uploadLesen(['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'name' => '../../liste.csv'], false);
pruefe($name === 'liste.csv' && Archiv::mimeTyp($inhalt, $name) === 'text/csv', 'Upload: Pfad aus dem Namen entfernt, CSV erkannt');
erwarteFehler(fn() => Archiv::uploadLesen(['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'name' => 'liste.csv']), 'nicht hochgeladen', 'Nur echte Uploads (is_uploaded_file)');

// ---------- Mandantentrennung ----------
$b = new Archiv($pdo, $fremd, $fremdAdmin);
pruefe($b->finden($id) === null && $b->suchen([])['gesamt'] === 0 && $b->absoluterPfad($e['datei']) === null, 'Andere Organisation sieht weder Eintrag noch Datei');
erwarteFehler(fn() => $b->metadatenAendern($id, 'x', 'y', true), 'nicht gefunden', 'Andere Organisation kann nichts ändern');
erwarteFehler(fn() => $b->ablegen($pdf, 'v2.pdf', 'manuell', 'sonstiges', null, null, null, $id), 'keine neue Version', 'Keine Version zu fremdem Eintrag');

// ---------- Suche, Angaben, Versionen ----------
pruefe($a->suchen(['q' => 'büro miete'])['gesamt'] === 1 && $a->suchen(['q' => 'AR-000002'])['gesamt'] === 1 && $a->suchen(['q' => 'gibtsnicht'])['gesamt'] === 0,
    'Suche über verschlüsselte Schlagwörter und Archivnummer (jedes Wort muss passen)');
pruefe($a->suchen(['dokumentart' => 'sonstiges'])['gesamt'] === 1 && $a->suchen(['status' => 'frei'], false, 1, 50, '2035-01-01')['gesamt'] === 1,
    'Filter Dokumentart und „frei zur Vernichtung“');
pruefe($a->metadatenAendern($id, 'Miete Büro 2026', 'neu') && !$a->metadatenAendern($id, 'Miete Büro 2026', 'neu')
    && $a->finden($id)['schlagwoerter'] === 'Miete Büro 2026', 'Schlagwörter geändert, ohne Änderung nichts protokolliert');
$v2 = $a->ablegen($pdf . "% v2\n", 'Miete Januar korrigiert.pdf', 'manuell', 'buchungsbeleg', null, null, '2026-01-15', $id);
pruefe(array_column($a->versionen($id), 'id') === [$id, $v2] && array_column($a->versionen($v2), 'id') === [$id, $v2], 'Versionskette');
$aktionen = array_column($a->protokollZu($id), 'aktion');
pruefe($aktionen === ['ablegen', 'metadaten'] && $a->protokollZu($id)[0]['benutzer_name'] === "Admin arch-a"
    && array_column($a->protokollZu($v2), 'aktion') === ['neue_version'], 'Protokoll je Eintrag mit Benutzer');

// ---------- Personal nur für Administratoren ----------
$pid = $a->ablegen($pdf, 'Arbeitsvertrag.pdf', 'personal', 'personalunterlage');
pruefe($a->finden($pid) === null && $a->finden($pid, true) !== null && $a->suchen([])['gesamt'] === 3 && $a->suchen([], true)['gesamt'] === 4,
    'Personalunterlagen nur mit Administratorrechten sichtbar');

// ---------- Vernichten ----------
erwarteFehler(fn() => $a->vernichten($id2, 'zu früh'), 'läuft noch bis', 'Vernichtung vor Fristablauf abgelehnt');
erwarteFehler(fn() => $a->vernichten($id2, ' ', '2099-01-01'), 'Begründung', 'Vernichtung nur mit Begründung');
$pfad2 = Archiv::basis() . '/' . $a->finden($id2)['datei'];
$a->vernichten($id2, 'Frist abgelaufen', '2099-01-01');
pruefe($a->finden($id2)['status'] === 'vernichtet' && !is_file($pfad2) && $a->inhalt($a->finden($id2)) === null, 'Vernichtet: Datei weg, Eintrag bleibt');
erwarteFehler(fn() => $a->vernichten($id2, 'nochmal', '2099-01-01'), 'bereits vernichtet', 'Nicht zweimal vernichten');

// ---------- Integrität ----------
$p = $a->pruefen();
pruefe($p['kette_ok'] && $p['fehler'] === [] && $p['dateien_geprueft'] === 3, 'Prüfung ohne Befund');
pruefe($a->letztePruefung() !== null && !empty($a->letztePruefung()['details']['kette_ok']), 'Prüfung protokolliert');
$pfadV2 = Archiv::basis() . '/' . $a->finden($v2)['datei'];
$original = (string)file_get_contents($pfadV2);
@chmod($pfadV2, 0644);
file_put_contents($pfadV2, Tresor::zu($org, 'gefälscht'));
$p = $a->pruefen();
pruefe(in_array('Datei wurde verändert', array_column($p['fehler'], 'problem'), true), 'Ausgetauschte Datei wird erkannt');
file_put_contents($pfadV2, $original);
$zeile = (int)$pdo->query("SELECT MIN(id) FROM kbs_archiv_protokoll WHERE org_id = $org")->fetchColumn();
$pdo->prepare('UPDATE kbs_archiv_protokoll SET details = ? WHERE id = ?')->execute([Tresor::zu($org, '{"manipuliert":true}'), $zeile]);
$p = $a->pruefen();
pruefe(!$p['kette_ok'] && str_contains((string)$p['kette_fehler'], (string)$zeile), 'Veränderte Protokollzeile bricht die Kette');
$pdo->prepare("UPDATE kbs_archiv SET aufbewahren_bis = '2027-12-31' WHERE id = ?")->execute([$v2]);
pruefe(in_array('Angaben weichen vom Protokoll ab', array_column($a->pruefen()['fehler'], 'problem'), true), 'Verkürzte Frist fällt auf');
pruefe($b->pruefen()['kette_ok'], 'Kette der anderen Organisation bleibt unberührt');

// ---------- Prüfer-Export ----------
$zip = tempnam(sys_get_temp_dir(), 'kbs-zip');
$n = $a->exportZip(date('Y') . '-01-01', date('Y-12-31'), $zip);
$zipInhalt = (string)file_get_contents($zip);
pruefe($n === 4 && str_contains($zipInhalt, 'index.csv') && str_contains($zipInhalt, 'protokoll.csv') && str_contains($zipInhalt, 'dateien/AR-000001-'),
    'Prüfer-Export mit Index, Protokoll und Dateien');
erwarteFehler(fn() => $a->exportZip('2026-12-31', '2026-01-01', $zip), 'Zeitraum', 'Ungültiger Zeitraum abgelehnt');
@unlink($zip);

// ---------- Automatische Ablage aus den Apps ----------
$kontakt = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Markt 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'kunde' => 1]);
$rech = new Rechnungen($pdo, $org);
$rid = $rech->entwurfSpeichern(null, ['kontakt_id' => $kontakt, 'datum' => '2026-11-10', 'faellig_tage' => 14], [['text' => 'Beratung', 'menge' => '1', 'einzelpreis' => '100,00', 'ust_satz' => 19]]);
$nr = $rech->stellen($rid);
$re = $a->zuBezug('rechnung', $rid);
pruefe(count($re) === 1 && $re[0]['dateiname'] === $nr . '.pdf' && $re[0]['quelle'] === 'rechnungen' && str_starts_with((string)$a->inhalt($re[0]), '%PDF')
    && $re[0]['aufbewahren_bis'] === '2034-12-31', 'Gestellte Rechnung als PDF archiviert (Buchungsbeleg, Frist ab Rechnungsdatum)');

$p2 = new Personal($pdo, $org);
$mid = $p2->mitarbeiterSpeichern(null, ['vorname' => 'Mia', 'nachname' => 'Muster', 'eintritt' => '2026-01-01', 'urlaubstage' => '30', 'wochenstunden' => '40', 'arbeitstage' => ['1', '2', '3', '4', '5']]);
file_put_contents($tmp, $pdf);
$dok = PersonalDokument::hochladen($pdo, $org, $mid, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp], ['titel' => 'Zeugnis', 'kategorie' => 'zeugnis'], $adminId, false);
$pd = $a->zuBezug('mitarbeiter', $mid, true);
pruefe(count($pd) === 1 && $pd[0]['quelle'] === 'personal' && $pd[0]['dateiname'] === 'Zeugnis.pdf' && $a->zuBezug('mitarbeiter', $mid) === [],
    'Personaldokument im Archiv, nur für Administratoren');
PersonalDokument::loeschen($pdo, $org, $dok);
pruefe($a->finden((int)$pd[0]['id'], true)['quelle_entfernt_am'] !== null && $a->inhalt($a->finden((int)$pd[0]['id'], true)) === $pdf,
    'Gelöscht in Personal: Archivkopie bleibt, vermerkt als „in Quelle entfernt“');

$euer = new Euer($pdo, $org);
$konto = $euer->konten(true)[0];
$buchung = $euer->buchen(['datum' => '2026-03-01', 'typ' => 'ausgabe', 'konto_id' => (int)$konto['id'], 'kategorie_id' => (int)$euer->kategorien('ausgabe', true)[0]['id'],
    'text' => 'Büromaterial', 'brutto' => 1190, 'ust_satz' => 19]);
$a->ablegen($pdf, 'quittung.pdf', 'fibu', 'buchungsbeleg', 'euer_buchung', $buchung, '2026-03-01');
pruefe($a->anzahlJeBezug('euer_buchung') === [$buchung => 1] && $a->bezugPruefen('euer_buchung', $buchung) && !$b->bezugPruefen('euer_buchung', $buchung),
    'Beleg zur Buchung, Bezug nur in der eigenen Organisation');

// Ohne gebuchtes Archiv: nichts wird abgelegt
[$ohne, $ohneAdmin] = testOrg($pdo, 'arch-ohne', 'euer', ['steuernummer' => '1']);
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = 'archiv' WHERE id = ?")->execute([$ohne]);
pruefe(Archiv::fuerOrg($pdo, $ohne) === null && Archiv::ablegenFallsAktiv($pdo, $ohne, $pdf, 'x.pdf', 'manuell', 'sonstiges') === null, 'Ohne App „Archiv“ keine Ablage');
$kOhne = (new Kontakte($pdo, $ohne))->speichern(null, ['typ' => 'firma', 'firmenname' => 'K', 'strasse' => 'W 1', 'plz' => '1', 'ort' => 'O', 'kunde' => 1]);
$rOhne = new Rechnungen($pdo, $ohne);
$rOhne->stellen($rOhne->entwurfSpeichern(null, ['kontakt_id' => $kOhne, 'datum' => '2026-11-10'], [['text' => 'x', 'menge' => '1', 'einzelpreis' => '1,00', 'ust_satz' => 19]]));
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $ohne")->fetchColumn() === 0, 'Rechnung ohne Archiv wird gestellt, aber nicht archiviert');

// Bestand übernehmen, nachdem das Archiv gebucht wurde
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = '' WHERE id = ?")->execute([$ohne]);
$aOhne = Archiv::fuerOrg($pdo, $ohne, $ohneAdmin);
pruefe($aOhne->bestandUebernehmen(true) === ['uebernommen' => 1, 'vorhanden' => 0, 'fehlend' => 0] && $aOhne->suchen([])['gesamt'] === 0, 'Bestand nur zählen');
pruefe($aOhne->bestandUebernehmen()['uebernommen'] === 1 && $aOhne->bestandUebernehmen()['vorhanden'] === 1, 'Bestand übernommen, beim zweiten Mal übersprungen');

// ---------- Organisations-Export und Löschen ----------
$dateien = (new OrgExport($pdo, $org))->dateien();
pruefe(count(array_filter(array_keys($dateien), fn($k) => str_starts_with($k, 'dateien/archiv/AR-'))) === 6, 'Organisations-Export enthält die aktiven Archivdateien');
pruefe(in_array('kbs_archiv', (new OrgExport($pdo, $org))->tabellen(), true), 'Archivtabellen im Organisations-Export');
(new Plattform($pdo))->loeschen($org);
pruefe(!is_dir(Archiv::basis() . '/' . $org) && (int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $org")->fetchColumn() === 0,
    'Organisation gelöscht: Archivdateien und Einträge entfernt');
@unlink($tmp);
