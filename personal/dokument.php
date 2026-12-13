<?php
declare(strict_types=1);
// App „Personal“: Personaldokument herunterladen (Administratoren; der Mitarbeiter selbst nur freigegebene eigene),
// hochladen und löschen (Administratoren).
require __DIR__ . '/_personal.php';
if (istPost()) {
    adminPflicht();
    csrfPruefen();
    $mid = (int)($_POST['mitarbeiter_id'] ?? 0);
    try {
        if (isset($_POST['loeschen'])) {
            $dok = PersonalDokument::dokument(db(), $ich['org_id'], (int)$_POST['loeschen']) ?? throw new EingabeFehler('Dokument nicht gefunden.');
            $mid = (int)$dok['mitarbeiter_id'];
            PersonalDokument::loeschen(db(), $ich['org_id'], (int)$dok['id']);
            flash('Dokument gelöscht.');
        } else {
            PersonalDokument::hochladen(db(), $ich['org_id'], $mid, $_FILES['datei'] ?? null, $_POST, $ich['benutzer_id']);
            flash('Dokument hochgeladen.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('personal/mitarbeiter.php', ['id' => $mid], 'dokumente');
}
$dok = PersonalDokument::dokument(db(), $ich['org_id'], (int)($_GET['id'] ?? 0));
$erlaubt = $dok !== null && ($istAdmin || ($ichMa !== null && (int)$dok['mitarbeiter_id'] === (int)$ichMa['id'] && (int)$dok['sichtbar'] === 1));
$inhalt = $erlaubt ? PersonalDokument::laden(db(), $ich['org_id'], (int)$dok['id']) : null;
if ($inhalt === null) {
    http_response_code(404);
    exit('Dokument nicht gefunden.');
}
[$daten, $typ, $name] = $inhalt;
header('Content-Type: ' . $typ);
header('Content-Length: ' . strlen($daten));
header('Cache-Control: private, no-store');
header("Content-Disposition: attachment; filename=\"" . str_replace('"', '', preg_replace('/[^\x20-\x7E]/', '_', $name)) . "\"; filename*=UTF-8''" . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
echo $daten;
