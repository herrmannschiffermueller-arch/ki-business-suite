<?php
// Dateianhänge einer Rechnung.
// GET ?id=…  lädt einen Anhang herunter.
// POST aktion=hochladen (Datei „datei“) | entfernen (id) | liste, jeweils mit rechnung_id oder formular (neue Rechnung);
// CSRF im Kopf X-CSRF-Token.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$ich = anmeldungPflicht();
$anhaenge = new RechnungAnhaenge(db(), $ich['org_id']);

if (!istPost()) {
    try {
        $a = $anhaenge->lesen((int)($_GET['id'] ?? 0), $ich['benutzer_id']);
    } catch (EingabeFehler $ex) {
        http_response_code(404);
        exit($ex->getMessage());
    }
    // Immer als Download: Hochgeladene Dateien (auch HTML oder SVG) werden nie im Namen der Suite angezeigt
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename=\"anhang\"; filename*=UTF-8''" . rawurlencode($a['name']));
    header('Content-Length: ' . strlen($a['inhalt']));
    exit($a['inhalt']);
}

header('Content-Type: application/json; charset=utf-8');
try {
    if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        throw new EingabeFehler(RechnungAnhaenge::zuGross());
    }
    csrfPruefen();
    $rechnungId = (int)($_POST['rechnung_id'] ?? 0) ?: null;
    $formular = (string)($_POST['formular'] ?? '');
    switch ($_POST['aktion'] ?? '') {
        case 'hochladen':
            $d = $_FILES['datei'] ?? null;
            if (!is_array($d) || !is_string($d['tmp_name'] ?? null) || ($d['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($d['tmp_name'])) {
                throw new EingabeFehler(in_array($d['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? RechnungAnhaenge::zuGross() : 'Die Datei konnte nicht hochgeladen werden.');
            }
            if ((int)filesize($d['tmp_name']) > RechnungAnhaenge::MAX_BYTES) {
                throw new EingabeFehler(RechnungAnhaenge::zuGross());
            }
            $anhaenge->speichern($rechnungId, $formular, $ich['benutzer_id'], (string)file_get_contents($d['tmp_name']), (string)($d['name'] ?? 'datei'));
            break;
        case 'entfernen':
            $anhaenge->loeschen((int)($_POST['id'] ?? 0), $ich['benutzer_id']);
            break;
        case 'liste':
            break;
        default:
            throw new EingabeFehler('Unbekannte Aktion.');
    }
    echo json_encode(['ok' => true, 'anhaenge' => array_map(static fn(array $a): array => ['id' => $a['id'], 'name' => $a['name'], 'groesse' => Archiv::groesseText($a['groesse'])],
        $anhaenge->liste($rechnungId, $formular, $ich['benutzer_id']))], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (EingabeFehler $ex) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'fehler' => $ex->getMessage()], JSON_UNESCAPED_UNICODE);
}
