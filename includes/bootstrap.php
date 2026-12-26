<?php
declare(strict_types=1);

define('KBS_WURZEL', dirname(__DIR__));

// Auf dem Webserver gilt config.server.php, falls vorhanden (kein Umbenennen nötig, kein Konflikt mit einer
// versehentlich mit hochgeladenen lokalen config.php). Lokal (CLI, PHP-Testserver, localhost) gilt config.php.
$kbsHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
$kbsLokal = PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server' || preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $kbsHost) === 1;
$kbsKonfig = (!$kbsLokal && is_file(KBS_WURZEL . '/config.server.php')) ? KBS_WURZEL . '/config.server.php' : KBS_WURZEL . '/config.php';
// Kommandozeile mit KBS_KONFIG=server: gegen die Server-Datenbank arbeiten (z. B. bin/plattform-admin.php).
if (PHP_SAPI === 'cli' && getenv('KBS_KONFIG') === 'server') {
    $kbsKonfig = KBS_WURZEL . '/config.server.php';
}
if (!is_file($kbsKonfig)) {
    http_response_code(500);
    exit('config.php fehlt – bitte aus config.example.php anlegen.');
}
require $kbsKonfig;
unset($kbsHost, $kbsLokal, $kbsKonfig);
// Die eigene Organisation des Betreibers (Dienste außerhalb der EU-Regel); in der config überschreibbar.
defined('KBS_EIGENE_ORG') || define('KBS_EIGENE_ORG', 'KBS-631218');

spl_autoload_register(function (string $klasse): void {
    $datei = KBS_WURZEL . '/lib/' . $klasse . '.php';
    if (preg_match('/^[A-Za-z0-9_]+$/', $klasse) && is_file($datei)) {
        require $datei;
    }
});

require __DIR__ . '/funktionen.php';

date_default_timezone_set('Europe/Berlin');

if (PHP_SAPI !== 'cli' && installationLaeuft(KBS_WURZEL, (string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
    http_response_code(503);
    header('Retry-After: 600');
    exit('Diese Installation wird gerade eingerichtet. Bitte versuche es später noch einmal.');
}

if (PHP_SAPI !== 'cli') {
    sicherheitsKoepfe();
    sitzungStarten();
    set_exception_handler(function (Throwable $e): void {
        error_log('[KBS] ' . $e);
        $kennung = substr(hash('sha256', $e->getMessage() . $e->getFile() . $e->getLine()), 0, 8);
        // Protokoll in daten/ (per .htaccess gesperrt), höchstens 1 MB
        $log = KBS_WURZEL . '/daten/fehler.log';
        if (!is_file($log) || filesize($log) < 1048576) {
            @file_put_contents($log, date('c') . " [$kennung] " . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "
", FILE_APPEND);
        }
        if (!headers_sent()) {
            http_response_code(500);
        }
        // Mit ?diagnose=<HMAC> (nur mit dem App-Schlüssel berechenbar) wird die Meldung angezeigt.
        $diagnose = hash_equals(Krypto::hmac('diagnose'), (string)($_GET['diagnose'] ?? ''));
        echo '<!doctype html><meta charset="utf-8"><title>Fehler</title><body style="font-family:system-ui;padding:2rem">'
            . '<h1>Da ist etwas schiefgegangen.</h1><p>Der Fehler wurde protokolliert (Kennung ' . e($kennung) . '). Bitte versuche es gleich noch einmal.</p>'
            . ($diagnose ? '<pre style="white-space:pre-wrap">' . e(get_class($e) . ': ' . $e->getMessage() . "
" . $e->getFile() . ':' . $e->getLine() . "
PHP " . PHP_VERSION) . '</pre>' : '')
            . '<p><a href="' . e(url('/')) . '">Zur Startseite</a></p></body>';
    });
    // Seiten abgeschalteter Apps sperren (Plattform-Verwaltung → Apps)
    appSperrePruefen();
}
