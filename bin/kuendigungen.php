<?php
// Kündigungen zum Vertragsende (Kuendigung::lauf): Am Tag nach dem Vertragsende wird die Organisation gesperrt
// („beendet“), ihr Datenexport erzeugt, geprüft und verschlüsselt unter daten/kuendigungen/ abgelegt; die
// Administratoren bekommen den Download-Link (30 Tage), der Betreiber eine Nachricht. Gescheiterte Exporte und
// Link-Mails holt der nächste Lauf nach. Dazu Erinnerungen vor Linkablauf, wöchentlich an den Betreiber, sobald eine
// Löschung fällig ist, und das Entfernen von Protokolleinträgen nach 3 Jahren. Täglich per Cron aufrufen, z. B.:
//   0 5 * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/kuendigungen.php
// Die Links bauen auf OEFFENTLICHE_URL auf (config.server.php). Lokal gegen die Server-Datenbank:
// KBS_KONFIG=server php bin/kuendigungen.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

// Einzelaufruf; im Betrieb läuft die Aufgabe über bin/cron.php.
exit(Cronlauf::aufgaben()['kuendigungen'](Db::get()) > 0 ? 1 : 0);
