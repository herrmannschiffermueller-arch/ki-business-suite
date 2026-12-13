<?php
// Legt einen Plattform-Administrator an (oder setzt sein Passwort neu). Wiederholbar.
// Aufruf: php bin/plattform-admin.php <benutzername> ["Anzeigename"]
//   Passwort aus der Umgebungsvariablen KBS_PASSWORT, sonst Abfrage auf der Konsole.
//   Gegen die Server-Datenbank (config.server.php): KBS_KONFIG=server php bin/plattform-admin.php …
// Ein vorgegebenes Passwort darf hier kürzer als die Passwortregel sein (mindestens 8 Zeichen); es gibt dann eine Warnung.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$benutzername = (string)($argv[1] ?? '');
$name = (string)($argv[2] ?? 'Plattform-Administrator');
if ($benutzername === '') {
    fwrite(STDERR, "Aufruf: php bin/plattform-admin.php <benutzername> [\"Anzeigename\"]\n");
    exit(2);
}
$passwort = getenv('KBS_PASSWORT');
if ($passwort === false || $passwort === '') {
    echo 'Passwort: ';
    $passwort = rtrim((string)fgets(STDIN), "\r\n");
}

try {
    Benutzer::pruefePasswort($passwort, $passwort);
} catch (EingabeFehler $ex) {
    fwrite(STDERR, 'Warnung: ' . $ex->getMessage() . " Das Passwort wird trotzdem gesetzt – bitte nach der Anmeldung ändern.\n");
}

$pdo = Db::get();
$plattform = new Plattform($pdo);
try {
    if ($plattform->adminPasswortSetzen($benutzername, $passwort, false)) {
        echo "Passwort von „{$benutzername}“ neu gesetzt (" . DB_NAME . ").\n";
    } else {
        $plattform->adminAnlegen($benutzername, $name, $passwort, false);
        echo "Plattform-Administrator „{$benutzername}“ angelegt (" . DB_NAME . ").\n";
    }
} catch (EingabeFehler $ex) {
    fwrite(STDERR, $ex->getMessage() . "\n");
    exit(1);
}
