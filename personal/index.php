<?php
declare(strict_types=1);
// App „Personal“: Administratoren sehen die Mitarbeiterliste mit Kennzahlen und Fristen, Mitglieder ihren eigenen Bereich.
require __DIR__ . '/_personal.php';
if (!$istAdmin) {
    require __DIR__ . '/_mein-inhalt.php';
    return;
}
$nur = in_array($_GET['nur'] ?? 'aktiv', ['aktiv', 'ausgetreten', 'alle'], true) ? (string)($_GET['nur'] ?? 'aktiv') : 'aktiv';
$abteilung = trim((string)($_GET['abteilung'] ?? ''));
$alle = $pers->mitarbeiterListe($nur === 'alle' ? '' : $nur);
$abteilungen = array_values(array_unique(array_filter(array_column($pers->mitarbeiterListe(''), 'abteilung'))));
sort($abteilungen);
$liste = $abteilung !== '' ? array_values(array_filter($alle, fn($m) => $m['abteilung'] === $abteilung)) : $alle;
$aktive = $pers->mitarbeiterListe('aktiv');
$offen = $pers->abwesenheiten(0, 'beantragt');
$heuteWeg = $pers->abwesendAm(date('Y-m-d'));
$fristen = $pers->fristen();
$jahr = (int)date('Y');

$titel = 'Personal';
$unter = 'mitarbeiter';
$exportFilter = ['nur' => $nur === 'alle' ? '' : $nur, 'abteilung' => $abteilung];
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('personal/export.php', $exportFilter)) . '">CSV-Export</a>'
    . '<a class="btn btn-rand" href="' . e(url('personal/export.php', ['format' => 'pdf'] + $exportFilter)) . '">PDF-Export</a>'
    . '<a class="btn btn-rand" href="' . e(url('personal/import.php')) . '">Liste importieren</a>'
    . '<a class="btn btn-primaer" href="' . e(url('personal/mitarbeiter.php')) . '">Neuer Mitarbeiter</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte mb-5 grid gap-px overflow-hidden bg-linie sm:grid-cols-2 lg:grid-cols-4">
  <div class="bg-flaeche p-5">
    <p class="text-sm text-leise">Mitarbeiter</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= count($aktive) ?></p>
    <p class="mt-1 text-xs text-leise">aktiv beschäftigt</p>
  </div>
  <a class="block bg-flaeche p-5 no-underline hover:bg-papier" href="<?= e(url('personal/abwesenheiten.php')) ?>#antraege">
    <p class="text-sm text-leise">Offene Anträge</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight <?= $offen !== [] ? 'text-warn' : 'text-tinte' ?>"><?= count($offen) ?></p>
    <p class="mt-1 text-xs text-leise"><?= $offen !== [] ? 'warten auf eure Entscheidung' : 'nichts zu entscheiden' ?></p>
  </a>
  <div class="bg-flaeche p-5">
    <p class="text-sm text-leise">Heute abwesend</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= count($heuteWeg) ?></p>
    <p class="mt-1 truncate text-xs text-leise"><?= $heuteWeg !== [] ? e(implode(', ', array_map(fn($x) => Personal::name($x[0]), $heuteWeg))) : 'alle da' ?></p>
  </div>
  <div class="bg-flaeche p-5">
    <p class="text-sm text-leise">Fristen</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= count($fristen) ?></p>
    <p class="mt-1 text-xs text-leise">in den nächsten <?= (int)$pers->einstellungen()['frist_tage'] ?> Tagen</p>
  </div>
