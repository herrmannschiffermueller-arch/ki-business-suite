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
$dateien = new VertragDateien(db(), $ich['org_id']);
$weg = [];

if (istPost()) {
    // Ist die Anfrage größer als post_max_size, kommt sie leer an – sonst sähe das wie ein Sicherheitsfehler aus.
    $zuGross = $_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
    if (!$zuGross) {
        csrfPruefen();
    }
    if (isset($_POST['loeschen']) && $v) {
        $vertraege->loeschen($id);
        flash('Vertrag gelöscht.');
        umleiten('vertraege/index.php');
    }
    $w = array_merge($w, array_map(fn($x) => is_string($x) ? trim($x) : '', $_POST));
    $weg = array_map('intval', (array)($_POST['datei_weg'] ?? []));
    try {
        if ($zuGross) {
            throw new EingabeFehler(VertragDateien::zuGross());
        }
        // Erst alle Dateien prüfen, damit eine abgelehnte keinen halb gespeicherten Vertrag hinterlässt
        $neueDateien = VertragDateien::uploadsLesen($_FILES['dateien'] ?? null);
        $bleiben = array_filter($v ? $dateien->liste($id) : [], fn($d) => !in_array($d['id'], $weg, true));
        if (count($bleiben) + count($neueDateien) > VertragDateien::MAX_ANZAHL) {
            throw new EingabeFehler('Je Vorgang sind höchstens ' . VertragDateien::MAX_ANZAHL . ' Dateien möglich.');
        }
        $neu = $vertraege->speichern($v ? $id : null, $w);
        foreach ($weg as $dateiId) {
            $dateien->loeschen($neu, $dateiId);
        }
        foreach ($neueDateien as [$inhalt, $name]) {
            $dateien->speichern($neu, (int)$ich['benutzer_id'], $inhalt, $name);
        }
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
$kiDa = EinkaufAgent::verfuegbar($ich['org']);
$zusatzSkripte = $kiDa ? ['js/spracheingabe.js', 'js/vertrag-lesen.js'] : ['js/spracheingabe.js'];
$vorhanden = $v ? $dateien->liste($id) : [];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($auswahl === []): ?>
  <p class="hinweis max-w-3xl">Es gibt noch keine Lieferanten. <a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lege zuerst einen Lieferanten an.</a></p>
<?php else: ?>
<form method="post" enctype="multipart/form-data" class="karte max-w-3xl"<?php if ($kiDa): ?> data-vertrag-lesen="<?= $v ? $id : 0 ?>" data-lesen-ziel="<?= e(url('vertraege/auslesen.php')) ?>"<?php endif; ?>>
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-3"><label class="label" for="f-kontakt">Lieferant *</label><select class="select" id="f-kontakt" name="kontakt_id" required><option value="">– wählen –</option><?= optionen($auswahl, (int)$w['kontakt_id']) ?></select></div>
    <div class="sm:col-span-3"><label class="label" for="f-titel">Titel *</label><input class="input" id="f-titel" name="titel" data-sprache="text" value="<?= e((string)$w['titel']) ?>" maxlength="150" required placeholder="z. B. Rahmenvertrag Edelstahlband"></div>
    <div class="sm:col-span-2"><label class="label" for="f-beginn">Beginn *</label><input class="input" id="f-beginn" type="date" name="beginn" value="<?= e((string)$w['beginn']) ?>" required></div>
    <div class="sm:col-span-2"><label class="label" for="f-ende">Ende (leer = unbefristet)</label><input class="input" id="f-ende" type="date" name="ende" value="<?= e((string)$w['ende']) ?>"></div>
    <div class="sm:col-span-2"><label class="label" for="f-volumen">Volumen pro Jahr in €</label><input class="input" id="f-volumen" name="volumen" inputmode="decimal" value="<?= e((string)$w['volumen']) ?>"></div>
    <div class="sm:col-span-3"><label class="label" for="f-frist">Kündigungsfrist (Tage vor Ende)</label><input class="input" id="f-frist" name="kuendigungsfrist" inputmode="numeric" value="<?= e((string)$w['kuendigungsfrist']) ?>"></div>
    <div class="sm:col-span-3"><label class="label" for="f-verl">Automatische Verlängerung (Monate, 0 = keine)</label><input class="input" id="f-verl" name="verlaengerung" inputmode="numeric" value="<?= e((string)$w['verlaengerung']) ?>"></div>
    <div class="sm:col-span-6"><label class="label" for="f-text">Vertragstext (für Prüfkatalog und KI-Analyse)</label><textarea class="input" id="f-text" name="text" data-sprache="text" rows="12" maxlength="60000" placeholder="Vertragstext hier einfügen"><?= e((string)$w['text']) ?></textarea></div>
    <div class="sm:col-span-6">
      <label class="label" for="f-dateien">Dateien zum Vertrag</label>
      <input class="input" id="f-dateien" type="file" name="dateien[]" multiple accept="<?= e(VertragDateien::endungen()) ?>" aria-describedby="f-dateien-hilfe">
      <p class="hilfe mt-1" id="f-dateien-hilfe">PDF, Word, Excel, PowerPoint, OpenDocument, Bilder, TXT oder CSV; höchstens <?= VertragDateien::MAX_ANZAHL ?> Dateien mit je <?= VertragDateien::MAX_BYTES / 1048576 ?> MB. <?= $kiDa ? '„Mit KI auslesen“ schickt die Datei an das KI-Modell eurer Organisation und füllt das Formular vor. Prüfkatalog und KI-Analyse arbeiten mit dem Feld „Vertragstext“.' : 'Prüfkatalog und KI-Analyse lesen nur den Vertragstext, nicht die Dateien.' ?></p>
      <?php if ($kiDa): ?><button type="button" class="btn btn-rand mt-2 hidden" data-lesen-neu>Mit KI auslesen und ausfüllen</button><?php endif; ?>
      <?php if ($vorhanden !== []): ?>
        <ul class="mt-3 divide-y divide-linie rounded-md border border-linie text-sm">
          <?php foreach ($vorhanden as $d): ?>
            <li class="flex flex-wrap items-center justify-between gap-3 px-3 py-2">
              <a class="min-w-0 break-all font-medium underline" href="<?= e(url('vertraege/datei.php', ['id' => $d['id']])) ?>"><?= e($d['name']) ?></a>
              <?php if ($kiDa): ?><button type="button" class="btn btn-rand btn-klein ml-auto" data-lesen-datei="<?= $d['id'] ?>">Mit KI auslesen</button><?php endif; ?>
              <label class="flex min-h-11 items-center gap-2 text-leise"><input type="checkbox" name="datei_weg[]" value="<?= $d['id'] ?>"<?= in_array($d['id'], $weg, true) ? ' checked' : '' ?>> beim Speichern entfernen</label>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
    <?php if ($kiDa): ?><div class="hinweis sm:col-span-6 hidden" role="status" data-lesen-status></div><?php endif; ?>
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
