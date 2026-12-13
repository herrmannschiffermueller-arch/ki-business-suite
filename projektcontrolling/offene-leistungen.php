<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$o = (new ControllingProjekt(db(), $ich['org_id']))->offeneLeistungen();
if (isset($_GET['csv'])) {
    ctlCsv('offene-leistungen-' . date('Y-m-d'), ['Kürzel', 'Projekt', 'Kunde', 'Stunden', 'Stundensatz', 'Betrag netto', 'Älteste Leistung'],
        array_map(fn($z) => [$z['kuerzel'], $z['name'], $z['kunde'], number_format($z['stunden'], 2, ',', ''), Geld::format($z['satz']), Geld::format($z['betrag']), datumDe($z['aelteste'])], $o['zeilen']));
}

$titel = 'Offene Leistungen';
$app = 'projektcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'leistungen';
$kopfAktionen = ctlWahl(null, null, true);
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-4 sm:grid-cols-3">
  <?= ctlKachel('Noch abzurechnen (netto)', ctlEuro($o['summe'])) ?>
  <?= ctlKachel('Stunden', number_format($o['stunden'], 2, ',', '.')) ?>
  <?= ctlKachel('Kundenprojekte', (string)count($o['zeilen']), 'mit nicht abgerechneten Zeiten') ?>
</div>
<?php if ($o['zeilen'] === []): ?><div class="leer">Alle erfassten Zeiten der Kundenprojekte sind abgerechnet.</div>
<?php else: ?>
<section class="karte">
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Projekt</th><th class="zahl">Stunden</th><th class="zahl">Stundensatz</th><th class="zahl">Betrag netto</th><th class="zahl">Älteste Leistung</th></tr></thead>
    <tbody><?php foreach ($o['zeilen'] as $z): $alt = (new DateTimeImmutable($z['aelteste']))->diff(new DateTimeImmutable('today'))->days; ?>
      <tr><td><a class="text-tinte underline" href="<?= e(url('projekte/ansehen.php', ['id' => $z['id']])) ?>"><?= e(trim($z['kuerzel'] . ' ' . $z['name'])) ?></a><br><span class="text-xs text-leise"><?= e($z['kunde']) ?></span></td>
        <td class="zahl"><?= number_format($z['stunden'], 2, ',', '.') ?></td>
        <td class="zahl"><?= $z['satz'] > 0 ? e(ctlEuro($z['satz'])) : '<span class="badge badge-warn">kein Satz</span>' ?></td>
        <td class="zahl"><?= e(ctlEuro($z['betrag'])) ?></td>
        <td class="zahl"><?= e(datumDe($z['aelteste'])) ?><?php if ($alt > 30): ?><br><span class="badge badge-warn">seit <?= $alt ?> Tagen</span><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <div class="karte-inhalt"><p class="hilfe">Abgerechnet wird im Projekt über „Offene Zeiten abrechnen“. Bewertet mit dem Stundensatz des Projekts (Verkaufspreis).</p></div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
