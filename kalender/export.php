<?php
// Kalender: die eigenen und freigegebenen Termine als .ics-Datei herunterladen.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$termine = new Termine(db(), $ich['org_id'], (int)$ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin');
$datei = IcalSchreiber::datei($termine->sichtbare());
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="kalender-' . date('Y-m-d') . '.ics"');
header('Content-Length: ' . strlen($datei));
echo $datei;
