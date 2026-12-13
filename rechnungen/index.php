<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$rech = new Rechnungen(db(), $ich['org_id']);

$status = (string)($_GET['status'] ?? '');
$suche = trim((string)($_GET['suche'] ?? ''));
$liste = $rech->liste($status, $suche);
$kz = $rech->kennzahlen();

$titel = 'Rechnungen';
$app = 'rechnungen';
$unterNav = [['Alle', 'rechnungen/index.php', ''], ['Entwürfe', 'rechnungen/index.php?status=entwurf', 'entwurf'], ['Offen', 'rechnungen/index.php?status=offen', 'offen'],
    ['Überfällig', 'rechnungen/index.php?status=ueberfaellig', 'ueberfaellig'], ['Bezahlt', 'rechnungen/index.php?status=bezahlt', 'bezahlt'], ['Storniert', 'rechnungen/index.php?status=storniert', 'storniert']];
$unter = $status;
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('rechnungen/bearbeiten.php')) . '">Neue Rechnung</a>';
require __DIR__ . '/../includes/kopf.php';
$fehlt = $rech->fehlendeAngaben();
?>
<?php if ($fehlt !== []): ?>
  <div class="hinweis hinweis-info mb-5">Damit Rechnungen gestellt werden können, fehlen noch Angaben deiner Organisation: <?= e(implode(', ', $fehlt)) ?>. <a class="underline" href="<?= e(url('einstellungen/organisation.php')) ?>">Jetzt ergänzen</a></div>
<?php endif; ?>
<div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <div class="karte p-5"><p class="text-sm text-leise">Offen</p><p class="mt-1 font-kopf text-2xl font-semibold text-tinte"><?= geld($kz['offen_summe']) ?></p><p class="mt-1 text-xs text-leise"><?= $kz['offen_anzahl'] ?> Rechnungen</p></div>
  <div class="karte p-5"><p class="text-sm text-leise">Überfällig</p><p class="mt-1 font-kopf text-2xl font-semibold <?= $kz['ueberfaellig_summe'] > 0 ? 'text-minus' : 'text-tinte' ?>"><?= geld($kz['ueberfaellig_summe']) ?></p><p class="mt-1 text-xs text-leise"><?= $kz['ueberfaellig_anzahl'] ?> Rechnungen</p></div>
  <div class="karte p-5"><p class="text-sm text-leise">Umsatz <?= date('Y') ?></p><p class="mt-1 font-kopf text-2xl font-semibold text-tinte"><?= geld($kz['umsatz_jahr']) ?></p><p class="mt-1 text-xs text-leise">netto, gestellte Rechnungen</p></div>
  <div class="karte p-5"><p class="text-sm text-leise">Entwürfe</p><p class="mt-1 font-kopf text-2xl font-semibold text-tinte"><?= $kz['entwuerfe'] ?></p><p class="mt-1 text-xs text-leise">noch nicht gestellt</p></div>
</div>
<form method="get" class="mb-4 flex gap-2"><input type="hidden" name="status" value="<?= e($status) ?>"><input class="input max-w-sm" name="suche" value="<?= e($suche) ?>" placeholder="Nummer, Empfänger oder Betreff"><button class="btn btn-rand">Suchen</button></form>
<section class="karte">
  <?php if ($liste === []): ?><div class="p-5"><div class="leer">Keine Rechnungen gefunden.</div></div><?php else: ?>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Nummer</th><th>Empfänger</th><th>Betreff</th><th>Datum</th><th>Fällig</th><th class="zahl">Brutto</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($liste as $r): $gutschrift = $r['art'] === 'gutschrift'; $ueber = !$gutschrift && $r['status'] === 'offen' && $r['faellig_am'] < date('Y-m-d'); ?>
      <tr data-href="<?= e(url('rechnungen/ansehen.php', ['id' => $r['id']])) ?>" class="cursor-pointer">
        <td class="whitespace-nowrap font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('rechnungen/ansehen.php', ['id' => $r['id']])) ?>"><?= e($r['nummer'] ?? 'Entwurf') ?></a><?php if ($gutschrift): ?> <span class="badge">Gutschrift</span><?php endif; ?></td>
        <td><?= e(strtok($r['empfaenger'], "\n")) ?></td>
        <td class="text-leise"><?= e(kurz($r['betreff'], 50)) ?></td>
        <td class="whitespace-nowrap"><?= datumDe($r['datum']) ?></td>
        <td class="whitespace-nowrap <?= $ueber ? 'font-medium text-minus' : '' ?>"><?= datumDe($r['faellig_am']) ?></td>
        <td class="zahl font-medium"><?= geldDb($r['brutto']) ?></td>
        <td><span class="badge <?= ['bezahlt' => 'badge-plus', 'storniert' => 'badge-minus', 'offen' => $ueber ? 'badge-warn' : 'badge-akzent'][$r['status']] ?? '' ?>"><?= $ueber ? 'überfällig' : e(Rechnungen::statusText($r)) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
