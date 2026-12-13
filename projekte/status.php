<?php
// JSON: Status einer Aufgabe ändern (Board). POST id, status; CSRF im Kopf X-CSRF-Token.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

$b = (new Auth(db()))->aktuell();
if ($b === null || !istPost()) {
    http_response_code($b === null ? 401 : 405);
    exit(json_encode(['ok' => false, 'fehler' => 'Nicht angemeldet.']));
}
if (!hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'fehler' => 'Sitzung abgelaufen – bitte Seite neu laden.']));
}
try {
    (new Projekte(db(), (int)$b['org_id']))->aufgabeStatus((int)($_POST['id'] ?? 0), (string)($_POST['status'] ?? ''));
    echo json_encode(['ok' => true]);
} catch (EingabeFehler $ex) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'fehler' => $ex->getMessage()]);
}
