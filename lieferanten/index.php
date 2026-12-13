<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$lieferanten = new Lieferanten(db(), $ich['org_id']);

$suche = trim((string)($_GET['suche'] ?? ''));
$liste = $lieferanten->liste($suche);
$klassen = ['A' => 'bevorzugt', 'B' => 'beobachten', 'C' => 'kritisch', '–' => 'nicht bewertet'];

$titel = 'Lieferanten';
$app = 'lieferanten';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('lieferanten/bearbeiten.php')) . '">Neuer Lieferant</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<form method="get" class="mb-4 flex flex-wrap items-end gap-3">
  <div class="min-w-64 flex-1"><label class="label" for="suche">Suche</label><input class="input" id="suche" name="suche" value="<?= e($suche) ?>" placeholder="Firmenname, E-Mail oder Ort" autofocus></div>
  <button class="btn btn-rand">Suchen</button>
</form>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer"><?= $suche !== '' ? 'Keine Lieferanten gefunden.' : 'Noch keine Lieferanten. Lege den ersten Lieferanten an und bewerte ihn nach der ersten Lieferung.' ?></div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Nummer</th><th>Lieferant</th><th>Ort</th><th>E-Mail</th><th>Einstufung</th><th class="text-right">Note</th><th class="text-right">Bewertungen</th><th>Zuletzt</th></tr></thead>
      <tbody>
      <?php foreach ($liste as $l): ?>
        <tr data-href="<?= e(url('lieferanten/ansehen.php', ['id' => $l['id']])) ?>" class="cursor-pointer">
          <td class="whitespace-nowrap tabular-nums text-leise"><?= e($l['nummer'] !== '' ? $l['nummer'] : '–') ?></td>
          <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('lieferanten/ansehen.php', ['id' => $l['id']])) ?>"><?= e($l['name']) ?></a></td>
          <td class="text-leise"><?= e($l['ort']) ?></td>
          <td><?= $l['email'] !== '' ? '<a href="mailto:' . e($l['email']) . '">' . e($l['email']) . '</a>' : '' ?></td>
          <td><span class="badge<?= $l['klasse'] === 'A' ? ' badge-akzent' : '' ?>"><?= e($l['klasse'] . ' · ' . $klassen[$l['klasse']]) ?></span></td>
          <td class="text-right tabular-nums"><?= $l['note'] !== null ? e(number_format($l['note'], 1, ',', '')) : '–' ?></td>
          <td class="text-right tabular-nums"><?= (int)$l['anzahl'] ?></td>
          <td class="whitespace-nowrap text-leise"><?= $l['zuletzt'] ? e(date('d.m.Y', strtotime($l['zuletzt']))) : '–' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
