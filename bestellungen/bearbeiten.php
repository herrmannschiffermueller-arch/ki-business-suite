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
$dateien = new BestellungDateien(db(), $orgId);
$weg = [];

if (istPost()) {
    // Ist die Anfrage größer als post_max_size, kommt sie leer an – sonst sähe das wie ein Sicherheitsfehler aus.
    $zuGross = $_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
    if (!$zuGross) {
        csrfPruefen();
    }
    $pos = [];
    foreach ((array)($_POST['bezeichnung'] ?? []) as $i => $bez) {
        $pos[] = ['bezeichnung' => (string)$bez, 'menge' => (string)($_POST['menge'][$i] ?? ''), 'einheit' => (string)($_POST['einheit'][$i] ?? ''), 'preis' => (string)($_POST['preis'][$i] ?? '')];
    }
    $w = ['kontakt_id' => (int)($_POST['kontakt_id'] ?? 0), 'angebot_id' => $w['angebot_id'], 'liefertermin' => trim((string)($_POST['liefertermin'] ?? '')),
        'bemerkung' => trim((string)($_POST['bemerkung'] ?? '')), 'positionen' => $pos ?: [$leer]];
    $weg = array_map('intval', (array)($_POST['datei_weg'] ?? []));
    try {
        if ($zuGross) {
            throw new EingabeFehler(BestellungDateien::zuGross());
        }
        // Erst alle Dateien prüfen, damit eine abgelehnte keinen halb gespeicherten Entwurf hinterlässt
        $neueDateien = BestellungDateien::uploadsLesen($_FILES['dateien'] ?? null);
        $bleiben = array_filter($b ? $dateien->liste($id) : [], fn($d) => !in_array($d['id'], $weg, true));
        if (count($bleiben) + count($neueDateien) > BestellungDateien::MAX_ANZAHL) {
            throw new EingabeFehler('Je Vorgang sind höchstens ' . BestellungDateien::MAX_ANZAHL . ' Dateien möglich.');
        }
        $neu = $best->speichern($b ? $id : null, $w, $ich['benutzer_id']);
        foreach ($weg as $dateiId) {
            $dateien->loeschen($neu, $dateiId);
        }
        foreach ($neueDateien as [$inhalt, $name]) {
            $dateien->speichern($neu, (int)$ich['benutzer_id'], $inhalt, $name);
        }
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
$zusatzSkripte = ['js/spracheingabe.js'];
$vorhanden = $b ? $dateien->liste($id) : [];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($auswahl === []): ?>
  <p class="hinweis max-w-3xl">Es gibt noch keine Lieferanten. <a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lege zuerst einen Lieferanten an.</a></p>
<?php else: ?>
<form method="post" enctype="multipart/form-data" class="karte max-w-4xl">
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
    <div class="sm:col-span-6"><label class="label" for="f-bem">Bemerkung (intern)</label><input class="input" id="f-bem" name="bemerkung" data-sprache="text" maxlength="2000" value="<?= e((string)$w['bemerkung']) ?>"></div>
    <div class="sm:col-span-6">
      <label class="label" for="f-dateien">Dateien zur Bestellung</label>
      <input class="input" id="f-dateien" type="file" name="dateien[]" multiple accept="<?= e(BestellungDateien::endungen()) ?>" aria-describedby="f-dateien-hilfe">
      <p class="hilfe mt-1" id="f-dateien-hilfe">PDF, Word, Excel, PowerPoint, OpenDocument, Bilder, TXT oder CSV; höchstens <?= BestellungDateien::MAX_ANZAHL ?> Dateien mit je <?= BestellungDateien::MAX_BYTES / 1048576 ?> MB.</p>
      <?php if ($vorhanden !== []): ?>
        <ul class="mt-3 divide-y divide-linie rounded-md border border-linie text-sm">
          <?php foreach ($vorhanden as $d): ?>
            <li class="flex flex-wrap items-center justify-between gap-3 px-3 py-2">
              <a class="min-w-0 break-all font-medium underline" href="<?= e(url('bestellungen/datei.php', ['id' => $d['id']])) ?>"><?= e($d['name']) ?></a>
              <label class="flex min-h-11 items-center gap-2 text-leise"><input type="checkbox" name="datei_weg[]" value="<?= $d['id'] ?>"<?= in_array($d['id'], $weg, true) ? ' checked' : '' ?>> beim Speichern entfernen</label>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e($b ? url('bestellungen/ansehen.php', ['id' => $id]) : url('bestellungen/index.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer">Speichern</button>
  </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
