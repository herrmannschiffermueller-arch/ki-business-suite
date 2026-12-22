<?php
declare(strict_types=1);
// Rechnung hochladen: 1. Datei wählen (E-Rechnung, PDF oder Bild), 2. fragen, ob der KI-Assistent sie gleich auslesen und eintragen soll
// (Ja startet den festen Workflow „Rechnung hochladen“, Nein führt zum Erfassungsformular mit der Datei). E-Rechnungen
// gehen ohne Frage direkt ins ausgefüllte Formular.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$dateien = new EingangsrechnungDateien(db(), $orgId);
$kiDa = EinkaufAgent::verfuegbar($ich['org']);
$id = (int)($_GET['datei'] ?? 0);
$datei = $id > 0 ? $dateien->info($id) : null;
if ($id > 0 && ($datei === null || $datei['rechnung_id'] !== null)) {
    flash('Diese Rechnungsdatei gibt es nicht mehr oder sie gehört schon zu einer Rechnung.', 'fehler');
    umleiten('eingangsrechnungen/hochladen.php');
}
// Eine E-Rechnung braucht keine KI: Ihre Angaben liest das Erfassungsformular direkt aus der Datei
$eRechnung = false;
if ($datei !== null) {
    try {
        $eRechnung = ERechnungUebernahme::erkennen($dateien->lesen($id)['inhalt']) !== null;
    } catch (EingabeFehler) {
        // Datei nicht lesbar: Das meldet der gewählte Weg
    }
}
if ($eRechnung && !istPost()) {
    umleiten('eingangsrechnungen/bearbeiten.php', ['datei' => $id]);
}

$fehler = '';
if (istPost()) {
    try {
        if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new EingabeFehler(EingangsrechnungDateien::zuGross());
        }
        csrfPruefen();
        switch ($_POST['aktion'] ?? '') {
            case 'hochladen':
                [$inhalt, $name] = EingangsrechnungDateien::uploadLesen($_FILES['datei'] ?? null);
                $neu = $dateien->speichern($ich['benutzer_id'], $inhalt, $name);
                if (ERechnungUebernahme::erkennen($inhalt) !== null) {
                    umleiten('eingangsrechnungen/bearbeiten.php', ['datei' => $neu]);
                }
                if ($kiDa) {
                    umleiten('eingangsrechnungen/hochladen.php', ['datei' => $neu]);
                }
                flash('Datei gespeichert. Der KI-Assistent ist nicht eingeschaltet – bitte die Angaben von Hand eintragen.');
                umleiten('eingangsrechnungen/bearbeiten.php', ['datei' => $neu]);
            case 'auslesen':
                if ($eRechnung) {
                    umleiten('eingangsrechnungen/bearbeiten.php', ['datei' => $id]);
                }
                if ($datei === null || !$kiDa) {
                    throw new EingabeFehler('Bitte die Datei zuerst hochladen.');
                }
                $lauf = (new WorkflowRechnungHochladen(db(), $orgId))->ausloesen($id, $ich['benutzer_id']);
                umleiten('workflows/rechnung-hochladen.php', ['id' => $lauf]);
            case 'verwerfen':
                if ($datei !== null) {
                    $dateien->loeschen($id);
                    flash('Die hochgeladene Datei wurde gelöscht.');
                }
                umleiten('eingangsrechnungen/index.php');
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Rechnung hochladen';
$app = 'eingangsrechnungen';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('eingangsrechnungen/index.php')) . '">Zur Liste</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-2xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>

<?php if ($datei === null): ?>
  <form method="post" enctype="multipart/form-data" class="karte max-w-2xl">
    <?= csrfFeld() ?><input type="hidden" name="aktion" value="hochladen">
    <div class="karte-inhalt">
      <label class="label" for="f-datei">Rechnungsdatei</label>
      <input class="input" id="f-datei" type="file" name="datei" accept="application/pdf,image/jpeg,image/png,image/webp,application/xml,text/xml,.pdf,.jpg,.jpeg,.png,.webp,.xml" required aria-describedby="datei-hilfe">
      <p class="hilfe mt-1" id="datei-hilfe">E-Rechnung (XML oder ZUGFeRD-PDF), PDF oder Foto bzw. Scan (JPG, PNG, WebP), höchstens <?= (int)(EingangsrechnungDateien::MAX_BYTES / 1048576) ?> MB. Die Datei wird verschlüsselt gespeichert<?= appAn('archiv') ? ' und beim Eintragen im Archiv abgelegt' : '' ?>. Bei einer E-Rechnung füllt sich das Formular ohne KI aus der Datei.</p>
    </div>
    <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
      <a class="btn btn-rand" href="<?= e(url('eingangsrechnungen/index.php')) ?>">Abbrechen</a>
      <button class="btn btn-primaer">Hochladen</button>
    </div>
  </form>
<?php else: ?>
  <section class="karte max-w-2xl">
    <div class="karte-inhalt">
      <p class="hinweis mb-4" role="status">„<?= e($datei['name']) ?>“ ist hochgeladen (<?= e(Archiv::groesseText($datei['groesse'])) ?>).</p>
      <h2 class="text-base font-semibold text-tinte">Soll der KI-Assistent die Rechnung gleich auslesen und eintragen?</h2>
      <p class="mt-2 text-sm text-leise">Bei „Ja“ liest die KI Rechnungsnummer, Datum, Beträge, Skonto und den Lieferanten aus der Datei. Dazu geht die Datei an das KI-Modell eurer Organisation. Du siehst das Ergebnis zuerst im Workflow „<?= e(WorkflowRechnungHochladen::NAME) ?>“ und prüfst es; eingetragen wird erst, wenn du dort „Workflow ausführen“ klickst. Bei „Nein“ trägst du die Angaben selbst ein, die Datei bleibt an der Rechnung<?= appAn('archiv') ? ' und wird beim Eintragen im Archiv abgelegt' : '' ?>.</p>
    </div>
    <form method="post" class="flex flex-wrap justify-end gap-3 border-t border-linie px-5 py-4">
      <?= csrfFeld() ?>
      <button class="btn btn-geist mr-auto" name="aktion" value="verwerfen" data-bestaetigen="Die hochgeladene Datei löschen?">Datei verwerfen</button>
      <a class="btn btn-rand" href="<?= e(url('eingangsrechnungen/bearbeiten.php', ['datei' => $id])) ?>">Nein, selbst eintragen</a>
      <button class="btn btn-primaer" name="aktion" value="auslesen">Ja, auslesen und eintragen</button>
    </form>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
