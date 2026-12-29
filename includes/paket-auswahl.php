<?php
/**
 * Paket für Registrierung, „Kunde werden“ und „Apps & Kosten“: Das Paket ergibt sich aus der Rechtsform, gewählt wird
 * nur die Zahlungsweise. Steht innerhalb von <fieldset id="app-auswahl" data-ust="…">; das Skript assets/js/app-auswahl.js
 * zeigt in der Registrierung das zur Rechtsform passende Paket und rechnet die Summe.
 *
 * Erwartet: $preise (geltende Preise, Apps::preise() bzw. preiseFuer()), $paket (Schlüssel aus Apps::PAKETE),
 * $zahlungsweise, $zwTexte ([monatlich => Text, jaehrlich => Text]); optional $alleKarten (Registrierung: beide Karten
 * ausgeben, app-auswahl.js blendet die passende ein) und $gebucht (Abzeichen „gebucht“).
 */
declare(strict_types=1);

$alleKarten = $alleKarten ?? false;
$gebucht = $gebucht ?? false;
$vorschauKosten = Apps::kosten($preise, [$paket]);
$vorschauJahr = Apps::abrechnung($vorschauKosten + ['zahlungsweise' => 'jaehrlich']);
?>
<div id="app-liste" class="grid gap-3">
  <?php foreach (Apps::PAKETE as $paketSchluessel => [$paketName, $paketText, $paketApps]):
      if (!$alleKarten && $paketSchluessel !== $paket) {
          continue;
      }
      $paketPreis = (int)($preise[Apps::paketPreisSchluessel($paketSchluessel)] ?? 0); ?>
    <div class="app-karte rounded-xl border border-akzent bg-akzent-hauch/40 p-4" data-paket-karte="<?= e($paketSchluessel) ?>" data-name="<?= e($paketName) ?>" data-preis="<?= $paketPreis ?>" data-apps="<?= e(implode(',', $paketApps)) ?>"<?= $paketSchluessel === $paket ? '' : ' hidden' ?>>
      <p class="flex items-baseline justify-between gap-3">
        <span class="font-medium text-tinte"><?= e($paketName) ?><?php if ($gebucht): ?> <span class="badge ml-1 align-middle">gebucht</span><?php endif; ?></span>
        <span class="shrink-0 text-sm font-medium tabular-nums text-tinte"><?= e(Apps::preisText($paketPreis)) ?><span class="text-xs font-normal text-leise"> / Monat</span></span>
      </p>
      <p class="mt-0.5 text-xs leading-snug text-leise"><?= e($paketText) ?></p>
      <p class="mt-2 flex flex-wrap gap-1.5"><?php foreach ($paketApps as $a): ?><span class="badge"><?= e(Apps::SCHALTBAR[$a][0]) ?></span><?php endforeach; ?></p>
    </div>
  <?php endforeach; ?>
</div>
<p class="mt-3 text-xs text-leise">Immer enthalten: Übersicht, Kommunikation (E-Mail und Geschäftsbrief), Einstellungen, der KI-Assistent, der Taschenrechner, die Tabellenkalkulation, Dokumente, der Notizblock und die To-Do-Liste.</p>
<div class="mt-5" role="radiogroup" aria-labelledby="zw-titel">
  <p class="label" id="zw-titel">Zahlungsweise</p>
  <div class="grid gap-3 sm:grid-cols-2">
    <?php foreach ($zwTexte as $zw => $zwText): ?>
      <label class="thema-karte block cursor-pointer rounded-xl border border-linie bg-flaeche p-4">
        <input type="radio" name="zahlungsweise" value="<?= e($zw) ?>" class="sr-only" <?= $zahlungsweise === $zw ? 'checked' : '' ?>>
        <span class="block font-medium text-tinte"><?= e(Apps::ZAHLUNGSWEISEN[$zw]) ?></span>
        <span class="mt-1 block text-xs leading-snug text-leise"><?= e($zwText) ?></span>
      </label>
    <?php endforeach; ?>
  </div>
</div>
<div class="mt-4 flex flex-wrap items-baseline justify-between gap-2 rounded-xl border border-akzent/40 bg-akzent-hauch/60 px-5 py-4" aria-live="polite">
  <span class="text-sm text-text" id="app-zeile"><?= e(Apps::paketTitel($paket)) ?></span>
  <span class="text-right">
    <span class="block font-kopf text-xl font-semibold tabular-nums text-tinte"><span id="app-netto"><?= e(Apps::preisText($vorschauKosten['netto'])) ?></span> <span class="text-sm font-normal text-leise">/ Monat zzgl. USt</span></span>
    <span class="block text-xs text-leise"><span id="app-brutto"><?= e(Apps::preisText($vorschauKosten['brutto'])) ?></span> brutto inkl. <?= Apps::UST_SATZ ?> % USt</span>
    <span class="mt-1 block text-sm font-medium tabular-nums text-tinte" id="app-jahr" data-rabatt="<?= AbrechnungPlan::RABATT_PROZENT ?>"<?= $zahlungsweise === 'jaehrlich' ? '' : ' hidden' ?>>Jährlich: <span id="app-jahr-brutto"><?= e(Apps::preisText($vorschauJahr['brutto'])) ?></span> brutto für 12 Monate, <?= e(Apps::rabattHinweis()) ?></span>
  </span>
</div>
