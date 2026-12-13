<?php
/** Gemeinsamer Anfang der Seiten der App „Fahrtenbuch“: Anmeldung, Unternavigation, Fahrtenbuch-Objekt. */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'fahrtenbuch';
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$fb = new Fahrtenbuch(db(), $ich['org_id']);
$unterNav = [['Fahrten', 'fahrtenbuch/index.php', 'fahrten']];
if ($istAdmin) {
    $unterNav[] = ['Fahrzeuge', 'fahrtenbuch/fahrzeuge.php', 'fahrzeuge'];
    $unterNav[] = ['Fahrer', 'fahrtenbuch/fahrer.php', 'fahrer'];
    $unterNav[] = ['Kosten & Reisekosten', 'fahrtenbuch/einstellungen.php', 'einstellungen'];
}
