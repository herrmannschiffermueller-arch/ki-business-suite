<?php
// JSON: Phase einer Verkaufschance ändern (Board). POST id, phase; CSRF im Kopf X-CSRF-Token.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

$b = (new Auth(db()))->aktuell();
if ($b === null || !istPost()) {
    http_response_code($b === null ? 401 : 405);
    exit(json_encode(['ok' => false, 'fehler' => 'Nicht angemeldet.']));
}
$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!hash_equals(csrfToken(), $token)) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'fehler' => 'Sitzung abgelaufen – bitte Seite neu laden.']));
}
try {
    $id = (int)($_POST['id'] ?? 0);
    $crmPhase = new Crm(db(), (int)$b['org_id']);
    $vorher = (string)($crmPhase->nachId($id)['phase'] ?? '');
    $gewonnen = $crmPhase->setzePhase($id, (string)($_POST['phase'] ?? ''), (int)$b['id']);
    if (($_POST['phase'] ?? '') === 'verloren' && $vorher !== 'verloren') {
        workflowNachVerlust($id);
    }
    // Neu gewonnen: Workflow „Rechnung“ auslösen, das Board springt zur Kontrollansicht
    $weiter = $gewonnen ? workflowNachGewinn($id) : null;
    if ($weiter !== null) {
        flash('Der Workflow „Rechnung“ wurde ausgelöst – bitte prüfen und ausführen.');
    }
    echo json_encode(['ok' => true, 'weiter' => $weiter], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (EingabeFehler $ex) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'fehler' => $ex->getMessage()]);
}
