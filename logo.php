<?php
// Liefert das Logo der eigenen Organisation (nur angemeldet).
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$ich = anmeldungPflicht();
$pfad = Logo::pfad($ich['org']['logo_datei']);
if ($pfad === null) {
    http_response_code(404);
    exit;
}
$typ = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($pfad, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
header('Content-Type: ' . $typ);
header('Content-Length: ' . filesize($pfad));
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: inline');
readfile($pfad);
