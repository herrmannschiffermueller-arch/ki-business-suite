<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$cv = new ControllingVertrieb(db(), $ich['org_id']);
$jahr = ctlJahr();
$k = $cv->kunden($jahr);
if (isset($_GET['csv'])) {
    ctlCsv("kunden-abc-$jahr", ['Kunde', 'Klasse', 'Umsatz netto', 'Anteil %', 'Rechnungen', 'Vorjahr', 'Veränderung %', 'Letzte Rechnung'],
        array_map(fn($c) => [$c['name'], $c['klasse'], Geld::format($c['umsatz']), number_format($c['anteil'], 1, ',', ''), $c['anzahl'], Geld::format($c['vorjahr']),
            $c['veraenderung'] === null ? '' : number_format($c['veraenderung'], 1, ',', ''), datumDe($c['letzte'])], $k['kunden']));
}

$titel = 'Kunden (ABC) ' . $jahr;
$app = 'vertriebscontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'kunden';
$kopfAktionen = ctlWahl($jahr, null, true);
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Umsatz ' . $jahr . ' (netto)', ctlEuro($k['summe']), 'ganzes Vorjahr ' . e(ctlEuro($k['vorjahr']))) ?>
  <?= ctlKachel('Kunden mit Umsatz', (string)count($k['kunden']), count(array_filter($k['kunden'], fn($c) => $c['klasse'] === 'A')) . ' A-Kunden') ?>
  <?= ctlKachel('Größter Kunde', ctlProzent($k['top1']), 'vom Umsatz') ?>
  <?= ctlKachel('Drei größte Kunden', ctlProzent($k['top3']), 'vom Umsatz') ?>
</div>
<?php if ($k['kunden'] === []): ?><div class="leer mb-5">Für <?= $jahr ?> sind noch keine Rechnungen gestellt.</div>
<?php else: ?>
<section class="karte mb-5">
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Kunde</th><th>Klasse</th><th class="zahl">Umsatz</th><th class="zahl">Anteil</th><th class="zahl">Rechnungen</th><th class="zahl">Vorjahr</th><th class="zahl">Veränderung</th></tr></thead>
    <tbody><?php foreach ($k['kunden'] as $c): ?>
      <tr><td class="text-tinte"><?php if ($c['kontakt_id'] !== null && appAn('kontakte')): ?><a class="underline" href="<?= e(url('kontakte/ansehen.php', ['id' => $c['kontakt_id']])) ?>"><?= e($c['name']) ?></a><?php else: ?><?= e($c['name']) ?><?php endif; ?></td>
        <td><span class="badge<?= $c['klasse'] === 'A' ? ' badge-akzent' : '' ?>"><?= $c['klasse'] ?></span></td>
        <td class="zahl"><?= e(ctlEuro($c['umsatz'])) ?></td><td class="zahl"><?= e(ctlProzent($c['anteil'])) ?></td><td class="zahl"><?= $c['anzahl'] ?></td>
        <td class="zahl"><?= $c['vorjahr'] > 0 ? e(ctlEuro($c['vorjahr'])) : '–' ?></td><td class="zahl"><?= e(ctlProzent($c['veraenderung'], true)) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <div class="karte-inhalt"><p class="hilfe">A-Kunden bringen zusammen rund 80 % des Umsatzes, B-Kunden die nächsten 15 %, C-Kunden den Rest. Das Vorjahr ist das ganze Jahr <?= $jahr - 1 ?>.</p></div>
</section>
<?php endif; ?>
<?php if ($k['verloren'] !== []): ?>
<section class="karte">
  <div class="karte-kopf"><h2 class="karte-titel">Kunden aus <?= $jahr - 1 ?> ohne Umsatz in <?= $jahr ?></h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Kunde</th><th class="zahl">Umsatz <?= $jahr - 1 ?></th><th class="zahl">Letzte Rechnung</th></tr></thead>
    <tbody><?php foreach ($k['verloren'] as $c): ?><tr><td class="text-tinte"><?= e($c['name']) ?></td><td class="zahl"><?= e(ctlEuro($c['vorjahr'])) ?></td><td class="zahl"><?= e(datumDe($c['letzte'])) ?></td></tr><?php endforeach; ?></tbody>
  </table></div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
