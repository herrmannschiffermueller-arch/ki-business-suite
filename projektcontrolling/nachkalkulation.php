<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$admin = $ich['benutzer']['rolle'] === 'admin';
$cp = new ControllingProjekt(db(), $ich['org_id']);
$status = (string)($_GET['status'] ?? 'alle');
$status = in_array($status, ['alle', 'laufend', 'abgeschlossen'], true) ? $status : 'alle';

if (ctlAdminPost()) {
    $pid = (int)($_POST['projekt_id'] ?? 0);
    try {
        $cp->planSpeichern($pid, $_POST);
        flash('Planwerte des Projekts gespeichert.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        umleiten('projektcontrolling/nachkalkulation.php', ['status' => $status, 'plan' => $pid], 'plan');
    }
    umleiten('projektcontrolling/nachkalkulation.php', ['status' => $status]);
}

$n = $cp->nachkalkulation($status === 'alle' ? '' : $status);
if (isset($_GET['csv'])) {
    $b = fn(?int $c) => $c === null ? '' : Geld::format($c);
    ctlCsv("nachkalkulation-$status", ['Kürzel', 'Projekt', 'Kunde', 'Erlös netto', 'Stunden', 'Stundenkosten', 'Sachkosten', 'Reisekosten', 'Deckungsbeitrag', 'Marge %', 'Planerlös', 'Plankosten', 'Plan-Deckungsbeitrag'],
        array_map(fn($z) => [$z['kuerzel'], $z['name'], $z['kunde'], $b($z['erloes']), number_format($z['stunden'], 2, ',', ''), $b($z['stundenkosten']), $b($z['sachkosten']), $b($z['reisekosten']), $b($z['db']),
            $z['marge'] === null ? '' : number_format($z['marge'], 1, ',', ''), $b($z['planerloes']), $b($z['plankosten']), $b($z['plan_db'])], $n['zeilen']));
}
$bearbeiten = null;
foreach ($n['zeilen'] as $z) {
    if ($admin && $z['id'] === (int)($_GET['plan'] ?? 0)) {
        $bearbeiten = $z;
    }
}

$titel = 'Nachkalkulation';
$app = 'projektcontrolling';
$unterNav = ctlReiter($app, $admin);
$unter = 'nachkalkulation';
$kopfAktionen = ctlWahl(null, null, true, '<label class="text-sm text-leise" for="ctl-status">Projekte</label><select id="ctl-status" name="status" class="select h-9 w-44" data-auto-absenden>'
    . optionen(['alle' => 'alle', 'laufend' => 'laufende', 'abgeschlossen' => 'abgeschlossene'], $status) . '</select>');
require __DIR__ . '/../includes/kopf.php';
$s = $n['summe'];
$e = fn(?int $c) => $c === null ? '–' : e(ctlEuro($c));
?>
<?php if ($bearbeiten !== null): $pl = $bearbeiten['plan'] ?? []; ?>
<section class="karte mb-5" id="plan"><div class="karte-inhalt">
  <h2 class="mb-3 text-base font-semibold text-tinte">Planwerte: <?= e($bearbeiten['name']) ?></h2>
  <form method="post" class="flex flex-wrap items-end gap-4"><?= csrfFeld() ?><input type="hidden" name="projekt_id" value="<?= $bearbeiten['id'] ?>">
    <div><label class="label" for="planerloes">Planerlös netto (€)</label><input class="input w-40" id="planerloes" name="planerloes" value="<?= isset($pl['planerloes']) ? e(Geld::format($pl['planerloes'])) : '' ?>" inputmode="decimal"></div>
    <div><label class="label" for="planstunden">Planstunden</label><input class="input w-32" id="planstunden" name="planstunden" value="<?= isset($pl['planstunden']) ? e(str_replace('.', ',', (string)$pl['planstunden'])) : '' ?>" inputmode="decimal"></div>
    <div><label class="label" for="plansachkosten">Plan-Sachkosten (€)</label><input class="input w-40" id="plansachkosten" name="plansachkosten" value="<?= isset($pl['plansachkosten']) ? e(Geld::format($pl['plansachkosten'])) : '' ?>" inputmode="decimal"></div>
    <button class="btn btn-primaer">Speichern</button><a class="btn btn-rand" href="<?= e(url('projektcontrolling/nachkalkulation.php', ['status' => $status])) ?>">Abbrechen</a>
  </form>
  <p class="hilfe mt-2">Plankosten = Planstunden × Standard-Kostensatz + Plan-Sachkosten. Alle Felder leer entfernt den Plan.</p>
</div></section>
<?php endif; ?>
<?php if ($n['ohne_satz']): ?><p class="hinweis hinweis-info mb-5" role="note">Für einige erfasste Zeiten gibt es keinen Kostensatz; sie zählen mit 0 €.</p><?php endif; ?>
<?php if ($n['zeilen'] === []): ?><div class="leer">Keine Projekte in dieser Auswahl.</div>
<?php else: ?>
<section class="karte">
  <div class="relative overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Projekt</th><th class="zahl">Erlös</th><th class="zahl">Stunden</th><th class="zahl">Stundenkosten</th><th class="zahl">Sachkosten</th><th class="zahl">Reisekosten</th><th class="zahl">Deckungsbeitrag</th><th class="zahl">Marge</th><th class="zahl">Plan-DB</th><?php if ($admin): ?><th><span class="sr-only">Plan</span></th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($n['zeilen'] as $z): ?>
      <tr><td><a class="text-tinte underline" href="<?= e(url('projekte/ansehen.php', ['id' => $z['id']])) ?>"><?= e(trim($z['kuerzel'] . ' ' . $z['name'])) ?></a><br>
          <span class="text-xs text-leise"><?= e(trim($z['kunde'] . ' · ' . Projekte::STATUS[$z['status']], ' ·')) ?></span></td>
        <td class="zahl"><?= $e($z['erloes']) ?><?php if ($z['planerloes'] !== null): ?><br><span class="text-xs text-leise">Plan <?= $e($z['planerloes']) ?></span><?php endif; ?></td>
        <td class="zahl"><?= number_format($z['stunden'], 2, ',', '.') ?><?php if (isset($z['plan']['planstunden'])): ?><br><span class="text-xs text-leise">Plan <?= number_format($z['plan']['planstunden'], 2, ',', '.') ?></span><?php endif; ?></td>
        <td class="zahl"><?= $e($z['stundenkosten']) ?></td><td class="zahl"><?= $e($z['sachkosten']) ?></td><td class="zahl"><?= $e($z['reisekosten']) ?></td>
        <td class="zahl"><span class="badge <?= $z['db'] > 0 ? 'badge-plus' : ($z['db'] < 0 ? 'badge-minus' : '') ?>"><?= $e($z['db']) ?></span></td>
        <td class="zahl"><?= e(ctlProzent($z['marge'])) ?></td>
        <td class="zahl"><?= $e($z['plan_db']) ?></td>
        <?php if ($admin): ?><td><a class="btn btn-rand btn-klein" href="<?= e(url('projektcontrolling/nachkalkulation.php', ['status' => $status, 'plan' => $z['id']])) ?>#plan">Plan</a></td><?php endif; ?></tr>
    <?php endforeach; ?>
      <tr class="summe"><td>Summe</td><td class="zahl"><?= $e($s['erloes']) ?></td><td></td><td class="zahl"><?= $e($s['stundenkosten']) ?></td><td class="zahl"><?= $e($s['sachkosten']) ?></td><td class="zahl"><?= $e($s['reisekosten']) ?></td><td class="zahl"><?= $e($s['db']) ?></td><td class="zahl"><?= e(ctlProzent($s['erloes'] > 0 ? round($s['db'] * 100 / $s['erloes'], 1) : null)) ?></td><td></td><?php if ($admin): ?><td></td><?php endif; ?></tr>
    </tbody>
  </table></div>
  <div class="karte-inhalt"><p class="hilfe">Erlös: gestellte Rechnungen des Projekts (netto). Stundenkosten: erfasste Zeiten zum internen Kostensatz. Sachkosten: Sach- und Fremdkosten laut Projekt. Reisekosten: freigegebene Abrechnungen mit diesem Projekt (netto, auch von der Firma Bezahltes).</p></div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
