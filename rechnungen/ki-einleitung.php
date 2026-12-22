<?php
declare(strict_types=1);
// Vorschlag der KI für die Einleitung einer Rechnung (JSON). Nur POST mit CSRF-Prüfung; gespeichert wird nichts.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function antwort(array $daten, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!istPost()) {
    antwort(['fehler' => 'Nur POST.'], 405);
}
csrfPruefen();
if (!appAn('rechnungen')) {
    antwort(['fehler' => 'Die App „Rechnungen“ ist nicht freigeschaltet.'], 403);
}
try {
    $text = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    @set_time_limit(120);
    session_write_close();
    antwort(['text' => RechnungKi::einleitung(db(), $ich['org'], [
        'stichworte' => $text('stichworte'), 'betreff' => $text('betreff'), 'leistungsdatum' => $text('leistungsdatum'),
        'text' => $text('text'), 'positionen' => (array)($_POST['positionen'] ?? []),
    ])]);
} catch (EingabeFehler $ex) {
    antwort(['fehler' => $ex->getMessage()], 422);
}
