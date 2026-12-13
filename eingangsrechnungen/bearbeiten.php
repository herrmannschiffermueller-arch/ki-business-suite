<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$er = new Eingangsrechnungen(db(), $orgId);
$lieferanten = new Lieferanten(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$r = $id > 0 ? $er->nachId($id) : null;
if ($id > 0 && $r === null) {
    http_response_code(404);
    exit('Rechnung nicht gefunden.');
}
$w = $r ? [
    'kontakt_id' => $r['kontakt_id'], 'angebot_id' => $r['angebot_id'], 'bestellung_id' => $r['bestellung_id'], 'rechnungsnummer' => $r['rechnungsnummer'], 'datum' => $r['datum'], 'faellig' => (string)$r['faellig'],
    'netto' => Geld::format((int)$r['netto_cent']), 'ust_satz' => $r['ust_satz'], 'brutto' => Geld::format((int)$r['brutto_cent']),
    'skonto_prozent' => (float)$r['skonto_prozent'] > 0 ? str_replace('.', ',', (string)(float)$r['skonto_prozent']) : '', 'skonto_tage' => (int)$r['skonto_tage'] > 0 ? $r['skonto_tage'] : '',
    'rohtext' => (string)$r['rohtext'], 'notiz' => (string)$r['notiz'],
] : ['kontakt_id' => (int)($_GET['lieferant'] ?? 0), 'angebot_id' => '', 'bestellung_id' => '', 'rechnungsnummer' => '', 'datum' => date('Y-m-d'), 'faellig' => '', 'netto' => '', 'ust_satz' => '19', 'brutto' => '',
    'skonto_prozent' => '', 'skonto_tage' => '', 'rohtext' => '', 'notiz' => ''];
$fehler = '';
$kiDa = EinkaufAgent::verfuegbar($ich['org']);
// Hochgeladene, noch freie Rechnungsdatei (Weg „Nein, selbst eintragen“ von „Rechnung hochladen“); sie wird beim Speichern zugeordnet
$dateien = new EingangsrechnungDateien(db(), $orgId);
$dateiId = $r === null ? (int)($_POST['datei'] ?? $_GET['datei'] ?? 0) : 0;
$datei = $dateiId > 0 ? $dateien->info($dateiId) : null;
if ($datei !== null && $datei['rechnung_id'] !== null) {
    $datei = null;
}

if (istPost()) {
    csrfPruefen();
    $w = array_merge($w, array_map(fn($x) => is_string($x) ? trim($x) : '', $_POST));
    try {
        if (($_POST['aktion'] ?? '') === 'auslesen') {
            // Eckdaten aus dem Rechnungstext in das Formular übernehmen, noch nichts speichern
            $text = (string)($_POST['rohtext'] ?? '');
            $gefunden = $kiDa ? (new EinkaufAgent(db(), $orgId))->rechnungAuslesen($text) : Eingangsrechnungen::auslesen($text);
            if ($gefunden === []) {
                throw new EingabeFehler('Aus dem Text konnten keine Angaben gelesen werden. Bitte von Hand eintragen.');
            }
            $w = array_merge($w, $gefunden);
            flash(($kiDa ? 'Von der KI' : 'Per Textmuster') . ' ausgelesen: ' . implode(', ', array_keys($gefunden)) . '. Bitte alle Werte prüfen.');
        } else {
            $neu = $er->speichern($r ? $id : null, $w);
            if ($datei !== null) {
                $dateien->zuordnen($datei['id'], $neu);
            }
            flash('Rechnung gespeichert.');
            umleiten('eingangsrechnungen/ansehen.php', ['id' => $neu]);
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$auswahl = [];
foreach ($lieferanten->liste() as $l) {
    $auswahl[$l['id']] = $l['name'];
}
$angebote = [];
if ((int)$w['kontakt_id'] > 0) {
    $anf = new Anfragen(db(), $orgId);
    foreach ($anf->liste() as $a) {
        foreach ($anf->angebote((int)$a['id']) as $g) {
            if ((int)$g['kontakt_id'] === (int)$w['kontakt_id'] && $g['status'] === 'angebot') {
                $angebote[$g['id']] = $a['titel'] . ' – ' . Geld::format((int)$g['preis_cent']) . ' €';
            }
        }
    }
}
$bestellungen = [];
if ((int)$w['kontakt_id'] > 0 && appAn('bestellungen')) {
    foreach ((new Bestellungen(db(), $orgId))->liste() as $be) {
        if ((int)$be['kontakt_id'] === (int)$w['kontakt_id'] && in_array($be['status'], ['bestellt', 'teilgeliefert', 'geliefert'], true)) {
            $bestellungen[$be['id']] = $be['nummer'] . ' – ' . Geld::format($be['summe']) . ' € netto (' . Bestellungen::STATUS[$be['status']] . ')';
        }
    }
}
$titel = $r ? 'Rechnung bearbeiten' : 'Rechnung erfassen';
$app = 'eingangsrechnungen';
require __DIR__ . '/../includes/kopf.php';
$feld = fn(string $name, string $label, string $extra = '', string $typ = 'text'): string =>
    '<div><label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '" ' . $extra . '></div>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($auswahl === []): ?>
  <p class="hinweis max-w-3xl">Es gibt noch keine Lieferanten. <a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lege zuerst einen Lieferanten an.</a></p>
<?php else: ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <?php if ($datei !== null): ?><input type="hidden" name="datei" value="<?= (int)$datei['id'] ?>">
    <p class="hinweis mx-5 mt-5" role="status">Hochgeladene Datei: <a href="<?= e(url('eingangsrechnungen/datei.php', ['id' => $datei['id']])) ?>"><?= e($datei['name']) ?></a>. Sie wird mit der Rechnung gespeichert.</p><?php endif; ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-6">
      <label class="label" for="f-rohtext">Rechnungstext (optional)</label>
      <textarea class="input" id="f-rohtext" name="rohtext" rows="6" maxlength="20000" placeholder="Text der Rechnung hier einfügen, z. B. aus dem PDF kopiert"><?= e((string)$w['rohtext']) ?></textarea>
      <div class="mt-2 flex flex-wrap items-center gap-3"><button class="btn btn-rand" name="aktion" value="auslesen" formnovalidate><?= $kiDa ? 'Mit KI auslesen' : 'Per Textmuster auslesen' ?></button>
        <span class="hilfe"><?= $kiDa ? 'Die KI liest die Eckdaten aus; du prüfst sie.' : 'Ohne KI-Modell erkennt eine Mustersuche die Eckdaten; du prüfst sie.' ?></span></div>
    </div>
    <div class="sm:col-span-3"><label class="label" for="f-kontakt">Lieferant *</label><select class="select" id="f-kontakt" name="kontakt_id" required><option value="">– wählen –</option><?= optionen($auswahl, (int)$w['kontakt_id']) ?></select></div>
    <div class="sm:col-span-3"><?= $feld('rechnungsnummer', 'Rechnungsnummer *', 'required maxlength="60"') ?></div>
    <div class="sm:col-span-2"><?= $feld('datum', 'Rechnungsdatum *', 'required', 'date') ?></div>
    <div class="sm:col-span-2"><?= $feld('faellig', 'Fällig am', '', 'date') ?></div>
    <div class="sm:col-span-2"><label class="label" for="f-ust">Umsatzsteuer</label><select class="select" id="f-ust" name="ust_satz"><?= optionen([19 => '19 %', 7 => '7 %', 0 => '0 %'], (int)$w['ust_satz']) ?></select></div>
    <div class="sm:col-span-3"><?= $feld('netto', 'Netto in €', 'inputmode="decimal"') ?></div>
    <div class="sm:col-span-3"><?= $feld('brutto', 'Brutto in € (oder Netto genügt)', 'inputmode="decimal"') ?></div>
    <div class="sm:col-span-3"><?= $feld('skonto_prozent', 'Skonto in %', 'inputmode="decimal"') ?></div>
    <div class="sm:col-span-3"><?= $feld('skonto_tage', 'Skonto bei Zahlung binnen (Tage)', 'inputmode="numeric"') ?></div>
    <div class="sm:col-span-6"><label class="label" for="f-angebot">Zugehöriges Angebot (für den Preisabgleich)</label><select class="select" id="f-angebot" name="angebot_id"><option value="">– keins –</option><?= optionen($angebote, (int)$w['angebot_id']) ?></select>
      <p class="hilfe mt-1">Zur Auswahl stehen die erhaltenen Angebote des Lieferanten aus „Anfragen“. Nach einer Lieferantenwahl Seite per „Auslesen“ oder Speichern aktualisieren.</p></div>
    <?php if (appAn('bestellungen')): ?><div class="sm:col-span-6"><label class="label" for="f-bestellung">Zugehörige Bestellung (für den 3-Wege-Abgleich)</label><select class="select" id="f-bestellung" name="bestellung_id"><option value="">– keine –</option><?= optionen($bestellungen, (int)$w['bestellung_id']) ?></select></div><?php endif; ?>
    <div class="sm:col-span-6"><?= $feld('notiz', 'Notiz', 'maxlength="2000"') ?></div>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e($r ? url('eingangsrechnungen/ansehen.php', ['id' => $id]) : url('eingangsrechnungen/index.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer" name="aktion" value="speichern">Speichern</button>
  </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
