<?php
// Steuer-Export eines Jahres für Finanzamt oder Steuerberater (lib/FibuPdf.php), auf Wunsch zusätzlich ins Archiv.
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht();

$export = new FibuPdf(db(), $ich['org']);
$jahre = $export->jahre();
$fehler = '';
$variante = 'finanzamt';
$gewuenscht = (int)($_POST['jahr'] ?? $_GET['jahr'] ?? date('Y'));
$jahr = in_array($gewuenscht, $jahre, true) ? $gewuenscht : ($jahre[0] ?? 0);

if (istPost()) {
    csrfPruefen();
    $variante = (string)($_POST['variante'] ?? '');
    try {
        // Das gesendete Jahr zählt: ein unbekanntes wird abgelehnt statt durch ein anderes ersetzt
        $pdf = $export->pdf($gewuenscht, $variante);
        $name = $export->dateiname($gewuenscht, $variante);
        if ($fibuArchiv !== null && !empty($_POST['archivieren'])) {
            // Dieselben Bytes wie beim Herunterladen, damit das Archiv die verschickte Fassung zeigt
            $id = $fibuArchiv->ablegen($pdf, $name, 'fibu', 'jahresabschluss', null, null, "$gewuenscht-12-31", null, [
                'schlagwoerter' => ($modus === 'euer' ? 'EÜR ' : 'Jahresabschluss ') . $gewuenscht . ', ' . FibuPdf::VARIANTEN[$variante],
                'beschreibung' => 'Steuer-Export der FIBU für ' . FibuPdf::VARIANTEN[$variante] . ($export->vorlaeufig($gewuenscht) ? ' (vorläufig)' : ''),
            ]);
            flash($name . ' wurde als ' . $fibuArchiv->finden($id)['archivnummer'] . ' im Archiv abgelegt.');
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    } catch (RuntimeException $ex) {
        error_log('[KBS] Steuer-Export der FIBU: ' . $ex->getMessage());
        $fehler = 'Das PDF konnte nicht im Archiv abgelegt werden. Versuche es noch einmal oder erstelle es ohne Ablage.';
    }
}

$titel = 'Steuer-Export';
$unter = 'pdf';
if ($jahre !== []) {
    $kopfAktionen = jahrAuswahl($jahre, $jahr);
}
require __DIR__ . '/../includes/kopf.php';
if ($jahre === []) {
    echo '<div class="leer">Noch kein Geschäftsjahr angelegt.</div>';
} else {
    $hinweise = $export->hinweise($jahr);
    $inhalt = $modus === 'euer'
        ? ['finanzamt' => 'Deckblatt, Einnahmen-Überschuss-Rechnung mit Überleitung und, falls vorhanden, Anlagenspiegel.',
            'steuerberater' => 'Alles für das Finanzamt, dazu die vollständige Buchungsliste und die Umsatzsteuer-Übersicht.']
        : ['finanzamt' => 'Deckblatt, Bilanz sowie Gewinn- und Verlustrechnung.',
            'steuerberater' => 'Alles für das Finanzamt, dazu Summen- und Saldenliste, Journal, Anlagenspiegel und Umsatzsteuer-Übersicht.'];
    ?>
  <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-2xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
  <?php if ($hinweise !== []): ?>
    <div class="hinweis hinweis-info mb-5 max-w-2xl">
      <p class="font-semibold">Vor dem Export prüfen</p>
      <ul class="mt-1 list-disc space-y-1 pl-5">
        <?php foreach ($hinweise as $h): ?><li><?= e($h) ?></li><?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>
  <form method="post" class="karte max-w-2xl">
    <?= csrfFeld() ?><input type="hidden" name="jahr" value="<?= $jahr ?>">
    <div class="karte-kopf"><h2 class="karte-titel"><?= $modus === 'euer' ? 'EÜR' : 'Jahresabschluss' ?> <?= $jahr ?> als PDF</h2></div>
    <div class="karte-inhalt space-y-4">
      <fieldset class="space-y-2">
        <legend class="label">Für wen ist das PDF?</legend>
        <?php foreach (FibuPdf::VARIANTEN as $wert => $name): ?>
          <label class="flex cursor-pointer gap-3 rounded-lg border border-linie p-3 has-[:checked]:border-akzent has-[:checked]:bg-akzent-hauch/60">
            <input type="radio" name="variante" value="<?= $wert ?>" class="mt-1 size-4 shrink-0 accent-akzent" <?= $variante === $wert ? 'checked' : '' ?>>
            <span><span class="block font-semibold text-tinte"><?= e($name) ?></span><span class="block text-sm text-leise"><?= e($inhalt[$wert]) ?></span></span>
          </label>
        <?php endforeach; ?>
      </fieldset>
      <?php if ($fibuArchiv !== null): ?>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="archivieren" value="1" class="size-4"> Auch im Archiv ablegen (10 Jahre, unveränderlich)</label>
      <?php endif; ?>
      <p class="text-sm text-leise">Das PDF ist eine Unterlage. Es ersetzt nicht die Übermittlung an das Finanzamt (<?= $modus === 'euer' ? 'Anlage EÜR über ELSTER' : 'E-Bilanz' ?>).</p>
    </div>
    <div class="flex justify-end border-t border-linie px-5 py-4">
      <button class="btn btn-primaer">PDF erstellen</button>
    </div>
  </form>
<?php }
require __DIR__ . '/../includes/fuss.php';
