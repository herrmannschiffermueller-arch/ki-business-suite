<?php
declare(strict_types=1);
// Startet die Anmeldung (OAuth) eines Benutzers bei einem Konnektor mit eigener Verbindung (Slack, Zoom …).
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();

$dienst = Konnektor::dienst($_GET['dienst'] ?? null);
if ($dienst === null) {
    header('Location: ' . url('kommunikation/konnektoren.php'), true, 303);
    exit;
}
// Nach der Anmeldung zurück zu der App, von der aus verbunden wurde (bei Microsoft 365 eine von vier)
$app = Konnektoren::wahl($_GET['app'] ?? null);
$_SESSION['kbs_konnektor_app'] = $app !== null && Konnektoren::dienst($app) === $dienst ? $app : $dienst;
// Aus dem Einrichtungsassistenten gestartet: danach dorthin zurück
$_SESSION['kbs_oauth_ziel'] = ($_GET['ziel'] ?? '') === 'assistent' ? 'assistent' : '';
try {
    $ziel = Konnektor::anmeldungStarten(db(), $ich['org'], $ich['benutzer_id'], $dienst, $_SESSION, Konnektor::ruecksprung());
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
    $ziel = Einrichtung::ruecksprungZiel($_SESSION, url('kommunikation/konnektoren.php', ['app' => $_SESSION['kbs_konnektor_app']]));
}
header('Location: ' . $ziel, true, 303);
