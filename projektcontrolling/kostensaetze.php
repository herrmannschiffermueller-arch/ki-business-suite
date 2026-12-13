<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = adminPflicht();
$cp = new ControllingProjekt(db(), $ich['org_id']);

if (ctlAdminPost()) {
    try {
        $cp->kostensaetzeSpeichern((array)($_POST['satz'] ?? []));
        flash('Kostensätze gespeichert.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('projektcontrolling/kostensaetze.php');
}

$saetze = $cp->kostensaetze();
$vorschlaege = $cp->vorschlaege($ich['org']);
$personen = [0 => 'Standardsatz (für alle ohne eigenen Satz und für Planstunden)'];
foreach ((new Benutzer(db(), $ich['org_id']))->liste() as $b) {
    if ((int)$b['aktiv'] === 1 || isset($saetze[(int)$b['id']])) {
        $personen[(int)$b['id']] = $b['name'];
    }
}

$titel = 'Interne Kostensätze';
$app = 'projektcontrolling';
$unterNav = ctlReiter($app, true);
$unter = 'kostensaetze';
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte"><div class="karte-inhalt">
  <p class="hilfe mb-4">Was eine Stunde die Organisation kostet – nicht der Verkaufspreis. Nur Administratoren sehen diese Seite. Ein leeres Feld entfernt den Satz.<?= $vorschlaege !== [] ? ' Vorschläge stammen aus Monatsgehalt plus Zuschlag je Arbeitsstunde.' : '' ?></p>
  <form method="post"><?= csrfFeld() ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Person</th><th>Kostensatz je Stunde (€)</th><?php if ($vorschlaege !== []): ?><th class="zahl">Vorschlag</th><?php endif; ?></tr></thead>
      <tbody><?php foreach ($personen as $id => $name): ?>
        <tr><td class="text-tinte"><label for="satz-<?= $id ?>"><?= e($name) ?></label></td>
          <td><input class="input h-9 w-36 text-right tabular-nums" id="satz-<?= $id ?>" name="satz[<?= $id ?>]" value="<?= isset($saetze[$id]) ? e(Geld::format($saetze[$id])) : '' ?>" inputmode="decimal"></td>
          <?php if ($vorschlaege !== []): ?><td class="zahl"><?= isset($vorschlaege[$id]) ? e(ctlEuro($vorschlaege[$id])) : '–' ?></td><?php endif; ?></tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <button class="btn btn-primaer mt-4">Kostensätze speichern</button>
  </form>
</div></section>
<?php require __DIR__ . '/../includes/fuss.php';
