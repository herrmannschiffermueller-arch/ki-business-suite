<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$aus = new Ausschreibungen(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$a = $id > 0 ? $aus->nachId($id) : null;
if ($id > 0 && ($a === null || $a['status'] !== 'entwurf')) {
    http_response_code($a === null ? 404 : 403);
    exit($a === null ? 'Ausschreibung nicht gefunden.' : 'Nur ein Entwurf lässt sich bearbeiten.');
}
$std = Ausschreibungen::PROFILE['Standard'];
$w = $a ? ['titel' => $a['titel'], 'beschreibung' => (string)$a['beschreibung'], 'frist' => (string)$a['frist'], 'gew_preis' => $a['gew_preis'], 'gew_qualitaet' => $a['gew_qualitaet'], 'gew_lieferung' => $a['gew_lieferung'], 'gew_nachhaltigkeit' => $a['gew_nachhaltigkeit']]
    : ['titel' => '', 'beschreibung' => '', 'frist' => date('Y-m-d', strtotime('+21 days')), 'gew_preis' => $std[0], 'gew_qualitaet' => $std[1], 'gew_lieferung' => $std[2], 'gew_nachhaltigkeit' => $std[3]];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    $w = array_merge($w, array_map(fn($x) => is_string($x) ? trim($x) : '', $_POST));
    try {
        $neu = $aus->speichern($a ? $id : null, $w);
        flash('Ausschreibung gespeichert.');
        umleiten('ausschreibungen/ansehen.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$titel = $a ? 'Ausschreibung bearbeiten' : 'Neue Ausschreibung';
$app = 'ausschreibungen';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-4">
    <div class="sm:col-span-3"><label class="label" for="f-titel">Titel *</label><input class="input" id="f-titel" name="titel" value="<?= e((string)$w['titel']) ?>" maxlength="150" required placeholder="z. B. Rahmenvertrag Edelstahlband 2027"></div>
    <div><label class="label" for="f-frist">Angebotsfrist</label><input class="input" id="f-frist" type="date" name="frist" value="<?= e((string)$w['frist']) ?>"></div>
    <div class="sm:col-span-4"><label class="label" for="f-bed">Bedarf (Menge, Spezifikation, Lieferort, Besonderheiten)</label><textarea class="input" id="f-bed" name="beschreibung" rows="6" maxlength="5000"><?= e((string)$w['beschreibung']) ?></textarea></div>
    <div class="sm:col-span-4">
      <p class="label">Zuschlagskriterien (Gewichte in %, zusammen 100)</p>
      <div class="grid gap-3 sm:grid-cols-4">
        <?php foreach (Ausschreibungen::KRITERIEN as $k => $name): ?>
          <div><label class="label" for="g-<?= e($k) ?>"><?= e($name) ?></label><input class="input" id="g-<?= e($k) ?>" name="gew_<?= e($k) ?>" inputmode="numeric" value="<?= e((string)$w['gew_' . $k]) ?>" required></div>
        <?php endforeach; ?>
      </div>
      <p class="hilfe mt-1">Die Gewichte stehen vor der Veröffentlichung fest und lassen sich danach nicht mehr ändern. So bleibt die Vergabe fair und nachvollziehbar.</p>
    </div>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e($a ? url('ausschreibungen/ansehen.php', ['id' => $id]) : url('ausschreibungen/index.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer">Speichern</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
