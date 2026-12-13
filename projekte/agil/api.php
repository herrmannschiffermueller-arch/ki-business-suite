<?php
// JSON-Schnittstelle der agilen Projekte (Scrum, Nexus, Kanban) der eigenen Organisation.
// GET  ?liste[&archiv=1]                          Projektübersicht
// GET  ?id=N                                      ein Projekt mit Daten und Version
// POST {aktion:"anlegen", daten}                  neues Projekt
// POST {aktion:"speichern", id, version, daten}   409 mit aktuellem Stand bei Versionskonflikt
// POST {aktion:"archivieren", id, archiviert}
// POST {aktion:"loeschen", id}
// CSRF-Token im Kopf X-CSRF-Token.
declare(strict_types=1);
require __DIR__ . '/../../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function agilAntwort(int $status, array $daten): never
{
    http_response_code($status);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$b = (new Auth(db()))->aktuell();
if ($b === null) {
    agilAntwort(401, ['fehler' => 'Du bist nicht mehr angemeldet. Bitte melde dich neu an; die letzte Änderung ist danach erneut zu machen.']);
}
$post = istPost();
if ($post && !hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    agilAntwort(400, ['fehler' => 'Sitzung abgelaufen – bitte Seite neu laden.']);
}
session_write_close();

$agil = new AgilProjekte(db(), (int)$b['org_id']);
$benutzerId = (int)$b['id'];
$nichtDa = ['fehler' => 'Das Projekt gibt es nicht (mehr).'];

try {
    if (!$post) {
        if (isset($_GET['id'])) {
            $p = $agil->laden((int)$_GET['id']);
            $p === null ? agilAntwort(404, $nichtDa) : agilAntwort(200, ['projekt' => $p]);
        }
        agilAntwort(200, ['projekte' => $agil->liste(!empty($_GET['archiv']))]);
    }

    $roh = (string)file_get_contents('php://input', false, null, 0, AgilProjekte::MAX_BYTES + 4097);
    if (strlen($roh) > AgilProjekte::MAX_BYTES + 4096) {
        agilAntwort(413, ['fehler' => 'Das Projekt ist zu groß (höchstens 2 MB).']);
    }
    $e = json_decode($roh, true);
    if (!is_array($e)) {
        agilAntwort(400, ['fehler' => 'Ungültige Anfrage.']);
    }
    $id = (int)($e['id'] ?? 0);
    switch ((string)($e['aktion'] ?? '')) {
        case 'anlegen':
            agilAntwort(201, ['projekt' => $agil->anlegen($e['daten'] ?? null, $benutzerId)]);
        case 'speichern':
            agilAntwort(200, ['projekt' => $agil->speichern($id, (int)($e['version'] ?? 0), $e['daten'] ?? null, $benutzerId)]);
        case 'archivieren':
            $agil->archivieren($id, !empty($e['archiviert']));
            agilAntwort(200, ['ok' => true]);
        case 'loeschen':
            $agil->loeschen($id);
            agilAntwort(200, ['ok' => true]);
        default:
            agilAntwort(400, ['fehler' => 'Unbekannte Aktion.']);
    }
} catch (AgilKonflikt $k) {
    agilAntwort(409, ['fehler' => 'Das Projekt wurde zwischenzeitlich von ' . ($k->aktuell['geaendert_von'] ?: 'jemand anderem') . ' geändert. Der aktuelle Stand ist geladen.', 'projekt' => $k->aktuell]);
} catch (EingabeFehler $u) {
    agilAntwort(422, ['fehler' => $u->getMessage()]);
} catch (Throwable $t) {
    error_log('[KBS] agil/api: ' . $t);
    agilAntwort(500, ['fehler' => 'Speichern fehlgeschlagen. Bitte später erneut versuchen.']);
}
