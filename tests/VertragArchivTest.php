<?php
// Verträge ins Archiv: Freigabe durch den Admin, Warteschlange mit E-Mail, optional Selbstarchivierung der Mitglieder
declare(strict_types=1);
$pdo = Db::get();

$dateiOrdner = sys_get_temp_dir() . '/kbs-vertrag-dateien-test-' . getmypid();
VertragDateien::setzeBasis($dateiOrdner);
$mails = [];
Mail::$abfangen = function (string $an, array $m) use (&$mails): void {
    $mails[] = [$an, $m];
};

[$org, $adminId] = testOrg($pdo, 'varch', 'euer');
$einladen = fn(int $o, string $k, string $rolle) => (new Benutzer($pdo, $o))->einladen(['name' => "Person $k", 'email' => "$k@varch.test", 'benutzername' => "$k-varch"],
    $rolle, (new Organisationen($pdo))->nachId($o), 'u', fn() => null);
$mitglied = $einladen($org, 'mitglied', 'mitglied');
$admin2 = $einladen($org, 'zweite', 'admin');
$lieferant = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Farben GmbH', 'strasse' => 'Weg 2', 'plz' => '91541', 'ort' => 'Rothenburg', 'lieferant' => 1]);
$vertraege = new Vertraege($pdo, $org);
$daten = ['kontakt_id' => $lieferant, 'titel' => 'Rahmenvertrag Farben', 'beginn' => '2026-01-01', 'ende' => '2028-12-31', 'kuendigungsfrist' => '90',
    'verlaengerung' => '0', 'volumen' => '5.000,00', 'text' => str_repeat("§ 1 Kündigung und Gewährleistung für Mängel.\n", 90)];
$id = $vertraege->speichern(null, $daten);
$dateien = new VertragDateien($pdo, $org);
$pdf = "%PDF-1.4\n%Vertrag\n%%EOF\n";
$d1 = $dateien->speichern($id, $adminId, $pdf, 'vertrag.pdf');
$dateien->speichern($id, $adminId, "Anlage mit Preisen\n", 'preise.txt');

$alsAdmin = new VertragArchiv($pdo, $org, $adminId);
$alsMitglied = new VertragArchiv($pdo, $org, $mitglied);
$v = fn(int $vid = 0) => $vertraege->nachId($vid ?: $GLOBALS['vaId']);
$GLOBALS['vaId'] = $id;
$archiv = new Archiv($pdo, $org, $adminId);
$zahl = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $org")->fetchColumn();
$aufPlatte = function () use ($org): int {
    $ordner = Archiv::basis() . '/' . $org;
    return is_dir($ordner) ? count(array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ordner, FilesystemIterator::SKIP_DOTS))), fn($f) => $f->isFile())) : 0;
};

// ---------- Rechte und Warteschlange ----------
pruefe($alsAdmin->aktiv() && $alsAdmin->darfSelbst() && !$alsMitglied->darfSelbst(), 'Admin archiviert selbst, Mitglied zunächst nicht');
erwarteFehler(fn() => $alsMitglied->archivieren($id, $alsMitglied->stand($v())), 'Administrator', 'Mitglied ohne Freigabe kann nicht archivieren');
pruefe($alsMitglied->anfragen($id) === ['neu' => true, 'mailfehler' => false], 'Anfrage angenommen');
$empfaenger = array_column($mails, 0);
sort($empfaenger);
pruefe($empfaenger === ['admin@varch.test', 'zweite@varch.test'], 'Genau eine Mail je aktivem Admin');
$m = $mails[0][1];
pruefe(str_contains($m['betreff'], 'Vertrag') && str_contains($m['knopf']['url'], 'vertraege/freigabe.php')
    && str_contains(json_encode($m['angaben'], JSON_UNESCAPED_UNICODE), 'Rahmenvertrag Farben'), 'Mail nennt Vertrag und führt zur Warteschlange');
pruefe($alsMitglied->anfragen($id)['neu'] === false && count($mails) === 2, 'Zweite Anfrage schickt keine zweite Mail');
$offen = $alsAdmin->offene();
pruefe(count($offen) === 1 && (int)$offen[0]['id'] === $id && $offen[0]['anfrage_name'] === 'Person mitglied' && $offen[0]['titel'] === 'Rahmenvertrag Farben'
    && $alsAdmin->anzahlOffen() === 1, 'Warteschlange mit Anfragendem');
