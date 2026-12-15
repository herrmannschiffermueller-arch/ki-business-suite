<?php
// Liefert das Foto (Person) bzw. Logo (Firma) eines Kontakts der eigenen Organisation (nur angemeldet, entschlüsselt aus daten/kontaktfotos).
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$bild = KontaktFoto::laden(db(), (int)$ich['org_id'], (int)($_GET['id'] ?? 0));
if ($bild === null) {
    http_response_code(404);
    exit;
}
[$daten, $typ] = $bild;
header('Content-Type: ' . $typ);
header('Content-Length: ' . strlen($daten));
// Die Adresse enthält den Dateinamen als Versionsmerkmal (?v=…); ein neues Foto hat eine neue Adresse.
header('Cache-Control: private, max-age=86400');
header('Content-Disposition: inline');
header('X-Content-Type-Options: nosniff');
echo $daten;
