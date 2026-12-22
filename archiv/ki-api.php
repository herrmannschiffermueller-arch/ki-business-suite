<?php
declare(strict_types=1);
// App „Archiv“: KI-Vorschlag für Schlagwörter und Beschreibung einer ausgewählten Datei (JSON; die Datei wird nicht gespeichert).
// POST: datei (Upload), CSRF-Token im Feld csrf oder im Kopf X-CSRF-Token. Antwort: {ok, schlagwoerter, beschreibung, modell} oder {ok:false, fehler}.
require __DIR__ . '/_archiv.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$antwort = static function (array $d, int $status = 200): void { http_response_code($status); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); };
if (!istPost()) {
    $antwort(['ok' => false, 'fehler' => 'Nur POST.'], 405);
    exit;
}
if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $antwort(['ok' => false, 'fehler' => 'Die Datei ist zu groß für den Server.'], 413);
    exit;
}
csrfPruefen();
try {
    [$inhalt, $name] = Archiv::uploadLesen($_FILES['datei'] ?? null);
    session_write_close(); // die KI braucht einige Sekunden, die Sitzung soll solange nicht gesperrt sein
    @set_time_limit(120);
    $antwort(['ok' => true] + ArchivKi::analysieren(db(), $ich['org_id'], $inhalt, $name));
} catch (EingabeFehler $ex) {
    $antwort(['ok' => false, 'fehler' => $ex->getMessage()], 422);
}
