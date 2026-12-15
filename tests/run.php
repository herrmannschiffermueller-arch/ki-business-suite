<?php
// Testläufer ohne PHPUnit: baut TEST_DB_NAME (lokale XAMPP-MariaDB) neu auf und führt tests/*Test.php aus.
// Aufruf: php tests/run.php [Filter]
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

if (TEST_DB_NAME === DB_NAME || !str_contains(TEST_DB_NAME, 'test')) {
    fwrite(STDERR, "TEST_DB_NAME muss eine eigene Testdatenbank sein (Name mit „test“).\n");
    exit(2);
}
if (!in_array(DB_HOST, ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "Tests laufen nur gegen eine lokale Datenbank (DB_HOST = 127.0.0.1).\n");
    exit(2);
}

$server = Db::server();
$server->exec('DROP DATABASE IF EXISTS `' . TEST_DB_NAME . '`');
$server->exec('CREATE DATABASE `' . TEST_DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo = Db::verbinden(TEST_DB_NAME);
Db::setzen($pdo);
Db::schemaAnlegen($pdo);

$GLOBALS['ok'] = 0;
$GLOBALS['fail'] = 0;
// Archivdateien der Tests in einen eigenen Ordner (nicht nach daten/archiv)
$archivTestOrdner = sys_get_temp_dir() . '/kbs-archiv-test-' . getmypid();
Archiv::setzeBasis($archivTestOrdner);
// ebenso die verschlüsselten Exportdateien (nicht nach daten/kuendigungen)
$ablageTestOrdner = sys_get_temp_dir() . '/kbs-kuendigungen-test-' . getmypid();
ExportAblage::setzeBasis($ablageTestOrdner);

function pruefe(bool $bedingung, string $text): void
{
    if ($bedingung) {
        $GLOBALS['ok']++;
        echo "  OK   $text\n";
    } else {
        $GLOBALS['fail']++;
        echo "  FAIL $text\n";
    }
}

function erwarteFehler(callable $f, string $teiltext, string $text): void
{
    try {
        $f();
        pruefe(false, $text . ' (kein Fehler)');
    } catch (EingabeFehler $e) {
        pruefe(str_contains($e->getMessage(), $teiltext), $text . ($teiltext !== '' && !str_contains($e->getMessage(), $teiltext) ? ' – Meldung: ' . $e->getMessage() : ''));
    }
}

/** Schalter der Organisation (websuche, mail) für Tests direkt setzen. */
function testSchalter(PDO $pdo, int $orgId, array $an): void
{
    $pdo->prepare('UPDATE kbs_organisationen SET agent_bausteine = ? WHERE id = ?')->execute([implode(',', $an), $orgId]);
}

/** Organisations-ID der Organisation eines Benutzers (für Anmeldungen in Tests). */
function kennungVon(string $benutzername): string
{
    $stmt = Db::get()->prepare('SELECT o.kennung FROM kbs_benutzer b JOIN kbs_organisationen o ON o.id = b.org_id WHERE b.benutzername = ?');
    $stmt->execute([Benutzer::normalisiereName($benutzername)]);
    return (string)$stmt->fetchColumn();
}

/** Legt eine Test-Organisation mit Admin an. @return array{0:int,1:int} */
function testOrg(PDO $pdo, string $kuerzel, ?string $fibu = 'euer', array $extra = []): array
{
    return (new Organisationen($pdo))->registrieren(array_merge([
        'name' => "Test $kuerzel GmbH", 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'email' => "info@$kuerzel.test",
        'thema' => 'hanse', 'fibu_modus' => $fibu,
    ], $extra), ['name' => "Admin $kuerzel", 'email' => "admin@$kuerzel.test", 'benutzername' => "admin-$kuerzel",
        'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1']);
}

$filter = $argv[1] ?? '';
foreach (glob(__DIR__ . '/*Test.php') as $datei) {
    if ($filter !== '' && stripos(basename($datei), $filter) === false) {
        continue;
    }
    echo basename($datei) . "\n";
    require $datei;
}
foreach (glob($archivTestOrdner . '/*', GLOB_ONLYDIR) ?: [] as $ordner) {
    Archiv::dateienDerOrganisationLoeschen((int)basename($ordner));
}
@rmdir($archivTestOrdner);
array_map('unlink', glob($ablageTestOrdner . '/*') ?: []);
@rmdir($ablageTestOrdner);
echo "\n{$GLOBALS['ok']} OK, {$GLOBALS['fail']} FAIL\n";
exit($GLOBALS['fail'] > 0 ? 1 : 0);
