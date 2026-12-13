<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$jahr = ctlJahr();
$opt = Simulation::optionen($_GET);
$r = (new ControllingSimulation(db(), $ich['org']))->vertrieb($jahr, $opt);
$euro = fn(float $w): string => ctlEuro((int)round($w));
if (isset($_GET['csv']) && !$r['leer']) {
    $z = $r['zusammenfassung'];
    $zeilen = [['Umsatz bisher (netto)', Geld::format($r['ist'])], ['P10', Geld::format((int)round($z['p10']))], ['P25', Geld::format((int)round($z['p25']))], ['P50', Geld::format((int)round($z['p50']))],
        ['P75', Geld::format((int)round($z['p75']))], ['P90', Geld::format((int)round($z['p90']))], ['Mittelwert', Geld::format((int)round($z['mittel']))],
        ['Schwelle (Jahresziel)', Geld::format($r['schwelle'])], ['Wahrscheinlichkeit, die Schwelle zu erreichen', $r['p_ziel'] === null ? '' : ctlWahrscheinlichkeit($r['p_ziel'])],
        ['Läufe', (string)$opt['laeufe']], ['Unsicherheit', $opt['faktor_name']], ['Startwert', (string)$opt['start']]];
    foreach ($r['treiber'] as $t) {
        $zeilen[] = ['Einfluss: ' . $t['name'], Geld::format((int)round($t['wirkung']))];
    }
    ctlCsv("simulation-umsatz-$jahr", ['Kennzahl', 'Wert'], $zeilen);
}

$titel = 'Simulation Jahresumsatz ' . $jahr;
$app = 'vertriebscontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'simulation';
$kopfAktionen = ctlWahl($jahr, null, !$r['leer']);
require __DIR__ . '/../includes/kopf.php';
?>
<?= ctlSimulationRegler($opt, 'Umsatzziel', $r['ziel'] > 0 ? $r['ziel'] : null, true) ?>
<?php if ($r['leer']): ?>
  <div class="leer mb-5">Für die Simulation braucht es offene Chancen mit erwartetem Abschlusstermin in <?= $jahr ?> (Chancen, zu denen schon eine Rechnung gestellt ist, zählen nur als Umsatz).</div>
<?php else: $z = $r['zusammenfassung']; ?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Umsatz bisher (netto)', ctlEuro($r['ist'])) ?>
  <?= ctlKachel('Erwarteter Jahresumsatz', $euro($z['p50']), 'Mitte der Simulation (P50)') ?>
  <?= ctlKachel('Spannweite', $euro($z['p10']) . ' bis ' . $euro($z['p90']), '80 % der Fälle (P10 bis P90)') ?>
  <?= ctlKachel('Schwelle erreicht mit', ctlWahrscheinlichkeit($r['p_ziel']), $r['schwelle'] > 0 ? e(ctlEuro($r['schwelle'])) . ($r['ziel'] === $r['schwelle'] ? ' (Jahresziel)' : ' (eigene Schwelle)') : 'Noch kein Jahresziel – oben eine Schwelle eintragen') ?>
</div>
<section class="karte mb-5"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Wie wahrscheinlich welcher Jahresumsatz ist</h2>
  <?php $marken = [['wert' => $z['p10'], 'name' => 'P10'], ['wert' => $z['p50'], 'name' => 'P50'], ['wert' => $z['p90'], 'name' => 'P90']];
  if ($r['schwelle'] > 0) { $marken[] = ['wert' => (float)$r['schwelle'], 'name' => 'Ziel', 'warnung' => true]; } ?>
  <?= Diagramm::histogramm($r['klassen'], $marken, "Verteilung des Jahresumsatzes $jahr", $euro) ?>
  <p class="hilfe mt-2"><?= number_format((int)$opt['laeufe'], 0, ',', '.') ?> Durchläufe. Jede offene Chance wird mit ihrer erfassten Wahrscheinlichkeit gewonnen oder verloren; Wert und Abschlusstermin streuen. Der Wert „Mitte“ weicht von der <a class="text-tinte underline" href="<?= e(url('vertriebscontrolling/prognose.php', ['jahr' => $jahr])) ?>">Umsatzprognose</a> ab: Dort zählt jede Chance anteilig, hier ganz oder gar nicht.</p></div></section>
<section class="karte mb-5"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Umsatz im Jahresverlauf (kumuliert)</h2>
  <?= Diagramm::faecher($r['faecher'], $r['achse'], $r['schwelle'] > 0 ? $r['schwelle'] : null, "Kumulierter Umsatz $jahr", 'Ziel') ?></div></section>
<?php if ($r['treiber'] !== []): ?>
<section class="karte mb-5"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Was das Ergebnis am stärksten bewegt</h2>
  <?= Diagramm::tornado($r['treiber'], 'Größte Einflüsse auf den Jahresumsatz') ?>
  <p class="hilfe mt-2">Je länger der Balken, desto stärker sinkt die Unsicherheit, wenn diese Chance sicher wäre. Hier lohnt es sich nachzufassen.</p></div></section>
<?php endif; ?>
<?= ctlSimulationAnnahmen($r['annahmen']) ?>
<?php endif; ?>
<?= ctlSimulationHinweis() ?>
<?php require __DIR__ . '/../includes/fuss.php';
