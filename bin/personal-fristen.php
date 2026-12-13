<?php
// App „Personal“: schickt den Administratoren jeder Organisation eine Sammelmail mit neu anstehenden Fristen (Probezeitende,
// Vertragsende, Geburtstage, Dienstjubiläen, ablaufende Dokumente) im eingestellten Vorlauf; jede Frist nur einmal.
// Täglich per Cron aufrufen, z. B.:
//   0 7 * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/personal-fristen.php
// Lokal gegen die Server-Datenbank: KBS_KONFIG=server php bin/personal-fristen.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

[$ok, $fehler] = Personal::fristenErinnern(Db::get());
echo date('Y-m-d H:i') . " – Fristerinnerungen Personal verschickt: $ok Organisation(en)" . ($fehler > 0 ? ", gescheitert: $fehler (siehe Fehlerprotokoll)" : '') . "\n";
exit($fehler > 0 ? 1 : 0);
