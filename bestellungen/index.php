<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$best = new Bestellungen(db(), $ich['org_id']);
$status = (string)($_GET['status'] ?? '');
$liste = $best->liste($status);
$alle = $status === '' ? $liste : $best->liste();
$zurFreigabe = count(array_filter($alle, fn($b) => $b['status'] === 'zur_freigabe'));
$verzug = count(array_filter($alle, fn($b) => $b['verzug'] > 0));
$unterwegs = count(array_filter($alle, fn($b) => in_array($b['status'], ['bestellt', 'teilgeliefert'], true)));

$titel = 'Bestellungen';
$app = 'bestellungen';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('bestellungen/bearbeiten.php')) . '">Neue Bestellung</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-4 sm:grid-cols-3">
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Warten auf Freigabe</p><p class="text-2xl font-semibold tabular-nums text-tinte"><?= $zurFreigabe ?></p></div></div>
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Unterwegs (bestellt)</p><p class="text-2xl font-semibold tabular-nums text-tinte"><?= $unterwegs ?></p></div></div>
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Lieferverzug</p><p class="text-2xl font-semibold tabular-nums <?= $verzug > 0 ? 'text-minus' : 'text-tinte' ?>"><?= $verzug ?></p></div></div>
</div>
<form method="get" class="mb-4 flex items-end gap-3">
  <div><label class="label" for="status">Status</label><select class="select w-48" id="status" name="status" data-auto-absenden><?= optionen(['' => 'Alle'] + Bestellungen::STATUS, $status) ?></select></div>
</form>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer"><?= $status !== '' ? 'Keine Bestellungen mit diesem Status.' : 'Noch keine Bestellungen. Lege eine Bestellung an oder übernimm ein erhaltenes Angebot aus den Anfragen.' ?></div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Nummer</th><th>Lieferant</th><th>Datum</th><th>Liefertermin</th><th class="text-right">Netto</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($liste as $b): ?>
        <tr data-href="<?= e(url('bestellungen/ansehen.php', ['id' => $b['id']])) ?>" class="cursor-pointer">
          <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('bestellungen/ansehen.php', ['id' => $b['id']])) ?>"><?= e($b['nummer']) ?></a></td>
          <td class="text-leise"><?= e($b['firmenname']) ?></td>
          <td class="whitespace-nowrap"><?= e(date('d.m.Y', strtotime($b['datum']))) ?></td>
          <td class="whitespace-nowrap<?= $b['verzug'] > 0 ? ' font-medium text-minus' : '' ?>"><?= $b['liefertermin'] ? e(date('d.m.Y', strtotime($b['liefertermin']))) . ($b['verzug'] > 0 ? ' (' . (int)$b['verzug'] . ' Tage Verzug)' : '') : '–' ?></td>
          <td class="text-right tabular-nums"><?= e(Geld::format($b['summe'])) ?> €</td>
          <td><span class="badge<?= in_array($b['status'], ['freigegeben', 'zur_freigabe'], true) ? ' badge-akzent' : '' ?>"><?= e(Bestellungen::STATUS[$b['status']]) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
