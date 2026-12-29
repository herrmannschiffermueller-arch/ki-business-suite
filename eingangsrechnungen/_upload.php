<?php
// Upload einer Rechnungsdatei, gleich auf „Rechnung hochladen“ und „Rechnung erfassen“. Verarbeitet wird sie in hochladen.php
if (!defined('KBS_WURZEL')) {
    exit;
}
?>
<form method="post" enctype="multipart/form-data" action="<?= e(url('eingangsrechnungen/hochladen.php')) ?>" class="karte mb-6 max-w-3xl">
  <?= csrfFeld() ?><input type="hidden" name="aktion" value="hochladen">
  <div class="karte-inhalt">
    <label class="label" for="f-datei">Rechnungsdatei</label>
    <input class="input" id="f-datei" type="file" name="datei" accept="application/pdf,image/jpeg,image/png,image/webp,application/xml,text/xml,.pdf,.jpg,.jpeg,.png,.webp,.xml" required aria-describedby="datei-hilfe">
    <p class="hilfe mt-1" id="datei-hilfe">E-Rechnung (XML oder ZUGFeRD-PDF), PDF oder Foto bzw. Scan (JPG, PNG, WebP), höchstens <?= (int)(EingangsrechnungDateien::MAX_BYTES / 1048576) ?> MB. Die Datei wird verschlüsselt gespeichert<?= appAn('archiv') ? ' und beim Eintragen im Archiv abgelegt' : '' ?>. Bei einer E-Rechnung füllt sich das Formular ohne KI aus der Datei<?= $kiDa ? ', sonst kann der KI-Assistent sie auslesen' : '' ?>.</p>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <?php if (!empty($uploadAbbrechen)): ?><a class="btn btn-rand" href="<?= e(url('eingangsrechnungen/index.php')) ?>">Abbrechen</a><?php endif; ?>
    <button class="btn btn-primaer">Hochladen</button>
  </div>
</form>
