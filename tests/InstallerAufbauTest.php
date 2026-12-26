<?php
// installiere_kbs_neu.php: Datenbankprüfung, Konfigurationswerte und das Anlegen der beiden Konten.
declare(strict_types=1);
defined('KBS_INSTALLER_TEST') || define('KBS_INSTALLER_TEST', true);
require_once KBS_WURZEL . '/installiere_kbs_neu.php';

$db = ['host' => DB_HOST, 'name' => KBS_TEST_DB, 'user' => DB_USER, 'pass' => DB_PASS, 'ssl' => false];
pruefe(in_array('kbs_organisationen', kbsVorhandeneTabellen(kbsDbVerbinden($db)), true), 'Vorhandene kbs_-Tabellen werden erkannt');

$eigener = ['db_host' => 'h', 'db_name' => 'n'];
pruefe(kbsDatenbankFrei([], [], 'h', 'n') && !kbsDatenbankFrei(['kbs_organisationen'], [], 'h', 'n'), 'Belegte Datenbank wird abgelehnt, auch beim zweiten Versuch');
pruefe(kbsDatenbankFrei(['kbs_organisationen'], $eigener, 'h', 'n') && !kbsDatenbankFrei(['kbs_organisationen'], $eigener, 'h', 'andere'), 'Fortsetzen nur beim eigenen Lauf');

$eingaben = ['DB_HOST' => 'h', 'DB_NAME' => 'n', 'DB_USER' => 'u', 'DB_PASS' => 'p', 'BASIS_URL' => '', 'OEFFENTLICHE_URL' => 'https://fremd.example'];
$k = kbsKonstanten($eingaben, []);
pruefe(preg_match('/^[0-9a-f]{64}$/', $k['APP_SCHLUESSEL']) === 1 && preg_match('/^[0-9a-f]{64}$/', $k['DATEN_SCHLUESSEL']) === 1 && $k['APP_SCHLUESSEL'] !== $k['DATEN_SCHLUESSEL'], 'Zwei neue Schlüssel');
$k2 = kbsKonstanten(['SUPPORT_AN' => 'a@b.de'], $k);
pruefe($k2['DATEN_SCHLUESSEL'] === $k['DATEN_SCHLUESSEL'] && $k2['APP_SCHLUESSEL'] === $k['APP_SCHLUESSEL'] && $k2['DB_PASS'] === 'p' && $k2['SUPPORT_AN'] === 'a@b.de', 'Beim Neuschreiben bleiben Schlüssel und frühere Angaben');
foreach (['FREIGABE_AN', 'AENDERUNG_AN', 'SUPPORT_AN', 'SUPPORT_TELEFON', 'MAIL_ABSENDER_NOREPLY', 'MAIL_MODUS', 'SMTP_ABSENDER', 'RECHNUNG_BETREIBER', 'WEBSEITE_URL', 'AVV_UNTERSCHRIFT', 'AVV_UNTERSCHRIEBEN_AM', 'CAPTCHA_MAX', 'TEST_DB_NAME', 'DB_SSL', 'DB_SSL_CA'] as $name) {
    if (!array_key_exists($name, $k)) {
        pruefe(false, 'Konstante fehlt: ' . $name);
    }
}
pruefe($k['MAIL_MODUS'] === 'mail' && strpos(json_encode($k), 'hsc-sa') === false && strpos(json_encode($k), 'Schifferm') === false, 'Vorgaben ohne Angaben des heutigen Betreibers, nie Mail-Modus „datei“');

pruefe(kbsAdresseFehler($k) === 'FREIGABE_AN', 'Leere Adresse wird genannt');
$adressen = array_fill_keys(['FREIGABE_AN', 'AENDERUNG_AN', 'SUPPORT_AN', 'MAIL_ABSENDER_NOREPLY', 'SMTP_ABSENDER'], 'a@example.org');
pruefe(kbsAdresseFehler($adressen) === '' && kbsAdresseFehler(['SMTP_ABSENDER' => 'kaputt'] + $adressen) === 'SMTP_ABSENDER', 'Ungültige Adresse wird genannt');

// Konten: läuft in der Testdatenbank
$pdo = Db::get();
$admin = ['benutzername' => 'inst-plattform', 'name' => 'Plattform Müßig', 'passwort' => 'Geheim-Wort-1'];
$org = ['name' => 'Installer GmbH', 'rechtsform' => 'GmbH', 'strasse' => 'Weg 1', 'plz' => '12345', 'ort' => 'Ort', 'email' => 'info@inst.example', 'thema' => 'hanse', 'fibu_modus' => 'euer'];
$orgAdmin = ['benutzername' => 'inst-chef', 'name' => 'Chefin', 'email' => 'chef@inst.example', 'passwort' => 'Geheim-Wort-2', 'passwort2' => 'Geheim-Wort-2'];
$zahl = fn(string $t): int => (int)$pdo->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn();
$vorher = [$zahl('kbs_organisationen'), $zahl('kbs_plattform_admins')];

erwarteFehler(fn() => kbsKontenAnlegen($pdo, $admin, $org, ['benutzername' => 'INST-Plattform'] + $orgAdmin), 'verschiedene Benutzernamen', 'Gleicher Benutzername für beide Konten');
erwarteFehler(fn() => kbsKontenAnlegen($pdo, $admin, $org, ['passwort' => 'kurz', 'passwort2' => 'kurz'] + $orgAdmin), 'Passwort', 'Passwortregeln gelten');
pruefe([$zahl('kbs_organisationen'), $zahl('kbs_plattform_admins')] === $vorher, 'Nach Eingabefehlern ist nichts angelegt');

$a = kbsKontenAnlegen($pdo, $admin, $org, $orgAdmin);
$zeile = $pdo->query('SELECT * FROM kbs_organisationen WHERE id = ' . (int)$a['org_id'])->fetch();
pruefe(preg_match('/^KBS-\d{6}$/', $a['kennung']) === 1 && $zeile['freigabe_status'] === 'freigegeben' && $zeile['paket'] === 'komplett' && !Apps::imTestmodus($zeile), 'Betreiber-Organisation freigegeben, mit Paket, ohne Testzeitraum');

// Abbruch nach der Registrierung: Paket und Freigabe fehlen noch
$pdo->exec("UPDATE kbs_organisationen SET freigabe_status = 'wartend', paket = NULL WHERE id = " . (int)$a['org_id']);
$b = kbsKontenAnlegen($pdo, $admin, $org, $orgAdmin);
$zeile = $pdo->query('SELECT * FROM kbs_organisationen WHERE id = ' . (int)$a['org_id'])->fetch();
pruefe($b === $a && $zeile['freigabe_status'] === 'freigegeben' && $zeile['paket'] === 'komplett', 'Erneuter Aufruf führt denselben Lauf zu Ende');
pruefe([$zahl('kbs_organisationen'), $zahl('kbs_plattform_admins')] === [$vorher[0] + 1, $vorher[1] + 1], 'Keine zweite Organisation, kein zweiter Administrator');
