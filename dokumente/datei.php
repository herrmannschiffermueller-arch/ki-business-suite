<?php
// Werkzeuge → Dokumente: liefert ein eigenes oder freigegebenes Dokument als TXT, DOCX oder ODT.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$format = (string)($_GET['format'] ?? '');
try {
    $dokument = (new Dokumente(db(), $ich['org_id'], $ich['benutzer_id']))->laden((int)($_GET['id'] ?? 0));
    $inhalt = DokumentExport::erzeugen($format, $dokument['inhalt']);
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
    umleiten('dokumente/index.php');
}
$name = DokumentExport::dateiname($dokument['name'], $format);
header('Content-Type: ' . DokumentExport::FORMATE[$format][1]);
header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
header('Content-Length: ' . strlen($inhalt));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $inhalt;
