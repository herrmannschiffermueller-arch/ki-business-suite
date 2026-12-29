<?php
// Workflow „Stichwort im Posteingang“: prüft die eingeschalteten Regeln aller Organisationen und legt Treffer zur
// Freigabe an (lib/PosteingangWorkflow.php). Alle 10 Minuten per Cron aufrufen, z. B.:
//   */10 * * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/workflow-posteingang.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

// Einzelaufruf; im Betrieb läuft die Aufgabe über bin/cron.php.
exit(Cronlauf::aufgaben()['workflow-posteingang'](Db::get()) > 0 ? 1 : 0);
