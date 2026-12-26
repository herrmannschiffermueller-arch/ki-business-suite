<?php
declare(strict_types=1);
// App „Wissensdatenbank“: neuen Artikel anlegen oder einen Entwurf bearbeiten, vorlegen, verwerfen; Administratoren veröffentlichen oder geben zurück.
require __DIR__ . '/_wissen.php';

$fassungId = (int)($_GET['fassung'] ?? $_POST['fassung'] ?? 0);
$neu = $fassungId === 0;
$kategorien = $wissen->kategorien();
$f = null;
$artikel = null;
if (!$neu) {
    try {
        $f = $wissen->fassung($fassungId);
        $artikel = $wissen->artikel((int)$f['artikel_id']);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        umleiten('wissen/index.php');
    }
    if (!in_array($f['zustand'], ['entwurf', 'vorgelegt'], true)) {
        umleiten('wissen/artikel.php', ['id' => $f['artikel_id']]);
    }
    if (!$istAdmin && $f['autor_id'] !== $ich['benutzer_id']) {
        flash('Dieser Entwurf gehört einem anderen Benutzer.', 'fehler');
        umleiten('wissen/artikel.php', ['id' => $f['artikel_id']]);
    }
} elseif ($kategorien === []) {
    flash('Es gibt noch keine Kategorie. Ein Administrator legt sie zuerst an.', 'fehler');
    umleiten('wissen/index.php');
}

$werte = ['titel' => $f['titel'] ?? '', 'text' => $f['text'] ?? '', 'schlagwoerter' => (string)($f['schlagwoerter'] ?? ''), 'notiz' => (string)($f['notiz'] ?? ''),
    'kategorie' => (int)($_GET['kategorie'] ?? ($kategorien[0]['id'] ?? 0))];
$fehler = '';
$stand = (string)($f['stand'] ?? '');

