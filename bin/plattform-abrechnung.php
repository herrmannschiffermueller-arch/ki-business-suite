<?php
// Plattform-Abrechnung: wendet zuerst fällige vorgemerkte Wechsel an (PaketWechsel::anwenden – Abbestellungen und
// Wechsel der Zahlungsweise, auch ohne eingeschaltete Abrechnung). Dann PlattformAbrechnung::lauf: legt die fälligen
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

$gewechselt = PaketWechsel::anwenden(Db::get());
if ($gewechselt > 0) {
    echo date('Y-m-d H:i') . " – Vorgemerkte Wechsel: {$gewechselt} Organisation(en) umgestellt.\n";
}
$abrechnung = new PlattformAbrechnung(Db::get());
if (!$abrechnung->aktiv()) {
    echo date('Y-m-d H:i') . " – Plattform-Abrechnung: nicht eingeschaltet (Plattform-Verwaltung, Abschnitt „Abrechnung“).\n";
    exit(0);
}
foreach ($abrechnung->voraussetzungen() as $satz) {
    fwrite(STDERR, 'Hinweis: ' . $satz . "\n");
}
$erg = $abrechnung->lauf();
echo date('Y-m-d H:i') . " – Plattform-Abrechnung: {$erg['geplant']} Zeitraum/Zeiträume neu geplant, {$erg['versendet']} Rechnung(en) versendet"
    . ($erg['fehler'] > 0 ? ", gescheitert: {$erg['fehler']} (siehe Plattform-Verwaltung und daten/fehler.log)" : '') . "\n";
exit($erg['fehler'] > 0 ? 1 : 0);
