<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$lieferanten = new Lieferanten(db(), $ich['org_id']);

$w = array_fill_keys(['firmenname', 'email', 'telefon', 'strasse', 'plz', 'ort', 'land', 'website', 'ust_id', 'notiz'], '') + [];
$w['land'] = 'Deutschland';
$fehler = '';

if (istPost()) {
    csrfPruefen();
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    try {
        $id = $lieferanten->anlegen($w);
        flash('Lieferant angelegt.');
        umleiten('lieferanten/ansehen.php', ['id' => $id]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Neuer Lieferant';
$app = 'lieferanten';
require __DIR__ . '/../includes/kopf.php';
$feld = fn(string $name, string $label, string $typ = 'text', string $extra = ''): string =>
    '<div><label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '" maxlength="' . (Kontakte::FELDER[$name] ?? 255) . '" ' . $extra . '></div>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-6"><?= $feld('firmenname', 'Firmenname *', 'text', 'required autofocus') ?></div>
    <div class="sm:col-span-3"><?= $feld('email', 'E-Mail', 'email') ?></div>
    <div class="sm:col-span-3"><?= $feld('telefon', 'Telefon', 'tel') ?></div>
    <div class="sm:col-span-6"><?= $feld('strasse', 'Straße und Hausnummer') ?></div>
    <div class="sm:col-span-2"><?= $feld('plz', 'PLZ') ?></div>
    <div class="sm:col-span-4"><?= $feld('ort', 'Ort') ?></div>
    <div class="sm:col-span-3"><?= $feld('land', 'Land') ?></div>
    <div class="sm:col-span-3"><?= $feld('ust_id', 'USt-IdNr.') ?></div>
    <div class="sm:col-span-6"><?= $feld('website', 'Website', 'text', 'inputmode="url"') ?></div>
    <div class="sm:col-span-6"><label class="label" for="f-notiz">Notiz</label><textarea class="input" id="f-notiz" name="notiz" rows="3" maxlength="5000"><?= e((string)$w['notiz']) ?></textarea></div>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e(url('lieferanten/index.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer">Lieferant anlegen</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
