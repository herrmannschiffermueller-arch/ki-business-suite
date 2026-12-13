<?php
declare(strict_types=1);
// Startet die Google-Anmeldung (OAuth) des Besitzers der persönlichen Zugänge.
require __DIR__ . '/_einstellungen.php';
adminPflicht();

// Nach der Anmeldung zurück zu der App, von der aus verbunden wurde
$_SESSION['kbs_konnektor'] = Konnektoren::wahl($_GET['app'] ?? null) ?? 'drive';
try {
    $ziel = AgentGoogle::anmeldungStarten(db(), $ich['org'], $ich['benutzer_id'], $_SESSION, AgentGoogle::ruecksprung());
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
    $ziel = url('kommunikation/konnektoren.php', ['app' => $_SESSION['kbs_konnektor']]);
}
header('Location: ' . $ziel, true, 303);
