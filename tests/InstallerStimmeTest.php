<?php
// installiere_kbs_neu.php: das Paket der Vorlese-Stimme herunterladen, prüfen und entpacken.
declare(strict_types=1);
defined('KBS_INSTALLER_TEST') || define('KBS_INSTALLER_TEST', true);
require_once KBS_WURZEL . '/installiere_kbs_neu.php';

if (!class_exists('ZipArchive') || !function_exists('curl_init')) {
    echo "  ÜBERSPRUNGEN: PHP-Erweiterung zip oder curl fehlt (Aufruf: php -d extension=zip tests/run.php Installer)\n";
    return;
}

$o = sys_get_temp_dir() . '/kbs-stimme-' . bin2hex(random_bytes(6));
mkdir($o . '/www', 0775, true);
mkdir($o . '/ziel/daten', 0775, true);
$paket = function (array $eintraege) use ($o): array {
    $datei = $o . '/www/paket.zip';
    $z = new ZipArchive();
    $z->open($datei, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($eintraege as $name => $inhalt) {
        $z->addFromString($name, $inhalt);
    }
    $z->close();
    return [$datei, hash_file('sha256', $datei)];
};
$dateiUrl = fn(string $pfad): string => 'file:///' . ltrim(str_replace('\\', '/', $pfad), '/');
$rest = fn(): array => glob($o . '/ziel/daten/*') ?: [];

[$datei, $summe] = $paket(['assets/stimme/modell.onnx' => 'MODELL']);
pruefe(str_contains(kbsStimmeInstallieren($dateiUrl($datei), str_repeat('0', 64), $o . '/ziel'), 'Prüfsumme') && !is_dir($o . '/ziel/assets') && $rest() === [], 'Falsche Prüfsumme: Meldung, nichts entpackt, kein Rest');
pruefe(kbsStimmeInstallieren($dateiUrl($o . '/fehlt.zip'), $summe, $o . '/ziel') !== '' && $rest() === [], 'Fehlende Datei: Meldung, kein Rest');
pruefe(kbsStimmeInstallieren($dateiUrl($datei), $summe, $o . '/ziel') === '' && file_get_contents($o . '/ziel/assets/stimme/modell.onnx') === 'MODELL' && $rest() === [], 'Richtiges Paket wird entpackt, das ZIP entfernt');

foreach (['config.server.php', 'assets/stimme/../../boese.php', 'assets/stimme/boese.php'] as $boese) {
    [$datei, $summe] = $paket(['assets/stimme/gut.json' => '{}', $boese => 'x']);
    $meldung = kbsStimmeInstallieren($dateiUrl($datei), $summe, $o . '/ziel');
    pruefe($meldung !== '' && !is_file($o . '/ziel/assets/stimme/gut.json') && !is_file($o . '/ziel/config.server.php') && !is_file($o . '/boese.php'), 'Unerlaubter Eintrag: nichts geschrieben (' . $boese . ')');
}

// Wie bei GitHub: Umleitung auf die eigentliche Datei
[$datei, $summe] = $paket(['assets/stimme/netz.onnx' => 'NETZ']);
file_put_contents($o . '/router.php', '<?php
if ($_SERVER["REQUEST_URI"] === "/um") { header("Location: /datei", true, 302); return true; }
if ($_SERVER["REQUEST_URI"] === "/datei") { readfile(__DIR__ . "/www/paket.zip"); return true; }
http_response_code(404); echo "nicht da"; return true;');
$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $o . '/router.php'], [1 => ['file', $o . '/server.log', 'w'], 2 => ['file', $o . '/server.log', 'a']], $rohre, $o);
for ($i = 0; $i < 50 && !($s = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(100000);
}
pruefe(kbsStimmeInstallieren('http://127.0.0.1:' . $port . '/um', $summe, $o . '/ziel') === '' && is_file($o . '/ziel/assets/stimme/netz.onnx'), 'Download folgt der Umleitung');
pruefe(str_contains(kbsStimmeInstallieren('http://127.0.0.1:' . $port . '/weg', $summe, $o . '/ziel'), '404') && $rest() === [], 'Status 404 wird gemeldet');
proc_terminate($server);
proc_close($server);
pruefe(preg_match('/^[0-9a-f]{64}$/', KBS_STIMME_SHA256) === 1 && str_starts_with(KBS_STIMME_URL, 'https://github.com/herrmannschiffermueller-arch/ki-business-suite/releases/download/'), 'Adresse und Prüfsumme sind eingetragen');

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($o, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $d) {
    $d->isDir() ? rmdir($d->getPathname()) : unlink($d->getPathname());
}
rmdir($o);
