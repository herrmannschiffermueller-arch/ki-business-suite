<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$cf = new ControllingFinanz(db(), $ich['org']);
$jahr = ctlJahr();
$bis = ctlMonat($jahr);
$soll = $cf->sollIst($jahr, $bis);
$kz = $cf->kennzahlen($jahr, $bis);
$liq = $cf->liquiditaet($ich['org']);
$tief = $liq['wochen'][0];
foreach ($liq['wochen'] as $w) {
    if ($w['saldo'] < $tief['saldo']) {
        $tief = $w;
    }
}
$op = appAn('rechnungen') ? $cf->offenePosten() : null;
$geplant = array_values(array_filter($soll['zeilen'], fn($z) => $z['geplant']));
$schlecht = array_filter($geplant, fn($z) => !$z['gut']);
usort($schlecht, fn($a, $b) => abs($b['abw']) <=> abs($a['abw']));
$schlecht = array_slice($schlecht, 0, 5);

$titel = 'Finanzcontrolling';
$app = 'finanzcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'uebersicht';
$kopfAktionen = ctlWahl($jahr, $bis);
require __DIR__ . '/../includes/kopf.php';
$s = $soll['summen']['ergebnis'];
?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Ergebnis bis ' . Ausgaben::MONAT[$bis], ctlEuro($kz['ergebnis']),
      $geplant !== [] ? 'Plan ' . e(ctlEuro($s['plan_bis'])) . ' ' . ctlAbweichung($s['ist_bis'] - $s['plan_bis'], $s['ist_bis'] >= $s['plan_bis']) : 'Noch kein Budget für ' . $jahr) ?>
  <?= ctlKachel('Hochrechnung Ergebnis ' . $jahr, $geplant !== [] ? ctlEuro($s['prognose']) : '–', $geplant !== [] ? 'Jahresplan ' . e(ctlEuro($s['plan_jahr'])) : 'Ist bisher plus Plan der restlichen Monate') ?>
  <?= ctlKachel('Tiefster Stand in 13 Wochen', ctlEuro($tief['saldo']), 'heute ' . e(ctlEuro($liq['start'])) . ($tief['warnung'] ? ' <span class="badge badge-minus">unter Mindestbestand</span>' : '')) ?>
  <?= ctlKachel('Überfällige Forderungen', $op !== null ? ctlEuro($op['ueberfaellig']) : '–', $op !== null ? 'von ' . e(ctlEuro($op['summe'])) . ' offen' : 'Kein Zugriff auf Rechnungen') ?>
</div>

<div class="grid gap-5 xl:grid-cols-3">
  <section class="karte xl:col-span-2">
    <div class="karte-kopf"><h2 class="karte-titel">Größte ungünstige Abweichungen</h2></div>
    <?php if ($geplant === []): ?>
      <div class="karte-inhalt"><p class="text-sm text-leise">Für <?= $jahr ?> gibt es noch keine Planwerte. <a class="underline" href="<?= e(url('finanzcontrolling/budget.php', ['jahr' => $jahr])) ?>">Zum Budget</a></p></div>
    <?php elseif ($schlecht === []): ?>
      <div class="karte-inhalt"><p class="text-sm text-leise">Alle geplanten Posten liegen bis <?= e(Ausgaben::MONAT[$bis]) ?> im Plan oder besser.</p></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Posten</th><th class="zahl">Plan</th><th class="zahl">Ist</th><th class="zahl">Abweichung</th></tr></thead>
        <tbody><?php foreach ($schlecht as $z): ?>
          <tr><td class="text-tinte"><?= e($z['name']) ?></td><td class="zahl"><?= e(ctlEuro($z['plan_bis'])) ?></td><td class="zahl"><?= e(ctlEuro($z['ist_bis'])) ?></td><td class="zahl"><?= ctlAbweichung($z['abw'], false, $z['abw_prozent']) ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Auswertungen</h2></div>
    <div class="karte-inhalt grid gap-3 text-sm">
      <p><a class="font-medium text-tinte underline" href="<?= e(url('finanzcontrolling/budget.php', ['jahr' => $jahr])) ?>">Budget und Soll-Ist</a><br><span class="text-leise">Planen, freigeben, vergleichen, hochrechnen</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('finanzcontrolling/liquiditaet.php')) ?>">Liquidität</a><br><span class="text-leise">Vorschau über 13 Wochen</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('finanzcontrolling/kennzahlen.php', ['jahr' => $jahr])) ?>">Kennzahlen</a><br><span class="text-leise">Ergebnis, Rendite, Kosten, Reichweite</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('finanzcontrolling/offene-posten.php')) ?>">Offene Posten</a><br><span class="text-leise">Altersstruktur und Zahlungsverhalten</span></p>
    </div>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
