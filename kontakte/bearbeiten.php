<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$kontakte = new Kontakte(db(), $ich['org_id']);

$id = (int)($_GET['id'] ?? 0);
$k = $id > 0 ? $kontakte->nachId($id) : null;
if ($id > 0 && $k === null) {
    http_response_code(404);
    exit('Kontakt nicht gefunden.');
}
$w = $k ?? array_fill_keys(array_keys(Kontakte::FELDER), '') + ['typ' => ($_GET['typ'] ?? '') === 'firma' ? 'firma' : 'person', 'firma_id' => (int)($_GET['firma'] ?? 0) ?: '', 'kontakt_rolle' => '', 'erechnung' => 0, 'leitweg_id' => '', 'iban' => '', 'notiz' => '', 'land' => 'Deutschland']
    // Vorauswahl der Zuordnung passend zur Liste, aus der man kommt
    + Kontakte::kennzeichen(['lieferant' => 'kreditor', 'partner' => 'partner', 'sonstige' => 'sonstige'][(string)($_GET['rolle'] ?? '')] ?? 'debitor', false);
$fehler = '';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['loeschen']) && $k) {
        $kontakte->loeschen($id);
        flash('Kontakt „' . Kontakte::name($k) . '“ gelöscht.');
        umleiten('kontakte/index.php');
    }
    $vorher = array_intersect_key($w, array_flip(Kontakte::BEZIEHUNGEN));
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    // Bei Personen mit Firma ist die Zuordnung ausgeblendet und kommt aus der Firma
    $w = array_merge($w, isset($_POST['zuordnung']) ? Kontakte::kennzeichen((string)$_POST['zuordnung'], !empty($_POST['partner'])) : $vorher);
    $w['erechnung'] = !empty($_POST['erechnung']) ? 1 : 0; // ein leeres Häkchen sendet keinen Schlüssel
    try {
        $foto = KontaktFoto::vorbereiten($_FILES['foto'] ?? null, (string)($w['typ'] ?? 'person')); // ungültiges Foto: Fehler, bevor gespeichert wird
        // Bei Personen mit Firma zählt die Einstellung der Firma; ihre eigenen Werte bleiben unberührt
        $eingaben = $w;
        if (($w['typ'] ?? '') === 'person' && !empty($w['firma_id'])) {
            unset($eingaben['erechnung'], $eingaben['leitweg_id']);
        }
        $neu = $kontakte->speichern($k ? $id : null, $eingaben);
        if ($foto !== null) {
            KontaktFoto::speichern(db(), (int)$ich['org_id'], $neu, $foto);
        } elseif ($k && !empty($_POST['foto_entfernen'])) {
            KontaktFoto::entfernen(db(), (int)$ich['org_id'], $neu);
        }
        flash('Kontakt gespeichert.');
        umleiten('kontakte/ansehen.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$istFirma = $w['typ'] === 'firma';
$titel = $k ? Kontakte::name($k) . ' bearbeiten' : ($istFirma ? 'Neue Firma' : 'Neue Person');
$app = 'kontakte';
$zusatzSkripte = ['js/kontakt.js', 'js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
$feld = function (string $name, string $label, string $typ = 'text', string $extra = '') use ($w): string {
    // Spracheingabe (assets/js/spracheingabe.js): Art der Nachbearbeitung je Feld; Felder ohne Eintrag werden als Text übernommen.
    $sprache = ['email' => 'email', 'rechnungsmail' => 'email', 'website' => 'website', 'telefon' => 'telefon', 'mobil' => 'telefon', 'fax' => 'telefon', 'plz' => 'plz', 'ust_id' => 'ust'][$name] ?? 'text';
    return '<div><label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '" maxlength="' . (Kontakte::FELDER[$name] ?? ($name === 'leitweg_id' ? 46 : 255)) . '" data-sprache="' . $sprache . '" ' . $extra . '></div>';
};
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" enctype="multipart/form-data" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-3"><label class="label" for="f-typ">Art des Kontakts</label><select class="select" id="f-typ" name="typ" data-kontakt-art><?= optionen(['firma' => 'Firma', 'person' => 'Person'], $w['typ']) ?></select></div>
    <div class="sm:col-span-3" data-nur="person"><label class="label" for="f-rolle">Rolle</label><select class="select" id="f-rolle" name="kontakt_rolle"><option value="">– keine –</option><?= optionen(Kontakte::ROLLEN, (string)($w['kontakt_rolle'] ?? '')) ?></select></div>
    <div class="sm:col-span-3" data-beziehung><label class="label" for="f-zuordnung">Zuordnung</label><select class="select" id="f-zuordnung" name="zuordnung" data-zuordnung><?= optionen(Kontakte::ZUORDNUNGEN, Kontakte::zuordnung($w)) ?></select>
      <div class="mt-2" data-zugleich><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="partner" value="1" class="size-4" <?= $w['partner'] ? 'checked' : '' ?>> zugleich Partner</label></div></div>
    <div class="sm:col-span-3"><label class="label" for="f-auftrag">Letzter Auftrag am</label><input class="input" type="date" id="f-auftrag" name="letzter_auftrag_am" max="<?= date('Y-m-d') ?>" value="<?= e((string)($w['letzter_auftrag_am'] ?? '')) ?>"><p class="hilfe">Nur nötig, wenn es dazu keine Rechnung in der Suite gibt.</p></div>
    <div class="sm:col-span-6" data-nur="firma"><?= $feld('firmenname', 'Firmenname *', 'text', 'required' . ($istFirma ? ' autofocus' : '')) ?></div>
    <div class="sm:col-span-6" data-rolle="rechnungskontakt"><?= $feld('rechnungsmail', 'Rechnungsmail', 'email') ?><p class="hilfe">Dorthin gehen Rechnungen und Gutschriften, auch wenn sie an die Firma gerichtet sind. Leer lassen, um die normale E-Mail zu verwenden.</p></div>
      <div class="sm:col-span-2" data-nur="person"><label class="label" for="f-anrede">Anrede</label><select class="select" id="f-anrede" name="anrede"><?= optionen(array_combine(Kontakte::ANREDEN, ['–', 'Frau', 'Herr', 'Divers']), $w['anrede']) ?></select></div>
      <div class="sm:col-span-2" data-nur="person"><?= $feld('vorname', 'Vorname', 'text', $istFirma ? '' : 'autofocus') ?></div>
      <div class="sm:col-span-2" data-nur="person"><?= $feld('nachname', 'Nachname *', 'text', 'required') ?></div>
      <div class="sm:col-span-3" data-nur="person"><label class="label" for="f-firma">Firma</label><select class="select" id="f-firma" name="firma_id" data-kontakt-firma><option value="">– keine –</option><?= optionen($kontakte->auswahl('firma'), $w['firma_id']) ?></select></div>
      <div class="sm:col-span-3" data-nur="person"><?= $feld('position', 'Position') ?></div>
    <div class="sm:col-span-3"><?= $feld('email', 'E-Mail', 'email') ?></div>
    <div class="sm:col-span-3"><?= $feld('telefon', 'Telefon', 'tel') ?></div>
    <div class="sm:col-span-3" data-nur="person"><?= $feld('mobil', 'Mobil', 'tel') ?></div>
    <div class="sm:col-span-3"><?= $feld('fax', 'Faxnummer', 'tel') ?></div>
    <p class="hilfe self-end pb-2 sm:col-span-3" data-firmen-hinweis>Anschrift, Website und Zuordnung kommen aus der gewählten Firma.</p>
    <div class="sm:col-span-3" data-adresse><?= $feld('website', 'Website', 'text', 'inputmode="url"') ?></div>
    <div class="sm:col-span-6" data-adresse><?= $feld('strasse', 'Straße und Hausnummer') ?></div>
    <div class="sm:col-span-2" data-adresse><?= $feld('plz', 'PLZ') ?></div>
    <div class="sm:col-span-4" data-adresse><?= $feld('ort', 'Ort') ?></div>
    <div class="sm:col-span-3" data-adresse><div><label class="label" for="f-land">Land</label><?= Laender::auswahl((string)$w['land']) ?></div></div>
    <div class="sm:col-span-3" data-nur="firma"><?= $feld('ust_id', 'USt-IdNr.') ?></div>
    <div class="sm:col-span-3" data-nur="firma"><?= $feld('iban', 'IBAN (für Überweisungen)', 'text', 'autocomplete="off"') ?></div>
    <div class="sm:col-span-3" data-adresse>
      <label class="flex items-center gap-2 text-sm sm:pt-7"><input type="checkbox" name="erechnung" value="1" class="size-4" <?= !empty($w['erechnung']) ? 'checked' : '' ?>> Erhält E-Rechnungen</label>
      <p class="hilfe">Rechnungen gehen zusätzlich als XRechnung mit.</p>
    </div>
    <div class="sm:col-span-3" data-adresse><?= $feld('leitweg_id', 'Leitweg-ID') ?><p class="hilfe">Nur bei Behörden. Mit Leitweg-ID gibt es immer eine E-Rechnung.</p></div>
    <?php if (($k['lieferantennummer'] ?? '') !== ''): ?>
      <div class="sm:col-span-3"><label class="label" for="f-liefnr">Kreditorennummer</label><input class="input" id="f-liefnr" type="text" value="<?= e((string)$k['lieferantennummer']) ?>" disabled></div>
    <?php endif; ?>
    <div class="flex flex-wrap items-center gap-4 sm:col-span-6">
      <input type="hidden" name="MAX_FILE_SIZE" value="<?= KontaktFoto::MAX_BYTES ?>">
      <?php if ($k && !empty($k['foto'])): ?><?= KontaktFoto::html($k, Kontakte::name($k), 'size-20 bg-akzent-hauch') ?><?php endif; ?>
      <div class="min-w-56 flex-1"><label class="label" for="f-foto">Foto (bei Firmen: Logo)</label><input class="input py-1.5" type="file" id="f-foto" name="foto" accept="image/png,image/jpeg,image/webp">
        <p class="hilfe">PNG, JPG oder WebP, höchstens 2 MB. Angaben wie der Aufnahmeort werden aus dem Bild entfernt.</p>
        <?php if ($k && !empty($k['foto'])): ?><label class="mt-2 flex items-center gap-2 text-sm"><input type="checkbox" name="foto_entfernen" value="1" class="size-4"> Foto entfernen</label><?php endif; ?></div>
    </div>
    <div class="sm:col-span-6"><label class="label" for="f-notiz">Notiz</label><textarea class="textarea" id="f-notiz" name="notiz" maxlength="5000" data-sprache="text"><?= e((string)$w['notiz']) ?></textarea></div>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <div><?php if ($k): ?><button name="loeschen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Kontakt „<?= e(Kontakte::name($k)) ?>“ wirklich löschen? Verknüpfte Rechnungen behalten ihre Anschrift.">Löschen</button><?php endif; ?></div>
    <div class="flex gap-2"><a class="btn btn-rand" href="<?= e($k ? url('kontakte/ansehen.php', ['id' => $id]) : url('kontakte/index.php')) ?>">Abbrechen</a><button class="btn btn-primaer">Speichern</button></div>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
