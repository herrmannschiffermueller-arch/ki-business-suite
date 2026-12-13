<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$jahre = new DpJahre(db(), $orgId);
if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['neu'])) {
            $jahre->anlegen((int)$_POST['neu']);
            flash('Geschäftsjahr ' . (int)$_POST['neu'] . ' angelegt.');
        } elseif (isset($_POST['sperre'])) {
            $j = $jahre->nachId((int)$_POST['sperre']) ?? throw new EingabeFehler('Geschäftsjahr nicht gefunden.');
            $jahre->setzeSperre((int)$j['id'], !(bool)$j['gesperrt']);
            flash('Geschäftsjahr ' . $j['jahr'] . ($j['gesperrt'] ? ' entsperrt.' : ' gesperrt.'));
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/jahre.php');
}
$liste = $jahre->liste();
$naechstes = $liste ? (int)$liste[0]['jahr'] + 1 : (int)date('Y');
$titel = 'Geschäftsjahre';
$unter = 'jahre';
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte max-w-2xl">
  <table class="tabelle">
    <thead><tr><th>Jahr</th><th>Zeitraum</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($liste as $j): ?>
      <tr><td class="font-medium"><?= (int)$j['jahr'] ?></td><td><?= datumDe($j['von']) ?> – <?= datumDe($j['bis']) ?></td>
        <td><?= $j['gesperrt'] ? '<span class="badge badge-minus">gesperrt</span>' : '<span class="badge badge-plus">offen</span>' ?></td>
        <td class="text-right"><form method="post"><?= csrfFeld() ?><button name="sperre" value="<?= (int)$j['id'] ?>" class="btn btn-rand btn-klein"><?= $j['gesperrt'] ? 'Entsperren' : 'Sperren' ?></button></form></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <form method="post" class="flex items-end gap-3 border-t border-linie p-5"><?= csrfFeld() ?>
    <div><label class="label" for="neu">Neues Geschäftsjahr</label><input class="input w-32" type="number" id="neu" name="neu" value="<?= $naechstes ?>" min="1990" max="2100"></div>
    <button class="btn btn-primaer">Anlegen</button>
  </form>
  <p class="px-5 pb-5 text-xs text-leise">Gesperrte Jahre nehmen keine Buchungen und Stornos mehr an. Im neuen Jahr die Anfangsbestände gegen Konto 9000 (Saldenvortrag) buchen.</p>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
