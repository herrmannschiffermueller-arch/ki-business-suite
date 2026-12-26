<?php
// Kalender: Erinnerungsmails an anstehende Termine. Läuft im Betrieb über bin/cron.php (Gruppe „laufend“, am besten alle
// 5 bis 15 Minuten); dieser Einzelaufruf ist zum Nachholen oder Prüfen.
// Lokal gegen die Server-Datenbank: KBS_KONFIG=server php bin/termin-erinnerungen.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

// Einzelaufruf; im Betrieb läuft die Aufgabe über bin/cron.php.
exit(Cronlauf::aufgaben()['termin-erinnerungen'](Db::get()) > 0 ? 1 : 0);
