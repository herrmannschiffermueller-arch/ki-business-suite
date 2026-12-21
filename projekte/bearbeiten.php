<?php
// Projekt anlegen oder bearbeiten: Stammdaten, Laufzeit und Budget, Status und Bewertung (Felder aus hsc-ppm).
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/ppm.php';
$ich = anmeldungPflicht();
$proj = new Projekte(db(), $ich['org_id']);
$kontakte = new Kontakte(db(), $ich['org_id']);
$bereiche = (new ProjektPlanung(db(), $ich['org_id']))->bereichAuswahl();
$personen = $proj->leitungAuswahl();

$id = (int)($_GET['id'] ?? 0);
$p = $id > 0 ? $proj->nachId($id) : null;
if ($id > 0 && $p === null) {
    http_response_code(404);
    exit('Projekt nicht gefunden.');
}
$w = $p ? array_merge($p, ['budget' => Geld::format($p['budget_cent']), 'kosten_ist' => $p['kosten_ist_cent'] > 0 ? Geld::format($p['kosten_ist_cent']) : '',
        'stundensatz' => Geld::format(Geld::ausDb($p['stundensatz']))])
    : ['kuerzel' => '', 'name' => '', 'kontakt_id' => (int)($_GET['kontakt'] ?? 0) ?: '', 'bereich_id' => '', 'leitung_id' => $ich['benutzer_id'],
        'projektart' => (int)($_GET['kontakt'] ?? 0) > 0 ? 'kunde' : 'intern', 'foerdergeber' => '', 'status' => 'aktiv', 'phase' => 'planung',
        'prioritaet' => 'mittel', 'start' => date('Y-m-d'), 'ende' => '', 'budget' => '', 'kosten_ist' => '', 'stundensatz' => '', 'fortschritt' => 0,
        'ampel_gesamt' => 'gruen', 'ampel_termine' => 'gruen', 'ampel_kosten' => 'gruen', 'ampel_qualitaet' => 'gruen', 'bedeutung' => 3, 'risiko' => 3,
        'beschreibung' => ''];
