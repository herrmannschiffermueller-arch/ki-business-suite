<?php
declare(strict_types=1);
// Eine Reise: Eckdaten, Posten, Abrechnung, Einreichen; für Administratoren Vorschuss und Aufheben der Freigabe.
require __DIR__ . '/_reisekosten.php';
$id = (int)($_GET['id'] ?? 0);
$r = $id > 0 ? rkReise($reisen, $id) : null;
$fehler = '';
$w = $r ?? ['anlass' => '', 'ziel' => '', 'beginn' => '', 'ende' => '', 'land' => 'DE', 'personenart' => 'arbeitnehmer', 'person_name' => $ich['benutzer']['name'],
    'iban' => '', 'projekt_id' => '', 'kontakt_id' => '', 'ohne_auszahlung' => 0, 'ohne_uebernachtung' => 0, 'fruehstueck' => 0, 'mittag' => 0, 'abend' => 0,
    'vma_8h_ausland' => null, 'vma_24h_ausland' => null];
foreach (['vma_8h_ausland', 'vma_24h_ausland'] as $feld) {
    $w[$feld] = $w[$feld] !== null ? Geld::format((int)$w[$feld]) : '';
}

if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    try {
        if ($aktion === 'speichern') {
            $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : '', $_POST));
            $w['ohne_auszahlung'] = !empty($_POST['ohne_auszahlung']) ? 1 : 0;
            $w['ohne_uebernachtung'] = !empty($_POST['ohne_uebernachtung']) ? 1 : 0;
            $id = $reisen->speichern($r !== null ? $id : null, $_POST);
            flash('Reise gespeichert.');
        } elseif ($r === null) {
            umleiten('reisekosten/reise.php');
        } elseif ($aktion === 'einreichen') {
            $mailfehler = $ablauf->einreichen($id)['mailfehler'];
            flash('Eingereicht. Ein Administrator prüft die Abrechnung.' . ($mailfehler ? ' Die E-Mail an die Administratoren ließ sich nicht senden.' : ''));
        } elseif ($aktion === 'loeschen') {
            $reisen->loeschen($id);
            flash('Entwurf gelöscht.');
            umleiten('reisekosten/index.php');
        } elseif ($aktion === 'pauschale') {
            $reisen->postenSpeichern($id, null, ['art' => 'verpflegung']);
            flash('Verpflegungspauschale hinzugefügt.');
        } elseif ($aktion === 'fahrt') {
            $reisen->fahrtUebernehmen($id, (int)($_POST['fahrt'] ?? 0));
            flash('Fahrt als Kilometergeld übernommen.');
        } elseif ($aktion === 'vorschuss') {
            $reisen->vorschussSpeichern($id, (string)($_POST['betrag'] ?? ''), (string)($_POST['datum'] ?? ''), (int)($_POST['konto'] ?? 0));
            flash('Vorschuss gespeichert.');
        } elseif ($aktion === 'aufheben') {
            $ablauf->aufheben($id, (string)($_POST['grund'] ?? ''));
            flash('Freigabe aufgehoben. Die Reise ist wieder bearbeitbar.');
        }
        umleiten('reisekosten/reise.php', ['id' => $id]);
    } catch (EingabeFehler $ex) {
        if ($aktion !== 'speichern') {
            flash($ex->getMessage(), 'fehler');
            umleiten('reisekosten/reise.php', ['id' => $id]);
        }
        $fehler = $ex->getMessage();
    }
}

$offen = $r === null || $reisen->bearbeitbar($r);
$posten = $r !== null ? $reisen->posten($id) : [];
$fahrten = $r !== null && $offen && appAn('fahrtenbuch') ? $reisen->fahrtenZurAuswahl($id) : [];
$hinweise = $r !== null ? array_filter([$reisen->dreimonatsHinweis($r), $reisen->mitternachtHinweis($r),
    array_filter($posten, 'rkBelegFehlt') !== [] ? 'Bei mindestens einem Posten fehlt der Beleg.' : null]) : [];
$konten = $istAdmin && $r !== null ? rkKonten($ich) : [];
$zeit = fn($v) => $v ? date('Y-m-d\TH:i', strtotime((string)$v)) : '';

$titel = $r === null ? 'Neue Reise' : $r['anlass'] . ', ' . $r['ziel'];
$unter = 'reisen';
$zusatzSkripte = ['js/spracheingabe.js']; // Mikrofon-Knöpfe an den Feldern mit data-sprache
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('reisekosten/index.php')) . '">Zur Liste</a>'
    . ($r !== null ? '<a class="btn btn-rand" href="' . e(url('reisekosten/pdf.php', ['id' => $id])) . '">PDF</a>' : '');
