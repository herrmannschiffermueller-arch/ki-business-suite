<?php
// Plattform-Abrechnung: wendet zuerst fällige vorgemerkte Wechsel der Zahlungsweise an (PaketWechsel::anwenden, auch ohne eingeschaltete Abrechnung). Dann PlattformAbrechnung::lauf: legt die fälligen
// Monats- und Jahresrechnungen der Kunden-Organisationen an, holt Versäumtes nach (auch nach Tagen ohne Lauf), stellt die Rechnungen in der
// Betreiber-Organisation und verschickt sie mit PDF; gescheiterte Rechnungen und Versände werden bis zu dreimal
// wiederholt, danach bekommt der Betreiber eine Mail. Solange die Abrechnung nicht eingeschaltet ist (Plattform-Verwaltung oder ABRECHNUNG_AB in der config.php), entsteht keine Rechnung.
// Täglich per Cron aufrufen, z. B.:
//   0 6 * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/plattform-abrechnung.php
// Lokal gegen die Server-Datenbank: KBS_KONFIG=server php bin/plattform-abrechnung.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

// Einzelaufruf; im Betrieb läuft die Aufgabe über bin/cron.php.
exit(Cronlauf::aufgaben()['plattform-abrechnung'](Db::get()) > 0 ? 1 : 0);
