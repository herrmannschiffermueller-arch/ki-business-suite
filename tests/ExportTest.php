<?php
// Datenexport einer Organisation als ZIP (Plattform-Verwaltung)
$pdo = Db::get();

// ZIP-Schreiber
$tmp = tempnam(sys_get_temp_dir(), 'kbs-zip-');
$z = new ZipSchreiber($tmp);
$z->hinzufuegen('a/übung.txt', str_repeat('Hallo Welt ', 200));
$z->hinzufuegen('b.bin', random_bytes(64));
$z->schliessen();
$roh = (string)file_get_contents($tmp);
pruefe(str_starts_with($roh, "PK\x03\x04") && str_contains($roh, "PK\x05\x06"), 'ZIP hat lokale Köpfe und Abschluss');
$ende = unpack('Vsig/vd/vds/vn/vgesamt/Vgroesse/Vstart/vk', substr($roh, -22));
pruefe($ende['gesamt'] === 2 && $ende['start'] + $ende['groesse'] === strlen($roh) - 22, 'Zentrales Verzeichnis zählt beide Einträge und liegt richtig');
$k = unpack('Vsig/vv/vf/vm/vt/vd/Vcrc/Vc/Vu/vn/ve', substr($roh, 0, 30));
$inhalt = gzinflate(substr($roh, 30 + $k['n'], $k['c']));
pruefe(substr($roh, 30, $k['n']) === 'a/übung.txt' && ($k['f'] & 0x0800) && $k['m'] === 8, 'Erster Eintrag: UTF-8-Name, mit Deflate gepackt');
pruefe($inhalt === str_repeat('Hallo Welt ', 200) && crc32($inhalt) === $k['crc'], 'Inhalt und CRC stimmen');
@unlink($tmp);
$fehlerGemeldet = false;
$tmp2 = tempnam(sys_get_temp_dir(), 'kbs-zip-');
try {
    (new ZipSchreiber($tmp2))->hinzufuegen('../boese.txt', 'x');
} catch (InvalidArgumentException) {
    $fehlerGemeldet = true;
}
@unlink($tmp2);
pruefe($fehlerGemeldet, 'Pfade mit .. werden abgelehnt');

// Organisation mit Daten, Logo und Profilbild
[$orgE, $benE] = testOrg($pdo, 'export', 'doppik', ['iban' => 'DE89370400440532013000']);
[$orgAndere] = testOrg($pdo, 'export-andere');
(new Kontakte($pdo, $orgE))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Geheimkunde „Ölmühle“ AG', 'email' => 'kunde@oelmuehle.test']);
(new Kontakte($pdo, $orgAndere))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Fremde Firma GmbH']);
$png = KBS_WURZEL . '/assets/img/favicon.png';
$logo = Logo::speichern(['error' => UPLOAD_ERR_OK, 'tmp_name' => $png, 'size' => filesize($png)], false);
(new Organisationen($pdo))->setzeLogo($orgE, $logo);
Profilbild::hochladen($pdo, $orgE, $benE, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $png, 'size' => filesize($png)], false);

$ex = new OrgExport($pdo, $orgE);
$tabellen = $ex->tabellen();
pruefe($tabellen[0] === 'kbs_organisationen' && $tabellen[1] === 'kbs_benutzer', 'Organisation und Benutzer zuerst (Import-Reihenfolge)');
pruefe(!array_intersect($tabellen, OrgExport::GLOBAL), 'Globale Tabellen (Plattform-Admins, Anmeldeversuche) fehlen');
$alleTabellen = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'kbs\\_%'")->fetchColumn();
pruefe(count($tabellen) + count(OrgExport::GLOBAL) + count(OrgExport::OHNE_EXPORT) === (int)$alleTabellen, 'Alle übrigen kbs_-Tabellen werden exportiert (außer dem Suchindex)');

