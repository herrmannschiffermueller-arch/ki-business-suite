<?php
// Testläufer ohne PHPUnit: legt je Lauf eine eigene Datenbank in der lokalen XAMPP-MariaDB an (KBS_TEST_DB = TEST_DB_NAME + Prozessnummer),
// führt tests/*Test.php aus und löscht sie am Ende wieder. Mehrere Läufe können damit gleichzeitig laufen.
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

define('KBS_TEST_DB', TEST_DB_NAME . '_' . getmypid());
$server = Db::server();
// Reste abgebrochener Läufe (z. B. mit Strg+C beendet) nach einem Tag entfernen
$alte = $server->prepare('SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_SCHEMA REGEXP ? GROUP BY TABLE_SCHEMA HAVING MAX(CREATE_TIME) < NOW() - INTERVAL 1 DAY');
$alte->execute(['^' . TEST_DB_NAME . '_[0-9]+(_import)?$']);
foreach ($alte->fetchAll(PDO::FETCH_COLUMN) as $alt) {
    $server->exec('DROP DATABASE IF EXISTS `' . $alt . '`');
}
$server->exec('DROP DATABASE IF EXISTS `' . KBS_TEST_DB . '`');
$server->exec('CREATE DATABASE `' . KBS_TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
// Läuft auch nach einem Abbruch (Fatal error, exit). Eine neue Verbindung, weil Tests die alte schließen oder sperren können.
register_shutdown_function(static function (): void {
    try {
        $s = Db::server();
        foreach ([KBS_TEST_DB, KBS_TEST_DB . '_import'] as $db) {
            $s->exec('DROP DATABASE IF EXISTS `' . $db . '`');
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Testdatenbank ' . KBS_TEST_DB . ' nicht gelöscht: ' . $e->getMessage() . "\n");
    }
});
$pdo = Db::verbinden(KBS_TEST_DB);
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
// ebenso die Datensicherungen (nicht nach db-sql-exports)
$sicherungTestOrdner = sys_get_temp_dir() . '/kbs-sicherung-test-' . getmypid();
Datensicherung::setzeBasis($sicherungTestOrdner);

// ebenso das Briefpapier (nicht nach daten/briefpapier)
$briefpapierTestOrdner = sys_get_temp_dir() . '/kbs-briefpapier-test-' . getmypid();
RechnungBriefpapier::setzeBasis($briefpapierTestOrdner);
$briefPapierTestOrdner = sys_get_temp_dir() . '/kbs-brief-papier-test-' . getmypid();
BriefPapier::setzeBasis($briefPapierTestOrdner);
$unterschriftTestOrdner = sys_get_temp_dir() . '/kbs-unterschrift-test-' . getmypid();
Unterschrift::setzeBasis($unterschriftTestOrdner);
$briefTestOrdner = sys_get_temp_dir() . '/kbs-briefe-test-' . getmypid();
Briefe::setzeBasis($briefTestOrdner);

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
foreach (glob($sicherungTestOrdner . '/*', GLOB_ONLYDIR) ?: [] as $ordner) {
    Datensicherung::entfernen((int)basename($ordner));
}
@unlink($sicherungTestOrdner . '/.htaccess');
@rmdir($sicherungTestOrdner);
foreach (glob($briefpapierTestOrdner . '/*', GLOB_ONLYDIR) ?: [] as $ordner) {
    RechnungBriefpapier::dateienDerOrganisationLoeschen((int)basename($ordner));
}
@rmdir($briefpapierTestOrdner);
foreach (glob($briefPapierTestOrdner . '/*', GLOB_ONLYDIR) ?: [] as $ordner) {
    BriefPapier::dateienDerOrganisationLoeschen((int)basename($ordner));
}
@rmdir($briefPapierTestOrdner);
array_map('unlink', glob($unterschriftTestOrdner . '/*') ?: []);
@rmdir($unterschriftTestOrdner);
foreach (glob($briefTestOrdner . '/*', GLOB_ONLYDIR) ?: [] as $ordner) {
    Briefe::dateienDerOrganisationLoeschen((int)basename($ordner));
}
@rmdir($briefTestOrdner);
echo "\n{$GLOBALS['ok']} OK, {$GLOBALS['fail']} FAIL\n";
exit($GLOBALS['fail'] > 0 ? 1 : 0);
