<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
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
    'netto_19' => '', 'brutto_19' => '', 'netto_7' => '', 'brutto_7' => '', 'netto_0' => '',
    'skonto_prozent' => (float)$r['skonto_prozent'] > 0 ? str_replace('.', ',', (string)(float)$r['skonto_prozent']) : '', 'skonto_tage' => (int)$r['skonto_tage'] > 0 ? $r['skonto_tage'] : '',
    'rohtext' => (string)$r['rohtext'], 'notiz' => (string)$r['notiz'], 'iban' => (string)$r['iban'],
] : ['kontakt_id' => (int)($_GET['lieferant'] ?? 0), 'angebot_id' => '', 'bestellung_id' => '', 'rechnungsnummer' => '', 'datum' => date('Y-m-d'), 'faellig' => '', 'netto' => '', 'ust_satz' => '19', 'brutto' => '',
    'netto_19' => '', 'brutto_19' => '', 'netto_7' => '', 'brutto_7' => '', 'netto_0' => '',
    'skonto_prozent' => '', 'skonto_tage' => '', 'rohtext' => '', 'notiz' => '', 'iban' => ''];
// Mehrere Sätze: Die Felder je Satz sind gefüllt, die Einzelfelder bleiben leer
if ($r !== null && $r['steuer'] !== null) {
    $w['netto'] = $w['brutto'] = '';
    foreach (Eingangsrechnungen::steuerzeilen($r) as [$satz, $netto, $ust]) {
        $w["netto_$satz"] = Geld::format($netto);
        if ($satz > 0) {
            $w["brutto_$satz"] = Geld::format($netto + $ust);
        }
    }
}
$fehler = '';
$kiDa = EinkaufAgent::verfuegbar($ich['org']);
// Hochgeladene, noch freie Rechnungsdatei (Weg „Nein, selbst eintragen“ von „Rechnung hochladen“); sie wird beim Speichern zugeordnet
$dateien = new EingangsrechnungDateien(db(), $orgId);
$dateiId = $r === null ? (int)($_POST['datei'] ?? $_GET['datei'] ?? 0) : 0;
$datei = $dateiId > 0 ? $dateien->info($dateiId) : null;
if ($datei !== null && $datei['rechnung_id'] !== null) {
    // Doppelt abgeschickt: Die Datei gehört schon zu einer Rechnung, keine zweite anlegen
    if (istPost()) {
        csrfPruefen();
        flash('Zu dieser Datei gibt es schon eine Rechnung.', 'fehler');
        umleiten('eingangsrechnungen/ansehen.php', ['id' => $datei['rechnung_id']]);
    }
    $datei = null;
}
if ($r === null && $dateiId > 0 && $datei === null && !istPost()) {
    flash('Diese Rechnungsdatei gibt es nicht mehr oder sie gehört schon zu einer Rechnung.', 'fehler');
    umleiten('eingangsrechnungen/hochladen.php');
}

// E-Rechnung: Die Werte und die Angaben zum Lieferanten kommen direkt aus der Datei, auch nach einem Fehler nie aus dem Formular
$erkannt = null;
foreach ($r !== null ? $dateien->liste($id) : ($datei !== null ? [$datei] : []) as $d) {
    try {
        $erkannt ??= ERechnungUebernahme::erkennen($dateien->lesen($d['id'])['inhalt']);
    } catch (EingabeFehler) {
        // Datei nicht mehr lesbar: wie eine Datei ohne E-Rechnung behandeln
    }
}
$uebernahme = new ERechnungUebernahme(db(), $orgId);
$rechnung = $r === null ? ($erkannt['rechnung'] ?? null) : null;
$treffer = 0;
$neuerLieferant = null;
$vettern = [];
$andererName = '';
// Neue Lieferanten (auch die Rolle für einen vorhandenen Kontakt) nur mit der App „Lieferanten“
$darfAnlegen = appAn('lieferanten');
$ohneRecht = '';
if ($rechnung !== null) {
    $vorlage = $uebernahme->formular($rechnung);
    $treffer = $vorlage['kontakt_id'];
    $istLieferant = $treffer > 0 && $lieferanten->lieferant($treffer) !== null;
    if (!istPost()) {
        $w = array_merge($w, $vorlage, ['kontakt_id' => $istLieferant ? $treffer : 0]);
    }
    // Angeboten wird: den Kontakt ohne Rolle übernehmen oder den Lieferanten neu anlegen (beides erst beim Speichern)
    if (!$istLieferant && !$darfAnlegen) {
        $ohneRecht = ERechnungUebernahme::kurz(trim($rechnung['lieferant']['name']));
    } elseif (!$istLieferant && ($treffer > 0 || trim($rechnung['lieferant']['name']) !== '')) {
        $neuerLieferant = $treffer > 0 ? (new Kontakte(db(), $orgId))->nachId($treffer) : $uebernahme->stammdaten($rechnung['lieferant']);
        $vettern = $uebernahme->namensvettern($rechnung['lieferant']);
    }
    // Treffer über die USt-ID unter anderem Namen: den Namen aus der Datei nennen
    $name = trim($rechnung['lieferant']['name']);
    if ($treffer > 0 && $name !== '' && WorkflowRechnungHochladen::normal((string)(new Kontakte(db(), $orgId))->nachId($treffer)['firmenname']) !== WorkflowRechnungHochladen::normal($name)) {
        $andererName = ERechnungUebernahme::kurz($name);
    }
}

