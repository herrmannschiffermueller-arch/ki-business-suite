<?php
// Fragt Organisationen nach dem kostenlosen Testzeitraum per Mail, ob sie Kunde werden möchten (KundeWerden).
// Jede Organisation bekommt die Mail einmal, 31 Tage nach der Freigabe. Täglich per Cron aufrufen, z. B.:
//   15 8 * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/test-erinnerung.php
// Lokal gegen die Server-Datenbank: KBS_KONFIG=server php bin/test-erinnerung.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

[$ok, $fehler] = KundeWerden::erinnern(Db::get(), absoluteUrl('einstellungen/kunde-werden.php'));
echo date('Y-m-d H:i') . " – Erinnerungen verschickt: $ok" . ($fehler > 0 ? ", gescheitert: $fehler (siehe daten/fehler.log)" : '') . "\n";
exit($fehler > 0 ? 1 : 0);
