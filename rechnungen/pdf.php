<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$rech = new Rechnungen(db(), $ich['org_id']);
$r = $rech->nachId((int)($_GET['id'] ?? 0));
if ($r === null) {
    http_response_code(404);
    exit('Rechnung nicht gefunden.');
}
$pdf = $rech->pdf((int)$r['id']);
$name = ($r['nummer'] ?? 'Entwurf-' . $r['id']) . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
