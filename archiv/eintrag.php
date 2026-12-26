<?php
declare(strict_types=1);
// App „Archiv“: Detailseite eines Eintrags mit Angaben, Schlagwörtern, Versionen, Protokoll und Vernichtung.
require __DIR__ . '/_archiv.php';

$id = (int)($_GET['id'] ?? 0);
$eintrag = $archiv->finden($id, $mitPersonal);
if ($eintrag === null) {
    flash('Der Archiveintrag wurde nicht gefunden.', 'fehler');
    umleiten('archiv/index.php');
}

if (istPost()) {
    csrfPruefen();
    try {
        if (($_POST['aktion'] ?? '') === 'metadaten') {
            $geaendert = $archiv->metadatenAendern($id, (string)($_POST['schlagwoerter'] ?? ''), (string)($_POST['beschreibung'] ?? ''), $mitPersonal);
            flash($geaendert ? 'Schlagwörter und Beschreibung gespeichert.' : 'Es gab keine Änderungen.');
        } elseif (($_POST['aktion'] ?? '') === 'vorzeitig') {
            adminPflicht();
            if (($_POST['bestaetigt'] ?? '') !== '1' || trim((string)($_POST['nummer'] ?? '')) !== $eintrag['archivnummer']) {
                throw new EingabeFehler('Bitte bestätige die Vernichtung und tippe zur Sicherheit die Archivnummer ' . $eintrag['archivnummer'] . ' ein.');
            }
            $archiv->vernichten($id, (string)($_POST['begruendung'] ?? ''), null, true);
            flash('Die Datei zu ' . $eintrag['archivnummer'] . ' wurde vorzeitig vernichtet. Eintrag, Prüfsumme und Protokoll (mit Begründung) bleiben erhalten.');
        } elseif (($_POST['aktion'] ?? '') === 'vernichten') {
            adminPflicht();
            if (($_POST['bestaetigt'] ?? '') !== '1') {
                throw new EingabeFehler('Bitte die Vernichtung ausdrücklich bestätigen.');
            }
            $archiv->vernichten($id, (string)($_POST['begruendung'] ?? ''));
            flash('Die Datei zu ' . $eintrag['archivnummer'] . ' wurde vernichtet. Eintrag, Prüfsumme und Protokoll bleiben erhalten.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('archiv/eintrag.php', ['id' => $id]);
}

$versionen = $archiv->versionen($id, $mitPersonal);
$protokoll = $archiv->protokollZu($id);
$bezug = archivBezug($eintrag, $istAdmin);
[$statusText, $statusKlasse] = archivStatus($eintrag);
$aktiv = $eintrag['status'] === 'aktiv';

$titel = $eintrag['dateiname'];
$unter = 'liste';
$kopfAktionen = $aktiv
    ? (in_array($eintrag['mime'], Archiv::ANZEIGBAR, true) ? '<a class="btn btn-rand" href="' . e(url('archiv/datei.php', ['id' => $id])) . '" target="_blank" rel="noopener">Ansehen</a>' : '')
        . '<a class="btn btn-rand" href="' . e(url('archiv/datei.php', ['id' => $id, 'download' => 1])) . '">Herunterladen</a>'
        . (Archiv::uploadGesperrt($eintrag['bezug_typ']) ? '' : '<a class="btn btn-primaer" href="' . e(url('archiv/hochladen.php', ['version_von' => $id])) . '">Neue Version</a>')
    : '';
$zusatzSkripte = ['js/spracheingabe.js']; // Mikrofon-Knöpfe an den Feldern mit data-sprache
require __DIR__ . '/../includes/kopf.php';
?>
<p class="-mt-2 mb-5 flex flex-wrap items-center gap-2 text-sm text-leise"><span class="font-medium text-tinte"><?= e($eintrag['archivnummer']) ?></span><span class="badge <?= $statusKlasse ?>"><?= e($statusText) ?></span></p>
<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Angaben</h2></div>
    <dl class="karte-inhalt grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[auto_1fr]">
      <?php foreach ([
          'Quelle' => Archiv::QUELLEN[$eintrag['quelle']] ?? $eintrag['quelle'],
          'Dokumentart' => Archiv::DOKUMENTARTEN[$eintrag['dokumentart']]['name'] ?? $eintrag['dokumentart'],
          'Belegdatum' => $eintrag['belegdatum'] !== null ? datumDe($eintrag['belegdatum']) : '–',
          'Abgelegt am' => archivZeit($eintrag['angelegt_am']),
          'Aufbewahren bis' => datumDe($eintrag['aufbewahren_bis']),
          'In Quelle entfernt' => archivZeit($eintrag['quelle_entfernt_am']),
          'Dateityp' => $eintrag['mime'],
          'Größe' => Archiv::groesseText((int)$eintrag['groesse']),
      ] as $label => $wert): ?>
        <dt class="text-leise"><?= e($label) ?></dt><dd class="text-tinte"><?= e((string)$wert) ?></dd>
      <?php endforeach; ?>
      <dt class="text-leise">Bezug</dt>
      <dd><?php if ($bezug === null): ?>–<?php elseif ($bezug['url'] === null): ?><?= e($bezug['text']) ?><?php else: ?><a href="<?= e($bezug['url']) ?>"><?= e($bezug['text']) ?></a><?php endif; ?></dd>
      <dt class="text-leise">SHA-256</dt><dd class="break-all font-mono text-xs text-tinte"><?= e($eintrag['sha256']) ?></dd>
    </dl>
  </section>

  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Schlagwörter und Beschreibung</h2></div>
    <form method="post" class="karte-inhalt grid gap-4">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="metadaten">
      <div><label class="label" for="schlagwoerter">Schlagwörter</label><input class="input" id="schlagwoerter" name="schlagwoerter" maxlength="500" value="<?= e((string)$eintrag['schlagwoerter']) ?>"></div>
      <div><label class="label" for="beschreibung">Beschreibung</label><textarea class="input min-h-28" id="beschreibung" name="beschreibung" rows="4" maxlength="10000"><?= e((string)$eintrag['beschreibung']) ?></textarea></div>
      <p class="hilfe">Datei, Name und Prüfsumme sind unveränderlich. Jede Änderung hier wird protokolliert.</p>
      <div><button class="btn btn-primaer">Speichern</button></div>
    </form>
  </section>
</div>

<?php
$wissenDokumente = $istAdmin && appAn('wissen') ? new WissenDokumente(db(), $ich['org_id'], $ich['benutzer_id']) : null;
if ($wissenDokumente !== null && $wissenDokumente->aufnehmbar($eintrag)):
    $wissenKategorien = array_column((new Wissen(db(), $ich['org_id'], $ich['benutzer_id']))->kategorien(), 'name', 'id'); ?>
  <section class="karte mt-6">
    <div class="karte-kopf"><h2 class="karte-titel">Dokumentensuche</h2></div>
    <?php if ($wissenKategorien === []): ?>
      <p class="karte-inhalt text-sm text-leise">Lege in der <a href="<?= e(url('wissen/kategorien.php')) ?>">Wissensdatenbank</a> zuerst einen Bereich an, dann lässt sich diese Datei in die Dokumentensuche aufnehmen.</p>
    <?php else: ?>
    <form method="post" action="<?= e(url('wissen/dokumente.php')) ?>" class="karte-inhalt grid max-w-2xl gap-4 text-sm">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="aus_archiv"><input type="hidden" name="archiv_id" value="<?= $id ?>">
      <p>Die Datei wird gelesen und lässt sich dann mit Fragen im Reiter „Fragen“ der Wissensdatenbank finden. Sie bleibt im Archiv und wird nicht kopiert.</p>
      <div><label class="label" for="wissen-kategorie">Bereich</label><select class="select" id="wissen-kategorie" name="kategorie"><?= optionen($wissenKategorien, '') ?></select></div>
      <div><button class="btn btn-rand">In die Dokumentensuche aufnehmen</button></div>
    </form>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if (count($versionen) > 1): ?>
  <section class="karte mt-6">
    <div class="karte-kopf"><h2 class="karte-titel">Versionen</h2></div>
    <ol class="karte-inhalt list-decimal space-y-1 pl-10 text-sm">
      <?php foreach ($versionen as $v): ?>
        <li><?php if ((int)$v['id'] === $id): ?><strong><?= e($v['archivnummer'] . ' – ' . $v['dateiname']) ?></strong> (diese Version)<?php else: ?>
          <a href="<?= e(url('archiv/eintrag.php', ['id' => $v['id']])) ?>"><?= e($v['archivnummer'] . ' – ' . $v['dateiname']) ?></a><?php endif; ?>
          <span class="text-leise">· <?= e(archivZeit($v['angelegt_am'])) ?></span></li>
      <?php endforeach; ?>
    </ol>
  </section>
<?php endif; ?>

<section class="karte mt-6">
  <div class="karte-kopf"><h2 class="karte-titel">Protokoll</h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Zeitpunkt</th><th>Aktion</th><th>Benutzer</th><th>Angaben</th></tr></thead>
    <tbody>
    <?php foreach ($protokoll as $p): ?>
      <tr>
        <td class="whitespace-nowrap tabular-nums"><?= e(archivZeit($p['zeitpunkt'])) ?></td>
        <td class="whitespace-nowrap"><?= e(Archiv::AKTIONEN[$p['aktion']] ?? $p['aktion']) ?></td>
        <td class="whitespace-nowrap"><?= $p['benutzer_id'] === null ? '<span class="text-leise">System</span>' : e($p['benutzer_name'] ?? 'gelöschter Benutzer') ?></td>
        <td class="text-leise"><?= e(archivDetails((string)$p['details'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>

<?php if ($istAdmin && Archiv::istFreiZurVernichtung($eintrag)): ?>
  <section class="karte mt-6 border-warn/40">
    <div class="karte-kopf"><h2 class="karte-titel">Vernichten</h2></div>
    <form method="post" class="karte-inhalt grid max-w-2xl gap-4 text-sm">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="vernichten">
      <p>Die Aufbewahrungsfrist ist am <?= e(datumDe($eintrag['aufbewahren_bis'])) ?> abgelaufen. Beim Vernichten wird die Datei gelöscht; Eintrag, Prüfsumme und Protokoll bleiben als Nachweis.</p>
      <div><label class="label" for="begruendung">Begründung</label><input class="input" id="begruendung" name="begruendung" data-sprache="text" maxlength="1000" required></div>
      <label class="flex items-center gap-2"><input type="checkbox" name="bestaetigt" value="1" required class="accent-akzent"> Ich bestätige die endgültige Vernichtung der Datei.</label>
      <div><button class="btn btn-gefahr" data-bestaetigen="Datei endgültig vernichten? Das lässt sich nicht rückgängig machen.">Datei vernichten</button></div>
    </form>
  </section>
<?php endif; ?>
<?php if ($istAdmin && $eintrag['status'] === 'aktiv' && !Archiv::istFreiZurVernichtung($eintrag)): ?>
  <section class="karte mt-6 border-warn/40">
    <div class="karte-kopf"><h2 class="karte-titel">Vorzeitig vernichten</h2></div>
    <form method="post" class="karte-inhalt grid max-w-2xl gap-4 text-sm">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="vorzeitig">
      <p>Die Aufbewahrungsfrist läuft noch bis <?= e(datumDe($eintrag['aufbewahren_bis'])) ?>. Nur für Testbelege und Irrtümer: Die Datei wird gelöscht, Eintrag, Prüfsumme und Protokoll bleiben als Nachweis, die Vernichtung wird mit deiner Begründung als „vorzeitig“ protokolliert. Echte Belege dürfen vor Fristende nicht vernichtet werden.</p>
      <div><label class="label" for="vz-begruendung">Begründung (mindestens 10 Zeichen)</label><input class="input" id="vz-begruendung" name="begruendung" data-sprache="text" maxlength="1000" minlength="10" required placeholder="z. B. Testbeleg, keine echte Rechnung"></div>
      <div><label class="label" for="vz-nummer">Archivnummer zur Bestätigung</label><input class="input" id="vz-nummer" name="nummer" autocomplete="off" required placeholder="<?= e($eintrag['archivnummer']) ?>"></div>
      <label class="flex items-center gap-2"><input type="checkbox" name="bestaetigt" value="1" required class="accent-akzent"> Ich bestätige, dass dies ein Testbeleg ist und die Datei endgültig vernichtet wird.</label>
      <div><button class="btn btn-gefahr" data-bestaetigen="Datei vorzeitig und endgültig vernichten? Das lässt sich nicht rückgängig machen.">Datei vorzeitig vernichten</button></div>
    </form>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
