<?php
declare(strict_types=1);
// Zwischenspeichern vor dem PDF, KI-Entwurf und Anschrift aus einem Kontakt (JSON). Nur POST mit CSRF-Prüfung.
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
$briefe = new Briefe(db(), $ich['org_id'], $ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin');
try {
    $aktion = (string)($_POST['aktion'] ?? '');
    if ($aktion === 'speichern') {
        $id = (int)($_POST['id'] ?? 0);
        $merker = $_SESSION['brief_neu'] ?? [];
        $id = $briefe->speichernEinmal($id > 0 ? $id : null, $_POST, $merker);
        $_SESSION['brief_neu'] = $merker;
        antwort(['id' => $id]);
    }
    if ($aktion === 'kontakt') {
        if (!appAn('kontakte')) {
            throw new EingabeFehler('Die App Kontakte ist nicht freigeschaltet.');
        }
        antwort($briefe->vorbelegung((int)($_POST['kontakt_id'] ?? 0)));
    }
    if ($aktion === 'entwurf') {
        if (!Kommunikation::kiVerfuegbar($ich['org'])) {
            throw new EingabeFehler('Für eure Organisation ist kein KI-Zugang eingerichtet.');
        }
        @set_time_limit(120);
        session_write_close();
        antwort(BriefKi::entwurf(db(), $ich['org'], (string)($_POST['stichworte'] ?? ''), (string)($_POST['betreff'] ?? ''), (string)($_POST['text'] ?? '')));
    }
    throw new EingabeFehler('Unbekannte Aktion.');
} catch (EingabeFehler $ex) {
    antwort(['fehler' => $ex->getMessage()], 422);
}
