<?php
declare(strict_types=1);
// Selbst-Export (AGB § 12 Abs. 2): Ein Administrator lädt mit seinem Passwort alle Daten der eigenen Organisation als
// ZIP herunter (OrgExport). Die Organisation kommt aus der Anmeldung, nie aus dem Formular.
require __DIR__ . '/_einstellungen.php';
adminPflicht();
$fehler = '';

if (istPost()) {
    csrfPruefen();
    try {
        @set_time_limit(300);
        ignore_user_abort(true); // bricht der Browser ab, läuft das Aufräumen trotzdem
        $export = OrgExport::fuerAdministrator(db(), (int)$ich['org']['id'], (int)$ich['benutzer']['id'], (string)($_POST['passwort'] ?? ''));
        try {
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $export['name'] . '"');
            header('Content-Length: ' . filesize($export['pfad']));
            header('Cache-Control: no-store');
            readfile($export['pfad']);
        } finally {
            @unlink($export['pfad']);
        }
        exit;
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Datenexport';
$unter = 'daten';
$zusatzSkripte = ['js/passwort-auge.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="max-w-4xl">
  <section class="karte" aria-labelledby="export-titel">
    <div class="karte-kopf"><h2 class="karte-titel" id="export-titel">Alle Daten herunterladen (ZIP)</h2></div>
    <div class="karte-inhalt space-y-4 text-sm text-text">
      <p>Die ZIP-Datei enthält alle Daten eurer Organisation: jede Tabelle als SQL und CSV (für Excel), die gestellten Rechnungen als PDF
        und alle hochgeladenen Dateien. Passwörter und interne Schlüssel sind nicht enthalten.
        Vom KI-Assistenten ist nur dein eigener Verlauf dabei, nicht die der anderen Benutzer.
        Der Export nach einer Kündigung enthält keine Verläufe – sichert euren vorher hier.</p>
      <p>Die Daten liegen darin <strong class="font-semibold text-tinte">unverschlüsselt</strong>, auch Personal- und Finanzdaten. Bewahrt die Datei sicher auf.</p>
      <form method="post" class="grid max-w-md gap-4 border-t border-linie pt-4">
        <?= csrfFeld() ?>
        <div><label class="label" for="passwort">Dein Passwort</label><?= passwortFeld('passwort', 'passwort', 'current-password', 'required') ?></div>
        <div><button type="submit" class="btn btn-primaer">Herunterladen</button></div>
        <p class="text-xs text-leise">Bei vielen Daten dauert das Erstellen einen Moment.</p>
      </form>
    </div>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
