<?php
declare(strict_types=1);
// App „Personal“ (Administratoren): Export der Mitarbeiter als CSV (Semikolon, UTF-8 mit BOM, für Excel) oder PDF (format=pdf),
// ohne Gehalt und IBAN; berücksichtigt die Auswahl der Liste (Status und Abteilung).
require __DIR__ . '/_personal.php';
adminPflicht();
$nur = in_array($_GET['nur'] ?? 'aktiv', ['aktiv', 'ausgetreten', ''], true) ? (string)($_GET['nur'] ?? 'aktiv') : 'aktiv';
$abteilung = trim((string)($_GET['abteilung'] ?? ''));
$pdf = ($_GET['format'] ?? '') === 'pdf';
$liste = $pers->mitarbeiterListe($nur);
if ($abteilung !== '') {
    $liste = array_values(array_filter($liste, fn($m) => $m['abteilung'] === $abteilung));
}
$auswahl = ['aktiv' => 'Aktive', 'ausgetreten' => 'Ausgetretene', '' => 'Alle'][$nur] . ($abteilung !== '' ? ' · Abteilung ' . $abteilung : '');
// erst erzeugen, dann senden: ein Fehler zeigt so die Fehlerseite statt eines kaputten Downloads
$inhalt = $pdf ? Personal::pdf($liste, (string)$ich['org']['name'], $auswahl) : Personal::csv($liste);
header('Content-Type: ' . ($pdf ? 'application/pdf' : 'text/csv; charset=utf-8'));
header('Content-Disposition: attachment; filename="' . Personal::exportName($ich['org'], $pdf ? 'pdf' : 'csv') . '"');
echo $inhalt;
