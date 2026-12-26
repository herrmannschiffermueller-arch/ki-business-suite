<?php
declare(strict_types=1);
// Rücksprung von Google: nur für den angemeldeten Benutzer, der die Anmeldung in dieser Sitzung gestartet hat.
require __DIR__ . '/_einstellungen.php';
adminPflicht();

try {
    AgentGoogle::anmeldungAbschliessen(db(), $ich['org'], $ich['benutzer_id'], $_SESSION, $_GET, AgentGoogle::ruecksprung());
    flash('Google ist verbunden.');
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
}
header('Location: ' . Einrichtung::ruecksprungZiel($_SESSION, url('kommunikation/konnektoren.php', ['app' => Konnektoren::wahl($_SESSION['kbs_konnektor'] ?? null) ?? 'drive'])), true, 303);
