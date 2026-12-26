<?php
declare(strict_types=1);
// JSON-Schnittstelle der Dokumentensuche: liest wartende Dokumente der Organisation (nur Administratoren). POST, CSRF im Kopf X-CSRF-Token.
// Der offene Reiter „Dokumente“ ruft sie wiederholt auf, solange „offen“ größer als 0 ist.
require __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$b = (new Auth(db()))->aktuell();
if ($b === null) {
    http_response_code(401);
    exit(json_encode(['ok' => false, 'fehler' => 'Du bist nicht mehr angemeldet. Bitte lade die Seite neu.']));
}
if (!istPost() || !hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'fehler' => 'Sitzung abgelaufen – bitte lade die Seite neu.']));
}
session_write_close(); // Das Lesen größerer Dokumente soll andere Seiten nicht blockieren
set_time_limit(60);

$org = (new Organisationen(db()))->nachId((int)$b['org_id']);
if ($org === null || !Apps::an(Apps::mitBenutzer($org, $b), 'wissen') || $b['rolle'] !== 'admin') {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'fehler' => 'Dafür hast du keine Berechtigung.']));
}
try {
    $stand = (new WissenDokumente(db(), (int)$b['org_id'], (int)$b['id']))->verarbeiten(8.0);
    echo json_encode(['ok' => true] + $stand);
} catch (EingabeFehler $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'fehler' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Dokumentensuche: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'fehler' => 'Beim Lesen der Dokumente ist ein Fehler aufgetreten.']);
}
