<?php
declare(strict_types=1);
// Kontrollansicht des festen Workflows „Rechnung hochladen“: Werte prüfen und ändern, Lieferant wählen, „Workflow ausführen“.
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
if (!WorkflowRechnungHochladen::aktiv($ich['org'])) {
    flash('Der Workflow „Rechnung hochladen“ braucht die App „Eingangsrechnungen“.', 'fehler');
    umleiten('workflows/index.php');
}
$wf = new WorkflowRechnungHochladen(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$lauf = $wf->lauf($id);
if ($lauf === null) {
    http_response_code(404);
    exit('Workflow nicht gefunden.');
}

$fehler = '';
$eingabe = null;
if (istPost()) {
    csrfPruefen();
    try {
        // Abgeschickte Felder merken: Bei einem Fehler stehen sie wieder im Formular
        if (in_array($_POST['aktion'] ?? '', ['ausfuehren', 'lieferant_anlegen'], true)) {
            $eingabe = ['kontakt_id' => (int)($_POST['kontakt_id'] ?? 0)];
            foreach (WorkflowRechnungHochladen::FELDER as $f) {
                $eingabe[$f] = trim((string)($_POST[$f] ?? ''));
            }
        }
        switch ($_POST['aktion'] ?? '') {
            case 'ausfuehren':
                $wf->ausfuehren($id, $eingabe, $ich['benutzer_id']);
                $nachher = $wf->lauf($id);
                flash($nachher['status'] === 'erledigt' ? 'Workflow ausgeführt – die Eingangsrechnung ist eingetragen.' : 'Der Workflow wurde angehalten – bitte den markierten Schritt prüfen.', $nachher['status'] === 'erledigt' ? 'ok' : 'fehler');
                umleiten('workflows/rechnung-hochladen.php', ['id' => $id]);
            case 'lieferant_anlegen':
                if (!appAn('lieferanten')) {
                    throw new EingabeFehler('Die App „Lieferanten“ ist für dich nicht freigeschaltet – wähle einen vorhandenen Lieferanten oder wende dich an euren Administrator.');
                }
                $wf->lieferantAnlegen($id, $_POST);
                flash('Lieferant angelegt bzw. zugeordnet und vorgewählt. Prüfe die Werte und klicke dann „Workflow ausführen“.');
                umleiten('workflows/rechnung-hochladen.php', ['id' => $id]);
            case 'neu_auslesen':
                if ($lauf['status'] !== 'zu_pruefen' || $lauf['schritte']['auslesen']['status'] === 'erledigt') {
                    throw new EingabeFehler('Die Datei ist schon ausgelesen.');
                }
                $wf->auslesen($id, (int)$lauf['bezug_id']);
                umleiten('workflows/rechnung-hochladen.php', ['id' => $id]);
            case 'verwerfen':
                $bleibt = ($lauf['datei']['rechnung_id'] ?? null) !== null;
                $wf->verwerfen($id);
                flash('Workflow verworfen. ' . ($bleibt ? 'Die Datei bleibt an der Eingangsrechnung.' : 'Die hochgeladene Datei wurde gelöscht.'));
                umleiten('workflows/rechnung-hochladen.php', ['id' => $id]);
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
    $lauf = $wf->lauf($id);
}

$offen = in_array($lauf['status'], ['zu_pruefen', 'fehler'], true) && $lauf['schritte']['eintragen']['status'] !== 'erledigt';
// Die Datei wurde inzwischen im Formular eingetragen: Der Lauf darf nichts mehr eintragen, nur noch verworfen werden
$belegt = $offen ? (int)($lauf['datei']['rechnung_id'] ?? 0) : 0;
$eintragbar = $offen && $belegt === 0;
// Vorbelegung: zuletzt abgeschickte Eingaben, sonst die Werte der KI
$w = $eingabe ?? ($lauf['eingegeben'] !== [] ? $lauf['eingegeben'] : $lauf['werte']) + array_fill_keys(WorkflowRechnungHochladen::FELDER, '');
$lief = $wf->lieferanten((string)($lauf['werte']['lieferant'] ?? ''));
$gewaehlt = (int)($w['kontakt_id'] ?? 0) > 0 ? (int)$w['kontakt_id'] : $lief['vorschlag'];
$rechnung = $lauf['schritte']['eintragen']['verweis_typ'] === 'er' ? (int)$lauf['schritte']['eintragen']['verweis_id'] : 0;
$ausgelesen = $lauf['schritte']['auslesen']['status'] === 'erledigt';
// Neuer Lieferant wird angeboten, solange keiner gewählt ist und die KI einen Namen gelesen hat
$darfAnlegen = appAn('lieferanten');
$neu = $eintragbar && $darfAnlegen && $gewaehlt === 0 ? WorkflowRechnungHochladen::lieferantAngaben($lauf['werte']) : [];
$vettern = $neu === [] ? [] : (new ERechnungUebernahme(db(), $ich['org_id']))->namensvettern(['name' => $neu['firmenname'], 'ust_id' => $neu['ust_id'] ?? '']);
$ausfuehrenFrage = 'Workflow jetzt ausführen? Die Eingangsrechnung wird eingetragen und die Datei zugeordnet' . (appAn('archiv') ? ' und im Archiv abgelegt' : '') . '.';

$titel = WorkflowRechnungHochladen::NAME;
$app = 'workflows';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('workflows/index.php')) . '">Alle Workflows</a>';
require __DIR__ . '/../includes/kopf.php';

$statusBadge = ['zu_pruefen' => 'badge-warn', 'erledigt' => 'badge-plus', 'fehler' => 'badge-minus'][$lauf['status']] ?? '';
$kreis = function (string $status, int $nr): string {
    return match ($status) {
        'erledigt' => '<span class="grid size-8 shrink-0 place-items-center rounded-full bg-plus text-white" aria-hidden="true"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M5 12.5 10 17 19 7.5"/></svg></span>',
        'fehler' => '<span class="grid size-8 shrink-0 place-items-center rounded-full bg-minus font-semibold text-white" aria-hidden="true">!</span>',
        'uebersprungen' => '<span class="grid size-8 shrink-0 place-items-center rounded-full border border-dashed border-linie bg-papier text-leise" aria-hidden="true"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M6 12h12"/></svg></span>',
        default => '<span class="grid size-8 shrink-0 place-items-center rounded-full border-2 border-primaer bg-flaeche text-sm font-semibold text-primaer" aria-hidden="true">' . $nr . '</span>',
    };
};
$schrittBadge = fn(string $s) => '<span class="badge ' . (['erledigt' => 'badge-plus', 'fehler' => 'badge-minus', 'geplant' => 'badge-akzent'][$s] ?? '') . '">' . e(Workflows::SCHRITT_STATUS[$s]) . '</span>';
$verweis = function (array $s): string {
    return match ($s['verweis_typ']) {
        'er' => '<a href="' . e(url('eingangsrechnungen/ansehen.php', ['id' => $s['verweis_id']])) . '">Rechnung ansehen</a>',
        'archiv' => '<a href="' . e(url('archiv/eintrag.php', ['id' => $s['verweis_id']])) . '">Archiv-Eintrag ansehen</a>',
        'kontakt' => '<a href="' . e(url('lieferanten/ansehen.php', ['id' => $s['verweis_id']])) . '">Lieferant ansehen</a>',
        'datei' => '<a href="' . e(url('eingangsrechnungen/datei.php', ['id' => $s['verweis_id']])) . '">Datei herunterladen</a>',
        default => '',
    };
};
$feld = fn(string $name, string $label, string $extra = '', string $typ = 'text'): string =>
    '<div><label class="label" for="wf-' . $name . '">' . e($label) . '</label><input class="input" id="wf-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '" ' . $extra . '></div>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($belegt > 0): ?>
  <div class="hinweis hinweis-info mb-5">Zu dieser Datei gibt es schon eine <a href="<?= e(url('eingangsrechnungen/ansehen.php', ['id' => $belegt])) ?>">Eingangsrechnung</a>. Der Workflow trägt nichts mehr ein – du kannst ihn verwerfen; Rechnung und Datei bleiben.</div>
<?php elseif ($lauf['status'] === 'zu_pruefen'): ?>
  <div class="hinweis hinweis-info mb-5"><?= $ausgelesen ? 'Bitte prüfe die Werte, die die KI aus der Rechnung gelesen hat.' : 'Die KI konnte nichts auslesen – bitte trage die Werte aus der Rechnung selbst ein.' ?> Eingetragen wird erst, wenn du unten „Workflow ausführen“ klickst.</div>
<?php elseif ($lauf['status'] === 'fehler'): ?>
  <div class="hinweis hinweis-fehler mb-5">Ein Schritt ist fehlgeschlagen. Behebe die Ursache und klicke „Erneut versuchen“ – bereits erledigte Schritte werden nicht wiederholt.</div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
  <section class="karte min-w-0">
    <div class="karte-kopf"><h2 class="karte-titel">Schritte</h2><span class="badge <?= $statusBadge ?>"><?= e(Workflows::STATUS[$lauf['status']]) ?></span></div>
    <form method="post" id="wf-form"><?= csrfFeld() ?>
    <?php // Erster Absende-Knopf im Formular: Die Eingabetaste führt aus und legt nie nebenbei einen Lieferanten an ?>
    <?php if ($eintragbar): ?><button class="sr-only" name="aktion" value="ausfuehren" tabindex="-1" aria-hidden="true" data-bestaetigen="<?= e($ausfuehrenFrage) ?>">Workflow ausführen</button><?php endif; ?>
    <ol class="p-5">
      <?php $nr = 0; foreach ($lauf['schritte'] as $schritt => $s): $nr++; $letzter = $nr === count($lauf['schritte']); $geplant = $s['status'] === 'geplant'; ?>
        <li class="relative flex gap-4 <?= $letzter ? '' : 'pb-7' ?>">
          <?php if (!$letzter): ?><span class="absolute left-4 top-9 bottom-0 w-px -translate-x-1/2 bg-linie" aria-hidden="true"></span><?php endif; ?>
          <?= $kreis($s['status'], $nr) ?>
          <div class="min-w-0 flex-1 pt-1">
            <div class="flex flex-wrap items-center gap-2"><h3 class="font-text text-sm font-semibold text-tinte"><?= e($s['name']) ?></h3><?= $schrittBadge($s['status']) ?>
              <?php if ($s['zeitpunkt'] && !$geplant): ?><span class="text-xs text-leise"><?= e(date('d.m.Y H:i', strtotime($s['zeitpunkt']))) ?></span><?php endif; ?></div>
            <?php if (!$geplant && trim($s['meldung']) !== ''): ?>
              <p class="mt-1 text-sm <?= $s['status'] === 'fehler' ? 'text-minus' : 'text-leise' ?>"><?= e($s['meldung']) ?><?= $verweis($s) !== '' ? ' · ' . $verweis($s) : '' ?></p>
            <?php endif; ?>

            <?php if ($schritt === 'auslesen' && $eintragbar && !$ausgelesen): ?>
              <p class="mt-2"><button form="wf-neu-auslesen" class="btn btn-rand btn-klein">Noch einmal auslesen</button></p>
            <?php endif; ?>

            <?php if ($schritt === 'lieferant' && $eintragbar): ?>
              <div class="mt-3 max-w-md">
                <label class="label" for="wf-kontakt">Lieferant *</label>
                <select class="select" id="wf-kontakt" name="kontakt_id" required><option value="">– wählen –</option><?= optionen($lief['auswahl'], $gewaehlt) ?></select>
                <p class="hilfe mt-1"><?php if (isset($lauf['werte']['lieferant'])): ?>Die KI hat „<?= e($lauf['werte']['lieferant']) ?>“ gelesen<?= $lief['vorschlag'] > 0 ? ' und den passenden Lieferanten vorgewählt' : ' – dazu gibt es noch keinen Lieferanten' ?>.<?php else: ?>Wähle den Lieferanten, der die Rechnung ausgestellt hat.<?php endif; ?>
                  <?php if ($lief['vorschlag'] === 0 && !$darfAnlegen): ?> Neue Lieferanten kann nur anlegen, wer die App „Lieferanten“ nutzen darf.<?php elseif ($lief['vorschlag'] === 0): ?><a href="<?= e(url('lieferanten/bearbeiten.php')) ?>" target="_blank" rel="noopener">Selbst anlegen</a> (öffnet in neuem Tab), dann diese Seite neu laden.<?php endif; ?></p>
              </div>
              <?php if ($neu !== []): ?>
                <div class="mt-3 max-w-md rounded-lg border border-linie bg-papier p-4 text-sm">
                  <p class="font-medium text-tinte">Neuer Lieferant laut Rechnung</p>
                  <dl class="mt-2 space-y-1">
                    <?php foreach (['firmenname' => 'Name', 'strasse' => 'Straße', 'plz' => 'PLZ', 'ort' => 'Ort', 'land' => 'Land', 'ust_id' => 'USt-ID', 'email' => 'E-Mail', 'telefon' => 'Telefon', 'fax' => 'Fax', 'website' => 'Website'] as $f => $name): if (($neu[$f] ?? '') === '') { continue; } ?>
                      <div class="sm:flex sm:gap-3"><dt class="shrink-0 text-leise sm:w-20"><?= e($name) ?></dt><dd class="min-w-0 break-words text-tinte"><?= e($neu[$f]) ?></dd></div>
                    <?php endforeach; ?>
                  </dl>
                  <?php foreach ($vettern as $v): ?><p class="hinweis hinweis-fehler mt-3 break-words">Unter den Kontakten gibt es schon „<?= e($v['name']) ?>“ mit der USt-ID <?= e($v['ust_id']) ?>. Ist es dieselbe Firma, lege keinen neuen Lieferanten an.</p><?php endforeach; ?>
                  <button class="btn btn-rand mt-3" name="aktion" value="lieferant_anlegen" formnovalidate data-bestaetigen="Lieferant „<?= e($neu['firmenname']) ?>“ mit diesen Angaben anlegen?">Lieferant anlegen</button>
                </div>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($schritt === 'eintragen' && $eintragbar): ?>
              <?php if ($lauf['datei'] !== null): ?><p class="mt-1 text-sm"><a class="inline-block py-2 underline underline-offset-2" href="<?= e(url('eingangsrechnungen/bearbeiten.php', ['datei' => $lauf['datei']['id']])) ?>">Mehrere Steuersätze? Hier erfassen</a></p><?php endif; ?>
              <div class="mt-3 grid gap-4 rounded-lg border border-linie bg-papier p-4 sm:grid-cols-6">
                <div class="sm:col-span-3"><?= $feld('rechnungsnummer', 'Rechnungsnr. des Lieferanten', 'maxlength="60"') ?></div>
                <div class="sm:col-span-3"><?= $feld('datum', 'Rechnungsdatum *', 'required', 'date') ?></div>
                <div class="sm:col-span-3"><?= $feld('faellig', 'Fällig am', '', 'date') ?></div>
                <div class="sm:col-span-3"><label class="label" for="wf-ust_satz">Umsatzsteuer</label><select class="select" id="wf-ust_satz" name="ust_satz"><?= optionen([19 => '19 %', 7 => '7 %', 0 => '0 %'], (int)($w['ust_satz'] !== '' ? $w['ust_satz'] : 19)) ?></select></div>
                <div class="sm:col-span-3"><?= $feld('netto', 'Netto in €', 'inputmode="decimal"') ?></div>
                <div class="sm:col-span-3"><?= $feld('brutto', 'Brutto in € (oder Netto genügt)', 'inputmode="decimal"') ?></div>
                <div class="sm:col-span-3"><?= $feld('skonto_prozent', 'Skonto in %', 'inputmode="decimal"') ?></div>
                <div class="sm:col-span-3"><?= $feld('skonto_tage', 'Skonto bei Zahlung binnen (Tage)', 'inputmode="numeric"') ?></div>
                <div class="sm:col-span-6"><?= $feld('iban', 'IBAN des Zahlungsempfängers', 'maxlength="42" autocomplete="off"') ?></div>
              </div>
              <p class="hilfe mt-2">Die Rechnung entsteht mit Status „Erfasst“ und bekommt automatisch eure nächste Nummer (ER-00001-Jahr). Dublette, Abweichung vom Angebot und Skonto prüft die Eingangsrechnung danach wie gewohnt.</p>
            <?php endif; ?>

            <?php if ($schritt === 'archiv' && $geplant && $belegt === 0): ?>
              <p class="mt-1 text-sm text-leise"><?= appAn('archiv') ? 'Die Datei wird beim Eintragen revisionssicher im Archiv abgelegt (Dokumentart Buchungsbeleg mit gesetzlicher Aufbewahrungsfrist).' : 'Wird übersprungen: Die App „Archiv“ ist für eure Organisation nicht freigeschaltet.' ?></p>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php if ($offen): ?>
      <div class="flex flex-wrap items-center justify-between gap-3 border-t border-linie px-5 py-4">
        <button form="wf-verwerfen" class="btn btn-geist" data-bestaetigen="Workflow verwerfen? <?= $belegt > 0 ? 'Rechnung und Datei bleiben.' : 'Die hochgeladene Datei wird gelöscht.' ?>">Verwerfen</button>
        <?php if ($eintragbar): ?>
        <button class="btn btn-primaer" name="aktion" value="ausfuehren" data-bestaetigen="<?= e($ausfuehrenFrage) ?>"><?= $lauf['status'] === 'fehler' ? 'Erneut versuchen' : 'Workflow ausführen' ?></button>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    </form>
    <form method="post" id="wf-verwerfen" hidden><?= csrfFeld() ?><input type="hidden" name="aktion" value="verwerfen"></form>
    <form method="post" id="wf-neu-auslesen" hidden><?= csrfFeld() ?><input type="hidden" name="aktion" value="neu_auslesen"></form>
  </section>

  <aside class="space-y-4">
    <section class="karte p-5">
      <p class="text-xs font-semibold uppercase tracking-wide text-leise">Auslöser</p>
      <p class="mt-1 text-sm text-tinte"><?= e(WorkflowRechnungHochladen::AUSLOESER) ?></p>
      <dl class="mt-4 space-y-2 text-sm">
        <?php if ($lauf['datei'] !== null): ?>
          <div class="flex justify-between gap-4"><dt class="text-leise">Datei</dt><dd class="min-w-0 break-words text-right"><a href="<?= e(url('eingangsrechnungen/datei.php', ['id' => $lauf['datei']['id']])) ?>"><?= e($lauf['datei']['name']) ?></a><br><span class="text-xs text-leise"><?= e(Archiv::groesseText($lauf['datei']['groesse'])) ?></span></dd></div>
        <?php else: ?>
          <div class="text-leise">Die hochgeladene Datei gibt es nicht mehr.</div>
        <?php endif; ?>
        <div class="flex justify-between gap-4 border-t border-linie pt-2"><dt class="text-leise">Ausgelöst</dt><dd class="text-right"><?= e(date('d.m.Y H:i', strtotime($lauf['ausgeloest_am']))) ?><?= $lauf['ausgeloest_name'] ? '<br><span class="text-xs text-leise">' . e($lauf['ausgeloest_name']) . '</span>' : '' ?></dd></div>
        <?php if ($lauf['ausgefuehrt_am']): ?><div class="flex justify-between gap-4"><dt class="text-leise">Ausgeführt</dt><dd class="text-right"><?= e(date('d.m.Y H:i', strtotime($lauf['ausgefuehrt_am']))) ?><?= $lauf['ausgefuehrt_name'] ? '<br><span class="text-xs text-leise">' . e($lauf['ausgefuehrt_name']) . '</span>' : '' ?></dd></div><?php endif; ?>
      </dl>
    </section>
    <?php if ($rechnung > 0): ?>
      <section class="karte p-5 text-sm">
        <p class="text-xs font-semibold uppercase tracking-wide text-leise">Eingangsrechnung</p>
        <p class="mt-1"><a href="<?= e(url('eingangsrechnungen/ansehen.php', ['id' => $rechnung])) ?>">Zur Eingangsrechnung</a></p>
      </section>
    <?php endif; ?>
  </aside>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
