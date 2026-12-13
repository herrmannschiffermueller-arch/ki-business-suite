<?php
// Notizblock: Downloads der eigenen Notizen. ?anhang=ID | ?pdf=ID | ?zip=1. Immer als Download, nie im Namen der Suite angezeigt.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$ich = anmeldungPflicht();
$notizen = new Notizen(db(), $ich['org_id'], $ich['benutzer_id']);

$senden = static function (string $typ, string $name, string $inhalt): never {
    header('Content-Type: ' . $typ);
    header("Content-Disposition: attachment; filename=\"download\"; filename*=UTF-8''" . rawurlencode($name));
    header('Content-Length: ' . strlen($inhalt));
    exit($inhalt);
};

try {
    if (isset($_GET['anhang'])) {
        $a = $notizen->anhang((int)$_GET['anhang']);
        $senden('application/octet-stream', $a['name'], $a['inhalt']);
    }
    if (isset($_GET['pdf'])) {
        $id = (int)$_GET['pdf'];
        $titel = $notizen->laden($id)['titel'];
        $senden('application/pdf', Archiv::sichererDateiname($titel !== '' ? $titel : 'Notiz') . '.pdf', $notizen->pdf($id));
    }
    if (isset($_GET['zip'])) {
        // Von der Platte senden: mit vielen Anhängen passt das ZIP nicht in den Arbeitsspeicher
        @set_time_limit(300);
        ignore_user_abort(true); // bricht der Browser ab, läuft das Aufräumen trotzdem
        $pfad = OrgExport::tempDatei();
        try {
            $notizen->zip($pfad);
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="notizen-' . date('Y-m-d') . '.zip"');
            header('Content-Length: ' . filesize($pfad));
            readfile($pfad);
        } finally {
            @unlink($pfad);
        }
        exit;
    }
    http_response_code(404);
} catch (EingabeFehler $ex) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit($ex->getMessage());
}
