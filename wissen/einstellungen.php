<?php
declare(strict_types=1);
// App „Wissensdatenbank“: Einstellungen (KI-Texterkennung für Scans), nur Administratoren.
require __DIR__ . '/_wissen.php';
adminPflicht();

if (istPost()) {
    csrfPruefen();
    try {
        WissenKi::setzen(db(), $ich['org_id'], (string)($_POST['ki_erkennung'] ?? 'aus'));
        flash('Die Einstellung ist gespeichert.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('wissen/einstellungen.php');
}
$modus = WissenKi::modus(db(), $ich['org_id']);
$moeglich = WissenKi::moeglich(db(), $ich['org_id']);

$titel = 'Einstellungen';
$unter = 'einstellungen';
require __DIR__ . '/../includes/kopf.php';
?>
<form method="post" class="karte max-w-3xl self-start">
  <?= csrfFeld() ?>
  <div class="karte-kopf"><h2 class="karte-titel">KI-Texterkennung für Scans</h2></div>
  <div class="karte-inhalt grid gap-4 text-sm">
    <p>Anhänge ohne auslesbaren Text (Scans, Fotos, PDF ohne Textebene) sind sonst nicht durchsuchbar. Mit dieser Einstellung liest ein KI-Modell den Text und nimmt ihn in die Suche auf. Der gelesene Text wird nicht gespeichert, nur durchsuchbar gemacht.</p>
    <div class="hinweis hinweis-info">Die Datei geht dafür an den KI-Anbieter eurer Organisation (eigener Schlüssel, Kosten und Datenabfluss bei euch). Anhänge von Artikeln in Kategorien „nur Administratoren“ gehen <strong>nie</strong> an die KI. Jede Nutzung steht im Protokoll des Artikels.</div>
    <?php if (!$moeglich['ok']): ?><div class="hinweis hinweis-fehler" role="status"><?= e($moeglich['grund']) ?></div><?php endif; ?>
    <fieldset class="grid gap-2" <?= !$moeglich['ok'] && $modus === 'aus' ? 'disabled' : '' ?>>
      <legend class="label">Modus</legend>
      <?php foreach (WissenKi::MODI as $wert => $text): ?>
        <label class="flex items-center gap-2"><input type="radio" name="ki_erkennung" value="<?= e($wert) ?>" class="accent-akzent" <?= $modus === $wert ? 'checked' : '' ?> <?= !$moeglich['ok'] && $wert !== 'aus' ? 'disabled' : '' ?>> <?= e($text) ?></label>
      <?php endforeach; ?>
    </fieldset>
    <?php if ($moeglich['ok']): ?><p class="hilfe">Genutzt wird das Standardmodell des KI-Assistenten: <?= e($moeglich['modell']) ?>.</p><?php endif; ?>
  </div>
  <div class="flex justify-end border-t border-linie px-5 py-4"><button class="btn btn-primaer"<?= !$moeglich['ok'] && $modus === 'aus' ? ' disabled' : '' ?>>Speichern</button></div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