require __DIR__ . '/../includes/kopf.php';
$feld = fn(string $name, string $label, string $typ = 'text', string $extra = '', ?string $wert = null) => '<label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e($wert ?? (string)($w[$name] ?? '')) . '" ' . $extra . '>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($r !== null): ?>
  <p class="mb-4 flex flex-wrap items-center gap-2 text-sm text-leise"><?= rkStatus((string)$r['status']) ?><span><?= e($r['person_name']) ?><?= $r['nummer'] !== null ? ', ' . e($r['nummer']) : '' ?>, <?= e(rkZeitraum($r)) ?></span></p>
<?php endif; ?>
<?php if ($r !== null && $r['status'] === 'zurueck' && $r['grund'] !== ''): ?><div class="hinweis hinweis-warn mb-5" role="status">Zurückgegeben: <?= e($r['grund']) ?></div><?php endif; ?>
<?php foreach ($hinweise as $h): ?><div class="hinweis hinweis-warn mb-5" role="status"><?= e($h) ?></div><?php endforeach; ?>

<div class="grid items-start gap-5 <?= $r !== null ? 'lg:grid-cols-[minmax(0,1fr)_20rem]' : 'max-w-3xl' ?>">
  <div class="min-w-0 space-y-5">
    <?php if ($r !== null && !$offen): ?><?= rkEckdaten($r) ?><?php endif; ?>
    <?php if ($r !== null): ?>
    <section class="karte">
      <div class="karte-inhalt">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h2 class="karte-titel">Posten und Belege</h2>
          <?php if ($offen): ?>
          <div class="flex flex-wrap gap-2">
            <?php if (!in_array('verpflegung', array_column($posten, 'art'), true)): ?>
              <form method="post"><?= csrfFeld() ?><button class="btn btn-rand btn-klein" name="aktion" value="pauschale">Verpflegungspauschale</button></form>
            <?php endif; ?>
            <a class="btn btn-primaer btn-klein" href="<?= e(url('reisekosten/posten.php', ['reise' => $id])) ?>">Posten hinzufügen</a>
          </div>
          <?php endif; ?>
        </div>
        <?php if ($posten === []): ?>
          <div class="leer mt-3">Noch keine Posten. Füge Fahrkarten, Hotel oder Kilometer hinzu, die Belege gleich dazu.</div>
        <?php else: ?>
          <ul class="mt-2 divide-y divide-linie">
            <?php foreach ($posten as $p) {
                echo rkPosten($r, $p, $offen && $p['art'] !== 'verpflegung'
                    ? '<a class="text-sm underline" href="' . e(url('reisekosten/posten.php', ['reise' => $id, 'id' => $p['id']])) . '">' . ($p['fahrt_id'] !== null ? 'Belege' : 'Bearbeiten') . '</a>'
                    : ($offen ? '<a class="text-sm underline" href="' . e(url('reisekosten/posten.php', ['reise' => $id, 'id' => $p['id']])) . '">Entfernen</a>' : ''));
            } ?>
          </ul>
        <?php endif; ?>
      </div>
      <?php if ($fahrten !== []): ?>
      <form method="post" class="border-t border-linie px-5 py-4">
        <?= csrfFeld() ?>
        <label class="label" for="f-fahrt">Fahrt aus dem Fahrtenbuch übernehmen</label>
        <div class="flex flex-wrap gap-2">
          <select class="select min-w-0 flex-1 basis-60" id="f-fahrt" name="fahrt">
            <?php foreach ($fahrten as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e(date('d.m.Y', strtotime($t['datum'])) . ', ' . $t['ziel'] . ', ' . $t['km'] . ' km' . ($t['warnung'] ? ' (früher berechnet, nicht gebucht)' : '')) ?></option><?php endforeach; ?>
          </select>
          <button class="btn btn-rand" name="aktion" value="fahrt">Übernehmen</button>
        </div>
        <?php if (in_array(true, array_column($fahrten, 'warnung'), true)): ?><p class="hilfe">„Früher berechnet“: Das Fahrtenbuch hatte dafür schon Kilometergeld ausgewiesen, aber nicht gebucht. Bitte prüfen, ob es von Hand bezahlt wurde.</p><?php endif; ?>
      </form>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($offen): ?>
    <form method="post" class="karte">
      <?= csrfFeld() ?>
      <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
        <h2 class="karte-titel sm:col-span-6">Eckdaten der Reise</h2>
        <?php if ($istAdmin): $mitarbeiter = appAn('personal') ? (new Personal(db(), $orgId))->mitarbeiterListe() : []; ?>
          <div class="sm:col-span-3"><?= $feld('person_name', 'Abgerechnet wird für', 'text', 'maxlength="200" required') ?></div>
          <?php if ($mitarbeiter !== []): ?>
          <div class="sm:col-span-3"><label class="label" for="f-mitarbeiter">Oder aus „Personal“ wählen</label><select class="select" id="f-mitarbeiter" name="mitarbeiter_id"><?= optionen([0 => 'Name links verwenden'] + array_column(array_map(fn($m) => ['id' => $m['id'], 'n' => trim($m['vorname'] . ' ' . $m['nachname'])], $mitarbeiter), 'n', 'id'), 0) ?></select></div>
          <?php endif; ?>
        <?php endif; ?>
        <div class="sm:col-span-3"><label class="label" for="f-personenart">Personenart</label><select class="select" id="f-personenart" name="personenart"><?= optionen(Reisen::PERSONENARTEN, (string)$w['personenart']) ?></select></div>
        <div class="sm:col-span-3"><?= $feld('iban', 'IBAN für die Erstattung', 'text', 'maxlength="40" autocomplete="off"') ?></div>
        <div class="sm:col-span-3"><?= $feld('anlass', 'Anlass', 'text', 'maxlength="200" required data-sprache="text"') ?></div>
        <div class="sm:col-span-3"><?= $feld('ziel', 'Ziel', 'text', 'maxlength="200" required data-sprache="text"') ?></div>
        <div class="sm:col-span-3"><?= $feld('beginn', 'Beginn', 'datetime-local', 'required', $zeit($w['beginn'])) ?></div>
        <div class="sm:col-span-3"><?= $feld('ende', 'Ende', 'datetime-local', 'required', $zeit($w['ende'])) ?></div>
        <div class="sm:col-span-2"><?= $feld('land', 'Land (Kürzel)', 'text', 'maxlength="2"') ?></div>
        <div class="sm:col-span-2"><?= $feld('vma_8h_ausland', 'Ausland: Satz ab 8 Std. in €', 'text', 'inputmode="decimal"') ?></div>
        <div class="sm:col-span-2"><?= $feld('vma_24h_ausland', 'Ausland: Satz 24 Std. in €', 'text', 'inputmode="decimal"') ?></div>
        <fieldset class="sm:col-span-6">
          <legend class="label">Gestellte Mahlzeiten (kürzen die Pauschale)</legend>
          <div class="grid grid-cols-3 gap-3">
            <div><?= $feld('fruehstueck', 'Frühstücke', 'number', 'min="0" max="60"') ?></div>
            <div><?= $feld('mittag', 'Mittagessen', 'number', 'min="0" max="60"') ?></div>
            <div><?= $feld('abend', 'Abendessen', 'number', 'min="0" max="60"') ?></div>
          </div>
        </fieldset>
        <label class="flex items-start gap-2 text-sm sm:col-span-6"><input type="checkbox" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]" name="ohne_uebernachtung" value="1"<?= (int)$w['ohne_uebernachtung'] === 1 ? ' checked' : '' ?>> Über Mitternacht, aber ohne Übernachtung (zählt als ein Tag)</label>
        <label class="flex items-start gap-2 text-sm sm:col-span-6"><input type="checkbox" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]" name="ohne_auszahlung" value="1"<?= (int)$w['ohne_auszahlung'] === 1 ? ' checked' : '' ?>> Inhaber ohne Überweisung: nur erfassen und buchen (Personenart „Unternehmer/Inhaber“)</label>
        <?php if (appAn('projekte')): ?>
          <div class="sm:col-span-3"><label class="label" for="f-projekt">Projekt (freiwillig)</label><select class="select" id="f-projekt" name="projekt_id"><?= optionen([0 => 'Keines'] + array_column((new Projekte(db(), $orgId))->liste(), 'name', 'id'), (int)$w['projekt_id']) ?></select></div>
        <?php else: ?><input type="hidden" name="projekt_id" value="<?= (int)$w['projekt_id'] ?>"><?php endif; ?>
        <?php if (appAn('kontakte')): ?>
          <div class="sm:col-span-3"><label class="label" for="f-kontakt">Kunde oder Kontakt (freiwillig)</label><select class="select" id="f-kontakt" name="kontakt_id"><option value="0">Keiner</option><?php foreach ((new Kontakte(db(), $orgId))->liste() as $k): ?><option value="<?= (int)$k['id'] ?>"<?= (int)$k['id'] === (int)$w['kontakt_id'] ? ' selected' : '' ?>><?= e(Kontakte::name($k)) ?></option><?php endforeach; ?></select></div>
        <?php else: ?><input type="hidden" name="kontakt_id" value="<?= (int)$w['kontakt_id'] ?>"><?php endif; ?>
      </div>
      <div class="flex justify-end border-t border-linie px-5 py-4"><button class="btn <?= $r === null ? 'btn-primaer' : 'btn-rand' ?>" name="aktion" value="speichern"><?= $r === null ? 'Reise anlegen' : 'Eckdaten speichern' ?></button></div>
    </form>
    <?php endif; ?>
  </div>

  <?php if ($r !== null): ?>
  <aside class="space-y-5">
    <?= rkAbrechnung($r, $posten) ?>
    <?php if ($offen): ?>
      <form method="post" class="space-y-2">
        <?= csrfFeld() ?>
        <button class="btn btn-primaer w-full" name="aktion" value="einreichen"<?= $posten === [] ? ' disabled' : '' ?>>Einreichen</button>
        <p class="hilfe">Danach ist die Abrechnung gesperrt, bis ein Administrator sie freigibt oder zurückgibt.</p>
        <?php if ($r['status'] === 'entwurf'): ?><button class="btn btn-gefahr w-full" name="aktion" value="loeschen" data-bestaetigen="Entwurf mit allen Belegen löschen?">Entwurf löschen</button><?php endif; ?>
      </form>
    <?php elseif ($r['status'] === 'eingereicht'): ?>
      <?php if ($istAdmin): ?><a class="btn btn-primaer w-full" href="<?= e(url('reisekosten/freigabe.php', ['id' => $id])) ?>">Prüfen und freigeben</a>
      <?php else: ?><p class="hilfe">Die Abrechnung wartet auf die Freigabe durch einen Administrator.</p><?php endif; ?>
    <?php else: ?>
      <p class="hilfe">Freigegeben am <?= e(date('d.m.Y', strtotime((string)$r['freigegeben_am']))) ?> von <?= e($r['freigegeben_name']) ?><?= (int)$r['selbst_freigegeben'] === 1 ? ' (selbst freigegeben)' : '' ?><?= $r['erstattet_am'] !== null ? '. Erstattet am ' . e(date('d.m.Y', strtotime((string)$r['erstattet_am']))) : '' ?>.</p>
    <?php endif; ?>

    <?php if ($istAdmin && !in_array($r['status'], ['freigegeben', 'erledigt'], true)): ?>
    <form method="post" class="karte">
      <?= csrfFeld() ?>
      <div class="karte-inhalt space-y-3">
        <h2 class="karte-titel">Vorschuss</h2>
        <div><label class="label" for="v-betrag">Betrag in € (0 entfernt ihn)</label><input class="input" id="v-betrag" name="betrag" inputmode="decimal" value="<?= e(Geld::format((int)$r['vorschuss_cent'])) ?>"></div>
        <div><label class="label" for="v-datum">Gezahlt am</label><input class="input" type="date" id="v-datum" name="datum" value="<?= e((string)($r['vorschuss_datum'] ?? date('Y-m-d'))) ?>"></div>
        <?php if ($konten !== []): ?><div><label class="label" for="v-konto">Von Konto</label><select class="select" id="v-konto" name="konto"><?= optionen($konten, (int)$r['vorschuss_konto_id']) ?></select></div><?php endif; ?>
        <button class="btn btn-rand w-full" name="aktion" value="vorschuss">Vorschuss speichern</button>
        <p class="hilfe">Die Überweisung machst du in deiner Bank. Die Suite vermerkt und bucht sie nur.</p>
      </div>
    </form>
    <?php endif; ?>

    <?php if ($istAdmin && in_array($r['status'], ['freigegeben', 'erledigt'], true)): ?>
    <form method="post" class="karte">
      <?= csrfFeld() ?>
      <div class="karte-inhalt space-y-3">
        <h2 class="karte-titel">Freigabe aufheben</h2>
        <div><label class="label" for="a-grund">Grund (geht an die Person)</label><textarea class="input h-auto py-2" id="a-grund" name="grund" rows="2" required></textarea></div>
        <button class="btn btn-gefahr w-full" name="aktion" value="aufheben" data-bestaetigen="Freigabe aufheben? Die Buchungen werden storniert.">Aufheben</button>
      </div>
    </form>
    <?php endif; ?>
  </aside>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