erwarteFehler(fn() => $alsMitglied->verwerfen($id), 'Administrator', 'Mitglied kann keine Anfrage verwerfen');
$alsAdmin->verwerfen($id);
pruefe($alsAdmin->anzahlOffen() === 0 && $v() !== null && count($dateien->liste($id)) === 2 && $zahl() === 0, 'Verwerfen entfernt nur die Anfrage');

// ---------- Fehler hinterlassen nichts ----------
$pfadWeg = $pdo->query("SELECT datei FROM kbs_einkauf_vertrag_dateien WHERE vertrag_id = $id ORDER BY id DESC LIMIT 1")->fetchColumn();
$echt = "$dateiOrdner/$org/$pfadWeg";
rename($echt, $echt . '.weg');
erwarteFehler(fn() => $alsAdmin->archivieren($id, $alsAdmin->stand($v())), 'nicht (mehr)', 'Fehlende Anlage bricht ab');
pruefe($zahl() === 0 && $aufPlatte() === 0, 'Danach weder Einträge noch Dateien im Archiv');
rename($echt . '.weg', $echt);
$pdo->exec("CREATE TRIGGER kbs_test_va BEFORE UPDATE ON kbs_einkauf_vertraege FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler'");
try {
    $alsAdmin->archivieren($id, $alsAdmin->stand($v()));
    pruefe(false, 'Fehler beim Vermerken wird gemeldet');
} catch (Throwable) {
    pruefe($zahl() === 0 && $aufPlatte() === 0, 'Scheitert das Vermerken am Vertrag, bleibt nichts im Archiv');
}
$pdo->exec('DROP TRIGGER kbs_test_va');

// ---------- Geändert seit dem Ansehen ----------
$alt = $alsAdmin->stand($v());
$vertraege->speichern($id, ['titel' => 'Rahmenvertrag Farben 2'] + $daten);
erwarteFehler(fn() => $alsAdmin->archivieren($id, $alt), 'geändert', 'Zwischenzeitlich geänderter Vertrag wird nicht archiviert');
pruefe($zahl() === 0, 'Und nichts abgelegt');
$vertraege->speichern($id, $daten);

// ---------- Archivieren ----------
$alsMitglied->anfragen($id);
$stand = $alsAdmin->stand($v());
pruefe($alsAdmin->archivieren($id, $stand) === true, 'Admin gibt frei');
$e = $archiv->zuBezug('vertrag', $id);
$namen = array_column($e, 'dateiname');
sort($namen);
$deckblatt = $archiv->finden((int)$v()['archiv_id']);
pruefe(count($e) === 3 && in_array('vertrag.pdf', $namen, true) && in_array('preise.txt', $namen, true) && $deckblatt !== null
    && $deckblatt['quelle'] === 'vertraege' && $deckblatt['dokumentart'] === 'vertrag' && str_starts_with((string)$archiv->inhalt($deckblatt), '%PDF')
    && $deckblatt['aufbewahren_bis'] === '2034-12-31', 'Deckblatt und beide Dateien mit Bezug, Frist ab Vertragsende');
pruefe($v()['archiviert_am'] !== null && (int)$v()['archiviert_von'] === $adminId && $v()['archiv_angefragt_am'] === null && $alsAdmin->anzahlOffen() === 0
    && !$alsAdmin->geaendert($v()), 'Vertrag bleibt, ist als archiviert vermerkt, Anfrage erledigt');
pruefe($alsAdmin->archivieren($id, $stand) === false && $zahl() === 3, 'Doppelklick legt nichts doppelt ab');
pruefe($alsMitglied->anfragen($id)['neu'] === false && $alsAdmin->anzahlOffen() === 0, 'Unverändert archiviert: keine neue Anfrage');
$vertraege->speichern($id, $daten);
pruefe(!$alsAdmin->geaendert($v()), 'Speichern ohne Änderung gilt nicht als geändert');

$vertraege->speichern($id, ['volumen' => '6.000,00'] + $daten);
pruefe($alsAdmin->geaendert($v()), 'Geänderter Vertrag wird erkannt');
$erstes = (int)$v()['archiv_id'];
$alsAdmin->archivieren($id, $alsAdmin->stand($v()));
pruefe($zahl() === 4 && (int)$archiv->finden((int)$v()['archiv_id'])['vorgaenger_id'] === $erstes, 'Erneut: nur neues Deckblatt als neue Version');

