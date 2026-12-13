<?php
declare(strict_types=1);
// Posteingang und Gesendet mit Suche.
require __DIR__ . '/_kommunikation.php';

$suche = trim((string)($_GET['suche'] ?? ''));
$seite = max(1, (int)($_GET['seite'] ?? 1));
$fehler = '';
$liste = ['mails' => [], 'mehr' => false];
if ($konto !== null) {
    try {
        $liste = Kommunikation::liste($konto, $ordner, $suche, $seite);
    } catch (RuntimeException | EingabeFehler $ex) {
        $fehler = postfachMeldung($ex);
    }
}
$link = static fn(array $p): string => url('kommunikation/index.php', $p + ['konto' => $GLOBALS['kontoWahl'], 'ordner' => $GLOBALS['ordner']]);

$titel = 'E-Mail';
if ($konto !== null) {
    $kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('kommunikation/schreiben.php', ['konto' => $kontoWahl])) . '">Neue E-Mail</a>';
}
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($konto === null): ?>
  <div class="leer mx-auto max-w-xl">
    <p class="mb-3 font-medium text-tinte">Noch kein Postfach eingerichtet</p>
    <?php if ($ich['benutzer']['rolle'] === 'admin'): ?>
      <p class="mb-4">Tragt unter „Benutzer-Postfächer“ einmal eure Mailserver ein; danach gibt jede Person unter „Mein Profil“ ihr Postfach-Passwort ein. Für das Postfach der Organisation genügt ein IMAP-Server unter „Postfach“.</p>
      <p class="flex flex-wrap justify-center gap-2"><a class="btn btn-primaer" href="<?= e(url('einstellungen/postfaecher.php')) ?>">Benutzer-Postfächer</a><a class="btn btn-rand" href="<?= e(url('einstellungen/postfach.php')) ?>">Postfach der Organisation</a><a class="btn btn-rand" href="<?= e(url('einstellungen/index.php')) ?>#postfach">Mein Profil</a></p>
    <?php else: ?>
      <p class="mb-4">Gib unter „Mein Profil“ in der Karte „Mein Firmenpostfach“ dein Postfach-Passwort ein. Fehlt die Karte, muss ein Administrator zuerst die Mailserver eintragen.</p>
      <a class="btn btn-primaer" href="<?= e(url('einstellungen/index.php')) ?>#postfach">Mein Profil</a>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="mb-4 flex flex-wrap items-center gap-x-6 gap-y-2">
    <?php if (count($konten) > 1): ?>
      <nav class="reiter" aria-label="Postfach">
        <?php foreach ($konten as $k => $daten): ?>
          <a href="<?= e(url('kommunikation/index.php', ['konto' => $k])) ?>"<?= $k === $kontoWahl ? ' aria-current="page"' : '' ?>><?= e($kontoNamen[$k]) ?></a>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>
    <nav class="reiter" aria-label="Ordner">
      <?php foreach (Kommunikation::ORDNER as $k => $name): ?>
        <a href="<?= e(url('kommunikation/index.php', ['konto' => $kontoWahl, 'ordner' => $k])) ?>"<?= $k === $ordner ? ' aria-current="page"' : '' ?>><?= e($name) ?></a>
      <?php endforeach; ?>
    </nav>
    <span class="truncate text-sm text-leise"><?= e($konto['adresse']) ?></span>
  </div>
  <form method="get" class="mb-4 flex flex-wrap gap-2" role="search">
    <input type="hidden" name="konto" value="<?= e($kontoWahl) ?>"><input type="hidden" name="ordner" value="<?= e($ordner) ?>">
    <label class="sr-only" for="suche">In diesem Ordner suchen</label>
    <input class="input min-w-56 flex-1" id="suche" name="suche" value="<?= e($suche) ?>" placeholder="In diesem Ordner suchen" maxlength="100">
    <button class="btn btn-rand">Suchen</button>
  </form>
  <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-4" role="alert"><?= e($fehler) ?></div><?php endif; ?>
  <section class="karte overflow-hidden">
    <?php if ($liste['mails'] === []): ?>
      <div class="p-5"><div class="leer"><?= $fehler !== '' ? 'Keine Anzeige möglich.' : ($suche !== '' ? 'Keine Treffer.' : 'Dieser Ordner ist leer.') ?></div></div>
    <?php else: ?>
      <ul class="divide-y divide-linie">
        <?php foreach ($liste['mails'] as $m): $neu = !$m['gelesen'] && $ordner === 'eingang'; ?>
          <li class="flex items-center hover:bg-papier<?= $neu ? ' bg-akzent-hauch/30' : '' ?>">
            <a class="grid min-w-0 flex-1 gap-x-4 gap-y-0.5 px-4 py-3 no-underline sm:grid-cols-[14rem_1fr_auto]" href="<?= e(url('kommunikation/ansehen.php', ['konto' => $kontoWahl, 'ordner' => $ordner, 'uid' => $m['uid']])) ?>">
              <span class="truncate text-sm <?= $neu ? 'font-semibold text-tinte' : 'text-text' ?>"><?= $neu ? '<span class="mr-1.5 inline-block size-2 rounded-full bg-akzent align-middle" aria-hidden="true"></span><span class="sr-only">Ungelesen: </span>' : '' ?><?= e($ordner === 'gesendet' ? 'An: ' . $m['an'] : $m['von']) ?></span>
              <span class="truncate text-sm <?= $neu ? 'font-semibold text-tinte' : 'text-leise' ?>"><?= e($m['betreff'] !== '' ? $m['betreff'] : '(ohne Betreff)') ?><?= $m['anhang'] ? ' <span class="badge">Anhang</span>' : '' ?></span>
              <span class="text-xs whitespace-nowrap text-leise sm:text-right"><?= e(mailDatum($m['datum'])) ?></span>
            </a>
            <?php $titelMail = $m['betreff'] !== '' ? $m['betreff'] : '(ohne Betreff)'; ?>
            <?= loeschFormular($kontoWahl, $ordner, (int)$m['uid'], '<button class="btn btn-geist btn-klein" data-bestaetigen="Die E-Mail „' . e($titelMail) . '“ in den Papierkorb verschieben?" title="Löschen" aria-label="E-Mail „' . e($titelMail) . '“ löschen">'
                . '<svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/></svg></button>',
                ['suche' => $suche, 'seite' => $seite], 'shrink-0 px-2') ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <?php if ($seite > 1 || $liste['mehr']): ?>
    <nav class="mt-4 flex justify-between gap-2" aria-label="Seiten">
      <?= $seite > 1 ? '<a class="btn btn-rand" href="' . e($link(['suche' => $suche, 'seite' => $seite - 1])) . '">Neuere</a>' : '<span></span>' ?>
      <?= $liste['mehr'] ? '<a class="btn btn-rand" href="' . e($link(['suche' => $suche, 'seite' => $seite + 1])) . '">Ältere</a>' : '' ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
