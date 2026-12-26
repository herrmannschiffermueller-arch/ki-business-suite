<?php
/**
 * Teilvorlage „Vorlagen“ über der Maske einer neuen Rechnung. Erwartet: $kiDa, $istAdmin, $formular, $ich,
 * $vorlageFehler, $vorlageHinweis.
 */
$papierAktiv = (new RechnungVorlage(db(), $ich['org_id']))->laden()['briefpapier_seite1'] !== null;
if ($vorlageFehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($vorlageFehler) ?></div><?php endif; ?>
<?php if ($vorlageHinweis !== ''): ?><div class="hinweis hinweis-info mb-5" role="status"><?= e($vorlageHinweis) ?></div><?php endif; ?>
<section class="karte mb-5" aria-labelledby="vorlage-titel">
  <div class="karte-kopf"><h2 class="karte-titel" id="vorlage-titel">Mit einer Vorlage starten</h2></div>
  <div class="grid md:grid-cols-2">
    <form method="post" enctype="multipart/form-data" class="karte-inhalt space-y-3" data-vorlage="Die alte Rechnung wird gelesen …">
      <?= csrfFeld() ?>
      <input type="hidden" name="vorlage_aktion" value="auslesen">
      <input type="hidden" name="formular" value="<?= e($formular) ?>">
      <div>
        <label class="label" for="f-alt">Alte Rechnung auslesen</label>
        <?php if ($kiDa): ?>
          <input class="input" type="file" id="f-alt" name="alt" accept="<?= e(RechnungKi::endungen()) ?>" required aria-describedby="alt-hilfe">
          <p class="hilfe" id="alt-hilfe">Die KI füllt Empfänger, Texte und Positionen aus; die Datumsfelder für Rechnung und Fälligkeit bleiben neu. Die Datei wird nicht gespeichert.</p>
        <?php else: ?>
          <p class="hilfe">Dafür braucht eure Organisation ein KI-Modell (Einstellungen → KI-Assistent).</p>
        <?php endif; ?>
      </div>
      <?php if ($kiDa): ?><button class="btn btn-rand btn-klein">Auslesen und ausfüllen</button><?php endif; ?>
    </form>
    <form method="post" enctype="multipart/form-data" class="karte-inhalt space-y-3 border-t border-linie md:border-t-0 md:border-l" data-vorlage="Das Briefpapier wird hochgeladen …">
      <?= csrfFeld() ?>
      <input type="hidden" name="vorlage_aktion" value="briefpapier">
      <input type="hidden" name="formular" value="<?= e($formular) ?>">
      <div>
        <?php if ($istAdmin): ?>
          <label class="label" for="f-briefpapier">Briefpapier für alle Rechnungen</label>
          <input class="input" type="file" id="f-briefpapier" name="briefpapier" accept="image/jpeg,.jpg,.jpeg,application/pdf,.pdf,.docx" data-briefpapier required aria-describedby="papier-hilfe">
        <?php else: ?>
          <p class="label">Briefpapier für alle Rechnungen</p>
        <?php endif; ?>
        <p class="hilfe" id="papier-hilfe">
          <?= $papierAktiv ? 'Ein Briefpapier ist aktiv. ' : 'Noch kein Briefpapier hinterlegt. ' ?>
          <?php if ($istAdmin): ?>JPG (höchstens 3 MB), PDF oder Word (DOCX), A4 hoch; aus PDF und Word gilt die erste Seite. Gilt auch für Rechnungen aus Workflows.
            <a class="underline" href="<?= e(url('einstellungen/rechnungsvorlage.php')) ?>">Ränder, Folgeseiten und Vorschau</a>
          <?php else: ?>Ändern kann es ein Administrator.<?php endif; ?>
        </p>
      </div>
      <?php if ($istAdmin): ?><button class="btn btn-rand btn-klein">Briefpapier speichern</button><?php endif; ?>
    </form>
  </div>
</section>
