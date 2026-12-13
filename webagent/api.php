<?php
// JSON-Schnittstelle des KI-Assistenten. POST aktion=frage|entscheiden|modell|neu, optional modell; CSRF im Kopf X-CSRF-Token.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$b = (new Auth(db()))->aktuell();
if ($b === null) {
    http_response_code(401);
    exit(json_encode(['ok' => false, 'fehler' => 'Du bist nicht mehr angemeldet. Bitte Seite neu laden.']));
}
if (!istPost() || !hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'fehler' => 'Sitzung abgelaufen – bitte Seite neu laden.']));
}
session_write_close(); // lange Anfragen an das KI-Modell sollen andere Seiten nicht blockieren
set_time_limit(600);
ini_set('memory_limit', '512M'); // Mails samt Anhängen werden im Speicher zerlegt

$agent = new Agent(db(), (int)$b['org_id'], (int)$b['id']);
$modell = isset($_POST['modell']) ? (string)$_POST['modell'] : null; // Modellwahl im Chat („anbieter:modell“), wird gemerkt
try {
    $ergebnis = match ($_POST['aktion'] ?? '') {
        'frage' => $agent->frage((string)($_POST['text'] ?? ''), $modell),
        'entscheiden' => $agent->entscheiden((string)($_POST['token'] ?? ''), ($_POST['entscheidung'] ?? '') === 'ja', $modell),
        'modell' => (function () use ($b, $modell) {
            KiModelle::wahlSetzen(db(), (int)$b['org_id'], (int)$b['id'], (string)$modell);
            return ['antwort' => '', 'freigabe' => null, 'werkzeuge' => []];
        })(),
        'neu' => (function () use ($agent) {
            $agent->verlaufLoeschen();
            return ['antwort' => '', 'freigabe' => null, 'werkzeuge' => []];
        })(),
        default => throw new EingabeFehler('Unbekannte Aktion.'),
    };
    echo json_encode(['ok' => true] + $ergebnis, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (EingabeFehler $ex) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'fehler' => $ex->getMessage()], JSON_UNESCAPED_UNICODE);
}
