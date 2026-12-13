<?php
declare(strict_types=1);
// Werkzeuge → Notizblock: private Notizen des angemeldeten Benutzers. Links die Liste, rechts die gewählte Notiz; am
// Smartphone nur eines von beiden. Geschrieben wird mit assets/js/notizen.js über notizen/api.php.
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$notizen = new Notizen(db(), $ich['org_id'], $ich['benutzer_id']);

if (istPost()) {
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    $zurueck = array_filter(['id' => $id]);
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'neu':
                $zurueck = ['id' => $notizen->anlegen()];
                break;
            case 'anheften':
            case 'loesen':
                $notizen->anheften($id, $_POST['aktion'] === 'anheften');
                break;
            case 'erledigt':
                $notizen->erledigt($id);
                flash('Erinnerung erledigt.');
                break;
            case 'loeschen':
                $notizen->loeschen($id);
                flash('Notiz in den Papierkorb gelegt. Dort bleibt sie ' . Notizen::PAPIERKORB_TAGE . ' Tage.');
                $zurueck = [];
                break;
            case 'wiederherstellen':
                $notizen->wiederherstellen($id);
                flash('Notiz wiederhergestellt.');
                break;
            case 'endgueltig':
                $notizen->endgueltigLoeschen($id);
                flash('Notiz endgültig gelöscht.');
                $zurueck = ['papierkorb' => 1];
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('notizen/index.php', $zurueck);
}

$notizen->aufraeumen();
$suche = trim((string)($_GET['q'] ?? ''));
$schlagwort = trim((string)($_GET['tag'] ?? ''));
$offen = null;
if (isset($_GET['id'])) {
    try {
        $offen = $notizen->laden((int)$_GET['id']);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        umleiten('notizen/index.php');
    }
}
$papierkorb = $offen !== null ? $offen['geloescht_am'] !== null : !empty($_GET['papierkorb']);
$liste = $notizen->liste($suche, $schlagwort, $papierkorb);
$schlagwoerter = $papierkorb ? [] : $notizen->schlagwoerter();
$filter = array_filter(['q' => $suche, 'tag' => $schlagwort, 'papierkorb' => $papierkorb ? 1 : null]);

$titel = 'Notizblock';
$app = 'notizen';
$zusatzSkripte = ['js/notizen.js'];
require __DIR__ . '/../includes/kopf.php';

$heute = date('Y-m-d');
$symbol = static fn(string $pfad): string => '<svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $pfad . '"/></svg>';
$nadel = 'M9 4h6l-1 6 3 3H7l3-3zM12 13v7';
$knopf = static function (string $aktion, int $id, string $text, string $klasse, string $mehr = '', string $knopfMehr = ''): string {
    return '<form method="post" data-erst-speichern' . $mehr . '>' . csrfFeld() . '<input type="hidden" name="aktion" value="' . $aktion . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button type="submit" class="' . $klasse . ' max-sm:min-h-11"' . $knopfMehr . '>' . $text . '</button></form>';
};
?>
<p class="mb-4 max-w-[62ch] text-sm text-leise text-pretty">Deine Notizen sieht nur du, auch kein Administrator eurer Organisation. Der KI-Assistent darf sie für dich durchsuchen, außer du nimmst eine Notiz davon aus.</p>

