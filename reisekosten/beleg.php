<?php
declare(strict_types=1);
// Lädt einen Beleg herunter (immer als Download, nie im Namen der Suite angezeigt).
require __DIR__ . '/_reisekosten.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try {
    $d = $reisen->belegLesen((int)($_GET['reise'] ?? 0), (int)($_GET['beleg'] ?? 0));
} catch (EingabeFehler $ex) {
    http_response_code(404);
    exit($ex->getMessage());
}
header('Content-Type: application/octet-stream');
header("Content-Disposition: attachment; filename=\"beleg\"; filename*=UTF-8''" . rawurlencode($d['name']));
header('Content-Length: ' . strlen($d['inhalt']));
exit($d['inhalt']);
