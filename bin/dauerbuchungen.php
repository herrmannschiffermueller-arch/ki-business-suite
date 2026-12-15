<?php
// FIBU: bucht in allen Organisationen die fälligen Dauerbuchungen (EÜR und doppelte Buchführung) zum Fälligkeitsdatum, holt
// verpasste Termine nach und schickt den Administratoren eine Mail, wenn ein Termin nicht gebucht werden konnte. Dasselbe holt die
// FIBU beim Öffnen nach – der Cron sorgt dafür, dass auch ohne Aufruf pünktlich gebucht wird.
// Täglich per Cron aufrufen, z. B.:
//   30 5 * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/dauerbuchungen.php
// Lokal gegen die Server-Datenbank: KBS_KONFIG=server php bin/dauerbuchungen.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

$erg = Dauerbuchungen::alleNachholen(Db::get());
echo date('Y-m-d H:i') . " – Dauerbuchungen: {$erg['gebucht']} gebucht in {$erg['orgs']} Organisation(en)" . ($erg['fehler'] > 0 ? ", {$erg['fehler']} Fehler (siehe Dauerbuchungen in der FIBU)" : '') . "\n";
exit($erg['fehler'] > 0 ? 1 : 0);
