<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$jahre = new DpJahre(db(), $orgId);
if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['neu'])) {
            $neu = (int)$_POST['neu'];
            $jahre->anlegen($neu);
            flash("Geschäftsjahr $neu angelegt." . ($jahre->nachJahr($neu - 1) !== null ? ' Die Anfangsbestände übernimmst du unter „Jahresabschluss“.' : ''));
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
        <td><?= $j['gesperrt'] ? '<span class="badge badge-plus">abgeschlossen</span>' : '<span class="badge badge-blau">offen</span>' ?></td>
        <td class="text-right"><a class="btn btn-rand btn-klein" href="<?= e(url('fibu/abschluss.php', ['jahr' => $j['jahr']])) ?>">Jahresabschluss</a></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <form method="post" class="flex items-end gap-3 border-t border-linie p-5"><?= csrfFeld() ?>
    <div><label class="label" for="neu">Neues Geschäftsjahr</label><input class="input w-32" type="number" id="neu" name="neu" value="<?= $naechstes ?>" min="1990" max="2100"></div>
    <button class="btn btn-primaer">Anlegen</button>
  </form>
  <p class="px-5 pb-5 text-xs text-leise">Abgeschlossene Jahre nehmen keine Buchungen und Stornos mehr an. Prüfen, abschließen, wieder öffnen und Anfangsbestände übernehmen: unter „Jahresabschluss“.</p>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
