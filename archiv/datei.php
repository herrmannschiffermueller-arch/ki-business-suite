<?php
declare(strict_types=1);
// App „Archiv“: liefert eine Archivdatei entschlüsselt aus (nur angemeldet, nur die eigene Organisation) und protokolliert den Abruf.
require __DIR__ . '/_archiv.php';
$eintrag = $archiv->finden((int)($_GET['id'] ?? 0), $mitPersonal);
$inhalt = $eintrag !== null ? $archiv->inhalt($eintrag) : null;
if ($inhalt === null) {
    http_response_code(404);
    exit('Datei nicht gefunden.');
}
$inline = !isset($_GET['download']) && in_array($eintrag['mime'], Archiv::ANZEIGBAR, true);
$archiv->protokollieren($inline ? 'ansehen' : 'herunterladen', (int)$eintrag['id']);

$name = Archiv::sichererDateiname($eintrag['archivnummer'] . '_' . $eintrag['dateiname']);
header('Content-Type: ' . $eintrag['mime']);
header('Content-Length: ' . strlen($inhalt));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
echo $inhalt;
