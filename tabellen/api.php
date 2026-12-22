<?php
// Tabellenkalkulation: JSON-Schnittstelle für assets/js/tabellen/ansicht.js. Nur POST, CSRF-Token im Kopf X-CSRF-Token.
// aktion=speichern (id, version, inhalt und/oder name) → neue Version; 409 bei Versionskonflikt
// aktion=anlegen (name, inhalt) → Nummer der neuen Tabelle (CSV-Import)
// aktion=archivieren (id, csv) → legt den Stand als CSV-Datei ins Archiv (Nummer des Eintrags)
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$ich = anmeldungPflicht();
if (!istPost()) {
    http_response_code(405);
    exit;
}
$tabellen = new Tabellen(db(), $ich['org_id'], $ich['benutzer_id']);
$antwort = static fn(array $d) => print json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

try {
    if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        throw new EingabeFehler('Die Tabelle ist zu groß, um sie zu speichern.');
    }
    csrfPruefen();
    switch ($_POST['aktion'] ?? '') {
        case 'speichern':
            $inhalt = isset($_POST['inhalt']) && is_string($_POST['inhalt']) ? $_POST['inhalt'] : null;
            $name = isset($_POST['name']) && is_string($_POST['name']) ? $_POST['name'] : null;
            $antwort(['ok' => true, 'version' => $tabellen->speichern((int)($_POST['id'] ?? 0), $inhalt, $name, (int)($_POST['version'] ?? 0))]);
            break;
        case 'anlegen':
            $inhalt = isset($_POST['inhalt']) && is_string($_POST['inhalt']) ? $_POST['inhalt'] : null;
            $antwort(['ok' => true, 'id' => $tabellen->anlegen((string)($_POST['name'] ?? ''), $inhalt)]);
            break;
        case 'archivieren':
            $nr = $tabellen->archivieren((int)($_POST['id'] ?? 0), isset($_POST['csv']) && is_string($_POST['csv']) ? $_POST['csv'] : '');
            $antwort(['ok' => true, 'archiv' => $nr]);
            break;
        default:
            throw new EingabeFehler('Unbekannte Aktion.');
    }
} catch (TabellenKonflikt $ex) {
    http_response_code(409);
    $antwort(['ok' => false, 'fehler' => $ex->getMessage()]);
} catch (EingabeFehler $ex) {
    http_response_code(422);
    $antwort(['ok' => false, 'fehler' => $ex->getMessage()]);
}
