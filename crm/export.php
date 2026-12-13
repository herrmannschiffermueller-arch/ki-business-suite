<?php
declare(strict_types=1);
// CRM: Export der Verkaufschancen-Liste als CSV (Semikolon, UTF-8 mit BOM, für Excel) oder PDF (format=pdf); berücksichtigt die Suche.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$crm = new Crm(db(), $ich['org_id']);
$suche = trim((string)($_GET['suche'] ?? ''));
$pdf = ($_GET['format'] ?? '') === 'pdf';
// erst erzeugen, dann senden: ein Fehler zeigt so die Fehlerseite statt eines kaputten Downloads
$inhalt = $pdf ? Crm::pdf($crm->liste($suche), (string)$ich['org']['name'], $suche) : Crm::csv($crm->liste($suche));
header('Content-Type: ' . ($pdf ? 'application/pdf' : 'text/csv; charset=utf-8'));
header('Content-Disposition: attachment; filename="' . Crm::exportName($ich['org'], $pdf ? 'pdf' : 'csv') . '"');
echo $inhalt;
