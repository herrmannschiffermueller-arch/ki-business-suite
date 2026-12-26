<?php
declare(strict_types=1);
// Freigabe (Administratoren): eingereichte Abrechnungen prüfen, einzelne Posten kürzen, zurückgeben oder freigeben.
require __DIR__ . '/_reisekosten.php';
adminPflicht();
$id = (int)($_GET['id'] ?? 0);

if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    try {
        if ($aktion === 'kuerzen') {
            $ablauf->kuerzen($id, (int)($_POST['posten'] ?? 0), (string)($_POST['betrag'] ?? ''), (string)($_POST['grund'] ?? ''),
                array_map(fn($v) => is_string($v) ? $v : '', (array)($_POST['steuer'] ?? [])));
            flash('Posten gekürzt.');
        } elseif ($aktion === 'zurueck') {
            $ablauf->zurueckgeben($id, (string)($_POST['grund'] ?? ''));
            flash('Zurückgegeben. Die Person bekommt eine E-Mail mit dem Grund.');
            umleiten('reisekosten/freigabe.php');
        } elseif ($aktion === 'freigeben') {
            if ($ablauf->freigeben($id, (string)($_POST['stand'] ?? ''))) {
                flash('Freigegeben.');
                umleiten('reisekosten/reise.php', ['id' => $id]);
            }
            flash('Die Abrechnung wurde inzwischen geändert. Bitte prüfe sie noch einmal und gib sie dann frei.', 'fehler');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('reisekosten/freigabe.php', ['id' => $id]);
}

$r = $id > 0 ? rkReise($reisen, $id) : null;
if ($r !== null && $r['status'] !== 'eingereicht') {
    umleiten('reisekosten/reise.php', ['id' => $id]);
}
$titel = $r === null ? 'Freigabe' : $r['anlass'] . ', ' . $r['ziel'];
$unter = 'freigabe';
$kopfAktionen = $r !== null ? '<a class="btn btn-rand" href="' . e(url('reisekosten/freigabe.php')) . '">Zur Freigabeliste</a>' : '';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($r === null): $liste = $reisen->liste(['status' => 'eingereicht']); ?>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Keine Abrechnung wartet auf die Freigabe.</div></div>
  <?php else: ?>
    <ul class="divide-y divide-linie">
      <?php foreach ($liste as $z): $s = ReiseRechner::summen($reisen->posten((int)$z['id']), (int)$z['vorschuss_cent']); ?>
        <li><a class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-inherit no-underline hover:bg-papier/60" href="<?= e(url('reisekosten/freigabe.php', ['id' => $z['id']])) ?>">
          <span class="min-w-0 flex-1 basis-56"><span class="block font-medium text-tinte"><?= e($z['person_name']) ?>: <?= e($z['anlass']) ?>, <?= e($z['ziel']) ?></span><span class="block text-sm text-leise"><?= e(rkZeitraum($z)) ?>, <?= e((string)$z['nummer']) ?></span></span>
          <span class="ml-auto whitespace-nowrap font-medium tabular-nums text-tinte"><?= geld($s['gesamt']) ?></span>
        </a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php else: $posten = $reisen->posten($id); $stand = $ablauf->stand($id); $hinweise = array_filter([$reisen->dreimonatsHinweis($r), $reisen->mitternachtHinweis($r),
    array_filter($posten, 'rkBelegFehlt') !== [] ? 'Bei mindestens einem Posten fehlt der Beleg.' : null]); ?>
<p class="mb-4 text-sm text-leise"><?= e($r['person_name']) ?> (<?= e(Reisen::PERSONENARTEN[$r['personenart']]) ?>), <?= e((string)$r['nummer']) ?>, <?= e(rkZeitraum($r)) ?></p>
<?php foreach ($hinweise as $h): ?><div class="hinweis hinweis-warn mb-5" role="status"><?= e($h) ?></div><?php endforeach; ?>
<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
  <div class="min-w-0 space-y-5">
  <?= rkEckdaten($r) ?>
  <section class="karte">
    <div class="karte-inhalt">
      <h2 class="karte-titel">Posten und Belege</h2>
      <ul class="divide-y divide-linie">
        <?php foreach ($posten as $p) {
            ob_start(); ?>
            <details class="mt-1 text-left">
              <summary class="cursor-pointer text-right text-sm underline">Kürzen</summary>
              <form method="post" class="mt-2 w-60 max-w-full space-y-2">
                <?= csrfFeld() ?><input type="hidden" name="posten" value="<?= (int)$p['id'] ?>">
                <div><label class="label" for="k-betrag-<?= (int)$p['id'] ?>">Neuer Betrag in €</label><input class="input" id="k-betrag-<?= (int)$p['id'] ?>" name="betrag" inputmode="decimal" required></div>
                <?php foreach ($p['steuer'] as $satz => $brutto): ?>
                  <div><label class="label" for="k-steuer<?= (int)$satz ?>-<?= (int)$p['id'] ?>">Anerkannt mit <?= (int)$satz ?> % (bisher <?= geld((int)$brutto) ?>)</label><input class="input" id="k-steuer<?= (int)$satz ?>-<?= (int)$p['id'] ?>" name="steuer[<?= (int)$satz ?>]" inputmode="decimal"></div>
                <?php endforeach; ?>
                <?php if ($p['steuer'] !== []): ?><p class="hilfe">Leer lassen kürzt anteilig. Trägst du etwas ein, zählt nur das Eingetragene.</p><?php endif; ?>
                <div><label class="label" for="k-grund-<?= (int)$p['id'] ?>">Grund</label><input class="input" id="k-grund-<?= (int)$p['id'] ?>" name="grund" maxlength="300" required></div>
                <button class="btn btn-rand btn-klein" name="aktion" value="kuerzen">Kürzung speichern</button>
              </form>
            </details>
            <?php echo rkPosten($r, $p, (string)ob_get_clean());
        } ?>
      </ul>
    </div>
  </section>
  </div>
  <aside class="space-y-5">
    <?= rkAbrechnung($r, $posten) ?>
    <form method="post" class="space-y-2">
      <?= csrfFeld() ?><input type="hidden" name="stand" value="<?= e($stand) ?>">
      <button class="btn btn-primaer w-full" name="aktion" value="freigeben">Freigeben</button>
      <?php if ((int)$r['benutzer_id'] === (int)$ich['benutzer_id']): ?><p class="hilfe">Das ist deine eigene Reise. Im PDF steht „selbst freigegeben“.</p><?php endif; ?>
    </form>
    <form method="post" class="karte">
      <?= csrfFeld() ?>
      <div class="karte-inhalt space-y-3">
        <div><label class="label" for="z-grund">Was fehlt oder stimmt nicht?</label><textarea class="input h-auto py-2" id="z-grund" name="grund" rows="2" required></textarea></div>
        <button class="btn btn-rand w-full" name="aktion" value="zurueck">Zurückgeben</button>
      </div>
    </form>
  </aside>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
