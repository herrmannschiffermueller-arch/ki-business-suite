<?php
declare(strict_types=1);
// Geschäftsbriefe: Liste mit Öffnen, Kopieren und Löschen. Bindet bewusst kein Postfach ein.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'kommunikation';
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$briefe = new Briefe(db(), $ich['org_id'], $ich['benutzer_id'], $istAdmin);

if (istPost()) {
    csrfPruefen();
    try {
        $id = (int)($_POST['id'] ?? 0);
        if (($_POST['aktion'] ?? '') === 'kopieren') {
            $neu = $briefe->kopieren($id);
            flash('Kopie angelegt.');
            umleiten('kommunikation/brief.php', ['id' => $neu]);
        }
        if (($_POST['aktion'] ?? '') === 'loeschen') {
            $briefe->loeschen($id);
            flash('Der Entwurf wurde gelöscht.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('kommunikation/briefe.php');
}

(new BriefOnline(db(), $ich['org_id'], $ich['benutzer_id'], $istAdmin))->offeneAktualisieren();
$liste = $briefe->liste();
$titel = 'Geschäftsbrief';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('kommunikation/brief.php')) . '">Neuer Brief</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="karte-inhalt text-sm text-leise">Noch keine Briefe. Mit „Neuer Brief“ schreibst du den ersten; er lässt sich als PDF drucken, als versendet markieren und ins Archiv legen.</div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Datum</th><th>Empfänger</th><th>Betreff</th><th>Status</th><?php if ($istAdmin): ?><th>Verfasser</th><?php endif; ?><th><span class="sr-only">Aktionen</span></th></tr></thead>
      <tbody>
      <?php foreach ($liste as $b): $ziel = url('kommunikation/brief.php', ['id' => $b['id']]); ?>
        <tr>
          <td class="whitespace-nowrap"><?= e(datumDe($b['datum'])) ?></td>
          <td><?= e(explode("\n", $b['empfaenger'])[0]) ?></td>
          <td class="min-w-48"><a class="font-medium text-tinte underline-offset-2 hover:underline" href="<?= e($ziel) ?>"><?= e($b['betreff'] !== '' ? $b['betreff'] : '(ohne Betreff)') ?></a></td>
          <td class="whitespace-nowrap">
            <?php if ($b['versendet_am'] !== null): ?><span class="badge badge-plus"><?= $b['versand_status'] === 'uebergeben' ? 'Übergeben' : 'Versendet' ?> am <?= e(datumDe($b['versendet_am'])) ?><?= isset(Briefdienste::DIENSTE[$b['weg']]) ? ' über ' . e(Briefdienste::DIENSTE[$b['weg']]) : '' ?></span><?php else: ?><span class="badge">Entwurf</span><?php endif; ?>
            <?php if ($b['archiv_id'] !== null): ?> <span class="badge badge-akzent">Im Archiv</span><?php endif; ?>
          </td>
          <?php if ($istAdmin): ?><td class="text-leise"><?= e((string)$b['verfasser']) ?></td><?php endif; ?>
          <td>
            <form class="flex justify-end gap-1" method="post">
              <?= csrfFeld() ?><input type="hidden" name="id" value="<?= $b['id'] ?>">
              <a class="btn btn-rand btn-klein" href="<?= e($ziel) ?>">Öffnen</a>
              <button class="btn btn-geist btn-klein" name="aktion" value="kopieren">Kopieren</button>
              <?php if ($b['versendet_am'] === null): ?><button class="btn btn-geist btn-klein text-minus" name="aktion" value="loeschen" data-bestaetigen="Diesen Entwurf wirklich löschen?">Löschen</button><?php endif; ?>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
