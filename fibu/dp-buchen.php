<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$konten = new DpKonten(db(), $orgId);
$buchungen = new DpBuchungen(db(), $orgId);
$datum = date('Y-m-d');
$text = '';
$zeilen = [['konto' => '', 'soll' => '', 'haben' => '', 'ust' => ''], ['konto' => '', 'soll' => '', 'haben' => '', 'ust' => '']];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    $datum = trim((string)($_POST['datum'] ?? ''));
    $text = trim((string)($_POST['text'] ?? ''));
    $zeilen = [];
    foreach ((array)($_POST['zeilen'] ?? []) as $z) {
        $z = array_map(fn($v) => trim((string)$v), (array)$z + ['konto' => '', 'soll' => '', 'haben' => '', 'ust' => '']);
        if ($z['konto'] === '' && $z['soll'] === '' && $z['haben'] === '') {
            continue;
        }
        $zeilen[] = $z;
    }
    try {
        $daten = [];
        foreach ($zeilen as $i => $z) {
            $nummer = DpKonten::nummerAusText($z['konto']) ?? $z['konto'];
            $daten[] = ['konto' => $nummer, 'soll' => $z['soll'] === '' ? 0 : Geld::parse($z['soll']), 'haben' => $z['haben'] === '' ? 0 : Geld::parse($z['haben']), 'ust' => $kleinunternehmer ? '' : $z['ust']];
        }
        $beleg = fibuBelegLesen($fibuArchiv);
        $id = $buchungen->buchen($datum, $text, $daten);
        $nr = (string)$buchungen->buchung($id)['belegnummer'];
        flash('Gebucht: ' . $nr . ' – ' . $text . '.' . fibuBelegAblegen($fibuArchiv, $beleg, 'dp_buchung', $id, $datum, $nr));
        umleiten('fibu/dp-buchen.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
    while (count($zeilen) < 2) {
        $zeilen[] = ['konto' => '', 'soll' => '', 'haben' => '', 'ust' => ''];
    }
}

$titel = 'Buchen';
$unter = 'buchen';
$zusatzSkripte = ['js/dp-buchen.js', 'js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
$ustOptionen = ['' => '–'] + ($kleinunternehmer ? [] : DpBuchungen::UST_BEZEICHNUNG);
?>
<datalist id="konten-liste">
  <?php foreach ($konten->liste('', true) as $k): ?><option value="<?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?>"></option><?php endforeach; ?>
</datalist>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte" id="dp-buchen" enctype="multipart/form-data">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-[11rem_1fr]">
    <div><label class="label" for="datum">Datum</label><input class="input" type="date" id="datum" name="datum" value="<?= e($datum) ?>" required></div>
    <div><label class="label" for="text">Buchungstext</label><input class="input" id="text" name="text" data-sprache="text" value="<?= e($text) ?>" maxlength="255" required placeholder="z. B. Eingangsrechnung Bürobedarf"></div>
    <?php if ($fibuArchiv !== null): ?>
      <div class="sm:col-span-2"><label class="label" for="beleg">Beleg (optional)</label>
        <input class="input" type="file" id="beleg" name="beleg" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv">
        <p class="hilfe">PDF oder Bild der Rechnung bzw. Quittung, höchstens <?= Archiv::MAX_BYTES / 1048576 ?> MB. Wird unveränderlich im Archiv abgelegt (8 Jahre).</p></div>
    <?php endif; ?>
  </div>
  <div class="overflow-x-auto border-t border-linie">
    <table class="tabelle min-w-[720px]">
      <thead><tr><th class="w-[45%]">Konto</th><th class="zahl">Soll</th><th class="zahl">Haben</th><th>Steuer</th><th></th></tr></thead>
      <tbody id="zeilen">
        <?php foreach ($zeilen as $i => $z): ?>
          <tr data-zeile>
            <td><input class="input" name="zeilen[<?= $i ?>][konto]" value="<?= e($z['konto']) ?>" list="konten-liste" placeholder="Nummer oder Name" aria-label="Konto" autocomplete="off"></td>
            <td><input class="input zahl" name="zeilen[<?= $i ?>][soll]" value="<?= e($z['soll']) ?>" inputmode="decimal" aria-label="Soll" data-soll></td>
            <td><input class="input zahl" name="zeilen[<?= $i ?>][haben]" value="<?= e($z['haben']) ?>" inputmode="decimal" aria-label="Haben" data-haben></td>
            <td><select class="select" name="zeilen[<?= $i ?>][ust]" aria-label="Steuerschlüssel"><?= optionen($ustOptionen, $z['ust']) ?></select></td>
            <td class="text-right"><button type="button" class="btn btn-geist btn-klein" data-entfernen aria-label="Zeile entfernen">×</button></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="summe"><td><button type="button" class="btn btn-rand btn-klein" id="zeile-dazu">Zeile hinzufügen</button></td><td class="zahl" id="summe-soll">0,00</td><td class="zahl" id="summe-haben">0,00</td><td colspan="2" id="differenz" class="text-sm"></td></tr></tfoot>
    </table>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-3 border-t border-linie px-5 py-4">
    <p class="max-w-xl text-xs text-leise">Mit Steuerschlüssel gilt der Betrag als Brutto; die Steuer wird automatisch auf das Steuerkonto gebucht. Vorsteuer gehört ins Soll, Umsatzsteuer ins Haben.</p>
    <button class="btn btn-primaer">Buchen</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
