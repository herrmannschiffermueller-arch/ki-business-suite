<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$rech = new Rechnungen(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$r = $rech->nachId($id);
if ($r === null || $r['status'] === 'entwurf') {
    http_response_code(404);
    exit('Rechnung nicht gefunden.');
}
$e = new ERechnung(db(), $ich['org_id']);
try {
    $xml = $e->xml($id);
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
    umleiten('rechnungen/ansehen.php', ['id' => $id]);
}
$e->geladen($id);
header('Content-Type: application/xml; charset=utf-8');
header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $e->dateiname($r)) . '"');
header('Content-Length: ' . strlen($xml));
header('Cache-Control: private, no-store');
echo $xml;
