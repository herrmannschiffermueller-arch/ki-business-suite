<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$aus = new Ausschreibungen(db(), $orgId);
$lieferanten = new Lieferanten(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$a = $aus->nachId($id);
if ($a === null) {
    http_response_code(404);
    exit('Ausschreibung nicht gefunden.');
}
$kiDa = EinkaufAgent::verfuegbar($ich['org']);

if (istPost()) {
    csrfPruefen();
    try {
        $aktion = (string)($_POST['aktion'] ?? '');
        $bid = (int)($_POST['bieter'] ?? 0);
        switch ($aktion) {
            case 'bieter':
                $aus->bieterHinzufuegen($id, (int)($_POST['lieferant'] ?? 0));
                flash('Bieter eingeladen.');
                break;
            case 'bieter_entfernen':
                $aus->bieterEntfernen($bid);
                flash('Bieter entfernt.');
                break;
            case 'unterlagen':
                $aus->unterlagenSpeichern($id, $kiDa ? (new EinkaufAgent(db(), $orgId))->ausschreibungsunterlagen($a) : Ausschreibungen::unterlagenVorlage($a));
                flash($kiDa ? 'Unterlagen von der KI erstellt – bitte prüfen und ergänzen.' : 'Unterlagen aus der Vorlage erstellt.');
                break;
            case 'unterlagen_speichern':
                $aus->unterlagenSpeichern($id, (string)($_POST['text'] ?? ''));
                flash('Unterlagen gespeichert.');
                break;
            case 'veroeffentlichen':
                $aus->veroeffentlichen($id);
                flash('Ausschreibung veröffentlicht. Gewichte und Unterlagen sind jetzt fest.');
                break;
            case 'angebot':
                $aus->angebotErfassen($bid, $_POST);
                flash('Angebot erfasst.');
                break;
            case 'absagen':
                $aus->absagen($bid);
                flash('Als abgesagt vermerkt.');
                break;
            case 'auswerten':
                $aus->auswerten($id);
                flash('Ausgewertet. Jetzt kann der Zuschlag erfolgen.');
                break;
            case 'vermerk':
                $_POST['begruendung'] = $kiDa ? (new EinkaufAgent(db(), $orgId))->vergabevermerk($a, $aus->auswertung($id)) : $aus->vermerkVorlage($id);
                flash($kiDa ? 'Vergabevermerk von der KI entworfen – bitte prüfen.' : 'Vergabevermerk aus der Auswertung entworfen.');
                $vermerk = $_POST['begruendung'];
                break;
            case 'zuschlag':
                $aus->vergeben($id, $bid, (string)($_POST['begruendung'] ?? ''));
                flash('Zuschlag erteilt.');
                break;
            case 'bestellung':
                $neu = $aus->bestellungAnlegen($id, (int)$ich['benutzer_id']);
                flash('Bestellung als Entwurf angelegt.');
                umleiten('bestellungen/ansehen.php', ['id' => $neu]);
                break;
            case 'abbrechen':
                $aus->abbrechen($id, (string)($_POST['grund'] ?? ''));
                flash('Ausschreibung abgebrochen.');
                break;
            case 'loeschen':
                $aus->loeschen($id);
                flash('Ausschreibung gelöscht.');
                umleiten('ausschreibungen/index.php');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    if (($aktion ?? '') !== 'vermerk') {
        umleiten('ausschreibungen/ansehen.php', ['id' => $id]);
    }
    $a = $aus->nachId($id);
}

$bieter = $aus->bieter($id);
$anhaenge = (new AusschreibungDateien(db(), $orgId))->liste($id);
$ausw = $aus->auswertung($id);
$dabei = array_map('intval', array_column($bieter, 'kontakt_id'));
$auswahl = [];
foreach ($lieferanten->liste() as $l) {
    if (!in_array($l['id'], $dabei, true)) {
        $auswahl[$l['id']] = $l['name'] . ($l['note'] !== null ? ' (Note ' . number_format($l['note'], 1, ',', '') . ')' : '');
    }
}
$status = $a['status'];
$vermerk ??= '';
$g = Ausschreibungen::gewichte($a);
$titel = (string)$a['titel'];
$app = 'ausschreibungen';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('ausschreibungen/index.php')) . '">Zur Liste</a>' . ($status === 'entwurf' ? '<a class="btn btn-primaer" href="' . e(url('ausschreibungen/bearbeiten.php', ['id' => $id])) . '">Bearbeiten</a>' : '');
require __DIR__ . '/../includes/kopf.php';
$knopf = fn(string $aktion, string $text, string $klasse = 'btn-rand', string $extra = '') => '<form method="post" class="inline">' . csrfFeld() . '<input type="hidden" name="aktion" value="' . e($aktion) . '"><button class="btn ' . $klasse . '" ' . $extra . '>' . e($text) . '</button></form>';
?>
<section class="karte mb-5">
  <div class="karte-inhalt">
    <div class="flex flex-wrap items-center gap-3">
      <span class="badge<?= in_array($status, ['veroeffentlicht', 'ausgewertet'], true) ? ' badge-akzent' : '' ?>"><?= e(Ausschreibungen::STATUS[$status]) ?></span>
      <span class="text-sm text-leise">Frist: <?= $a['frist'] ? e(date('d.m.Y', strtotime($a['frist']))) : '–' ?> · Gewichte: <?php foreach (array_keys(Ausschreibungen::KRITERIEN) as $i => $k): ?><?= e(Ausschreibungen::KRITERIEN[$k]) ?> <?= $g[$i] ?> %<?= $i < 3 ? ', ' : '' ?><?php endforeach; ?></span>
    </div>
    <?php if (trim((string)$a['beschreibung']) !== ''): ?><p class="mt-3 whitespace-pre-line text-sm text-tinte"><?= e((string)$a['beschreibung']) ?></p><?php endif; ?>
  </div>
</section>

<?php if ($anhaenge !== []): ?>
<section class="karte mb-5 max-w-3xl">
  <div class="karte-inhalt">
    <h2 class="mb-2 text-base font-semibold text-tinte">Dateien zum Bedarf</h2>
    <ul class="divide-y divide-linie text-sm">
      <?php foreach ($anhaenge as $d): ?><li class="py-2"><a class="break-all font-medium underline" href="<?= e(url('ausschreibungen/datei.php', ['id' => $d['id']])) ?>"><?= e($d['name']) ?></a> <span class="text-leise">(<?= e(Archiv::groesseText($d['groesse'])) ?>)</span></li><?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>

<?php if ($status === 'abgebrochen'): ?><p class="hinweis hinweis-fehler mb-5" role="note">Abgebrochen. <?= e((string)$a['begruendung']) ?></p><?php endif; ?>

<?php if ($status === 'entwurf' || trim((string)$a['unterlagen']) !== ''): ?>
<section class="karte mb-5">
  <form method="post" class="karte-inhalt grid gap-3">
    <?= csrfFeld() ?>
    <h2 class="text-base font-semibold text-tinte">Ausschreibungsunterlagen</h2>
    <textarea class="input" name="text" rows="<?= $status === 'entwurf' ? 12 : 8 ?>" maxlength="20000" aria-label="Ausschreibungsunterlagen"<?= $status === 'entwurf' ? '' : ' readonly' ?>><?= e((string)$a['unterlagen']) ?></textarea>
    <?php if ($status === 'entwurf'): ?><div class="flex flex-wrap gap-2"><button class="btn btn-rand" name="aktion" value="unterlagen"><?= $kiDa ? 'Mit KI erstellen' : 'Aus Vorlage erstellen' ?></button><button class="btn btn-rand" name="aktion" value="unterlagen_speichern">Speichern</button></div><?php endif; ?>
  </form>
</section>
<?php endif; ?>

<section class="mb-5">
  <h2 class="mb-3 text-base font-semibold text-tinte">Bieter</h2>
  <?php if ($bieter === []): ?><div class="karte"><div class="p-5"><div class="leer">Noch keine Bieter. Lade mindestens zwei Lieferanten ein.</div></div></div><?php endif; ?>
  <?php foreach ($bieter as $b): ?>
  <div class="karte mb-3">
    <div class="karte-inhalt">
      <div class="flex flex-wrap items-center gap-3">
        <a class="font-medium text-tinte" href="<?= e(url('lieferanten/ansehen.php', ['id' => $b['kontakt_id']])) ?>"><?= e($b['firmenname']) ?></a>
        <span class="badge<?= $b['status'] === 'angebot' ? ' badge-akzent' : '' ?>"><?= ['eingeladen' => 'Eingeladen', 'angebot' => 'Angebot erhalten', 'abgesagt' => 'Abgesagt'][$b['status']] ?></span>
        <?php if ($b['lieferantennote'] !== null): ?><span class="text-sm text-leise">Lieferantennote <?= e(number_format($b['lieferantennote'], 1, ',', '')) ?></span><?php endif; ?>
        <?php if ($status === 'entwurf'): ?><form method="post" class="ml-auto"><?= csrfFeld() ?><input type="hidden" name="aktion" value="bieter_entfernen"><input type="hidden" name="bieter" value="<?= (int)$b['id'] ?>"><button class="btn btn-rand">Entfernen</button></form><?php endif; ?>
      </div>
      <?php if ($status === 'veroeffentlicht' && $b['status'] !== 'abgesagt'): ?>
        <form method="post" class="mt-3 grid gap-3 sm:grid-cols-6">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="angebot"><input type="hidden" name="bieter" value="<?= (int)$b['id'] ?>">
          <div><label class="label" for="p-<?= (int)$b['id'] ?>">Preis in €</label><input class="input" id="p-<?= (int)$b['id'] ?>" name="preis" inputmode="decimal" required value="<?= $b['preis_cent'] !== null ? e(Geld::format((int)$b['preis_cent'])) : '' ?>"></div>
          <div><label class="label" for="l-<?= (int)$b['id'] ?>">Lieferzeit (Tage)</label><input class="input" id="l-<?= (int)$b['id'] ?>" name="lieferzeit" inputmode="numeric" required value="<?= e((string)($b['lieferzeit_tage'] ?? '')) ?>"></div>
          <div><label class="label" for="q-<?= (int)$b['id'] ?>">Qualität (1–5)</label><input class="input" id="q-<?= (int)$b['id'] ?>" name="qualitaet" inputmode="numeric" placeholder="leer = Lieferantennote" value="<?= e((string)($b['note_qualitaet'] ?? '')) ?>"></div>
          <div><label class="label" for="n-<?= (int)$b['id'] ?>">Nachhaltigkeit (1–5)</label><input class="input" id="n-<?= (int)$b['id'] ?>" name="nachhaltigkeit" inputmode="numeric" placeholder="leer = neutral" value="<?= e((string)($b['note_nachhaltigkeit'] ?? '')) ?>"></div>
          <div class="sm:col-span-2"><label class="label" for="no-<?= (int)$b['id'] ?>">Notiz</label><input class="input" id="no-<?= (int)$b['id'] ?>" name="notiz" maxlength="2000" value="<?= e((string)$b['notiz']) ?>"></div>
          <div class="flex gap-2 sm:col-span-6"><button class="btn btn-rand"><?= $b['status'] === 'angebot' ? 'Angebot aktualisieren' : 'Angebot erfassen' ?></button><button class="btn btn-rand" name="aktion" value="absagen" formnovalidate>Hat abgesagt</button></div>
        </form>
      <?php elseif ($b['status'] === 'angebot'): ?>
        <p class="mt-2 text-sm text-tinte"><?= e(Geld::format((int)$b['preis_cent'])) ?> €, <?= (int)$b['lieferzeit_tage'] ?> Tage Lieferzeit</p>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
  <?php if ($status === 'entwurf' && $auswahl !== []): ?>
    <form method="post" class="karte max-w-xl"><?= csrfFeld() ?><input type="hidden" name="aktion" value="bieter">
      <div class="karte-inhalt flex flex-wrap items-end gap-3"><div class="min-w-56 flex-1"><label class="label" for="f-lief">Bieter einladen</label><select class="select" id="f-lief" name="lieferant" required><option value="">– wählen –</option><?= optionen($auswahl, '') ?></select></div><button class="btn btn-primaer">Einladen</button></div>
    </form>
  <?php elseif ($status === 'entwurf' && $bieter === []): ?>
    <p class="hinweis max-w-xl">Es gibt noch keine Lieferanten. <a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lege zuerst Lieferanten an.</a></p>
  <?php endif; ?>
</section>

<?php if ($ausw['rangliste'] !== []): ?>
<section class="karte mb-5">
  <div class="karte-inhalt">
    <h2 class="mb-2 text-base font-semibold text-tinte">Bewertungsmatrix</h2>
    <p class="hinweis mb-4" role="note"><?= e($ausw['empfehlung']) ?></p>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Rang</th><th>Bieter</th><th class="text-right">Preis</th><th class="text-right">Lieferzeit</th><th class="text-right">Preis-Pkt. (<?= $g[0] ?> %)</th><th class="text-right">Qual.-Pkt. (<?= $g[1] ?> %)</th><th class="text-right">Lief.-Pkt. (<?= $g[2] ?> %)</th><th class="text-right">Nachh.-Pkt. (<?= $g[3] ?> %)</th><th class="text-right">Gesamt</th></tr></thead>
      <tbody>
      <?php foreach ($ausw['rangliste'] as $z): ?>
        <tr<?= $z['rang'] === 1 ? ' class="font-semibold text-tinte"' : '' ?>>
          <td><?= (int)$z['rang'] ?></td><td><?= e($z['firmenname']) ?></td>
          <td class="text-right tabular-nums"><?= e(Geld::format((int)$z['preis_cent'])) ?> €</td><td class="text-right tabular-nums"><?= (int)$z['lieferzeit_tage'] ?> Tage</td>
          <td class="text-right tabular-nums"><?= e(number_format($z['teile']['preis'], 0)) ?></td>
          <td class="text-right tabular-nums" title="Note <?= e(number_format($z['q_note'], 1, ',', '')) ?> (<?= e($z['q_quelle']) ?>)"><?= e(number_format($z['teile']['qualitaet'], 0)) ?></td>
          <td class="text-right tabular-nums"><?= e(number_format($z['teile']['lieferung'], 0)) ?></td>
          <td class="text-right tabular-nums" title="Note <?= e(number_format($z['n_note'], 1, ',', '')) ?> (<?= e($z['n_quelle']) ?>)"><?= e(number_format($z['teile']['nachhaltigkeit'], 0)) ?></td>
          <td class="text-right tabular-nums"><?= e(number_format($z['punkte'], 1, ',', '')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <p class="hilfe mt-2">Preis und Lieferzeit: bester Wert geteilt durch Wert des Bieters (100 = bester). Qualität und Nachhaltigkeit: Note 1 bis 5 auf 0 bis 100. Fehlt die Qualitätsnote, gilt die Lieferantenbewertung, sonst neutral (3,0). Bewegt den Mauszeiger über eine Zahl für die Note.</p>
    <?php if ($status === 'veroeffentlicht'): ?><div class="mt-3"><?= $knopf('auswerten', 'Auswertung abschließen', 'btn-primaer') ?></div><?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($status === 'ausgewertet'): ?>
<section class="karte mb-5 max-w-3xl">
  <form method="post" class="karte-inhalt grid gap-3">
    <?= csrfFeld() ?>
    <h2 class="text-base font-semibold text-tinte">Zuschlag</h2>
    <div><label class="label" for="z-bieter">Zuschlag an</label><select class="select" id="z-bieter" name="bieter" required><?php foreach ($ausw['rangliste'] as $z): ?><option value="<?= (int)$z['id'] ?>"><?= (int)$z['rang'] ?>. <?= e($z['firmenname']) ?> (<?= e(number_format($z['punkte'], 1, ',', '')) ?> Punkte)</option><?php endforeach; ?></select></div>
    <div><label class="label" for="z-bgr">Vergabevermerk (bei Abweichung von der Rangliste Pflicht)</label><textarea class="input" id="z-bgr" name="begruendung" rows="7" maxlength="5000"><?= e($vermerk) ?></textarea></div>
    <div class="flex flex-wrap gap-2"><button class="btn btn-rand" name="aktion" value="vermerk" formnovalidate><?= $kiDa ? 'Vermerk mit KI entwerfen' : 'Vermerk aus Auswertung entwerfen' ?></button><button class="btn btn-primaer" name="aktion" value="zuschlag">Zuschlag erteilen</button></div>
  </form>
</section>
<?php endif; ?>

<?php if ($status === 'vergeben'): ?>
<section class="karte mb-5 max-w-3xl">
  <div class="karte-inhalt">
    <h2 class="mb-2 text-base font-semibold text-tinte">Vergeben</h2>
    <?php foreach ($bieter as $b): if ((int)$b['id'] === (int)$a['zuschlag_bieter_id']): ?><p class="text-sm text-tinte">Zuschlag an <strong><?= e($b['firmenname']) ?></strong> (<?= e(Geld::format((int)$b['preis_cent'])) ?> €, <?= (int)$b['lieferzeit_tage'] ?> Tage).</p><?php endif; endforeach; ?>
    <?php if (trim((string)$a['begruendung']) !== ''): ?><div class="mt-3 whitespace-pre-line rounded-md border border-linie p-3 text-sm text-tinte"><?= e((string)$a['begruendung']) ?></div><?php endif; ?>
    <?php if (appAn('bestellungen')): ?><div class="mt-3"><?= $knopf('bestellung', 'Bestellung aus dem Zuschlag anlegen', 'btn-primaer') ?></div><?php endif; ?>
  </div>
</section>
<?php endif; ?>

<div class="flex flex-wrap items-start gap-3">
  <?php if ($status === 'entwurf'): ?>
    <?= $knopf('veroeffentlichen', 'Veröffentlichen', 'btn-primaer', 'data-bestaetigen="Ausschreibung veröffentlichen? Gewichte, Unterlagen und Bieter sind danach fest."') ?>
  <?php endif; ?>
  <?php if (in_array($status, ['veroeffentlicht', 'ausgewertet'], true)): ?>
    <form method="post" class="flex flex-wrap items-center gap-2" data-bestaetigen="Ausschreibung abbrechen?"><?= csrfFeld() ?><input type="hidden" name="aktion" value="abbrechen"><input class="input w-72" name="grund" maxlength="5000" placeholder="Grund des Abbruchs" aria-label="Grund des Abbruchs"><button class="btn btn-rand">Abbrechen</button></form>
  <?php endif; ?>
  <?php if (in_array($status, ['entwurf', 'abgebrochen'], true)): ?><?= $knopf('loeschen', 'Löschen', 'btn-rand', 'data-bestaetigen="Ausschreibung endgültig löschen?"') ?><?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
