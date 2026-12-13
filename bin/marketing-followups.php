<?php
// Verschickt fällige Follow-ups der Marketing-Kampagnen aller Organisationen (an Empfänger ohne Antwort und ohne
// Abmeldung, X Tage nach der ersten Mail). Täglich per Cron aufrufen, z. B.:
//   30 9 * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/marketing-followups.php
// Lokal gegen die Server-Datenbank: KBS_KONFIG=server php bin/marketing-followups.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

[$anzahl, $fehler] = Marketing::followupsSenden(Db::get());
echo date('Y-m-d H:i') . " – Follow-ups gesendet: $anzahl" . ($fehler > 0 ? ", gescheitert: $fehler (siehe daten/fehler.log)" : '') . "\n";
exit($fehler > 0 ? 1 : 0);
