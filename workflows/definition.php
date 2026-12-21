<?php
declare(strict_types=1);
// Editor einer eigenen Workflow-Definition (Administrator): Name, Bereich, Auslöser, Parameter, Schritte.
require __DIR__ . '/../includes/bootstrap.php';
$ich = adminPflicht();
$wd = new WorkflowDefinitionen(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$alt = $id > 0 ? $wd->nachId($id) : null;
if ($id > 0 && $alt === null) {
    http_response_code(404);
    exit('Workflow nicht gefunden.');
}
// Nur Auslöser anbieten, die im Paket der Organisation eintreten können
$imPaket = WorkflowKatalog::imPaket($ich['org']);
$ausloeserNamen = array_map(fn($a) => $a['name'], $imPaket);
$erstesAusloeser = (string)array_key_first($imPaket);

// Arbeitsstand: gespeicherte Definition, bzw. beim Absenden das Formular
$w = $alt !== null
    ? ['name' => $alt['name'], 'bereich' => $alt['bereich'], 'ausloeser' => $alt['ausloeser'], 'parameter' => $alt['parameter'], 'schritte' => $alt['schritte']]
    : ['name' => '', 'bereich' => '', 'ausloeser' => $erstesAusloeser, 'parameter' => [], 'schritte' => [['typ' => (string)array_key_first(WorkflowKatalog::SCHRITTE), 'text' => '']]];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    $w = [
        'name' => (string)($_POST['name'] ?? ''),
        'bereich' => (string)($_POST['bereich'] ?? ''),
        'ausloeser' => (string)($_POST['ausloeser'] ?? ''),
        'parameter' => array_map(fn($x) => is_string($x) ? $x : '', is_array($_POST['parameter'] ?? null) ? $_POST['parameter'] : []),
        'schritte' => [],
    ];
    // Eigener Auslöser: ein neu eingetippter Name hat Vorrang vor der Auswahl (Wert „manuell:<Name>“)
    $neuerAusloeser = trim((string)($_POST['ausloeser_neu'] ?? ''));
    if ($neuerAusloeser !== '' || str_starts_with($w['ausloeser'], 'manuell:')) {
        $w['parameter'] = ['name' => $neuerAusloeser !== '' ? $neuerAusloeser : substr($w['ausloeser'], strlen('manuell:'))];
        $w['ausloeser'] = 'manuell';
    }
    foreach (is_array($_POST['schritte'] ?? null) ? array_values($_POST['schritte']) : [] as $s) {
        if (is_array($s)) {
            $w['schritte'][] = array_map(fn($x) => is_string($x) ? $x : '', $s);
        }
    }
    if (WorkflowKatalog::ausloeser($w['ausloeser']) === null) {
        $w['ausloeser'] = $erstesAusloeser;
        $fehler = 'Der Auslöser war unbekannt; es wurde der erste Auslöser eingestellt. Bitte prüfen.';
    }
    // Stand noch die Vorauswahl des bisherigen Auslösers im Bereich, zieht sie mit dem neuen Auslöser mit
    $vorher = (string)($_POST['ausloeser_vorher'] ?? '');
    $vorgabe = WorkflowKatalog::ausloeser($w['ausloeser'])['bereiche'][0];
    if ($vorher !== $w['ausloeser'] && $w['ausloeser'] !== 'manuell' && $w['bereich'] === (WorkflowKatalog::ausloeser($vorher)['bereiche'][0] ?? null)) {
        $w['bereich'] = $vorgabe;
    }
    if ($w['bereich'] === '' || !empty(WorkflowKatalog::ausloeser($w['ausloeser'])['bereich_fest'])) {
        $w['bereich'] = $vorgabe;
    }
    // Knöpfe je Schritt tragen die Nummer im Wert: „hoch:2“
    [$aktion, $nrText] = array_pad(explode(':', (string)($_POST['aktion'] ?? ''), 2), 2, '-1');
    $nr = (int)$nrText;
    if ($aktion === 'schritt_plus') {
        $typ = (string)($_POST['neuer_typ'] ?? '');
        if (!isset(WorkflowKatalog::SCHRITTE[$typ])) {
            $fehler = 'Bitte einen Schritt-Typ wählen.';
        } elseif (count($w['schritte']) >= WorkflowDefinitionen::MAX_SCHRITTE) {
            $fehler = 'Ein Workflow kann höchstens ' . WorkflowDefinitionen::MAX_SCHRITTE . ' Schritte haben.';
        } else {
            $w['schritte'][] = ['typ' => $typ];
        }
    } elseif ($aktion === 'schritt_weg' && isset($w['schritte'][$nr])) {
        array_splice($w['schritte'], $nr, 1);
    } elseif (in_array($aktion, ['hoch', 'runter'], true) && isset($w['schritte'][$nr])) {
        $ziel = $aktion === 'hoch' ? $nr - 1 : $nr + 1;
        if (isset($w['schritte'][$ziel])) {
            [$w['schritte'][$nr], $w['schritte'][$ziel]] = [$w['schritte'][$ziel], $w['schritte'][$nr]];
        }
    } elseif ($aktion === 'speichern') {
        try {
            $neu = $wd->speichern($alt !== null ? $id : null, $w, $ich['benutzer']);
            if ($alt !== null && $alt['aktiv'] && $alt['ausloeser'] !== $w['ausloeser']) {
                $wd->aktivSetzen($neu, false, $ich['benutzer']);
                flash('Workflow gespeichert. Weil sich der Auslöser geändert hat, ist er ausgeschaltet – bitte unter „Definitionen“ wieder einschalten.', 'ok');
            } else {
                flash('Workflow gespeichert.' . ($alt === null ? ' Er ist noch ausgeschaltet – unter „Definitionen“ einschalten.' : ''));
            }
            umleiten('workflows/definitionen.php');
        } catch (EingabeFehler $ex) {
            $fehler = $ex->getMessage();
        }
    }
}

