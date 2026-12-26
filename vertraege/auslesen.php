<?php
declare(strict_types=1);
// KI liest eine Vertragsdatei für das Formular (JSON). Nur POST mit CSRF-Prüfung; gespeichert wird hier nichts.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function antwort(array $daten, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!istPost()) {
    antwort(['fehler' => 'Nur POST.'], 405);
}
// Zu große Uploads verwirft PHP samt aller Felder – das darf nicht wie ein abgelaufenes Formular aussehen
if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    antwort(['fehler' => VertragDateien::zuGross()], 413);
}
csrfPruefen();

try {
    if (!EinkaufAgent::verfuegbar($ich['org'])) {
        throw new EingabeFehler('Der KI-Assistent ist nicht eingeschaltet (Einstellungen → KI-Assistent → „Mit KI-Modell“).');
    }
    $gespeichert = (int)($_POST['datei_id'] ?? 0);
    if ($gespeichert > 0) {
        // Nur eine Datei genau dieses Vertrags der eigenen Organisation
        $dateien = new VertragDateien(db(), $ich['org_id']);
        if (!in_array($gespeichert, array_column($dateien->liste((int)($_POST['vertrag'] ?? 0)), 'id'), true)) {
            throw new EingabeFehler('Diese Datei gibt es nicht (mehr).');
        }
        ['inhalt' => $inhalt, 'name' => $name] = $dateien->lesen($gespeichert);
    } else {
        [$inhalt, $name] = VertragDateien::uploadsLesen($_FILES['datei'] ?? null)[0] ?? throw new EingabeFehler('Bitte zuerst eine Datei auswählen.');
    }
    session_write_close();
    @set_time_limit(200);
    $lieferanten = array_column((new Lieferanten(db(), $ich['org_id']))->liste(), 'name', 'id');
    $firma = (string)$ich['org']['name'];
    $roh = (new EinkaufAgent(db(), $ich['org_id']))->vertragDateiAuslesen($inhalt, $name, $firma);
    antwort(Vertraege::ausKi($roh, $lieferanten, $firma) + ['datei' => $name]);
} catch (EingabeFehler $ex) {
    antwort(['fehler' => $ex->getMessage()], 422);
} catch (RuntimeException $ex) {
    error_log('[KBS] Vertrag auslesen: ' . $ex->getMessage());
    antwort(['fehler' => 'Das KI-Modell hat nicht geantwortet. Bitte versuche es noch einmal.'], 502);
}
