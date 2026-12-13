<?php
declare(strict_types=1);
// App „Wissensdatenbank“: liefert einen Anhang aus dem Archiv aus (nur angemeldet, nur sichtbare Artikel der eigenen Organisation).
require __DIR__ . '/_wissen.php';
try {
    $datei = $wissen->anhangInhalt((int)($_GET['id'] ?? 0));
} catch (EingabeFehler) {
    http_response_code(404);
    exit('Datei nicht gefunden.');
}
$inline = !isset($_GET['download']) && in_array($datei['mime'], Archiv::ANZEIGBAR, true);
$name = Archiv::sichererDateiname($datei['name']);
header('Content-Type: ' . $datei['mime']);
header('Content-Length: ' . strlen($datei['inhalt']));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . "\"; filename*=UTF-8''" . rawurlencode($name));
echo $datei['inhalt'];
