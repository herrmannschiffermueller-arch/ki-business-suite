<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$kontakte = new Kontakte(db(), $ich['org_id']);

$id = (int)($_GET['id'] ?? 0);
$k = $id > 0 ? $kontakte->nachId($id) : null;
if ($id > 0 && $k === null) {
    http_response_code(404);
    exit('Kontakt nicht gefunden.');
}
$w = $k ?? array_fill_keys(array_keys(Kontakte::FELDER), '') + ['typ' => ($_GET['typ'] ?? '') === 'firma' ? 'firma' : 'person', 'firma_id' => (int)($_GET['firma'] ?? 0) ?: '', 'kontakt_rolle' => '', 'kunde' => 1, 'lieferant' => 0, 'notiz' => '', 'land' => 'Deutschland'];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['loeschen']) && $k) {
        $kontakte->loeschen($id);
        flash('Kontakt „' . Kontakte::name($k) . '“ gelöscht.');
        umleiten('kontakte/index.php');
    }
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    $w['kunde'] = !empty($_POST['kunde']);
    $w['lieferant'] = !empty($_POST['lieferant']);
    try {
        $neu = $kontakte->speichern($k ? $id : null, $w);
        flash('Kontakt gespeichert.');
        umleiten('kontakte/ansehen.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$istFirma = $w['typ'] === 'firma';
$titel = $k ? Kontakte::name($k) . ' bearbeiten' : ($istFirma ? 'Neue Firma' : 'Neue Person');
$app = 'kontakte';
$zusatzSkripte = ['js/kontakt.js'];
require __DIR__ . '/../includes/kopf.php';
$feld = function (string $name, string $label, string $typ = 'text', string $extra = '') use ($w): string {
    return '<div><label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '" maxlength="' . (Kontakte::FELDER[$name] ?? 255) . '" ' . $extra . '></div>';
};
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-3"><label class="label" for="f-typ">Art des Kontakts</label><select class="select" id="f-typ" name="typ" data-kontakt-art><?= optionen(['firma' => 'Firma', 'person' => 'Person'], $w['typ']) ?></select></div>
    <div class="sm:col-span-3"><label class="label" for="f-rolle">Rolle</label><select class="select" id="f-rolle" name="kontakt_rolle"><option value="">– keine –</option><?= optionen(Kontakte::ROLLEN, (string)($w['kontakt_rolle'] ?? '')) ?></select></div>
    <div class="sm:col-span-6" data-nur="firma"><?= $feld('firmenname', 'Firmenname *', 'text', 'required' . ($istFirma ? ' autofocus' : '')) ?></div>
      <div class="sm:col-span-2" data-nur="person"><label class="label" for="f-anrede">Anrede</label><select class="select" id="f-anrede" name="anrede"><?= optionen(array_combine(Kontakte::ANREDEN, ['–', 'Frau', 'Herr', 'Divers']), $w['anrede']) ?></select></div>
      <div class="sm:col-span-2" data-nur="person"><?= $feld('vorname', 'Vorname', 'text', $istFirma ? '' : 'autofocus') ?></div>
      <div class="sm:col-span-2" data-nur="person"><?= $feld('nachname', 'Nachname *', 'text', 'required') ?></div>
      <div class="sm:col-span-3" data-nur="person"><label class="label" for="f-firma">Firma</label><select class="select" id="f-firma" name="firma_id" data-kontakt-firma><option value="">– keine –</option><?= optionen($kontakte->auswahl('firma'), $w['firma_id']) ?></select></div>
      <div class="sm:col-span-3" data-nur="person"><?= $feld('position', 'Position') ?></div>
    <div class="sm:col-span-3"><?= $feld('email', 'E-Mail', 'email') ?></div>
    <div class="sm:col-span-3"><?= $feld('telefon', 'Telefon', 'tel') ?></div>
    <div class="sm:col-span-3" data-nur="person"><?= $feld('mobil', 'Mobil', 'tel') ?></div>
    <div class="sm:col-span-3"><?= $feld('fax', 'Faxnummer', 'tel') ?></div>
    <p class="hilfe self-end pb-2 sm:col-span-3" data-firmen-hinweis>Anschrift und Website kommen aus der gewählten Firma.</p>
    <div class="sm:col-span-3" data-adresse><?= $feld('website', 'Website', 'text', 'inputmode="url"') ?></div>
    <div class="sm:col-span-6" data-adresse><?= $feld('strasse', 'Straße und Hausnummer') ?></div>
    <div class="sm:col-span-2" data-adresse><?= $feld('plz', 'PLZ') ?></div>
    <div class="sm:col-span-4" data-adresse><?= $feld('ort', 'Ort') ?></div>
    <div class="sm:col-span-3" data-adresse><div><label class="label" for="f-land">Land</label><?= Laender::auswahl((string)$w['land']) ?></div></div>
    <div class="sm:col-span-3" data-nur="firma"><?= $feld('ust_id', 'USt-IdNr.') ?></div>
    <?php if (($k['lieferantennummer'] ?? '') !== ''): ?>
      <div class="sm:col-span-3"><label class="label" for="f-liefnr">Lieferantennummer</label><input class="input" id="f-liefnr" type="text" value="<?= e((string)$k['lieferantennummer']) ?>" disabled></div>
    <?php endif; ?>
    <div class="flex gap-6 sm:col-span-6">
      <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="kunde" value="1" class="size-4" <?= $w['kunde'] ? 'checked' : '' ?>> Kunde</label>
      <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="lieferant" value="1" class="size-4" <?= $w['lieferant'] ? 'checked' : '' ?>> Lieferant</label>
    </div>
    <div class="sm:col-span-6"><label class="label" for="f-notiz">Notiz</label><textarea class="textarea" id="f-notiz" name="notiz" maxlength="5000"><?= e((string)$w['notiz']) ?></textarea></div>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <div><?php if ($k): ?><button name="loeschen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Kontakt „<?= e(Kontakte::name($k)) ?>“ wirklich löschen? Verknüpfte Rechnungen behalten ihre Anschrift.">Löschen</button><?php endif; ?></div>
    <div class="flex gap-2"><a class="btn btn-rand" href="<?= e($k ? url('kontakte/ansehen.php', ['id' => $id]) : url('kontakte/index.php')) ?>">Abbrechen</a><button class="btn btn-primaer">Speichern</button></div>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
