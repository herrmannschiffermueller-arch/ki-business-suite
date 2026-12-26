<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('euer');

$euer = new Euer(db(), $orgId);
if (istPost()) {
    csrfPruefen();
    try {
        $sid = $euer->stornieren((int)($_POST['storno'] ?? 0));
        flash('Storniert. Gegenbuchung ' . $euer->buchung($sid)['belegnummer'] . ' angelegt.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/buchungen.php', ['jahr' => fibuJahr()]);
}

$jahr = fibuJahr();
$typ = (string)($_GET['typ'] ?? '');
$suche = trim((string)($_GET['suche'] ?? ''));
$liste = $euer->liste($jahr, $typ, $suche);
$belegAnzahl = $fibuArchiv?->anzahlJeBezug('euer_buchung') ?? [];
$dauerMarken = Dauerbuchungen::marken(db(), $orgId, 'euer', array_column($liste, 'id'));
$titel = 'Buchungen';
$unter = 'buchungen';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('fibu/umbuchen.php')) . '">Umbuchen</a><a class="btn btn-rand" href="' . e(url('fibu/import.php')) . '">Import</a><a class="btn btn-rand" href="' . e(url('fibu/export.php', ['jahr' => $jahr])) . '">CSV-Export</a><a class="btn btn-primaer" href="' . e(url('fibu/buchen.php')) . '">Neue Buchung</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<form method="get" class="mb-4 flex flex-wrap items-end gap-3">
  <div><label class="label" for="jahr">Jahr</label><select class="select w-28" id="jahr" name="jahr" data-auto-absenden><?php foreach (euerJahre($orgId) as $j): ?><option <?= $j === $jahr ? 'selected' : '' ?>><?= $j ?></option><?php endforeach; ?></select></div>
  <div><label class="label" for="typ">Art</label><select class="select w-36" id="typ" name="typ" data-auto-absenden><?= optionen(['' => 'Alle', 'einnahme' => 'Einnahmen', 'ausgabe' => 'Ausgaben'], $typ) ?></select></div>
  <div class="min-w-56 flex-1"><label class="label" for="suche">Suche</label><input class="input" id="suche" name="suche" value="<?= e($suche) ?>" placeholder="Text, Beleg oder Kategorie"></div>
  <button class="btn btn-rand">Filtern</button>
</form>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Keine Buchungen gefunden.</div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Datum</th><th>Beleg</th><th>Text</th><th>Kategorie</th><th>Konto</th><th class="zahl">Netto</th><th class="zahl">USt</th><th class="zahl">Brutto</th><th></th></tr></thead>
      <tbody>
      <?php $summe = 0; foreach ($liste as $b): $v = $b['typ'] === 'einnahme' ? 1 : -1; $summe += $v * Geld::ausDb($b['brutto']); ?>
        <tr class="<?= $b['storniert'] ? 'storniert' : '' ?>">
          <td class="whitespace-nowrap"><?= datumDe($b['datum']) ?></td>
          <td class="whitespace-nowrap text-leise"><?= e($b['belegnummer']) ?><?= isset($dauerMarken[(int)$b['id']]) ? ' <a class="badge no-underline" href="' . e(url('fibu/dauerbuchung.php', ['id' => $dauerMarken[(int)$b['id']]])) . '" title="Aus einer Dauerbuchung">Dauerbuchung</a>' : '' ?><?= fibuBelegLink($fibuArchiv, $belegAnzahl, 'euer_buchung', (int)$b['id']) ?></td>
          <td><?= e($b['text']) ?><?= $b['rechnung_id'] && appAn('rechnungen') ? ' <a class="badge no-underline" href="' . e(url('rechnungen/ansehen.php', ['id' => $b['rechnung_id']])) . '">Rechnung</a>' : '' ?></td>
          <td class="text-leise"><?= e($b['kategorie']) ?></td>
          <td class="text-leise"><?= e($b['konto']) ?></td>
          <td class="zahl"><?= geld($v * Geld::ausDb($b['netto']), false) ?></td>
          <td class="zahl text-leise"><?= (int)$b['ust_satz'] > 0 ? geld($v * Geld::ausDb($b['ust']), false) : '–' ?></td>
          <td class="zahl font-medium <?= $v < 0 ? 'text-minus' : 'text-plus' ?>"><?= geld($v * Geld::ausDb($b['brutto']), false) ?></td>
          <td class="text-right">
            <?php if (!$b['storniert'] && $b['storno_von_id'] === null): ?>
              <form method="post"><?= csrfFeld() ?><input type="hidden" name="storno" value="<?= (int)$b['id'] ?>"><button class="btn btn-geist btn-klein" data-bestaetigen="Buchung <?= e($b['belegnummer']) ?> stornieren?<?= $b['umbuchung_id'] !== null ? ' Es ist eine Umbuchung: Beide Seiten werden storniert.' : '' ?>">Stornieren</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <tr class="summe"><td colspan="7">Saldo der angezeigten Buchungen</td><td class="zahl"><?= geld($summe, false) ?></td><td></td></tr>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
