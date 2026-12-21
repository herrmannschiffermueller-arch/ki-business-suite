<?php
declare(strict_types=1);
// CRM: Export der Verkaufschancen-Liste als CSV (Semikolon, UTF-8 mit BOM, für Excel) oder PDF (format=pdf); berücksichtigt Suche und Jahr.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$crm = new Crm(db(), $ich['org_id']);
$suche = trim((string)($_GET['suche'] ?? ''));
$jahr = Crm::jahrWert($_GET['jahr'] ?? '');
$pdf = ($_GET['format'] ?? '') === 'pdf';
// erst erzeugen, dann senden: ein Fehler zeigt so die Fehlerseite statt eines kaputten Downloads
$inhalt = $pdf ? Crm::pdf($crm->liste($suche, '', null, $jahr), (string)$ich['org']['name'], $suche, $jahr) : Crm::csv($crm->liste($suche, '', null, $jahr));
header('Content-Type: ' . ($pdf ? 'application/pdf' : 'text/csv; charset=utf-8'));
header('Content-Disposition: attachment; filename="' . Crm::exportName($ich['org'], $pdf ? 'pdf' : 'csv', null, $jahr) . '"');
echo $inhalt;
