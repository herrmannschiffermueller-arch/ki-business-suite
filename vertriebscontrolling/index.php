<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$cv = new ControllingVertrieb(db(), $ich['org_id']);
$jahr = ctlJahr();
$bis = ctlMonat($jahr);
$z = $cv->zielerreichung($jahr, $bis);
$p = $cv->prognose($jahr);
$t = $cv->trichter($jahr);
$k = $cv->kunden($jahr);
$f = $z['firma'];

$titel = 'Vertriebscontrolling';
$app = 'vertriebscontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'uebersicht';
$kopfAktionen = ctlWahl($jahr, $bis);
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= ctlKachel('Umsatz bis ' . Ausgaben::MONAT[$bis], ctlEuro($f['ist_bis']),
      $f['quote'] !== null ? e(ctlProzent($f['quote'])) . ' vom Ziel ' . e(ctlEuro($f['ziel_bis'])) . ' ' . ctlAbweichung($f['ist_bis'] - $f['ziel_bis'], $f['ist_bis'] >= $f['ziel_bis']) : 'Noch kein Umsatzziel für ' . $jahr) ?>
  <?= ctlKachel('Jahresprognose ' . $jahr, ctlEuro($p['prognose']), $p['deckung'] !== null ? 'deckt ' . e(ctlProzent($p['deckung'])) . ' des Jahresziels' : 'Ist plus gewichtete Pipeline') ?>
  <?= ctlKachel('Abschlussquote ' . $jahr, ctlProzent($t['quote']), $t['gewonnen'] . ' gewonnen, ' . $t['verloren'] . ' verloren') ?>
  <?= ctlKachel('Anteil der drei größten Kunden', ctlProzent($k['top3']), 'größter Kunde ' . e(ctlProzent($k['top1']))) ?>
</div>
<div class="grid gap-5 xl:grid-cols-3">
  <section class="karte xl:col-span-2">
    <div class="karte-kopf"><h2 class="karte-titel">Handlungsbedarf</h2></div>
    <div class="karte-inhalt grid gap-2 text-sm">
      <?php if ($t['schritte'] === [] && $t['liegen'] === [] && $p['ohne_datum']['anzahl'] === 0): ?><p class="text-leise">Nichts liegen geblieben.</p><?php endif; ?>
      <?php if ($t['schritte'] !== []): ?><p><a class="font-medium text-tinte underline" href="<?= e(url('vertriebscontrolling/trichter.php', ['jahr' => $jahr])) ?>"><?= count($t['schritte']) ?> überfällige nächste Schritte</a></p><?php endif; ?>
      <?php if ($t['liegen'] !== []): ?><p><a class="font-medium text-tinte underline" href="<?= e(url('vertriebscontrolling/trichter.php', ['jahr' => $jahr])) ?>"><?= count($t['liegen']) ?> Chancen seit über <?= ControllingVertrieb::LIEGT_TAGE ?> Tagen in derselben Phase</a></p><?php endif; ?>
      <?php if ($p['ohne_datum']['anzahl'] > 0): ?><p><a class="font-medium text-tinte underline" href="<?= e(url('vertriebscontrolling/prognose.php', ['jahr' => $jahr])) ?>"><?= $p['ohne_datum']['anzahl'] ?> offene Chancen ohne erwarteten Abschluss</a> <span class="text-leise">(gewichtet <?= e(ctlEuro($p['ohne_datum']['gewichtet'])) ?>, nicht in der Prognose)</span></p><?php endif; ?>
      <?php if ($k['verloren'] !== []): ?><p><a class="font-medium text-tinte underline" href="<?= e(url('vertriebscontrolling/kunden.php', ['jahr' => $jahr])) ?>"><?= count($k['verloren']) ?> Kunden aus <?= $jahr - 1 ?> noch ohne Umsatz</a></p><?php endif; ?>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Auswertungen</h2></div>
    <div class="karte-inhalt grid gap-3 text-sm">
      <p><a class="font-medium text-tinte underline" href="<?= e(url('vertriebscontrolling/ziele.php', ['jahr' => $jahr])) ?>">Umsatzziele</a><br><span class="text-leise">Ziel und Ist, gesamt und je Person</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('vertriebscontrolling/prognose.php', ['jahr' => $jahr])) ?>">Prognose</a><br><span class="text-leise">Ist plus gewichtete Pipeline</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('vertriebscontrolling/trichter.php', ['jahr' => $jahr])) ?>">Trichter</a><br><span class="text-leise">Phasen, Quote, Verweildauer</span></p>
      <p><a class="font-medium text-tinte underline" href="<?= e(url('vertriebscontrolling/kunden.php', ['jahr' => $jahr])) ?>">Kunden (ABC)</a><br><span class="text-leise">Umsatzverteilung und Veränderung</span></p>
    </div>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
