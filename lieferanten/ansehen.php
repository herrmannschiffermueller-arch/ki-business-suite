<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$lieferanten = new Lieferanten(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$l = $lieferanten->bewertbar($id);
if ($l === null) {
    http_response_code(404);
    exit('Kreditor nicht gefunden.');
}

if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['einschaetzung'])) {
            $ki = new EinkaufAgent(db(), $ich['org_id']);
            flash('KI-Einschätzung: ' . $ki->lieferantenEinschaetzung($l, $lieferanten->bewertungen($id)));
        } elseif (isset($_POST['loeschen'])) {
            $lieferanten->bewertungLoeschen($id, (int)$_POST['loeschen']);
            flash('Bewertung gelöscht.');
        } elseif ((int)($_POST['bewertung'] ?? 0) > 0) {
            $lieferanten->bewertungAendern($id, (int)$_POST['bewertung'], $_POST);
            flash('Bewertung geändert.');
        } else {
            $lieferanten->bewerten($id, $_POST);
            flash('Bewertung gespeichert.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('lieferanten/ansehen.php', ['id' => $id]);
}

$bewertungen = $lieferanten->bewertungen($id);
// „Bearbeiten“ in der Tabelle lädt die Bewertung in das Formular
$bearbeiten = null;
foreach ($bewertungen as $b) {
    if ((int)$b['id'] === (int)($_GET['bewertung'] ?? 0)) {
        $bearbeiten = $b;
    }
}
$hinweis = Lieferanten::hinweis($bewertungen);
$noten = array_map(fn($b) => Lieferanten::gesamtnote((int)$b['qualitaet'], (int)$b['liefertreue'], (int)$b['preis']), $bewertungen);
$schnitt = $noten !== [] ? round(array_sum($noten) / count($noten), 1) : null;
$klasse = Lieferanten::klasse($schnitt);

$titel = Kontakte::name($l);
$person = $l['typ'] === 'person';
$app = 'lieferanten';
$zusatzSkripte = ['js/spracheingabe.js'];
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('lieferanten/index.php')) . '">Zur Liste</a>'
    . '<a class="btn btn-primaer" href="' . e(url($person ? 'kontakte/bearbeiten.php' : 'lieferanten/bearbeiten.php', ['id' => $id])) . '">Bearbeiten</a>';
require __DIR__ . '/../includes/kopf.php';
// Nach dem Anlegen aus einer Rechnung: die noch freie Datei als Eingangsrechnung anbieten
$rechnungDatei = appAn('eingangsrechnungen') ? (new EingangsrechnungDateien(db(), $ich['org_id']))->info((int)($_GET['datei'] ?? 0)) : null;
if ($rechnungDatei !== null && $rechnungDatei['rechnung_id'] === null): ?>
  <div class="karte mb-5 flex flex-wrap items-center justify-between gap-3 p-4">
    <p class="text-sm">Die Rechnung „<?= e($rechnungDatei['name']) ?>“ ist noch gespeichert.</p>
    <a class="btn btn-primaer" href="<?= e(url('eingangsrechnungen/hochladen.php', ['datei' => $rechnungDatei['id']])) ?>">Rechnung jetzt als Eingangsrechnung eintragen</a>
  </div>
