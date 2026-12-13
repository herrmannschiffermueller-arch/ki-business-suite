<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$best = new Bestellungen(db(), $orgId);
$lieferanten = new Lieferanten(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$b = $id > 0 ? $best->nachId($id) : null;
if ($id > 0 && ($b === null || $b['status'] !== 'entwurf')) {
    http_response_code($b === null ? 404 : 403);
    exit($b === null ? 'Bestellung nicht gefunden.' : 'Nur ein Entwurf lässt sich bearbeiten.');
}
$leer = ['bezeichnung' => '', 'menge' => '', 'einheit' => 'Stk', 'preis' => ''];
$w = $b ? ['kontakt_id' => $b['kontakt_id'], 'angebot_id' => $b['angebot_id'], 'liefertermin' => (string)$b['liefertermin'], 'bemerkung' => (string)$b['bemerkung'],
    'positionen' => array_map(fn($p) => ['bezeichnung' => $p['bezeichnung'], 'menge' => rtrim(rtrim(number_format((float)$p['menge'], 3, ',', ''), '0'), ','), 'einheit' => $p['einheit'], 'preis' => Geld::format((int)$p['preis_cent'])], $best->positionen($id))]
    : ['kontakt_id' => (int)($_GET['lieferant'] ?? 0), 'angebot_id' => '', 'liefertermin' => '', 'bemerkung' => '', 'positionen' => [$leer]];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    $pos = [];
    foreach ((array)($_POST['bezeichnung'] ?? []) as $i => $bez) {
        $pos[] = ['bezeichnung' => (string)$bez, 'menge' => (string)($_POST['menge'][$i] ?? ''), 'einheit' => (string)($_POST['einheit'][$i] ?? ''), 'preis' => (string)($_POST['preis'][$i] ?? '')];
    }
    $w = ['kontakt_id' => (int)($_POST['kontakt_id'] ?? 0), 'angebot_id' => $w['angebot_id'], 'liefertermin' => trim((string)($_POST['liefertermin'] ?? '')),
        'bemerkung' => trim((string)($_POST['bemerkung'] ?? '')), 'positionen' => $pos ?: [$leer]];
    try {
        $neu = $best->speichern($b ? $id : null, $w, $ich['benutzer_id']);
        flash('Bestellung gespeichert.');
        umleiten('bestellungen/ansehen.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$auswahl = [];
foreach ($lieferanten->liste() as $l) {
    $auswahl[$l['id']] = $l['name'];
}
$w['positionen'][] = $leer;
$w['positionen'][] = $leer;
$titel = $b ? 'Bestellung ' . $b['nummer'] . ' bearbeiten' : 'Neue Bestellung';
$app = 'bestellungen';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($auswahl === []): ?>
  <p class="hinweis max-w-3xl">Es gibt noch keine Lieferanten. <a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lege zuerst einen Lieferanten an.</a></p>
<?php else: ?>
<form method="post" class="karte max-w-4xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-3"><label class="label" for="f-kontakt">Lieferant *</label><select class="select" id="f-kontakt" name="kontakt_id" required><option value="">– wählen –</option><?= optionen($auswahl, (int)$w['kontakt_id']) ?></select></div>
    <div class="sm:col-span-3"><label class="label" for="f-termin">Gewünschter Liefertermin</label><input class="input" id="f-termin" type="date" name="liefertermin" value="<?= e((string)$w['liefertermin']) ?>"></div>
    <div class="sm:col-span-6">
      <p class="label">Positionen (Netto-Einzelpreis in €)</p>
      <div class="grid gap-2">
        <?php foreach ($w['positionen'] as $i => $p): ?>
          <div class="grid grid-cols-[1fr_5.5rem_5rem_7rem] gap-2">
            <input class="input" name="bezeichnung[]" value="<?= e($p['bezeichnung']) ?>" maxlength="200" placeholder="Bezeichnung" aria-label="Bezeichnung Position <?= $i + 1 ?>">
            <input class="input" name="menge[]" value="<?= e($p['menge']) ?>" inputmode="decimal" placeholder="Menge" aria-label="Menge Position <?= $i + 1 ?>">
            <input class="input" name="einheit[]" value="<?= e($p['einheit']) ?>" maxlength="12" placeholder="Einheit" aria-label="Einheit Position <?= $i + 1 ?>">
            <input class="input" name="preis[]" value="<?= e($p['preis']) ?>" inputmode="decimal" placeholder="Preis" aria-label="Preis Position <?= $i + 1 ?>">
          </div>
        <?php endforeach; ?>
      </div>
      <p class="hilfe mt-1">Leere Zeilen werden übergangen. Zum Hinzufügen weiterer Positionen speichern und erneut bearbeiten.</p>
    </div>
    <div class="sm:col-span-6"><label class="label" for="f-bem">Bemerkung (intern)</label><input class="input" id="f-bem" name="bemerkung" maxlength="2000" value="<?= e((string)$w['bemerkung']) ?>"></div>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e($b ? url('bestellungen/ansehen.php', ['id' => $id]) : url('bestellungen/index.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer">Speichern</button>
  </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
