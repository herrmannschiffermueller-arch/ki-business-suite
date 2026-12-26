<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$jahre = new DpJahre(db(), $orgId);
$jahrDs = dpJahr($jahre);
$titel = 'Bilanz';
$unter = 'bilanz';
if ($jahrDs) {
    $kopfAktionen = jahrAuswahl(array_column($jahre->liste(), 'jahr'), (int)$jahrDs['jahr']) . '<button type="button" class="btn btn-rand" data-drucken>Drucken</button>';
}
require __DIR__ . '/../includes/kopf.php';
if (!$jahrDs) {
    echo '<div class="leer">Noch kein Geschäftsjahr angelegt.</div>';
} else {
    $b = (new DpAuswertung(db(), $orgId))->bilanz((int)$jahrDs['id']); ?>
  <?php if ($b['differenz'] !== 0): ?><div class="hinweis hinweis-info mb-5">Aktiva und Passiva weichen um <?= geld($b['differenz']) ?> ab. <?= anfangsbestaendeHinweis((int)$jahrDs['jahr']) ?></div><?php endif; ?>
  <p class="mb-4 text-sm text-leise">Stichtag <?= datumDe($jahrDs['bis']) ?></p>
  <div class="grid gap-6 lg:grid-cols-2">
    <?php foreach (['aktiva' => 'Aktiva', 'passiva' => 'Passiva'] as $seite => $name): ?>
      <section class="karte"><div class="karte-kopf"><h2 class="karte-titel"><?= $name ?></h2></div><table class="tabelle">
        <?php foreach ($b[$seite] as $gr): ?>
          <tbody>
            <tr><td class="font-semibold text-tinte"><?= e($gr['titel']) ?></td><td class="zahl font-semibold text-tinte"><?= geld($gr['summe']) ?></td></tr>
            <?php foreach ($gr['konten'] as $k): ?><tr><td class="pl-8 text-leise"><?= e(trim($k['nummer'] . ' ' . $k['bezeichnung'])) ?></td><td class="zahl text-leise"><?= geld($k['betrag']) ?></td></tr><?php endforeach; ?>
          </tbody>
        <?php endforeach; ?>
        <tbody><tr class="summe"><td>Summe <?= $name ?></td><td class="zahl"><?= geld($b[$seite . '_summe']) ?></td></tr></tbody>
      </table></section>
    <?php endforeach; ?>
  </div>
<?php }
require __DIR__ . '/../includes/fuss.php';