// ---------- Kein Umweg über den Upload im Archiv ----------
pruefe(Archiv::uploadGesperrt('vertrag') && !Archiv::uploadGesperrt('rechnung') && !Archiv::uploadGesperrt(null), 'Upload zu einem Vertrag ist gesperrt');
pruefe($archiv->bezugPruefen('vertrag', $id), 'Bezug gehört zur eigenen Organisation');

// ---------- Entfernen und Löschen ----------
$dateien->loeschen($id, $d1);
$entfernt = array_values(array_filter($archiv->zuBezug('vertrag', $id), fn($x) => $x['quelle_entfernt_am'] !== null));
pruefe(count($entfernt) === 1 && $entfernt[0]['dateiname'] === 'vertrag.pdf' && $alsAdmin->geaendert($v()), 'Entfernte Datei: nur ihr Eintrag wird vermerkt');
$vertraege->loeschen($id);
pruefe(count(array_filter($archiv->zuBezug('vertrag', $id), fn($x) => $x['quelle_entfernt_am'] !== null)) === 4 && $zahl() === 4, 'Gelöschter Vertrag: Archivkopien bleiben, vermerkt');

// ---------- Mitglieder dürfen selbst, Formate, Frist, ohne Datei ----------
(new Organisationen($pdo))->vertraegeArchivSetzen($org, true);
pruefe($alsMitglied->darfSelbst(), 'Mit Schalter archivieren Mitglieder selbst');
$id2 = $vertraege->speichern(null, ['titel' => 'Wartung', 'beginn' => '2020-01-01', 'ende' => '2020-12-31', 'verlaengerung' => '12', 'text' => ''] + $daten);
$GLOBALS['vaId'] = $id2;
// Kleinste OpenDocument-Tabelle: Das Format nimmt die Vertrags-App an, der freie Upload im Archiv nicht
$art = 'application/vnd.oasis.opendocument.spreadsheet';
$ods = "PK\x03\x04" . pack('v5V3v2', 20, 0, 0, 0, 0, crc32($art), strlen($art), strlen($art), 8, 0) . 'mimetype' . $art;
pruefe(!isset(Archiv::TYPEN[$art]) && Archiv::mimeTyp($ods, 'preise.ods') === $art, 'Testdatei ist eine OpenDocument-Tabelle');
$dateien->speichern($id2, $adminId, $ods, 'preise.ods');
pruefe($alsMitglied->archivieren($id2, $alsMitglied->stand($v())) === true, 'Mitglied archiviert selbst, auch mit Tabellen-Anlage');
$f = Vertraege::fristen($v());
pruefe($archiv->finden((int)$v()['archiv_id'])['aufbewahren_bis'] === ((int)substr($f['ende'], 0, 4) + 6) . '-12-31', 'Verlängerter Vertrag: Frist ab dem fortgeschriebenen Ende');
$id3 = $vertraege->speichern(null, ['titel' => 'Ohne Datei', 'ende' => '', 'text' => ''] + $daten);
$GLOBALS['vaId'] = $id3;
pruefe($alsAdmin->archivieren($id3, $alsAdmin->stand($v())) && count($archiv->zuBezug('vertrag', $id3)) === 1, 'Ohne Datei: nur das Deckblatt');

