<?php
declare(strict_types=1);
// HTML-Teil einer E-Mail für den Rahmen in ansehen.php. Eigene, strenge Sicherheitsköpfe – nie ohne sie ausliefern.
require __DIR__ . '/_kommunikation.php';

header('Content-Security-Policy: ' . Kommunikation::rahmenCsp(!empty($_GET['bilder'])));
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
session_write_close();
if ($konto === null) {
    http_response_code(404);
    exit;
}
try {
    $mail = Kommunikation::lesen($konto, $ordner, (int)($_GET['uid'] ?? 0));
} catch (RuntimeException | EingabeFehler $ex) {
    exit('<p>' . e(postfachMeldung($ex)) . '</p>');
}
header('Content-Type: text/html; charset=utf-8');
echo Kommunikation::rahmen($mail['html'], $mail['eingebettet']);
