<?php
// Sammelaufruf für die Cronjobs (lib/Cronlauf.php). Vier Cronjobs ersetzen die neun Einzelaufrufe:
//   */5 * * * *  /usr/bin/php /usr/www/users/…/ki-business-suite/bin/cron.php laufend
//   0 5 * * *    /usr/bin/php /usr/www/users/…/ki-business-suite/bin/cron.php export
//   30 5 * * *   /usr/bin/php /usr/www/users/…/ki-business-suite/bin/cron.php buchhaltung
//   0 9 * * *    /usr/bin/php /usr/www/users/…/ki-business-suite/bin/cron.php mails
// Liegt auf dem Server nur config.server.php, „--server“ anhängen (entspricht KBS_KONFIG=server).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
if (in_array('--server', $argv, true)) {
    putenv('KBS_KONFIG=server');
}
require __DIR__ . '/../lib/Cronlauf.php';

$gruppe = (string)($argv[1] ?? '');
if (!isset(Cronlauf::GRUPPEN[$gruppe])) {
    fwrite(STDERR, 'Aufruf: php bin/cron.php ' . implode('|', array_keys(Cronlauf::GRUPPEN)) . " [--server]\n");
    exit(2);
}
require __DIR__ . '/../includes/bootstrap.php';

exit(Cronlauf::gruppe($gruppe, Db::get()));
