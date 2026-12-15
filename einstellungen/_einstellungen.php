<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'einstellungen';
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$unterNav = [['Mein Profil', 'einstellungen/index.php', 'profil'], ['E-Mail-Design', 'einstellungen/mail-design.php', 'mail-design']];
if ($istAdmin) {
    $unterNav[] = ['Organisation', 'einstellungen/organisation.php', 'organisation'];
    $unterNav[] = ['Benutzer', 'einstellungen/benutzer.php', 'benutzer'];
    if (appAn('mitglieder')) {
        $unterNav[] = ['Mitgliedsbeiträge', 'einstellungen/beitraege.php', 'beitraege'];
    }
    $unterNav[] = ['Postfach', 'einstellungen/postfach.php', 'postfach'];
    $unterNav[] = ['Benutzer-Postfächer', 'einstellungen/postfaecher.php', 'postfaecher'];
    if (appAn('webagent')) {
        $unterNav[] = ['KI-Assistent', 'einstellungen/webagent.php', 'webagent'];
    }
    if (Apps::imTestmodus($ich['org'])) {
        $unterNav[] = ['Kunde werden', 'einstellungen/kunde-werden.php', 'kunde'];
    } else {
        $unterNav[] = ['Apps & Kosten', 'einstellungen/apps.php', 'apps'];
    }
    $unterNav[] = ['Datenexport', 'einstellungen/daten.php', 'daten'];
}
