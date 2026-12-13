<?php
declare(strict_types=1);
// Anhang einer E-Mail herunterladen. Immer als Datei, nie im Browser anzeigen.
require __DIR__ . '/_kommunikation.php';

session_write_close();
if ($konto === null) {
    http_response_code(404);
    exit;
}
try {
    $mail = Kommunikation::lesen($konto, $ordner, (int)($_GET['uid'] ?? 0));
} catch (RuntimeException | EingabeFehler $ex) {
    http_response_code(404);
    exit(e(postfachMeldung($ex)));
}
$a = $mail['anhaenge'][(int)($_GET['nr'] ?? -1)] ?? null;
if ($a === null) {
    http_response_code(404);
    exit('Diesen Anhang gibt es nicht.');
}
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', $a['name']) . '"; filename*=UTF-8\'\'' . rawurlencode($a['name']));
header('Content-Length: ' . strlen($a['inhalt']));
header('Cache-Control: no-store');
echo $a['inhalt'];
