<?php
/**
 * Auswahl der Lizenzpakete für Registrierung, „Kunde werden“ und „Apps & Kosten“: vier Paketkarten (Finanzen, Vertrieb,
 * Arbeit frei kombinierbar, Vereinsverwaltung abschließend), Zusatz zum Paket (Archiv zur Vereinsverwaltung),
 * Zahlungsweise und laufende Summe. Steht innerhalb von <fieldset id="app-auswahl" data-ust="…">; das Skript
 * assets/js/app-auswahl.js rechnet die Summe und sorgt für die Regeln.
 *
 * Erwartet: $preise (geltende Preise, Apps::preise() bzw. preiseFuer()), $paketeGewaehlt, $zusatzGewaehlt (Listen),
 * $zahlungsweise, $zwTexte ([monatlich => Text, jaehrlich => Text]); optional $gebucht (aktuell gebuchte Pakete und
 * Zusatz-Apps für das Abzeichen „gebucht“) und $bisherNetto (Cent, zeigt die Differenz).
 */
declare(strict_types=1);

$gebucht = $gebucht ?? [];
$vorschauKosten = Apps::kosten($preise, $paketeGewaehlt, $zusatzGewaehlt);
$vorschauJahr = Apps::abrechnung($vorschauKosten + ['zahlungsweise' => 'jaehrlich']);
$karte = 'app-karte flex cursor-pointer items-start gap-3 rounded-xl border border-linie bg-flaeche p-4 hover:border-akzent/60 has-[:checked]:border-akzent has-[:checked]:bg-akzent-hauch/40';
?>
<div id="app-liste" class="grid gap-3 sm:grid-cols-2">
  <?php foreach (Apps::PAKETE as $paketSchluessel => [$paketName, $paketText, $paketApps]):
      $allein = in_array($paketSchluessel, Apps::ALLEIN, true);
      $paketPreis = (int)($preise[Apps::paketPreisSchluessel($paketSchluessel)] ?? 0); ?>
    <label class="<?= $karte ?><?= $allein ? ' sm:col-span-2' : '' ?>" data-paket-karte="<?= e($paketSchluessel) ?>">
      <input type="checkbox" name="pakete[]" value="<?= e($paketSchluessel) ?>" id="paket-<?= e($paketSchluessel) ?>" class="mt-0.5 size-4 shrink-0 accent-akzent"
        data-paket data-name="<?= e($paketName) ?>" data-preis="<?= $paketPreis ?>" data-apps="<?= e(implode(',', $paketApps)) ?>"<?= $allein ? ' data-allein' : '' ?><?= in_array($paketSchluessel, $paketeGewaehlt, true) ? ' checked' : '' ?>>
      <span class="min-w-0 flex-1">
        <span class="flex items-baseline justify-between gap-3">
          <span class="font-medium text-tinte"><?= e($paketName) ?><?php if (in_array($paketSchluessel, $gebucht, true)): ?> <span class="badge ml-1 align-middle">gebucht</span><?php endif; ?></span>
          <span class="shrink-0 text-sm font-medium tabular-nums text-tinte"><?= e(Apps::preisText($paketPreis)) ?><span class="text-xs font-normal text-leise"> / Monat</span></span>
        </span>
        <span class="mt-0.5 block text-xs leading-snug text-leise"><?= e($paketText) ?></span>
        <span class="mt-2 flex flex-wrap gap-1.5"><?php foreach ($paketApps as $a): ?><span class="badge"><?= e(Apps::SCHALTBAR[$a][0]) ?></span><?php endforeach; ?></span>
        <?php if ($allein): ?><span class="mt-2 block text-xs leading-snug text-leise">Abschließendes Paket für Vereine – nicht mit Finanzen, Vertrieb oder Arbeit kombinierbar.</span><?php endif; ?>
      </span>
    </label>
    <?php foreach (Apps::PAKET_ZUSATZ[$paketSchluessel] ?? [] as $zusatzApp): $zusatzPreis = (int)($preise[$zusatzApp] ?? 0); ?>
      <label class="<?= $karte ?> sm:col-span-2 ml-0 sm:ml-8" data-zusatz-karte="paket-<?= e($paketSchluessel) ?>"<?= in_array($paketSchluessel, $paketeGewaehlt, true) ? '' : ' hidden' ?>>
        <input type="checkbox" name="zusatz[]" value="<?= e($zusatzApp) ?>" id="zusatz-<?= e($zusatzApp) ?>" class="mt-0.5 size-4 shrink-0 accent-akzent"
          data-zusatz-fuer="paket-<?= e($paketSchluessel) ?>" data-preis="<?= $zusatzPreis ?>"<?= in_array($zusatzApp, $zusatzGewaehlt, true) ? ' checked' : '' ?>>
        <span class="min-w-0 flex-1">
          <span class="flex items-baseline justify-between gap-3">
            <span class="font-medium text-tinte">+ <?= e(Apps::SCHALTBAR[$zusatzApp][0]) ?> zur <?= e($paketName) ?><?php if (in_array($zusatzApp, $gebucht, true)): ?> <span class="badge ml-1 align-middle">gebucht</span><?php endif; ?></span>
            <span class="shrink-0 text-sm font-medium tabular-nums text-tinte"><?= e(Apps::preisText($zusatzPreis)) ?><span class="text-xs font-normal text-leise"> / Monat</span></span>
          </span>
          <span class="mt-0.5 block text-xs leading-snug text-leise">Optional dazubuchbar: <?= e(Apps::SCHALTBAR[$zusatzApp][1]) ?>.</span>
        </span>
      </label>
    <?php endforeach; ?>
  <?php endforeach; ?>
</div>
<p class="mt-3 text-xs text-leise">Immer enthalten: Übersicht, Kommunikation (E-Mail), Einstellungen, der KI-Assistent, der Taschenrechner und der Notizblock.</p>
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
  <span class="text-sm text-text">
    <span class="block" id="app-zeile"><span id="app-anzahl"><?= count($vorschauKosten['pakete']) ?></span> Paket(e) gewählt</span>
    <?php if (isset($bisherNetto)): ?><span class="mt-1 block font-medium text-tinte" id="app-differenz"><?= e(KundeWerden::differenzText($bisherNetto, $vorschauKosten['netto'])) ?></span><?php endif; ?>
  </span>
  <span class="text-right">
    <span class="block font-kopf text-xl font-semibold tabular-nums text-tinte"><span id="app-netto"><?= e(Apps::preisText($vorschauKosten['netto'])) ?></span> <span class="text-sm font-normal text-leise">/ Monat zzgl. USt</span></span>
    <span class="block text-xs text-leise"><span id="app-brutto"><?= e(Apps::preisText($vorschauKosten['brutto'])) ?></span> brutto inkl. <?= Apps::UST_SATZ ?> % USt<?= isset($bisherNetto) ? ' · bisher ' . e(Apps::preisText($bisherNetto)) . ' netto' : '' ?></span>
    <span class="mt-1 block text-sm font-medium tabular-nums text-tinte" id="app-jahr" data-rabatt="<?= AbrechnungPlan::RABATT_PROZENT ?>"<?= $zahlungsweise === 'jaehrlich' ? '' : ' hidden' ?>>Jährlich: <span id="app-jahr-brutto"><?= e(Apps::preisText($vorschauJahr['brutto'])) ?></span> brutto für 12 Monate, <?= e(Apps::rabattHinweis()) ?></span>
  </span>
</div>
