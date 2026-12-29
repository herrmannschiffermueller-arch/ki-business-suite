<?php
declare(strict_types=1);
// Werkzeuge → Dokumente: Schriftstücke des angemeldeten Benutzers (privat, optional lesend für die Organisation
// freigegeben). Editor mit Formatierleiste (assets/js/formateditor.js), Download über dokumente/datei.php.
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$dokumente = new Dokumente(db(), $ich['org_id'], $ich['benutzer_id']);
$eingabe = null; // nach einem Fehler beim Speichern bleibt der eingegebene Text stehen

if (istPost()) {
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    $aktion = (string)($_POST['aktion'] ?? '');
    $zurueck = array_filter(['id' => $id]);
    if (isset($_POST['inhalt'])) {
        $eingabe = ['name' => (string)($_POST['name'] ?? ''), 'inhalt' => (string)$_POST['inhalt'], 'version' => (int)($_POST['version'] ?? 0)];
    }
    try {
        switch ($aktion) {
            case 'neu':
                $zurueck = ['id' => $dokumente->anlegen(trim((string)($_POST['name'] ?? '')) !== '' ? (string)$_POST['name'] : 'Neues Dokument')];
                break;
            case 'speichern':
            case 'herunterladen':
                if ($eingabe === null) {
                    throw new EingabeFehler('Der Text ist nicht angekommen. Vermutlich ist er zu groß.');
                }
                $dokumente->speichern($id, $eingabe['inhalt'], $eingabe['name'], $eingabe['version']);
                $format = (string)($_POST['format'] ?? '');
                if ($aktion === 'herunterladen' && isset(DokumentExport::FORMATE[$format])) {
                    $zurueck['laden'] = $format;
                } else {
                    flash('Dokument gespeichert.');
                }
                break;
            case 'freigeben':
            case 'privat':
                $dokumente->freigeben($id, $aktion === 'freigeben');
                flash($aktion === 'freigeben' ? 'Das Dokument ist jetzt für deine Organisation freigegeben (nur lesend).' : 'Das Dokument ist wieder privat.');
                break;
            case 'loeschen':
                $dokumente->loeschen($id);
                flash('Dokument gelöscht.');
                $zurueck = [];
                break;
            default:
                throw new EingabeFehler('Unbekannte Aktion.');
        }
        umleiten('dokumente/index.php', $zurueck);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        if ($eingabe === null) {
            umleiten('dokumente/index.php', $zurueck);
        }
    }
}

$offen = null;
$offenId = istPost() ? (int)($_POST['id'] ?? 0) : (int)($_GET['id'] ?? 0);
if ($offenId > 0) {
    try {
        $offen = $dokumente->laden($offenId);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        umleiten('dokumente/index.php');
    }
}
$laden = isset(DokumentExport::FORMATE[(string)($_GET['laden'] ?? '')]) ? (string)$_GET['laden'] : null;

$titel = 'Dokumente';
$app = 'dokumente';
$zusatzSkripte = ['js/formateditor.js', 'js/dokumente.js'];
require __DIR__ . '/../includes/kopf.php';
$datei = static fn(int $id, string $format): string => url('dokumente/datei.php', ['id' => $id, 'format' => $format]);
?>
<?php if ($offen === null): $meine = $dokumente->liste(); $geteilt = $dokumente->freigegebene(); ?>
  <p class="mb-4 max-w-[62ch] text-sm text-leise text-pretty">Schreibe einen Text und lade ihn als Word-, ODF- oder Textdatei herunter. Deine Dokumente siehst nur du. Gibst du eines frei, kann deine Organisation es lesen, aber nicht ändern.</p>

  <div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
    <section class="karte" aria-label="Meine Dokumente">
      <div class="karte-kopf"><h2 class="karte-titel">Meine Dokumente</h2></div>
      <?php if ($meine === []): ?>
        <p class="px-5 py-6 text-sm text-leise">Noch kein Dokument. Lege über „Neues Dokument“ das erste an.</p>
      <?php else: ?>
        <ul class="divide-y divide-linie">
          <?php foreach ($meine as $d): ?>
            <li>
              <a class="flex min-h-14 items-center gap-3 px-5 max-sm:flex-wrap max-sm:gap-y-1 py-3 text-tinte no-underline hover:bg-linie/40" href="<?= e(url('dokumente/index.php', ['id' => $d['id']])) ?>">
                <span class="min-w-0 flex-1 truncate font-medium max-sm:basis-full"><?= e($d['name']) ?></span>
                <?php if ($d['freigegeben']): ?><span class="badge badge-akzent">freigegeben</span><?php endif; ?>
                <span class="shrink-0 text-xs text-leise">geändert <?= e(datumDe($d['geaendert_am'])) ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="karte p-5 max-lg:order-first" aria-label="Neues Dokument">
      <h2 class="karte-titel mb-3">Neues Dokument</h2>
      <form method="post" class="grid gap-3">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="neu">
        <div>
          <label class="label" for="dok-neu-name">Name</label>
          <input class="input" id="dok-neu-name" name="name" maxlength="<?= Dokumente::MAX_NAME ?>" placeholder="z. B. Protokoll Juli" autocomplete="off">
        </div>
        <button type="submit" class="btn btn-primaer max-sm:min-h-11">Dokument anlegen</button>
      </form>
    </section>
  </div>

  <?php if ($geteilt !== []): ?>
    <section class="karte mt-5" aria-label="Freigegebene Dokumente">
      <div class="karte-kopf"><h2 class="karte-titel">Von deiner Organisation freigegeben (nur lesend)</h2></div>
      <ul class="divide-y divide-linie">
        <?php foreach ($geteilt as $d): ?>
          <li>
            <a class="flex min-h-14 items-center gap-3 px-5 max-sm:flex-wrap max-sm:gap-y-1 py-3 text-tinte no-underline hover:bg-linie/40" href="<?= e(url('dokumente/index.php', ['id' => $d['id']])) ?>">
              <span class="min-w-0 flex-1 truncate font-medium max-sm:basis-full"><?= e($d['name']) ?></span>
              <span class="shrink-0 text-sm text-leise"><?= e($d['besitzer']) ?></span>
              <span class="shrink-0 text-xs text-leise">geändert <?= e(datumDe($d['geaendert_am'])) ?></span>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>
