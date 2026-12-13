<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$opt = Simulation::optionen($_GET);
$r = (new ControllingSimulation(db(), $ich['org']))->projekt($opt);
$euro = fn(float $w): string => ctlEuro((int)round($w));
$datumAus = fn(float $tage): string => datumDe(Simulation::tagePlus($r['heute'], (int)round($tage)));
/** Ampel nach Überschreitungswahrscheinlichkeit: unter 20 % grün, unter 50 % gelb, sonst rot. */
$ampel = function (?float $p): string {
    if ($p === null) {
        return '<span class="text-leise">–</span>';
    }
    [$klasse, $wort] = $p < 0.2 ? ['badge-plus', 'gering'] : ($p < 0.5 ? ['badge-warn', 'erhöht'] : ['badge-minus', 'hoch']);
    return '<span class="badge ' . $klasse . '">' . e($wort . ' (' . ctlWahrscheinlichkeit($p) . ')') . '</span>';
};
if (isset($_GET['csv']) && !$r['leer']) {
    ctlCsv('simulation-projekte-' . date('Y-m-d'), ['Kürzel', 'Projekt', 'Fortschritt %', 'Plankosten', 'Endkosten P10', 'Endkosten P50', 'Endkosten P90', 'Wahrscheinlichkeit Kostenüberschreitung',
        'Plan-Ende', 'Endtermin P10', 'Endtermin P50', 'Endtermin P90', 'Wahrscheinlichkeit Terminüberschreitung'],
        array_map(fn($p) => [$p['kuerzel'], $p['name'], $p['fortschritt'], Geld::format($p['bac']), Geld::format((int)round($p['kosten']['p10'])), Geld::format((int)round($p['kosten']['p50'])),
            Geld::format((int)round($p['kosten']['p90'])), ctlWahrscheinlichkeit($p['p_kosten_ueber']), $p['ende'] === null ? '' : datumDe($p['ende']),
            $p['termin'] === null ? '' : $datumAus($p['termin']['p10']), $p['termin'] === null ? '' : $datumAus($p['termin']['p50']), $p['termin'] === null ? '' : $datumAus($p['termin']['p90']),
            ctlWahrscheinlichkeit($p['p_termin_ueber'])], $r['projekte']));
}

$titel = 'Simulation Endkosten und Endtermin';
$app = 'projektcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'simulation';
$kopfAktionen = ctlWahl(null, null, !$r['leer']);
require __DIR__ . '/../includes/kopf.php';
?>
<?= ctlSimulationRegler($opt, '', null, false) ?>
<?php if ($r['leer']): ?>
  <div class="leer mb-5">Für die Simulation braucht ein laufendes Projekt Planwerte (Nachkalkulation → Plan) oder ein Budget.</div>
<?php else: ?>
<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel">Risiko je Projekt</h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Projekt</th><th class="zahl">Fortschritt</th><th class="zahl">Plankosten</th><th class="zahl">Endkosten (P50)</th><th>Kostenüberschreitung</th><th class="zahl">Endtermin (P50)</th><th>Terminüberschreitung</th></tr></thead>
    <tbody><?php foreach ($r['projekte'] as $p): ?>
      <tr><td><a class="text-tinte underline" href="<?= e(url('projekte/ansehen.php', ['id' => $p['id']])) ?>"><?= e(trim($p['kuerzel'] . ' ' . $p['name'])) ?></a></td>
        <td class="zahl"><?= (int)$p['fortschritt'] ?> %</td>
        <td class="zahl"><?= e(ctlEuro($p['bac'])) ?></td>
        <td class="zahl"><?= e($euro($p['kosten']['p50'])) ?></td>
        <td><?= $ampel($p['p_kosten_ueber']) ?></td>
        <td class="zahl"><?= $p['termin'] === null ? '–' : e($datumAus($p['termin']['p50'])) . '<br><span class="text-xs text-leise">Plan ' . e(datumDe($p['ende'])) . '</span>' ?></td>
        <td><?= $ampel($p['p_termin_ueber']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <div class="karte-inhalt"><p class="hilfe"><?= number_format((int)$opt['laeufe'], 0, ',', '.') ?> Durchläufe je Projekt. „Überschreitung“ heißt: mehr als die Plankosten bzw. später als das Plan-Ende. Ein Endtermin ist nur mit Start, Ende und Fortschritt über 0 % möglich. Die Aussage ist so gut wie der gepflegte Fortschritt (siehe <a class="text-tinte underline" href="<?= e(url('projektcontrolling/prognose.php')) ?>">Endkostenprognose</a>).</p></div>
</section>
<?php foreach ($r['projekte'] as $p): ?>
<details class="karte mb-3">
  <summary class="karte-kopf cursor-pointer"><span class="karte-titel"><?= e(trim($p['kuerzel'] . ' ' . $p['name'])) ?></span></summary>
  <div class="karte-inhalt">
    <h3 class="mb-2 text-sm font-semibold text-tinte">Endkosten</h3>
    <?= Diagramm::histogramm($p['klassen'], [['wert' => $p['kosten']['p10'], 'name' => 'P10'], ['wert' => $p['kosten']['p50'], 'name' => 'P50'], ['wert' => $p['kosten']['p90'], 'name' => 'P90'],
        ['wert' => (float)$p['bac'], 'name' => 'Plankosten', 'warnung' => true]], 'Verteilung der Endkosten von ' . $p['name'], $euro) ?>
    <?php if ($p['termin'] !== null): ?>
      <h3 class="mb-2 mt-4 text-sm font-semibold text-tinte">Endtermin</h3>
      <?= Diagramm::histogramm($p['termin_klassen'], [['wert' => $p['termin']['p10'], 'name' => 'P10'], ['wert' => $p['termin']['p50'], 'name' => 'P50'], ['wert' => $p['termin']['p90'], 'name' => 'P90'],
          ['wert' => (float)$p['plan_tage'], 'name' => 'Plan-Ende', 'warnung' => true]], 'Verteilung des Endtermins von ' . $p['name'], $datumAus) ?>
    <?php endif; ?>
  </div>
</details>
<?php endforeach; ?>
<?= ctlSimulationAnnahmen($r['annahmen']) ?>
<?php endif; ?>
<?= ctlSimulationHinweis() ?>
<?php require __DIR__ . '/../includes/fuss.php';
