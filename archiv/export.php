<?php
declare(strict_types=1);
// App „Archiv“ (Administratoren): Prüfer-Export eines Zeitraums als ZIP (Datenträgerüberlassung für die Betriebsprüfung).
require __DIR__ . '/_archiv.php';
adminPflicht();

$von = date('Y-01-01');
$bis = date('Y-m-d');
$fehler = '';
if (istPost()) {
    csrfPruefen();
    $von = (string)($_POST['von'] ?? '');
    $bis = (string)($_POST['bis'] ?? '');
    $pfad = tempnam(sys_get_temp_dir(), 'kbs-archiv-');
    try {
        if ($pfad === false) {
            throw new EingabeFehler('Die Exportdatei konnte nicht angelegt werden.');
        }
        $archiv->exportZip($von, $bis, $pfad);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="archiv-export_' . $von . '_' . $bis . '.zip"');
        header('Content-Length: ' . (string)filesize($pfad));
        header('Cache-Control: private, no-store');
        readfile($pfad);
        @unlink($pfad);
        exit;
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
        if ($pfad !== false) {
            @unlink($pfad);
        }
    }
}

$titel = 'Prüfer-Export';
$unter = 'export';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-5 sm:grid-cols-2">
    <p class="text-sm text-leise sm:col-span-2">Erstellt ein ZIP mit allen im Zeitraum archivierten Dateien (entschlüsselt), einer <code>index.csv</code> mit Angaben und SHA-256-Prüfsummen und einer <code>protokoll.csv</code> mit der verketteten Protokollkette – für die Datenträgerüberlassung an die Betriebsprüfung oder den Steuerberater. Maßgeblich ist das Ablagedatum. Der Export wird protokolliert.</p>
    <div><label class="label" for="von">Von</label><input class="input" type="date" id="von" name="von" value="<?= e($von) ?>" required></div>
    <div><label class="label" for="bis">Bis</label><input class="input" type="date" id="bis" name="bis" value="<?= e($bis) ?>" required></div>
  </div>
  <div class="flex justify-end border-t border-linie px-5 py-4"><button class="btn btn-primaer">ZIP erstellen</button></div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
