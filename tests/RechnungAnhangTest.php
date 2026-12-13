<?php
// Dateianhänge an Rechnungen: Grenzen, Verschlüsselung, Zuordnung neuer Rechnungen, Löschregeln, Versand, Export
$pdo = Db::get();
$ordner = sys_get_temp_dir() . '/kbs-rechnung-anhang-test-' . getmypid();
RechnungAnhaenge::setzeBasis($ordner);

[$org, $admin] = testOrg($pdo, 'ranhang', 'euer', ['steuernummer' => '123/456/789']);
[$fremd, $fremdAdmin] = testOrg($pdo, 'ranhang-fremd', 'euer');
$zweiter = (new Benutzer($pdo, $org))->anlegen(['name' => 'Zweit', 'email' => 'zweit@ranhang.test', 'benutzername' => 'zweit-ranhang',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
$kontakt = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Gasse 2', 'plz' => '91541', 'ort' => 'Rothenburg', 'email' => 'k@kunde.test', 'kunde' => '1']);
$rech = new Rechnungen($pdo, $org);
$daten = ['kontakt_id' => $kontakt, 'datum' => date('Y-m-d'), 'faellig_am' => date('Y-m-d', time() + 14 * 86400), 'betreff' => 'Rechnung'];
$position = [['text' => 'Beratung', 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '100,00', 'ust_satz' => 19]];
$entwurf = fn() => $rech->entwurfSpeichern(null, $daten, $position);

$ra = new RechnungAnhaenge($pdo, $org);
$zip = "PK\x03\x04GEHEIMER-ZIP-INHALT";

// ---------- Neue Rechnung: Dateien hängen zunächst am Formular-Schlüssel ----------
$formular = RechnungAnhaenge::neuerSchluessel();
pruefe((bool)preg_match('/^[a-f0-9]{32}$/D', $formular), 'Formular-Schlüssel: 32 Hex-Zeichen');
$a = $ra->speichern(null, $formular, $admin, $zip, '../../Nach weis.zip');
$b = $ra->speichern(null, $formular, $admin, "<script>x</script>", 'seite.html');
pruefe(array_column($ra->liste(null, $formular, $admin), 'name') === ['Nach weis.zip', 'seite.html'], 'Jedes Format, sichere Dateinamen');
pruefe($ra->liste(null, $formular, $zweiter) === [], 'Noch nicht zugeordnete Dateien sieht nur, wer sie hochgeladen hat');
erwarteFehler(fn() => $ra->lesen($a, $zweiter), 'gibt es nicht', 'Fremder Benutzer liest sie nicht');
erwarteFehler(fn() => $ra->speichern(null, 'abc', $admin, 'x', 'x.txt'), 'neu laden', 'Ungültiger Formular-Schlüssel');
erwarteFehler(fn() => $ra->speichern(null, $formular, $admin, '', 'leer.txt'), 'leer', 'Leere Datei');
erwarteFehler(fn() => $ra->speichern(null, $formular, $admin, str_repeat('x', 5 * 1048576 + 1), 'gross.bin'), '5 MB', 'Mehr als 5 MB abgelehnt');
$genau = $ra->speichern(null, $formular, $admin, str_repeat('x', 5 * 1048576), 'genau.bin');
pruefe($genau > 0, 'Genau 5 MB erlaubt');
$ra->loeschen($genau, $admin);
$platte = glob("$ordner/$org/*.bin") ?: [];
pruefe(count($platte) === 2 && !str_contains(implode('', array_map('file_get_contents', $platte)), 'GEHEIMER-ZIP-INHALT'), 'Dateien liegen verschlüsselt auf der Platte; Entfernen löscht die Datei');
pruefe(!str_contains((string)$pdo->query("SELECT HEX(name) FROM kbs_rechnung_anhaenge WHERE id = $a")->fetchColumn(), strtoupper(bin2hex('Nach weis'))), 'Dateiname verschlüsselt in der Datenbank');

$id = $entwurf();
$ra->binden($formular, $zweiter, $id);
pruefe($ra->liste($id) === [], 'Binden greift nur für eigene Dateien');
$ra->binden($formular, $admin, $id);
pruefe(count($ra->liste($id)) === 2 && $ra->liste(null, $formular, $admin) === [], 'Beim Speichern der Rechnung werden die Dateien zugeordnet');
pruefe($ra->lesen($a, $zweiter)['inhalt'] === $zip, 'Zugeordnete Dateien lesen alle Benutzer der Organisation, Inhalt unverändert');

// ---------- Fremde Organisation ----------
$rf = new RechnungAnhaenge($pdo, $fremd);
erwarteFehler(fn() => $rf->lesen($a, $fremdAdmin), 'gibt es nicht', 'Fremde Organisation liest nichts');
erwarteFehler(fn() => $rf->loeschen($a, $fremdAdmin), 'gibt es nicht', 'Fremde Organisation löscht nichts');
erwarteFehler(fn() => $rf->speichern($id, '', $fremdAdmin, 'x', 'x.txt'), 'nicht gefunden', 'Fremde Organisation hängt nichts an');
pruefe($rf->liste($id) === [], 'Fremde Organisation sieht keine Liste');

// ---------- Höchstzahl ----------
for ($i = 3; $i <= 10; $i++) {
    $ra->speichern($id, '', $admin, "Datei $i", "datei$i.txt");
}
erwarteFehler(fn() => $ra->speichern($id, '', $admin, 'x', 'elf.txt'), 'höchstens 10', 'Höchstens 10 Anhänge je Rechnung');
$ra->loeschen($b, $zweiter);
pruefe(count($ra->liste($id)) === 9, 'Im Entwurf lassen sich Anhänge entfernen');

// ---------- Gestellt: nur noch ergänzen ----------
$rech->stellen($id);
erwarteFehler(fn() => $ra->loeschen($a, $admin), 'nicht mehr entfernt', 'Nach dem Stellen kein Entfernen');
$nach = $ra->speichern($id, '', $admin, 'Leistungsnachweis', 'nachweis.txt');
pruefe($nach > 0 && count($ra->liste($id)) === 10, 'Nach dem Stellen ergänzen erlaubt');

// ---------- Versand ----------
$mails = [];
MarketingMail::$abfangen = function (array $m) use (&$mails): void {
    $mails[] = $m;
};
$rech->perMailSenden($id, 'k@kunde.test', 'Rechnung', 'Anbei.', $admin, 'Admin');
$namen = array_column($mails[0]['anhaenge'], 'name');
pruefe(count($namen) === 11 && str_ends_with($namen[0], '.pdf') && $namen[1] === 'Nach weis.zip' && $mails[0]['anhaenge'][1]['inhalt'] === $zip
    && $mails[0]['anhaenge'][1]['mime'] === 'application/octet-stream', 'Ohne Auswahl gehen PDF und alle Anhänge mit');
$mails = [];
$rech->perMailSenden($id, 'k@kunde.test', 'Rechnung', 'Anbei.', $admin, 'Admin', [$nach]);
pruefe(array_slice(array_column($mails[0]['anhaenge'], 'name'), 1) === ['nachweis.txt'], 'Nur die gewählten Anhänge');
$mails = [];
$rech->perMailSenden($id, 'k@kunde.test', 'Rechnung', 'Anbei.', $admin, 'Admin', []);
pruefe(count($mails[0]['anhaenge']) === 1, 'Leere Auswahl: nur das PDF');

$gross = $entwurf();
$grossIds = [];
for ($i = 1; $i <= 4; $i++) {
    $grossIds[] = $ra->speichern($gross, '', $admin, str_repeat((string)$i, 5 * 1048576), "teil$i.bin");
}
$rech->stellen($gross);
$mails = [];
erwarteFehler(fn() => $rech->perMailSenden($gross, 'k@kunde.test', 'R', 'T', $admin, 'Admin'), '20 MB', 'Über 20 MB zusammen wird nicht gesendet');
pruefe($mails === [] && $rech->nachId($gross)['versendet_am'] === null, 'Nichts versendet, nichts vermerkt');
$rech->perMailSenden($gross, 'k@kunde.test', 'R', 'T', $admin, 'Admin', array_slice($grossIds, 0, 3));
pruefe(count($mails) === 1 && count($mails[0]['anhaenge']) === 4, 'Mit Auswahl unter der Grenze gesendet');
erwarteFehler(fn() => $rech->perMailSenden($gross, 'k@kunde.test', 'R', 'T', $admin, 'Admin', [$nach]), 'gibt es nicht', 'Anhang einer anderen Rechnung lässt sich nicht mitschicken');
MarketingMail::$abfangen = null;

// ---------- Export ----------
$dateien = (new OrgExport($pdo, $org))->dateien();
$nummer = $rech->nachId($id)['nummer'];
pruefe(($dateien["dateien/rechnungen/$nummer/{$a}_Nach_weis.zip"] ?? '') === $zip, 'Export enthält die Anhänge entschlüsselt');
pruefe(str_contains((new OrgExport($pdo, $org))->sql('kbs_rechnung_anhaenge')['inhalt'], 'Nach weis.zip'), 'Export: Dateiname lesbar in der SQL-Datei');

// ---------- Entwurf löschen, liegen Gebliebenes ----------
$weg = $entwurf();
$ra->speichern($weg, '', $admin, 'weg', 'weg.txt');
$vorher = count(glob("$ordner/$org/*.bin") ?: []);
$rech->entwurfLoeschen($weg);
pruefe(count(glob("$ordner/$org/*.bin") ?: []) === $vorher - 1 && $ra->liste($weg) === [], 'Entwurf löschen entfernt auch die Dateien');
$alt = $ra->speichern(null, RechnungAnhaenge::neuerSchluessel(), $admin, 'alt', 'alt.txt');
$pdo->exec("UPDATE kbs_rechnung_anhaenge SET erstellt_am = NOW() - INTERVAL 25 HOUR WHERE id = $alt");
$pdo->exec("UPDATE kbs_rechnung_anhaenge SET erstellt_am = NOW() - INTERVAL 25 HOUR WHERE id = $a");
RechnungAnhaenge::aufraeumen($pdo);
erwarteFehler(fn() => $ra->lesen($alt, $admin), 'gibt es nicht', 'Nicht zugeordnete Dateien verfallen nach einem Tag');
pruefe($ra->lesen($a, $admin)['inhalt'] === $zip, 'Zugeordnete Anhänge bleiben');

RechnungAnhaenge::dateienDerOrganisationLoeschen($org);
pruefe(!is_dir("$ordner/$org"), 'Beim Löschen der Organisation verschwindet ihr Ordner');
@rmdir($ordner);
RechnungAnhaenge::setzeBasis(null);
