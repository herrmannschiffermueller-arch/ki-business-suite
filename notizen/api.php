<?php
// Notizblock: JSON-Schnittstelle für assets/js/notizen.js. Nur POST, CSRF-Token im Kopf X-CSRF-Token.
// aktion=speichern (id, version, titel, text, schlagwoerter, erinnerung_am, ki_verborgen) → 409 bei Versionskonflikt
// aktion=hochladen (id, Datei „datei“) | entfernen (id, anhang) → Liste der Anhänge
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
$notizen = new Notizen(db(), $ich['org_id'], $ich['benutzer_id']);
$antwort = static fn(array $d) => print json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

try {
    if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        throw new EingabeFehler(Notizen::zuGross());
    }
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    switch ($_POST['aktion'] ?? '') {
        case 'speichern':
            $felder = array_filter(array_intersect_key($_POST, array_flip(['titel', 'text', 'schlagwoerter', 'erinnerung_am', 'ki_verborgen'])), 'is_string');
            $antwort(['ok' => true, 'version' => $notizen->speichern($id, $felder, (int)($_POST['version'] ?? 0))]);
            break;
        case 'hochladen':
        case 'entfernen':
            if ($_POST['aktion'] === 'entfernen') {
                $notizen->anhangEntfernen((int)($_POST['anhang'] ?? 0));
            } else {
                $d = $_FILES['datei'] ?? null;
                if (!is_array($d) || !is_string($d['tmp_name'] ?? null) || ($d['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($d['tmp_name'])) {
                    throw new EingabeFehler(in_array($d['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                        ? Notizen::zuGross() : 'Die Datei konnte nicht hochgeladen werden.');
                }
                if ((int)filesize($d['tmp_name']) > Notizen::MAX_BYTES) {
                    throw new EingabeFehler(Notizen::zuGross());
                }
                $notizen->anhaengen($id, (string)file_get_contents($d['tmp_name']), (string)($d['name'] ?? 'datei'));
            }
            $antwort(['ok' => true, 'anhaenge' => array_map(static fn(array $a): array => ['id' => $a['id'], 'name' => $a['name'], 'groesse' => Archiv::groesseText($a['groesse']),
                'url' => url('notizen/datei.php', ['anhang' => $a['id']])], $notizen->laden($id)['anhaenge'])]);
            break;
        default:
            throw new EingabeFehler('Unbekannte Aktion.');
    }
} catch (NotizKonflikt $ex) {
    http_response_code(409);
    $antwort(['ok' => false, 'fehler' => $ex->getMessage()]);
} catch (EingabeFehler $ex) {
    http_response_code(422);
    $antwort(['ok' => false, 'fehler' => $ex->getMessage()]);
}
