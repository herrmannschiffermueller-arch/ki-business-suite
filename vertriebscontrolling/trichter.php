<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$cv = new ControllingVertrieb(db(), $ich['org_id']);
$jahr = ctlJahr();
$t = $cv->trichter($jahr);
if (isset($_GET['csv'])) {
    ctlCsv("trichter-$jahr", ['Phase', 'Offene Chancen', 'Wert netto', 'Gewichtet', 'Mittlere Verweildauer (Tage)'],
        array_map(fn($p) => [$p['name'], $p['anzahl'], Geld::format($p['wert']), Geld::format($p['gewichtet']), $p['tage'] ?? ''], $t['phasen']));
}
$max = max(1, ...array_column($t['phasen'], 'wert'));

$titel = 'Verkaufstrichter';
$app = 'vertriebscontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'trichter';
$kopfAktionen = ctlWahl($jahr, null, true);
require __DIR__ . '/../includes/kopf.php';
$chancenTabelle = function (array $liste, string $leer, string $spalte, callable $wert): void {
    if ($liste === []) {
        echo '<div class="karte-inhalt"><p class="text-sm text-leise">' . e($leer) . '</p></div>';
        return;
    }
    echo '<div class="overflow-x-auto"><table class="tabelle"><thead><tr><th>Chance</th><th>Phase</th><th class="zahl">Wert</th><th class="zahl">' . e($spalte) . '</th></tr></thead><tbody>';
    foreach ($liste as $c) {
        echo '<tr><td><a class="text-tinte underline" href="' . e(url('crm/ansehen.php', ['id' => $c['id']])) . '">' . e($c['titel']) . '</a><br><span class="text-xs text-leise">'
            . e($wert($c)[1]) . '</span></td><td>' . e(Crm::PHASEN[$c['phase']][0]) . '</td><td class="zahl">' . e(ctlEuro($c['wert'])) . '</td><td class="zahl">' . e($wert($c)[0]) . '</td></tr>';
    }
    echo '</tbody></table></div>';
};
?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Abschlussquote ' . $jahr, ctlProzent($t['quote']), 'nach Anzahl') ?>
  <?= ctlKachel('Quote nach Wert', ctlProzent($t['quote_wert'])) ?>
  <?= ctlKachel('Gewonnen ' . $jahr, ctlEuro($t['gewonnen_wert']), $t['gewonnen'] . ' Chancen') ?>
  <?= ctlKachel('Verloren ' . $jahr, ctlEuro($t['verloren_wert']), $t['verloren'] . ' Chancen') ?>
</div>
<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel">Offene Chancen je Phase</h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Phase</th><th class="zahl">Anzahl</th><th class="w-2/5">Wert</th><th class="zahl">Wert netto</th><th class="zahl">Gewichtet</th><th class="zahl">Verweildauer</th></tr></thead>
    <tbody><?php foreach ($t['phasen'] as $p): ?>
      <tr><td class="text-tinte"><?= e($p['name']) ?></td><td class="zahl"><?= $p['anzahl'] ?></td>
        <td><span class="block h-2.5 rounded-full bg-papier" aria-hidden="true"><span class="block h-2.5 rounded-full" style="width: <?= (int)round($p['wert'] * 100 / $max) ?>%; background: <?= Diagramm::FARBE_EIN ?>"></span></span></td>
        <td class="zahl"><?= e(ctlEuro($p['wert'])) ?></td><td class="zahl"><?= e(ctlEuro($p['gewichtet'])) ?></td><td class="zahl"><?= $p['tage'] === null ? '–' : $p['tage'] . ' Tage' ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <div class="karte-inhalt"><p class="hilfe">Die Verweildauer ist der Mittelwert abgeschlossener Aufenthalte in der Phase. Sie wird erst seit Einführung des Controllings mitgeschrieben und füllt sich mit der Zeit.</p></div>
</section>
<div class="grid gap-5 xl:grid-cols-2">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Seit über <?= ControllingVertrieb::LIEGT_TAGE ?> Tagen in derselben Phase</h2></div>
    <?php $chancenTabelle($t['liegen'], 'Keine.', 'Seit', fn($c) => [$c['tage'] . ' Tagen', trim($c['kunde'] . ($c['verantwortlich'] !== '' ? ' · ' . $c['verantwortlich'] : ''), ' ·')]); ?>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Überfällige nächste Schritte</h2></div>
    <?php $chancenTabelle($t['schritte'], 'Keine.', 'Fällig', fn($c) => [datumDe($c['schritt_am']), trim($c['schritt'] . ($c['verantwortlich'] !== '' ? ' · ' . $c['verantwortlich'] : ''), ' ·')]); ?>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
