<?php
declare(strict_types=1);
// Werkzeuge → Tabellenkalkulation: Tabellen des angemeldeten Benutzers (privat, optional lesend für die Organisation
// freigegeben). Gerechnet und bearbeitet wird im Browser (assets/js/tabellen/), gespeichert über tabellen/api.php.
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$tabellen = new Tabellen(db(), $ich['org_id'], $ich['benutzer_id']);

if (istPost()) {
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    $zurueck = array_filter(['id' => $id]);
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'neu':
                $zurueck = ['id' => $tabellen->anlegen(trim((string)($_POST['name'] ?? '')) !== '' ? (string)$_POST['name'] : 'Neue Tabelle')];
                break;
            case 'freigeben':
            case 'privat':
                $tabellen->freigeben($id, $_POST['aktion'] === 'freigeben');
                flash($_POST['aktion'] === 'freigeben' ? 'Die Tabelle ist jetzt für deine Organisation freigegeben (nur lesend).' : 'Die Tabelle ist wieder privat.');
                break;
            case 'loeschen':
                $tabellen->loeschen($id);
                flash('Tabelle gelöscht.');
                $zurueck = [];
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('tabellen/index.php', $zurueck);
}

$offen = null;
if (isset($_GET['id'])) {
    try {
        $offen = $tabellen->laden((int)$_GET['id']);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        umleiten('tabellen/index.php');
    }
}

$titel = 'Tabellenkalkulation';
$app = 'tabellen';
$zusatzSkripte = ['js/tabellen/modell.js', 'js/tabellen/ansicht.js'];
require __DIR__ . '/../includes/kopf.php';

$werkzeug = static fn(string $aktion, string $text, string $name = '', string $mehr = ''): string => '<button type="button" class="tab-werkzeug" data-aktion="' . $aktion . '" aria-label="' . e($name !== '' ? $name : $text) . '"' . $mehr . '>' . $text . '</button>';
?>
<noscript><div class="hinweis hinweis-fehler mb-5" role="alert">Die Tabellenkalkulation braucht JavaScript. Bitte schalte es im Browser ein.</div></noscript>

<?php if ($offen === null): $meine = $tabellen->liste(); $geteilt = $tabellen->freigegebene(); ?>
  <p class="mb-4 max-w-[62ch] text-sm text-leise text-pretty">Deine Tabellen sieht nur du. Gibst du eine Tabelle frei, können Kolleginnen und Kollegen deiner Organisation sie lesen, aber nicht ändern. Der KI-Assistent hat keinen Zugriff darauf.</p>

  <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
    <section class="karte" aria-label="Meine Tabellen">
      <div class="karte-kopf"><h2 class="karte-titel">Meine Tabellen</h2></div>
      <?php if ($meine === []): ?>
        <p class="px-5 py-6 text-sm text-leise">Noch keine Tabelle. Lege rechts die erste an oder importiere eine CSV-Datei.</p>
      <?php else: ?>
        <ul class="divide-y divide-linie">
          <?php foreach ($meine as $t): ?>
            <li>
              <a class="flex min-h-14 items-center gap-3 px-5 py-3 text-tinte no-underline hover:bg-linie/40" href="<?= e(url('tabellen/index.php', ['id' => $t['id']])) ?>">
                <span class="min-w-0 flex-1 truncate font-medium"><?= e($t['name']) ?></span>
                <?php if ($t['freigegeben']): ?><span class="badge badge-akzent">freigegeben</span><?php endif; ?>
                <span class="shrink-0 text-xs text-leise">geändert <?= e(datumDe($t['geaendert_am'])) ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <div class="grid gap-5">
      <section class="karte p-5" aria-label="Neue Tabelle">
        <h2 class="karte-titel mb-3">Neue Tabelle</h2>
        <form method="post" class="grid gap-3">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="neu">
          <div>
            <label class="label" for="tab-neu-name">Name</label>
            <input class="input" id="tab-neu-name" name="name" maxlength="<?= Tabellen::MAX_NAME ?>" placeholder="z. B. Haushaltsplan" autocomplete="off">
          </div>
          <button type="submit" class="btn btn-primaer max-sm:min-h-11">Tabelle anlegen</button>
        </form>
      </section>

      <section class="karte p-5" aria-label="CSV importieren">
        <h2 class="karte-titel mb-3">CSV importieren</h2>
        <label class="label" for="tab-import">CSV-Datei</label>
        <input class="input" type="file" id="tab-import" accept=".csv,.txt,text/csv" aria-describedby="tab-import-hilfe">
        <p class="hilfe" id="tab-import-hilfe">Trennzeichen Semikolon, Komma oder Tabulator, höchstens 2 MB, bis <?= Tabellen::MAX_SPALTEN ?> Spalten und <?= Tabellen::MAX_ZEILEN ?> Zeilen. Sie wird als neue Tabelle angelegt.</p>
        <p class="mt-2 min-h-5 text-sm text-leise" id="tab-import-status" role="status"></p>
      </section>
    </div>
  </div>

  <?php if ($geteilt !== []): ?>
    <section class="karte mt-5" aria-label="Freigegebene Tabellen">
      <div class="karte-kopf"><h2 class="karte-titel">Von deiner Organisation freigegeben (nur lesend)</h2></div>
      <ul class="divide-y divide-linie">
        <?php foreach ($geteilt as $t): ?>
          <li>
            <a class="flex min-h-14 items-center gap-3 px-5 py-3 text-tinte no-underline hover:bg-linie/40" href="<?= e(url('tabellen/index.php', ['id' => $t['id']])) ?>">
              <span class="min-w-0 flex-1 truncate font-medium"><?= e($t['name']) ?></span>
              <span class="shrink-0 text-sm text-leise"><?= e($t['besitzer']) ?></span>
              <span class="shrink-0 text-xs text-leise">geändert <?= e(datumDe($t['geaendert_am'])) ?></span>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>
