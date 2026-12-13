<?php
declare(strict_types=1);
// Entwurf eines Empfängers ansehen und bearbeiten (oder vom Versand auslassen).
require __DIR__ . '/_marketing.php';
$e = $m->empfaengerNachId((int)($_GET['id'] ?? 0));
$k = $e ? $m->kampagne((int)$e['kampagne_id']) : null;
if ($e === null || $k === null) {
    flash('Empfänger nicht gefunden.', 'fehler');
    umleiten('marketing/index.php');
}
$bearbeitbar = $k['status'] === 'entwurf' && $e['status'] !== 'gesperrt';
$fehler = '';
$betreff = (string)$e['betreff'];
$text = (string)$e['text'];
if (istPost() && $bearbeitbar) {
    csrfPruefen();
    $betreff = (string)($_POST['betreff'] ?? '');
    $text = (string)($_POST['text'] ?? '');
    try {
        $m->entwurfSpeichern((int)$e['id'], $betreff, $text, !empty($_POST['auslassen']));
        flash('Entwurf für ' . $e['name'] . ' gespeichert.');
        umleiten('marketing/kampagne.php', ['id' => $k['id']]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$org = $ich['org'];
$titel = 'Entwurf: ' . $e['name'];
$unter = 'kampagnen';
$zusatzSkripte = ['js/marketing.js'];
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('marketing/kampagne.php', ['id' => $k['id']])) . '">Zurück zur Kampagne</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="max-w-3xl space-y-4" data-kampagne="<?= (int)$k['id'] ?>">
  <?= csrfFeld() ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel"><?= e($e['name']) ?> <span class="font-normal text-leise">&lt;<?= e($e['email']) ?>&gt;</span></h2><?= mktStatusBadge($e['status']) ?></div>
    <fieldset class="karte-inhalt space-y-4" <?= $bearbeitbar ? '' : 'disabled' ?>>
      <div><label class="label" for="f-betreff">Betreff</label><input class="input" id="f-betreff" name="betreff" value="<?= e($betreff) ?>" maxlength="200" required></div>
      <div><label class="label" for="f-text">Text</label><textarea class="textarea min-h-72" id="f-text" name="text" maxlength="10000" required><?= e($text) ?></textarea>
        <p class="mt-1 text-xs text-leise">Gruß „Mit freundlichen Grüßen“, Signatur (<?= e(implode(', ', array_filter([(string)$org['name'], (string)$org['ort']]))) ?>) und Abmeldelink werden beim Senden angefügt.</p></div>
      <?php if ($bearbeitbar): ?>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="auslassen" value="1" class="size-4 accent-akzent" <?= $e['status'] === 'ausgelassen' ? 'checked' : '' ?>> Diesen Empfänger beim Versand auslassen</label>
      <?php endif; ?>
    </fieldset>
    <?php if ($bearbeitbar): ?>
      <div class="flex flex-wrap justify-between gap-2 border-t border-linie px-5 py-3">
        <button type="button" class="btn btn-rand" data-mkt-neu="<?= (int)$e['id'] ?>"><?= MarketingAgent::verfuegbar($org) ? 'Vom KI-Agenten neu schreiben lassen' : 'Aus der Vorlage neu erstellen' ?></button>
        <button class="btn btn-primaer">Entwurf speichern</button>
      </div>
      <p class="hidden px-5 pb-3 text-sm text-leise" data-mkt-fortschritt role="status" aria-live="polite"></p>
    <?php endif; ?>
  </section>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