<div class="grid items-start gap-5 lg:grid-cols-[20rem_minmax(0,1fr)]">
  <section class="karte <?= $offen !== null ? 'hidden lg:block' : '' ?>" aria-label="<?= $papierkorb ? 'Papierkorb' : 'Notizen' ?>">
    <div class="grid gap-3 border-b border-linie p-4">
      <?php if ($papierkorb): ?>
        <div class="flex items-center justify-between gap-2">
          <h2 class="karte-titel">Papierkorb</h2>
          <a class="btn btn-rand btn-klein" href="<?= e(url('notizen/index.php')) ?>">Zurück zu den Notizen</a>
        </div>
      <?php else: ?>
        <form method="post">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="neu">
          <button type="submit" class="btn btn-primaer w-full max-sm:min-h-11">Neue Notiz</button>
        </form>
      <?php endif; ?>
      <form method="get" role="search" class="flex gap-2">
        <?php foreach (array_diff_key($filter, ['q' => 0]) as $name => $wert): ?><input type="hidden" name="<?= e($name) ?>" value="<?= e((string)$wert) ?>"><?php endforeach; ?>
        <label class="sr-only" for="notiz-suche">Notizen durchsuchen</label>
        <input class="input min-w-0 flex-1" type="search" id="notiz-suche" name="q" value="<?= e($suche) ?>" placeholder="Suchen …">
        <button type="submit" class="btn btn-rand">Suchen</button>
      </form>
      <?php if ($schlagwoerter !== []): ?>
        <ul class="flex flex-wrap gap-1.5" aria-label="Nach Schlagwort filtern">
          <?php foreach ($schlagwoerter as $s): $an = mb_strtolower($s) === mb_strtolower($schlagwort); ?>
            <li><a class="badge min-h-8 px-3 no-underline <?= $an ? 'badge-akzent' : '' ?>"<?= $an ? ' aria-current="true"' : '' ?> href="<?= e(url('notizen/index.php', array_filter(['q' => $suche, 'tag' => $an ? '' : $s]))) ?>"><?= e($s) ?></a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>

    <?php if ($liste === []): ?>
      <p class="px-4 py-6 text-sm text-leise"><?= $suche !== '' || $schlagwort !== '' ? 'Nichts gefunden. Ändere die Suche oder den Filter.' : ($papierkorb ? 'Der Papierkorb ist leer.' : 'Noch keine Notiz. Lege mit „Neue Notiz“ die erste an.') ?></p>
    <?php else: ?>
      <ul class="max-h-[60vh] divide-y divide-linie overflow-y-auto">
        <?php foreach ($liste as $n): $aktiv = $offen !== null && $offen['id'] === $n['id']; ?>
          <li>
            <a class="block px-4 py-3 text-tinte no-underline hover:bg-linie/40 <?= $aktiv ? 'bg-akzent-hauch' : '' ?>"<?= $aktiv ? ' aria-current="true"' : '' ?> href="<?= e(url('notizen/index.php', ['id' => $n['id']] + $filter)) ?>">
              <span class="flex items-center gap-1.5">
                <?= $n['angeheftet'] ? '<span class="text-akzent-lesbar">' . $symbol($nadel) . '<span class="sr-only">Angeheftet: </span></span>' : '' ?>
                <span class="min-w-0 flex-1 truncate font-medium"><?= e($n['titel'] !== '' ? $n['titel'] : 'Ohne Titel') ?></span>
                <?php if ($n['faellig']): ?><span class="badge badge-warn text-tinte">fällig</span><?php endif; ?>
              </span>
              <span class="mt-0.5 block truncate text-sm text-leise"><?= e(kurz($n['text'], 80)) ?></span>
              <span class="mt-0.5 block text-xs text-leise">
                <?= $papierkorb ? 'Gelöscht am ' . e(datumDe($n['geloescht_am'])) : e(datumDe($n['geaendert_am'])) ?><?= $n['erinnerung_am'] !== null && !$n['faellig'] ? ' · Erinnerung ' . e(datumDe($n['erinnerung_am'])) : '' ?>
              </span>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>

    <?php if (!$papierkorb): ?>
      <div class="flex flex-wrap gap-2 border-t border-linie p-3">
        <a class="btn btn-geist btn-klein" href="<?= e(url('notizen/index.php', ['papierkorb' => 1])) ?>">Papierkorb</a>
        <a class="btn btn-geist btn-klein" href="<?= e(url('notizen/datei.php', ['zip' => 1])) ?>">Alle herunterladen (ZIP)</a>
      </div>
    <?php endif; ?>
  </section>

  <section class="<?= $offen === null ? 'hidden lg:block' : '' ?>" aria-label="Notiz">
    <?php if ($offen === null): ?>
      <div class="karte leer">Wähle links eine Notiz oder lege eine neue an.</div>
    <?php else: $nur = $papierkorb ? ' readonly' : ''; ?>
      <a class="btn btn-geist mb-3 min-h-11 lg:hidden" href="<?= e(url('notizen/index.php', $filter)) ?>">← Alle Notizen</a>
      <div class="karte p-4 sm:p-5" id="notiz" data-id="<?= $offen['id'] ?>" data-version="<?= $offen['version'] ?>"<?= $papierkorb ? ' data-papierkorb' : '' ?>>
        <?php if ($papierkorb): ?>
          <p class="hinweis hinweis-info mb-4">Diese Notiz liegt im Papierkorb. Nach <?= Notizen::PAPIERKORB_TAGE ?> Tagen wird sie beim nächsten Öffnen des Notizblocks endgültig gelöscht.</p>
        <?php endif; ?>
        <div class="grid gap-4">
          <div>
            <label class="label" for="notiz-titel">Titel</label>
            <input class="input text-lg font-semibold" id="notiz-titel" data-feld="titel" maxlength="<?= Notizen::MAX_TITEL ?>" value="<?= e($offen['titel']) ?>" autocomplete="off"<?= $nur ?>>
          </div>
          <div>
            <label class="label" for="notiz-text">Text</label>
            <textarea class="textarea min-h-[18rem] text-base leading-relaxed" id="notiz-text" data-feld="text" rows="14" maxlength="<?= Notizen::MAX_TEXT ?>"<?= $nur ?>><?= "\n" . e($offen['text']) ?></textarea>
          </div>
          <div class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_12rem]">
            <div>
              <label class="label" for="notiz-schlagwoerter">Schlagwörter</label>
              <input class="input" id="notiz-schlagwoerter" data-feld="schlagwoerter" value="<?= e(implode(', ', $offen['schlagwoerter'])) ?>" placeholder="z. B. Büro, Vertrieb" aria-describedby="notiz-schlagwoerter-hilfe"<?= $nur ?>>
              <p class="hilfe" id="notiz-schlagwoerter-hilfe">Mit Komma trennen.</p>
            </div>
            <div>
              <label class="label" for="notiz-erinnerung">Erinnerung am</label>
              <input class="input" type="date" id="notiz-erinnerung" data-feld="erinnerung_am" value="<?= e((string)$offen['erinnerung_am']) ?>"<?= $nur ?>>
              <?php if ($offen['faellig'] && !$papierkorb): ?><p class="hilfe font-semibold">Fällig seit <?= e(datumDe($offen['erinnerung_am'])) ?>.</p><?php endif; ?>
            </div>
          </div>
          <?php if (!$papierkorb): ?>
            <label class="flex min-h-11 items-center gap-3 text-sm">
              <input type="checkbox" class="size-5" data-feld="ki_verborgen"<?= $offen['verborgen'] ? ' checked' : '' ?>>
              Vor dem KI-Assistenten verbergen
            </label>
          <?php endif; ?>
        </div>
        <p class="mt-2 min-h-6 text-sm text-leise" id="notiz-status" role="status"></p>

        <div class="mt-4 border-t border-linie pt-4">
          <h2 class="karte-titel mb-2">Anhänge</h2>
          <ul class="divide-y divide-linie" id="notiz-anhaenge">
            <?php foreach ($offen['anhaenge'] as $a): ?>
              <li class="flex min-h-11 items-center gap-3 py-1">
                <a class="min-w-0 flex-1 py-2 [overflow-wrap:anywhere]" href="<?= e(url('notizen/datei.php', ['anhang' => $a['id']])) ?>"><?= e($a['name']) ?></a>
                <span class="shrink-0 text-sm text-leise"><?= e(Archiv::groesseText($a['groesse'])) ?></span>
                <?php if (!$papierkorb): ?><button type="button" class="btn btn-geist btn-klein max-sm:min-h-11" data-anhang-entfernen="<?= $a['id'] ?>" aria-label="<?= e($a['name']) ?> entfernen">Entfernen</button><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
          <?php if (!$papierkorb): ?>
            <label class="label mt-2" for="notiz-datei">Dateien anhängen</label>
            <input class="input" type="file" id="notiz-datei" multiple data-max="<?= Notizen::MAX_BYTES ?>" aria-describedby="notiz-datei-hilfe">
            <p class="hilfe" id="notiz-datei-hilfe">Bis zu <?= Notizen::MAX_ANHAENGE ?> Dateien mit je höchstens <?= Notizen::MAX_BYTES / 1048576 ?> MB.</p>
          <?php endif; ?>
        </div>

        <div class="mt-4 flex flex-wrap gap-2 border-t border-linie pt-4">
          <?php if ($papierkorb): ?>
            <?= $knopf('wiederherstellen', $offen['id'], 'Wiederherstellen', 'btn btn-primaer') ?>
            <?= $knopf('endgueltig', $offen['id'], 'Endgültig löschen', 'btn btn-gefahr', '', ' data-bestaetigen="Diese Notiz samt Anhängen endgültig löschen? Das lässt sich nicht rückgängig machen."') ?>
          <?php else: ?>
            <?= $knopf('erledigt', $offen['id'], 'Erinnerung erledigt', 'btn btn-primaer', ' id="notiz-erledigt"' . ($offen['erinnerung_am'] === null ? ' hidden' : '')) ?>
            <?= $knopf($offen['angeheftet'] ? 'loesen' : 'anheften', $offen['id'], $symbol($nadel) . ($offen['angeheftet'] ? 'Lösen' : 'Anheften'), 'btn btn-rand', '') ?>
            <a class="btn btn-rand max-sm:min-h-11" id="notiz-pdf" href="<?= e(url('notizen/datei.php', ['pdf' => $offen['id']])) ?>">Als PDF</a>
            <?= $knopf('loeschen', $offen['id'], 'In den Papierkorb', 'btn btn-geist ml-auto') ?>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php'; ?>
