<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$p = (new ControllingProjekt(db(), $ich['org_id']))->prognose();
$kennzahl = fn(?float $w) => $w === null ? '–' : number_format($w, 2, ',', '');
if (isset($_GET['csv'])) {
    ctlCsv('endkostenprognose-' . date('Y-m-d'), ['Kürzel', 'Projekt', 'Fortschritt %', 'Plankosten', 'Fertigstellungswert', 'Ist-Kosten', 'Erwartete Endkosten', 'Abweichung', 'Kostenindex', 'Soll-Fortschritt %', 'Terminindex'],
        array_map(fn($z) => [$z['kuerzel'], $z['name'], $z['fortschritt'], Geld::format($z['bac']), Geld::format($z['ev']), Geld::format($z['ist']),
            $z['eac'] === null ? '' : Geld::format($z['eac']), $z['abweichung'] === null ? '' : Geld::format($z['abweichung']), $z['cpi'] === null ? '' : $kennzahl($z['cpi']),
            $z['soll_fortschritt'] ?? '', $z['spi'] === null ? '' : $kennzahl($z['spi'])], $p['zeilen']));
}

$titel = 'Endkostenprognose';
$app = 'projektcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'prognose';
$kopfAktionen = ctlWahl(null, null, true);
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($p['zeilen'] === []): ?><div class="leer mb-5">Für eine Prognose braucht ein laufendes Projekt Planwerte (Nachkalkulation → Plan) oder ein Budget.</div>
<?php else: ?>
<section class="karte mb-5">
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Projekt</th><th class="zahl">Fortschritt</th><th class="zahl">Plankosten</th><th class="zahl">Ist-Kosten</th><th class="zahl">Erwartete Endkosten</th><th class="zahl">Abweichung</th><th class="zahl">Kostenindex</th><th class="zahl">Terminindex</th></tr></thead>
    <tbody><?php foreach ($p['zeilen'] as $z): ?>
      <tr><td><a class="text-tinte underline" href="<?= e(url('projekte/ansehen.php', ['id' => $z['id']])) ?>"><?= e(trim($z['kuerzel'] . ' ' . $z['name'])) ?></a>
          <?php if ($z['warnung']): ?> <span class="badge badge-minus">Kostenwarnung</span><?php endif; ?>
          <?php if ($z['stundenquote'] !== null): ?><br><span class="text-xs text-leise"><?= $z['stundenquote'] ?> % der Planstunden verbraucht</span><?php endif; ?></td>
        <td class="zahl"><?= $z['fortschritt'] ?> %<?php if ($z['soll_fortschritt'] !== null): ?><br><span class="text-xs text-leise">Soll <?= $z['soll_fortschritt'] ?> %</span><?php endif; ?></td>
        <td class="zahl"><?= e(ctlEuro($z['bac'])) ?><?php if ($z['aus_budget']): ?><br><span class="text-xs text-leise">aus dem Budget</span><?php endif; ?></td>
        <td class="zahl"><?= e(ctlEuro($z['ist'])) ?></td>
        <td class="zahl"><?= $z['eac'] === null ? '–' : e(ctlEuro($z['eac'])) ?></td>
        <td class="zahl"><?= $z['abweichung'] === null ? '–' : ctlAbweichung($z['abweichung'], $z['abweichung'] <= 0) ?></td>
        <td class="zahl"><?= $kennzahl($z['cpi']) ?></td><td class="zahl"><?= $kennzahl($z['spi']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <div class="karte-inhalt"><p class="hilfe">Erwartete Endkosten = Ist-Kosten ÷ Fortschritt. Kostenindex = Fertigstellungswert ÷ Ist-Kosten; Terminindex = Fortschritt ÷ zeitlich erwarteter Fortschritt. Werte unter 1 bedeuten teurer bzw. später als geplant. Die Aussage ist so gut wie der gepflegte Fortschritt.</p></div>
</section>
<?php endif; ?>
<?php if ($p['ohne'] !== []): ?>
<section class="karte">
  <div class="karte-kopf"><h2 class="karte-titel">Ohne Plankosten und Budget</h2></div>
  <div class="overflow-x-auto"><table class="tabelle"><thead><tr><th>Projekt</th><th class="zahl">Ist-Kosten</th></tr></thead>
    <tbody><?php foreach ($p['ohne'] as $z): ?><tr><td><a class="text-tinte underline" href="<?= e(url('projekte/ansehen.php', ['id' => $z['id']])) ?>"><?= e($z['name']) ?></a></td><td class="zahl"><?= e(ctlEuro($z['ist'])) ?></td></tr><?php endforeach; ?></tbody>
  </table></div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
