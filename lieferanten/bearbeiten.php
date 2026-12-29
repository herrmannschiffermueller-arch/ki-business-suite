<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$lieferanten = new Lieferanten(db(), $ich['org_id']);

$w = array_fill_keys(['firmenname', 'email', 'telefon', 'fax', 'strasse', 'plz', 'ort', 'land', 'website', 'ust_id', 'notiz', 'anrede', 'kontaktperson', 'iban'], '') + [];
$w['land'] = 'Deutschland';
// Mit ?id= wird ein vorhandener Lieferant geändert
$id = (int)($_GET['id'] ?? 0);
$alt = $id > 0 ? $lieferanten->lieferant($id) : null;
if ($id > 0 && $alt === null) {
    http_response_code(404);
    exit('Lieferant nicht gefunden.');
}
if ($alt !== null) {
    $w = array_merge($w, $alt);
}
$fehler = '';
$gelesen = false;
$dateien = new EingangsrechnungDateien(db(), $ich['org_id']);
$kiDa = $alt === null && EinkaufAgent::verfuegbar($ich['org']);
$dateiId = 0;

if (istPost()) {
    try {
        if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new EingabeFehler(EingangsrechnungDateien::zuGross());
        }
        csrfPruefen();
        $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
        // Nur eine noch freie Datei der eigenen Organisation weiterreichen
        $datei = $dateien->info((int)($_POST['datei'] ?? 0));
        $dateiId = $datei !== null && $datei['rechnung_id'] === null ? $datei['id'] : 0;
        if (($_POST['aktion'] ?? '') === 'auslesen') {
            if (!$kiDa) {
                throw new EingabeFehler('Der KI-Assistent ist nicht eingeschaltet.');
            }
            [$inhalt, $name] = EingangsrechnungDateien::uploadLesen($_FILES['rechnung'] ?? null);
            $dateiId = $dateien->speichern($ich['benutzer_id'], $inhalt, $name);
            $datei = $dateien->lesen($dateiId);
            $w = array_merge($w, (new EinkaufAgent(db(), $ich['org_id']))->lieferantDateiAuslesen($datei['inhalt'], $datei['mime']));
            $gelesen = true;
        } elseif ($alt !== null) {
            $lieferanten->bearbeiten($id, array_intersect_key($w, $_POST));
            flash('Änderungen gespeichert.');
            umleiten('lieferanten/ansehen.php', ['id' => $id]);
        } else {
            $id = $lieferanten->anlegen($w);
            flash('Lieferant angelegt.');
            if ($dateiId > 0 && appAn('eingangsrechnungen')) {
                umleiten('lieferanten/ansehen.php', ['id' => $id, 'datei' => $dateiId]);
            }
            if ($dateiId > 0) {
                $dateien->loeschen($dateiId);
            }
            umleiten('lieferanten/ansehen.php', ['id' => $id]);
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$aehnlich = $gelesen ? $lieferanten->aehnliche((string)$w['firmenname'], (string)$w['ust_id']) : [];

$titel = $alt === null ? 'Neuer Lieferant' : $alt['firmenname'] . ' bearbeiten';
$app = 'lieferanten';
$zusatzSkripte = ['js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
$feld = fn(string $name, string $label, string $typ = 'text', string $extra = ''): string =>
    '<div><label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '" maxlength="' . (Kontakte::FELDER[$name] ?? 255) . '" ' . $extra . '></div>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($gelesen): ?><div class="hinweis hinweis-ok mb-5 max-w-3xl" role="status">Aus der Rechnung ausgefüllt. Bitte alle Werte prüfen und dann „Lieferant anlegen“ wählen.</div><?php endif; ?>
<?php if ($aehnlich !== []): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert">Diesen Lieferanten gibt es vielleicht schon: <?= e(implode(', ', $aehnlich)) ?>. Bitte vor dem Anlegen prüfen.</div><?php endif; ?>
<?php if ($alt === null): ?>
<section class="karte mb-5 max-w-3xl">
  <div class="karte-inhalt">
    <h2 class="mb-2 text-base font-semibold text-tinte">Aus Rechnung ausfüllen</h2>
    <?php if ($kiDa): ?>
      <form method="post" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="auslesen">
        <div class="min-w-0 flex-1 basis-64"><label class="label" for="f-rechnung">Rechnungsdatei</label>
          <input class="input" id="f-rechnung" type="file" name="rechnung" accept="application/pdf,image/jpeg,image/png,image/webp,.pdf,.jpg,.jpeg,.png,.webp" required aria-describedby="rechnung-hilfe"></div>
        <button class="btn btn-rand">Daten auslesen</button>
      </form>
      <p class="hilfe" id="rechnung-hilfe">PDF oder Foto bzw. Scan, höchstens <?= (int)(EingangsrechnungDateien::MAX_BYTES / 1048576) ?> MB. Die Datei geht an das KI-Modell eurer Organisation und füllt das Formular unten aus.</p>
    <?php else: ?>
      <p class="text-sm text-leise">Mit eingeschaltetem KI-Assistenten (Einstellungen → KI-Assistent → „Mit KI-Modell“) lassen sich die Daten aus einer Rechnung auslesen.</p>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?><input type="hidden" name="datei" value="<?= (int)$dateiId ?>">
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-4"><?= $feld('firmenname', 'Firmenname *', 'text', 'required autofocus data-sprache="text"') ?></div>
    <div class="sm:col-span-2"><label class="label" for="f-liefnr">Lieferantennummer</label><input class="input" id="f-liefnr" type="text"<?= $alt === null ? ' placeholder="wird automatisch vergeben" disabled' : ' name="lieferantennummer" maxlength="20" required value="' . e((string)$w['lieferantennummer']) . '"' ?>></div>
    <div class="sm:col-span-2"><label class="label" for="f-anrede">Anrede</label><select class="select" id="f-anrede" name="anrede"><?= optionen(array_combine(Kontakte::ANREDEN, ['–', 'Frau', 'Herr', 'Divers']), (string)$w['anrede']) ?></select></div>
    <div class="sm:col-span-4"><label class="label" for="f-kontaktperson">Kontakt</label><input class="input" id="f-kontaktperson" name="kontaktperson" maxlength="100" data-sprache="text" value="<?= e((string)$w['kontaktperson']) ?>" aria-describedby="kontakt-hilfe"><p class="hilfe mt-1" id="kontakt-hilfe">Mit Anrede genügt der Nachname („Müller“), ohne Anrede bitte den vollen Namen eintragen. Leer: „Sehr geehrte Damen und Herren“.</p></div>
    <div class="sm:col-span-2"><?= $feld('email', 'E-Mail', 'email') ?></div>
    <div class="sm:col-span-2"><?= $feld('telefon', 'Telefon', 'tel') ?></div>
    <div class="sm:col-span-2"><?= $feld('fax', 'Faxnummer', 'tel') ?></div>
    <div class="sm:col-span-6"><?= $feld('strasse', 'Straße und Hausnummer', 'text', 'data-sprache="text"') ?></div>
    <div class="sm:col-span-2"><?= $feld('plz', 'PLZ') ?></div>
    <div class="sm:col-span-4"><?= $feld('ort', 'Ort', 'text', 'data-sprache="text"') ?></div>
    <div class="sm:col-span-3"><div><label class="label" for="f-land">Land</label><?= Laender::auswahl((string)$w['land']) ?></div></div>
    <div class="sm:col-span-3"><?= $feld('ust_id', 'USt-IdNr.') ?></div>
    <div class="sm:col-span-6"><?= $feld('website', 'Website', 'text', 'inputmode="url"') ?></div>
    <div class="sm:col-span-6"><?= $feld('iban', 'IBAN (für Überweisungen)', 'text', 'autocomplete="off"') ?></div>
    <div class="sm:col-span-6"><label class="label" for="f-notiz">Notiz</label><textarea class="input" id="f-notiz" name="notiz" rows="3" maxlength="5000" data-sprache="text"><?= e((string)$w['notiz']) ?></textarea></div>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e($alt === null ? url('lieferanten/index.php') : url('lieferanten/ansehen.php', ['id' => $id])) ?>">Abbrechen</a>
    <button class="btn btn-primaer"><?= $alt === null ? 'Lieferant anlegen' : 'Änderungen speichern' ?></button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
