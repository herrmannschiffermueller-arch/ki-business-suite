<?php
// ElevenLabs-Stimmen des KI-Assistenten. POST aktion=liste (JSON) oder aktion=sprich mit stimme und text (audio/mpeg);
// CSRF im Kopf X-CSRF-Token. Nur für den Besitzer des ElevenLabs-Zugangs (AgentStimme).
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Cache-Control: no-store');

$fehler = static function (int $status, string $meldung): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['ok' => false, 'fehler' => $meldung], JSON_UNESCAPED_UNICODE));
};

$b = (new Auth(db()))->aktuell();
if ($b === null) {
    $fehler(401, 'Du bist nicht mehr angemeldet. Bitte Seite neu laden.');
}
if (!istPost() || !hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    $fehler(400, 'Sitzung abgelaufen – bitte Seite neu laden.');
}
session_write_close();

$org = (new Organisationen(db()))->nachId((int)$b['org_id']);
$stimme = $org === null ? null : AgentStimme::fuer($org, (int)$b['id'], db());
if ($stimme === null) {
    $fehler(403, 'ElevenLabs ist für dich nicht eingerichtet.');
}
try {
    if (($_POST['aktion'] ?? '') === 'liste') {
        $liste = $stimme->stimmen();
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok' => true, 'stimmen' => $liste], JSON_UNESCAPED_UNICODE));
    }
    if (($_POST['aktion'] ?? '') === 'sprich') {
        $mp3 = $stimme->sprich((string)($_POST['text'] ?? ''), (string)($_POST['stimme'] ?? ''));
        header('Content-Type: audio/mpeg');
        header('Content-Length: ' . strlen($mp3));
        header('X-Content-Type-Options: nosniff');
        exit($mp3);
    }
    $fehler(422, 'Unbekannte Aktion.');
} catch (EingabeFehler $ex) {
    $fehler(422, $ex->getMessage());
}
