<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$vertraege = new Vertraege(db(), $ich['org_id']);
$lieferanten = new Lieferanten(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$v = $id > 0 ? $vertraege->nachId($id) : null;
if ($id > 0 && $v === null) {
    http_response_code(404);
    exit('Vertrag nicht gefunden.');
}
$w = $v ? [
    'kontakt_id' => $v['kontakt_id'], 'titel' => $v['titel'], 'beginn' => $v['beginn'], 'ende' => (string)$v['ende'], 'kuendigungsfrist' => $v['kuendigungsfrist_tage'],
    'verlaengerung' => $v['verlaengerung_monate'], 'volumen' => $v['volumen_cent'] !== null ? Geld::format((int)$v['volumen_cent']) : '', 'text' => (string)$v['text'],
] : ['kontakt_id' => (int)($_GET['lieferant'] ?? 0), 'titel' => '', 'beginn' => date('Y-m-d'), 'ende' => '', 'kuendigungsfrist' => '90', 'verlaengerung' => '12', 'volumen' => '', 'text' => ''];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['loeschen']) && $v) {
        $vertraege->loeschen($id);
        flash('Vertrag gelöscht.');
        umleiten('vertraege/index.php');
    }
    $w = array_merge($w, array_map(fn($x) => is_string($x) ? trim($x) : '', $_POST));
    try {
        $neu = $vertraege->speichern($v ? $id : null, $w);
        flash('Vertrag gespeichert.');
        umleiten('vertraege/ansehen.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$auswahl = [];
foreach ($lieferanten->liste() as $l) {
    $auswahl[$l['id']] = $l['name'];
}
$titel = $v ? 'Vertrag bearbeiten' : 'Neuer Vertrag';
$app = 'vertraege';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($auswahl === []): ?>
  <p class="hinweis max-w-3xl">Es gibt noch keine Lieferanten. <a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lege zuerst einen Lieferanten an.</a></p>
<?php else: ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-3"><label class="label" for="f-kontakt">Lieferant *</label><select class="select" id="f-kontakt" name="kontakt_id" required><option value="">– wählen –</option><?= optionen($auswahl, (int)$w['kontakt_id']) ?></select></div>
    <div class="sm:col-span-3"><label class="label" for="f-titel">Titel *</label><input class="input" id="f-titel" name="titel" value="<?= e((string)$w['titel']) ?>" maxlength="150" required placeholder="z. B. Rahmenvertrag Edelstahlband"></div>
    <div class="sm:col-span-2"><label class="label" for="f-beginn">Beginn *</label><input class="input" id="f-beginn" type="date" name="beginn" value="<?= e((string)$w['beginn']) ?>" required></div>
    <div class="sm:col-span-2"><label class="label" for="f-ende">Ende (leer = unbefristet)</label><input class="input" id="f-ende" type="date" name="ende" value="<?= e((string)$w['ende']) ?>"></div>
    <div class="sm:col-span-2"><label class="label" for="f-volumen">Volumen pro Jahr in €</label><input class="input" id="f-volumen" name="volumen" inputmode="decimal" value="<?= e((string)$w['volumen']) ?>"></div>
    <div class="sm:col-span-3"><label class="label" for="f-frist">Kündigungsfrist (Tage vor Ende)</label><input class="input" id="f-frist" name="kuendigungsfrist" inputmode="numeric" value="<?= e((string)$w['kuendigungsfrist']) ?>"></div>
    <div class="sm:col-span-3"><label class="label" for="f-verl">Automatische Verlängerung (Monate, 0 = keine)</label><input class="input" id="f-verl" name="verlaengerung" inputmode="numeric" value="<?= e((string)$w['verlaengerung']) ?>"></div>
    <div class="sm:col-span-6"><label class="label" for="f-text">Vertragstext (für Prüfkatalog und KI-Analyse)</label><textarea class="input" id="f-text" name="text" rows="12" maxlength="60000" placeholder="Vertragstext hier einfügen"><?= e((string)$w['text']) ?></textarea></div>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e($v ? url('vertraege/ansehen.php', ['id' => $id]) : url('vertraege/index.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer">Speichern</button>
  </div>
</form>
<?php if ($v): ?>
  <form method="post" class="mt-4 max-w-3xl" data-bestaetigen="Vertrag endgültig löschen?"><?= csrfFeld() ?><button class="btn btn-rand" name="loeschen" value="1">Vertrag löschen</button></form>
<?php endif; endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