<?php else: ?>
  <div class="mb-3"><a class="btn btn-geist min-h-11" href="<?= e(url('dokumente/index.php')) ?>">← Alle Dokumente</a></div>
  <?php if ($laden !== null): ?>
    <meta http-equiv="refresh" content="0;url=<?= e($datei($offen['id'], $laden)) ?>">
    <p class="hinweis hinweis-info mb-3" role="status">Gespeichert. Der Download startet. Falls nicht: <a href="<?= e($datei($offen['id'], $laden)) ?>"><?= e(DokumentExport::FORMATE[$laden][0]) ?> herunterladen</a>.</p>
  <?php endif; ?>

  <?php if ($offen['eigene']): ?>
    <form method="post" id="dok-form" class="karte grid gap-4 p-5"<?= $eingabe !== null ? ' data-ungespeichert' : '' ?>>
      <?= csrfFeld() ?><input type="hidden" name="id" value="<?= $offen['id'] ?>"><input type="hidden" name="version" value="<?= $eingabe['version'] ?? $offen['version'] ?>">
      <div>
        <label class="label" for="dok-name">Name des Dokuments</label>
        <input class="input text-lg font-semibold" id="dok-name" name="name" maxlength="<?= Dokumente::MAX_NAME ?>" value="<?= e($eingabe['name'] ?? $offen['name']) ?>" autocomplete="off" required>
      </div>
      <div>
        <label class="label" for="dok-text">Text</label>
        <textarea class="textarea min-h-96" id="dok-text" name="inhalt" data-formatiert data-zaehler="aus" data-mindesthoehe="24rem"><?= e(Dokumente::fuerEditor($eingabe['inhalt'] ?? $offen['inhalt'])) ?></textarea>
      </div>
      <div class="flex flex-wrap items-end justify-between gap-3">
        <button type="submit" class="btn btn-primaer max-sm:min-h-11 max-sm:w-full" name="aktion" value="speichern">Speichern</button>
        <div class="flex flex-wrap items-end gap-2 max-sm:w-full">
          <div class="max-sm:w-full">
            <label class="label" for="dok-format">Format</label>
            <select class="select max-sm:min-h-11" id="dok-format" name="format">
              <?php foreach (DokumentExport::FORMATE as $endung => [$name]): ?><option value="<?= $endung ?>"<?= $laden === $endung ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
            </select>
          </div>
          <button type="submit" class="btn btn-rand max-sm:min-h-11 max-sm:w-full" name="aktion" value="herunterladen">Speichern und herunterladen</button>
        </div>
      </div>
    </form>

    <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
      <form method="post">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="<?= $offen['freigegeben'] ? 'privat' : 'freigeben' ?>"><input type="hidden" name="id" value="<?= $offen['id'] ?>">
        <button type="submit" class="btn btn-rand max-sm:min-h-11"><?= $offen['freigegeben'] ? 'Freigabe zurücknehmen' : 'Für die Organisation freigeben' ?></button>
      </form>
      <form method="post">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="loeschen"><input type="hidden" name="id" value="<?= $offen['id'] ?>">
        <button type="submit" class="btn btn-geist max-sm:min-h-11" data-bestaetigen="Dieses Dokument endgültig löschen? Das lässt sich nicht rückgängig machen.">Löschen</button>
      </form>
    </div>
    <?php if ($offen['freigegeben']): ?><p class="hinweis hinweis-info mt-3">Dieses Dokument ist für deine Organisation freigegeben. Andere können es nur lesen.</p><?php endif; ?>
  <?php else: ?>
    <p class="hinweis hinweis-info mb-3">Du siehst dieses Dokument von <?= e($offen['besitzer']) ?> nur lesend.</p>
    <article class="karte p-5">
      <h2 class="karte-titel mb-3 break-words"><?= e($offen['name']) ?></h2>
      <div class="fe-flaeche max-w-[72ch]"><?= Formattext::bereinigen($offen['inhalt']) ?></div>
    </article>
    <div class="mt-3 flex flex-wrap gap-2">
      <?php foreach (DokumentExport::FORMATE as $endung => [$name]): ?>
        <a class="btn btn-rand max-sm:min-h-11" href="<?= e($datei($offen['id'], $endung)) ?>"><?= e($name) ?> herunterladen</a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php'; ?>