$a = WorkflowKatalog::ausloeser($w['ausloeser']);
$eigene = $wd->eigeneAusloeser();
$eigenerName = $w['ausloeser'] === 'manuell' ? (string)($w['parameter']['name'] ?? '') : '';
if ($eigenerName !== '' && !in_array($eigenerName, $eigene, true)) {
    $eigene[] = $eigenerName;
}
$gewaehlt = $w['ausloeser'] === 'manuell' ? 'manuell:' . $eigenerName : $w['ausloeser'];
$bereiche = WorkflowDefinitionen::bereichGruppen($ich['org']);
// Vorauswahl ohne passende App im Paket (eigener Auslöser im Verein: „CRM“): erster wählbarer Bereich
if ($w['bereich'] === '' || in_array($w['bereich'], Apps::paketOhne($ich['org']['paket'] ?? null), true)) {
    $w['bereich'] = in_array($a['bereiche'][0], Apps::paketOhne($ich['org']['paket'] ?? null), true)
        ? (string)array_key_first(array_merge([], ...array_values($bereiche))) : $a['bereiche'][0];
}
// Ein gespeicherter Auslöser außerhalb des Pakets (ältere Vorlage) bleibt sichtbar
if ($w['ausloeser'] !== 'manuell') {
    $ausloeserNamen[$w['ausloeser']] ??= $a['name'];
}
// Ein gespeicherter, nicht mehr freigeschalteter Bereich bleibt sichtbar, statt still durch einen anderen ersetzt zu werden
if (!in_array($w['bereich'], array_merge([], ...array_values(array_map('array_keys', $bereiche))), true)) {
    $bereiche['Nicht freigeschaltet'][$w['bereich']] = Apps::SCHALTBAR[$w['bereich']][0] ?? $w['bereich'];
}
if (!empty($a['bereich_fest'])) {
    $w['bereich'] = $a['bereiche'][0];
    $bereiche = ['Fest bei diesem Auslöser' => [$w['bereich'] => Apps::SCHALTBAR[$w['bereich']][0] ?? $w['bereich']]];
}
$platzhalter = WorkflowKatalog::platzhalter($a['bezug']);
// „Schritt hinzufügen“ bietet nur an, was zum Auslöser passt
$schrittNamen = array_map(fn($s) => $s['name'], array_filter(WorkflowKatalog::SCHRITTE, fn($typ) => WorkflowKatalog::passt($typ, $a), ARRAY_FILTER_USE_KEY));
$titel = $alt !== null ? 'Workflow bearbeiten' : 'Neuer Workflow';
$app = 'workflows';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('workflows/definitionen.php')) . '">Zurück zu den Definitionen</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <button class="sr-only" tabindex="-1" aria-hidden="true" name="aktion" value="neuladen">Übernehmen</button>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <div class="sm:col-span-6"><label class="label" for="f-name">Name *</label><input class="input" id="f-name" name="name" value="<?= e($w['name']) ?>" maxlength="<?= WorkflowDefinitionen::MAX_NAME ?>" required placeholder="z. B. Mahnhinweis bei überfälliger Rechnung"></div>
    <input type="hidden" name="ausloeser_vorher" value="<?= e($w['ausloeser']) ?>">
    <div class="sm:col-span-4"><label class="label" for="f-ausloeser">Auslöser *</label><select class="select" id="f-ausloeser" name="ausloeser">
        <optgroup label="Eingebaut"><?= optionen($ausloeserNamen, $gewaehlt) ?></optgroup>
        <?php if ($eigene !== []): ?><optgroup label="Eigene (Start per Knopf)"><?= optionen(array_combine(array_map(fn($n) => 'manuell:' . $n, $eigene), $eigene), $gewaehlt) ?></optgroup><?php endif; ?>
      </select>
      <p class="hilfe"><?= ['zeit' => 'Zeitgesteuert – wird vom täglichen Cron-Skript geprüft.', 'ereignis' => 'Ereignis – startet sofort, wenn es eintritt.', 'manuell' => 'Eigener Auslöser – ihr startet den Workflow mit „Jetzt starten“.'][$a['art']] ?> Nach einem Wechsel „Auslöser übernehmen“ klicken, damit Parameter und Platzhalter passen.</p></div>
    <div class="sm:col-span-2"><label class="label" for="f-bereich">Bereich *</label><select class="select" id="f-bereich" name="bereich">
        <?php foreach ($bereiche as $kategorie => $apps): ?><optgroup label="<?= e($kategorie) ?>"><?= optionen($apps, $w['bereich']) ?></optgroup><?php endforeach; ?>
      </select>
      <p class="hilfe"><?= !empty($a['nur_admin']) ? 'Wer die Läufe sieht: nur Administratoren.' : 'Wer die Läufe sieht: Benutzer mit dieser App.' ?></p></div>
    <div class="sm:col-span-6"><label class="label" for="f-ausloeser-neu">Neuen Auslöser anlegen</label>
      <input class="input" id="f-ausloeser-neu" name="ausloeser_neu" maxlength="<?= WorkflowKatalog::MAX_AUSLOESERNAME ?>" placeholder="z. B. Neue Eingangsrechnung liegt vor">
      <p class="hilfe">Eigenen Namen eintragen und „Auslöser übernehmen“ klicken. Er ersetzt die Auswahl oben; gestartet wird ein solcher Workflow per Knopf.</p></div>
    <div class="sm:col-span-6"><button class="btn btn-rand btn-klein" name="aktion" value="neuladen">Auslöser übernehmen</button></div>
    <?php foreach ($a['parameter'] as $pname => [$standard, $min, $max]): ?>
      <div class="sm:col-span-3"><label class="label" for="f-p-<?= e($pname) ?>"><?= e($a['parameter_namen'][$pname] ?? WorkflowKatalog::PARAMETER_NAMEN[$pname] ?? $pname) ?> (<?= $min ?>–<?= $max ?>)</label>
        <input class="input" id="f-p-<?= e($pname) ?>" name="parameter[<?= e($pname) ?>]" inputmode="numeric" value="<?= e((string)($w['parameter'][$pname] ?? $standard)) ?>"></div>
    <?php endforeach; ?>
  </div>

  <div class="border-t border-linie px-5 py-4">
    <h2 class="karte-titel">Schritte</h2>
    <p class="hilfe">Erlaubte Platzhalter für „<?= e($a['name']) ?>“:
      <?php foreach ($platzhalter as $ph => $text): ?><code class="mr-1"><?= e($ph) ?></code><span class="mr-3"><?= e($text) ?></span> <?php endforeach; ?></p>
    <ol class="mt-4 space-y-4">
      <?php foreach ($w['schritte'] as $i => $s): $typ = (string)($s['typ'] ?? ''); $k = (WorkflowKatalog::SCHRITTE[$typ] ?? ['name' => $typ, 'felder' => []]) + ['labels' => [], 'max' => [], 'arten' => [], 'hilfe' => []]; $freie = WorkflowKatalog::optionaleFelder($typ, $a); $last = $i === count($w['schritte']) - 1; ?>
        <li class="rounded-lg border border-linie bg-papier p-4">
          <input type="hidden" name="schritte[<?= $i ?>][typ]" value="<?= e($typ) ?>">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-text text-sm font-semibold text-tinte"><?= $i + 1 ?>. <?= e($k['name']) ?></h3>
            <span class="flex gap-1">
              <button class="btn btn-rand btn-klein" name="aktion" value="hoch:<?= $i ?>" <?= $i === 0 ? 'disabled' : '' ?> aria-label="Schritt <?= $i + 1 ?> nach oben">Auf</button>
              <button class="btn btn-rand btn-klein" name="aktion" value="runter:<?= $i ?>" <?= $last ? 'disabled' : '' ?> aria-label="Schritt <?= $i + 1 ?> nach unten">Ab</button>
              <button class="btn btn-gefahr btn-klein" name="aktion" value="schritt_weg:<?= $i ?>" aria-label="Schritt <?= $i + 1 ?> entfernen">Entfernen</button>
            </span>
          </div>
          <?php if (($k['felder'] ?? []) === [] && !empty($k['beschreibung'])): ?><p class="hilfe mt-3"><?= e($k['beschreibung']) ?></p><?php endif; ?>
          <?php foreach ($k['felder'] as $feld): $fid = 'f-s' . $i . '-' . $feld; $fname = 'schritte[' . $i . '][' . $feld . ']'; $wert = (string)($s[$feld] ?? ''); $label = $k['labels'][$feld] ?? $feld; $max = $k['max'][$feld] ?? WorkflowDefinitionen::MAX_TEXT; $art = $k['arten'][$feld] ?? null; $frei = in_array($feld, $freie, true); ?>
            <div class="mt-3"><label class="label" for="<?= e($fid) ?>"><?= e($label) ?><?= $art === 'tage' ? ' (0–' . WorkflowKatalog::MAX_TAGE . ')' : '' ?><?= $frei ? '' : ' *' ?></label>
              <?php if (in_array($art, ['projekt', 'benutzer', 'prioritaet', 'ust'], true)):
                  if ($art === 'ust' && $wert === '') {
                      $wert = (string)Rechnungen::SAETZE[0];
                  }
                  $auswahl = match ($art) {
                      'ust' => array_combine(Rechnungen::SAETZE, array_map(fn($satz) => $satz . ' %', Rechnungen::SAETZE)),
                      'projekt' => $wd->projektOptionen((int)$wert),
                      'benutzer' => $wd->benutzerOptionen((int)$wert, $frei ? 'Wer ausführt' : 'Person wählen …', WorkflowKatalog::nurAdmins($typ, $feld, $a)),
                      'prioritaet' => ['' => $frei ? 'Standard (Normal)' : 'Priorität wählen …'] + Projekte::PRIORITAETEN,
                  }; ?>
                <select class="select" id="<?= e($fid) ?>" name="<?= e($fname) ?>"><?= optionen($auswahl, $wert) ?></select>
              <?php elseif ($art === 'tage'): ?>
                <input class="input" id="<?= e($fid) ?>" name="<?= e($fname) ?>" value="<?= e($wert) ?>" inputmode="numeric" maxlength="3">
              <?php elseif ($art === 'betrag'): ?>
                <input class="input zahl text-left" id="<?= e($fid) ?>" name="<?= e($fname) ?>" value="<?= e($wert) ?>" inputmode="decimal" maxlength="20" placeholder="0,00">
                <?php if ($frei): ?><p class="hilfe">Leer = Wert der Verkaufschance.</p><?php endif; ?>
              <?php elseif ($art === null && $max > 200): ?>
                <textarea class="textarea min-h-24" id="<?= e($fid) ?>" name="<?= e($fname) ?>" maxlength="<?= $max ?>"><?= e($wert) ?></textarea>
              <?php else: ?>
                <input class="input" id="<?= e($fid) ?>" name="<?= e($fname) ?>" value="<?= e($wert) ?>" maxlength="<?= $max ?>">
              <?php endif; ?>
              <?php if (isset($k['hilfe'][$feld])): ?><p class="hilfe"><?= e($k['hilfe'][$feld]) ?></p><?php endif; ?>
              <?php if ($wert !== '' && $art === null): ?><p class="hilfe">Vorschau: <?= e(WorkflowKatalog::einsetzen($wert, array_map(fn($l) => '‹' . $l . '›', $platzhalter))) ?></p><?php endif; ?></div>
          <?php endforeach; ?>
        </li>
      <?php endforeach; ?>
    </ol>
    <div class="mt-4 flex flex-wrap items-end gap-2">
      <div><label class="label" for="f-neu">Schritt hinzufügen</label><select class="select" id="f-neu" name="neuer_typ"><?= optionen($schrittNamen, '') ?></select></div>
      <button class="btn btn-rand" name="aktion" value="schritt_plus">Hinzufügen</button>
    </div>
    <?php if (!empty($a['nur_admin'])): ?><div class="hinweis hinweis-info mt-4">Läufe dieses Auslösers sehen nur Administratoren. Achtung: „Aufgabe anlegen“ macht den Namen für alle sichtbar, die das Projekt sehen.</div><?php endif; ?>
  </div>
  <div class="flex justify-end gap-3 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e(url('workflows/definitionen.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer" name="aktion" value="speichern">Speichern</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