$sqlOrg = $ex->sql('kbs_organisationen')['inhalt'];
pruefe(str_contains($sqlOrg, 'Test export GmbH') && str_contains($sqlOrg, 'DE89370400440532013000'), 'Stammdaten entschlüsselt im SQL');
pruefe(!str_contains($sqlOrg, Tresor::PRAEFIX) && !str_contains($sqlOrg, 'kek1:'), 'Kein Geheimtext und kein Datenschlüssel im Export');
pruefe(str_contains($sqlOrg, 'CREATE TABLE IF NOT EXISTS `kbs_organisationen`') && !preg_match('/AUTO_INCREMENT=\d/', $sqlOrg), 'Struktur ohne AUTO_INCREMENT-Stand');
$sqlBen = $ex->sql('kbs_benutzer')['inhalt'];
pruefe(str_contains($sqlBen, 'admin@export.test') && !str_contains($sqlBen, '$argon2') && !str_contains($sqlBen, '$2y$'), 'Benutzer ohne Passwort-Hash');
$sqlK = $ex->sql('kbs_kontakte');
pruefe($sqlK['zeilen'] === 1 && str_contains($sqlK['inhalt'], 'Geheimkunde „Ölmühle“ AG') && !str_contains($sqlK['inhalt'], 'Fremde Firma'), 'Nur Kontakte der eigenen Organisation, Umlaute erhalten');
pruefe($ex->sql('kbs_dp_konten')['zeilen'] > 100, 'Kontenrahmen (SKR04) der Organisation enthalten');
pruefe(str_contains($ex->sql('kbs_rechnung_positionen')['inhalt'], 'CREATE TABLE'), 'Kindtabellen ohne org_id (Positionen) lassen sich exportieren');

// SQL-Dateien lassen sich in eine leere Datenbank einspielen
$importDb = TEST_DB_NAME . '_import';
$server = Db::server();
$server->exec("DROP DATABASE IF EXISTS `$importDb`");
$server->exec("CREATE DATABASE `$importDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$imp = new PDO('mysql:host=' . DB_HOST . ";dbname=$importDb;charset=utf8mb4", DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ($tabellen as $t) {
    $imp->exec($ex->sql($t)['inhalt']);
}
pruefe($imp->query('SELECT firmenname FROM kbs_kontakte')->fetchColumn() === 'Geheimkunde „Ölmühle“ AG', 'Alle SQL-Dateien lassen sich in eine leere Datenbank importieren');
$server->exec("DROP DATABASE `$importDb`");

$dateien = $ex->dateien();
pruefe(isset($dateien['dateien/logo.png']) && $dateien['dateien/logo.png'] === file_get_contents($png), 'Logo im Originalformat');
pruefe(isset($dateien['dateien/profilbilder/admin-export.png']) && str_starts_with($dateien['dateien/profilbilder/admin-export.png'], "\x89PNG"), 'Profilbild entschlüsselt als PNG');

$zipPfad = tempnam(sys_get_temp_dir(), 'kbs-export-');
$u = $ex->zipSchreiben($zipPfad);
$roh = (string)file_get_contents($zipPfad);
pruefe(str_contains($roh, 'sql/01_kbs_organisationen.sql') && str_contains($roh, 'LIESMICH.txt') && str_contains($roh, 'dateien/logo.png'), 'ZIP enthält SQL-Dateien, Dateien und LIESMICH');
pruefe($u['tabellen']['kbs_kontakte'] === 1 && count($u['dateien']) === 2, 'Übersicht nennt Zeilen und Dateien');
@unlink($zipPfad);
pruefe(OrgExport::dateiname('Müller & Söhne GmbH', strtotime('2026-11-19')) === 'kbs-export-mueller-soehne-gmbh-2026-11-19.zip', 'Dateiname ohne Umlaute und Sonderzeichen');

// Neue Tabelle ohne Zuordnung bricht ab, statt Daten still wegzulassen
$pdo->exec('CREATE TABLE kbs_unbekannt (id INT PRIMARY KEY)');
$abbruch = false;
$zipPfad = tempnam(sys_get_temp_dir(), 'kbs-export-');
try {
    $ex->zipSchreiben($zipPfad);
} catch (RuntimeException $e) {
    $abbruch = str_contains($e->getMessage(), 'kbs_unbekannt');
}
@unlink($zipPfad);
pruefe($abbruch, 'Tabelle ohne Zuordnung zur Organisation bricht den Export ab');
$pdo->exec('DROP TABLE kbs_unbekannt');
Logo::loeschen($logo);
Profilbild::entfernen($pdo, $orgE, $benE);
