<?php
// installiere_kbs_neu.php: Schutz (Code, Sperre, HTTPS), Zustandsdatei und Schreiben der Konfiguration.
declare(strict_types=1);
defined('KBS_INSTALLER_TEST') || define('KBS_INSTALLER_TEST', true);
require_once KBS_WURZEL . '/installiere_kbs_neu.php';

/** Leerer Wegwerf-Ordner für einen Installer-Test. */
function kbsTestOrdner(): string
{
    $o = sys_get_temp_dir() . '/kbs-inst-' . bin2hex(random_bytes(6));
    mkdir($o, 0775, true);
    return $o;
}

/** Löscht einen Wegwerf-Ordner samt Inhalt. */
function kbsTestOrdnerWeg(string $o): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($o, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $d) {
        $d->isDir() ? rmdir($d->getPathname()) : unlink($d->getPathname());
    }
    rmdir($o);
}

pruefe(kbsBasisUrl('/installiere_kbs_neu.php') === '' && kbsBasisUrl('/a/kbs/installiere_kbs_neu.php') === '/a/kbs', 'BASIS_URL im Wurzelverzeichnis und im Unterordner');
pruefe(kbsHttpsOk(['HTTPS' => 'on', 'HTTP_HOST' => 'x.de']) && !kbsHttpsOk(['HTTP_HOST' => 'x.de']) && !kbsHttpsOk(['HTTPS' => 'off', 'HTTP_HOST' => 'x.de']), 'HTTPS verlangt');
pruefe(kbsHttpsOk(['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_HOST' => 'x.de']) && kbsHttpsOk(['SERVER_PORT' => '443', 'HTTP_HOST' => 'x.de']), 'HTTPS hinter einem Proxy und über Port 443');
pruefe(kbsHttpsOk(['HTTP_HOST' => 'kbs-test.localhost:8080']) && !kbsHttpsOk(['HTTP_HOST' => 'localhost.boese.de']), 'Nur .localhost ohne HTTPS');

$o = kbsTestOrdner();
$code = kbsCodeLesenOderAnlegen($o);
pruefe(preg_match('/^[0-9a-f]{16}$/', $code) === 1 && kbsCodeLesenOderAnlegen($o) === $code, 'Code bleibt derselbe');
pruefe(str_starts_with((string)file_get_contents($o . '/kbs-installationscode.php'), '<?php exit; ?>'), 'Codedatei beendet sich beim Aufruf');

pruefe(kbsZustandLesen($o) === [], 'Ohne Zustandsdatei leer');
kbsZustandSchreiben($o, ['db_host' => 'h', 'db_name' => 'n', 'entpackt' => true]);
pruefe(kbsZustandLesen($o) === ['db_host' => 'h', 'db_name' => 'n', 'entpackt' => true]
    && str_starts_with((string)file_get_contents($o . '/kbs-installation-zustand.php'), '<?php exit; ?>'), 'Zustand gelesen wie geschrieben');
kbsTestOrdnerWeg($o);

$o = kbsTestOrdner();
pruefe(!kbsGesperrt($o), 'Leerer Ordner ist offen');
file_put_contents($o . '/config.php', '<?php');
pruefe(kbsGesperrt($o), 'config.php sperrt immer');
unlink($o . '/config.php');
kbsKonfigSchreiben($o . '/config.server.php', ['DB_HOST' => 'h', 'DB_NAME' => 'n']);
pruefe(kbsGesperrt($o), 'config.server.php ohne eigenen Lauf sperrt');
kbsZustandSchreiben($o, ['db_host' => 'h', 'db_name' => 'n']);
pruefe(!kbsGesperrt($o), 'Eigener unfertiger Lauf ist offen');
kbsZustandSchreiben($o, ['db_host' => 'h', 'db_name' => 'andere']);
pruefe(kbsGesperrt($o), 'Andere Datenbank: gesperrt');

$werte = ['DB_PASS' => "a'b\\c\$d\"e", 'DB_HOST' => 'h', 'DB_NAME' => 'n', 'SMTP_PORT' => 587, 'DB_SSL' => false, 'RECHNUNG_BETREIBER' => ['name' => 'Jörg Müßig']];
kbsKonfigSchreiben($o . '/config.server.php', $werte);
$probe = $o . '/probe.php';
file_put_contents($probe, '<?php require ' . var_export($o . '/config.server.php', true) . '; echo json_encode([DB_PASS, SMTP_PORT, DB_SSL, RECHNUNG_BETREIBER]);');
$gelesen = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe)), true);
pruefe($gelesen === [$werte['DB_PASS'], 587, false, ['name' => 'Jörg Müßig']], 'Konfiguration: Sonderzeichen und Umlaute unverändert');
pruefe(kbsKonfigLesen($o . '/config.server.php')['DB_PASS'] === $werte['DB_PASS'] && kbsKonfigLesen($o . '/fehlt.php') === [], 'Konfiguration wieder einlesbar');
kbsTestOrdnerWeg($o);

$pflicht = array_filter(kbsVoraussetzungen(KBS_WURZEL), fn($v) => $v['pflicht']);
// Lokales XAMPP hat zip abgeschaltet: genau das muss die Liste dann als fehlend melden (Aufruf mit -d extension=zip)
$fehlt = array_column(array_filter($pflicht, fn($v) => !$v['ok']), 'text');
pruefe(count($pflicht) >= 10 && $fehlt === (extension_loaded('zip') ? [] : ['PHP-Erweiterung zip']), 'Voraussetzungen: genau das Fehlende wird gemeldet');

// Die Datei darf keine neuere Syntax als PHP 7.1 enthalten, damit die Versionsprüfung überhaupt etwas anzeigt
$quelle = (string)file_get_contents(KBS_WURZEL . '/installiere_kbs_neu.php');
pruefe(preg_match('/\bmatch\s*\(|\bfn\s*\(|str_starts_with|str_ends_with|str_contains|\?->|\breadonly\b|\benum\b|\?\?=/', $quelle) === 0, 'Keine Syntax neuer als PHP 7.1');
