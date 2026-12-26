<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('euer');

$euer = new Euer(db(), $orgId);
$konten = $euer->konten(true);
$erstes = fn(string $art) => (string)(array_values(array_filter($konten, fn($k) => $k['art'] === $art))[0]['id'] ?? '');
// Häufigster Fall vorausgewählt: Barabhebung von der Bank in die Kasse
$w = ['datum' => date('Y-m-d'), 'von' => $erstes('bank'), 'nach' => $erstes('kasse'), 'brutto' => '', 'text' => ''];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    foreach ($w as $k => $_) {
        $w[$k] = trim((string)($_POST[$k] ?? ''));
    }
    try {
        [$abgang, $zugang] = $euer->umbuchen($w['datum'], (int)$w['von'], (int)$w['nach'], Geld::parse($w['brutto']), $w['text']);
        $a = $euer->buchung($abgang);
        $z = $euer->buchung($zugang);
        flash('Umgebucht: ' . geldDb($a['brutto']) . ' von ' . $a['konto'] . ' nach ' . $z['konto'] . ' (' . $a['belegnummer'] . ' und ' . $z['belegnummer'] . ').');
        $kasse = (int)($euer->konto((int)$w['nach'])['art'] === 'kasse' ? $w['nach'] : ($euer->konto((int)$w['von'])['art'] === 'kasse' ? $w['von'] : 0));
        umleiten($kasse ? 'fibu/kassenbuch.php' : 'fibu/buchungen.php', ['jahr' => substr($w['datum'], 0, 4)] + ($kasse ? ['kasse' => $kasse] : []));
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$namen = array_column($konten, 'name', 'id');
$titel = 'Umbuchen';
$unter = 'buchen';
require __DIR__ . '/../includes/kopf.php';

if (count($konten) < 2): ?>
  <div class="leer">Zum Umbuchen braucht es zwei aktive Konten. <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/stammdaten.php')) ?>">Konto anlegen</a></div>
<?php else: ?>
  <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
  <form method="post" class="karte max-w-3xl">
    <?= csrfFeld() ?>
    <div class="karte-inhalt grid gap-5 sm:grid-cols-2">
      <p class="text-sm text-leise sm:col-span-2">Geld zwischen eigenen Konten verschieben, zum Beispiel eine Barabhebung. Es zählt weder als Einnahme noch als Ausgabe.</p>
      <div><label class="label" for="von">Von Konto</label><select class="select" id="von" name="von" required><?= optionen($namen, $w['von']) ?></select></div>
      <div><label class="label" for="nach">Nach Konto</label><select class="select" id="nach" name="nach" required><?= optionen($namen, $w['nach']) ?></select></div>
      <div><label class="label" for="datum">Datum</label><input class="input" type="date" id="datum" name="datum" value="<?= e($w['datum']) ?>" required></div>
      <div><label class="label" for="brutto">Betrag (€)</label><input class="input zahl text-left" id="brutto" name="brutto" value="<?= e($w['brutto']) ?>" inputmode="decimal" required placeholder="0,00" data-zaehler="aus"></div>
      <div class="sm:col-span-2"><label class="label" for="text">Buchungstext (optional)</label><input class="input" id="text" name="text" value="<?= e($w['text']) ?>" maxlength="255" placeholder="z. B. Barabhebung am Automaten"></div>
    </div>
    <div class="flex justify-end border-t border-linie px-5 py-4"><button class="btn btn-primaer">Umbuchen</button></div>
  </form>
<?php endif;
require __DIR__ . '/../includes/fuss.php';
