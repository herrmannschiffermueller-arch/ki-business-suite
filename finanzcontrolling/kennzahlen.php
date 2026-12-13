<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$cf = new ControllingFinanz(db(), $ich['org']);
$jahr = ctlJahr();
$bis = ctlMonat($jahr);
$k = $cf->kennzahlen($jahr, $bis);
$v = $k['vorjahr'];
$renditeVorjahr = $v['ertrag'] > 0 ? round($v['ergebnis'] * 100 / $v['ertrag'], 1) : null;
if (isset($_GET['csv'])) {
    $zahl = fn(?float $w) => $w === null ? '' : number_format($w, 1, ',', '');
    ctlCsv("kennzahlen-$jahr-bis-$bis", ['Kennzahl', (string)$jahr, (string)($jahr - 1)], [
        ['Ertrag (netto)', Geld::format($k['ertrag']), Geld::format($v['ertrag'])],
        ['Aufwand (netto)', Geld::format($k['aufwand']), Geld::format($v['aufwand'])],
        ['Ergebnis', Geld::format($k['ergebnis']), Geld::format($v['ergebnis'])],
        ['Umsatzrendite %', $zahl($k['rendite']), $zahl($renditeVorjahr)],
        ['Konten heute', Geld::format($k['liquide']), ''],
        ['Reichweite (Monate)', $zahl($k['reichweite']), ''],
        ...array_map(fn($t) => ['Kosten: ' . $t['name'], Geld::format($t['betrag']), ''], $k['top']),
    ]);
}
$vergleich = fn(int $jetzt, int $vorher, bool $hoeherGut): string => 'Vorjahr ' . e(ctlEuro($vorher))
    . ($vorher !== 0 ? ' ' . ctlAbweichung($jetzt - $vorher, $hoeherGut ? $jetzt >= $vorher : $jetzt <= $vorher, round(($jetzt - $vorher) * 100 / abs($vorher), 1)) : '');

$titel = 'Kennzahlen';
$app = 'finanzcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'kennzahlen';
$kopfAktionen = ctlWahl($jahr, $bis, true);
require __DIR__ . '/../includes/kopf.php';
?>
<p class="mb-4 text-sm text-leise">Januar bis <?= e(Ausgaben::MONAT[$bis]) ?> <?= $jahr ?>, netto aus der FIBU, verglichen mit demselben Zeitraum <?= $jahr - 1 ?>.</p>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
  <?= ctlKachel('Ertrag', ctlEuro($k['ertrag']), $vergleich($k['ertrag'], $v['ertrag'], true)) ?>
  <?= ctlKachel('Aufwand', ctlEuro($k['aufwand']), $vergleich($k['aufwand'], $v['aufwand'], false)) ?>
  <?= ctlKachel('Ergebnis', ctlEuro($k['ergebnis']), $vergleich($k['ergebnis'], $v['ergebnis'], true)) ?>
  <?= ctlKachel('Umsatzrendite', ctlProzent($k['rendite']), 'Ergebnis in % vom Ertrag; Vorjahr ' . e(ctlProzent($renditeVorjahr))) ?>
  <?= ctlKachel('Konten heute', ctlEuro($k['liquide'])) ?>
  <?= ctlKachel('Reichweite', $k['reichweite'] === null ? '–' : number_format($k['reichweite'], 1, ',', '.') . ' Monate', 'Kontostand geteilt durch den mittleren Monatsaufwand') ?>
</div>
<div class="grid gap-5 xl:grid-cols-3">
  <section class="karte xl:col-span-2"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Ertrag und Aufwand je Monat</h2>
    <?= Diagramm::monatsBalken($k['monate'], "Ertrag und Aufwand je Monat $jahr", 'Ertrag', 'Aufwand') ?></div></section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Größte Kosten</h2></div>
    <?php if ($k['top'] === []): ?><div class="karte-inhalt"><p class="text-sm text-leise">Noch kein Aufwand gebucht.</p></div>
    <?php else: ?><div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Posten</th><th class="zahl">Betrag</th><th class="zahl">vom Ertrag</th></tr></thead>
      <tbody><?php foreach ($k['top'] as $t): ?><tr><td class="text-tinte"><?= e($t['name']) ?></td><td class="zahl"><?= e(ctlEuro($t['betrag'])) ?></td><td class="zahl"><?= e(ctlProzent($t['anteil'])) ?></td></tr><?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
