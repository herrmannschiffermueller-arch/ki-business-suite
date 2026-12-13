<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$konten = new DpKonten(db(), $orgId);
if (istPost()) {
    csrfPruefen();
    try {
        if (($_POST['aktion'] ?? '') === 'neu') {
            $konten->anlegen(trim((string)$_POST['nummer']), (string)$_POST['bezeichnung'], (string)$_POST['art']);
            flash('Konto ' . trim((string)$_POST['nummer']) . ' angelegt.');
        } else {
            $konten->aendern((int)$_POST['id'], (string)$_POST['bezeichnung'], !empty($_POST['aktiv']));
            flash('Konto gespeichert.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/kontenplan.php', ['suche' => $_GET['suche'] ?? '']);
}

$suche = trim((string)($_GET['suche'] ?? ''));
$liste = $konten->liste($suche);
$bearbeiten = (int)($_GET['bearbeiten'] ?? 0);
$titel = 'Kontenplan (' . Kontenrahmen::name($kontenrahmen) . ')';
$unter = 'kontenplan';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
  <section class="karte">
    <form method="get" class="flex gap-2 border-b border-linie p-4"><input class="input" name="suche" value="<?= e($suche) ?>" placeholder="Nummer oder Bezeichnung suchen"><button class="btn btn-rand">Suchen</button></form>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Nummer</th><th>Bezeichnung</th><th>Art</th><th>Steuer</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($liste as $k): ?>
        <?php if ($bearbeiten === (int)$k['id']): ?>
          <tr><td colspan="5">
            <form method="post" class="flex flex-wrap items-center gap-3"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
              <span class="font-medium"><?= e($k['nummer']) ?></span>
              <input class="input min-w-64 flex-1" name="bezeichnung" value="<?= e($k['bezeichnung']) ?>" required>
              <label class="flex items-center gap-1.5 text-sm"><input type="checkbox" name="aktiv" value="1" <?= $k['aktiv'] ? 'checked' : '' ?>> aktiv</label>
              <button class="btn btn-primaer btn-klein">Speichern</button>
            </form>
          </td></tr>
        <?php else: ?>
          <tr class="<?= $k['aktiv'] ? '' : 'text-leise' ?>">
            <td class="font-medium"><?= e($k['nummer']) ?></td><td><?= e($k['bezeichnung']) ?><?= $k['aktiv'] ? '' : ' <span class="badge">inaktiv</span>' ?></td>
            <td class="text-leise"><?= e($k['art']) ?></td><td class="text-leise"><?= e($k['ust_schluessel'] ? DpBuchungen::UST_BEZEICHNUNG[$k['ust_schluessel']] : '') ?></td>
            <td class="text-right"><a class="btn btn-geist btn-klein" href="<?= e(url('fibu/kontenplan.php', ['suche' => $suche, 'bearbeiten' => $k['id']])) ?>">Bearbeiten</a></td>
          </tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Konto anlegen</h2></div>
    <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?><input type="hidden" name="aktion" value="neu">
      <div><label class="label" for="nummer">Nummer</label><input class="input" id="nummer" name="nummer" inputmode="numeric" pattern="\d{4,5}" required></div>
      <div><label class="label" for="bez">Bezeichnung</label><input class="input" id="bez" name="bezeichnung" required></div>
      <div><label class="label" for="art">Art</label><select class="select" id="art" name="art"><?= optionen(array_combine(DpKonten::ARTEN, DpKonten::ARTEN), 'aufwand') ?></select>
        <p class="hilfe">Klasse 0–1 aktiv, 2–3 passiv, 4 Ertrag, 5–6 Aufwand, 7 Ertrag oder Aufwand, 9 neutral.</p></div>
      <button class="btn btn-primaer w-full">Anlegen</button>
    </form>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
