<?php
// installiere_kbs_neu.php: Reihenfolge der Schritte, Sperrprüfung und Cron-Zeilen.
declare(strict_types=1);
defined('KBS_INSTALLER_TEST') || define('KBS_INSTALLER_TEST', true);
require_once KBS_WURZEL . '/installiere_kbs_neu.php';

$code = '0123456789abcdef';
pruefe(kbsSchritt([], [], $code) === 'code' && kbsSchritt(['geprueft' => true], ['code' => 'falsch', 'schritt' => 'aufbauen'], $code) === 'code', 'Ohne richtigen Code immer die Code-Eingabe');
pruefe(kbsSchritt([], ['code' => $code, 'schritt' => 'aufbauen'], $code) === 'pruefen', 'Schritte lassen sich nicht überspringen');
pruefe(kbsSchritt(['geprueft' => true, 'entpackt_ab' => 200], ['code' => $code], $code) === 'entpacken', 'Angefangenes Entpacken wird fortgesetzt');
$z = [];
$folge = [];
foreach (['geprueft' => 'pruefen', 'entpackt' => 'entpacken', 'datenbank' => 'datenbank', 'betreiber' => 'betreiber', 'mail' => 'mail', 'schluessel' => 'schluessel', 'aufgebaut' => 'aufbauen', 'stimme' => 'stimme'] as $merker => $schritt) {
    $folge[] = kbsSchritt($z, ['code' => $code], $code) === $schritt;
    $z[$merker] = true;
}
pruefe(!in_array(false, $folge, true) && kbsSchritt($z, ['code' => $code], $code) === 'abschluss', 'Feste Reihenfolge bis zum Abschluss');

pruefe(kbsSperrErgebnis(403, true) === 'gesperrt' && kbsSperrErgebnis(404, true) === 'gesperrt' && kbsSperrErgebnis(0, true) === 'nicht prüfbar' && kbsSperrErgebnis(200, true) === 'offen' && kbsSperrErgebnis(301, true) === 'nicht prüfbar', 'Sperrprüfung: nie „in Ordnung“ ohne Beleg');

$z = kbsCronZeilen('/srv/www/kbs');
pruefe(count($z) === 4
    && $z[0] === '*/5 * * * *  /usr/bin/php /srv/www/kbs/bin/cron.php laufend --server'
    && $z[1] === '0 5 * * *  /usr/bin/php /srv/www/kbs/bin/cron.php export --server'
    && $z[2] === '30 5 * * *  /usr/bin/php /srv/www/kbs/bin/cron.php buchhaltung --server'
    && $z[3] === '0 9 * * *  /usr/bin/php /srv/www/kbs/bin/cron.php mails --server', 'Vier Cron-Zeilen mit --server');
pruefe(array_keys(Cronlauf::GRUPPEN) === ['laufend', 'export', 'buchhaltung', 'mails'], 'Die Zeilen decken alle Gruppen ab');

// Abschluss: nur die eigenen Dateien verschwinden
$a = sys_get_temp_dir() . '/kbs-ende-' . bin2hex(random_bytes(6));
mkdir($a . '/daten', 0775, true);
foreach (['suite.zip', 'fotos.zip', 'installiere_kbs_neu.php', KBS_CODEDATEI, 'daten/pruefung-0a1b2c3d.txt', 'daten/behalten.txt'] as $d) {
    file_put_contents($a . '/' . $d, 'x');
}
kbsZustandSchreiben($a, ['zip' => 'suite.zip']);
kbsSchrittAbschluss($a, ['zip' => 'suite.zip'], $code, true);
pruefe(!is_file($a . '/suite.zip') && !is_file($a . '/installiere_kbs_neu.php') && !is_file($a . '/' . KBS_CODEDATEI) && !is_file($a . '/' . KBS_ZUSTANDSDATEI), 'Abschluss löscht Suite-ZIP, Seite, Code und Zustand');
pruefe(is_file($a . '/fotos.zip') && is_file($a . '/daten/behalten.txt'), 'Fremde Dateien bleiben liegen');
pruefe(!is_file($a . '/daten/pruefung-0a1b2c3d.txt'), 'Die Prüfdatei verschwindet');
array_map('unlink', array_merge(glob($a . '/daten/*'), glob($a . '/*.zip')));
rmdir($a . '/daten');
rmdir($a);

// Der Ablauf selbst: eine Anfrage je Unterprozess in einem leeren Ordner
$o = sys_get_temp_dir() . '/kbs-ablauf-' . bin2hex(random_bytes(6));
mkdir($o);
copy(KBS_WURZEL . '/installiere_kbs_neu.php', $o . '/installiere_kbs_neu.php');
$aufruf = function (array $server, array $post) use ($o): string {
    $probe = $o . '/probe.php';
    file_put_contents($probe, '<?php define("KBS_INSTALLER_TEST", true); require ' . var_export($o . '/installiere_kbs_neu.php', true)
        . '; $_SERVER = ' . var_export($server + ['SCRIPT_NAME' => '/installiere_kbs_neu.php', 'REQUEST_METHOD' => $post ? 'POST' : 'GET'], true)
        . '; $_POST = ' . var_export($post, true) . '; kbsAblauf(' . var_export($o, true) . ');');
    $aus = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1');
    unlink($probe);
    return $aus;
};
$https = ['HTTPS' => 'on', 'HTTP_HOST' => 'x.example'];
$seite = $aufruf(['HTTP_HOST' => 'x.example'], []);
pruefe(str_contains($seite, 'HTTPS') && !is_file($o . '/kbs-installationscode.php'), 'Ohne HTTPS: Abbruch, keine Codedatei');
$seite = $aufruf($https, []);
$echt = kbsCodeLesenOderAnlegen($o);
pruefe(str_contains($seite, 'Installationscode') && !str_contains($seite, $echt), 'Erste Seite fragt nach dem Code, ohne ihn zu zeigen');
pruefe(str_contains($aufruf($https, ['code' => 'falsch']), 'stimmt nicht'), 'Falscher Code wird gemeldet');
pruefe(str_contains($aufruf($https, ['code' => $echt]), 'PHP-Erweiterung pdo_mysql'), 'Richtiger Code führt zur Serverprüfung');
file_put_contents($o . '/config.php', '<?php');
unlink($o . '/kbs-installationscode.php');
$seite = $aufruf($https, ['code' => $echt]);
pruefe(str_contains($seite, 'gesperrt') && !is_file($o . '/kbs-installationscode.php'), 'Eingerichtete Suite: gesperrt, keine neue Codedatei');
array_map('unlink', glob($o . '/*'));
rmdir($o);
