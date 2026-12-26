<?php
// Web-Anfragen: prüft die eingeschalteten Webseiten aller Organisationen (lib/WebAnfragen.php).
// Alle 5 Minuten per Cron aufrufen, z. B.:
//   */5 * * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/web-anfragen.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

// Einzelaufruf; im Betrieb läuft die Aufgabe über bin/cron.php.
exit(Cronlauf::aufgaben()['web-anfragen'](Db::get()) > 0 ? 1 : 0);
