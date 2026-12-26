<?php
declare(strict_types=1);
// App „Wissensdatenbank“: fällige Prüfungen und – für Administratoren – zur Freigabe vorgelegte Entwürfe.
require __DIR__ . '/_wissen.php';

if (istPost()) {
    csrfPruefen();
    try {
        $wissen->pruefungBestaetigen((int)($_POST['artikel'] ?? 0));
        flash('Die Prüfung ist bestätigt. Die nächste Prüfung ist neu terminiert.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('wissen/pruefen.php');
}
$zurFreigabe = $wissen->zurFreigabe();
$zuPruefen = $wissen->zuPruefen();

$titel = 'Zu prüfen';
$unter = 'pruefen';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($istAdmin): ?>
  <section class="karte mb-6">
    <div class="karte-kopf"><h2 class="karte-titel">Zur Freigabe vorgelegt</h2><span class="badge"><?= count($zurFreigabe) ?></span></div>
    <?php if ($zurFreigabe === []): ?>
      <div class="p-5"><div class="leer">Nichts zur Freigabe vorgelegt.</div></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Artikel</th><th>Von</th><th>Vorgelegt</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($zurFreigabe as $z): ?>
          <tr>
            <td><a class="font-medium text-tinte no-underline hover:underline" href="<?= e(url('wissen/bearbeiten.php', ['fassung' => $z['fassung_id']])) ?>"><?= e($z['titel']) ?></a>
              <span class="block text-xs text-leise"><?= e($z['nummer_text']) ?><?= $z['neu'] ? ' · neuer Artikel' : ' · neue Fassung' ?></span></td>
            <td><?= e($z['autor_name']) ?></td>
            <td class="whitespace-nowrap tabular-nums"><?= e(wissenZeit($z['geaendert_am'])) ?></td>
            <td class="text-right"><a class="btn btn-rand btn-klein" href="<?= e(url('wissen/bearbeiten.php', ['fassung' => $z['fassung_id']])) ?>">Prüfen und freigeben</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<section class="karte">
  <div class="karte-kopf"><h2 class="karte-titel">Fällige Prüfungen</h2><span class="badge"><?= count($zuPruefen) ?></span></div>
  <?php if ($zuPruefen === []): ?>
    <div class="p-5"><div class="leer">Keine Prüfung fällig. Den Prüfer und den Rhythmus legt ein Administrator je Artikel fest.</div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Artikel</th><th>Kategorie</th><th>Prüfer</th><th>Fällig seit</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($zuPruefen as $z): ?>
        <tr>
          <td><a class="font-medium text-tinte no-underline hover:underline" href="<?= e(url('wissen/artikel.php', ['id' => $z['artikel_id']])) ?>"><?= e($z['titel']) ?></a>
            <span class="block text-xs text-leise"><?= e($z['nummer_text']) ?></span></td>
          <td><?= e($z['kategorie']) ?></td>
          <td><?= e($z['pruefer_name'] !== '' ? $z['pruefer_name'] : '–') ?></td>
          <td class="whitespace-nowrap tabular-nums"><?= e(datumDe($z['naechste_pruefung'])) ?></td>
          <td class="text-right">
            <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="artikel" value="<?= (int)$z['artikel_id'] ?>">
              <button class="btn btn-rand btn-klein">Ist aktuell</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
