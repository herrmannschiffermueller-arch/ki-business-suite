<?php
declare(strict_types=1);
// App „Fahrtenbuch“: CSV-Export der gefilterten Fahrten (Semikolon, UTF-8 mit BOM, für Excel und Finanzamt).
require __DIR__ . '/_fahrtenbuch.php';
$jahr = max(2000, min(2100, (int)($_GET['jahr'] ?? date('Y'))));
$liste = $fb->liste($jahr, (int)($_GET['monat'] ?? 0), (int)($_GET['fahrzeug'] ?? 0), (int)($_GET['fahrer'] ?? 0), (string)($_GET['art'] ?? ''));
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="fahrtenbuch-' . $jahr . '-' . date('Y-m-d') . '.csv"');
echo Fahrtenbuch::csv($liste);
