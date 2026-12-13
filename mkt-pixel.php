<?php
// Öffentlich: Zählpixel für Öffnungen von Marketing-Mails (?t=<Token>). Zählt nur bei Kampagnen mit Tracking
// und nur die erste Öffnung; liefert immer ein transparentes 1×1-GIF.
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
try {
    Marketing::oeffnungMerken(db(), (string)($_GET['t'] ?? ''));
} catch (Throwable) {
    // Das Bild wird trotzdem ausgeliefert.
}
header('Content-Type: image/gif');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex');
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
