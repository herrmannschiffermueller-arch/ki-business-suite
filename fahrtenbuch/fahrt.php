<?php
declare(strict_types=1);
// App „Fahrtenbuch“: Fahrt erfassen, ändern oder löschen. Abgerechnet wird in der App „Reisekosten“.
require __DIR__ . '/_fahrtenbuch.php';
$id = (int)($_GET['id'] ?? 0);
$t = $id > 0 ? $fb->fahrt($id) : null;
if ($id > 0 && $t === null) {
    flash('Fahrt nicht gefunden.', 'fehler');
    umleiten('fahrtenbuch/index.php');
}
$gesperrt = $t !== null ? $fb->gesperrt($t) : null;
$fahrzeuge = $fb->fahrzeuge($t === null);
$fahrer = $fb->fahrerListe($t === null);
if ($fahrzeuge === [] || $fahrer === []) {
    flash('Bitte zuerst mindestens ein Fahrzeug und einen Fahrer anlegen.', 'fehler');
    umleiten('fahrtenbuch/index.php');
}
if ($t !== null) {
    $w = $t;
} else {
    $meiner = $fb->fahrerVonBenutzer($ich['benutzer_id']);
    $fz = (int)$fahrzeuge[0]['id'];
    $w = ['datum' => date('Y-m-d'), 'fahrzeug_id' => $fz, 'fahrer_id' => (int)($meiner['id'] ?? $fahrer[0]['id']), 'art' => 'dienst',
        'km_start' => (string)$fb->letzterKmStand($fz), 'km_ende' => '', 'start_ort' => '', 'ziel' => '', 'zweck' => '', 'partner' => ''];
}
$fehler = '';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['loeschen']) && $t !== null) {
        try {
            $fb->loeschen($id);
            flash('Fahrt gelöscht.');
            umleiten('fahrtenbuch/index.php');
        } catch (EingabeFehler $ex) {
            $fehler = $ex->getMessage();
        }
    } else {
        $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
        try {
            $neuId = $fb->speichern($t !== null ? $id : null, $w, $ich['benutzer_id']);
            workflowNachFahrt($neuId);
            $g = $fb->fahrt($neuId);
            flash('Fahrt gespeichert.' . ($g['art'] === 'dienst' && appAn('reisekosten') ? ' Kilometergeld und Pauschalen rechnet ihr in der App „Reisekosten“ ab.' : ''));
            umleiten('fahrtenbuch/index.php', ['jahr' => substr($g['datum'], 0, 4)]);
        } catch (EingabeFehler $ex) {
            $fehler = $ex->getMessage();
        }
    }
}

$titel = $t !== null ? 'Fahrt vom ' . datumDe($t['datum']) : 'Neue Fahrt';
$unter = 'fahrten';
$zusatzSkripte = ['js/fahrtenbuch.js'];
require __DIR__ . '/../includes/kopf.php';
$kmStaende = [];
foreach ($fahrzeuge as $f) {
    $kmStaende[(int)$f['id']] = ['km' => $fb->letzterKmStand((int)$f['id'], $id), 'halter' => $f['halter']];
}
$feld = fn(string $name, string $label, string $typ = 'text', string $extra = '') => '<div><label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '" ' . $extra . '></div>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($gesperrt !== null): ?><div class="hinweis hinweis-info mb-5 max-w-3xl" role="status"><?= e($gesperrt) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl" data-fahrt
  data-km-staende="<?= e((string)json_encode($kmStaende)) ?>" data-neu="<?= $t === null ? '1' : '0' ?>">
  <?= csrfFeld() ?>
  <fieldset class="contents"<?= $gesperrt !== null ? ' disabled' : '' ?>>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <fieldset class="sm:col-span-6">
      <legend class="label">Art der Fahrt</legend>
      <div class="grid gap-3 sm:grid-cols-2">
        <?php foreach (['dienst' => 'Ziel und Zweck sind Pflicht. Abgerechnet wird in der App „Reisekosten“.', 'privat' => 'Wird nur protokolliert.'] as $a => $hilfe): ?>
          <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-linie bg-flaeche p-3 hover:border-akzent/60 has-[:checked]:border-akzent has-[:checked]:bg-akzent-hauch/40">
            <input type="radio" name="art" value="<?= $a ?>" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]"<?= $w['art'] === $a ? ' checked' : '' ?>>
            <span><span class="block text-sm font-medium text-tinte"><?= e(Fahrtenbuch::ARTEN[$a]) ?></span><span class="block text-xs leading-snug text-leise"><?= e($hilfe) ?></span></span>
          </label>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <div class="sm:col-span-2"><?= $feld('datum', 'Datum', 'date', 'required') ?></div>
    <div class="sm:col-span-2"><label class="label" for="f-fahrzeug">Fahrzeug</label><select class="select" id="f-fahrzeug" name="fahrzeug_id"><?php foreach ($fahrzeuge as $f): ?><option value="<?= (int)$f['id'] ?>"<?= (int)$f['id'] === (int)$w['fahrzeug_id'] ? ' selected' : '' ?>><?= e(Fahrtenbuch::fahrzeugName($f)) ?><?= $f['halter'] === 'betrieb' ? ' (Firmenwagen)' : '' ?></option><?php endforeach; ?></select></div>
    <div class="sm:col-span-2"><label class="label" for="f-fahrer">Fahrer</label><select class="select" id="f-fahrer" name="fahrer_id"><?= optionen(array_column($fahrer, 'name', 'id'), (int)$w['fahrer_id']) ?></select></div>
    <div class="sm:col-span-2"><?= $feld('km_start', 'km-Stand Beginn', 'text', 'inputmode="numeric" required') ?></div>
    <div class="sm:col-span-2"><?= $feld('km_ende', 'km-Stand Ende', 'text', 'inputmode="numeric" required' . ($t === null ? ' autofocus' : '')) ?></div>
    <div class="sm:col-span-2"><p class="label">Gefahren</p><p class="flex h-10 items-center text-sm font-medium tabular-nums text-tinte" data-km-anzeige>–</p></div>
    <div class="sm:col-span-3"><?= $feld('start_ort', 'Start', 'text', 'maxlength="150" placeholder="z. B. Büro Rothenburg"') ?></div>
    <div class="sm:col-span-3"><?= $feld('ziel', 'Ziel (Ort, Straße)', 'text', 'maxlength="150"') ?></div>
    <div class="sm:col-span-3" data-nur-dienst><?= $feld('zweck', 'Zweck der Fahrt', 'text', 'maxlength="255" placeholder="z. B. Kundentermin, Montage"') ?></div>
    <div class="sm:col-span-3" data-nur-dienst><?= $feld('partner', 'Besuchter Geschäftspartner', 'text', 'maxlength="150"') ?></div>
  </div>
  </fieldset>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <div><?php if ($t !== null && $gesperrt === null): ?><button name="loeschen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Fahrt vom <?= e(datumDe($t['datum'])) ?> löschen?">Löschen</button><?php endif; ?></div>
    <div class="flex gap-2"><a class="btn btn-rand" href="<?= e(url('fahrtenbuch/index.php')) ?>"><?= $gesperrt === null ? 'Abbrechen' : 'Zurück' ?></a><?php if ($gesperrt === null): ?><button class="btn btn-primaer">Speichern</button><?php endif; ?></div>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
