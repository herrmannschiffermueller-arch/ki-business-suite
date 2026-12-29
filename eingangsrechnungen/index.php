<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$er = new Eingangsrechnungen(db(), $ich['org_id']);
$status = (string)($_GET['status'] ?? '');
$liste = $er->liste($status);
$k = $er->kennzahlen();
$heute = date('Y-m-d');

$titel = 'Eingangsrechnungen';
$app = 'eingangsrechnungen';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('eingangsrechnungen/hochladen.php')) . '">Rechnung hochladen</a>'
    . '<a class="btn btn-primaer" href="' . e(url('eingangsrechnungen/bearbeiten.php')) . '">Rechnung erfassen</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-4 sm:grid-cols-3">
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Offen (<?= (int)$k['offen_anzahl'] ?> Rechnungen)</p><p class="text-2xl font-semibold tabular-nums text-tinte"><?= e(Geld::format($k['offen_cent'])) ?> €</p></div></div>
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Überfällig</p><p class="text-2xl font-semibold tabular-nums <?= $k['ueberfaellig'] > 0 ? 'text-minus' : 'text-tinte' ?>"><?= (int)$k['ueberfaellig'] ?></p></div></div>
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Skonto heute möglich</p><p class="text-2xl font-semibold tabular-nums text-tinte"><?= e(Geld::format($k['skonto_cent'])) ?> €</p></div></div>
</div>
<form method="get" class="mb-4 flex items-end gap-3">
  <div><label class="label" for="status">Status</label><select class="select w-48" id="status" name="status" data-auto-absenden><?= optionen(['' => 'Alle'] + Eingangsrechnungen::STATUS, $status) ?></select></div>
</form>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer"><?= $status !== '' ? 'Keine Rechnungen mit diesem Status.' : 'Noch keine Eingangsrechnungen. Erfasse die erste Rechnung oder lade eine Rechnungsdatei hoch; die KI kann sie auslesen und eintragen.' ?></div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Nummer</th><th>Lieferant</th><th>Nr. des Lieferanten</th><th>Datum</th><th>Fällig</th><th class="text-right">Brutto</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($liste as $r): $ueber = $r['status'] !== 'bezahlt' && $r['faellig'] !== null && $r['faellig'] < $heute; ?>
        <tr data-href="<?= e(url('eingangsrechnungen/ansehen.php', ['id' => $r['id']])) ?>" class="cursor-pointer">
          <td class="whitespace-nowrap font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('eingangsrechnungen/ansehen.php', ['id' => $r['id']])) ?>"><?= e($r['er_nummer'] ?? '–') ?></a></td>
          <td class="text-leise"><?= e($r['firmenname']) ?></td>
          <td class="text-leise"><?= e($r['rechnungsnummer'] !== '' ? $r['rechnungsnummer'] : '–') ?></td>
          <td class="whitespace-nowrap"><?= e(date('d.m.Y', strtotime($r['datum']))) ?></td>
          <td class="whitespace-nowrap<?= $ueber ? ' font-medium text-minus' : '' ?>"><?= $r['faellig'] ? e(date('d.m.Y', strtotime($r['faellig']))) : '–' ?></td>
          <td class="text-right tabular-nums"><?= e(Geld::format((int)$r['brutto_cent'])) ?> €</td>
          <td><span class="badge<?= $r['status'] === 'freigegeben' ? ' badge-akzent' : '' ?>"><?= e(Eingangsrechnungen::STATUS[$r['status']]) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
