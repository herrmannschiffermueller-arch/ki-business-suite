<?php
/** Gemeinsamer Anfang der Seiten der App „Personal“: Anmeldung, Rolle, eigener Mitarbeiter, Unternavigation, Farben. */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'personal';
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$pers = new Personal(db(), $ich['org_id']);
// Mit dem angemeldeten Benutzer verknüpfter Mitarbeiter (Selbstbedienung: eigene Daten, Urlaubsanträge)
$ichMa = $pers->mitarbeiterVonBenutzer($ich['benutzer_id']);
$unterNav = $istAdmin
    ? [['Mitarbeiter', 'personal/index.php', 'mitarbeiter'], ['Abwesenheiten', 'personal/abwesenheiten.php', 'abwesenheiten'],
        ['Lohn', 'personal/lohn.php', 'lohn'], ['Einstellungen', 'personal/einstellungen.php', 'einstellungen']]
    : [['Mein Bereich', 'personal/index.php', 'mein'], ['Abwesenheiten', 'personal/abwesenheiten.php', 'abwesenheiten']];
if ($istAdmin && $ichMa !== null) {
    array_splice($unterNav, 1, 0, [['Mein Bereich', 'personal/mein.php', 'mein']]);
}
/** Badge-Klassen je Art und Status der Abwesenheit. */
$artFarbe = ['urlaub' => 'badge-blau', 'krank' => 'badge-rot', 'kind_krank' => 'badge-wein', 'sonderurlaub' => 'badge-gruen',
    'fortbildung' => 'badge-akzent', 'unbezahlt' => '', 'ueberstunden' => 'badge-gelb'];
$statusFarbe = ['beantragt' => 'badge-warn', 'genehmigt' => 'badge-plus', 'abgelehnt' => 'badge-minus', 'storniert' => ''];
