<?php
// Übersicht „Meine Woche“: Kalender speichern oder trennen (Formular in kalender/woche.php).
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
if (istPost()) {
    csrfPruefen();
    $kalender = new Kalender(db(), $ich['org'], (int)$ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin', appAn('projekte'));
    if (($_POST['aktion'] ?? '') === 'trennen') {
        $kalender->trennen();
        flash('Kalender getrennt.');
    } else {
        try {
            $kalender->speichern($_POST);
            flash('Kalender gespeichert.');
        } catch (EingabeFehler $ex) {
            flash($ex->getMessage(), 'fehler');
        }
    }
}
umleiten('index.php');
