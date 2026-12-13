<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$admin = $ich['benutzer']['rolle'] === 'admin';
$cf = new ControllingFinanz(db(), $ich['org']);
$jahr = ctlJahr();
$bis = ctlMonat($jahr);

if (ctlAdminPost()) {
    try {
        switch ((string)($_POST['aktion'] ?? '')) {
            case 'speichern':
                // Das Feld „ende“ steht ganz unten: Fehlt es, hat der Server Felder abgeschnitten.
                if (!isset($_POST['ende'])) {
                    throw new EingabeFehler('Es wurden zu viele Felder auf einmal gesendet. Bitte weniger Zeilen gleichzeitig ändern.');
                }
                $cf->budgetSpeichern($jahr, (array)($_POST['p'] ?? []));
                flash('Planwerte gespeichert.');
                break;
            case 'vorjahr':
                $n = $cf->vorjahrUebernehmen($jahr, (string)($_POST['prozent'] ?? ''));
                flash($n > 0 ? "{$n} Posten aus dem Ist " . ($jahr - 1) . ' übernommen.' : 'Nichts zu übernehmen: Für ' . ($jahr - 1) . ' gibt es keine weiteren Ist-Werte ohne Planung.', $n > 0 ? 'ok' : 'info');
                break;
            case 'freigeben':
                $cf->freigeben($jahr, $ich['benutzer_id']);
                flash("Budget {$jahr} freigegeben.");
                break;
            case 'aufheben':
                $cf->freigabeAufheben($jahr);
                flash("Freigabe für {$jahr} aufgehoben.");
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('finanzcontrolling/budget.php', ['jahr' => $jahr, 'bis' => $bis]);
}

$soll = $cf->sollIst($jahr, $bis);
$budget = $cf->budget($jahr);
if (isset($_GET['csv'])) {
    ctlCsv("soll-ist-$jahr-bis-$bis", ['Posten', 'Art', 'Plan bis Monat', 'Ist bis Monat', 'Abweichung', 'Abweichung %', 'Jahresplan', 'Hochrechnung',
        ...array_values(array_map(fn($m) => "Plan $m", Ausgaben::MONAT))],
        array_map(fn($z) => [$z['name'], $z['typ'] === 'ertrag' ? 'Ertrag' : 'Aufwand', Geld::format($z['plan_bis']), Geld::format($z['ist_bis']), Geld::format($z['abw']),
            $z['abw_prozent'] === null ? '' : number_format($z['abw_prozent'], 1, ',', ''), Geld::format($z['plan_jahr']), Geld::format($z['prognose']),
            ...array_map(fn($m) => Geld::format($budget[$z['ref']][$m] ?? 0), range(1, 12))], $soll['zeilen']));
}
$status = $cf->status($jahr);
$aendern = $admin && !$status['freigegeben'];

// Zeilen der Planungstabelle: in der EÜR alle Kategorien, in der doppelten Buchführung die benutzten und das gewählte Konto
$planbar = $cf->planbar();
$vorhanden = array_column($soll['zeilen'], null, 'ref');
$waehlbar = [];
if (($ich['org']['fibu_modus'] ?? 'euer') === 'doppik') {
    $neu = (string)($_GET['konto'] ?? '');
    $zeigen = array_values(array_filter($planbar, fn($p) => isset($vorhanden[$p['ref']]) || $p['ref'] === $neu));
    $waehlbar = array_column(array_filter($planbar, fn($p) => !isset($vorhanden[$p['ref']]) && $p['ref'] !== $neu), 'name', 'ref');
} else {
    $zeigen = $planbar;
}
usort($zeigen, fn($a, $b) => [$a['typ'] !== 'ertrag', mb_strtolower($a['name'])] <=> [$b['typ'] !== 'ertrag', mb_strtolower($b['name'])]);
$verlauf = fn(string $typ) => array_map(fn($m) => ['einnahmen' => $m['plan'], 'ausgaben' => $m['ist']], $cf->monatsverlauf($jahr, $typ));

$titel = 'Budget ' . $jahr;
$app = 'finanzcontrolling';
$unterNav = ctlReiter($app, $admin);
$unter = 'budget';
$kopfAktionen = ctlWahl($jahr, $bis, true);
$zusatzSkripte = ['js/controlling.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 flex flex-wrap items-center gap-3">
  <?php if ($status['freigegeben']): ?>
    <span class="badge badge-plus">Freigegeben</span><span class="text-sm text-leise">am <?= e(datumDe(substr((string)$status['am'], 0, 10))) ?><?= $status['von'] !== null ? ' von ' . e($status['von']) : '' ?> – Planwerte sind gesperrt</span>
    <?php if ($admin): ?><form method="post"><?= csrfFeld() ?><input type="hidden" name="jahr" value="<?= $jahr ?>"><button class="btn btn-rand btn-klein" name="aktion" value="aufheben">Freigabe aufheben</button></form><?php endif; ?>
  <?php else: ?>
    <span class="badge badge-warn">Entwurf</span>
    <?php if ($admin && $budget !== []): ?><form method="post"><?= csrfFeld() ?><input type="hidden" name="jahr" value="<?= $jahr ?>"><button class="btn btn-primaer btn-klein" name="aktion" value="freigeben">Budget freigeben</button></form><?php endif; ?>
  <?php endif; ?>
</div>

<?php if ($budget === []): ?>
  <div class="leer mb-5">Für <?= $jahr ?> gibt es noch keine Planwerte.<?= $admin ? ' Trage sie unten ein oder übernimm das Ist des Vorjahres.' : ' Ein Administrator kann sie anlegen.' ?></div>
<?php else: ?>
<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel">Soll-Ist bis <?= e(Ausgaben::MONAT[$bis]) ?></h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Posten</th><th class="zahl">Plan</th><th class="zahl">Ist</th><th class="zahl">Abweichung</th><th class="zahl">Jahresplan</th><th class="zahl">Hochrechnung</th></tr></thead>
    <tbody>
    <?php foreach (['ertrag' => 'Erträge', 'aufwand' => 'Aufwendungen'] as $typ => $name): ?>
      <?php foreach ($soll['zeilen'] as $z): if ($z['typ'] !== $typ) { continue; } ?>
        <tr><td class="text-tinte"><?= e($z['name']) ?><?php if (!$z['geplant']): ?> <span class="badge">ohne Plan</span><?php endif; ?></td>
          <td class="zahl"><?= e(ctlEuro($z['plan_bis'])) ?></td><td class="zahl"><?= e(ctlEuro($z['ist_bis'])) ?></td>
          <td class="zahl"><?= ctlAbweichung($z['abw'], $z['gut'], $z['abw_prozent']) ?></td>
          <td class="zahl"><?= e(ctlEuro($z['plan_jahr'])) ?></td><td class="zahl"><?= e(ctlEuro($z['prognose'])) ?></td></tr>
      <?php endforeach; $s = $soll['summen'][$typ]; ?>
      <tr class="summe"><td>Summe <?= $name ?></td><td class="zahl"><?= e(ctlEuro($s['plan_bis'])) ?></td><td class="zahl"><?= e(ctlEuro($s['ist_bis'])) ?></td>
        <td class="zahl"><?= ctlAbweichung($s['ist_bis'] - $s['plan_bis'], $typ === 'ertrag' ? $s['ist_bis'] >= $s['plan_bis'] : $s['ist_bis'] <= $s['plan_bis']) ?></td>
        <td class="zahl"><?= e(ctlEuro($s['plan_jahr'])) ?></td><td class="zahl"><?= e(ctlEuro($s['prognose'])) ?></td></tr>
    <?php endforeach; $s = $soll['summen']['ergebnis']; ?>
      <tr class="summe"><td>Ergebnis</td><td class="zahl"><?= e(ctlEuro($s['plan_bis'])) ?></td><td class="zahl"><?= e(ctlEuro($s['ist_bis'])) ?></td>
        <td class="zahl"><?= ctlAbweichung($s['ist_bis'] - $s['plan_bis'], $s['ist_bis'] >= $s['plan_bis']) ?></td>
        <td class="zahl"><?= e(ctlEuro($s['plan_jahr'])) ?></td><td class="zahl"><?= e(ctlEuro($s['prognose'])) ?></td></tr>
    </tbody>
  </table></div>
</section>
<div class="mb-5 grid gap-5 xl:grid-cols-2">
  <?php foreach (['ertrag' => 'Erträge', 'aufwand' => 'Aufwendungen'] as $typ => $name): ?>
    <section class="karte"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte"><?= $name ?> je Monat: Plan und Ist</h2>
      <?= Diagramm::monatsBalken($verlauf($typ), "$name je Monat: Plan und Ist", 'Plan', 'Ist') ?></div></section>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($aendern): ?>
<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel">Budget planen</h2></div>
  <div class="karte-inhalt">
    <p class="hilfe mb-3">Jahreswert eintragen, um ihn gleichmäßig auf die Monate zu verteilen, oder die Monate einzeln füllen. Geänderte Monatswerte zählen.</p>
    <div class="mb-4 flex flex-wrap items-end gap-4">
      <form method="post" class="flex items-end gap-2"><?= csrfFeld() ?><input type="hidden" name="jahr" value="<?= $jahr ?>">
        <div><label class="label" for="prozent">Auf- oder Abschlag in %</label><input class="input w-36" id="prozent" name="prozent" value="0" inputmode="decimal"></div>
        <button class="btn btn-rand" name="aktion" value="vorjahr">Ist <?= $jahr - 1 ?> übernehmen</button>
      </form>
      <?php if ($waehlbar !== []): ?>
      <form method="get" class="flex items-end gap-2"><input type="hidden" name="jahr" value="<?= $jahr ?>">
        <div><label class="label" for="konto">Weiteres Konto planen</label><select class="select w-72" id="konto" name="konto" data-auto-absenden><option value="">Konto wählen …</option><?= optionen($waehlbar, '') ?></select></div>
      </form>
      <?php endif; ?>
    </div>
    <?php if ($zeigen === []): ?>
      <p class="text-sm text-leise">Wähle oben ein Konto, um es zu planen.</p>
    <?php else: ?>
    <form method="post" data-nur-geaendert><?= csrfFeld() ?><input type="hidden" name="jahr" value="<?= $jahr ?>"><input type="hidden" name="aktion" value="speichern">
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th class="min-w-56">Posten</th><th class="zahl">Jahr</th><?php foreach (Diagramm::MONATE as $m): ?><th class="zahl"><?= $m ?></th><?php endforeach; ?></tr></thead>
        <tbody><?php foreach ($zeigen as $p): $w = $budget[$p['ref']] ?? null; ?>
          <tr data-zeile><td class="text-tinte"><?= e($p['name']) ?> <span class="text-xs text-leise"><?= $p['typ'] === 'ertrag' ? 'Ertrag' : 'Aufwand' ?></span></td>
            <td><input class="input h-8 w-28 text-right tabular-nums" name="p[<?= e($p['ref']) ?>][jahr]" value="<?= $w !== null ? e(Geld::format(array_sum($w))) : '' ?>" aria-label="<?= e($p['name']) ?>, Jahr" inputmode="decimal"></td>
            <?php for ($m = 1; $m <= 12; $m++): ?><td><input class="input h-8 w-24 text-right tabular-nums" name="p[<?= e($p['ref']) ?>][monate][<?= $m ?>]" value="<?= $w !== null ? e(Geld::format($w[$m])) : '' ?>" aria-label="<?= e($p['name'] . ', ' . Ausgaben::MONAT[$m]) ?>" inputmode="decimal"></td><?php endfor; ?>
          </tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <input type="hidden" name="ende" value="1">
      <button class="btn btn-primaer mt-4">Planwerte speichern</button>
    </form>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