// Bereits gewählte, inzwischen inaktive Projektleitung weiter anzeigen
if ($p && $p['leitung_mitarbeiter_id']) {
    $w['leitung_id'] = 'm:' . $p['leitung_mitarbeiter_id'];
}
if ($p && $p['leitung'] && !isset($personen[$w['leitung_id']])) {
    $personen[$w['leitung_id']] = (string)$p['leitung'] . ' (inaktiv)';
}
$fehler = '';
if (istPost()) {
    csrfPruefen();
    if (isset($_POST['loeschen']) && $p) {
        $proj->loeschen($id);
        flash('Projekt „' . $p['name'] . '“ gelöscht.');
        umleiten('projekte/liste.php');
    }
    $felder = ['kuerzel', 'name', 'kontakt_id', 'bereich_id', 'leitung_id', 'projektart', 'foerdergeber', 'status', 'phase', 'prioritaet', 'start', 'ende',
        'budget', 'kosten_ist', 'stundensatz', 'fortschritt', 'ampel_gesamt', 'ampel_termine', 'ampel_kosten', 'ampel_qualitaet', 'bedeutung', 'risiko', 'beschreibung'];
    $eingabe = [];
    foreach ($felder as $f) {
        $eingabe[$f] = is_string($_POST[$f] ?? null) ? trim($_POST[$f]) : '';
    }
    $w = array_merge($w, $eingabe);
    try {
        $neu = $proj->speichern($p ? $id : null, $eingabe);
        if ($eingabe['status'] === 'abgeschlossen' && ($p['status'] ?? '') !== 'abgeschlossen') {
            workflowNachProjektabschluss($neu);
        }
        workflowNachAmpel($neu, $p ?? []);
        flash($p ? 'Projekt gespeichert.' : 'Projekt angelegt.');
        umleiten('projekte/ansehen.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$titel = $p ? 'Projekt bearbeiten' : 'Neues Projekt';
$app = 'projekte';
$unterNav = ppmUnterNav();
$unter = $p ? '' : 'liste';
$zusatzSkripte = ['js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
$feld = fn(string $name) => e((string)($w[$name] ?? ''));
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="max-w-4xl space-y-6">
  <?= csrfFeld() ?>
  <fieldset class="karte">
    <legend class="sr-only">Stammdaten</legend>
    <div class="karte-kopf"><h2 class="karte-titel">Stammdaten</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-3">
      <div><label class="label" for="kuerzel">Kürzel</label><input class="input uppercase" id="kuerzel" name="kuerzel" value="<?= $feld('kuerzel') ?>" maxlength="20" pattern="[A-Za-z0-9][A-Za-z0-9.\-]{0,19}" placeholder="<?= e($proj->naechstesKuerzel()) ?>"><p class="hilfe">Leer lassen für die nächste freie Nummer.</p></div>
      <div class="sm:col-span-2"><label class="label" for="name">Projektname *</label><input class="input" id="name" name="name" data-sprache="text" value="<?= $feld('name') ?>" maxlength="150" required<?= $p ? '' : ' autofocus' ?>></div>
      <div><label class="label" for="projektart">Projektart</label><select class="select" id="projektart" name="projektart"><?= optionen(Projekte::PROJEKTARTEN, (string)$w['projektart']) ?></select></div>
      <div><label class="label" for="kontakt">Kunde</label><select class="select" id="kontakt" name="kontakt_id"><option value="">– kein Kunde –</option><?= optionen($kontakte->auswahl(), $w['kontakt_id']) ?></select></div>
      <div><label class="label" for="foerdergeber">Fördergeber / Auftraggeber</label><input class="input" id="foerdergeber" name="foerdergeber" value="<?= $feld('foerdergeber') ?>" maxlength="120" placeholder="z. B. BMBF, EU, Land"></div>
      <div><label class="label" for="bereich">Geschäftsfeld</label><select class="select" id="bereich" name="bereich_id"><option value="">– keines –</option><?= optionen($bereiche, $w['bereich_id']) ?></select>
        <?php if ($bereiche === []): ?><p class="hilfe"><a class="text-akzent-lesbar underline" href="<?= e(url('projekte/bereiche.php')) ?>">Geschäftsfelder anlegen</a></p><?php endif; ?></div>
      <div><label class="label" for="leitung">Projektleitung</label><select class="select" id="leitung" name="leitung_id"><option value="">– niemand –</option><?= optionen($personen, $w['leitung_id']) ?></select></div>
      <div><label class="label" for="prioritaet">Priorität</label><select class="select" id="prioritaet" name="prioritaet"><?= optionen(Projekte::PROJEKT_PRIORITAETEN, (string)$w['prioritaet']) ?></select></div>
      <div class="sm:col-span-3"><label class="label" for="beschreibung">Beschreibung</label><textarea class="textarea" id="beschreibung" name="beschreibung" maxlength="10000" data-sprache="text"><?= $feld('beschreibung') ?></textarea></div>
    </div>
  </fieldset>

  <fieldset class="karte">
    <legend class="sr-only">Laufzeit und Budget</legend>
    <div class="karte-kopf"><h2 class="karte-titel">Laufzeit und Budget</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-3">
      <div><label class="label" for="start">Start</label><input class="input" type="date" id="start" name="start" value="<?= $feld('start') ?>"></div>
      <div><label class="label" for="ende">Ende</label><input class="input" type="date" id="ende" name="ende" value="<?= $feld('ende') ?>"></div>
      <div></div>
      <div><label class="label" for="budget">Budget netto (€)</label><input class="input" id="budget" name="budget" value="<?= $feld('budget') ?>" inputmode="decimal" placeholder="0,00"><p class="hilfe">Plankosten des Projekts.</p></div>
      <div><label class="label" for="satz">Stundensatz netto (€)</label><input class="input" id="satz" name="stundensatz" value="<?= $feld('stundensatz') ?>" inputmode="decimal" placeholder="0,00"><p class="hilfe">Bewertet die erfassten Zeiten und dient zur Abrechnung.</p></div>
      <div><label class="label" for="kosten_ist">Sach- und Fremdkosten (€)</label><input class="input" id="kosten_ist" name="kosten_ist" value="<?= $feld('kosten_ist') ?>" inputmode="decimal" placeholder="0,00"><p class="hilfe">Bisher angefallen; Ist-Kosten = Zeitaufwand + diese Kosten.</p></div>
    </div>
  </fieldset>

  <fieldset class="karte">
    <legend class="sr-only">Status und Bewertung</legend>
    <div class="karte-kopf"><h2 class="karte-titel">Status und Bewertung</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-4">
      <div><label class="label" for="status">Status</label><select class="select" id="status" name="status"><?= optionen(Projekte::STATUS, (string)$w['status']) ?></select></div>
      <div><label class="label" for="phase">Phase</label><select class="select" id="phase" name="phase"><?= optionen(Projekte::PHASEN, (string)$w['phase']) ?></select></div>
      <div><label class="label" for="fortschritt">Fortschritt (%)</label><input class="input" type="number" id="fortschritt" name="fortschritt" value="<?= $feld('fortschritt') ?>" min="0" max="100" step="1" required>
        <?php if ($p && (int)$p['aufgaben'] > 0): ?><p class="hilfe">Aufgaben: <?= (int)round((int)$p['erledigt'] / (int)$p['aufgaben'] * 100) ?> % erledigt.</p><?php endif; ?></div>
      <div></div>
      <div><label class="label" for="bedeutung">Strategische Bedeutung</label><select class="select" id="bedeutung" name="bedeutung"><?= optionen(Projekte::SKALA, (string)$w['bedeutung']) ?></select></div>
      <div><label class="label" for="risiko">Risiko</label><select class="select" id="risiko" name="risiko"><?= optionen(Projekte::SKALA, (string)$w['risiko']) ?></select></div>
      <div class="hidden sm:col-span-2 sm:block"></div>
      <?php foreach (Projekte::AMPEL_FELDER as $f => $bez): ?>
        <div><label class="label" for="<?= e($f) ?>">Ampel <?= e($bez) ?></label><select class="select" id="<?= e($f) ?>" name="<?= e($f) ?>"><?= optionen(Projekte::AMPELN, (string)$w[$f]) ?></select></div>
      <?php endforeach; ?>
    </div>
  </fieldset>

  <div class="flex flex-wrap items-center justify-between gap-2">
    <div><?php if ($p): ?><button name="loeschen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Projekt samt Aufgaben, Zeiten, Meilensteinen, Risiken und Ressourcen löschen?">Löschen</button><?php endif; ?></div>
    <div class="flex gap-2"><a class="btn btn-rand" href="<?= e($p ? url('projekte/ansehen.php', ['id' => $id]) : url('projekte/liste.php')) ?>">Abbrechen</a><button class="btn btn-primaer"><?= $p ? 'Änderungen speichern' : 'Projekt anlegen' ?></button></div>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
