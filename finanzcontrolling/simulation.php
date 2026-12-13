<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$opt = Simulation::optionen($_GET);
$r = (new ControllingSimulation(db(), $ich['org']))->finanz($opt);
$euro = fn(float $w): string => ctlEuro((int)round($w));
if (isset($_GET['csv']) && !$r['leer']) {
    $z = $r['zusammenfassung'];
    $zeilen = [['Kontostand heute', Geld::format($r['start'])], ['Tiefststand P10', Geld::format((int)round($z['p10']))], ['Tiefststand P25', Geld::format((int)round($z['p25']))],
        ['Tiefststand P50', Geld::format((int)round($z['p50']))], ['Tiefststand P75', Geld::format((int)round($z['p75']))], ['Tiefststand P90', Geld::format((int)round($z['p90']))],
        ['Mindestbestand (Schwelle)', Geld::format($r['schwelle'])], ['Wahrscheinlichkeit unter der Schwelle', ctlWahrscheinlichkeit($r['wahrscheinlichkeit_unter_schwelle'])],
        ['Wahrscheinlichkeit unter 0 €', ctlWahrscheinlichkeit($r['wahrscheinlichkeit_unter_null'])], ['Kritischste Woche', $r['kritische_woche'] === null ? '' : (string)$r['kritische_woche']],
        ['Läufe', (string)$opt['laeufe']], ['Unsicherheit', $opt['faktor_name']], ['Startwert', (string)$opt['start']]];
    foreach ($r['treiber'] as $t) {
        $zeilen[] = ['Einfluss: ' . $t['name'], Geld::format((int)round($t['wirkung']))];
    }
    ctlCsv('simulation-liquiditaet-' . date('Y-m-d'), ['Kennzahl', 'Wert'], $zeilen);
}

$titel = 'Simulation Liquidität';
$app = 'finanzcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'simulation';
$kopfAktionen = ctlWahl(null, null, !$r['leer']);
require __DIR__ . '/../includes/kopf.php';
?>
<?= ctlSimulationRegler($opt, 'Mindestbestand', $r['schwelle'] > 0 ? $r['schwelle'] : null, true) ?>
<?php if ($r['leer']): ?>
  <div class="leer mb-5">Für die Simulation braucht die Liquiditätsvorschau offene Rechnungen, Eingangsrechnungen, Gehälter oder Verträge in den nächsten 13 Wochen.</div>
<?php else: $z = $r['zusammenfassung']; ?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Kontostand heute', ctlEuro($r['start'])) ?>
  <?= ctlKachel('Tiefststand erwartet', $euro($z['p50']), 'Mitte der Simulation (P50), Spanne ' . e($euro($z['p10'])) . ' bis ' . e($euro($z['p90']))) ?>
  <?= ctlKachel($r['schwelle'] > 0 ? 'Unter Mindestbestand mit' : 'Unter 0 € mit', ctlWahrscheinlichkeit($r['wahrscheinlichkeit_unter_schwelle']),
      $r['schwelle'] > 0 ? 'Mindestbestand ' . e(ctlEuro($r['schwelle'])) . ', unter 0 €: ' . e(ctlWahrscheinlichkeit($r['wahrscheinlichkeit_unter_null'])) : 'Kein Mindestbestand hinterlegt') ?>
  <?= ctlKachel('Kritischste Woche', $r['kritische_woche'] === null ? '–' : 'Woche ' . $r['kritische_woche'], $r['kritische_woche'] === null ? 'Die Schwelle wird nirgends unterschritten' : 'ab ' . e($r['wochen'][$r['kritische_woche'] - 1])) ?>
</div>
<?php if ($r['fehlt'] !== []): ?><p class="hilfe mb-4">Nicht berücksichtigt (App nicht freigeschaltet): <?= e(implode(', ', $r['fehlt'])) ?>.</p><?php endif; ?>
<section class="karte mb-5"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Kontostand der nächsten 13 Wochen</h2>
  <?= Diagramm::faecher($r['faecher'], $r['wochen'], $r['schwelle'] > 0 ? $r['schwelle'] : null, 'Kontostand je Woche, Fächer der Simulation', 'Mindestbestand') ?>
  <p class="hilfe mt-2"><?= number_format((int)$opt['laeufe'], 0, ',', '.') ?> Durchläufe. Offene Rechnungen werden verspätet oder gar nicht bezahlt, Eingangsrechnungen, Gehälter und Verträge streuen im Betrag. Die Wochen sind dieselben wie in der <a class="text-tinte underline" href="<?= e(url('finanzcontrolling/liquiditaet.php')) ?>">Liquiditätsvorschau</a>.</p></div></section>
<section class="karte mb-5"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Wie tief der Kontostand fällt (Tiefststand der 13 Wochen)</h2>
  <?php $marken = [['wert' => $z['p10'], 'name' => 'P10'], ['wert' => $z['p50'], 'name' => 'P50'], ['wert' => $z['p90'], 'name' => 'P90']];
  if ($r['schwelle'] > 0) { $marken[] = ['wert' => (float)$r['schwelle'], 'name' => 'Mindestbestand', 'warnung' => true]; } ?>
  <?= Diagramm::histogramm($r['klassen'], $marken, 'Verteilung des Tiefststands', $euro) ?></div></section>
<?php if ($r['treiber'] !== []): ?>
<section class="karte mb-5"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Was den Tiefststand am stärksten bewegt</h2>
  <?= Diagramm::tornado($r['treiber'], 'Größte Einflüsse auf den Tiefststand') ?>
  <p class="hilfe mt-2">Je länger der Balken, desto stärker sinkt die Unsicherheit, wenn dieser Posten sicher und pünktlich wäre. Hier lohnt es sich, den Zahlungseingang zu sichern oder die Zahlung zu verschieben.</p></div></section>
<?php endif; ?>
<?= ctlSimulationAnnahmen($r['annahmen']) ?>
<?php endif; ?>
<?= ctlSimulationHinweis() ?>
<?php require __DIR__ . '/../includes/fuss.php';
