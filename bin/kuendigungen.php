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

// Große Exporte brauchen Zeit, aber ein hängender Lauf soll nicht ewig laufen (der nächste Tag versucht es erneut).
set_time_limit(3600);
// Große Exporte brauchen Speicher: memory_limit auf mindestens 1024M anheben (nie senken; -1 = unbegrenzt bleibt).
// Bricht ein Export trotzdem ab, meldet das der nächste Lauf (Kuendigung::EXPORT_BEGONNEN).
$grenze = trim((string)ini_get('memory_limit'));
if ($grenze !== '-1') {
    $bytes = (int)$grenze;
    $bytes *= match (strtolower(substr($grenze, -1))) {
        'g' => 1024 ** 3,
        'm' => 1024 ** 2,
        'k' => 1024,
        default => 1,
    };
    if ($bytes < 1024 ** 3) {
        ini_set('memory_limit', '1024M');
    }
}
if (!defined('OEFFENTLICHE_URL') || (string)OEFFENTLICHE_URL === '') {
    fwrite(STDERR, "Hinweis: OEFFENTLICHE_URL ist nicht gesetzt – die Download-Links zeigen auf https://hsc-sa.de.\n");
}

$erg = (new Kuendigung(Db::get()))->lauf();
echo date('Y-m-d H:i') . " – Kündigungen: {$erg['exporte']} Export(e) erstellt, {$erg['erinnert']} Erinnerung(en) vor Linkablauf, "
    . "{$erg['faellig']} fällige Löschung(en) gemeldet, {$erg['entfernt']} Datei(en) und {$erg['protokoll']} alte(r) Protokolleintrag/-einträge entfernt"
    . ($erg['fehler'] > 0 ? ", gescheitert: {$erg['fehler']} (siehe daten/fehler.log)" : '') . "\n";
exit($erg['fehler'] > 0 ? 1 : 0);
