<?php
declare(strict_types=1);
// Knopf „Als Eingangsrechnung übernehmen“ am Mailanhang: legt den Anhang als Rechnungsdatei ab und führt auf denselben Weg
// wie „Rechnung hochladen“. Das Postfach wird wie in der Mailansicht geprüft (_kommunikation.php).
require __DIR__ . '/../kommunikation/_kommunikation.php';

if (!istPost()) {
    umleiten('kommunikation/index.php');
}
csrfPruefen();
// Die App-Sperre in bootstrap.php greift schon über den Ordner; hier noch einmal ausdrücklich
if (!appAn('eingangsrechnungen')) {
    flash('Die App „Eingangsrechnungen“ ist für dich nicht freigeschaltet.', 'fehler');
    umleiten('index.php');
}
if ($konto === null) {
    umleiten('kommunikation/index.php');
}
$uid = (int)($_POST['uid'] ?? 0);
$zurMail = ['konto' => $kontoWahl, 'ordner' => $ordner, 'uid' => $uid];
try {
    $mail = Kommunikation::lesen($konto, $ordner, $uid);
} catch (RuntimeException | EingabeFehler $ex) {
    flash(postfachMeldung($ex), 'fehler');
    umleiten('kommunikation/index.php', ['konto' => $kontoWahl, 'ordner' => $ordner]);
}
$orgId = $ich['org_id'];
try {
    $anhang = $mail['anhaenge'][(int)($_POST['nr'] ?? -1)] ?? throw new EingabeFehler('Diesen Anhang gibt es nicht.');
    // Ein abgeschnittener Anhang darf nicht als Beleg gespeichert werden
    if ($mail['unvollstaendig']) {
        throw new EingabeFehler('Diese E-Mail wurde nur teilweise geladen. Bitte speichere die Rechnung mit deinem Mailprogramm und lade sie unter „Eingangsrechnungen“ hoch.');
    }
    $id = (new ERechnungUebernahme(db(), $orgId))->anhangAblegen($anhang, $ich['benutzer_id']);
    if (ERechnungUebernahme::erkennen($anhang['inhalt']) !== null) {
        umleiten('eingangsrechnungen/bearbeiten.php', ['datei' => $id]);
    }
    if (EinkaufAgent::verfuegbar($ich['org'])) {
        umleiten('eingangsrechnungen/hochladen.php', ['datei' => $id]);
    }
    flash('Datei gespeichert. Der KI-Assistent ist nicht eingeschaltet – bitte die Angaben von Hand eintragen.');
    umleiten('eingangsrechnungen/bearbeiten.php', ['datei' => $id]);
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
} catch (Throwable $ex) {
    error_log('[KBS] Mailanhang als Eingangsrechnung: ' . $ex);
    flash('Der Anhang konnte nicht übernommen werden. Bitte versuche es noch einmal.', 'fehler');
}
umleiten('kommunikation/ansehen.php', $zurMail);
