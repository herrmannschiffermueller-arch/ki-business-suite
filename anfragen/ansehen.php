<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$anfragen = new Anfragen(db(), $orgId);
$lieferanten = new Lieferanten(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$a = $anfragen->nachId($id);
if ($a === null) {
    http_response_code(404);
    exit('Anfrage nicht gefunden.');
}
$org = $ich['org'];
$hatPostfach = Kommunikation::konten($org, (int)$ich['benutzer_id'], db()) !== [];
$kiDa = EinkaufAgent::verfuegbar($org);
$dateien = new AnfrageDateien(db(), $orgId);

if (istPost()) {
    if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash(AnfrageDateien::zuGross(), 'fehler');
        umleiten('anfragen/ansehen.php', ['id' => $id]);
    }
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    $gid = (int)($_POST['angebot'] ?? 0);
    try {
        switch ($aktion) {
            case 'dateien':
                $neue = AnfrageDateien::uploadsLesen($_FILES['dateien'] ?? null);
                if ($neue === []) {
                    throw new EingabeFehler('Bitte eine Datei auswählen.');
                }
                foreach ($neue as [$inhalt, $name]) {
                    $dateien->speichern($id, (int)$ich['benutzer_id'], $inhalt, $name);
                }
                flash('Dateien hinzugefügt.');
                break;
            case 'datei_weg':
                $dateien->loeschen($id, (int)($_POST['datei'] ?? 0));
                flash('Datei entfernt.');
                break;
            case 'lieferant':
                $anfragen->lieferantHinzufuegen($id, (int)($_POST['lieferant'] ?? 0));
                flash('Lieferant hinzugefügt.');
                break;
            case 'entwurf':
                $g = $anfragen->angebot($gid) ?? throw new EingabeFehler('Eintrag nicht gefunden.');
                $k = $lieferanten->lieferant((int)$g['kontakt_id']) ?? throw new EingabeFehler('Lieferant nicht gefunden.');
                $e = $kiDa
                    ? (new EinkaufAgent(db(), $orgId))->anfrageEntwurf($a, $k, $lieferanten->bewertungen((int)$k['id']))
                    : EinkaufAgent::anfrageVorlage($a, (string)$k['firmenname'], (string)$ich['benutzer']['name']);
                $anfragen->entwurfSpeichern($gid, $e['betreff'], $e['text']);
                flash($kiDa ? 'Entwurf von der KI erstellt – bitte prüfen.' : 'Entwurf aus der Vorlage erstellt (ohne KI-Modell).');
                break;
            case 'entwurf_speichern':
                $anfragen->entwurfSpeichern($gid, (string)($_POST['betreff'] ?? ''), (string)($_POST['text'] ?? ''));
                flash('Entwurf gespeichert.');
                break;
            case 'senden':
                $anfragen->entwurfSpeichern($gid, (string)($_POST['betreff'] ?? ''), (string)($_POST['text'] ?? ''));
                umleiten('kommunikation/schreiben.php', ['anfrage' => $gid]);
                break;
            case 'angefragt':
            case 'abgesagt':
            case 'entwurf_zurueck':
                $anfragen->standSetzen($gid, $aktion === 'entwurf_zurueck' ? 'entwurf' : $aktion);
                flash('Stand gespeichert.');
                break;
            case 'angebot':
                $anfragen->angebotErfassen($gid, $_POST);
                flash('Angebot erfasst.');
                break;
            case 'bestellung':
                $neu = (new Bestellungen(db(), $orgId))->ausAngebot($gid, (int)$ich['benutzer_id']);
                flash('Bestellung als Entwurf angelegt. Bitte Positionen und Termin prüfen.');
                umleiten('bestellungen/ansehen.php', ['id' => $neu]);
                break;
            case 'entfernen':
                $anfragen->angebotLoeschen($gid);
                flash('Lieferant entfernt.');
                break;
            case 'status':
                $anfragen->statusSetzen($id, (string)($_POST['status'] ?? ''));
                flash('Status gespeichert.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('anfragen/ansehen.php', ['id' => $id]);
}

$angebote = $anfragen->angebote($id);
$anhaenge = $dateien->liste($id);
$offen = $a['status'] === 'offen';
$vergleich = $anfragen->vergleich($id);
$dabei = array_column($angebote, 'kontakt_id');
$auswahl = [];
foreach ($lieferanten->liste() as $l) {
    if (!in_array($l['id'], array_map('intval', $dabei), true)) {
        $auswahl[$l['id']] = $l['name'] . ($l['note'] !== null ? ' (Note ' . number_format($l['note'], 1, ',', '') . ')' : '');
    }
}
$stand = Anfragen::STATUS;

$titel = (string)$a['titel'];
$app = 'anfragen';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('anfragen/index.php')) . '">Zur Liste</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($offen || $anhaenge !== []): ?>
<section class="karte mb-5 max-w-3xl">
  <div class="karte-inhalt grid gap-3">
    <h2 class="text-base font-semibold text-tinte">Dateien zum Bedarf</h2>
    <?php if ($anhaenge !== []): ?>
      <ul class="divide-y divide-linie text-sm">
        <?php foreach ($anhaenge as $d): ?>
          <li class="flex flex-wrap items-center justify-between gap-3 py-2">
            <span class="min-w-0"><a class="break-all font-medium underline" href="<?= e(url('anfragen/datei.php', ['id' => $d['id']])) ?>"><?= e($d['name']) ?></a> <span class="text-leise">(<?= e(Archiv::groesseText($d['groesse'])) ?>)</span></span>
            <?php if ($offen): ?><form method="post" data-bestaetigen="Datei entfernen?"><?= csrfFeld() ?><input type="hidden" name="aktion" value="datei_weg"><input type="hidden" name="datei" value="<?= $d['id'] ?>"><button class="btn btn-klein btn-rand">Entfernen</button></form><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($offen): ?>
      <form method="post" enctype="multipart/form-data" class="flex flex-wrap items-center gap-2">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="dateien">
        <input class="input min-w-0 flex-1" type="file" name="dateien[]" multiple required aria-label="Dateien zum Bedarf" accept="<?= e(AnfrageDateien::endungen()) ?>">
        <button class="btn btn-rand">Hochladen</button>
      </form>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>
<section class="karte mb-5">
  <div class="karte-inhalt">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0 text-sm">
        <?php if (trim((string)$a['bedarf']) !== ''): ?><p class="whitespace-pre-line text-tinte"><?= e((string)$a['bedarf']) ?></p><?php endif; ?>
        <p class="mt-1 text-leise"><?= $a['menge'] !== '' ? 'Menge: ' . e($a['menge']) . ' · ' : '' ?><?= $a['frist'] ? 'Frist: ' . e(date('d.m.Y', strtotime($a['frist']))) : 'Keine Frist' ?></p>
      </div>
      <form method="post" class="flex items-center gap-2"><?= csrfFeld() ?><input type="hidden" name="aktion" value="status">
        <select class="select w-40" name="status" data-auto-absenden aria-label="Status"><?= optionen(['offen' => 'Offen', 'vergeben' => 'Vergeben', 'abgebrochen' => 'Abgebrochen'], $a['status']) ?></select>
      </form>
    </div>
  </div>
</section>

<?php if ($vergleich['rangliste'] !== []): ?>
<section class="karte mb-5">
  <div class="karte-inhalt">
    <h2 class="mb-2 text-base font-semibold text-tinte">Angebotsvergleich</h2>
    <p class="hinweis mb-4" role="note"><?= e($vergleich['empfehlung']) ?></p>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Rang</th><th>Lieferant</th><th class="text-right">Preis</th><th class="text-right">Lieferzeit</th><th class="text-right">Zahlungsziel</th><th class="text-right">Note</th><th class="text-right">Punkte</th></tr></thead>
      <tbody>
      <?php foreach ($vergleich['rangliste'] as $z): ?>
        <tr<?= $z['rang'] === 1 ? ' class="font-semibold text-tinte"' : '' ?>>
          <td><?= (int)$z['rang'] ?></td><td><?= e($z['firmenname']) ?></td>
          <td class="text-right tabular-nums"><?= e(Geld::format((int)$z['preis_cent'])) ?> €</td>
          <td class="text-right tabular-nums"><?= (int)$z['lieferzeit_tage'] ?> Tage</td>
          <td class="text-right tabular-nums"><?= (int)$z['zahlungsziel_tage'] ?> Tage</td>
          <td class="text-right tabular-nums"><?= $z['note'] !== null ? e(number_format($z['note'], 1, ',', '')) : '–' ?></td>
          <td class="text-right tabular-nums"><?= e(number_format($z['punkte'], 1, ',', '')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <p class="hilfe mt-2">Nutzwertanalyse: Preis 40 %, Lieferzeit 20 %, Zahlungsziel 15 %, Lieferantenbewertung 25 % (ohne Bewertung neutral 3,0). Die Empfehlung ersetzt keine Entscheidung des Einkäufers.</p>
  </div>
</section>
<?php endif; ?>

<section class="mb-5">
  <h2 class="mb-3 text-base font-semibold text-tinte">Lieferanten dieser Anfrage</h2>
  <?php if ($angebote === []): ?><div class="karte"><div class="p-5"><div class="leer">Noch kein Lieferant. Wähle unten die Lieferanten aus, die ein Angebot abgeben sollen.</div></div></div><?php endif; ?>
  <?php foreach ($angebote as $g): ?>
  <div class="karte mb-4">
    <div class="karte-inhalt">
      <div class="mb-3 flex flex-wrap items-center gap-3">
        <a class="font-medium text-tinte" href="<?= e(url('lieferanten/ansehen.php', ['id' => $g['kontakt_id']])) ?>"><?= e($g['firmenname']) ?></a>
        <span class="badge<?= $g['status'] === 'angebot' ? ' badge-akzent' : '' ?>"><?= e($stand[$g['status']]) ?></span>
        <form method="post" class="ml-auto" data-bestaetigen="Lieferant von der Anfrage entfernen?"><?= csrfFeld() ?><input type="hidden" name="aktion" value="entfernen"><input type="hidden" name="angebot" value="<?= (int)$g['id'] ?>"><button class="btn btn-rand">Entfernen</button></form>
      </div>
      <?php if ($g['status'] === 'entwurf' || $g['status'] === 'angefragt'): ?>
        <form method="post" class="grid gap-3">
          <?= csrfFeld() ?><input type="hidden" name="angebot" value="<?= (int)$g['id'] ?>">
          <div><label class="label" for="b-<?= (int)$g['id'] ?>">Betreff</label><input class="input" id="b-<?= (int)$g['id'] ?>" name="betreff" value="<?= e((string)$g['entwurf_betreff']) ?>" maxlength="200"></div>
          <div><label class="label" for="t-<?= (int)$g['id'] ?>">Mailtext</label><textarea class="input" id="t-<?= (int)$g['id'] ?>" name="text" rows="7" maxlength="10000"><?= e((string)$g['entwurf_text']) ?></textarea></div>
          <div class="flex flex-wrap gap-2">
            <button class="btn btn-rand" name="aktion" value="entwurf"><?= $kiDa ? 'Mit KI entwerfen' : 'Aus Vorlage entwerfen' ?></button>
            <button class="btn btn-rand" name="aktion" value="entwurf_speichern">Entwurf speichern</button>
            <?php if ($hatPostfach && $g['email'] !== ''): ?><button class="btn btn-primaer" name="aktion" value="senden" title="Im Design eurer Organisation aus der Suite senden">Vorschau und senden</button><?php endif; ?>
            <?php if ($g['status'] === 'entwurf'): ?><button class="btn btn-rand" name="aktion" value="angefragt" title="Nach dem Versand der Mail">Als angefragt markieren</button><?php endif; ?>
            <button class="btn btn-rand" name="aktion" value="abgesagt">Hat abgesagt</button>
          </div>
          <?php if ($g['email'] === ''): ?><p class="hilfe">Zum Senden fehlt beim Lieferanten die E-Mail-Adresse (unter „Kontakte“ ergänzen).</p>
          <?php elseif (!$hatPostfach): ?><p class="hilfe">Zum Senden braucht es ein Postfach: <a href="<?= e(url('einstellungen/index.php')) ?>">Postfach einrichten</a></p><?php endif; ?>
        </form>
      <?php endif; ?>
      <?php if ($g['status'] !== 'abgesagt'): ?>
        <?php if ($g['status'] === 'angebot' && appAn('bestellungen')): ?><form method="post" class="mt-4"><?= csrfFeld() ?><input type="hidden" name="aktion" value="bestellung"><input type="hidden" name="angebot" value="<?= (int)$g['id'] ?>"><button class="btn btn-primaer">Bestellung aus diesem Angebot anlegen</button></form><?php endif; ?>
        <form method="post" class="mt-4 grid gap-3 border-t border-linie pt-4 sm:grid-cols-5">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="angebot"><input type="hidden" name="angebot" value="<?= (int)$g['id'] ?>">
          <div><label class="label" for="p-<?= (int)$g['id'] ?>">Preis in €</label><input class="input" id="p-<?= (int)$g['id'] ?>" name="preis" inputmode="decimal" required value="<?= $g['preis_cent'] !== null ? e(Geld::format((int)$g['preis_cent'])) : '' ?>"></div>
          <div><label class="label" for="l-<?= (int)$g['id'] ?>">Lieferzeit (Tage)</label><input class="input" id="l-<?= (int)$g['id'] ?>" name="lieferzeit" inputmode="numeric" required value="<?= e((string)($g['lieferzeit_tage'] ?? '')) ?>"></div>
          <div><label class="label" for="z-<?= (int)$g['id'] ?>">Zahlungsziel (Tage)</label><input class="input" id="z-<?= (int)$g['id'] ?>" name="zahlungsziel" inputmode="numeric" required value="<?= e((string)($g['zahlungsziel_tage'] ?? '')) ?>"></div>
          <div class="sm:col-span-2"><label class="label" for="n-<?= (int)$g['id'] ?>">Notiz</label><input class="input" id="n-<?= (int)$g['id'] ?>" name="notiz" maxlength="2000" value="<?= e((string)$g['notiz']) ?>"></div>
          <div class="sm:col-span-5"><button class="btn btn-rand"><?= $g['status'] === 'angebot' ? 'Angebot aktualisieren' : 'Angebot erfassen' ?></button></div>
        </form>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
</section>

<?php if ($auswahl !== []): ?>
<form method="post" class="karte max-w-xl">
  <?= csrfFeld() ?><input type="hidden" name="aktion" value="lieferant">
  <div class="karte-inhalt flex flex-wrap items-end gap-3">
    <div class="min-w-56 flex-1"><label class="label" for="f-lief">Lieferant hinzufügen</label><select class="select" id="f-lief" name="lieferant" required><option value="">– wählen –</option><?= optionen($auswahl, '') ?></select></div>
    <button class="btn btn-primaer">Hinzufügen</button>
  </div>
</form>
<?php elseif ($angebote === []): ?>
<p class="hinweis max-w-xl">Es gibt noch keine Lieferanten. <a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lege zuerst Lieferanten an.</a></p>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
