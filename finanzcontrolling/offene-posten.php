<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$op = appAn('rechnungen') ? (new ControllingFinanz(db(), $ich['org']))->offenePosten() : null;
if ($op !== null && isset($_GET['csv'])) {
    $zeilen = [];
    foreach ($op['kunden'] as $k) {
        foreach ($k['rechnungen'] as $r) {
            $zeilen[] = [$k['name'], $r['nummer'], datumDe($r['faellig']), Geld::format($r['betrag']), $r['tage']];
        }
    }
    ctlCsv('offene-posten-' . date('Y-m-d'), ['Kunde', 'Rechnung', 'Fällig am', 'Betrag brutto', 'Tage überfällig'], $zeilen);
}

$titel = 'Offene Posten';
$app = 'finanzcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'posten';
$kopfAktionen = $op !== null ? ctlWahl(null, null, true) : '';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($op === null): ?>
  <div class="leer">Für die offenen Posten brauchst du Zugriff auf die Rechnungen.</div>
<?php else: $max = max(1, ...array_values($op['stufen'])); ?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Offen (brutto)', ctlEuro($op['summe'])) ?>
  <?= ctlKachel('Davon überfällig', ctlEuro($op['ueberfaellig']), $op['summe'] > 0 ? e(ctlProzent(round($op['ueberfaellig'] * 100 / $op['summe'], 1))) . ' der offenen Posten' : '') ?>
  <?= ctlKachel('Zahlungsdauer', $op['zahlungsdauer'] === null ? '–' : $op['zahlungsdauer'] . ' Tage', 'Mittel vom Rechnungsdatum bis zur Zahlung, letzte 12 Monate') ?>
  <?= ctlKachel('Verzug', $op['verzug'] === null ? '–' : $op['verzug'] . ' Tage', 'Mittel nach Fälligkeit, ' . $op['bezahlt_anzahl'] . ' bezahlte Rechnungen') ?>
</div>
<div class="grid gap-5 xl:grid-cols-3">
  <section class="karte"><div class="karte-inhalt">
    <h2 class="mb-3 text-base font-semibold text-tinte">Altersstruktur</h2>
    <ul class="grid gap-2 text-sm">
      <?php foreach ($op['stufen'] as $name => $betrag): ?>
        <li class="grid grid-cols-[7rem_1fr_7rem] items-center gap-2">
          <span class="text-leise"><?= e($name) ?></span>
          <span class="h-2.5 rounded-full bg-papier" aria-hidden="true"><span class="block h-2.5 rounded-full" style="width: <?= (int)round($betrag * 100 / $max) ?>%; background: <?= Diagramm::FARBE_EIN ?>"></span></span>
          <span class="zahl"><?= e(ctlEuro($betrag)) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </div></section>
  <section class="karte xl:col-span-2">
    <div class="karte-kopf"><h2 class="karte-titel">Je Kunde</h2></div>
    <?php if ($op['kunden'] === []): ?><div class="karte-inhalt"><p class="text-sm text-leise">Keine offenen Rechnungen.</p></div>
    <?php else: ?><div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Kunde</th><th class="zahl">Offen</th><th class="zahl">Überfällig</th><th class="zahl">Längster Verzug</th></tr></thead>
      <tbody><?php foreach ($op['kunden'] as $k): ?>
        <tr><td><span class="text-tinte"><?= e($k['name']) ?></span>
            <details class="text-xs text-leise"><summary class="cursor-pointer"><?= $k['anzahl'] ?> Rechnung<?= $k['anzahl'] === 1 ? '' : 'en' ?></summary>
              <ul class="mt-1 grid gap-0.5"><?php foreach ($k['rechnungen'] as $r): ?><li><a class="underline" href="<?= e(url('rechnungen/ansehen.php', ['id' => $r['id']])) ?>"><?= e($r['nummer']) ?></a>, fällig <?= e(datumDe($r['faellig'])) ?>, <?= e(ctlEuro($r['betrag'])) ?></li><?php endforeach; ?></ul></details></td>
          <td class="zahl"><?= e(ctlEuro($k['offen'])) ?></td>
          <td class="zahl"><?= $k['ueberfaellig'] > 0 ? '<span class="badge badge-minus">' . e(ctlEuro($k['ueberfaellig'])) . '</span>' : '–' ?></td>
          <td class="zahl"><?= $k['max_tage'] > 0 ? $k['max_tage'] . ' Tage' : '–' ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
  </section>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
