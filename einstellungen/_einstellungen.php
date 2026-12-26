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
    if (appAn('rechnungen')) {
        $unterNav[] = ['Rechnungsvorlage', 'einstellungen/rechnungsvorlage.php', 'rechnungsvorlage'];
    }
    $unterNav[] = ['Briefvorlage', 'einstellungen/briefvorlage.php', 'briefvorlage'];
    if (appAn('mitglieder')) {
        $unterNav[] = ['Mitgliedsbeiträge', 'einstellungen/beitraege.php', 'beitraege'];
    }
    $unterNav[] = ['Postfach', 'einstellungen/postfach.php', 'postfach'];
    $unterNav[] = ['Benutzer-Postfächer', 'einstellungen/postfaecher.php', 'postfaecher'];
    if (appAn('webagent')) {
        $unterNav[] = ['KI-Assistent', 'einstellungen/webagent.php', 'webagent'];
    }
    // Im Testzeitraum führt der Link im Hinweisband zu „Kunde werden“, dort gibt es keinen eigenen Reiter.
    if (!Apps::imTestmodus($ich['org'])) {
        $unterNav[] = ['Apps & Kosten', 'einstellungen/apps.php', 'apps'];
    }
    $unterNav[] = ['Datensicherung', 'einstellungen/datensicherung.php', 'datensicherung'];
    if (Einrichtung::bereit($ich['org'])) $unterNav[] = ['Einrichtungsassistent', 'einrichtung.php', 'einrichtung'];
}