if (istPost()) {
    csrfPruefen();
    $w = array_merge($w, array_map(fn($x) => is_string($x) ? trim($x) : '', $_POST));
    try {
        if (($_POST['aktion'] ?? '') === 'auslesen') {
            // Eckdaten aus dem Rechnungstext in das Formular übernehmen, noch nichts speichern
            if ($erkannt !== null) {
                throw new EingabeFehler('Bei einer E-Rechnung wird nichts ausgelesen; die Angaben stehen in der Datei.');
            }
            $text = (string)($_POST['rohtext'] ?? '');
            $gefunden = $kiDa ? (new EinkaufAgent(db(), $orgId))->rechnungAuslesen($text) : Eingangsrechnungen::auslesen($text);
            // Die eigene IBAN (z. B. beim Lastschrifteinzug) ist nie der Empfänger
            if (isset($gefunden['iban']) && ($gefunden['iban'] = $er->fremdeIban($gefunden['iban'])) === '') {
                unset($gefunden['iban']);
            }
            if ($gefunden === []) {
                throw new EingabeFehler('Aus dem Text konnten keine Angaben gelesen werden. Bitte von Hand eintragen.');
            }
            // Frisch gelesene Beträge dürfen nicht unbemerkt von noch gefüllten Feldern je Satz ersetzt werden
            $verworfen = false;
            if (isset($gefunden['netto']) || isset($gefunden['brutto'])) {
                $verworfen = implode('', [$w['netto_19'], $w['brutto_19'], $w['netto_7'], $w['brutto_7'], $w['netto_0']]) !== '';
                $w['netto_19'] = $w['brutto_19'] = $w['netto_7'] = $w['brutto_7'] = $w['netto_0'] = '';
            }
            $w = array_merge($w, $gefunden);
            flash(($kiDa ? 'Von der KI' : 'Per Textmuster') . ' ausgelesen: ' . implode(', ', array_keys($gefunden)) . '. Bitte alle Werte prüfen.'
                . ($verworfen ? ' Die Beträge unter „Mehrere Steuersätze“ wurden dabei geleert.' : ''));
        } else {
            if ($dateiId > 0 && $datei === null) {
                throw new EingabeFehler('Die Rechnungsdatei gibt es nicht mehr. Bitte die Rechnung neu hochladen.');
            }
            if (isset($_POST['lieferant_neu']) && !$darfAnlegen && (int)$w['kontakt_id'] === 0) {
                throw new EingabeFehler('Die App „Lieferanten“ ist für dich nicht freigeschaltet – wähle einen vorhandenen Lieferanten oder wende dich an euren Administrator.');
            }
            $daten = $w;
            db()->beginTransaction();
            try {
                // Ein oben gewählter Lieferant gilt vor dem Häkchen
                if ($neuerLieferant !== null && isset($_POST['lieferant_neu']) && (int)$daten['kontakt_id'] === 0) {
                    $daten['kontakt_id'] = $uebernahme->lieferantUebernehmen($rechnung['lieferant']);
                } elseif ($vettern !== []) {
                    // $vettern gibt es nur bei diesem Upload; ohne Treffer in ihnen ändert sich nichts
                    $uebernahme->vetterUebernehmen($rechnung['lieferant'], (int)$daten['kontakt_id']);
                }
                $neu = $er->speichern($r ? $id : null, $daten);
                if ($datei !== null && !$dateien->zuordnen($datei['id'], $neu)) {
                    throw new EingabeFehler('Die Rechnungsdatei gehört schon zu einer Rechnung.');
                }
                db()->commit();
            } catch (Throwable $ex) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $ex;
            }
            flash('Rechnung ' . $er->nachId($neu)['er_nummer'] . ' gespeichert.');
            // Die Datei geht als Buchungsbeleg ins Archiv. Die Rechnung ist schon gespeichert: Ein Fehler hier darf nicht
            // zum erneuten Speichern führen.
            if ($datei !== null) {
                try {
                    $dateien->archivieren($datei['id'], $neu, $daten['datum']);
                } catch (Throwable $ex) {
                    flash('Die Datei liegt an der Rechnung, aber nicht im Archiv. ' . $ex->getMessage(), 'fehler');
                }
            }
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
// Namensvettern ohne Lieferantenrolle sind wählbar, sonst bliebe nur die Dublette; die Rolle kommt beim Speichern
foreach ($vettern as $v) {
    if (!$v['lieferant']) {
        $auswahl[$v['id']] = ERechnungUebernahme::kurz($v['name']) . ' (USt-ID ' . ERechnungUebernahme::kurz($v['ust_id']) . ', wird Lieferant)';
    }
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
$doppelt = null;
$lieferantId = (int)$w['kontakt_id'] ?: $treffer;
if ($rechnung !== null && $lieferantId > 0 && Tresor::normal((string)$w['rechnungsnummer']) !== '') {
    foreach ($er->liste() as $x) {
        if ((int)$x['kontakt_id'] === $lieferantId && Tresor::normal((string)$x['rechnungsnummer']) === Tresor::normal((string)$w['rechnungsnummer'])) {
            $doppelt = $x;
            break;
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
<?php if ($doppelt !== null): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert">Mögliche Dublette: Die Rechnungsnummer ist bei diesem Lieferanten schon <a href="<?= e(url('eingangsrechnungen/ansehen.php', ['id' => $doppelt['id']])) ?>">erfasst (vom <?= e(date('d.m.Y', strtotime($doppelt['datum']))) ?>)</a>.</div><?php endif; ?>
<?php if ($r === null && ($erkannt['ablehnung'] ?? '') !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl break-words" role="alert">Die E-Rechnung wurde nicht übernommen. <?= e($erkannt['ablehnung']) ?></div><?php endif; ?>
<?php foreach ($rechnung !== null ? $uebernahme->hinweise($rechnung) : [] as $hinweis): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="note"><?= e($hinweis) ?></div><?php endforeach; ?>
<?php foreach ($vettern as $v): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl break-words" role="alert">Unter den Kontakten gibt es „<?= e(ERechnungUebernahme::kurz($v['name'])) ?>“ mit der USt-ID <?= e(ERechnungUebernahme::kurz($v['ust_id'])) ?>, die Datei nennt <?= e(ERechnungUebernahme::kurz($neuerLieferant['ust_id'] !== '' ? $neuerLieferant['ust_id'] : $rechnung['lieferant']['ust_id'])) ?>. Ist es dieselbe Firma, wähle sie bei „Lieferant“ aus; sonst setze das Häkchen, um einen neuen Lieferanten anzulegen.</div><?php endforeach; ?>
<?php // Neue Rechnung ohne Datei: den Upload gleich hier anbieten
if ($r === null && $datei === null && $erkannt === null) {
    require __DIR__ . '/_upload.php';
} ?>
<?php if ($ohneRecht !== ''): ?><div class="hinweis mb-5 max-w-3xl break-words" role="note">„<?= e($ohneRecht) ?>“ ist noch kein Lieferant. Anlegen kann ihn nur, wer die App „Lieferanten“ nutzen darf.</div><?php endif; ?>
<?php if ($auswahl === [] && ($r !== null || $erkannt === null)): ?>
  <p class="hinweis max-w-3xl">Es gibt noch keine Lieferanten. <?php if ($darfAnlegen): ?><a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lege zuerst einen Lieferanten an.</a><?php else: ?>Anlegen kann sie nur, wer die App „Lieferanten“ nutzen darf.<?php endif; ?></p>
<?php else: ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <?php if ($datei !== null): ?><input type="hidden" name="datei" value="<?= (int)$datei['id'] ?>">
    <p class="hinweis mx-5 mt-5 break-words" role="status"><?= $rechnung !== null ? 'E-Rechnung: Die Angaben stammen aus der Datei, bitte prüfen. ' : '' ?><?= $andererName !== '' ? e("Die Datei nennt als Lieferanten „{$andererName}“. ") : '' ?>Hochgeladene Datei: <a href="<?= e(url('eingangsrechnungen/datei.php', ['id' => $datei['id']])) ?>"><?= e($datei['name']) ?></a>. Sie wird mit der Rechnung gespeichert<?= appAn('archiv') ? ' und im Archiv abgelegt' : '' ?>.</p><?php endif; ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-6">
      <label class="label" for="f-rohtext">Rechnungstext (optional)</label>
      <textarea class="input" id="f-rohtext" name="rohtext" rows="6" maxlength="20000" placeholder="Text der Rechnung hier einfügen, z. B. aus dem PDF kopiert"><?= e((string)$w['rohtext']) ?></textarea>
      <?php if ($erkannt === null): ?><div class="mt-2 flex flex-wrap items-center gap-3"><button class="btn btn-rand" name="aktion" value="auslesen" formnovalidate><?= $kiDa ? 'Mit KI auslesen' : 'Per Textmuster auslesen' ?></button>
        <span class="hilfe"><?= $kiDa ? 'Die KI liest die Eckdaten aus; du prüfst sie.' : 'Ohne KI-Modell erkennt eine Mustersuche die Eckdaten; du prüfst sie.' ?></span></div><?php endif; ?>
    </div>
    <div class="sm:col-span-3"><label class="label" for="f-kontakt">Lieferant *</label><select class="select" id="f-kontakt" name="kontakt_id"<?= $neuerLieferant === null ? ' required' : '' ?>><option value="">– wählen –</option><?= optionen($auswahl, (int)$w['kontakt_id']) ?></select>
      <?php if ($auswahl === [] && $neuerLieferant === null && $darfAnlegen): ?><p class="hilfe mt-1">Es gibt noch keine Lieferanten. <a href="<?= e(url('lieferanten/bearbeiten.php')) ?>">Lieferant anlegen</a></p><?php endif; ?></div>
    <div class="sm:col-span-3"><?= $feld('rechnungsnummer', 'Rechnungsnummer des Lieferanten', 'maxlength="60" aria-describedby="nummer-hilfe"') ?>
      <p class="hilfe mt-1" id="nummer-hilfe"><?= $r ? 'Eure Nummer: ' . e((string)$r['er_nummer']) . '.' : 'Eure eigene Nummer (ER-00001-Jahr) wird beim Speichern automatisch vergeben.' ?> An der Nummer des Lieferanten erkennt die Suite doppelte Rechnungen.</p></div>
    <?php if ($neuerLieferant !== null): ?>
      <div class="rounded-md border border-linie bg-papier p-3 text-sm sm:col-span-6">
        <label class="flex items-center gap-2 py-2 font-medium text-tinte"><input type="checkbox" name="lieferant_neu" value="1" class="size-4" aria-describedby="lieferant-neu-hilfe"<?= (istPost() ? isset($_POST['lieferant_neu']) : $vettern === []) ? ' checked' : '' ?>>
          <?= $treffer > 0 ? 'Diesen Kontakt als Lieferanten übernehmen' : 'Lieferant mit diesen Angaben anlegen' ?></label>
        <p class="hilfe" id="lieferant-neu-hilfe">Gilt, wenn bei „Lieferant“ nichts gewählt ist, und passiert erst beim Speichern.</p>
        <dl class="mt-2">
          <?php foreach (['Name' => $neuerLieferant['firmenname'], 'Anschrift' => trim($neuerLieferant['strasse'] . ', ' . trim($neuerLieferant['plz'] . ' ' . $neuerLieferant['ort']), ', '),
              'Land' => $neuerLieferant['land'], 'USt-ID' => $neuerLieferant['ust_id'], 'E-Mail' => $neuerLieferant['email'],
              'Notiz' => $treffer > 0 ? '' : $neuerLieferant['notiz']] as $name => $wert): ?>
            <?php if ((string)$wert !== ''): ?><div class="grid grid-cols-[4.5rem_1fr] gap-3 py-1"><dt class="text-leise"><?= e($name) ?></dt><dd class="min-w-0 break-words text-tinte"><?= nl2br(e((string)$wert)) ?></dd></div><?php endif; ?>
          <?php endforeach; ?>
        </dl>
      </div>
    <?php endif; ?>
    <div class="sm:col-span-2"><?= $feld('datum', 'Rechnungsdatum *', 'required', 'date') ?></div>
    <div class="sm:col-span-2"><?= $feld('faellig', 'Fällig am', '', 'date') ?></div>
    <div class="sm:col-span-2"><label class="label" for="f-ust">Umsatzsteuer</label><select class="select" id="f-ust" name="ust_satz"><?= optionen([19 => '19 %', 7 => '7 %', 0 => '0 %'], (int)$w['ust_satz']) ?></select></div>
    <div class="sm:col-span-3"><?= $feld('netto', 'Netto in €', 'inputmode="decimal"') ?></div>
    <div class="sm:col-span-3"><?= $feld('brutto', 'Brutto in € (oder Netto genügt)', 'inputmode="decimal"') ?></div>
    <details class="group rounded-md border border-linie bg-papier text-sm sm:col-span-6"<?= implode('', array_map(fn($f) => (string)$w[$f], ['netto_19', 'brutto_19', 'netto_7', 'brutto_7', 'netto_0'])) !== '' ? ' open' : '' ?>>
      <summary class="flex cursor-pointer list-none items-center gap-2 px-3 py-3 font-medium text-leise hover:text-tinte">
        <svg class="h-4 w-4 transition-transform group-open:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>Mehrere Steuersätze</summary>
      <div class="grid gap-4 border-t border-linie p-3 sm:grid-cols-2">
        <p class="hilfe sm:col-span-2">Ist hier etwas ausgefüllt, gelten diese Beträge statt Umsatzsteuer, Netto und Brutto oben; dort stehende Beträge müssen zur Summe passen oder leer sein. Je Satz genügt Netto oder Brutto. Zum Entfernen einer Zeile Netto und Brutto leeren.</p>
        <?php foreach ([19, 7] as $s): ?>
          <div><?= $feld("netto_$s", "Netto $s % in €", 'inputmode="decimal"') ?></div>
          <div><?= $feld("brutto_$s", "Brutto $s % in €", 'inputmode="decimal"') ?></div>
        <?php endforeach; ?>
        <div><?= $feld('netto_0', 'Betrag zu 0 % in €', 'inputmode="decimal"') ?></div>
      </div>
    </details>
    <div class="sm:col-span-3"><?= $feld('skonto_prozent', 'Skonto in %', 'inputmode="decimal"') ?></div>
    <div class="sm:col-span-3"><?= $feld('skonto_tage', 'Skonto bei Zahlung binnen (Tage)', 'inputmode="numeric"') ?></div>
    <div class="sm:col-span-6"><?= $feld('iban', 'IBAN des Zahlungsempfängers', 'maxlength="42" autocomplete="off"') ?></div>
    <div class="sm:col-span-6"><label class="label" for="f-angebot">Zugehöriges Angebot (für den Preisabgleich)</label><select class="select" id="f-angebot" name="angebot_id"><option value="">– keins –</option><?= optionen($angebote, (int)$w['angebot_id']) ?></select>
      <p class="hilfe mt-1">Zur Auswahl stehen die erhaltenen Angebote des Lieferanten aus „Anfragen“. Nach einer Lieferantenwahl Seite per <?= $erkannt === null ? '„Auslesen“ oder ' : '' ?>Speichern aktualisieren.</p></div>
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
