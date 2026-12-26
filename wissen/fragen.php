<?php
declare(strict_types=1);
// App „Wissensdatenbank“: Fragen an die Dokumentensuche (Dokumente und veröffentlichte Artikel, nur aus sichtbaren Kategorien).
require __DIR__ . '/_wissen.php';

$frage = '';
$fehler = '';
$ergebnis = null;
$kiAn = WissenFragen::kiAntwortAn(db(), $ich['org_id']);
if (istPost()) {
    csrfPruefen();
    $frage = trim((string)($_POST['frage'] ?? ''));
    try {
        $ergebnis = (new WissenFragen(db(), $ich['org_id'], $ich['benutzer_id']))->fragen($frage);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Fragen';
$unter = 'fragen';
require __DIR__ . '/../includes/kopf.php';
?>
<form method="post" class="karte mb-5 grid max-w-3xl gap-3 p-4">
  <?= csrfFeld() ?>
  <div>
    <label class="label" for="frage">Deine Frage</label>
    <textarea class="input" id="frage" name="frage" rows="2" maxlength="<?= WissenFragen::MAX_FRAGE ?>" required autofocus placeholder="z. B. Wie lange haben wir für eine Reklamation Zeit?"><?= e($frage) ?></textarea>
  </div>
  <?php if ($kiAn): ?>
    <p class="hilfe">Die Antwort formuliert ein KI-Modell. Dafür gehen die Frage und passende Textstellen aus Bereichen „für alle“ an den KI-Anbieter eurer Organisation.</p>
  <?php else: ?>
    <p class="hilfe">Du bekommst die passenden Textstellen mit Fundstelle. Die Frage verlässt das System nicht.</p>
  <?php endif; ?>
  <div><button class="btn btn-primaer">Fragen</button></div>
</form>

<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-4 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>

<?php if ($ergebnis !== null): ?>
  <?php if ($ergebnis['hinweis'] !== null): ?><div class="hinweis hinweis-info mb-4 max-w-3xl" role="status"><?= e($ergebnis['hinweis']) ?></div><?php endif; ?>
  <?php if ($ergebnis['antwort'] !== null): ?>
    <section class="karte mb-5 max-w-3xl" aria-label="Antwort">
      <div class="karte-inhalt">
        <p class="whitespace-pre-line text-base"><?= e($ergebnis['antwort']) ?></p>
        <?php if ($ergebnis['modell'] !== '' && $ergebnis['treffer'] !== []): ?><p class="hilfe mt-3">Formuliert von <?= e($ergebnis['modell']) ?> aus den Textstellen unten. Bitte prüfe wichtige Angaben an der Quelle.</p><?php endif; ?>
      </div>
    </section>
  <?php endif; ?>
  <?php if ($ergebnis['treffer'] !== []): ?>
    <h2 class="mb-3 font-kopf text-base font-semibold">Quellen</h2>
    <ol class="grid max-w-3xl gap-3">
      <?php foreach ($ergebnis['treffer'] as $t): ?>
        <li class="karte p-4" id="quelle-<?= $t['nr'] ?>">
          <p class="flex flex-wrap items-center gap-2 text-sm font-semibold">
            <span>[<?= $t['nr'] ?>]</span>
            <?php if ($t['artikel_id'] !== null): ?>
              <a class="text-tinte hover:underline" href="<?= e(url('wissen/artikel.php', ['id' => $t['artikel_id']])) ?>"><?= e($t['titel']) ?></a>
              <span class="badge">Artikel</span>
            <?php else: ?>
              <span><?= e($t['titel']) ?></span><span class="badge">Dokument</span>
            <?php endif; ?>
            <?php if ($t['seite'] !== null): ?><span class="text-xs font-normal text-leise">Seite <?= $t['seite'] ?></span><?php endif; ?>
            <?php if ($t['zitiert']): ?><span class="badge badge-plus">in der Antwort genutzt</span><?php endif; ?>
          </p>
          <p class="mt-2 text-sm [&_mark]:rounded [&_mark]:bg-akzent-hauch [&_mark]:px-0.5 [&_mark]:text-tinte"><?= $t['auszug'] /* maskiert, nur <mark> von Wissen::auszug */ ?></p>
        </li>
      <?php endforeach; ?>
    </ol>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
