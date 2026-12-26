<?php
declare(strict_types=1);
// App „Reisekosten“: die eigenen Reisen (Administratoren: alle) mit Stand und Betrag.
require __DIR__ . '/_reisekosten.php';
$jahr = max(0, min(2100, (int)($_GET['jahr'] ?? date('Y'))));
$status = isset(Reisen::STATUS[$_GET['status'] ?? '']) ? (string)$_GET['status'] : '';
$liste = $reisen->liste(['status' => $status] + ($jahr > 0 ? ['von' => "$jahr-01-01", 'bis' => "$jahr-12-31"] : []));
$jahre = [0 => 'Alle Jahre'];
for ($j = (int)date('Y') + 1; $j >= (int)date('Y') - 6; $j--) {
    $jahre[$j] = (string)$j;
}

$titel = 'Reisekosten';
$unter = 'reisen';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('reisekosten/reise.php')) . '">Neue Reise</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<form method="get" class="mb-4 flex flex-wrap items-end gap-3">
  <div><label class="label" for="jahr">Reiseende im Jahr</label><select class="select w-40" id="jahr" name="jahr"><?= optionen($jahre, $jahr) ?></select></div>
  <div><label class="label" for="status">Stand</label><select class="select w-44" id="status" name="status"><?= optionen(['' => 'Alle'] + Reisen::STATUS, $status) ?></select></div>
  <button class="btn btn-rand">Anzeigen</button>
</form>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Noch keine Reise in dieser Auswahl. Mit „Neue Reise“ erfasst du Anlass, Zeiten und Belege.</div></div>
  <?php else: ?>
    <ul class="divide-y divide-linie">
      <?php foreach ($liste as $r):
          $s = ReiseRechner::summen($reisen->posten((int)$r['id']), (int)$r['vorschuss_cent']); ?>
        <li>
          <a class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-inherit no-underline hover:bg-papier/60" href="<?= e(url('reisekosten/reise.php', ['id' => $r['id']])) ?>">
            <span class="min-w-0 flex-1 basis-56">
              <span class="block font-medium text-tinte"><?= e($r['anlass']) ?>, <?= e($r['ziel']) ?></span>
              <span class="block text-sm text-leise"><?= e(rkZeitraum($r)) ?><?= $istAdmin ? ', ' . e($r['person_name']) : '' ?><?= $r['nummer'] !== null ? ', ' . e($r['nummer']) : '' ?></span>
            </span>
            <?= rkStatus((string)$r['status']) ?>
            <span class="ml-auto w-28 whitespace-nowrap text-right font-medium tabular-nums text-tinte"><?= geld($s['gesamt']) ?></span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php if ($istAdmin): ?>
<form method="get" action="<?= e(url('reisekosten/export.php')) ?>" class="karte mt-5">
  <div class="karte-inhalt flex flex-wrap items-end gap-3">
    <div class="min-w-0 flex-1 basis-60"><h2 class="karte-titel">Liste für das Steuerbüro</h2><p class="text-sm text-leise">CSV mit allen eingereichten und freigegebenen Abrechnungen nach Reiseende.</p></div>
    <div><label class="label" for="von">Von</label><input class="input" type="date" id="von" name="von" value="<?= (int)($jahr ?: date('Y')) ?>-01-01" required></div>
    <div><label class="label" for="bis">Bis</label><input class="input" type="date" id="bis" name="bis" value="<?= (int)($jahr ?: date('Y')) ?>-12-31" required></div>
    <button class="btn btn-rand">CSV herunterladen</button>
  </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
