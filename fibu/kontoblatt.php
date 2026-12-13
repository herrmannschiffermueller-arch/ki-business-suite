<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$jahre = new DpJahre(db(), $orgId);
$konten = new DpKonten(db(), $orgId);
$jahrDs = dpJahr($jahre);
$eingabe = trim((string)($_GET['konto'] ?? ''));
$konto = $eingabe !== '' ? $konten->nachNummer(DpKonten::nummerAusText($eingabe) ?? $eingabe) : null;

$titel = $konto ? 'Kontoblatt ' . $konto['nummer'] : 'Kontoblatt';
$unter = 'kontoblatt';
require __DIR__ . '/../includes/kopf.php';
?>
<datalist id="konten-liste"><?php foreach ($konten->liste() as $k): ?><option value="<?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?>"></option><?php endforeach; ?></datalist>
<form method="get" class="mb-5 flex flex-wrap items-end gap-3">
  <div class="min-w-72 flex-1"><label class="label" for="konto">Konto</label><input class="input" id="konto" name="konto" list="konten-liste" value="<?= e($konto ? $konto['nummer'] . ' ' . $konto['bezeichnung'] : $eingabe) ?>" placeholder="z. B. <?= e(Kontenrahmen::konto($kontenrahmen, 'bank')) ?> Bank" autocomplete="off"></div>
  <?php if ($jahrDs): ?><div><label class="label" for="jahr">Jahr</label><select class="select w-28" id="jahr" name="jahr"><?php foreach ($jahre->liste() as $j): ?><option <?= $j['id'] === $jahrDs['id'] ? 'selected' : '' ?>><?= (int)$j['jahr'] ?></option><?php endforeach; ?></select></div><?php endif; ?>
  <button class="btn btn-primaer">Anzeigen</button>
</form>
<?php if ($eingabe !== '' && $konto === null): ?>
  <div class="hinweis hinweis-fehler">Das Konto „<?= e($eingabe) ?>“ gibt es nicht.</div>
<?php elseif ($konto && $jahrDs): $blatt = (new DpAuswertung(db(), $orgId))->kontoblatt((int)$konto['id'], (int)$jahrDs['id']); ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel"><?= e($konto['nummer'] . ' ' . $konto['bezeichnung']) ?></h2><span class="badge"><?= e($konto['art']) ?></span></div>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Datum</th><th>Beleg</th><th>Text</th><th class="zahl">Soll</th><th class="zahl">Haben</th><th class="zahl">Saldo</th></tr></thead>
      <tbody>
      <?php if ($blatt['zeilen'] === []): ?><tr><td colspan="6" class="text-leise">Keine Buchungen auf diesem Konto in <?= (int)$jahrDs['jahr'] ?>.</td></tr><?php endif; ?>
      <?php foreach ($blatt['zeilen'] as $z): ?>
        <tr><td><?= datumDe($z['datum']) ?></td><td class="text-leise"><?= e($z['belegnummer']) ?></td><td><?= e($z['text']) ?></td><td class="zahl"><?= $z['soll'] ? geld($z['soll'], false) : '' ?></td><td class="zahl"><?= $z['haben'] ? geld($z['haben'], false) : '' ?></td><td class="zahl"><?= geld($z['saldo'], false) ?></td></tr>
      <?php endforeach; ?>
      <tr class="summe"><td colspan="3">Summen</td><td class="zahl"><?= geld($blatt['soll'], false) ?></td><td class="zahl"><?= geld($blatt['haben'], false) ?></td><td class="zahl"><?= geld($blatt['saldo'], false) ?></td></tr>
      </tbody>
    </table></div>
  </section>
<?php endif;
require __DIR__ . '/../includes/fuss.php';