</section>
<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
  <div>
    <form method="get" class="mb-4 flex flex-wrap items-end gap-3">
      <div><label class="label" for="nur">Anzeigen</label><select class="select w-44" id="nur" name="nur" data-auto-absenden><?= optionen(['aktiv' => 'Aktive', 'ausgetreten' => 'Ausgetretene', 'alle' => 'Alle'], $nur) ?></select></div>
      <?php if ($abteilungen !== []): ?>
        <div><label class="label" for="abteilung">Abteilung</label><select class="select w-48" id="abteilung" name="abteilung" data-auto-absenden><?= optionen(['' => 'Alle Abteilungen'] + array_combine($abteilungen, $abteilungen), $abteilung) ?></select></div>
      <?php endif; ?>
      <noscript><button class="btn btn-rand">Anzeigen</button></noscript>
    </form>
    <section class="karte">
      <?php if ($liste === []): ?>
        <div class="p-5"><div class="leer"><?= $alle === [] && $nur === 'aktiv' ? 'Noch keine Mitarbeiter. Legt mit „Neuer Mitarbeiter“ den ersten an.' : 'Keine Mitarbeiter für diese Auswahl.' ?></div></div>
      <?php else: ?>
        <div class="overflow-x-auto"><table class="tabelle">
          <thead><tr><th>Nr.</th><th>Name</th><th>Abteilung</th><th>Vertrag</th><th>Eintritt</th><th class="text-right">Urlaub <?= $jahr ?></th><th>Zugang</th></tr></thead>
          <tbody>
          <?php foreach ($liste as $m): $link = url('personal/mitarbeiter.php', ['id' => $m['id']]); $konto = $pers->urlaubskonto($m, $jahr); ?>
            <tr data-href="<?= e($link) ?>" class="cursor-pointer">
              <td class="tabular-nums text-leise"><?= e($m['personalnummer']) ?></td>
              <td class="min-w-44"><a class="font-medium text-tinte no-underline hover:underline" href="<?= e($link) ?>"><?= e(Personal::name($m)) ?></a>
                <?php if ($m['position'] !== ''): ?><span class="block text-xs text-leise"><?= e($m['position']) ?></span><?php endif; ?></td>
              <td><?= $m['abteilung'] !== '' ? e($m['abteilung']) : '<span class="text-leise">–</span>' ?></td>
              <td class="whitespace-nowrap"><?= e(Personal::VERTRAGSARTEN[$m['vertragsart']]) ?>
                <?php if ($m['vertrag_bis'] !== null): ?><span class="block text-xs text-leise">bis <?= e(datumDe($m['vertrag_bis'])) ?></span><?php endif; ?></td>
              <td class="whitespace-nowrap tabular-nums"><?= e(datumDe($m['eintritt'])) ?>
                <?php if ($m['austritt'] !== null): ?><span class="block text-xs text-leise">Austritt <?= e(datumDe($m['austritt'])) ?></span><?php endif; ?></td>
              <td class="whitespace-nowrap text-right tabular-nums" title="Rest ohne offene Anträge"><?= e(str_replace('.', ',', (string)$konto['verfuegbar'])) ?> / <?= e(str_replace('.', ',', (string)$konto['anspruch'])) ?></td>
              <td><?= $m['benutzer_id'] !== null ? '<span class="badge badge-akzent">verknüpft</span>' : '<span class="text-leise">–</span>' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>
  </div>
  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Anstehende Fristen</h2></div>
    <?php if ($fristen === []): ?>
      <div class="karte-inhalt text-sm text-leise">Keine Fristen in den nächsten <?= (int)$pers->einstellungen()['frist_tage'] ?> Tagen.</div>
    <?php else: ?>
      <ul class="divide-y divide-linie">
        <?php foreach ($fristen as $f): ?>
          <li class="px-5 py-3 text-sm">
            <span class="flex items-baseline justify-between gap-3"><a href="<?= e(url('personal/mitarbeiter.php', ['id' => $f['mitarbeiter_id']])) ?>" class="font-medium"><?= e($f['text']) ?></a>
              <span class="shrink-0 tabular-nums text-xs text-leise"><?= e(datumDe($f['datum'])) ?></span></span>
            <span class="text-xs text-leise"><?= e($f['art']) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