<?php else: $eigene = $offen['eigene']; ?>
  <div id="tab-app" data-id="<?= $offen['id'] ?>" data-version="<?= $offen['version'] ?>" data-lesen="<?= $eigene ? '0' : '1' ?>">
    <script type="application/json" id="tab-daten"><?= json_encode($offen['inhalt'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

    <div class="mb-3 flex flex-wrap items-end gap-3">
      <a class="btn btn-geist min-h-11" href="<?= e(url('tabellen/index.php')) ?>">← Alle Tabellen</a>
      <div class="min-w-[14rem] flex-1">
        <label class="label" for="tab-name"><?= $eigene ? 'Name der Tabelle' : 'Tabelle von ' . e($offen['besitzer']) ?></label>
        <input class="input text-lg font-semibold" id="tab-name" maxlength="<?= Tabellen::MAX_NAME ?>" value="<?= e($offen['name']) ?>" autocomplete="off"<?= $eigene ? '' : ' readonly' ?>>
      </div>
      <a class="btn btn-rand max-sm:min-h-11" href="#" data-aktion="csv">Als CSV laden</a>
      <?php if ($eigene): ?>
        <?php if (Archiv::fuerOrg(db(), $ich['org_id'], $ich['benutzer_id']) !== null): ?>
          <button type="button" class="btn btn-rand max-sm:min-h-11" data-aktion="archiv" data-bestaetigen="Den aktuellen Stand als CSV-Datei ins Archiv legen? Im Archiv sehen ihn alle Benutzer deiner Organisation, die das Archiv nutzen dürfen, und er bleibt dort bis zum Ende der Aufbewahrungsfrist.">Stand ins Archiv</button>
        <?php endif; ?>
        <form method="post">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="<?= $offen['freigegeben'] ? 'privat' : 'freigeben' ?>"><input type="hidden" name="id" value="<?= $offen['id'] ?>">
          <button type="submit" class="btn btn-rand max-sm:min-h-11"><?= $offen['freigegeben'] ? 'Freigabe zurücknehmen' : 'Für die Organisation freigeben' ?></button>
        </form>
        <form method="post">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="loeschen"><input type="hidden" name="id" value="<?= $offen['id'] ?>">
          <button type="submit" class="btn btn-geist max-sm:min-h-11" data-bestaetigen="Diese Tabelle endgültig löschen? Das lässt sich nicht rückgängig machen.">Löschen</button>
        </form>
      <?php endif; ?>
    </div>
    <?php if ($eigene && $offen['freigegeben']): ?>
      <p class="hinweis hinweis-info mb-3">Diese Tabelle ist für deine Organisation freigegeben. Andere können sie nur lesen.</p>
    <?php elseif (!$eigene): ?>
      <p class="hinweis hinweis-info mb-3">Du siehst diese Tabelle nur lesend. Du kannst sie als CSV laden und in einer eigenen Tabelle weiterverwenden.</p>
    <?php endif; ?>

    <?php if ($eigene): ?>
      <div class="mb-2 flex flex-wrap items-center gap-1.5" role="toolbar" aria-label="Bearbeiten und Formatieren">
        <?= $werkzeug('zurueck', '↶', 'Rückgängig (Strg+Z)') ?><?= $werkzeug('wieder', '↷', 'Wiederholen (Strg+Y)') ?>
        <span class="mx-1 h-6 w-px bg-linie" aria-hidden="true"></span>
        <?= $werkzeug('fett', '<b>F</b>', 'Fett (Strg+B)', ' aria-pressed="false"') ?><?= $werkzeug('kursiv', '<i>K</i>', 'Kursiv (Strg+I)', ' aria-pressed="false"') ?>
        <?= $werkzeug('links', '≡', 'Linksbündig', ' aria-pressed="false"') ?><?= $werkzeug('mitte', '☰', 'Zentriert', ' aria-pressed="false"') ?><?= $werkzeug('rechts', '≣', 'Rechtsbündig', ' aria-pressed="false"') ?>
        <label class="sr-only" for="tab-format">Zahlenformat</label>
        <select class="select h-9 w-auto py-0 text-sm" id="tab-format">
          <option value="">Standard</option><option value="zahl">Zahl (1.234,50)</option><option value="euro">Euro (1.234,50 €)</option><option value="prozent">Prozent (12,5 %)</option><option value="datum">Datum (31.12.2026)</option>
        </select>
        <span class="mx-1 h-6 w-px bg-linie" aria-hidden="true"></span>
        <?= $werkzeug('zeile-ein', 'Zeile +', 'Zeile oberhalb einfügen') ?><?= $werkzeug('zeile-aus', 'Zeile −', 'Markierte Zeilen löschen') ?>
        <?= $werkzeug('spalte-ein', 'Spalte +', 'Spalte links einfügen') ?><?= $werkzeug('spalte-aus', 'Spalte −', 'Markierte Spalten löschen') ?>
      </div>
    <?php endif; ?>

    <div class="mb-2 flex items-center gap-2">
      <output class="inline-flex h-9 min-w-14 items-center justify-center rounded-md border border-linie bg-papier px-2 text-sm font-semibold text-tinte" id="tab-ref" aria-label="Aktive Zelle">A1</output>
      <label class="sr-only" for="tab-formel">Inhalt der Zelle</label>
      <input class="input h-9 min-w-0 flex-1 font-mono text-sm" id="tab-formel" data-zaehler="aus" maxlength="<?= Tabellen::MAX_ZELLE ?>" autocomplete="off" spellcheck="false" placeholder="Wert oder Formel, z. B. =SUMME(A1:A5)"<?= $eigene ? '' : ' readonly' ?>>
    </div>

    <div class="tab-raster" id="tab-raster" tabindex="0" role="application" aria-label="Tabelle. Pfeiltasten bewegen die Auswahl, Eingabe startet das Schreiben, F2 bearbeitet die Zelle." aria-describedby="tab-hilfe"></div>
    <p class="sr-only" id="tab-hilfe">Pfeiltasten wählen eine Zelle, Umschalt mit Pfeil markiert einen Bereich. Zeichen eintippen oder F2 bearbeitet die Zelle, Eingabe bestätigt, Escape bricht ab, Entf leert die Zelle.</p>
    <p class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm text-leise"><span id="tab-status" role="status"><?= $eigene ? 'Änderungen werden automatisch gespeichert.' : 'Nur lesend.' ?></span><span id="tab-summe" aria-live="polite"></span></p>
  </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php'; ?>
