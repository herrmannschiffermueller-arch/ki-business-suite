<?php
declare(strict_types=1);
// App „Mitglieder“: CSV-Export der gefilterten Mitgliederliste (Semikolon, UTF-8 mit BOM, für Excel).
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$mitglieder = new Mitglieder(db(), $ich['org_id']);
$status = in_array($_GET['status'] ?? 'aktuell', ['aktuell', 'ausgetreten', ''], true) ? (string)($_GET['status'] ?? 'aktuell') : 'aktuell';
$art = isset(Mitglieder::ARTEN[$_GET['art'] ?? '']) ? (string)$_GET['art'] : '';
$liste = $mitglieder->liste(trim((string)($_GET['suche'] ?? '')), $status, $art);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="mitglieder-' . date('Y-m-d') . '.csv"');
echo Mitglieder::csv($liste);
