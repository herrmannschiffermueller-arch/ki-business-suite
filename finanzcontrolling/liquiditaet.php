<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$admin = $ich['benutzer']['rolle'] === 'admin';
$cf = new ControllingFinanz(db(), $ich['org']);
$vertraege = ($_GET['vertraege'] ?? '1') !== '0';
$einstellungen = new ControllingEinstellungen(db(), $ich['org_id']);

if (ctlAdminPost()) {
    try {
        $einstellungen->speichern($_POST);
        flash('Annahmen gespeichert.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('finanzcontrolling/liquiditaet.php', $vertraege ? [] : ['vertraege' => 0]);
}

$l = $cf->liquiditaet($ich['org'], null, $vertraege);
if (isset($_GET['csv'])) {
    ctlCsv('liquiditaet-' . date('Y-m-d'), ['Datum', 'Art', 'Bezeichnung', 'Betrag', 'überfällig'],
        array_map(fn($p) => [datumDe($p['datum']), ControllingFinanz::POSTEN_ARTEN[$p['art']], $p['name'], Geld::format($p['betrag']), $p['ueberfaellig'] ? 'ja' : ''], $l['posten']));
}
$tief = min(array_column($l['wochen'], 'saldo'));
$ein = array_sum(array_column($l['wochen'], 'ein'));
$aus = array_sum(array_column($l['wochen'], 'aus'));
$warnungen = count(array_filter($l['wochen'], fn($w) => $w['warnung']));
$punkte = array_map(fn($w) => ['kurz' => date('d.m.', strtotime($w['von'])), 'lang' => 'Woche ' . datumDe($w['von']) . ' bis ' . datumDe($w['bis']), 'wert' => $w['saldo'], 'warnung' => $w['warnung']], $l['wochen']);
$e = $einstellungen->lesen();

$titel = 'Liquidität';
$app = 'finanzcontrolling';
$unterNav = ctlReiter($app, $admin);
$unter = 'liquiditaet';
$kopfAktionen = ctlWahl(null, null, true, appAn('vertraege')
    ? '<label class="text-sm text-leise" for="ctl-vertraege">Verträge</label><select id="ctl-vertraege" name="vertraege" class="select h-9 w-40" data-auto-absenden>' . optionen([1 => 'mitrechnen', 0 => 'weglassen'], $vertraege ? 1 : 0) . '</select>' : '');
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Konten heute', ctlEuro($l['start'])) ?>
  <?= ctlKachel('Tiefster Stand', ctlEuro($tief), $warnungen > 0 ? '<span class="badge badge-minus">' . $warnungen . ($warnungen === 1 ? ' Woche' : ' Wochen') . ' unter Mindestbestand</span>' : 'Mindestbestand ' . e(ctlEuro($l['mindestbestand']))) ?>
  <?= ctlKachel('Erwartete Zuflüsse', ctlEuro($ein), 'in 13 Wochen') ?>
  <?= ctlKachel('Erwartete Abflüsse', ctlEuro($aus), 'in 13 Wochen') ?>
</div>
<?php if ($l['fehlt'] !== []): ?><p class="hinweis hinweis-info mb-5" role="note">Nicht enthalten, weil du darauf keinen Zugriff hast: <?= e(implode(', ', $l['fehlt'])) ?>.</p><?php endif; ?>

<section class="karte mb-5"><div class="karte-inhalt">
  <h2 class="mb-3 text-base font-semibold text-tinte">Erwarteter Bestand am Ende jeder Woche</h2>
  <?= Diagramm::verlauf($punkte, $l['mindestbestand'], 'Erwarteter Bestand der Konten über 13 Wochen') ?>
  <p class="hilfe mt-2">Aus offenen Rechnungen, unbezahlten Eingangsrechnungen, Gehältern (plus <?= $e['zuschlag'] ?> % Arbeitgeberanteile) und Verträgen. Überfälliges zählt in die erste Woche; neue Aufträge, Steuern und sonstige Ausgaben sind nicht enthalten.</p>
</div></section>

<div class="grid gap-5 xl:grid-cols-2">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Je Woche</h2></div>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Woche ab</th><th class="zahl">Zufluss</th><th class="zahl">Abfluss</th><th class="zahl">Bestand</th></tr></thead>
      <tbody><?php foreach ($l['wochen'] as $w): ?>
        <tr><td class="text-tinte"><?= e(datumDe($w['von'])) ?></td><td class="zahl"><?= e(ctlEuro($w['ein'])) ?></td><td class="zahl"><?= e(ctlEuro($w['aus'])) ?></td>
          <td class="zahl"><?= $w['warnung'] ? '<span class="badge badge-minus">' . e(ctlEuro($w['saldo'])) . '</span>' : e(ctlEuro($w['saldo'])) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Erwartete Zahlungen</h2></div>
    <?php if ($l['posten'] === []): ?><div class="karte-inhalt"><p class="text-sm text-leise">In den nächsten 13 Wochen sind keine Zahlungen bekannt.</p></div>
    <?php else: ?><div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Datum</th><th>Zahlung</th><th class="zahl">Betrag</th></tr></thead>
      <tbody><?php foreach ($l['posten'] as $p): ?>
        <tr><td class="whitespace-nowrap"><?= e(datumDe($p['datum'])) ?></td>
          <td><span class="text-tinte"><?= e($p['name']) ?></span><br><span class="text-xs text-leise"><?= e(ControllingFinanz::POSTEN_ARTEN[$p['art']]) ?></span><?php if ($p['ueberfaellig']): ?> <span class="badge badge-warn">überfällig</span><?php endif; ?></td>
          <td class="zahl"><?= e(ctlEuro($p['betrag'])) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
  </section>
</div>

<?php if ($admin): ?>
<section class="karte mt-5"><div class="karte-inhalt">
  <h2 class="mb-3 text-base font-semibold text-tinte">Annahmen</h2>
  <form method="post" class="flex flex-wrap items-end gap-4"><?= csrfFeld() ?>
    <div><label class="label" for="mindestbestand">Mindestbestand (€)</label><input class="input w-40" id="mindestbestand" name="mindestbestand" value="<?= e(Geld::format($e['mindestbestand'])) ?>" inputmode="decimal"></div>
    <div><label class="label" for="zuschlag">Zuschlag auf Gehälter (%)</label><input class="input w-40" id="zuschlag" name="zuschlag" value="<?= $e['zuschlag'] ?>" inputmode="numeric"></div>
    <button class="btn btn-primaer">Speichern</button>
  </form>
  <p class="hilfe mt-2">Der Zuschlag gilt auch für den Vorschlag der Kostensätze im Projektcontrolling.</p>
</div></section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
