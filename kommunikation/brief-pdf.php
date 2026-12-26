<?php
declare(strict_types=1);
// PDF eines Geschäftsbriefs: aktueller Stand oder (?versendet=1) die zuletzt versendete Fassung
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$briefe = new Briefe(db(), $ich['org_id'], $ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin');
$brief = $briefe->finden((int)($_GET['id'] ?? 0));
if ($brief === null) {
    http_response_code(404);
    exit('Der Brief wurde nicht gefunden.');
}
try {
    if (isset($_GET['auftrag'])) {
        $online = new BriefOnline(db(), $ich['org_id'], $ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin');
        $gehoert = in_array((int)$_GET['auftrag'], array_map('intval', array_column($online->auftraege($brief['id']), 'id')), true);
        $pdf = $gehoert ? $online->pdf((int)$_GET['auftrag']) : null;
    } else {
        $pdf = isset($_GET['versendet']) ? $briefe->versandPdf($brief['id']) : BriefPdf::erzeugen(db(), $ich['org'], $brief, $ich['benutzer_id']);
    }
} catch (EingabeFehler $ex) {
    http_response_code(404);
    exit($ex->getMessage());
}
if ($pdf === null) {
    http_response_code(404);
    exit('Dieser Brief wurde noch nicht versendet.');
}
header('Content-Type: application/pdf');
header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', BriefPdf::dateiname($brief)) . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
