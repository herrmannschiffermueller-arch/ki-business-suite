<?php
// Eigene Workflows: löst alle Zeitauslöser des Katalogs (lib/WorkflowKatalog.php, 'art' => 'zeit') für alle Organisationen aus und
// legt Läufe „zu prüfen“ an; je Definition, Bezug und Anlass (auslösender Termin) höchstens ein Lauf. Täglich per Cron aufrufen, z. B.:
//   30 6 * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/workflow-ausloeser.php
// Lokal gegen die Server-Datenbank: KBS_KONFIG=server php bin/workflow-ausloeser.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

// Einzelaufruf; im Betrieb läuft die Aufgabe über bin/cron.php.
exit(Cronlauf::aufgaben()['workflow-ausloeser'](Db::get()) > 0 ? 1 : 0);
