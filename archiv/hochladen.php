<?php
declare(strict_types=1);
// App „Archiv“: eigene Unterlagen hochladen, einen Beleg zu einer Buchung nachreichen oder eine neue Version ablegen.
require __DIR__ . '/_archiv.php';

$versionVon = (int)($_REQUEST['version_von'] ?? 0);
$vorgaenger = $versionVon > 0 ? $archiv->finden($versionVon, $mitPersonal) : null;
if ($versionVon > 0 && ($vorgaenger === null || $vorgaenger['status'] !== 'aktiv')) {
    flash('Zu diesem Eintrag kann keine neue Version abgelegt werden.', 'fehler');
    umleiten('archiv/index.php');
}

// Bezug: aus dem Vorgänger oder aus dem Aufruf (z. B. „Beleg hinzufügen“ an einer Buchung)
$bezugTyp = $vorgaenger['bezug_typ'] ?? (is_string($_REQUEST['bezug_typ'] ?? null) ? $_REQUEST['bezug_typ'] : null);
$bezugId = isset($vorgaenger['bezug_id']) ? (int)$vorgaenger['bezug_id'] : (int)($_REQUEST['bezug_id'] ?? 0);
if (Archiv::uploadGesperrt($bezugTyp)) {
    flash($bezugTyp === 'reise' ? 'Unterlagen zu einer Reise legt die App „Reisekosten“ bei der Freigabe selbst ab.'
        : 'Dateien zu einem Vertrag kommen nur über „Ins Archiv“ in der App „Verträge“ ins Archiv.', 'fehler');
    umleiten('archiv/index.php');
}
if ($bezugTyp !== null && ($bezugTyp === '' || !isset(Archiv::BEZUG_TYPEN[$bezugTyp]) || $bezugId <= 0
    || ($bezugTyp === 'mitarbeiter' && !$istAdmin) || !$archiv->bezugPruefen($bezugTyp, $bezugId))) {
    $bezugTyp = null;
    $bezugId = 0;
}
$quelle = $vorgaenger['quelle'] ?? match ($bezugTyp) {
    'euer_buchung', 'dp_buchung' => 'fibu',
    'rechnung' => 'rechnungen',
    'chance' => 'crm',
    'brief' => 'briefe',
    'tabelle' => 'tabellen',
    'mitarbeiter' => 'personal',
    default => 'manuell',
};