<?php endif;
$zeile = fn(string $label, string $wert) => $wert === '' ? '' : '<div class="grid grid-cols-[7.5rem_1fr] gap-3 py-2"><dt class="text-leise">' . e($label) . '</dt><dd class="min-w-0 break-words text-tinte">' . $wert . '</dd></div>';
$anschrift = trim($l['strasse'] . ', ' . trim($l['plz'] . ' ' . $l['ort']), ', ');
?>
<div class="grid gap-5 lg:grid-cols-3">
  <section class="karte lg:col-span-1">
    <div class="karte-inhalt">
      <h2 class="mb-2 text-base font-semibold text-tinte">Stammdaten</h2>
      <dl class="divide-y divide-linie text-sm">
        <?= $zeile('Kreditoren-Nr.', e((string)$l['lieferantennummer'])) ?>
        <?= $zeile('Anschrift', e($anschrift)) ?>
        <?= $zeile('Land', $l['land'] === 'Deutschland' ? '' : e((string)$l['land'])) ?>
        <?= $zeile('Anrede', e((string)$l['anrede'])) ?>
        <?= $zeile('Kontakt', e((string)($l['kontaktperson'] ?? ''))) ?>
        <?= $zeile('E-Mail', $l['email'] !== '' ? '<a href="mailto:' . e($l['email']) . '">' . e($l['email']) . '</a>' : '') ?>
        <?= $zeile('Telefon', e($l['telefon'])) ?>
        <?= $zeile('Fax', e((string)$l['fax'])) ?>
        <?= $zeile('Website', e($l['website'])) ?>
        <?= $zeile('USt-IdNr.', e($l['ust_id'])) ?>
        <?= $zeile('IBAN', (string)($l['iban'] ?? '') !== '' ? '<span class="break-all">' . e(trim(chunk_split((string)$l['iban'], 4, ' '))) . '</span>' : '') ?>
        <?= $zeile('Notiz', nl2br(e((string)$l['notiz']))) ?>
      </dl>
    </div>
  </section>
  <section class="karte lg:col-span-2">
    <div class="karte-inhalt">
      <div class="mb-3 flex flex-wrap items-center gap-3">
        <h2 class="text-base font-semibold text-tinte">Bewertung</h2>
        <span class="badge<?= $klasse === 'A' ? ' badge-akzent' : '' ?>">Einstufung <?= e($klasse) ?></span>
        <?php if ($schnitt !== null): ?><span class="text-sm text-leise">Durchschnitt <?= e(number_format($schnitt, 1, ',', '')) ?> von 5 aus <?= count($bewertungen) ?> Bewertung<?= count($bewertungen) === 1 ? '' : 'en' ?></span><?php endif; ?>
      </div>
      <p class="hinweis mb-4" role="note"><strong>Hinweis:</strong> <?= e($hinweis) ?></p>
      <?php if (!$person && EinkaufAgent::verfuegbar($ich['org']) && $bewertungen !== []): ?>
        <form method="post" class="mb-4"><?= csrfFeld() ?><button class="btn btn-rand" name="einschaetzung" value="1">KI-Einschätzung einholen</button></form>
      <?php endif; ?>
      <form method="post" class="grid gap-3 sm:grid-cols-4" id="bewertung">
        <?= csrfFeld() ?>
        <?php if ($bearbeiten !== null): ?><input type="hidden" name="bewertung" value="<?= (int)$bearbeiten['id'] ?>">
          <p class="m-0 text-sm font-medium text-tinte sm:col-span-4">Bewertung vom <?= e(date('d.m.Y', strtotime($bearbeiten['datum']))) ?> ändern · <a href="<?= e(url('lieferanten/ansehen.php', ['id' => $id])) ?>">Abbrechen</a></p><?php endif; ?>
        <?php foreach (Lieferanten::KRITERIEN as $schluessel => [$name, $gewicht]): ?>
          <div><label class="label" for="n-<?= e($schluessel) ?>"><?= e($name) ?> (<?= $gewicht ?> %)</label>
            <select class="select" id="n-<?= e($schluessel) ?>" name="<?= e($schluessel) ?>" required><option value="">–</option><?= optionen([5 => '5 – sehr gut', 4 => '4 – gut', 3 => '3 – befriedigend', 2 => '2 – schwach', 1 => '1 – mangelhaft'], (string)($bearbeiten[$schluessel] ?? '')) ?></select></div>
        <?php endforeach; ?>
        <div><label class="label" for="n-datum">Datum</label><input class="input" id="n-datum" type="date" name="datum" value="<?= e((string)($bearbeiten['datum'] ?? date('Y-m-d'))) ?>"></div>
        <div class="sm:col-span-3"><label class="label" for="n-bem">Bemerkung</label><input class="input" id="n-bem" name="bemerkung" data-sprache="text" maxlength="255" value="<?= e((string)($bearbeiten['bemerkung'] ?? '')) ?>" placeholder="z. B. Lieferung 3 Tage zu spät"></div>
        <div class="flex items-end"><button class="btn btn-primaer w-full"><?= $bearbeiten === null ? 'Bewertung speichern' : 'Änderung speichern' ?></button></div>
      </form>
    </div>
    <?php if ($bewertungen !== []): ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Datum</th><th class="text-right">Qualität</th><th class="text-right">Liefertreue</th><th class="text-right">Preis</th><th class="text-right">Gesamt</th><th>Bemerkung</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($bewertungen as $i => $b): ?>
          <tr>
            <td class="whitespace-nowrap"><?= e(date('d.m.Y', strtotime($b['datum']))) ?></td>
            <td class="text-right tabular-nums"><?= (int)$b['qualitaet'] ?></td>
            <td class="text-right tabular-nums"><?= (int)$b['liefertreue'] ?></td>
            <td class="text-right tabular-nums"><?= (int)$b['preis'] ?></td>
            <td class="text-right font-medium tabular-nums"><?= e(number_format($noten[$i], 1, ',', '')) ?></td>
            <td class="text-leise"><?= e($b['bemerkung']) ?></td>
            <td><div class="flex justify-end gap-2"><a class="btn btn-rand" href="<?= e(url('lieferanten/ansehen.php', ['id' => $id, 'bewertung' => $b['id']])) ?>#bewertung">Bearbeiten</a><form method="post" data-bestaetigen="Bewertung löschen?"><?= csrfFeld() ?><button class="btn btn-rand" name="loeschen" value="<?= (int)$b['id'] ?>">Löschen</button></form></div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