if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    foreach (['titel', 'text', 'schlagwoerter', 'notiz'] as $k) {
        $werte[$k] = (string)($_POST[$k] ?? $werte[$k]);
    }
    $werte['kategorie'] = (int)($_POST['kategorie'] ?? $werte['kategorie']);
    $stand = (string)($_POST['stand'] ?? $stand);
    try {
        if ($neu) {
            $a = $wissen->artikelAnlegen($werte['kategorie'], $werte['titel'], $werte['text'], $werte['schlagwoerter'], $werte['notiz']);
            $neueFassung = $wissen->artikel($a)['offene_fassung']['id'];
            $datei = $_FILES['datei'] ?? null;
            if (is_array($datei) && (int)($datei['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $wissen->anhangHinzufuegen($neueFassung, $datei);
                    flash('Der Entwurf ist angelegt und die Datei angehängt. Du kannst weitere Anhänge hinzufügen und ihn zur Freigabe vorlegen.');
                } catch (EingabeFehler $ex) {
                    flash('Der Entwurf ist angelegt, die Datei konnte aber nicht angehängt werden: ' . $ex->getMessage(), 'fehler');
                }
                umleiten('wissen/bearbeiten.php', ['fassung' => $neueFassung], 'anhaenge');
            }
            flash('Der Entwurf ist angelegt. Du kannst jetzt Anhänge hinzufügen und ihn zur Freigabe vorlegen.');
            umleiten('wissen/bearbeiten.php', ['fassung' => $neueFassung]);
        }
        $inhaltsAktionen = ['speichern', 'vorlegen', 'veroeffentlichen'];
        if (in_array($aktion, $inhaltsAktionen, true)) {
            $wissen->entwurfSpeichern($fassungId, $werte['titel'], $werte['text'], $werte['schlagwoerter'], $werte['notiz'], $stand);
        }
        switch ($aktion) {
            case 'speichern':
                flash('Der Entwurf ist gespeichert.');
                umleiten('wissen/bearbeiten.php', ['fassung' => $fassungId]);
            case 'vorlegen':
                $wissen->vorlegen($fassungId);
                flash('Der Entwurf liegt den Administratoren zur Freigabe vor.');
                umleiten('wissen/artikel.php', ['id' => $f['artikel_id']]);
            case 'veroeffentlichen':
                $wissen->veroeffentlichen($fassungId);
                flash('Die Fassung ist veröffentlicht.');
                umleiten('wissen/artikel.php', ['id' => $f['artikel_id']]);
            case 'zurueckgeben':
                $wissen->zurueckgeben($fassungId, (string)($_POST['grund'] ?? ''));
                flash('Der Entwurf ist mit deiner Begründung zurückgegeben.');
                umleiten('wissen/pruefen.php');
            case 'verwerfen':
                $wissen->verwerfen($fassungId);
                flash('Der Entwurf ist verworfen.');
                umleiten($artikel['status'] === 'entwurf' ? 'wissen/index.php' : 'wissen/artikel.php', $artikel['status'] === 'entwurf' ? [] : ['id' => $f['artikel_id']]);
            case 'anhang':
                $wissen->anhangHinzufuegen($fassungId, $_FILES['datei'] ?? null);
                flash('Der Anhang ist hinzugefügt.');
                umleiten('wissen/bearbeiten.php', ['fassung' => $fassungId], 'anhaenge');
            case 'anhang_entfernen':
                $wissen->anhangEntfernen($fassungId, (int)($_POST['anhang'] ?? 0));
                flash('Der Anhang ist entfernt.');
                umleiten('wissen/bearbeiten.php', ['fassung' => $fassungId], 'anhaenge');
            case 'anhang_erkennen':
                flash($wissen->anhangErkennen($fassungId, (int)($_POST['anhang'] ?? 0)) ? 'Der Text des Anhangs ist jetzt durchsuchbar.' : 'In dem Anhang wurde kein Text erkannt.');
                umleiten('wissen/bearbeiten.php', ['fassung' => $fassungId], 'anhaenge');
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$anhaenge = $f !== null ? $wissen->anhaenge($fassungId) : [];
$kiModus = WissenKi::modus(db(), $ich['org_id']);
$kiMoeglich = $f !== null && $kiModus !== 'aus' && ($artikel['sichtbarkeit'] ?? 'alle') === 'alle';
$titel = $neu ? 'Neuer Artikel' : 'Entwurf: ' . ($f['titel'] !== '' ? $f['titel'] : $artikel['nummer_text']);
$unter = 'suche';
$zusatzSkripte = ['js/wissen-editor.js'];
$kopfAktionen = $neu ? '' : '<a class="btn btn-rand" href="' . e(url('wissen/historie.php', ['id' => $f['artikel_id']])) . '">Historie</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-5xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($f !== null && $f['rueckgabegrund'] !== null && $f['zustand'] === 'entwurf'): ?>
  <div class="hinweis hinweis-info mb-5 max-w-5xl border-warn/40" role="status"><strong>Zurückgegeben mit der Begründung:</strong> <?= e($f['rueckgabegrund']) ?></div>
<?php endif; ?>
<?php if ($f !== null && $f['zustand'] === 'vorgelegt'): ?>
  <div class="hinweis hinweis-info mb-5 max-w-5xl" role="status">Dieser Entwurf liegt zur Freigabe vor. <?= $istAdmin ? 'Du kannst ihn veröffentlichen oder mit Begründung zurückgeben.' : 'Wenn du ihn änderst, wird er wieder zum Entwurf.' ?></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="karte max-w-5xl" id="editor-formular">
  <?= csrfFeld() ?>
  <?php if (!$neu): ?><input type="hidden" name="fassung" value="<?= $fassungId ?>"><input type="hidden" name="stand" value="<?= e($stand) ?>"><?php endif; ?>
  <div class="karte-inhalt grid gap-5">
    <div class="grid gap-5 sm:grid-cols-[1fr_16rem]">
      <div><label class="label" for="titel">Titel</label><input class="input" id="titel" name="titel" maxlength="200" required value="<?= e($werte['titel']) ?>"></div>
      <?php if ($neu): ?>
        <div><label class="label" for="kategorie">Kategorie</label><select class="select" id="kategorie" name="kategorie"><?= optionen(array_column($kategorien, 'name', 'id'), $werte['kategorie']) ?></select></div>
      <?php else: ?>
        <div><span class="label">Kategorie</span><p class="mt-2 text-sm"><?= e($artikel['kategorie']) ?> · <?= e($artikel['nummer_text']) ?></p></div>
      <?php endif; ?>
    </div>
    <div>
      <div class="mb-1 flex flex-wrap items-end justify-between gap-2">
        <label class="label mb-0" for="text">Text (Markdown)</label>
        <div class="flex flex-wrap gap-1" role="toolbar" aria-label="Formatierung" data-wissen-werkzeuge>
          <button type="button" class="btn btn-geist btn-klein font-bold" data-fuege="**|**" title="Fett">F</button>
          <button type="button" class="btn btn-geist btn-klein italic" data-fuege="_|_" title="Kursiv">K</button>
          <button type="button" class="btn btn-geist btn-klein" data-zeile="## " title="Überschrift">Überschrift</button>
          <button type="button" class="btn btn-geist btn-klein" data-zeile="- " title="Liste">Liste</button>
          <button type="button" class="btn btn-geist btn-klein" data-zeile="1. " title="Nummerierte Liste">1. 2. 3.</button>
          <button type="button" class="btn btn-geist btn-klein" data-zeile="> " title="Zitat">Zitat</button>
          <button type="button" class="btn btn-geist btn-klein" data-fuege="[|](https://)" title="Link">Link</button>
          <button type="button" class="btn btn-geist btn-klein" data-fuege="`|`" title="Code">Code</button>
          <button type="button" class="btn btn-geist btn-klein" data-fuege="[[W-|]]" title="Verweis auf einen anderen Artikel">Artikel</button>
        </div>
      </div>
      <div class="grid gap-3 lg:grid-cols-2">
        <textarea class="input min-h-96 font-mono text-sm" id="text" name="text" rows="18" maxlength="<?= Wissen::MAX_TEXT ?>" data-wissen-text
          data-vorschau-url="<?= e(url('wissen/vorschau.php')) ?>" data-csrf="<?= e(csrfToken()) ?>" data-fassung="<?= $fassungId ?>"><?= e($werte['text']) ?></textarea>
        <div class="min-h-96 overflow-auto rounded-lg border border-linie bg-flaeche p-4 wissen-text" data-wissen-vorschau aria-live="polite"><p class="text-sm text-leise">Die Vorschau erscheint hier.</p></div>
      </div>
      <p class="hilfe">Überschriften mit #, Listen mit - oder 1., Bilder aus den Anhängen mit ![Beschreibung](anhang:ID) (ID siehe Anhänge), Verweise mit [[W-0012]]. Rohes HTML wird als Text angezeigt.</p>
    </div>
    <div class="grid gap-5 sm:grid-cols-2">
      <div><label class="label" for="schlagwoerter">Schlagwörter</label><input class="input" id="schlagwoerter" name="schlagwoerter" maxlength="500" value="<?= e($werte['schlagwoerter']) ?>" placeholder="z. B. Reklamation, Kunde, Rückgabe">
        <p class="hilfe">Mit Komma getrennt. Schlagwörter zählen in der Suche stärker als der Text.</p></div>
      <div><label class="label" for="notiz">Änderungsnotiz</label><input class="input" id="notiz" name="notiz" maxlength="1000" value="<?= e($werte['notiz']) ?>" placeholder="Was hat sich geändert?"></div>
    <?php if ($neu): ?>
      <div class="sm:col-span-2"><label class="label" for="datei">Datei anhängen (optional; PDF, Bild, Word, Excel, Text oder CSV, höchstens <?= Archiv::MAX_BYTES / 1048576 ?> MB)</label>
        <input class="input" type="file" id="datei" name="datei" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv">
        <p class="hilfe">Die Datei wird mit dem Entwurf angelegt; weitere Anhänge fügst du danach hinzu.</p></div>
    <?php endif; ?>
    </div>
  </div>
  <div class="flex flex-wrap justify-end gap-2 border-t border-linie px-5 py-4">
    <?php if ($neu): ?>
      <a class="btn btn-geist" href="<?= e(url('wissen/index.php')) ?>">Abbrechen</a>
      <button class="btn btn-primaer" name="aktion" value="anlegen">Entwurf anlegen</button>
    <?php else: ?>
      <button class="btn btn-geist" name="aktion" value="verwerfen" formnovalidate data-bestaetigen="Diesen Entwurf verwerfen?<?= $artikel['status'] === 'entwurf' ? ' Der Artikel wird gelöscht, weil er noch nie veröffentlicht war.' : '' ?>">Verwerfen</button>
      <button class="btn btn-rand" name="aktion" value="speichern">Speichern</button>
      <?php if ($f['zustand'] === 'entwurf'): ?><button class="btn btn-rand" name="aktion" value="vorlegen">Zur Freigabe vorlegen</button><?php endif; ?>
      <?php if ($istAdmin): ?><button class="btn btn-primaer" name="aktion" value="veroeffentlichen">Veröffentlichen</button><?php endif; ?>
    <?php endif; ?>
  </div>
</form>

<?php if (!$neu): ?>
  <section class="karte mt-6 max-w-5xl" id="anhaenge">
    <div class="karte-kopf"><h2 class="karte-titel">Anhänge</h2><span class="badge"><?= count($anhaenge) ?> von <?= Wissen::MAX_ANHAENGE ?></span></div>
    <?php if ($anhaenge !== []): ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Datei</th><th>ID für Bilder</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($anhaenge as $a): ?>
          <tr>
            <td><?= e($a['name']) ?><span class="block text-xs text-leise"><?= e(Archiv::groesseText($a['groesse'])) ?></span></td>
            <td class="font-mono text-xs"><?= str_starts_with($a['mime'], 'image/') ? 'anhang:' . (int)$a['id'] : '–' ?></td>
            <td class="whitespace-nowrap text-right">
              <?php if ($kiMoeglich && ($a['mime'] === 'application/pdf' || str_starts_with($a['mime'], 'image/'))): ?>
                <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="fassung" value="<?= $fassungId ?>"><input type="hidden" name="aktion" value="anhang_erkennen"><input type="hidden" name="anhang" value="<?= (int)$a['id'] ?>">
                  <button class="btn btn-geist btn-klein" title="Lässt ein KI-Modell den Text lesen und durchsuchbar machen">Text erkennen</button></form>
              <?php endif; ?>
              <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="fassung" value="<?= $fassungId ?>"><input type="hidden" name="aktion" value="anhang_entfernen"><input type="hidden" name="anhang" value="<?= (int)$a['id'] ?>">
                <button class="btn btn-geist btn-klein" data-bestaetigen="Anhang aus diesem Entwurf entfernen?">Entfernen</button></form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="karte-inhalt grid gap-3 border-t border-linie sm:grid-cols-[1fr_auto] sm:items-end">
      <?= csrfFeld() ?><input type="hidden" name="fassung" value="<?= $fassungId ?>"><input type="hidden" name="aktion" value="anhang">
      <div><label class="label" for="datei">Datei anhängen (PDF, Bild, Word, Excel, Text oder CSV, höchstens <?= Archiv::MAX_BYTES / 1048576 ?> MB)</label>
        <input class="input" type="file" id="datei" name="datei" required accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv"></div>
      <div><button class="btn btn-rand">Hochladen</button></div>
      <p class="hilfe sm:col-span-2">Speichere zuerst deine Änderungen am Text, bevor du eine Datei hochlädst. Die Datei liegt verschlüsselt im Archiv; ihr Text ist durchsuchbar.</p>
    </form>
  </section>

  <?php if ($istAdmin && $f['zustand'] === 'vorgelegt'): ?>
    <section class="karte mt-6 max-w-5xl">
      <div class="karte-kopf"><h2 class="karte-titel">Mit Begründung zurückgeben</h2></div>
      <form method="post" class="karte-inhalt grid gap-3"><?= csrfFeld() ?><input type="hidden" name="fassung" value="<?= $fassungId ?>"><input type="hidden" name="aktion" value="zurueckgeben">
        <div><label class="label" for="grund">Was soll der Autor ändern?</label><input class="input" id="grund" name="grund" maxlength="1000" required></div>
        <div><button class="btn btn-rand">Zurückgeben</button></div>
      </form>
    </section>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
