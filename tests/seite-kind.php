<?php
// Hilfsprozess für Seitentests: rendert eine Seite wie eine Anfrage eines angemeldeten Benutzers gegen die Testdatenbank.
// Aufruf: php seite-kind.php <JSON-Datei mit db, benutzer, org, seite, get, post, belege>
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$a = json_decode((string)file_get_contents($argv[1]), true);
if (!str_contains($a['db'], 'test') || !in_array(DB_HOST, ['127.0.0.1', 'localhost'], true)) {
    exit(2);
}
Db::setzen(Db::verbinden($a['db']));
ReiseBelege::setzeBasis($a['belege']);
Mail::$abfangen = fn() => null;
$_SESSION = ['benutzer_id' => $a['benutzer'], 'org_id' => $a['org'], 'zuletzt' => time(), 'csrf' => 'test'];
$datei = realpath(KBS_WURZEL . '/' . $a['seite']);
$_GET = $a['get'];
$_POST = $a['post'] === [] ? [] : $a['post'] + ['csrf' => 'test'];
$_REQUEST = $_GET + $_POST;
$_SERVER = array_replace($_SERVER, ['REQUEST_METHOD' => $_POST === [] ? 'GET' : 'POST', 'SCRIPT_FILENAME' => $datei, 'SCRIPT_NAME' => '/' . $a['seite'],
    'PHP_SELF' => '/' . $a['seite'], 'REQUEST_URI' => '/' . $a['seite'], 'HTTP_HOST' => 'localhost']);
error_reporting(E_ALL);
ini_set('display_errors', '1');
register_shutdown_function(static function (): void {
    echo "\n@@STATUS " . json_encode(['code' => http_response_code() ?: 200, 'flash' => array_column($_SESSION['flash'] ?? [], 'text')], JSON_UNESCAPED_UNICODE);
});
appSperrePruefen();
require $datei;
