<?php
declare(strict_types=1);
// App „Wissensdatenbank“: ein Artikel mit Text, Anhängen, Verweisen und den Aktionen, die der Benutzer ausführen darf.
require __DIR__ . '/_wissen.php';

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
try {
    $artikel = $wissen->artikel($id);
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
    umleiten('wissen/index.php');
}

if (istPost()) {
    csrfPruefen();
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'neue_fassung':
                $f = $wissen->neueFassung($id);
                flash('Die neue Fassung ist als Entwurf angelegt. Ändere sie und lege sie zur Freigabe vor.');
                umleiten('wissen/bearbeiten.php', ['fassung' => $f]);
            case 'ueberholt':
                $wissen->ueberholtSetzen($id);
                flash('Der Artikel ist jetzt „überholt“. Die Suche blendet ihn aus, bis „auch überholte“ gewählt ist.');
                break;
            case 'wiederherstellen':
                $f = $wissen->wiederherstellen($id, (int)($_POST['fassung'] ?? 0));
                flash('Die Fassung ist als neuer Entwurf wiederhergestellt. Prüfe ihn und veröffentliche ihn.');
                umleiten('wissen/bearbeiten.php', ['fassung' => $f]);
            case 'loeschen':
                if (($_POST['bestaetigt'] ?? '') !== '1') {
                    throw new EingabeFehler('Bitte das Löschen ausdrücklich bestätigen.');
                }
                $wissen->loeschen($id);
                flash('Der Artikel ' . $artikel['nummer_text'] . ' wurde mit allen Fassungen und Anhängen gelöscht.');
                umleiten('wissen/index.php');
            case 'eigenschaften':
                $wissen->eigenschaften($id, (int)($_POST['kategorie'] ?? 0), ($_POST['pruefer'] ?? '') === '' ? null : (int)$_POST['pruefer'], (int)($_POST['rhythmus'] ?? 0));
                flash('Die Eigenschaften sind gespeichert.');
                break;
            case 'pruefung':
                $wissen->pruefungBestaetigen($id);
                flash('Die Prüfung ist bestätigt.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('wissen/artikel.php', ['id' => $id]);
}

// Angezeigte Fassung: die veröffentlichte, oder (nur Artikel ohne Veröffentlichung) die offene des Autors bzw. Administrators
$fassung = $artikel['veroeffentlichte_fassung'] ?? $artikel['offene_fassung'];
if ($fassung === null) {
    flash('Der Artikel hat noch keine lesbare Fassung.', 'fehler');
    umleiten('wissen/index.php');
}
$offen = $artikel['offene_fassung'];
$anhaenge = $wissen->anhaenge((int)$fassung['id']);
$verweise = $wissen->verweise($id);
[$statusText, $statusKlasse] = wissenStatus($artikel['status']);
$faellig = $artikel['naechste_pruefung'] !== null && $artikel['naechste_pruefung'] <= date('Y-m-d');
$darfPruefen = $faellig && ($istAdmin || $artikel['pruefer_id'] === $ich['benutzer_id']);
$kategorien = $wissen->kategorien();
$benutzer = $istAdmin ? array_filter((new Benutzer(db(), $ich['org_id']))->liste(), fn($b) => (int)($b['aktiv'] ?? 1) === 1) : [];

$titel = $fassung['titel'];
$unter = 'suche';
$kopfAktionen = '';
if ($offen !== null) {
    $kopfAktionen .= '<a class="btn btn-rand" href="' . e(url('wissen/bearbeiten.php', ['fassung' => $offen['id']])) . '">' . ($offen['zustand'] === 'vorgelegt' && $istAdmin ? 'Entwurf prüfen' : 'Entwurf bearbeiten') . '</a>';
}
$kopfAktionen .= '<a class="btn btn-rand" href="' . e(url('wissen/historie.php', ['id' => $id])) . '">Historie</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<p class="-mt-2 mb-5 flex flex-wrap items-center gap-2 text-sm text-leise">
  <span class="font-medium text-tinte"><?= e($artikel['nummer_text']) ?></span><span>· <?= e($artikel['kategorie']) ?></span>
  <span class="badge <?= $statusKlasse ?>"><?= e($statusText) ?></span>
  <?php if ($artikel['sichtbarkeit'] === 'admin'): ?><span class="badge badge-akzent">nur Administratoren</span><?php endif; ?>
  <?php if ($fassung['zustand'] === 'veroeffentlicht'): ?><span>· Fassung <?= (int)$fassung['nummer'] ?>, veröffentlicht <?= e(wissenZeit($fassung['veroeffentlicht_am'])) ?></span><?php endif; ?>
</p>

<?php if ($artikel['status'] === 'ueberholt'): ?>
  <div class="hinweis hinweis-info mb-5 border-warn/40" role="status">Dieser Artikel ist <strong>überholt</strong> und wird in der Suche normalerweise ausgeblendet. Prüfe vor der Anwendung, ob die Angaben noch stimmen.</div>
<?php endif; ?>
<?php if ($faellig): ?>
  <div class="hinweis hinweis-info mb-5 flex flex-wrap items-center justify-between gap-3 border-warn/40" role="status">
    <span>Die Prüfung war fällig am <?= e(datumDe($artikel['naechste_pruefung'])) ?>. Der Artikel ist möglicherweise nicht mehr aktuell.</span>
    <?php if ($darfPruefen): ?><form method="post"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aktion" value="pruefung"><button class="btn btn-rand btn-klein">Ist aktuell</button></form><?php endif; ?>
  </div>
<?php endif; ?>
<?php if ($offen !== null && $artikel['status'] !== 'entwurf'): ?>
  <div class="hinweis hinweis-info mb-5" role="status">Zu diesem Artikel gibt es einen offenen Entwurf (<?= e(wissenZustand($offen['zustand'])[0]) ?>).</div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
  <article class="karte self-start">
    <div class="karte-inhalt wissen-text"><?= wissenHtml($wissen, $fassung) /* Markdown::html maskiert allen Text */ ?></div>
  </article>

  <aside class="grid gap-6 self-start">
    <?php if ($anhaenge !== []): ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Anhänge</h2></div>
        <ul class="karte-inhalt grid gap-2 text-sm">
          <?php foreach ($anhaenge as $a): ?>
            <li class="flex flex-wrap items-center justify-between gap-2">
              <span class="min-w-0 break-words"><?= e($a['name']) ?> <span class="text-xs text-leise">· <?= e(Archiv::groesseText($a['groesse'])) ?></span></span>
              <span class="flex gap-2">
                <?php if (in_array($a['mime'], Archiv::ANZEIGBAR, true)): ?><a href="<?= e(url('wissen/datei.php', ['id' => $a['id']])) ?>" target="_blank" rel="noopener">Ansehen</a><?php endif; ?>
                <a href="<?= e(url('wissen/datei.php', ['id' => $a['id'], 'download' => 1])) ?>">Laden</a>
              </span>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Verweise</h2></div>
      <div class="karte-inhalt grid gap-3 text-sm">
        <div><p class="text-xs font-semibold text-leise">Dieser Artikel verweist auf</p>
          <?php if ($verweise['aus'] === []): ?><p class="text-leise">–</p><?php else: ?><ul><?php foreach ($verweise['aus'] as $v): ?>
            <li><a href="<?= e(url('wissen/artikel.php', ['id' => $v['artikel_id']])) ?>"><?= e($v['nummer_text'] . ' ' . $v['titel']) ?></a></li><?php endforeach; ?></ul><?php endif; ?></div>
        <div><p class="text-xs font-semibold text-leise">Verwiesen wird von</p>
          <?php if ($verweise['ein'] === []): ?><p class="text-leise">–</p><?php else: ?><ul><?php foreach ($verweise['ein'] as $v): ?>
            <li><a href="<?= e(url('wissen/artikel.php', ['id' => $v['artikel_id']])) ?>"><?= e($v['nummer_text'] . ' ' . $v['titel']) ?></a></li><?php endforeach; ?></ul><?php endif; ?></div>
      </div>
    </section>

    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Angaben</h2></div>
      <dl class="karte-inhalt grid gap-x-4 gap-y-1.5 text-sm [grid-template-columns:auto_1fr]">
        <dt class="text-leise">Autor</dt><dd><?= e($wissen->fassung((int)$fassung['id'])['autor_name'] ?: '–') ?></dd>
        <dt class="text-leise">Geändert</dt><dd><?= e(wissenZeit($artikel['geaendert_am'])) ?></dd>
        <dt class="text-leise">Prüfung</dt><dd><?= $artikel['pruef_monate'] > 0 ? 'alle ' . (int)$artikel['pruef_monate'] . ' Monate, nächste ' . e(datumDe($artikel['naechste_pruefung'])) : 'kein Rhythmus' ?></dd>
      </dl>
    </section>

    <?php if ($artikel['status'] === 'veroeffentlicht' && $offen === null): ?>
      <form method="post"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aktion" value="neue_fassung">
        <button class="btn btn-rand w-full">Änderung vorschlagen (neue Fassung)</button>
        <p class="hilfe">Du bearbeitest einen Entwurf; der Artikel bleibt bis zur Freigabe unverändert.</p></form>
    <?php endif; ?>

    <?php if ($istAdmin): ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Verwalten</h2></div>
        <form method="post" class="karte-inhalt grid gap-3 text-sm">
          <?= csrfFeld() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aktion" value="eigenschaften">
          <div><label class="label" for="kategorie">Kategorie</label><select class="select" id="kategorie" name="kategorie"><?= optionen(array_column($kategorien, 'name', 'id'), $artikel['kategorie_id']) ?></select></div>
          <div><label class="label" for="pruefer">Prüfer</label><select class="select" id="pruefer" name="pruefer"><?= optionen(['' => 'Keiner'] + array_column($benutzer, 'name', 'id'), $artikel['pruefer_id'] ?? '') ?></select></div>
          <div><label class="label" for="rhythmus">Prüf-Rhythmus</label><select class="select" id="rhythmus" name="rhythmus"><?= optionen([0 => 'Keiner', 3 => 'Alle 3 Monate', 6 => 'Alle 6 Monate', 12 => 'Jährlich', 24 => 'Alle 2 Jahre'], $artikel['pruef_monate']) ?></select></div>
          <div><button class="btn btn-rand">Speichern</button></div>
        </form>
        <div class="flex flex-wrap gap-2 border-t border-linie p-4">
          <?php if ($artikel['status'] === 'veroeffentlicht'): ?>
            <form method="post"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aktion" value="ueberholt">
              <button class="btn btn-rand btn-klein" data-bestaetigen="Artikel auf „überholt“ setzen? Die Suche blendet ihn dann aus.">Auf „überholt“ setzen</button></form>
          <?php endif; ?>
          <form method="post" class="grid gap-2"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aktion" value="loeschen">
            <label class="flex items-center gap-2 text-xs"><input type="checkbox" name="bestaetigt" value="1" required class="accent-akzent"> Artikel mit allen Fassungen und Anhängen endgültig löschen</label>
            <div><button class="btn btn-gefahr btn-klein" data-bestaetigen="Artikel endgültig löschen? Das lässt sich nicht rückgängig machen.">Löschen</button></div></form>
        </div>
      </section>
    <?php endif; ?>
  </aside>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
