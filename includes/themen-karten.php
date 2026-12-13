<?php
/**
 * Logo-Upload und Themenauswahl (Registrierung und Einstellungen). Erwartet $themaGewaehlt, $themaPrimaer, $themaAkzent,
 * optional $logoUrl (vorhandenes Logo). Das Skript assets/js/registrierung.js macht die Vorschau lebendig.
 */
$themenDaten = [];
foreach (Themen::THEMEN as $schluessel => $t) {
    $themenDaten[$schluessel] = Themen::variablen($schluessel);
}
$logoUrl = $logoUrl ?? null;
?>
<script type="application/json" id="themen-daten"><?= json_encode($themenDaten, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?></script>
<div class="mb-6 flex flex-wrap items-center gap-5 rounded-xl border border-linie bg-flaeche p-4">
  <div class="grid size-20 shrink-0 place-items-center overflow-hidden rounded-lg border border-dashed border-linie bg-papier">
    <img id="logo-vorschau" alt="" class="<?= $logoUrl ? '' : 'hidden ' ?>max-h-full max-w-full object-contain"<?= $logoUrl ? ' src="' . e($logoUrl) . '"' : '' ?>>
    <span id="logo-platzhalter" class="<?= $logoUrl ? 'hidden ' : '' ?>text-xs text-leise">Logo</span>
  </div>
  <div class="min-w-0 flex-1">
    <label class="label" for="f-logo"><?= $logoUrl ? 'Neues Logo hochladen' : 'Logo hochladen' ?></label>
    <input id="f-logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp" class="block w-full text-sm text-leise file:mr-3 file:h-9 file:cursor-pointer file:rounded-md file:border file:border-linie file:bg-papier file:px-3 file:text-sm file:font-medium file:text-tinte">
    <p class="hilfe">PNG, JPG oder WebP, höchstens 2 MB. Auf Rechnungen erscheinen PNG und JPG.</p>
  </div>
</div>
<input type="hidden" name="thema_primaer" id="f-thema-primaer" value="<?= e((string)$themaPrimaer) ?>">
<input type="hidden" name="thema_akzent" id="f-thema-akzent" value="<?= e((string)$themaAkzent) ?>">
<div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" role="radiogroup" aria-label="Farb- und Schriftthema">
  <?php foreach (Themen::THEMEN as $schluessel => $t):
      $tw = Themen::werte($schluessel, $schluessel === 'logo' ? $themaPrimaer : null, $schluessel === 'logo' ? $themaAkzent : null); ?>
    <label class="thema-karte block cursor-pointer rounded-xl" data-thema-karte="<?= e($schluessel) ?>">
      <input type="radio" name="thema" value="<?= e($schluessel) ?>" class="sr-only" <?= $themaGewaehlt === $schluessel ? 'checked' : '' ?>>
      <span class="thema-vorschau block overflow-hidden rounded-xl border border-linie bg-flaeche">
        <span class="flex h-9 items-center gap-2 px-3" style="background:<?= e($tw['primaer']) ?>;color:<?= e(Themen::textFarbe($tw['primaer'])) ?>" data-farbe-primaer>
          <span class="size-3.5 rounded-sm" style="background:<?= e($tw['akzent']) ?>" data-farbe-akzent></span>
          <span class="text-[11px] font-medium opacity-80" style="font-family:'<?= e($t['kopf']) ?>'">FIBU&nbsp;&nbsp;CRM&nbsp;&nbsp;Projekte</span>
        </span>
        <span class="block px-3.5 pb-3.5 pt-3" style="background:<?= e($tw['papier']) ?>" data-farbe-papier>
          <span class="flex items-baseline justify-between gap-2">
            <span class="text-[1.35rem] font-semibold leading-none text-[#1b1f27]" style="font-family:'<?= e($t['kopf']) ?>'"><?= e($t['name']) ?></span>
            <span class="text-[11px] text-[#5b6170]" style="font-family:'<?= e($t['text']) ?>'"><?= e($t['kopf'] === $t['text'] ? $t['kopf'] : $t['kopf'] . ' + ' . $t['text']) ?></span>
          </span>
          <span class="mt-2 block text-xs leading-snug text-[#4b5160]" style="font-family:'<?= e($t['text']) ?>'"><?= e($t['beschreibung']) ?></span>
        </span>
      </span>
    </label>
  <?php endforeach; ?>
</div>
<p id="logo-hinweis" class="hilfe mt-3" aria-live="polite"></p>
