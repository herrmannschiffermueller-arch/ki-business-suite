<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$jahre = new DpJahre(db(), $orgId);
$jahrDs = dpJahr($jahre);
$titel = 'Summen- und Saldenliste';
$unter = 'susa';
if ($jahrDs) {
    $kopfAktionen = jahrAuswahl(array_column($jahre->liste(), 'jahr'), (int)$jahrDs['jahr']) . '<button type="button" class="btn btn-rand" data-drucken>Drucken</button>';
}
require __DIR__ . '/../includes/kopf.php';
if (!$jahrDs) {
    echo '<div class="leer">Noch kein Geschäftsjahr angelegt.</div>';
} else {
    $s = (new DpAuswertung(db(), $orgId))->susa((int)$jahrDs['id']); ?>
  <section class="karte"><div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Konto</th><th>Bezeichnung</th><th class="zahl">Soll</th><th class="zahl">Haben</th><th class="zahl">Saldo</th></tr></thead>
    <tbody>
    <?php if ($s['zeilen'] === []): ?><tr><td colspan="5" class="text-leise">Keine Buchungen.</td></tr><?php endif; ?>
    <?php foreach ($s['zeilen'] as $z): ?>
      <tr data-href="<?= e(url('fibu/kontoblatt.php', ['konto' => $z['nummer'], 'jahr' => $jahrDs['jahr']])) ?>" class="cursor-pointer">
        <td class="font-medium"><?= e($z['nummer']) ?></td><td><?= e($z['bezeichnung']) ?></td>
        <td class="zahl"><?= geld($z['soll'], false) ?></td><td class="zahl"><?= geld($z['haben'], false) ?></td>
        <td class="zahl"><?= geld(abs($z['saldo']), false) ?> <span class="text-xs text-leise"><?= $z['saldo'] > 0 ? 'S' : ($z['saldo'] < 0 ? 'H' : '') ?></span></td>
      </tr>
    <?php endforeach; ?>
    <tr class="summe"><td colspan="2">Summe</td><td class="zahl"><?= geld($s['soll'], false) ?></td><td class="zahl"><?= geld($s['haben'], false) ?></td><td></td></tr>
    </tbody>
  </table></div></section>
<?php }
require __DIR__ . '/../includes/fuss.php';
