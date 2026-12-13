<?php
// JSON-Schnittstelle der App Marketing. POST aktion=entwurf|vorlage|senden; CSRF im Kopf X-CSRF-Token.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$b = (new Auth(db()))->aktuell();
if ($b === null) {
    http_response_code(401);
    exit(json_encode(['ok' => false, 'fehler' => 'Du bist nicht mehr angemeldet. Bitte Seite neu laden.']));
}
if (!istPost() || !hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'fehler' => 'Sitzung abgelaufen – bitte Seite neu laden.']));
}
session_write_close(); // Anfragen an das KI-Modell und der Versand sollen andere Seiten nicht blockieren
set_time_limit(300);

$orgId = (int)$b['org_id'];
$m = new Marketing(db(), $orgId);
$org = $m->org();
try {
    switch ($_POST['aktion'] ?? '') {
        case 'entwurf':
            // Entwurf für einen Empfänger: per KI-Agent (KI-Assistent im Marketing-Wrapper) oder aus der Vorlage
            $e = $m->empfaengerNachId((int)($_POST['empfaenger'] ?? 0)) ?? throw new EingabeFehler('Empfänger nicht gefunden.');
            $k = $m->bearbeitbar((int)$e['kampagne_id']);
            if ($e['status'] === 'gesperrt') {
                throw new EingabeFehler('Diese Adresse hat sich abgemeldet.');
            }
            $entwurf = MarketingAgent::verfuegbar($org)
                ? (new MarketingAgent(db(), $orgId, (int)$b['id']))->entwurf($k, $e, $m->platzhalterWerte($e))
                : $m->entwurfAusVorlage($k, $e);
            $m->entwurfSpeichern((int)$e['id'], $entwurf['betreff'], $entwurf['text']);
            $ergebnis = $entwurf + ['status' => Marketing::STATUS['entwurf']];
            break;
        case 'vorlage':
            // Vorlage mit Platzhaltern für die Erstmail oder das Follow-up; nutzt das Briefing aus dem Formular
            $k = $m->bearbeitbar((int)($_POST['kampagne'] ?? 0));
            $k['briefing'] = trim((string)($_POST['briefing'] ?? $k['briefing']));
            $k['name'] = trim((string)($_POST['name'] ?? '')) ?: $k['name'];
            $ergebnis = (new MarketingAgent(db(), $orgId, (int)$b['id']))->vorlage($k, ($_POST['art'] ?? '') === 'followup');
            break;
        case 'senden':
            $ergebnis = $m->sendenSchritt((int)($_POST['kampagne'] ?? 0));
            break;
        default:
            throw new EingabeFehler('Unbekannte Aktion.');
    }
    echo json_encode(['ok' => true] + $ergebnis, JSON_UNESCAPED_UNICODE);
} catch (EingabeFehler $ex) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'fehler' => $ex->getMessage()], JSON_UNESCAPED_UNICODE);
}
