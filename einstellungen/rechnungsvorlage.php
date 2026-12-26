<?php
declare(strict_types=1);
require __DIR__ . '/_einstellungen.php';
adminPflicht();
if (!appAn('rechnungen')) {
    http_response_code(403);
    exit('Die App „Rechnungen“ ist für eure Organisation nicht freigeschaltet.');
}
$vorlagen = new RechnungVorlage(db(), $ich['org_id']);
$papier = new RechnungBriefpapier(db(), $ich['org_id']);
$schalter = ['kopfband', 'absenderzeile', 'fusszeile', 'spalte_pos', 'spalte_einheit', 'fusszeile_bestaetigt'];
$blaetter = ['briefpapier_seite1' => ['Erste Seite', 'datei_seite1'], 'briefpapier_folge' => ['Folgeseiten', 'datei_folge']];
$w = $vorlagen->laden();
$fehler = '';

if (istPost() && $_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    // Größer als post_max_size: PHP verwirft alles, auch das CSRF-Token
    $fehler = 'Die Dateien sind zusammen zu groß für den Server. Bitte lade sie einzeln hoch und speichere dazwischen.';
} elseif (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    if ($aktion === 'zuruecksetzen') {
        $vorlagen->zuruecksetzen();
        flash('Die Rechnungsvorlage ist auf den Standard zurückgesetzt.');
        umleiten('einstellungen/rechnungsvorlage.php');
    }
    // Die Eingaben so übernehmen, wie das Formular sie sendet (jeder Schlüssel kommt mit), damit sie bei Fehlern stehen bleiben
    foreach (RechnungVorlage::standard() as $schluessel => $vorgabe) {
        $roh = is_string($_POST[$schluessel] ?? null) ? $_POST[$schluessel] : '';
        $w[$schluessel] = match (true) {
            in_array($schluessel, $schalter, true) => $roh === '1',
            isset($blaetter[$schluessel]) => ctype_digit($roh) ? (int)$roh : null,
            default => $roh,
        };
    }
    try {
        // Zuerst ablegen: die neue Datei bleibt gewählt, auch wenn danach eine andere Angabe nicht stimmt
        foreach ($blaetter as $schluessel => [, $feld]) {
            $datei = $_FILES[$feld] ?? null;
            // Dieselbe Datei nicht zweimal ablegen (nach einer Vorschau steht sie noch im Dateifeld)
            $vorhanden = ($datei['error'] ?? null) === UPLOAD_ERR_OK && is_uploaded_file($datei['tmp_name'])
                ? $papier->vorhandene($datei['tmp_name']) : null;
            $neu = $vorhanden ?? $papier->speichern($datei);
            if ($neu !== null) {
                $w[$schluessel] = $neu;
            }
        }
        if ($aktion === 'vorschau') {
            $pdf = (new Rechnungen(db(), $ich['org_id']))->musterPdf($vorlagen->pruefen($w));
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="Vorschau-Rechnung.pdf"');
            header('Content-Length: ' . strlen($pdf));
            header('Cache-Control: private, no-store');
            echo $pdf;
            exit;
        }
        $vorlagen->speichern($w);
        flash('Die Rechnungsvorlage ist gespeichert.');
        umleiten('einstellungen/rechnungsvorlage.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$unbekannt = RechnungVorlage::unbekannte($w['betreff'] . "\n" . $w['einleitung'] . "\n" . $w['schluss']);

$titel = 'Rechnungsvorlage';
$unter = 'rechnungsvorlage';
$zusatzSkripte = ['js/spracheingabe.js', 'js/briefpapier.js']; // Mikrofon-Knöpfe an den Feldern mit data-sprache
require __DIR__ . '/../includes/kopf.php';

// Ein Schalter sendet immer einen Wert: erst „0“, das angehakte Kästchen überschreibt ihn mit „1“
$haken = function (string $name, string $label) use ($w): string {
    return '<label class="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm sm:min-h-9"><input type="hidden" name="' . $name . '" value="0">'
        . '<input type="checkbox" name="' . $name . '" value="1" class="size-4 shrink-0 accent-akzent"' . ($w[$name] ? ' checked' : '') . '><span>' . e($label) . '</span></label>';
};
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<p class="mb-5 text-pretty text-justify hyphens-auto text-leise min-[1640px]:[text-align-last:justify]">So sehen eure Rechnungen aus. Änderungen gelten für Entwürfe und neue Rechnungen; gestellte Rechnungen behalten ihre Vorlage. Pflichtangaben werden immer gedruckt.</p>
<form method="post" enctype="multipart/form-data" class="max-w-4xl space-y-6">
  <?= csrfFeld() ?>
  <input type="hidden" name="MAX_FILE_SIZE" value="<?= RechnungBriefpapier::MAX_BYTES ?>">
  <?php // Die Eingabetaste speichert, statt den ersten sichtbaren Knopf (Vorschau) auszulösen ?>
  <button type="submit" name="aktion" value="speichern" class="sr-only" tabindex="-1" aria-hidden="true">Speichern</button>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Texte</h2></div>
    <div class="karte-inhalt space-y-4">
      <?php // Höchstlängen wie in RechnungVorlage::TEXTE ?>
      <div><label class="label" for="f-betreff">Betreff</label><input class="input" id="f-betreff" name="betreff" data-sprache="text" maxlength="190" value="<?= e($w['betreff']) ?>" placeholder="Rechnung"></div>
      <div><label class="label" for="f-einleitung">Einleitung</label><textarea class="textarea" id="f-einleitung" name="einleitung" data-sprache="brieftext" maxlength="2000" rows="3" placeholder="vielen Dank für Ihren Auftrag. Wir berechnen Ihnen folgende Leistungen:"><?= e($w['einleitung']) ?></textarea></div>
      <div><label class="label" for="f-schluss">Schlusstext</label><textarea class="textarea" id="f-schluss" name="schluss" data-sprache="brieftext" maxlength="2000" rows="3" placeholder="Bitte überweisen Sie den Rechnungsbetrag bis zum …"><?= e($w['schluss']) ?></textarea></div>
      <p class="hilfe" data-sprache-hinweis hidden>Beim Diktieren von Einleitung und Schlusstext gehen auch „neue Zeile“ und „neuer Absatz“.</p>
      <?php if ($unbekannt !== []): ?><div class="hinweis hinweis-info" role="status">Unbekannte Platzhalter: <strong><?= e(implode(', ', $unbekannt)) ?></strong>. Sie stehen unverändert auf der Rechnung.</div><?php endif; ?>
      <p class="text-pretty text-justify hyphens-auto text-sm text-leise min-[1640px]:[text-align-last:justify]">Leer bedeutet Standardtext. Ein Text in der einzelnen Rechnung geht vor; Gutschriften behalten ihre eigenen Texte. Platzhalter:
        <?php foreach (RechnungVorlage::PLATZHALTER as $platzhalter): ?><code class="mr-1.5 whitespace-nowrap font-mono text-tinte"><?= e($platzhalter) ?></code><?php endforeach; ?></p>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Aufbau</h2></div>
    <div class="karte-inhalt grid gap-x-8 gap-y-5 sm:grid-cols-2">
      <fieldset>
        <legend class="label">Seite</legend>
        <?= $haken('kopfband', 'Kopfband mit Firmenname') ?>
        <?= $haken('absenderzeile', 'Absenderzeile über der Anschrift') ?>
        <?= $haken('fusszeile', 'Fußzeile mit Firmenangaben und Bankverbindung') ?>
        <div class="ml-6.5 border-t border-linie pt-1">
          <?= $haken('fusszeile_bestaetigt', 'Firmenangaben und Bankverbindung stehen auf dem Briefpapier') ?>
          <p class="hilfe">Nur mit Briefpapier und dieser Bestätigung lässt sich die Fußzeile ausschalten.</p>
        </div>
      </fieldset>
      <div class="space-y-4">
        <fieldset>
          <legend class="label">Spalten</legend>
          <?= $haken('spalte_pos', 'Positionsnummer (Pos.)') ?>
          <?= $haken('spalte_einheit', 'Einheit bei der Menge') ?>
        </fieldset>
        <div><label class="label" for="f-logo">Logo</label><select class="select" id="f-logo" name="logo"><?= optionen(['rechts' => 'rechts', 'links' => 'links', 'aus' => 'nicht drucken'], $w['logo']) ?></select></div>
        <div><label class="label" for="f-schrift">Schriftgröße</label><select class="select" id="f-schrift" name="schrift"><?= optionen(['klein' => 'klein', 'normal' => 'normal', 'gross' => 'groß'], $w['schrift']) ?></select></div>
      </div>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Briefpapier</h2></div>
    <div class="karte-inhalt space-y-5">
      <p class="text-pretty text-justify hyphens-auto text-sm text-leise">JPG, PDF oder Word (DOCX) im Format A4 hoch. Aus PDF und Word wird die erste Seite in deinem Browser in ein Bild umgewandelt. JPG in RGB, mindestens <?= RechnungBriefpapier::MIN_BREITE ?> × <?= RechnungBriefpapier::MIN_HOEHE ?> Pixel, höchstens 3 MB; höchstens <?= RechnungBriefpapier::MAX_JE_TAG ?> neue Dateien innerhalb von 24 Stunden. Große Bilder machen jedes Rechnungs-PDF und jede Mail damit entsprechend groß; einige hundert KB reichen meist. Mit Briefpapier entfallen Kopfband und Logo.</p>
      <div class="grid gap-x-8 gap-y-5 sm:grid-cols-2">
        <?php foreach ($blaetter as $schluessel => [$bezeichnung, $feld]): $id = $w[$schluessel]; $pfad = $papier->pfad($id); $mass = $pfad === null ? false : getimagesize($pfad); ?>
          <fieldset class="min-w-0">
            <legend class="label"><?= e($bezeichnung) ?></legend>
            <?php if ($id !== null): ?>
              <label class="flex min-h-11 cursor-pointer items-start gap-2.5 py-1.5 text-sm"><input type="radio" name="<?= $schluessel ?>" value="<?= (int)$id ?>" class="mt-0.5 size-4 shrink-0 accent-akzent" checked>
                <span>Dieses Briefpapier verwenden<span class="block text-leise"><?= $mass ? (int)$mass[0] . ' × ' . (int)$mass[1] . ' Pixel, ' . number_format(ceil(filesize($pfad) / 1024), 0, ',', '.') . ' KB, hochgeladen am ' . e(datumDe($papier->erstelltAm($id))) : 'Die Datei fehlt auf dem Server.' ?></span></span></label>
              <label class="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm sm:min-h-9"><input type="radio" name="<?= $schluessel ?>" value="" class="size-4 shrink-0 accent-akzent"><span>Kein Briefpapier <span class="text-leise">(eine gewählte Datei geht vor)</span></span></label>
            <?php else: ?>
              <input type="hidden" name="<?= $schluessel ?>" value="">
              <p class="py-1.5 text-sm"><?= $schluessel === 'briefpapier_seite1' ? 'Kein Briefpapier.' : 'Kein Briefpapier, Folgeseiten bleiben weiß.' ?></p>
            <?php endif; ?>
            <label class="label mt-2" for="f-<?= $feld ?>"><?= $id !== null ? 'Durch neue Datei ersetzen' : 'Datei hochladen' ?><span class="sr-only"> (<?= e($bezeichnung) ?>)</span></label>
            <input class="input" id="f-<?= $feld ?>" type="file" name="<?= $feld ?>" accept="image/jpeg,.jpg,.jpeg,application/pdf,.pdf,.docx" data-briefpapier>
          </fieldset>
        <?php endforeach; ?>
      </div>
      <?php // Grenzen wie in RechnungVorlage::RAENDER ?>
      <fieldset>
        <legend class="label">Freier Rand auf dem Briefpapier</legend>
        <div class="flex flex-wrap gap-x-6 gap-y-3">
          <?php foreach (['rand_oben' => ['oben', 20, 80], 'rand_unten' => ['unten', 10, 60]] as $name => [$wo, $min, $max]): ?>
            <label class="flex items-center gap-2 text-sm"><span class="w-10"><?= $wo ?></span><input class="input w-24!" type="number" name="<?= $name ?>" min="<?= $min ?>" max="<?= $max ?>" step="1" required value="<?= e((string)$w[$name]) ?>"><span class="text-leise">mm (<?= $min ?>–<?= $max ?>)</span></label>
          <?php endforeach; ?>
        </div>
        <p class="hilfe">Wirkt nur mit Briefpapier: So weit bleiben oben und unten frei.</p>
      </fieldset>
    </div>
  </section>

  <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
    <button type="submit" name="aktion" value="vorschau" class="btn btn-rand h-11 sm:h-9" formtarget="_blank">Vorschau als PDF</button>
    <button type="submit" name="aktion" value="speichern" class="btn btn-primaer h-11 sm:h-9">Speichern</button>
    <button type="submit" name="aktion" value="zuruecksetzen" class="btn btn-gefahr h-11 sm:ml-auto sm:h-9" formnovalidate data-bestaetigen="Texte, Aufbau und Briefpapier-Auswahl auf den Standard zurücksetzen?">Auf Standard zurücksetzen</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
