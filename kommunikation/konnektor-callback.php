<?php
declare(strict_types=1);
// Rücksprung vom Anbieter (Slack, Zoom …): nur für den angemeldeten Benutzer, der die Anmeldung in dieser Sitzung
// gestartet hat. Diese Adresse tragen die Organisationen in ihre App beim Anbieter ein.
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();

$dienst = Konnektor::laufenderDienst($_SESSION);
try {
    $dienst = Konnektor::anmeldungAbschliessen(db(), $ich['org'], $ich['benutzer_id'], $_SESSION, $_GET, Konnektor::ruecksprung());
    flash(Konnektor::name($dienst) . ' ist verbunden.');
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
}
$app = Konnektoren::wahl($_SESSION['kbs_konnektor_app'] ?? null);
$app = $app !== null && Konnektoren::dienst($app) === $dienst ? $app : $dienst;
header('Location: ' . Einrichtung::ruecksprungZiel($_SESSION, url('kommunikation/konnektoren.php', $app !== null ? ['app' => $app] : [])), true, 303);
