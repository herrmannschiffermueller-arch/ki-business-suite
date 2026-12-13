<?php
// Anhänge im KI-Assistenten, nur für den Besitzer der Postfächer.
// GET ?postfach=…&id=…&nr=…  lädt den Anhang einer Mail herunter.
// POST aktion=hochladen (Datei „datei“) | entfernen (id) | liste  verwaltet die vorgemerkten Dateien; CSRF im Kopf X-CSRF-Token.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Cache-Control: no-store');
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
set_time_limit(300);
ini_set('memory_limit', '512M'); // ganze Mails samt Anhängen werden im Speicher zerlegt

$orgId = (int)$b['org_id'];
$benutzerId = (int)$b['id'];
$org = (new Agent(db(), $orgId, $benutzerId))->org();
try {
    if (!istPost()) {
        $text = static fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
        $a = AgentAnhaenge::ausMail($org, $benutzerId, db(), $text('postfach'), (int)$text('id'), (int)$text('nr'));
        // Immer als Download: Inhalte von Dritten werden nie im Namen der Suite angezeigt
        header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename=\"anhang\"; filename*=UTF-8''" . rawurlencode($a['name']));
        header('Content-Length: ' . strlen($a['inhalt']));
        exit($a['inhalt']);
    }
    $aktion = (string)($_POST['aktion'] ?? '');
    if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        throw new EingabeFehler('Die Datei ist zu groß (höchstens ' . (AgentUpload::MAX_BYTES / 1048576) . ' MB).');
    }
    if ($aktion === 'hochladen') {
        $d = $_FILES['datei'] ?? null;
        if (!is_array($d) || !is_string($d['tmp_name'] ?? null) || ($d['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($d['tmp_name'])) {
            throw new EingabeFehler(in_array($d['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Die Datei ist zu groß.' : 'Die Datei konnte nicht hochgeladen werden.');
        }
        if ((int)filesize($d['tmp_name']) > AgentUpload::MAX_BYTES) {
            throw new EingabeFehler('Die Datei ist zu groß (höchstens ' . (AgentUpload::MAX_BYTES / 1048576) . ' MB).');
        }
        AgentUpload::speichern(db(), $org, $benutzerId, (string)file_get_contents($d['tmp_name']), (string)($d['name'] ?? 'datei'));
    } elseif ($aktion === 'entfernen') {
        AgentUpload::loeschen(db(), $orgId, $benutzerId, (int)($_POST['id'] ?? 0));
    } elseif ($aktion !== 'liste') {
        throw new EingabeFehler('Unbekannte Aktion.');
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'uploads' => array_map(static fn(array $u): array => ['id' => $u['id'], 'name' => $u['name'], 'groesse' => Archiv::groesseText($u['groesse'])],
        AgentUpload::liste(db(), $orgId, $benutzerId))], JSON_UNESCAPED_UNICODE);
} catch (EingabeFehler $ex) {
    $fehler(422, $ex->getMessage());
}
