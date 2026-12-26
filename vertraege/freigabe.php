<?php
declare(strict_types=1);
// Warteschlange: Verträge, die Mitglieder ins Archiv geben möchten.
require __DIR__ . '/../includes/bootstrap.php';
$ich = adminPflicht();
$ablage = new VertragArchiv(db(), $ich['org_id'], (int)$ich['benutzer_id']);

if (istPost()) {
    csrfPruefen();
    require __DIR__ . '/_archivieren.php';
    archivAktion($ablage, (int)($_POST['id'] ?? 0), (string)($_POST['archiv'] ?? ''), (string)($_POST['stand'] ?? ''));
    umleiten('vertraege/freigabe.php');
}

$aktiv = $ablage->aktiv();
$offen = $aktiv ? $ablage->offene() : [];
$titel = 'Freigabe fürs Archiv';
$app = 'vertraege';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('vertraege/index.php')) . '">Zur Liste</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte max-w-4xl">
  <?php if ($offen === []): ?>
    <div class="p-5"><div class="leer"><?= $aktiv ? 'Keine offenen Anfragen.' : 'Die App „Archiv“ ist nicht freigeschaltet.' ?></div></div>
  <?php else: ?>
    <ul class="divide-y divide-linie">
      <?php foreach ($offen as $v): ?>
        <li class="karte-inhalt flex flex-wrap items-center gap-x-6 gap-y-3">
          <div class="min-w-0 flex-1 basis-64">
            <a class="break-words font-medium text-tinte underline" href="<?= e(url('vertraege/ansehen.php', ['id' => $v['id']])) ?>"><?= e($v['titel']) ?></a>
            <p class="text-sm text-leise"><?= e($v['firmenname']) ?> · angefragt am <?= e(date('d.m.Y', strtotime($v['archiv_angefragt_am']))) ?> von <?= e((string)($v['anfrage_name'] ?? 'gelöschtem Benutzer')) ?></p>
          </div>
          <form method="post" class="flex flex-wrap gap-2">
            <?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$v['id'] ?>"><input type="hidden" name="stand" value="<?= e($ablage->stand($v)) ?>">
            <button class="btn btn-rand" name="archiv" value="verwerfen">Anfrage verwerfen</button>
            <button class="btn btn-primaer" name="archiv" value="archivieren">Ins Archiv</button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
