<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$cp = new ControllingProjekt(db(), $ich['org_id']);
$n = $cp->nachkalkulation('laufend');
$p = $cp->prognose();
$o = $cp->offeneLeistungen();
$warnungen = array_values(array_filter($p['zeilen'], fn($z) => $z['warnung']));
$minus = array_values(array_filter($n['zeilen'], fn($z) => $z['erloes'] > 0 && $z['db'] < 0));

$titel = 'Projektcontrolling';
$app = 'projektcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'uebersicht';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Deckungsbeitrag laufender Projekte', ctlEuro($n['summe']['db']), 'Erlös ' . e(ctlEuro($n['summe']['erloes']))) ?>
  <?= ctlKachel('Kostenwarnungen', (string)count($warnungen), 'erwartete Endkosten über 110 % des Plans') ?>
  <?= ctlKachel('Nicht abgerechnet', ctlEuro($o['summe']), number_format($o['stunden'], 2, ',', '.') . ' Stunden in Kundenprojekten') ?>
  <?= ctlKachel('Projekte ohne Plankosten', (string)count($p['ohne']), 'ohne Plan und ohne Budget keine Prognose') ?>
</div>
<?php if ($n['ohne_satz']): ?><p class="hinweis hinweis-info mb-5" role="note">Für einige erfasste Zeiten gibt es keinen Kostensatz; sie zählen mit 0 €. <?= $ich['benutzer']['rolle'] === 'admin' ? '<a class="underline" href="' . e(url('projektcontrolling/kostensaetze.php')) . '">Kostensätze pflegen</a>' : 'Ein Administrator kann ihn eintragen.' ?></p><?php endif; ?>
<div class="grid gap-5 xl:grid-cols-3">
  <section class="karte xl:col-span-2">
    <div class="karte-kopf"><h2 class="karte-titel">Handlungsbedarf</h2></div>
    <?php if ($warnungen === [] && $minus === []): ?><div class="karte-inhalt"><p class="text-sm text-leise">Keine Kostenwarnung und kein abgerechnetes Projekt im Minus.</p></div>
    <?php else: ?><div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Projekt</th><th>Anlass</th><th class="zahl">Betrag</th></tr></thead>
      <tbody>
        <?php foreach ($warnungen as $z): ?><tr><td><a class="text-tinte underline" href="<?= e(url('projekte/ansehen.php', ['id' => $z['id']])) ?>"><?= e($z['name']) ?></a></td><td>Erwartete Endkosten über Plan</td><td class="zahl"><?= $z['eac'] !== null ? ctlAbweichung((int)$z['abweichung'], false) : e(ctlEuro($z['ist'])) ?></td></tr><?php endforeach; ?>
        <?php foreach ($minus as $z): ?><tr><td><a class="text-tinte underline" href="<?= e(url('projekte/ansehen.php', ['id' => $z['id']])) ?>"><?= e($z['name']) ?></a></td><td>Negativer Deckungsbeitrag</td><td class="zahl"><?= ctlAbweichung($z['db'], false) ?></td></tr><?php endforeach; ?>
      </tbody>
    </table></div><?php endif; ?>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Auswertungen</h2></div>
    <div class="karte-inhalt grid gap-3 text-sm">
      <p><a class="font-medium text-tinte underline" href="<?= e(url('projektcontrolling/nachkalkulation.php')) ?>">Nachkalkulation</a><br><span class="text-leise">Erlös, Kosten, Deckungsbeitrag, Plan</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('projektcontrolling/prognose.php')) ?>">Prognose</a><br><span class="text-leise">Erwartete Endkosten und Termintreue</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('projektcontrolling/offene-leistungen.php')) ?>">Offene Leistungen</a><br><span class="text-leise">Was noch abzurechnen ist</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('projektcontrolling/auslastung.php')) ?>">Auslastung</a><br><span class="text-leise">Stunden gegen Kapazität</span></p>
    </div>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
