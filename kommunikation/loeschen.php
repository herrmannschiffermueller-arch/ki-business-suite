<?php
declare(strict_types=1);
// Verschiebt eine E-Mail in den Papierkorb. Nur POST mit CSRF-Prüfung.
require __DIR__ . '/../includes/bootstrap.php';
anmeldungPflicht();
if (!istPost()) {
    umleiten('kommunikation/index.php');
}
csrfPruefen();
require __DIR__ . '/_kommunikation.php';

$zurueck = ['konto' => $kontoWahl, 'ordner' => $ordner];
if (($suche = trim((string)($_POST['suche'] ?? ''))) !== '') {
    $zurueck['suche'] = $suche;
}
if (($seite = (int)($_POST['seite'] ?? 1)) > 1) {
    $zurueck['seite'] = $seite;
}
if ($konto !== null) {
    try {
        Kommunikation::loeschen($konto, $ordner, (int)($_POST['uid'] ?? 0));
        flash('Die E-Mail wurde in den Papierkorb verschoben.');
    } catch (RuntimeException | EingabeFehler $ex) {
        flash(postfachMeldung($ex), 'fehler');
    }
}
umleiten('kommunikation/index.php', $zurueck);
