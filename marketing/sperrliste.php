<?php
declare(strict_types=1);
// Sperrliste: abgemeldete und manuell gesperrte Adressen bekommen keine Marketing-Mails.
require __DIR__ . '/_marketing.php';
$fehler = '';
if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['entsperren'])) {
            if (!$istAdmin) {
                throw new EingabeFehler('Nur Administratoren können Adressen wieder freigeben.');
            }
            $m->entsperren((int)$_POST['entsperren']);
            flash('Die Adresse ist wieder freigegeben.');
        } else {
            $m->sperren((string)($_POST['email'] ?? ''), 'manuell');
            flash('Die Adresse ist gesperrt.');
        }
        umleiten('marketing/sperrliste.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$liste = $m->sperrliste();
$titel = 'Sperrliste';
$unter = 'sperrliste';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="max-w-3xl space-y-5">
  <p class="text-sm text-leise">Wer sich über den Link in einer Marketing-Mail abmeldet, landet automatisch hier und wird in keiner Kampagne mehr angeschrieben – auch nicht per Follow-up.</p>
  <form method="post" class="flex flex-wrap items-end gap-3">
    <?= csrfFeld() ?>
    <div class="min-w-64 flex-1"><label class="label" for="f-email">Adresse sperren</label><input class="input" type="email" id="f-email" name="email" required placeholder="name@beispiel.de"></div>
    <button class="btn btn-rand">Sperren</button>
  </form>
  <section class="karte">
    <?php if ($liste === []): ?>
      <div class="p-5"><div class="leer">Die Sperrliste ist leer.</div></div>
    <?php else: ?>
      <table class="tabelle">
        <thead><tr><th>E-Mail</th><th>Grund</th><th>Seit</th><th><span class="sr-only">Aktion</span></th></tr></thead>
        <tbody>
        <?php foreach ($liste as $s): ?>
          <tr><td><?= e($s['email']) ?></td><td><?= $s['grund'] === 'abgemeldet' ? 'selbst abgemeldet' : 'manuell gesperrt' ?></td><td class="text-leise"><?= e(date('d.m.Y', strtotime((string)$s['erstellt_am']))) ?></td>
            <td class="text-right"><?php if ($istAdmin): ?><form method="post"><?= csrfFeld() ?><button name="entsperren" value="<?= (int)$s['id'] ?>" class="btn btn-geist btn-klein" data-bestaetigen="<?= $s['grund'] === 'abgemeldet' ? 'Diese Person hat sich selbst abgemeldet. Wirklich wieder freigeben?' : 'Adresse wieder freigeben?' ?>">Freigeben</button></form><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
