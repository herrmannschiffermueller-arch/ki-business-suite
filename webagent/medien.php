<?php
// Bilder und Videos im KI-Assistenten (Venice), nur für den erzeugenden Benutzer.
// GET ?id=…[&laden=1]  liefert das Bild oder Video (Teilabruf per Range).
// POST aktion=stand (id) | startbild (Datei „datei“) | startbild-entfernen; CSRF im Kopf X-CSRF-Token.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$fehler = static function (int $status, string $meldung): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['ok' => false, 'fehler' => $meldung], JSON_UNESCAPED_UNICODE));
};

$b = (new Auth(db()))->aktuell();
if ($b === null) {
    $fehler(401, 'Du bist nicht mehr angemeldet. Bitte Seite neu laden.');
}
if (istPost() && !hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    $fehler(400, 'Sitzung abgelaufen – bitte Seite neu laden.');
}
session_write_close();
set_time_limit(400); // das fertige Video wird von Venice geholt
ini_set('memory_limit', '512M');

$orgId = (int)$b['org_id'];
$benutzerId = (int)$b['id'];
$org = (new Agent(db(), $orgId, $benutzerId))->org();
// Ohne Venice-Schlüssel lassen sich vorhandene Dateien weiter ansehen
$ablage = static fn(?VeniceMedien $venice = null): AgentMedien => new AgentMedien(db(), $org, $benutzerId, $venice ?? new VeniceMedien(''));

if (!istPost()) {
    try {
        $d = $ablage()->datei((int)(is_string($_GET['id'] ?? null) ? $_GET['id'] : 0));
    } catch (EingabeFehler $ex) {
        $fehler(404, $ex->getMessage());
    }
    $laenge = strlen($d['inhalt']);
    $bereich = AgentMedien::bereich(isset($_SERVER['HTTP_RANGE']) ? (string)$_SERVER['HTTP_RANGE'] : null, $laenge);
    header('Accept-Ranges: bytes');
    if ($bereich === false) {
        http_response_code(416);
        header("Content-Range: bytes */$laenge");
        exit;
    }
    header('Content-Type: ' . $d['typ']);
    header('Content-Disposition: ' . (isset($_GET['laden']) ? 'attachment' : 'inline') . "; filename=\"{$d['name']}\"");
    if ($bereich !== null) {
        [$von, $bis] = $bereich;
        http_response_code(206);
        header("Content-Range: bytes $von-$bis/$laenge");
        $d['inhalt'] = substr($d['inhalt'], $von, $bis - $von + 1);
    }
    header('Content-Length: ' . strlen($d['inhalt']));
    exit($d['inhalt']);
}

header('Content-Type: application/json; charset=utf-8');
try {
    $aktion = (string)($_POST['aktion'] ?? '');
    if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        throw new EingabeFehler('Das Startbild ist größer als 10 MB.');
    }
    if ($aktion === 'stand') {
        $id = (int)($_POST['id'] ?? 0);
        $info = $ablage()->info($id);
        if ($info !== null && $info['status'] === 'laeuft') {
            $info = $ablage(AgentMedien::veniceZumAbfragen($orgId, db()))->stand($id);
        }
        echo json_encode(['ok' => true, 'medium' => $info ?? ['id' => $id, 'art' => '', 'status' => 'weg', 'meldung' => '']], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!KiAnbieter::videoErlaubt($orgId, db())) {
        throw new EingabeFehler('Das Videomodell ist nicht eingerichtet.');
    }
    if ($aktion === 'startbild') {
        $d = $_FILES['datei'] ?? null;
        if (!is_array($d) || !is_string($d['tmp_name'] ?? null) || ($d['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($d['tmp_name'])) {
            throw new EingabeFehler(in_array($d['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Das Startbild ist zu groß.' : 'Das Startbild konnte nicht hochgeladen werden.');
        }
        if ((int)filesize($d['tmp_name']) > 10 * 1024 * 1024) {
            throw new EingabeFehler('Das Startbild ist größer als 10 MB.');
        }
        $ablage()->startbildSpeichern((string)file_get_contents($d['tmp_name']), (string)($d['name'] ?? 'Startbild'));
    } elseif ($aktion === 'startbild-entfernen') {
        $ablage()->startbildEntfernen();
    } else {
        throw new EingabeFehler('Unbekannte Aktion.');
    }
    echo json_encode(['ok' => true, 'startbild' => $ablage()->startbild()], JSON_UNESCAPED_UNICODE);
} catch (EingabeFehler $ex) {
    $fehler(422, $ex->getMessage());
}
