<?php
declare(strict_types=1);
// App „Wissensdatenbank“: Suche und Liste der Artikel.
require __DIR__ . '/_wissen.php';

$q = trim((string)($_GET['q'] ?? ''));
$kategorieId = (int)($_GET['kategorie'] ?? 0);
$schlagwort = trim((string)($_GET['schlagwort'] ?? ''));
$mitUeberholt = isset($_GET['ueberholt']);
$mitEntwurf = isset($_GET['entwuerfe']);
$sortierung = ($_GET['sortierung'] ?? '') === 'neueste' ? 'neueste' : 'relevanz';
$seite = max(1, (int)($_GET['seite'] ?? 1));
$zustaende = ['veroeffentlicht'];
if ($mitUeberholt) {
    $zustaende[] = 'ueberholt';
}
if ($mitEntwurf) {
    $zustaende[] = 'entwurf';
}
$fehler = '';
$ergebnis = ['treffer' => [], 'gesamt' => 0];
try {
    $ergebnis = $wissen->suchen($q, ['kategorie' => $kategorieId ?: null, 'schlagwort' => $schlagwort, 'zustaende' => $zustaende], $seite, $q === '' ? 'neueste' : $sortierung);
} catch (EingabeFehler $ex) {
    $fehler = $ex->getMessage();
}
$kategorien = $wissen->kategorien();
$seiten = max(1, (int)ceil($ergebnis['gesamt'] / Wissen::PRO_SEITE));
$parameter = array_filter(['q' => $q, 'kategorie' => $kategorieId ?: '', 'schlagwort' => $schlagwort, 'ueberholt' => $mitUeberholt ? '1' : '', 'entwuerfe' => $mitEntwurf ? '1' : '',
    'sortierung' => $sortierung === 'neueste' ? 'neueste' : ''], fn($v) => $v !== '');
$gefiltert = $parameter !== [];

$titel = 'Wissensdatenbank';
$unter = 'suche';
$kopfAktionen = $kategorien === []
    ? ''
    : '<a class="btn btn-primaer" href="' . e(url('wissen/bearbeiten.php', ['neu' => 1] + ($kategorieId ? ['kategorie' => $kategorieId] : []))) . '">Neuer Artikel</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<form method="get" class="karte mb-5 flex flex-wrap items-end gap-3 p-4">
  <div class="min-w-64 flex-1"><label class="label" for="q">Suche</label>
    <input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Wort oder mehrere Wörter, auch Teile wie „Reklam“ …" autofocus></div>
  <div><label class="label" for="kategorie">Kategorie</label>
    <select class="select w-52" id="kategorie" name="kategorie"><?= optionen(['' => 'Alle'] + array_column($kategorien, 'name', 'id'), $kategorieId ?: '') ?></select></div>
  <div><label class="label" for="schlagwort">Schlagwort</label><input class="input w-40" id="schlagwort" name="schlagwort" value="<?= e($schlagwort) ?>"></div>
  <?php if ($q !== ''): ?>
    <div><label class="label" for="sortierung">Sortierung</label>
      <select class="select w-40" id="sortierung" name="sortierung"><?= optionen(['relevanz' => 'Beste Treffer', 'neueste' => 'Neueste'], $sortierung) ?></select></div>
  <?php endif; ?>
  <div class="flex flex-wrap items-center gap-4 pb-2 text-sm">
    <label class="flex items-center gap-2"><input type="checkbox" name="ueberholt" value="1" class="accent-akzent" <?= $mitUeberholt ? 'checked' : '' ?>> auch überholte</label>
    <label class="flex items-center gap-2"><input type="checkbox" name="entwuerfe" value="1" class="accent-akzent" <?= $mitEntwurf ? 'checked' : '' ?>> auch <?= $istAdmin ? 'alle' : 'meine' ?> Entwürfe</label>
  </div>
  <button class="btn btn-rand">Suchen</button>
  <?php if ($gefiltert): ?><a class="btn btn-geist" href="<?= e(url('wissen/index.php')) ?>">Zurücksetzen</a><?php endif; ?>
</form>

<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-4" role="alert"><?= e($fehler) ?></div><?php endif; ?>

<?php if ($kategorien === []): ?>
  <div class="leer"><?= $istAdmin
      ? 'Noch keine Kategorie. Lege unter <a href="' . e(url('wissen/kategorien.php')) . '">Kategorien</a> die erste an, dann kannst du Artikel schreiben.'
      : 'Es gibt noch keine Artikel. Ein Administrator legt zuerst die Kategorien an.' ?></div>
<?php else: ?>
  <p class="mb-3 text-sm text-leise"><?= $ergebnis['gesamt'] ?> <?= $ergebnis['gesamt'] === 1 ? 'Artikel' : 'Artikel' ?><?= $q !== '' ? ' zu „' . e($q) . '“' : '' ?></p>
  <section class="grid gap-3">
    <?php if ($ergebnis['treffer'] === [] && $fehler === ''): ?>
      <div class="leer"><?= $gefiltert ? 'Nichts gefunden. Probiere ein kürzeres Wort oder entferne einen Filter.' : 'Noch keine veröffentlichten Artikel. Mit „Neuer Artikel“ schreibst du den ersten.' ?></div>
    <?php endif; ?>
    <?php foreach ($ergebnis['treffer'] as $t): [$statusText, $statusKlasse] = wissenStatus($t['status']); ?>
      <article class="karte p-4">
        <h2 class="font-kopf text-base font-semibold"><a class="text-tinte no-underline hover:underline" href="<?= e(url('wissen/artikel.php', ['id' => $t['artikel_id']])) ?>"><?= e($t['titel']) ?></a></h2>
        <p class="mt-1 flex flex-wrap items-center gap-2 text-xs text-leise"><span><?= e($t['nummer_text']) ?></span><span>· <?= e($t['kategorie']) ?></span>
          <?php if ($t['status'] !== 'veroeffentlicht'): ?><span class="badge <?= $statusKlasse ?>"><?= e($statusText) ?></span><?php endif; ?></p>
        <?php if ($t['auszug'] !== ''): ?><p class="mt-2 text-sm text-text [&_mark]:rounded [&_mark]:bg-akzent-hauch [&_mark]:px-0.5 [&_mark]:text-tinte"><?= $t['auszug'] /* maskiert, nur <mark> von Wissen::suchen */ ?></p><?php endif; ?>
        <?php if ($t['anhang_treffer'] !== []): ?><p class="mt-2 text-xs text-leise">Gefunden in Anhang: <?= e(implode(', ', $t['anhang_treffer'])) ?></p><?php endif; ?>
      </article>
    <?php endforeach; ?>
  </section>
  <?php if ($seiten > 1): ?>
    <nav class="mt-5 flex flex-wrap items-center gap-2 text-sm" aria-label="Seiten">
      <?php for ($s = 1; $s <= $seiten; $s++): ?>
        <a class="btn btn-klein <?= $s === $seite ? 'btn-primaer' : 'btn-rand' ?>" href="<?= e(url('wissen/index.php', $parameter + ['seite' => $s])) ?>"<?= $s === $seite ? ' aria-current="page"' : '' ?>><?= $s ?></a>
      <?php endfor; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
