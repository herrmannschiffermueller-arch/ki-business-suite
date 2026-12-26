<?php
declare(strict_types=1);
// Editor für einen Geschäftsbrief. Jeder Knopf speichert zuerst den Formularstand.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'kommunikation';
$briefe = new Briefe(db(), $ich['org_id'], $ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin');

$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$brief = $id > 0 ? $briefe->finden($id) : null;
if ($id > 0 && $brief === null) {
    http_response_code(404);
    exit('Der Brief wurde nicht gefunden.');
}
$vorlage = (new BriefVorlage(db(), $ich['org_id']))->laden();
$w = $brief ?? ['kontakt_id' => null, 'datum' => date('Y-m-d'), 'empfaenger' => '', 'betreff' => '', 'anrede' => 'Sehr geehrte Damen und Herren,', 'text' => '',
    'gruss' => '', 'ihr_zeichen' => '', 'unser_zeichen' => '', 'ansprechperson' => (string)$ich['benutzer']['name'], 'telefon' => '', 'unterschrift' => true];
$fehler = '';

$online = new BriefOnline(db(), $ich['org_id'], $ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin');

// Aufträge beim Briefdienst: eigene Formulare ohne die Brieffelder, deshalb vor dem Speichern
if (istPost() && isset($_POST['online']) && $id > 0) {
    csrfPruefen();
    try {
        $auftrag = (int)($_POST['auftrag'] ?? 0);
        switch ((string)$_POST['online']) {
            case 'senden':
                $gesendet = $online->senden($auftrag);
                flash($gesendet['test'] ? 'Testauftrag angenommen. Es wird nichts gedruckt.' : 'Der Brief ist beim Briefdienst beauftragt.');
                break;
            case 'aktualisieren':
                $online->aktualisieren($auftrag);
                flash('Status aktualisiert.');
                break;
            case 'stornieren':
                flash($online->stornieren($auftrag) ? 'Der Auftrag ist storniert.'
                    : 'Der Storno ist angefragt. Prüfe später mit „Status aktualisieren“, ob der Dienst ihn bestätigt hat.');
                break;
            case 'nicht_angekommen':
                $online->nichtAngekommen($auftrag);
                flash('Der Auftrag ist abgeschlossen. Du kannst den Brief erneut beauftragen.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('kommunikation/brief.php', ['id' => $id]);
}

if (istPost()) {
    csrfPruefen();
    $gespeichert = false;
    try {
        $merker = $_SESSION['brief_neu'] ?? [];
        $id = $briefe->speichernEinmal($id > 0 ? $id : null, $_POST, $merker);
        $_SESSION['brief_neu'] = $merker;
        $gespeichert = true;
        $aktion = (string)($_POST['aktion'] ?? 'speichern');
        if ($aktion === 'versendet') {
            $briefe->versendetMarkieren($id, (string)($_POST['versendet_am'] ?? ''), $ich['org']);
            flash('Der Brief ist als versendet vermerkt, die versendete Fassung ist gespeichert.');
        } elseif ($aktion === 'vorbereiten') {
            [$dienst, $art] = explode(':', (string)($_POST['briefdienst_art'] ?? '') . ':', 3);
            $online->vorbereiten($id, $ich['org'], $dienst, ['versand' => $art, 'farbe' => $_POST['farbe'] ?? null, 'duplex' => $_POST['duplex'] ?? null]);
            flash('Preis abgefragt. Prüfe unten die Angaben und beauftrage dann den Versand.');
        } elseif ($aktion === 'archiv') {
            $briefe->archivieren($id, $ich['org']);
            flash('Der Brief liegt jetzt im Archiv.');
        } else {
            flash('Gespeichert.');
        }
    } catch (EingabeFehler $ex) {
        if (!$gespeichert) {
            // Nicht gespeichert: die Eingaben stehen bleiben lassen
            $fehler = $ex->getMessage();
            foreach ([...Briefe::felder(), 'datum', 'kontakt_id'] as $feld) {
                $w[$feld] = is_string($_POST[$feld] ?? null) ? $_POST[$feld] : ($feld === 'unterschrift' ? false : '');
            }
        } else {
            flash($ex->getMessage(), 'fehler');
        }
    }
    if ($gespeichert) {
        umleiten('kommunikation/brief.php', ['id' => $id]);
    }
}

$fremd = $brief !== null && $brief['benutzer_id'] !== $ich['benutzer_id'];
$versendet = $brief !== null && $brief['status'] === 'versendet';
$kiAn = Kommunikation::kiVerfuegbar($ich['org']);
$kontakte = [];
if (appAn('kontakte')) {
    foreach ((new Kontakte(db(), $ich['org_id']))->liste('', '', '', 1000) as $k) {
        $kontakte[(int)$k['id']] = Kontakte::name($k);
    }
    natcasesort($kontakte);
}
$mitArchiv = appAn('archiv');
$darfOnline = BriefOnline::darf(db(), $ich['org_id'], $ich['benutzer_id']);
$dienste = $darfOnline ? Briefdienste::eingerichtet(db(), $ich['org_id']) : [];
$auftraege = [];
$bereit = null;
if ($id > 0 && $brief !== null) {
    if (!istPost()) {
        $online->offeneAktualisieren($id);
        $brief = $briefe->finden($id);
        $versendet = $brief['status'] === 'versendet';
    }
    $auftraege = $online->auftraege($id);
    $erster = $auftraege[0] ?? null;
    if ($darfOnline && $erster !== null && $erster['status'] === 'vorbereitet' && (int)$erster['benutzer_id'] === $ich['benutzer_id']
        && BriefOnline::frisch($erster, $brief)) {
        $bereit = $erster;
    }
}
$hatBild = !$fremd && Unterschrift::inhalt(db(), $ich['org_id'], $ich['benutzer_id']) !== null;

$titel = $brief === null ? 'Neuer Geschäftsbrief' : 'Geschäftsbrief';
// Mikrofon-Knöpfe an den Feldern mit data-sprache (Erkennung nur auf dem Gerät, assets/js/spracheingabe.js)
$zusatzSkripte = ['js/formateditor.js', 'js/brief.js', 'js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
$zeile = static fn(string $feld, string $name, int $max, string $extra = ''): string => '<div><label class="label" for="b-' . $feld . '">' . $name
    . '</label><input class="input" id="b-' . $feld . '" name="' . $feld . '" maxlength="' . $max . '" value="' . e((string)$w[$feld]) . '"' . $extra . '></div>';
?>
<p class="mb-4 text-sm"><a class="text-akzent-lesbar underline" href="<?= e(url('kommunikation/briefe.php')) ?>">← Alle Briefe</a></p>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($versendet): ?>
  <div class="hinweis hinweis-info mb-5 max-w-3xl">Dieser Brief wurde versendet. Änderungen hier lassen die <a class="font-medium text-akzent-lesbar underline" href="<?= e(url('kommunikation/brief-pdf.php', ['id' => $id, 'versendet' => 1])) ?>">versendete Fassung</a> unberührt.</div>
<?php endif; ?>
<form id="brief" class="max-w-3xl space-y-5" method="post" action="<?= e(url('kommunikation/brief.php')) ?>"
      data-api="<?= e(url('kommunikation/brief-api.php')) ?>" data-pdf="<?= e(url('kommunikation/brief-pdf.php')) ?>">
  <?= csrfFeld() ?>
  <input type="hidden" name="id" value="<?= $id ?: '' ?>">
  <?php if ($id === 0): ?><input type="hidden" name="entwurf_token" value="<?= e(is_string($_POST['entwurf_token'] ?? null) ? $_POST['entwurf_token'] : bin2hex(random_bytes(8))) ?>"><?php endif; ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Empfänger</h2></div>
    <div class="karte-inhalt grid gap-4">
      <?php if ($kontakte !== []): ?>
        <div>
          <label class="label" for="b-kontakt_id">Aus den Kontakten übernehmen</label>
          <select class="select" id="b-kontakt_id" name="kontakt_id"><?= optionen(['' => '– frei eingeben –'] + $kontakte, $w['kontakt_id'] ?: '') ?></select>
        </div>
      <?php endif; ?>
      <div>
        <label class="label" for="b-empfaenger">Anschrift</label>
        <textarea class="textarea min-h-32" id="b-empfaenger" name="empfaenger" maxlength="400" data-sprache="anschrift" aria-describedby="b-empfaenger-hilfe"><?= e((string)$w['empfaenger']) ?></textarea>
        <p class="hilfe" id="b-empfaenger-hilfe">So steht sie im Fenster des Umschlags: höchstens <?= Briefe::ANSCHRIFT_ZEILEN ?> Zeilen.<span data-sprache-hinweis hidden> Beim Diktieren „neue Zeile“ sagen.</span></p>
      </div>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">KI-Entwurf</h2></div>
    <div class="karte-inhalt">
      <?php if ($kiAn): ?>
        <label class="label" for="b-stichworte">Stichworte: Was soll drinstehen?</label>
        <textarea class="textarea min-h-16" id="b-stichworte" name="stichworte" maxlength="2000" data-sprache="text"></textarea>
        <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
          <p class="hilfe m-0 max-w-md">Beim Klick gehen deine Stichworte, der Betreff und dein Text an das KI-Modell eurer Organisation.</p>
          <button type="button" class="btn btn-rand" data-entwurf>Entwurf erstellen</button>
        </div>
      <?php else: ?>
        <p class="text-sm text-leise">Für Entwürfe braucht eure Organisation einen KI-Zugang (Einstellungen → KI-Assistent). Schreiben geht auch ohne.</p>
      <?php endif; ?>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Brief</h2></div>
    <div class="karte-inhalt grid gap-4">
      <?= $zeile('betreff', 'Betreff', 190, ' data-sprache="text"') ?>
      <?= $zeile('anrede', 'Anrede', 190, ' data-sprache="text"') ?>
      <div>
        <label class="label" for="b-text">Text</label>
        <textarea class="textarea min-h-72" id="b-text" name="text" data-formatiert data-mindesthoehe="18rem" data-sprache="brieftext" aria-describedby="b-text-hilfe"><?= e(Formattext::fuerEditor((string)$w['text'])) ?></textarea>
        <p class="hilfe" id="b-text-hilfe" data-sprache-hinweis hidden>Beim Diktieren gehen auch „neue Zeile“ und „neuer Absatz“.</p>
      </div>
      <?= $zeile('gruss', 'Grußformel', 100, ' placeholder="' . e((string)$vorlage['gruss']) . '"') ?>
      <div>
        <label class="flex items-center gap-2 text-sm text-tinte"><input type="checkbox" name="unterschrift" value="1" class="size-4 accent-[var(--kbs-akzent)]"<?= $w['unterschrift'] ? ' checked' : '' ?>> Unterschriftbild einsetzen</label>
        <?php if ($fremd): ?>
          <p class="hilfe">Die Unterschrift wird nur vom Verfasser eingesetzt.</p>
        <?php elseif (!$hatBild): ?>
          <p class="hilfe">Du hast noch kein Bild hinterlegt, es bleibt Platz zum Unterschreiben. <a class="text-akzent-lesbar underline" href="<?= e(url('einstellungen/index.php')) ?>">Unterschrift hochladen</a></p>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Angaben neben der Anschrift</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
      <?= $zeile('datum', 'Datum', 10, ' type="date" required') ?>
      <?= $zeile('ansprechperson', 'Ansprechperson', 190) ?>
      <?= $zeile('telefon', 'Telefon', 190, ' type="tel"') ?>
      <?= $zeile('ihr_zeichen', 'Ihr Zeichen', 190) ?>
      <?= $zeile('unser_zeichen', 'Unser Zeichen', 190) ?>
    </div>
  </section>

  <div class="hinweis hinweis-fehler hidden" role="alert" data-fehler></div>
  <?php // „Speichern“ steht zuerst: Die Eingabetaste in einem Feld löst den ersten Knopf aus ?>
  <div class="flex flex-wrap justify-end gap-2">
    <button type="submit" class="btn btn-primaer" name="aktion" value="speichern">Speichern</button>
    <button type="button" class="btn btn-rand" data-pdf-oeffnen="vorschau">PDF-Vorschau</button>
    <button type="button" class="btn btn-rand" data-pdf-oeffnen="laden">PDF herunterladen</button>
  </div>
  <?php if ($dienste !== []): ?>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Über Briefdienst versenden</h2></div>
      <div class="karte-inhalt grid gap-4">
        <div>
          <label class="label" for="b-briefdienst_art">Dienst und Versandart</label>
          <select class="select" id="b-briefdienst_art" name="briefdienst_art">
            <?php foreach ($dienste as $kennung => $dienstName): ?>
              <optgroup label="<?= e($dienstName) ?>">
                <?php foreach (($kennung === 'pingen' ? new Pingen('', '', true) : new LetterXpress('', '', true))->versandarten() as $art => $artName): ?>
                  <option value="<?= e("$kennung:$art") ?>"><?= e(Briefdienste::DIENSTE[$kennung] . ': ' . $artName) ?></option>
                <?php endforeach; ?>
              </optgroup>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="flex flex-wrap gap-x-6 gap-y-2">
          <label class="flex items-center gap-2 text-sm text-tinte"><input type="checkbox" name="farbe" value="1" class="size-4 accent-[var(--kbs-akzent)]"> Farbdruck</label>
          <label class="flex items-center gap-2 text-sm text-tinte"><input type="checkbox" name="duplex" value="1" class="size-4 accent-[var(--kbs-akzent)]"> Beidseitig drucken</label>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3">
          <p class="hilfe m-0 max-w-md">Für die Preisabfrage wird der Brief gespeichert. Beauftragt wird erst im nächsten Schritt.</p>
          <button type="submit" class="btn btn-rand" name="aktion" value="vorbereiten">Preis anzeigen</button>
        </div>
      </div>
    </section>
  <?php elseif ($darfOnline && $ich['benutzer']['rolle'] === 'admin'): ?>
    <p class="text-sm text-leise">Du kannst Briefe auch drucken und verschicken lassen: <a class="text-akzent-lesbar underline" href="<?= e(url('kommunikation/konnektoren.php')) ?>#briefdienste">Briefdienst einrichten</a></p>
  <?php endif; ?>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Versand und Ablage</h2></div>
    <div class="karte-inhalt flex flex-wrap items-end justify-between gap-4">
      <div class="flex flex-wrap items-end gap-2">
        <div><label class="label" for="b-versendet_am">Versendet am</label><input class="input" type="date" id="b-versendet_am" name="versendet_am" value="<?= date('Y-m-d') ?>"></div>
        <button type="submit" class="btn btn-rand" name="aktion" value="versendet">Als versendet markieren</button>
      </div>
      <?php if ($mitArchiv): ?><button type="submit" class="btn btn-rand" name="aktion" value="archiv">Ins Archiv legen</button><?php endif; ?>
    </div>
  </section>
</form>
<?php require __DIR__ . '/_brief-versand.php'; ?>
<?php require __DIR__ . '/../includes/fuss.php';
