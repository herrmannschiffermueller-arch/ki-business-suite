<?php
// Liefert das Profilbild eines Benutzers der eigenen Organisation (nur angemeldet, entschlüsselt aus daten/profilbilder).
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$ich = anmeldungPflicht();
$bild = Profilbild::laden(db(), $ich['org_id'], (int)($_GET['id'] ?? $ich['benutzer_id']));
if ($bild === null) {
    http_response_code(404);
    exit;
}
[$daten, $typ] = $bild;
header('Content-Type: ' . $typ);
header('Content-Length: ' . strlen($daten));
// Die Adresse enthält den Dateinamen als Versionsmerkmal (?v=…); ein neues Bild hat eine neue Adresse.
header('Cache-Control: private, max-age=86400');
header('Content-Disposition: inline');
header('X-Content-Type-Options: nosniff');
echo $daten;
