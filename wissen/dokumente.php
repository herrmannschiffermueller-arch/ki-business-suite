<?php
declare(strict_types=1);
// App „Wissensdatenbank“: Dokumente der Dokumentensuche. Alle sehen die Dokumente ihrer Bereiche; hochladen, aus dem Archiv aufnehmen,
// verschieben und entfernen dürfen nur Administratoren.
require __DIR__ . '/_wissen.php';

$dokumente = new WissenDokumente(db(), $ich['org_id'], $ich['benutzer_id']);

if (istPost()) {
    csrfPruefen();
    try {
        $aktion = (string)($_POST['aktion'] ?? '');
        if ($aktion === 'hochladen') {
            $kategorie = (int)($_POST['kategorie'] ?? 0);
            $dateien = $_FILES['datei'] ?? null;
            $anzahl = is_array($dateien['name'] ?? null) ? count($dateien['name']) : 0;
            $ok = 0;
            $meldungen = [];
            for ($i = 0; $i < $anzahl; $i++) {
                if (($dateien['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $eintrag = ['name' => $dateien['name'][$i], 'type' => $dateien['type'][$i], 'tmp_name' => $dateien['tmp_name'][$i], 'error' => $dateien['error'][$i], 'size' => $dateien['size'][$i]];
                try {
                    $dokumente->hinzufuegen($kategorie, $eintrag);
                    $ok++;
                } catch (EingabeFehler $ex) {
                    $meldungen[] = $ex->getMessage();
                }
            }
            if ($ok === 0 && $meldungen === []) {
                $meldungen[] = 'Bitte wähle mindestens eine Datei.';
            }
            if ($ok > 0) {
                flash($ok === 1 ? 'Das Dokument ist aufgenommen und wird jetzt gelesen.' : $ok . ' Dokumente sind aufgenommen und werden jetzt gelesen.');
            }
            foreach ($meldungen as $m) {
                flash($m, 'fehler');
            }
        } elseif ($aktion === 'aus_archiv') {
            $dokumente->ausArchiv((int)($_POST['archiv_id'] ?? 0), (int)($_POST['kategorie'] ?? 0));
            flash('Der Archiveintrag ist aufgenommen und wird jetzt gelesen.');
        } elseif ($aktion === 'verschieben') {
            $dokumente->kategorieAendern((int)($_POST['id'] ?? 0), (int)($_POST['kategorie'] ?? 0));
            flash('Der Bereich des Dokuments ist geändert.');
        } elseif ($aktion === 'entfernen') {
            $dokumente->entfernen((int)($_POST['id'] ?? 0));
            flash('Das Dokument ist aus der Dokumentensuche entfernt.');
        } elseif ($aktion === 'neu_lesen') {
            $dokumente->neuLesen((int)($_POST['id'] ?? 0));
            flash('Das Dokument wird erneut gelesen.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('wissen/dokumente.php');
}

// Früher veröffentlichte Artikel für die Fragen nachträglich vorbereiten (höchstens 20 je Aufruf; bei mehr lädt das Skript weiter)
$nachgeholt = $istAdmin ? $wissen->abschnitteNachholen(20) : 0;
$liste = $dokumente->liste();
$kategorien = $wissen->kategorien();
$kategorieNamen = array_column($kategorien, 'name', 'id');
$offen = count(array_filter($liste, fn($d) => in_array($d['status'], ['wartet', 'wird_gelesen'], true)));
$arbeit = $offen > 0 || $nachgeholt >= 20;
$kandidaten = $istAdmin ? $dokumente->archivKandidaten() : [];
$belegt = $dokumente->belegung();
$limit = $dokumente->limitOrg();
$prozent = $limit > 0 ? (int)min(100, round($belegt / $limit * 100)) : 0;
$statusText = ['wartet' => ['Wartet', ''], 'wird_gelesen' => ['Wird gelesen', 'badge-warn'], 'fertig' => ['Durchsuchbar', 'badge-plus'], 'fehler' => ['Nicht lesbar', 'badge-minus']];
$archivLink = $istAdmin && appAn('archiv');

$titel = 'Dokumente';
$unter = 'dokumente';
$zusatzSkripte = $istAdmin ? ['js/wissen-dokumente.js'] : [];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($kategorien === []): ?>
  <div class="leer"><?= $istAdmin
      ? 'Noch keine Kategorie. Lege unter <a href="' . e(url('wissen/kategorien.php')) . '">Kategorien</a> zuerst einen Bereich an, dann kannst du Dokumente aufnehmen.'
      : 'Es gibt noch keine Dokumente. Ein Administrator legt zuerst die Bereiche an.' ?></div>
<?php else: ?>
<div class="grid gap-6 <?= $istAdmin ? 'xl:grid-cols-[minmax(0,1fr)_380px]' : '' ?>">
  <section class="karte self-start" aria-labelledby="dok-titel">
    <div class="karte-kopf"><h2 class="karte-titel" id="dok-titel">Dokumente in der Suche</h2><span class="badge"><?= count($liste) ?></span></div>
    <?php if ($istAdmin && $arbeit): ?>
      <div class="hinweis hinweis-info mx-5 mt-4" role="status" id="dok-lesen" data-offen="<?= $offen ?>"><span id="dok-lesen-text"><?= $offen === 0 ? 'Artikel werden für die Fragen vorbereitet …' : ($offen === 1 ? 'Ein Dokument wird gelesen …' : $offen . ' Dokumente werden gelesen …') ?></span>
        <button type="button" class="btn btn-rand btn-klein ml-2" id="dok-lesen-neu" hidden>Erneut versuchen</button></div>
    <?php endif; ?>
    <?php if ($liste === []): ?>
      <div class="p-5"><div class="leer"><?= $istAdmin ? 'Noch keine Dokumente. Lade rechts eine Datei hoch oder nimm einen Eintrag aus dem Archiv auf.' : 'In deinen Bereichen gibt es noch keine Dokumente.' ?></div></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Dokument</th><th>Bereich</th><th>Status</th><th class="text-right">Abschnitte</th><th class="text-right">Größe</th><?php if ($istAdmin): ?><th></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($liste as $d): [$st, $stKlasse] = $statusText[$d['status']] ?? [$d['status'], '']; ?>
          <tr>
            <td class="max-w-xs">
              <?php if ($archivLink): ?><a class="break-words font-medium" href="<?= e(url('archiv/eintrag.php', ['id' => $d['archiv_id']])) ?>"><?= e($d['name'] !== '' ? $d['name'] : 'Archiveintrag ' . $d['archiv_id']) ?></a>
              <?php else: ?><span class="break-words font-medium"><?= e($d['name']) ?></span><?php endif; ?>
              <span class="block text-xs text-leise"><?= $d['eigene_datei'] ? 'Hochgeladen' : 'Aus dem Archiv' ?> · <?= e(wissenZeit($d['angelegt_am'])) ?></span>
            </td>
            <td><?= e($d['kategorie']) ?></td>
            <td>
              <span class="badge <?= $stKlasse ?>"><?= e($st) ?></span>
              <?php if ($d['meldung'] !== ''): ?><span class="mt-1 block max-w-64 text-xs text-leise"><?= e($d['meldung']) ?></span><?php endif; ?>
            </td>
            <td class="text-right tabular-nums"><?= $d['abschnitte'] ?><?= $d['seiten'] > 0 ? '<span class="block text-xs text-leise">' . $d['seiten'] . ' S.</span>' : '' ?></td>
            <td class="whitespace-nowrap text-right tabular-nums"><?= e(Archiv::groesseText($d['groesse'])) ?></td>
            <?php if ($istAdmin): ?>
              <td class="min-w-44">
                <div class="grid justify-items-end gap-2">
                  <form method="post" class="flex flex-wrap items-center justify-end gap-2"><?= csrfFeld() ?><input type="hidden" name="aktion" value="verschieben"><input type="hidden" name="id" value="<?= $d['id'] ?>">
                    <select class="select w-36" name="kategorie" aria-label="Bereich von <?= e($d['name']) ?>"><?= optionen($kategorieNamen, $d['kategorie_id']) ?></select>
                    <button class="btn btn-rand btn-klein">Verschieben</button></form>
                  <div class="flex flex-wrap justify-end gap-2">
                    <?php if ($d['status'] === 'fehler'): ?>
                      <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="neu_lesen"><input type="hidden" name="id" value="<?= $d['id'] ?>"><button class="btn btn-rand btn-klein">Erneut lesen</button></form>
                    <?php endif; ?>
                    <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="entfernen"><input type="hidden" name="id" value="<?= $d['id'] ?>">
                      <button class="btn btn-gefahr btn-klein" data-bestaetigen="<?= e($d['eigene_datei'] ? 'Dokument entfernen? Die hochgeladene Datei wird im Archiv vernichtet.' : 'Dokument aus der Dokumentensuche entfernen? Die Archivdatei bleibt erhalten.') ?>">Entfernen</button></form>
                  </div>
                </div>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <?php if ($istAdmin): ?>
  <div class="grid gap-6 self-start">
    <section class="karte" aria-labelledby="dok-platz">
      <div class="karte-kopf"><h2 class="karte-titel" id="dok-platz">Belegter Platz</h2></div>
      <div class="karte-inhalt grid gap-2 text-sm">
        <div class="h-2 overflow-hidden rounded-full bg-papier" role="progressbar" aria-valuenow="<?= $prozent ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Belegter Platz für Dokumente"><div class="h-full rounded-full <?= $prozent >= 90 ? 'bg-minus' : 'bg-akzent' ?>" style="width:<?= $prozent ?>%"></div></div>
        <p><span class="tabular-nums"><?= e(Archiv::groesseText($belegt)) ?></span> von <span class="tabular-nums"><?= e(Archiv::groesseText($limit)) ?></span> belegt. Eine Datei darf höchstens <?= e(Archiv::groesseText($dokumente->limitDatei())) ?> groß sein.</p>
      </div>
    </section>

    <form method="post" enctype="multipart/form-data" class="karte">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="hochladen">
      <div class="karte-kopf"><h2 class="karte-titel">Dokument hochladen</h2></div>
      <div class="karte-inhalt grid gap-4 text-sm">
        <div><label class="label" for="dok-datei">Dateien</label><input class="input" type="file" id="dok-datei" name="datei[]" multiple required accept=".pdf,.txt,.md,.csv,.docx,.odt,.xlsx,.png,.jpg,.jpeg,.webp"></div>
        <div><label class="label" for="dok-kategorie">Bereich</label><select class="select" id="dok-kategorie" name="kategorie"><?= optionen($kategorieNamen, '') ?></select></div>
        <p class="hilfe">Erlaubt: PDF, TXT, MD, CSV, Word (DOCX), OpenDocument (ODT), Excel (XLSX). Scans und Fotos lassen sich nur mit eingeschalteter KI-Texterkennung lesen (Einstellungen). Wer den Bereich sehen darf, entscheidet, wer das Dokument findet.</p>
        <div><button class="btn btn-primaer">Hochladen</button></div>
      </div>
    </form>

    <form method="post" class="karte">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="aus_archiv">
      <div class="karte-kopf"><h2 class="karte-titel">Aus dem Archiv aufnehmen</h2></div>
      <div class="karte-inhalt grid gap-4 text-sm">
        <?php if ($kandidaten === [] || !$archivLink): ?>
          <p class="text-leise">Im Archiv gibt es zurzeit keine Dateien, die sich aufnehmen lassen.</p>
        <?php else: ?>
          <div><label class="label" for="dok-archiv">Archiveintrag</label>
            <select class="select" id="dok-archiv" name="archiv_id"><?php foreach ($kandidaten as $k): ?><option value="<?= $k['id'] ?>"><?= e($k['archivnummer'] . ' – ' . $k['dateiname'] . ' (' . Archiv::groesseText($k['groesse']) . ')') ?></option><?php endforeach; ?></select></div>
          <div><label class="label" for="dok-archiv-kategorie">Bereich</label><select class="select" id="dok-archiv-kategorie" name="kategorie"><?= optionen($kategorieNamen, '') ?></select></div>
          <p class="hilfe">Die Datei bleibt im Archiv und wird nicht kopiert. Wird der Archiveintrag vernichtet, ist das Dokument nicht mehr durchsuchbar.</p>
          <div><button class="btn btn-primaer">In die Dokumentensuche aufnehmen</button></div>
        <?php endif; ?>
      </div>
    </form>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
