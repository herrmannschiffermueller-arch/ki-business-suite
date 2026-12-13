<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('euer');

$euer = new Euer(db(), $orgId);
$w = ['datum' => date('Y-m-d'), 'typ' => $_GET['typ'] ?? 'ausgabe', 'konto_id' => '', 'kategorie_id' => '', 'text' => '', 'brutto' => '', 'ust_satz' => $kleinunternehmer ? '0' : '19'];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    foreach ($w as $k => $_) {
        $w[$k] = trim((string)($_POST[$k] ?? ''));
    }
    try {
        $beleg = fibuBelegLesen($fibuArchiv);
        $id = $euer->buchen([
            'datum' => $w['datum'], 'typ' => $w['typ'], 'konto_id' => (int)$w['konto_id'], 'kategorie_id' => (int)$w['kategorie_id'],
            'text' => $w['text'], 'brutto' => Geld::parse($w['brutto']), 'ust_satz' => (int)$w['ust_satz'],
        ], $kleinunternehmer);
        $b = $euer->buchung($id);
        flash('Gebucht: ' . $b['belegnummer'] . ' – ' . $b['text'] . ' (' . geldDb($b['brutto']) . ').'
            . fibuBelegAblegen($fibuArchiv, $beleg, 'euer_buchung', $id, $w['datum'], (string)$b['belegnummer']));
        umleiten(isset($_POST['weiter']) ? 'fibu/buchen.php' : 'fibu/buchungen.php', isset($_POST['weiter']) ? ['typ' => $w['typ']] : ['jahr' => substr($w['datum'], 0, 4)]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$konten = $euer->konten(true);
$kategorien = $euer->kategorien(null, true);
$titel = 'Neue Buchung';
$unter = 'buchen';
$zusatzSkripte = ['js/euer-buchen.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl" id="euer-buchen" enctype="multipart/form-data">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-5 sm:grid-cols-2">
    <fieldset class="sm:col-span-2">
      <legend class="label">Art</legend>
      <div class="inline-flex rounded-lg border border-linie bg-papier p-1">
        <?php foreach (['einnahme' => 'Einnahme', 'ausgabe' => 'Ausgabe'] as $wert => $text): ?>
          <label class="cursor-pointer rounded-md px-4 py-1.5 text-sm font-medium has-[:checked]:bg-flaeche has-[:checked]:text-tinte has-[:checked]:shadow-sm text-leise">
            <input type="radio" name="typ" value="<?= $wert ?>" class="sr-only" <?= $w['typ'] === $wert ? 'checked' : '' ?>><?= $text ?>
          </label>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <div><label class="label" for="datum">Datum</label><input class="input" type="date" id="datum" name="datum" value="<?= e($w['datum']) ?>" required></div>
    <div><label class="label" for="konto">Konto</label><select class="select" id="konto" name="konto_id" required><?php foreach ($konten as $k): ?><option value="<?= (int)$k['id'] ?>" <?= (string)$k['id'] === $w['konto_id'] ? 'selected' : '' ?>><?= e($k['name']) ?></option><?php endforeach; ?></select></div>
    <div class="sm:col-span-2"><label class="label" for="text">Buchungstext</label><input class="input" id="text" name="text" value="<?= e($w['text']) ?>" maxlength="255" required placeholder="z. B. Büromaterial Schreibwaren Huber"></div>
    <div class="sm:col-span-2">
      <label class="label" for="kategorie">Kategorie</label>
      <select class="select" id="kategorie" name="kategorie_id" required>
        <?php foreach ($kategorien as $k): ?>
          <option value="<?= (int)$k['id'] ?>" data-typ="<?= e($k['typ']) ?>" <?= (string)$k['id'] === $w['kategorie_id'] ? 'selected' : '' ?>><?= e($k['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><label class="label" for="brutto">Betrag brutto (€)</label><input class="input zahl text-left" id="brutto" name="brutto" value="<?= e($w['brutto']) ?>" inputmode="decimal" required placeholder="0,00"></div>
    <div>
      <label class="label" for="ust">Umsatzsteuer</label>
      <select class="select" id="ust" name="ust_satz" <?= $kleinunternehmer ? 'disabled' : '' ?>><?= optionen(['19' => '19 %', '7' => '7 %', '0' => 'ohne (0 %)'], $w['ust_satz']) ?></select>
      <?php if ($kleinunternehmer): ?><input type="hidden" name="ust_satz" value="0"><p class="hilfe">Kleinunternehmer: ohne Umsatzsteuer.</p><?php endif; ?>
    </div>
    <p class="text-sm text-leise sm:col-span-2" id="aufteilung" aria-live="polite"></p>
    <?php if ($fibuArchiv !== null): ?>
      <div class="sm:col-span-2"><label class="label" for="beleg">Beleg (optional)</label>
        <div class="relative">
          <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-leise" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M12 12v6"/><path d="m15 15-3-3-3 3"/></svg>
          <input class="input cursor-pointer py-1.5 pl-10 text-leise file:mr-3 file:h-7 file:cursor-pointer file:rounded-md file:border file:border-linie file:bg-papier file:px-3 file:text-sm file:font-medium file:text-tinte hover:file:bg-flaeche" type="file" id="beleg" name="beleg" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv">
        </div>
        <p class="hilfe">PDF oder Bild der Rechnung bzw. Quittung, höchstens <?= Archiv::MAX_BYTES / 1048576 ?> MB. Wird unveränderlich im Archiv abgelegt (8 Jahre).</p></div>
    <?php endif; ?>
  </div>
  <div class="flex flex-wrap justify-end gap-2 border-t border-linie px-5 py-4">
    <button class="btn btn-rand" name="weiter" value="1">Buchen und nächste</button>
    <button class="btn btn-primaer">Buchen</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
