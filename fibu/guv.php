<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$jahre = new DpJahre(db(), $orgId);
$jahrDs = dpJahr($jahre);
$titel = 'Gewinn- und Verlustrechnung';
$unter = 'guv';
if ($jahrDs) {
    $kopfAktionen = jahrAuswahl(array_column($jahre->liste(), 'jahr'), (int)$jahrDs['jahr']) . '<button type="button" class="btn btn-rand" data-drucken>Drucken</button>';
}
require __DIR__ . '/../includes/kopf.php';
if (!$jahrDs) {
    echo '<div class="leer">Noch kein Geschäftsjahr angelegt.</div>';
} else {
    $g = (new DpAuswertung(db(), $orgId))->guv((int)$jahrDs['id']); ?>
  <section class="karte max-w-3xl"><table class="tabelle">
    <?php foreach ($g['gruppen'] as $gr): if ($gr['summe'] === 0 && $gr['konten'] === []) continue; ?>
      <tbody>
        <tr><td class="pt-4 font-semibold text-tinte"><?= e($gr['titel']) ?></td><td class="zahl pt-4 font-semibold text-tinte"><?= ($gr['art'] === 'aufwand' ? '− ' : '') . geld($gr['summe']) ?></td></tr>
        <?php foreach ($gr['konten'] as $k): ?><tr><td class="pl-8 text-leise"><?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?></td><td class="zahl text-leise"><?= geld($k['betrag']) ?></td></tr><?php endforeach; ?>
      </tbody>
    <?php endforeach; ?>
    <tbody><tr class="summe"><td>Jahres<?= $g['ergebnis'] >= 0 ? 'überschuss' : 'fehlbetrag' ?></td><td class="zahl <?= $g['ergebnis'] >= 0 ? 'text-plus' : 'text-minus' ?>"><?= geld($g['ergebnis']) ?></td></tr></tbody>
  </table></section>
<?php }
require __DIR__ . '/../includes/fuss.php';
