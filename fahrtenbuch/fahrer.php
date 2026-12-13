<?php
declare(strict_types=1);
// App „Fahrtenbuch“ (Administratoren): Fahrer anlegen und ändern – Name, Unternehmer oder Arbeitnehmer (bestimmt die Buchung), Benutzer.
require __DIR__ . '/_fahrtenbuch.php';
adminPflicht();
$neu = ['name' => '', 'art' => 'arbeitnehmer', 'benutzer_id' => 0];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    $d = array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST);
    try {
        $fb->fahrerSpeichern($id > 0 ? $id : null, $d);
        flash($id > 0 ? 'Fahrer gespeichert.' : 'Fahrer „' . $d['name'] . '“ angelegt.');
        umleiten('fahrtenbuch/fahrer.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
        if ($id === 0) {
            $neu = array_merge($neu, $d);
        }
    }
}
$titel = 'Fahrer';
$unter = 'fahrer';
require __DIR__ . '/../includes/kopf.php';
$liste = $fb->fahrerListe();
$benutzer = [0 => '– kein Benutzer –'] + array_column((new Benutzer(db(), $ich['org_id']))->liste(), 'name', 'id');
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
  <section class="karte">
    <?php if ($liste === []): ?>
      <div class="p-5"><div class="leer">Noch keine Fahrer. Legt rechts den ersten an.</div></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Name, Art und Benutzer</th></tr></thead>
        <tbody>
        <?php foreach ($liste as $f): $fid = (int)$f['id']; ?>
          <tr><td class="p-0">
            <form method="post" class="grid items-end gap-2 px-4 py-3 md:grid-cols-[1fr_12rem_1fr_auto]"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $fid ?>">
              <div><label class="sr-only" for="n-<?= $fid ?>">Name</label><input class="input font-medium" id="n-<?= $fid ?>" name="name" value="<?= e($f['name']) ?>" maxlength="120" required></div>
              <div><label class="sr-only" for="a-<?= $fid ?>">Art</label><select class="select" id="a-<?= $fid ?>" name="art"><?= optionen(Fahrtenbuch::FAHRER_ARTEN, $f['art']) ?></select></div>
              <div><label class="sr-only" for="u-<?= $fid ?>">Benutzer</label><select class="select" id="u-<?= $fid ?>" name="benutzer_id"><?= optionen($benutzer, (int)$f['benutzer_id']) ?></select></div>
              <div class="flex items-center gap-2">
                <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" name="aktiv" value="1" <?= (int)$f['aktiv'] === 1 ? 'checked' : '' ?>> aktiv</label>
                <button class="btn btn-rand btn-klein">Speichern</button>
              </div>
            </form>
          </td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Fahrer anlegen</h2></div>
    <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
      <div><label class="label" for="f-name">Name</label><input class="input" id="f-name" name="name" value="<?= e($neu['name']) ?>" maxlength="120" required></div>
      <div>
        <label class="label" for="f-art">Art</label>
        <select class="select" id="f-art" name="art"><?= optionen(Fahrtenbuch::FAHRER_ARTEN, $neu['art']) ?></select>
        <p class="hilfe">Bestimmt die Buchung: Unternehmer – Reisekosten Unternehmer an Privateinlage; Arbeitnehmer – Reisekosten Arbeitnehmer an Verbindlichkeiten aus Lohn und Gehalt (Erstattung mit der nächsten Abrechnung).</p>
      </div>
      <div>
        <label class="label" for="f-benutzer">Benutzer der Suite</label>
        <select class="select" id="f-benutzer" name="benutzer_id"><?= optionen($benutzer, (int)$neu['benutzer_id']) ?></select>
        <p class="hilfe">Optional: Neue Fahrten dieses Benutzers sind dann mit ihm als Fahrer vorbelegt.</p>
      </div>
      <button class="btn btn-primaer w-full">Anlegen</button>
    </form>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
