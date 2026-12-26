<?php
declare(strict_types=1);
// Die Abrechnung als PDF (eigene Reise, Administratoren jede).
require __DIR__ . '/_reisekosten.php';
$r = rkReise($reisen, (int)($_GET['id'] ?? 0));
$pdf = (new ReiseAblage(db(), $orgId, (int)$ich['benutzer_id']))->pdf($r, $reisen->posten((int)$r['id']));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/pdf');
header("Content-Disposition: attachment; filename=\"Reisekosten.pdf\"; filename*=UTF-8''" . rawurlencode('Reisekosten ' . ($r['nummer'] ?? 'Entwurf') . '.pdf'));
header('Content-Length: ' . strlen($pdf));
exit($pdf);
