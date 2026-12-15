<?php
// To-Do-Liste: JSON-Schnittstelle für den Pomodoro-Timer (assets/js/todos.js). Nur POST, CSRF-Token im Kopf X-CSRF-Token.
// aktion=start (phase, ref) | stop | fertig (bis) → {ok, timer, naechste}
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$ich = anmeldungPflicht();
if (!istPost()) {
    http_response_code(405);
    exit;
}
$todos = new Todos(db(), $ich['org_id'], $ich['benutzer_id'], appAn('projekte'));

try {
    csrfPruefen();
    $naechste = null;
    switch ($_POST['aktion'] ?? '') {
        case 'start':
            $todos->starten((string)($_POST['phase'] ?? ''), (string)($_POST['ref'] ?? ''));
            break;
        case 'stop':
            $todos->abbrechen();
            break;
        case 'fertig':
            $naechste = $todos->fertig((string)($_POST['bis'] ?? ''));
            break;
        default:
            throw new EingabeFehler('Unbekannte Aktion.');
    }
    echo json_encode(['ok' => true, 'timer' => $todos->timer(), 'naechste' => $naechste], JSON_UNESCAPED_UNICODE);
} catch (EingabeFehler $ex) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'fehler' => $ex->getMessage()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
