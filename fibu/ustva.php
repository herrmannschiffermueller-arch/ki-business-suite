<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$jahre = new DpJahre(db(), $orgId);
$jahrDs = dpJahr($jahre);
$art = in_array($_GET['art'] ?? '', ['monat', 'quartal', 'jahr'], true) ? $_GET['art'] : 'quartal';
$nummer = (int)($_GET['nr'] ?? ($art === 'monat' ? (int)date('n') : (int)ceil(date('n') / 3)));
$titel = 'Umsatzsteuer-Voranmeldung';
$unter = 'ustva';
require __DIR__ . '/../includes/kopf.php';
if (!$jahrDs) {
    echo '<div class="leer">Noch kein Geschäftsjahr angelegt.</div>';
} else {
    try {
        [$von, $bis] = DpAuswertung::zeitraum((int)$jahrDs['jahr'], $art, $nummer);
    } catch (EingabeFehler) {
        [$von, $bis] = DpAuswertung::zeitraum((int)$jahrDs['jahr'], 'jahr', 0);
        $art = 'jahr';
    }
    $u = (new DpAuswertung(db(), $orgId))->ustva((int)$jahrDs['id'], $von, $bis); ?>
  <form method="get" class="mb-5 flex flex-wrap items-end gap-3">
    <div><label class="label" for="jahr">Jahr</label><select class="select w-28" id="jahr" name="jahr"><?php foreach ($jahre->liste() as $j): ?><option <?= $j['id'] === $jahrDs['id'] ? 'selected' : '' ?>><?= (int)$j['jahr'] ?></option><?php endforeach; ?></select></div>
    <div><label class="label" for="art">Zeitraum</label><select class="select w-36" id="art" name="art"><?= optionen(['monat' => 'Monat', 'quartal' => 'Quartal', 'jahr' => 'Ganzes Jahr'], $art) ?></select></div>
    <div><label class="label" for="nr">Nummer</label><input class="input w-24" type="number" min="1" max="12" id="nr" name="nr" value="<?= $nummer ?>"></div>
    <button class="btn btn-primaer">Berechnen</button>
  </form>
  <section class="karte max-w-3xl">
    <div class="karte-kopf"><h2 class="karte-titel"><?= datumDe($von) ?> bis <?= datumDe($bis) ?></h2></div>
    <table class="tabelle">
      <thead><tr><th>Posten</th><th class="zahl">Bemessungsgrundlage</th><th class="zahl">Steuer</th></tr></thead>
      <tbody>
      <?php foreach (DpBuchungen::UST_BEZEICHNUNG as $s => $name): ?>
        <tr><td><?= e($name) ?></td><td class="zahl"><?= geld($u['posten'][$s]['bemessung']) ?></td><td class="zahl"><?= geld($u['posten'][$s]['steuer']) ?></td></tr>
      <?php endforeach; ?>
      <tr class="summe"><td colspan="2"><?= $u['zahllast'] >= 0 ? 'Zahllast' : 'Erstattung' ?></td><td class="zahl"><?= geld($u['zahllast']) ?></td></tr>
      </tbody>
    </table>
    <p class="px-5 py-3 text-xs text-leise">Grundlage sind Buchungen mit Steuerschlüssel. Direkt auf Steuerkonten gebuchte Beträge zählen nicht. Die Übermittlung ans Finanzamt erfolgt über ELSTER.</p>
  </section>
<?php }
require __DIR__ . '/../includes/fuss.php';