// ---------- Dateiname, vernichtetes Deckblatt, wieder angehängte Datei, Lieferant löschen ----------
$id4 = $vertraege->speichern(null, ['titel' => 'Strom/Gas 2027'] + $daten);
$GLOBALS['vaId'] = $id4;
$a1 = $dateien->speichern($id4, $adminId, "Preisblatt Strom\n", 'blatt.txt');
$alsAdmin->archivieren($id4, $alsAdmin->stand($v()));
pruefe($archiv->finden((int)$v()['archiv_id'])['dateiname'] === 'Vertrag Strom-Gas 2027.pdf', 'Schrägstrich im Titel bleibt im Dateinamen erkennbar');
$archiv->vernichten((int)$v()['archiv_id'], 'Testlauf, falsch abgelegt', null, true);
pruefe(!$alsAdmin->aktuell($v()), 'Vernichtetes Deckblatt: Vertrag gilt nicht mehr als archiviert');
pruefe($alsMitglied->darfSelbst() && $alsAdmin->archivieren($id4, $alsAdmin->stand($v())) && $alsAdmin->aktuell($v()), 'Und kann erneut archiviert werden');
(new Organisationen($pdo))->vertraegeArchivSetzen($org, false);
$archiv->vernichten((int)$v()['archiv_id'], 'Testlauf, falsch abgelegt', null, true);
pruefe($alsMitglied->anfragen($id4)['neu'] === true, 'Und erneut angefragt werden');
$gesehen = $alsAdmin->offene();
pruefe($alsAdmin->stand($gesehen[0]) === $alsAdmin->stand($v()), 'Stand aus der Warteschlange gleicht dem des Vertrags');
$alsAdmin->archivieren($id4, $alsAdmin->stand($gesehen[0]));
$dateien->loeschen($id4, $a1);
$dateien->speichern($id4, $adminId, "Preisblatt Strom\n", 'blatt.txt');
$alsAdmin->archivieren($id4, $alsAdmin->stand($v()));
$blatt = array_values(array_filter($archiv->zuBezug('vertrag', $id4), fn($x) => $x['dateiname'] === 'blatt.txt' && $x['quelle_entfernt_am'] === null));
pruefe(count($blatt) === 1, 'Entfernte und wieder angehängte Datei wird neu abgelegt');
(new Kontakte($pdo, $org))->loeschen($lieferant);
pruefe($vertraege->nachId($id4) === null && array_filter($archiv->zuBezug('vertrag', $id4), fn($x) => $x['status'] === 'aktiv' && $x['quelle_entfernt_am'] === null) === [],
    'Lieferant gelöscht: Archivkopien seiner Verträge sind vermerkt');
$lieferant = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Farben GmbH', 'strasse' => 'Weg 2', 'plz' => '91541', 'ort' => 'Rothenburg', 'lieferant' => 1]);
$daten['kontakt_id'] = $lieferant;
$id3 = $vertraege->speichern(null, ['titel' => 'Ohne Datei 2', 'ende' => '', 'text' => ''] + $daten);
$GLOBALS['vaId'] = $id3;

// ---------- Fremde Organisation und ohne Archiv-App ----------
[$org2, $admin2b] = testOrg($pdo, 'varch-fremd', 'euer');
$fremd = new VertragArchiv($pdo, $org2, $admin2b);
erwarteFehler(fn() => $fremd->archivieren($id3, 'x'), 'nicht gefunden', 'Fremder Vertrag');
pruefe($fremd->offene() === [], 'Fremde Organisation sieht keine Anfragen');
erwarteFehler(fn() => (new VertragArchiv($pdo, $org2, $adminId))->archivieren($id3, 'x'), 'Benutzer', 'Fremder Benutzer');
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = 'archiv' WHERE id = ?")->execute([$org]);
pruefe(!$alsAdmin->aktiv(), 'Ohne Archiv-App inaktiv');
erwarteFehler(fn() => $alsAdmin->archivieren($id3, $alsAdmin->stand($v())), 'Archiv', 'Ohne Archiv-App kein Archivieren');
erwarteFehler(fn() => $alsMitglied->anfragen($id3), 'Archiv', 'Ohne Archiv-App keine Anfrage');
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = '' WHERE id = ?")->execute([$org]);

// ---------- Bestehende Datenbank ----------
$pdo->exec('ALTER TABLE kbs_einkauf_vertraege DROP COLUMN archiv_angefragt_von, DROP COLUMN archiv_angefragt_am, DROP COLUMN archiviert_am,
    DROP COLUMN archiviert_von, DROP COLUMN archiv_id, DROP COLUMN archiv_stand');
$pdo->exec('ALTER TABLE kbs_organisationen DROP COLUMN vertraege_archiv_mitglieder');
Db::nachruesten($pdo);
pruefe($vertraege->nachId($id3)['archiv_id'] === null && (int)(new Organisationen($pdo))->nachId($org)['vertraege_archiv_mitglieder'] === 0,
    'Bestehende Datenbank wird nachgerüstet, Schalter steht auf aus');

Mail::$abfangen = null;
foreach (glob($dateiOrdner . '/*', GLOB_ONLYDIR) ?: [] as $ordner) {
    VertragDateien::dateienDerOrganisationLoeschen((int)basename($ordner));
}
@rmdir($dateiOrdner);
VertragDateien::setzeBasis(null);
unset($GLOBALS['vaId']);
