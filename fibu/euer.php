<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('euer');

$euer = new Euer(db(), $orgId);
$jahr = fibuJahr();
$a = $euer->auswertung($jahr);
$titel = 'EÜR ' . $jahr;
$unter = 'euer';
$kopfAktionen = jahrAuswahl(euerJahre($orgId), $jahr) . '<button type="button" class="btn btn-rand" data-drucken>Drucken</button>';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="grid gap-6 lg:grid-cols-2">
  <?php foreach (['einnahmen' => ['Betriebseinnahmen', 'summe_einnahmen'], 'ausgaben' => ['Betriebsausgaben', 'summe_ausgaben']] as $k => [$name, $summe]): ?>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel"><?= $name ?></h2><span class="text-xs text-leise">netto</span></div>
      <table class="tabelle">
        <tbody>
        <?php if ($a[$k] === []): ?><tr><td class="text-leise">Keine Buchungen.</td><td></td></tr><?php endif; ?>
        <?php foreach ($a[$k] as $z): ?><tr><td><?php if (!empty($z['konto'])): ?><span class="mr-2 font-mono text-xs text-leise"><?= e($z['konto']) ?></span><?php endif; ?><?= e($z['name']) ?></td><td class="zahl"><?= geld($z['netto']) ?></td></tr><?php endforeach; ?>
        <tr class="summe"><td>Summe <?= $name ?></td><td class="zahl"><?= geld($a[$summe]) ?></td></tr>
        </tbody>
      </table>
    </section>
  <?php endforeach; ?>
</div>
<section class="karte mt-6 max-w-2xl">
  <table class="tabelle">
    <tbody>
      <tr><td>Betriebseinnahmen</td><td class="zahl"><?= geld($a['summe_einnahmen']) ?></td></tr>
      <tr><td>− Betriebsausgaben</td><td class="zahl"><?= geld($a['summe_ausgaben']) ?></td></tr>
      <tr class="summe"><td><?= $a['gewinn'] >= 0 ? 'Gewinn' : 'Verlust' ?></td><td class="zahl <?= $a['gewinn'] >= 0 ? 'text-plus' : 'text-minus' ?>"><?= geld($a['gewinn']) ?></td></tr>
      <?php if (!$kleinunternehmer): ?>
        <tr><td>Vereinnahmte Umsatzsteuer</td><td class="zahl"><?= geld($a['umsatzsteuer']) ?></td></tr>
        <tr><td>− Gezahlte Vorsteuer</td><td class="zahl"><?= geld($a['vorsteuer']) ?></td></tr>
        <tr class="summe"><td>Umsatzsteuer-Zahllast</td><td class="zahl"><?= geld($a['zahllast']) ?></td></tr>
      <?php endif; ?>
      <?php if ($a['ust_gezahlt'] !== 0 || $a['ust_erstattet'] !== 0): ?>
        <tr><td>An das Finanzamt gezahlte Umsatzsteuer</td><td class="zahl"><?= geld($a['ust_gezahlt']) ?></td></tr>
        <tr><td>Vom Finanzamt erstattete Umsatzsteuer</td><td class="zahl"><?= geld($a['ust_erstattet']) ?></td></tr>
      <?php endif; ?>
      <?php if ($a['anschaffungen'] !== 0): ?><tr><td>Anschaffungen Anlagevermögen (netto, keine Betriebsausgabe)</td><td class="zahl"><?= geld($a['anschaffungen']) ?></td></tr><?php endif; ?>
    </tbody>
  </table>
  <p class="px-5 py-3 text-xs text-leise">Vereinfachte Darstellung nach dem Zufluss-/Abflussprinzip, Gewinn auf Nettobasis. Die Umsatzsteuer wird getrennt ausgewiesen; für die Anlage EÜR beim Finanzamt gelten die amtlichen Zeilen.</p>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
