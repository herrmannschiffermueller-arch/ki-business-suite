<?php
declare(strict_types=1);
// CSV-Liste der Abrechnungen für das Steuerbüro (Administratoren).
require __DIR__ . '/_reisekosten.php';
adminPflicht();
$datum = static fn(string $wert, string $sonst): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $wert) ? $wert : $sonst;
$von = $datum((string)($_GET['von'] ?? ''), date('Y') . '-01-01');
$bis = $datum((string)($_GET['bis'] ?? ''), date('Y') . '-12-31');
$csv = (new ReiseAblage(db(), $orgId, (int)$ich['benutzer_id']))->csv($von, $bis);
header('Cache-Control: private, no-store');
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="Reisekosten_' . $von . '_' . $bis . '.csv"');
exit($csv);
