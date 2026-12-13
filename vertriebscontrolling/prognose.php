<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$cv = new ControllingVertrieb(db(), $ich['org_id']);
$jahr = ctlJahr();
$p = $cv->prognose($jahr);
if (isset($_GET['csv'])) {
    ctlCsv("umsatzprognose-$jahr", ['Chance', 'Kunde', 'Phase', 'Verantwortlich', 'Wert netto', 'Wahrscheinlichkeit %', 'Gewichtet', 'Erwarteter Abschluss', 'überfällig'],
        array_map(fn($c) => [$c['titel'], $c['kunde'], Crm::PHASEN[$c['phase']][0], $c['verantwortlich'], Geld::format($c['wert']), $c['wahrscheinlichkeit'],
            Geld::format($c['gewichtet']), datumDe($c['erwartet_am']), $c['ueberfaellig'] ? 'ja' : ''], $p['chancen']));
}

$titel = 'Umsatzprognose ' . $jahr;
$app = 'vertriebscontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'prognose';
$kopfAktionen = ctlWahl($jahr, null, true);
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Umsatz bisher (netto)', ctlEuro($p['ist'])) ?>
  <?= ctlKachel('Gewichtete Pipeline', ctlEuro($p['pipeline']), 'Wert mal Wahrscheinlichkeit') ?>
  <?= ctlKachel('Jahresprognose', ctlEuro($p['prognose']), $p['deckung'] !== null ? e(ctlProzent($p['deckung'])) . ' des Jahresziels ' . e(ctlEuro($p['ziel'])) : 'Noch kein Jahresziel') ?>
  <?= ctlKachel('Ohne Abschlusstermin', ctlEuro($p['ohne_datum']['gewichtet']), $p['ohne_datum']['anzahl'] . ' Chancen, nicht eingerechnet') ?>
</div>
<section class="karte mb-5"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Umsatz und erwartete Aufträge je Monat</h2>
  <?= Diagramm::monatsBalken(array_map(fn($m) => ['einnahmen' => $m['ist'], 'ausgaben' => $m['pipeline']], $p['monate']), "Umsatz und gewichtete Pipeline je Monat $jahr", 'Umsatz', 'Pipeline (gewichtet)') ?>
  <p class="hilfe mt-2">Chancen mit überfälligem Termin zählen im laufenden Monat. Chancen, zu denen schon eine Rechnung gestellt ist, zählen nur als Umsatz.</p></div></section>
<section class="karte">
  <div class="karte-kopf"><h2 class="karte-titel">Erwartete Abschlüsse</h2></div>
  <?php if ($p['chancen'] === []): ?><div class="karte-inhalt"><p class="text-sm text-leise">Für <?= $jahr ?> sind keine offenen Chancen mit Termin erfasst.</p></div>
  <?php else: ?><div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Chance</th><th>Phase</th><th>Erwartet</th><th class="zahl">Wert</th><th class="zahl">Wahrsch.</th><th class="zahl">Gewichtet</th></tr></thead>
    <tbody><?php foreach ($p['chancen'] as $c): ?>
      <tr><td><a class="text-tinte underline" href="<?= e(url('crm/ansehen.php', ['id' => $c['id']])) ?>"><?= e($c['titel']) ?></a><br><span class="text-xs text-leise"><?= e(trim($c['kunde'] . ($c['verantwortlich'] !== '' ? ' · ' . $c['verantwortlich'] : ''), ' ·')) ?></span></td>
        <td><?= e(Crm::PHASEN[$c['phase']][0]) ?></td>
        <td class="whitespace-nowrap"><?= e(datumDe($c['erwartet_am'])) ?><?php if ($c['ueberfaellig']): ?> <span class="badge badge-warn">überfällig</span><?php endif; ?></td>
        <td class="zahl"><?= e(ctlEuro($c['wert'])) ?></td><td class="zahl"><?= $c['wahrscheinlichkeit'] ?> %</td><td class="zahl"><?= e(ctlEuro($c['gewichtet'])) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div><?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
