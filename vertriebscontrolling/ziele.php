<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$admin = $ich['benutzer']['rolle'] === 'admin';
$cv = new ControllingVertrieb(db(), $ich['org_id']);
$jahr = ctlJahr();
$bis = ctlMonat($jahr);

if (ctlAdminPost()) {
    try {
        if (!isset($_POST['ende'])) {
            throw new EingabeFehler('Es wurden zu viele Felder auf einmal gesendet. Bitte weniger Zeilen gleichzeitig ändern.');
        }
        $cv->zieleSpeichern($jahr, (array)($_POST['z'] ?? []));
        flash('Umsatzziele gespeichert.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('vertriebscontrolling/ziele.php', ['jahr' => $jahr, 'bis' => $bis]);
}

$z = $cv->zielerreichung($jahr, $bis);
$alle = [$z['firma'], ...$z['zeilen']];
if (isset($_GET['csv'])) {
    ctlCsv("umsatzziele-$jahr-bis-$bis", ['Wer', 'Ziel bis Monat', 'Umsatz bis Monat', 'Zielerreichung %', 'Auftragseingang bis Monat', 'Jahresziel', 'Umsatz Jahr'],
        array_map(fn($r) => [$r['name'], Geld::format($r['ziel_bis']), Geld::format($r['ist_bis']), $r['quote'] === null ? '' : number_format($r['quote'], 1, ',', ''),
            Geld::format($r['auftrag_bis']), Geld::format($r['ziel_jahr']), Geld::format($r['ist_jahr'])], $alle));
}
$ziele = $cv->ziele($jahr);
$personen = [0 => 'Firma gesamt'];
foreach ((new Benutzer(db(), $ich['org_id']))->liste() as $b) {
    if ((int)$b['aktiv'] === 1 || isset($ziele[(int)$b['id']])) {
        $personen[(int)$b['id']] = $b['name'];
    }
}

$titel = 'Umsatzziele ' . $jahr;
$app = 'vertriebscontrolling';
$unterNav = ctlReiter($app, $admin);
$unter = 'ziele';
$kopfAktionen = ctlWahl($jahr, $bis, true);
$zusatzSkripte = ['js/controlling.js'];
require __DIR__ . '/../includes/kopf.php';
$f = $z['firma'];
?>
<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel">Zielerreichung bis <?= e(Ausgaben::MONAT[$bis]) ?></h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Wer</th><th class="zahl">Ziel</th><th class="zahl">Umsatz (netto)</th><th class="zahl">Abweichung</th><th class="zahl">Erreicht</th><th class="zahl">Auftragseingang</th><th class="zahl">Jahresziel</th></tr></thead>
    <tbody><?php foreach ($alle as $i => $r): ?>
      <tr<?= $i === 0 ? ' class="summe"' : '' ?>><td class="text-tinte"><?= e($r['name']) ?></td>
        <td class="zahl"><?= $r['ziel_jahr'] > 0 ? e(ctlEuro($r['ziel_bis'])) : '–' ?></td><td class="zahl"><?= e(ctlEuro($r['ist_bis'])) ?></td>
        <td class="zahl"><?= $r['ziel_jahr'] > 0 ? ctlAbweichung($r['ist_bis'] - $r['ziel_bis'], $r['ist_bis'] >= $r['ziel_bis']) : '–' ?></td>
        <td class="zahl"><?= e(ctlProzent($r['quote'])) ?></td><td class="zahl"><?= e(ctlEuro($r['auftrag_bis'])) ?></td>
        <td class="zahl"><?= $r['ziel_jahr'] > 0 ? e(ctlEuro($r['ziel_jahr'])) : '–' ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <div class="karte-inhalt"><p class="hilfe">Gemessen am Netto-Umsatz gestellter Rechnungen. Einer Person zugeordnet wird eine Rechnung über den Verantwortlichen ihrer Verkaufschance. Der Auftragseingang (Wert gewonnener Chancen) steht zur Information daneben.</p></div>
</section>
<?php if ($f['ziel_jahr'] > 0 && $z['summe_personen'] > 0 && $z['summe_personen'] !== $f['ziel_jahr']): ?>
  <p class="hinweis hinweis-info mb-5" role="note">Die Ziele der Personen ergeben zusammen <?= e(ctlEuro($z['summe_personen'])) ?>, das Firmenziel ist <?= e(ctlEuro($f['ziel_jahr'])) ?>.</p>
<?php endif; ?>
<section class="karte mb-5"><div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Firma: Ziel und Umsatz je Monat</h2>
  <?= Diagramm::monatsBalken(array_map(fn($m) => ['einnahmen' => $m['ziel'], 'ausgaben' => $m['ist']], $z['monate']), "Umsatzziel und Umsatz je Monat $jahr", 'Ziel', 'Umsatz') ?></div></section>

<?php if ($admin): ?>
<section class="karte">
  <div class="karte-kopf"><h2 class="karte-titel">Ziele festlegen</h2></div>
  <div class="karte-inhalt">
    <p class="hilfe mb-3">Jahresziel eintragen, um es gleichmäßig zu verteilen, oder die Monate einzeln füllen. Ziele je Person sind freiwillig; alle Felder leeren entfernt ein Ziel.</p>
    <form method="post" data-nur-geaendert><?= csrfFeld() ?><input type="hidden" name="jahr" value="<?= $jahr ?>">
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th class="min-w-48">Wer</th><th class="zahl">Jahr</th><?php foreach (Diagramm::MONATE as $m): ?><th class="zahl"><?= $m ?></th><?php endforeach; ?></tr></thead>
        <tbody><?php foreach ($personen as $id => $name): $w = $ziele[$id] ?? null; ?>
          <tr data-zeile><td class="text-tinte"><?= e($name) ?></td>
            <td><input class="input h-8 w-28 text-right tabular-nums" name="z[<?= $id ?>][jahr]" value="<?= $w !== null ? e(Geld::format(array_sum($w))) : '' ?>" aria-label="<?= e($name) ?>, Jahr" inputmode="decimal"></td>
            <?php for ($m = 1; $m <= 12; $m++): ?><td><input class="input h-8 w-24 text-right tabular-nums" name="z[<?= $id ?>][monate][<?= $m ?>]" value="<?= $w !== null ? e(Geld::format($w[$m])) : '' ?>" aria-label="<?= e($name . ', ' . Ausgaben::MONAT[$m]) ?>" inputmode="decimal"></td><?php endfor; ?>
          </tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <input type="hidden" name="ende" value="1">
      <button class="btn btn-primaer mt-4">Ziele speichern</button>
    </form>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
