<?php
declare(strict_types=1);
// App „Archiv“ (Administratoren): Integritätsprüfung und Übernahme von Dateien, die vor dem Archiv entstanden sind.
require __DIR__ . '/_archiv.php';
adminPflicht();

$ergebnis = null;
$uebernahme = null;
if (istPost()) {
    csrfPruefen();
    if (($_POST['aktion'] ?? '') === 'pruefen') {
        $ergebnis = $archiv->pruefen();
        workflowNachArchivPruefung($ergebnis);
    } elseif (($_POST['aktion'] ?? '') === 'uebernehmen') {
        $nurZaehlen = ($_POST['nur_zaehlen'] ?? '') === '1';
        try {
            $uebernahme = $archiv->bestandUebernehmen($nurZaehlen) + ['nur_zaehlen' => $nurZaehlen];
        } catch (RuntimeException $ex) {
            flash('Die Übernahme wurde abgebrochen: ' . $ex->getMessage(), 'fehler');
            umleiten('archiv/pruefung.php');
        }
    }
}
$letzte = $archiv->letztePruefung();

$titel = 'Integritätsprüfung';
$unter = 'pruefung';
require __DIR__ . '/../includes/kopf.php';
$ohneBefund = $ergebnis !== null && $ergebnis['kette_ok'] && $ergebnis['fehler'] === [];
?>
<section class="karte mb-6 max-w-4xl">
  <div class="karte-kopf"><h2 class="karte-titel">Integrität prüfen</h2></div>
  <div class="karte-inhalt grid gap-4 text-sm">
    <p class="text-leise">Rechnet die Protokollkette eurer Organisation nach und vergleicht jede archivierte Datei (entschlüsselt) mit ihrer beim Ablegen gespeicherten SHA-256-Prüfsumme. Das Ergebnis wird protokolliert.</p>
    <?php if ($letzte !== null): ?>
      <p>Letzte Prüfung: <?= e(archivZeit($letzte['zeitpunkt'])) ?> –
        <?= !empty($letzte['details']['kette_ok']) && empty($letzte['details']['fehler']) ? '<span class="badge badge-plus">ohne Befund</span>' : '<span class="badge badge-minus">mit Befund</span>' ?></p>
    <?php endif; ?>
    <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="pruefen"><button class="btn btn-primaer">Integrität jetzt prüfen</button></form>
    <?php if ($ergebnis !== null): ?>
      <div class="hinweis <?= $ohneBefund ? 'hinweis-ok' : 'hinweis-fehler' ?>" role="status">
        <p class="font-medium"><?= $ohneBefund ? 'Alles in Ordnung.' : 'Die Prüfung hat Abweichungen gefunden.' ?></p>
        <p>Protokollzeilen: <?= $ergebnis['zeilen'] ?> · Kette: <?= $ergebnis['kette_ok'] ? 'unversehrt' : e((string)$ergebnis['kette_fehler']) ?> · Dateien geprüft: <?= $ergebnis['dateien_geprueft'] ?></p>
      </div>
      <?php if ($ergebnis['fehler'] !== []): ?>
        <div class="overflow-x-auto"><table class="tabelle">
          <thead><tr><th>Eintrag</th><th>Befund</th></tr></thead>
          <tbody><?php foreach ($ergebnis['fehler'] as $f): ?>
            <tr><td><a href="<?= e(url('archiv/eintrag.php', ['id' => $f['id']])) ?>"><?= e($f['archivnummer']) ?></a></td><td><?= e($f['problem']) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<section class="karte max-w-4xl">
  <div class="karte-kopf"><h2 class="karte-titel">Bestand übernehmen</h2></div>
  <div class="karte-inhalt grid gap-4 text-sm">
    <p class="text-leise">Übernimmt Personaldokumente und die PDFs gestellter Rechnungen, die entstanden sind, bevor das Archiv gebucht war. Bereits archivierte Dateien werden übersprungen.</p>
    <form method="post" class="flex flex-wrap items-center gap-4">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="uebernehmen">
      <label class="flex items-center gap-2"><input type="checkbox" name="nur_zaehlen" value="1" checked class="accent-akzent"> Nur zählen, nichts übernehmen</label>
      <button class="btn btn-rand">Bestand übernehmen</button>
    </form>
    <?php if ($uebernahme !== null): ?>
      <p class="hinweis hinweis-info"><?= $uebernahme['nur_zaehlen'] ? 'Würden übernommen' : 'Übernommen' ?>: <?= $uebernahme['uebernommen'] ?> · bereits im Archiv: <?= $uebernahme['vorhanden'] ?> · Datei fehlt: <?= $uebernahme['fehlend'] ?></p>
    <?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
