<?php
// installiere_kbs_neu.php: das ZIP finden, prüfen und in Portionen entpacken.
declare(strict_types=1);
defined('KBS_INSTALLER_TEST') || define('KBS_INSTALLER_TEST', true);
require_once KBS_WURZEL . '/installiere_kbs_neu.php';

if (!class_exists('ZipArchive')) {
    echo "  ÜBERSPRUNGEN: PHP-Erweiterung zip fehlt (Aufruf: php -d extension=zip tests/run.php Installer)\n";
    return;
}

/** Baut ein ZIP mit den Einträgen Name => Inhalt. */
function kbsTestZip(string $datei, array $eintraege): void
{
    $z = new ZipArchive();
    $z->open($datei, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($eintraege as $name => $inhalt) {
        $z->addFromString($name, $inhalt);
    }
    $z->close();
}

/** Der Aufruf wirft eine RuntimeException, deren Text $teil enthält. */
function kbsWirft(callable $f, string $teil): bool
{
    try {
        $f();
        return false;
    } catch (RuntimeException $e) {
        return str_contains($e->getMessage(), $teil);
    }
}

$o = sys_get_temp_dir() . '/kbs-zip-' . bin2hex(random_bytes(6));
mkdir($o);
$v = 'ki-business-suite-main/';
$inhalt = [$v . 'schema.sql' => 'S', $v . 'lib/Db.php' => 'D', $v . '.htaccess' => 'H', $v . 'index.php' => 'I', $v . 'assets/video/a.mp4' => 'V'];
foreach (['tests/x.php', 'docs/x.md', 'werbevideo/x.mp4', 'video/x.mp4', 'src/input.css', 'node_modules/x.js', '.playwright-mcp/x', 'db-sql-exports/alt.sql',
    '.gitignore', '.gitattributes', 'package.json', 'package-lock.json', 'CLAUDE.md', 'upload-liste-hetzner.md', 'config.php', 'config.server.php',
    'AGB-KBS-2026.pdf', 'AVV-KBS-2026.pdf', 'lib/signatur/herrmann-schiffermueller.png', 'installiere_kbs_neu.php'] as $weg) {
    $inhalt[$v . $weg] = 'x';
}
$inhalt[$v . 'db-sql-exports/.htaccess'] = 'H2';

pruefe(kbsWirft(fn() => kbsZipFinden($o), 'ZIP'), 'Ohne ZIP: Meldung');
kbsTestZip($o . '/fremd.zip', ['a/b.txt' => 'x']);
pruefe(kbsWirft(fn() => kbsZipFinden($o), 'ZIP'), 'Fremdes ZIP wird nicht genommen');
kbsTestZip($o . '/ki-business-suite-main.zip', $inhalt);
$zip = kbsZipFinden($o);
pruefe(basename($zip) === 'ki-business-suite-main.zip', 'Das Suite-ZIP wird gefunden');
kbsTestZip($o . '/zweites.zip', $inhalt);
pruefe(kbsWirft(fn() => kbsZipFinden($o), 'mehr als ein'), 'Zwei Suite-ZIPs: Meldung');
unlink($o . '/zweites.zip');

$plan = kbsZipPlan($zip);
$pfade = array_keys($plan);
sort($pfade);
pruefe($pfade === ['.htaccess', 'assets/video/a.mp4', 'db-sql-exports/.htaccess', 'index.php', 'lib/Db.php', 'schema.sql'], 'Plan ohne Oberordner und ohne Ausgelassenes');

foreach (['../boese.php', '/abs.php', 'C:/x.php', 'a/../../x.php'] as $boese) {
    kbsTestZip($o . '/boese.zip', [$v . 'schema.sql' => 'S', $v . 'lib/Db.php' => 'D', $v . $boese => 'x']);
    pruefe(kbsWirft(fn() => kbsZipPlan($o . '/boese.zip'), 'unsicher'), 'Unsicherer Pfad abgelehnt: ' . $boese);
}
unlink($o . '/boese.zip');

file_put_contents($o . '/index.php', 'fremd');
pruefe(kbsKonflikte($o, $plan) === ['index.php'], 'Vorhandene fremde Datei wird genannt');
unlink($o . '/index.php');
pruefe(kbsKonflikte($o, $plan) === [], 'Ohne fremde Dateien keine Konflikte');

$naechster = kbsEntpacken($zip, $o, $plan, 0, 0);
pruefe($naechster === 1, 'Ohne Zeit genau eine Datei je Aufruf');
$runden = 1;
while ($naechster !== -1 && $runden++ < 50) {
    $naechster = kbsEntpacken($zip, $o, $plan, $naechster, 0);
}
pruefe($naechster === -1 && file_get_contents($o . '/lib/Db.php') === 'D' && file_get_contents($o . '/.htaccess') === 'H'
    && file_get_contents($o . '/assets/video/a.mp4') === 'V' && !file_exists($o . '/tests') && !file_exists($o . '/config.php'), 'In Portionen vollständig entpackt');

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($o, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $d) {
    $d->isDir() ? rmdir($d->getPathname()) : unlink($d->getPathname());
}
rmdir($o);
