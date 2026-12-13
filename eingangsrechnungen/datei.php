<?php
declare(strict_types=1);
// Lädt eine zu einer Eingangsrechnung hochgeladene Datei herunter (immer als Download, nie im Namen der Suite angezeigt).
require __DIR__ . '/../includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$ich = anmeldungPflicht();
try {
    $d = (new EingangsrechnungDateien(db(), $ich['org_id']))->lesen((int)($_GET['id'] ?? 0));
} catch (EingabeFehler $ex) {
    http_response_code(404);
    exit($ex->getMessage());
}
header('Content-Type: application/octet-stream');
header("Content-Disposition: attachment; filename=\"datei\"; filename*=UTF-8''" . rawurlencode($d['name']));
header('Content-Length: ' . strlen($d['inhalt']));
exit($d['inhalt']);
