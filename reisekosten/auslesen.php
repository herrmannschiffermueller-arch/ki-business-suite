<?php
declare(strict_types=1);
// KI liest einen Reisebeleg für das Posten-Formular (JSON). Nur POST mit CSRF-Prüfung; gespeichert wird hier nichts.
require __DIR__ . '/_reisekosten.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function rkAntwort(array $daten, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!istPost()) {
    rkAntwort(['fehler' => 'Nur POST.'], 405);
}
// Zu große Uploads verwirft PHP samt aller Felder – das darf nicht wie ein abgelaufenes Formular aussehen
if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    rkAntwort(['fehler' => VertragDateien::zuGross()], 413);
}
csrfPruefen();
try {
    [$inhalt, $name] = VertragDateien::uploadsLesen($_FILES['datei'] ?? null)[0] ?? throw new EingabeFehler('Bitte zuerst einen Beleg auswählen.');
    session_write_close();
    @set_time_limit(200);
    $felder = ReiseKi::auslesen(db(), $orgId, $inhalt, $name, (int)($ich['org']['kleinunternehmer'] ?? 0) === 1);
    rkAntwort(['felder' => $felder, 'datei' => $name]);
} catch (EingabeFehler $ex) {
    rkAntwort(['fehler' => $ex->getMessage()], 422);
} catch (RuntimeException $ex) {
    error_log('[KBS] Reisebeleg auslesen: ' . $ex->getMessage());
    rkAntwort(['fehler' => 'Das KI-Modell hat nicht geantwortet. Bitte versuche es noch einmal.'], 502);
}