$w = [
    'dokumentart' => $vorgaenger['dokumentart'] ?? ($bezugTyp !== null && in_array($bezugTyp, ['euer_buchung', 'dp_buchung', 'rechnung'], true) ? 'buchungsbeleg'
        : ($bezugTyp === 'mitarbeiter' ? 'personalunterlage' : 'sonstiges')),
    'belegdatum' => $vorgaenger['belegdatum'] ?? '',
    'schlagwoerter' => $vorgaenger['schlagwoerter'] ?? '',
    'beschreibung' => $vorgaenger['beschreibung'] ?? '',
];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    foreach ($w as $k => $_) {
        $w[$k] = trim((string)($_POST[$k] ?? ''));
    }
    try {
        if ($w['belegdatum'] !== '' && !Archiv::gueltigesDatum($w['belegdatum'])) {
            throw new EingabeFehler('Das Belegdatum ist ungültig.');
        }
        [$inhalt, $name] = Archiv::uploadLesen($_FILES['datei'] ?? null);
        $neueId = $archiv->ablegen($inhalt, $name, $quelle, $w['dokumentart'], $bezugTyp, $bezugTyp !== null ? $bezugId : null,
            $w['belegdatum'] !== '' ? $w['belegdatum'] : null, $vorgaenger !== null ? (int)$vorgaenger['id'] : null,
            ['schlagwoerter' => $w['schlagwoerter'], 'beschreibung' => $w['beschreibung']]);
        flash('Die Datei wurde als ' . $archiv->finden($neueId, true)['archivnummer'] . ' archiviert.');
        umleiten('archiv/eintrag.php', ['id' => $neueId]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = $vorgaenger !== null ? 'Neue Version' : ($bezugTyp !== null ? 'Beleg hinzufügen' : 'Datei hochladen');
$unter = 'hochladen';
$kiStand = ArchivKi::stand(db(), $ich['org_id']); // ja | kein_lesemodell | nein: KI-Vorschlag für Schlagwörter und Beschreibung
$zusatzSkripte = $kiStand === 'ja' ? ['js/archiv-ki.js'] : [];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" enctype="multipart/form-data" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <?php if ($vorgaenger !== null): ?>
    <input type="hidden" name="version_von" value="<?= (int)$vorgaenger['id'] ?>">
  <?php elseif ($bezugTyp !== null): ?>
    <input type="hidden" name="bezug_typ" value="<?= e($bezugTyp) ?>"><input type="hidden" name="bezug_id" value="<?= $bezugId ?>">
  <?php endif; ?>
  <div class="karte-inhalt grid gap-5 sm:grid-cols-2">
    <p class="text-sm text-leise sm:col-span-2">
      <?php if ($vorgaenger !== null): ?>
        Neue Version zu <a href="<?= e(url('archiv/eintrag.php', ['id' => $vorgaenger['id']])) ?>"><?= e($vorgaenger['archivnummer'] . ' – ' . $vorgaenger['dateiname']) ?></a>. Die bisherige Version bleibt unverändert erhalten.
      <?php elseif ($bezugTyp !== null): ?>
        Beleg zu <?= e(Archiv::BEZUG_TYPEN[$bezugTyp] . ' #' . $bezugId) ?>. Er wird unveränderlich archiviert und an der Buchung angezeigt.
      <?php else: ?>
        Zum Beispiel Verträge, Kontoauszüge, Bescheide oder Jahresabschlüsse. Die Datei wird verschlüsselt und unveränderlich archiviert.
      <?php endif; ?>
    </p>
    <div class="sm:col-span-2"><label class="label" for="datei">Datei (PDF, JPG, PNG, WebP, Word, Excel, Text oder CSV, höchstens <?= Archiv::MAX_BYTES / 1048576 ?> MB)</label>
      <input class="input" type="file" id="datei" name="datei" required accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv"<?= $kiStand === 'ja' ? ' data-ki="' . e(url('archiv/ki-api.php')) . '" aria-describedby="ki-status"' : '' ?>>
      <p class="hilfe" id="ki-status" role="status" aria-live="polite"<?= $kiStand === 'ja' ? ' hidden' : '' ?>><?php if ($kiStand === 'kein_lesemodell'): ?>Für den automatischen Vorschlag von Schlagwörtern und Beschreibung braucht ihr ein KI-Modell, das Bilder und Dokumente lesen kann (Claude über Amazon Bedrock oder Anthropic, Einstellungen → KI-Assistent).<?php endif; ?></p></div>
    <div><label class="label" for="dokumentart">Dokumentart</label>
      <select class="select" id="dokumentart" name="dokumentart"><?php foreach (array_filter(Archiv::DOKUMENTARTEN, fn($a) => $a['jahre'] !== null) as $k => $art): ?>
        <option value="<?= e($k) ?>" <?= $w['dokumentart'] === $k ? 'selected' : '' ?>><?= e($art['name']) ?> (<?= $art['jahre'] ?> Jahre)</option><?php endforeach; ?></select>
      <p class="hilfe">Bestimmt die Aufbewahrungsfrist: bis zum 31.12. des Jahres des Belegdatums plus die genannten Jahre.</p></div>
    <div><label class="label" for="belegdatum">Belegdatum (optional)</label><input class="input" type="date" id="belegdatum" name="belegdatum" value="<?= e($w['belegdatum']) ?>">
      <p class="hilfe">Ohne Belegdatum zählt das Jahr der Ablage.</p></div>
    <div class="sm:col-span-2"><label class="label" for="schlagwoerter">Schlagwörter</label><input class="input" id="schlagwoerter" name="schlagwoerter" maxlength="500" value="<?= e($w['schlagwoerter']) ?>" placeholder="z. B. Miete, Büro, 2026"></div>
    <div class="sm:col-span-2"><label class="label" for="beschreibung">Beschreibung</label><textarea class="input min-h-24" id="beschreibung" name="beschreibung" rows="3" maxlength="10000"><?= e($w['beschreibung']) ?></textarea></div>
  </div>
  <div class="flex flex-wrap justify-end gap-2 border-t border-linie px-5 py-4">
    <a class="btn btn-geist" href="<?= e($vorgaenger !== null ? url('archiv/eintrag.php', ['id' => $vorgaenger['id']]) : url('archiv/index.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer">Archivieren</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
