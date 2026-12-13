<?php
declare(strict_types=1);
// App „Fahrtenbuch“: Fahrt erfassen, ändern oder löschen. Dienstfahrten werden automatisch in die FIBU gebucht.
require __DIR__ . '/_fahrtenbuch.php';
$id = (int)($_GET['id'] ?? 0);
$t = $id > 0 ? $fb->fahrt($id) : null;
if ($id > 0 && $t === null) {
    flash('Fahrt nicht gefunden.', 'fehler');
    umleiten('fahrtenbuch/index.php');
}
$e = $fb->einstellungen();
$fahrzeuge = $fb->fahrzeuge($t === null);
$fahrer = $fb->fahrerListe($t === null);
if ($fahrzeuge === [] || $fahrer === []) {
    flash('Bitte zuerst mindestens ein Fahrzeug und einen Fahrer anlegen.', 'fehler');
    umleiten('fahrtenbuch/index.php');
}
$zeit = fn(?string $v) => $v ? date('Y-m-d\TH:i', strtotime($v)) : '';
if ($t !== null) {
    $w = $t;
    $w['abfahrt'] = $zeit($t['abfahrt']);
    $w['rueckkehr'] = $zeit($t['rueckkehr']);
} else {
    $meiner = $fb->fahrerVonBenutzer($ich['benutzer_id']);
    $fz = (int)$fahrzeuge[0]['id'];
    $w = ['datum' => date('Y-m-d'), 'fahrzeug_id' => $fz, 'fahrer_id' => (int)($meiner['id'] ?? $fahrer[0]['id']), 'art' => 'dienst',
        'km_start' => (string)$fb->letzterKmStand($fz), 'km_ende' => '', 'start_ort' => '', 'ziel' => '', 'zweck' => '', 'partner' => '',
        'abfahrt' => '', 'rueckkehr' => '', 'ohne_uebernachtung' => 0, 'fruehstueck' => 0, 'mittag' => 0, 'abend' => 0, 'reisekosten' => $e['reisekosten']];
}
$fehler = '';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['loeschen']) && $t !== null) {
        try {
            $fb->loeschen($id);
            flash('Fahrt gelöscht.' . ($t['buchungen'] !== '' ? ' Die Buchungen in der FIBU wurden storniert.' : ''));
            umleiten('fahrtenbuch/index.php');
        } catch (EingabeFehler $ex) {
            $fehler = $ex->getMessage();
        }
    } else {
        $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
        $w['ohne_uebernachtung'] = !empty($_POST['ohne_uebernachtung']) ? 1 : 0;
        try {
            $neuId = $fb->speichern($t !== null ? $id : null, $w, $ich['benutzer_id']);
            workflowNachFahrt($neuId);
            $g = $fb->fahrt($neuId);
            $betrag = (int)$g['fahrtkosten'] + ($g['reisekosten'] === 'pauschal' ? (int)$g['verpflegung'] : 0);
            flash('Fahrt gespeichert.' . ($g['art'] === 'dienst' && $betrag > 0
                ? ($g['buchungen'] !== '' ? ' ' . geld($betrag) . ' sind in der FIBU gebucht.' : ' Kosten: ' . geld($betrag) . ' (keine FIBU-Buchung, weil die FIBU nicht eingerichtet ist).')
                : '') . ($g['reisekosten'] === 'einzeln' ? ' Die Belege der Reisekosten bitte separat in der FIBU buchen.' : ''));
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
$gebucht = $t !== null && $t['buchungen'] !== '';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl" data-fahrt data-km-satz="<?= $t !== null ? (int)$t['km_satz'] : $e['km_satz'] ?>" data-vma8="<?= $e['vma_8h'] ?>" data-vma24="<?= $e['vma_24h'] ?>"
  data-km-staende="<?= e((string)json_encode($kmStaende)) ?>" data-neu="<?= $t === null ? '1' : '0' ?>">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <fieldset class="sm:col-span-6">
      <legend class="label">Art der Fahrt</legend>
      <div class="grid gap-3 sm:grid-cols-2">
        <?php foreach (['dienst' => 'Kilometergeld und Reisekosten werden berechnet und in die FIBU gebucht.', 'privat' => 'Wird nur protokolliert – keine Kosten, keine Buchung.'] as $a => $hilfe): ?>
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

  <div class="karte-inhalt grid gap-4 border-t border-linie sm:grid-cols-6" data-nur-dienst>
    <h2 class="font-kopf text-base font-semibold text-tinte sm:col-span-6">Reisekosten</h2>
    <div class="sm:col-span-6"><label class="label" for="f-reisekosten">Abrechnung</label><select class="select" id="f-reisekosten" name="reisekosten"><?= optionen(Fahrtenbuch::REISEKOSTEN, (string)$w['reisekosten']) ?></select></div>
    <div class="sm:col-span-3"><?= $feld('abfahrt', 'Abfahrt (Beginn der Abwesenheit)', 'datetime-local') ?></div>
    <div class="sm:col-span-3"><?= $feld('rueckkehr', 'Rückkehr (Ende der Abwesenheit)', 'datetime-local') ?></div>
    <div class="space-y-3 sm:col-span-6" data-nur-pauschal>
      <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="ohne_uebernachtung" value="1" class="size-4 accent-[var(--kbs-akzent)]"<?= (int)$w['ohne_uebernachtung'] === 1 ? ' checked' : '' ?>> Über Mitternacht, aber ohne Übernachtung (zählt als ein Tag)</label>
      <div class="grid gap-4 sm:grid-cols-3">
        <?php foreach (['fruehstueck' => 'Gestellte Frühstücke', 'mittag' => 'Gestellte Mittagessen', 'abend' => 'Gestellte Abendessen'] as $m => $l): ?>
          <div><?= $feld($m, $l, 'number', 'min="0" max="99" step="1"') ?></div>
        <?php endforeach; ?>
      </div>
      <p class="hilfe">Pauschalen (Inland): mehr als 8 Stunden Abwesenheit bzw. An- und Abreisetag <?= geld($e['vma_8h']) ?>, jeder volle Tag <?= geld($e['vma_24h']) ?>. Gestellte Mahlzeiten kürzen um <?= geld(intdiv($e['vma_24h'] * 20, 100)) ?> (Frühstück) bzw. <?= geld(intdiv($e['vma_24h'] * 40, 100)) ?> (Mittag-, Abendessen).</p>
    </div>
    <p class="hilfe sm:col-span-6" data-nur-einzeln>Bei Einzelnachweis bucht das Fahrtenbuch nur das Kilometergeld. Hotel-, Verpflegungs- und Nebenkosten bitte mit den Belegen separat in der FIBU buchen.</p>
  </div>

  <div class="flex flex-wrap items-center justify-between gap-3 border-t border-linie bg-papier/50 px-5 py-4" data-nur-dienst>
    <div class="text-sm text-text" aria-live="polite">
      <span class="text-leise">Kilometergeld</span> <strong class="tabular-nums" data-fahrtkosten>–</strong>
      <span class="mx-2 text-linie">|</span>
      <span class="text-leise">Verpflegung</span> <strong class="tabular-nums" data-verpflegung>–</strong>
    </div>
    <span class="text-xs text-leise">Satz <?= e(Fahrtenbuch::satzText($t !== null ? (int)$t['km_satz'] : $e['km_satz'])) ?> je km<?= $t !== null && (int)$t['km_satz'] !== $e['km_satz'] ? ' (zum Zeitpunkt der Erfassung)' : '' ?></span>
  </div>
  <?php if ($gebucht): ?>
    <p class="border-t border-linie px-5 py-3 text-xs text-leise">Diese Fahrt ist in der FIBU gebucht. Ändern sich Kilometer, Datum, Fahrer oder Reisekosten, wird die Buchung storniert und neu gebucht.</p>
  <?php endif; ?>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <div><?php if ($t !== null): ?><button name="loeschen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Fahrt vom <?= e(datumDe($t['datum'])) ?> löschen?<?= $gebucht ? ' Die Buchungen in der FIBU werden storniert.' : '' ?>">Löschen</button><?php endif; ?></div>
    <div class="flex gap-2"><a class="btn btn-rand" href="<?= e(url('fahrtenbuch/index.php')) ?>">Abbrechen</a><button class="btn btn-primaer">Speichern</button></div>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
