<?php
// Werkzeuge → To-Do-Liste: private Aufgaben mit den Ansichten Liste, Eisenhower und Tagesplan (ALPEN); darüber der
// Pomodoro-Timer (assets/js/todos.js über todos/api.php).
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$projekteAn = appAn('projekte');
$todos = new Todos(db(), $ich['org_id'], $ich['benutzer_id'], $projekteAn);
$heute = date('Y-m-d');
$ansicht = in_array($_GET['ansicht'] ?? '', ['matrix', 'plan', 'papierkorb'], true) ? $_GET['ansicht'] : 'liste';
$tag = preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string)($_GET['tag'] ?? '')) && strtotime((string)$_GET['tag']) !== false ? (string)$_GET['tag'] : $heute;
$erledigte = $ansicht === 'liste' && !empty($_GET['erledigt']);
$hier = array_filter(['ansicht' => $ansicht === 'liste' ? null : $ansicht, 'erledigt' => $erledigte ? 1 : null, 'tag' => $ansicht === 'plan' && $tag !== $heute ? $tag : null]);

if (istPost()) {
    csrfPruefen();
    $ref = (string)($_POST['ref'] ?? '');
    $zurueck = $hier;
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'neu':
                $neu = $todos->anlegen(['titel' => $_POST['titel'] ?? '', 'faellig_am' => $_POST['faellig_am'] ?? '', 'wichtig' => !empty($_POST['wichtig'])]);
                if ($ansicht === 'plan') {
                    $todos->planen($neu, $tag);
                }
                break;
            case 'speichern':
                $todos->speichern($ref, ['wichtig' => !empty($_POST['wichtig'])] + array_filter(array_intersect_key($_POST, array_flip(['titel', 'notiz', 'faellig_am', 'dauer_min', 'wiederholung'])), 'is_string'));
                flash('Aufgabe gespeichert.');
                break;
            case 'erledigt':
            case 'offen':
                $todos->erledigen($ref, $_POST['aktion'] === 'erledigt');
                break;
            case 'quadrant':
                $todos->quadrant($ref, (int)($_POST['quadrant'] ?? 0));
                break;
            case 'planen':
                $todos->planen($ref, (string)($_POST['datum'] ?? '') ?: $heute);
                break;
            case 'ausplanen':
                $todos->planen($ref, null);
                break;
            case 'dauer':
                $todos->speichern($ref, ['dauer_min' => (string)($_POST['dauer_min'] ?? '')]);
                break;
            case 'hoch':
            case 'runter':
                $todos->verschieben($ref, $_POST['aktion'] === 'hoch' ? -1 : 1);
                break;
            case 'buchen':
                flash($todos->zeitBuchen($ref) . ' Minuten als Zeit im Projekt erfasst.');
                break;
            case 'einstellungen':
                $todos->einstellungenSpeichern($_POST);
                flash('Einstellungen gespeichert.');
                break;
            case 'loeschen':
                $todos->loeschen($ref);
                flash('Aufgabe in den Papierkorb gelegt. Dort bleibt sie ' . Todos::PAPIERKORB_TAGE . ' Tage.');
                break;
            case 'wiederherstellen':
                $todos->wiederherstellen($ref);
                flash('Aufgabe wiederhergestellt.');
                break;
            case 'endgueltig':
                $todos->endgueltigLoeschen($ref);
                flash('Aufgabe endgültig gelöscht.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        // Nach einem Fehler im Formular bleibt die Aufgabe geöffnet
        if (($_POST['aktion'] ?? '') === 'speichern') {
            $zurueck['id'] = $ref;
        }
    }
    umleiten('todos/index.php', $zurueck);
}

$todos->aufraeumen();
$offen = null;
if (isset($_GET['id'])) {
    try {
        $offen = $todos->laden((string)$_GET['id']);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        umleiten('todos/index.php', $hier);
    }
}
$einstellungen = $todos->einstellungen();
$timer = $todos->timer();
$zurWahl = $todos->liste();

$titel = 'To-Do-Liste';
$app = 'todos';
$zusatzSkripte = ['js/todos.js'];
require __DIR__ . '/../includes/kopf.php';

$hierUrl = static fn(array $mehr = []): string => url('todos/index.php', array_filter($mehr + $hier));
$symbol = static fn(string $pfad): string => '<svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $pfad . '"/></svg>';
/** Kleines Formular mit einem Knopf, das zur aktuellen Ansicht zurückführt. */
$knopf = static function (string $aktion, string $ref, string $inhalt, string $klasse, array $mehr = [], string $attribute = '') use ($hierUrl): string {
    $felder = '';
    foreach (['aktion' => $aktion, 'ref' => $ref] + $mehr as $name => $wert) {
        $felder .= '<input type="hidden" name="' . e($name) . '" value="' . e((string)$wert) . '">';
    }
    return '<form method="post" action="' . e($hierUrl()) . '">' . csrfFeld() . $felder . '<button type="submit" class="' . $klasse . '"' . $attribute . '>' . $inhalt . '</button></form>';
};
$minuten = static fn(int $m): string => $m >= 60 ? intdiv($m, 60) . ':' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT) . ' Std.' : $m . ' Min.';
/** Kopf einer Zeile: Abhaken, Titel (öffnet die Aufgabe) und Angaben. */
$zeile = static function (array $a) use ($knopf, $hierUrl, $symbol, $minuten): string {
    $haken = $knopf($a['erledigt'] ? 'offen' : 'erledigt', $a['ref'],
        '<span class="grid size-6 place-items-center rounded-full border-2 ' . ($a['erledigt'] ? 'border-akzent bg-akzent text-akzent-text' : 'border-leise/60 text-transparent group-hover:text-leise') . '">' . $symbol('m5 12 5 5 9-10') . '</span>',
        'group grid size-11 shrink-0 cursor-pointer place-items-center rounded-md', [], ' aria-label="' . e($a['titel'] . ($a['erledigt'] ? ' wieder öffnen' : ' erledigen')) . '"');
    $angaben = [];
    if ($a['faellig_am'] !== null) {
        $angaben[] = $a['faellig'] ? '<span class="badge badge-warn text-tinte">fällig ' . e(datumDe($a['faellig_am'])) . '</span>' : e(datumDe($a['faellig_am']));
    }
    if ($a['wichtig']) {
        $angaben[] = 'wichtig';
    }
    if ($a['projekt'] !== null) {
        $angaben[] = 'Projekt ' . e($a['projekt']);
    }
    if ($a['wiederholung'] !== '') {
        $angaben[] = e(Todos::WIEDERHOLUNGEN[$a['wiederholung']]);
    }
    if ($a['dauer_min'] !== null) {
        $angaben[] = e($minuten($a['dauer_min']));
    }
    if ($a['pomodoros'] > 0) {
        $angaben[] = $a['pomodoros'] . ' Pomodoro' . ($a['pomodoros'] === 1 ? '' : 's') . ' (' . e($minuten($a['minuten'])) . ')';
    }
    return $haken . '<div class="min-w-48 flex-1 py-1"><a class="block font-medium [overflow-wrap:anywhere] no-underline hover:underline ' . ($a['erledigt'] ? 'text-leise line-through' : 'text-tinte') . '" href="' . e($hierUrl(['id' => $a['ref']])) . '">' . e($a['titel']) . '</a>'
        . ($angaben !== [] ? '<span class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-leise">' . implode('', array_map(static fn(string $x): string => "<span>$x</span>", $angaben)) . '</span>' : '')
        . '</div>';
};
$schnell = static function (string $knopfText) use ($hierUrl): void { ?>
  <form method="post" action="<?= e($hierUrl()) ?>" class="flex flex-wrap items-end gap-2">
    <?= csrfFeld() ?><input type="hidden" name="aktion" value="neu">
    <div class="min-w-56 flex-1"><label class="label" for="neu-titel">Neue Aufgabe</label><input class="input" id="neu-titel" name="titel" maxlength="<?= Todos::MAX_TITEL ?>" required autocomplete="off" placeholder="Was ist zu tun?"></div>
    <div><label class="label" for="neu-faellig">Fällig am</label><input class="input" type="date" id="neu-faellig" name="faellig_am"></div>
    <label class="flex min-h-11 items-center gap-2 text-sm sm:min-h-10"><input type="checkbox" class="size-5" name="wichtig" value="1"> wichtig</label>
    <button type="submit" class="btn btn-primaer max-sm:min-h-11 max-sm:w-full sm:h-10"><?= e($knopfText) ?></button>
  </form>
<?php };
?>
<p class="mb-4 max-w-[62ch] text-sm text-leise text-pretty">Deine Aufgaben sieht nur du, auch kein Administrator eurer Organisation.<?= $projekteAn ? ' Projektaufgaben, für die du zuständig bist, stehen mit dabei.' : '' ?></p>

<section class="karte mb-5 p-4 sm:p-5" id="timer" aria-label="Pomodoro"
  data-bis="<?= e((string)($timer['bis'] ?? '')) ?>" data-rest="<?= (int)($timer['rest'] ?? 0) ?>" data-phase="<?= e((string)($timer['phase'] ?? 'arbeit')) ?>"
  data-minuten="<?= (int)($timer['minuten'] ?? $einstellungen['pomodoro']) ?>">
  <div class="flex flex-wrap items-end gap-x-6 gap-y-3">
    <div>
      <p class="text-sm text-leise" id="timer-phase"><?= e(Todos::PHASEN[$timer['phase'] ?? 'arbeit']) ?></p>
      <p class="font-kopf text-4xl font-semibold tabular-nums text-tinte" id="timer-zeit" role="timer"><?= sprintf('%02d:%02d', intdiv((int)($timer['rest'] ?? $einstellungen['pomodoro'] * 60), 60), (int)($timer['rest'] ?? $einstellungen['pomodoro'] * 60) % 60) ?></p>
    </div>
    <div class="min-w-56 flex-1">
      <label class="label" for="timer-aufgabe">Woran arbeitest du?</label>
      <select class="select" id="timer-aufgabe">
        <option value="">ohne Aufgabe</option>
        <?php foreach ($zurWahl as $a): ?><option value="<?= e($a['ref']) ?>"<?= ($timer['ref'] ?? '') === $a['ref'] ? ' selected' : '' ?>><?= e(kurz($a['titel'], 80)) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="flex flex-wrap gap-2">
      <button type="button" class="btn btn-primaer max-sm:min-h-11" data-timer="arbeit">Pomodoro starten</button>
      <button type="button" class="btn btn-rand max-sm:min-h-11" data-timer="pause">Pause</button>
      <button type="button" class="btn btn-rand max-sm:min-h-11" data-timer="lang">Lange Pause</button>
      <button type="button" class="btn btn-geist max-sm:min-h-11" data-timer="stop"<?= $timer === null ? ' hidden' : '' ?>>Abbrechen</button>
    </div>
  </div>
  <p class="mt-2 min-h-6 text-sm text-leise" id="timer-status" role="status"></p>
  <details class="text-sm" data-bleibt>
    <summary class="cursor-pointer text-leise hover:text-tinte">Zeiten einstellen</summary>
    <form method="post" action="<?= e($hierUrl()) ?>" class="mt-3 grid gap-3 sm:grid-cols-3 lg:grid-cols-[repeat(5,minmax(0,1fr))_auto] lg:items-end">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="einstellungen">
      <?php foreach ([['pomodoro', 'Pomodoro (Min.)', 1, 120], ['kurz', 'Kurze Pause (Min.)', 1, 60], ['lang', 'Lange Pause (Min.)', 1, 120], ['takt', 'Lange Pause nach', 2, 10]] as [$name, $text, $min, $max]): ?>
        <div><label class="label" for="e-<?= $name ?>"><?= $text ?></label><input class="input" type="number" id="e-<?= $name ?>" name="<?= $name ?>" min="<?= $min ?>" max="<?= $max ?>" required value="<?= (int)$einstellungen[$name] ?>"></div>
      <?php endforeach; ?>
      <div><label class="label" for="e-arbeit">Arbeitszeit (Std.)</label><input class="input" type="number" id="e-arbeit" name="arbeitsstunden" min="1" max="16" step="0.25" required value="<?= e((string)round($einstellungen['arbeitsminuten'] / 60, 2)) ?>"></div>
      <button type="submit" class="btn btn-rand max-sm:min-h-11 sm:h-10">Speichern</button>
    </form>
  </details>
</section>

<nav class="reiter mb-4" aria-label="Ansichten">
  <?php foreach (['liste' => 'Liste', 'matrix' => 'Eisenhower', 'plan' => 'Tagesplan', 'papierkorb' => 'Papierkorb'] as $k => $text): ?>
    <a class="max-sm:py-3" href="<?= e(url('todos/index.php', $k === 'liste' ? [] : ['ansicht' => $k])) ?>"<?= $ansicht === $k ? ' aria-current="page"' : '' ?>><?= $text ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($offen !== null && $offen['geloescht_am'] === null): $eigene = $offen['projekt'] === null; ?>
  <section class="karte mb-5 p-4 sm:p-5" aria-label="Aufgabe bearbeiten">
    <form method="post" action="<?= e($hierUrl()) ?>" class="grid gap-4 sm:grid-cols-4">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="speichern"><input type="hidden" name="ref" value="<?= e($offen['ref']) ?>">
      <?php if ($eigene): ?>
        <div class="sm:col-span-4"><label class="label" for="a-titel">Titel</label><input class="input" id="a-titel" name="titel" maxlength="<?= Todos::MAX_TITEL ?>" required value="<?= e($offen['titel']) ?>"></div>
        <div class="sm:col-span-4"><label class="label" for="a-notiz">Notiz</label><textarea class="textarea" id="a-notiz" name="notiz" rows="3" maxlength="<?= Todos::MAX_NOTIZ ?>"><?= "\n" . e($offen['notiz']) ?></textarea></div>
        <div><label class="label" for="a-faellig">Fällig am</label><input class="input" type="date" id="a-faellig" name="faellig_am" value="<?= e((string)$offen['faellig_am']) ?>"></div>
        <div><label class="label" for="a-wieder">Wiederholen</label><select class="select" id="a-wieder" name="wiederholung"><?= optionen(Todos::WIEDERHOLUNGEN, $offen['wiederholung']) ?></select></div>
      <?php else: ?>
        <p class="sm:col-span-4"><span class="block font-medium text-tinte [overflow-wrap:anywhere]"><?= e($offen['titel']) ?></span>
          <span class="text-sm text-leise">Projekt <?= e($offen['projekt']) ?><?= $offen['faellig_am'] !== null ? ', fällig ' . e(datumDe($offen['faellig_am'])) : '' ?>.
          <a href="<?= e(url('projekte/ansehen.php', ['id' => $offen['projekt_id']])) ?>">Titel und Fälligkeit änderst du im Projekt.</a></span></p>
      <?php endif; ?>
      <div><label class="label" for="a-dauer">Dauer (Minuten)</label><input class="input" type="number" id="a-dauer" name="dauer_min" min="5" max="720" step="5" value="<?= e((string)$offen['dauer_min']) ?>"></div>
      <label class="flex min-h-11 items-center gap-2 text-sm sm:self-end sm:min-h-10"><input type="checkbox" class="size-5" name="wichtig" value="1"<?= $offen['wichtig'] ? ' checked' : '' ?>> wichtig</label>
      <div class="flex flex-wrap gap-2 sm:col-span-4">
        <button type="submit" class="btn btn-primaer max-sm:min-h-11">Speichern</button>
        <a class="btn btn-geist max-sm:min-h-11" href="<?= e($hierUrl()) ?>">Schließen</a>
      </div>
    </form>
    <?php if ($eigene || $offen['minuten_offen'] > 0): ?>
      <div class="mt-4 flex flex-wrap gap-2 border-t border-linie pt-4">
        <?php if ($offen['minuten_offen'] > 0 && !$eigene): ?><?= $knopf('buchen', $offen['ref'], $offen['minuten_offen'] . ' Min. als Zeit im Projekt erfassen', 'btn btn-rand max-sm:min-h-11') ?><?php endif; ?>
        <?php if ($eigene): ?><?= $knopf('loeschen', $offen['ref'], 'In den Papierkorb', 'btn btn-geist max-sm:min-h-11') ?><?php endif; ?>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if ($ansicht === 'liste'): $liste = $erledigte ? $todos->liste(true) : $zurWahl; ?>
  <?php if (!$erledigte): ?><div class="karte mb-4 p-4 sm:p-5"><?php $schnell('Hinzufügen'); ?></div><?php endif; ?>
  <section class="karte" aria-label="<?= $erledigte ? 'Erledigte Aufgaben' : 'Offene Aufgaben' ?>">
    <?php if ($liste === []): ?>
      <p class="px-4 py-6 text-sm text-leise"><?= $erledigte ? 'Noch nichts erledigt.' : 'Keine offene Aufgabe. Trage oben die nächste ein.' ?></p>
    <?php else: ?>
      <ul class="divide-y divide-linie">
        <?php foreach ($liste as $a): ?>
          <li class="flex flex-wrap items-center gap-2 px-2 py-1.5 sm:px-3">
            <?= $zeile($a) ?>
            <?php if (!$a['erledigt'] && $a['geplant_am'] !== $heute): ?><?= $knopf('planen', $a['ref'], 'Heute einplanen', 'btn btn-rand btn-klein ml-auto max-sm:min-h-11', ['datum' => $heute]) ?><?php endif; ?>
            <?php if (!$a['erledigt'] && $a['geplant_am'] === $heute): ?><span class="badge ml-auto">heute geplant</span><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <div class="border-t border-linie p-3">
      <a class="btn btn-geist btn-klein max-sm:min-h-11" href="<?= e(url('todos/index.php', $erledigte ? [] : ['erledigt' => 1])) ?>"><?= $erledigte ? 'Zurück zu den offenen' : 'Erledigte ansehen' ?></a>
    </div>
  </section>

<?php elseif ($ansicht === 'matrix'): $felder = $todos->matrix(); ?>
  <p class="mb-3 max-w-[62ch] text-sm text-leise text-pretty">Ziehe eine Aufgabe in ein anderes Feld oder wähle das Feld aus. „Dringend“ ist, was bis übermorgen fällig ist, solange du es nicht verschiebst.</p>
  <form method="post" action="<?= e($hierUrl()) ?>" id="matrix-ziehen" hidden><?= csrfFeld() ?><input type="hidden" name="aktion" value="quadrant"><input type="hidden" name="ref"><input type="hidden" name="quadrant"></form>
  <div class="grid items-start gap-4 md:grid-cols-2">
    <?php foreach (Todos::QUADRANTEN as $q => [$name, $erklaerung]): ?>
      <section class="karte data-ziel:border-akzent data-ziel:bg-akzent-hauch" data-quadrant="<?= $q ?>" aria-labelledby="q<?= $q ?>">
        <div class="border-b border-linie px-4 py-3"><h2 class="karte-titel" id="q<?= $q ?>"><?= e($name) ?></h2><p class="text-xs text-leise"><?= e($erklaerung) ?></p></div>
        <?php if ($felder[$q] === []): ?>
          <p class="px-4 py-6 text-sm text-leise">Hier ist nichts.</p>
        <?php else: ?>
          <ul class="divide-y divide-linie">
            <?php foreach ($felder[$q] as $a): ?>
              <li class="flex cursor-grab flex-wrap items-center gap-2 px-2 py-1.5" draggable="true" data-ref="<?= e($a['ref']) ?>">
                <?= $zeile($a) ?>
                <form method="post" action="<?= e($hierUrl()) ?>" class="ml-auto">
                  <?= csrfFeld() ?><input type="hidden" name="aktion" value="quadrant"><input type="hidden" name="ref" value="<?= e($a['ref']) ?>">
                  <select class="select h-8 w-auto text-xs max-sm:h-11" name="quadrant" data-auto-absenden aria-label="<?= e($a['titel']) ?> verschieben nach">
                    <?= optionen(array_map(static fn(array $f): string => $f[0], Todos::QUADRANTEN), $q) ?>
                  </select>
                </form>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    <?php endforeach; ?>
  </div>

<?php elseif ($ansicht === 'plan'): $plan = $todos->plan($tag);
    $zuViel = $plan['verplant'] - $plan['grenze'];
    $anteil = min(100, (int)round($plan['verplant'] / max(1, $plan['arbeit']) * 100)); ?>
  <section class="karte mb-4 p-4 sm:p-5" aria-label="Pufferzeit">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <form method="get" class="flex items-end gap-2"><input type="hidden" name="ansicht" value="plan">
        <div><label class="label" for="tag">Plan für den</label><input class="input" type="date" id="tag" name="tag" value="<?= e($tag) ?>" data-auto-absenden></div>
      </form>
      <p class="text-sm text-leise"><?= $plan['erledigt'] ?> von <?= count($plan['plan']) ?> erledigt</p>
    </div>
    <div class="relative mt-4 h-3 rounded-full bg-linie" role="meter" aria-label="Verplante Zeit" aria-valuemin="0" aria-valuemax="<?= $plan['arbeit'] ?>" aria-valuenow="<?= min($plan['verplant'], $plan['arbeit']) ?>">
      <div class="h-3 rounded-full <?= $zuViel > 0 ? 'bg-minus' : 'bg-plus' ?>" style="width: <?= $anteil ?>%"></div>
      <span class="absolute -top-1 h-5 w-0.5 bg-tinte" style="left: <?= Todos::PUFFER_PROZENT ?>%" aria-hidden="true"></span>
    </div>
    <p class="mt-2 text-sm <?= $zuViel > 0 ? 'font-semibold text-minus' : 'text-text' ?>">
      <?= e($minuten($plan['verplant'])) ?> verplant, höchstens <?= e($minuten($plan['grenze'])) ?> empfohlen.
      <?= $zuViel > 0 ? e($minuten($zuViel)) . ' zu viel: Verschiebe oder kürze eine Aufgabe.' : 'Der Rest bleibt als Puffer.' ?>
    </p>
    <?php if ($plan['ohne_dauer'] > 0): ?><p class="hilfe"><?= $plan['ohne_dauer'] ?> Aufgabe<?= $plan['ohne_dauer'] === 1 ? '' : 'n' ?> ohne geschätzte Dauer: trage sie ein, sonst zählt sie nicht mit.</p><?php endif; ?>
  </section>

  <?php if ($tag === $heute && $plan['frueher'] !== []): ?>
    <section class="karte mb-4 border-warn/50" aria-labelledby="frueher">
      <div class="border-b border-linie px-4 py-3"><h2 class="karte-titel" id="frueher">Offen von früher</h2></div>
      <ul class="divide-y divide-linie">
        <?php foreach ($plan['frueher'] as $a): ?>
          <li class="flex flex-wrap items-center gap-2 px-2 py-1.5 sm:px-3">
            <?= $zeile($a) ?>
            <div class="ml-auto flex flex-wrap items-center gap-2">
              <?= $knopf('planen', $a['ref'], 'Heute übernehmen', 'btn btn-rand btn-klein max-sm:min-h-11', ['datum' => $heute]) ?>
              <form method="post" action="<?= e($hierUrl()) ?>" class="flex items-center gap-1">
                <?= csrfFeld() ?><input type="hidden" name="aktion" value="planen"><input type="hidden" name="ref" value="<?= e($a['ref']) ?>">
                <input class="input h-8 w-auto text-xs max-sm:h-11" type="date" name="datum" min="<?= $heute ?>" required aria-label="<?= e($a['titel']) ?> neu terminieren auf">
                <button type="submit" class="btn btn-geist btn-klein max-sm:min-h-11">Terminieren</button>
              </form>
              <?= $knopf('ausplanen', $a['ref'], 'Aus dem Plan', 'btn btn-geist btn-klein max-sm:min-h-11') ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>

  <section class="karte mb-4" aria-label="Geplante Aufgaben">
    <?php if ($plan['plan'] === []): ?>
      <p class="px-4 py-6 text-sm text-leise">Noch nichts geplant. Füge unten Aufgaben hinzu und schätze ihre Dauer.</p>
    <?php else: ?>
      <ol class="divide-y divide-linie">
        <?php foreach ($plan['plan'] as $i => $a): ?>
          <li class="flex flex-wrap items-center gap-2 px-2 py-1.5 sm:px-3">
            <?= $zeile($a) ?>
            <div class="ml-auto flex flex-wrap items-center gap-1">
              <form method="post" action="<?= e($hierUrl()) ?>" class="flex items-center gap-1">
                <?= csrfFeld() ?><input type="hidden" name="aktion" value="dauer"><input type="hidden" name="ref" value="<?= e($a['ref']) ?>">
                <input class="input h-8 w-20 text-xs max-sm:h-11" type="number" name="dauer_min" min="5" max="720" step="5" value="<?= e((string)$a['dauer_min']) ?>" placeholder="Min." aria-label="Dauer von <?= e($a['titel']) ?> in Minuten" data-auto-absenden>
              </form>
              <?php if (!$a['erledigt']): ?><button type="button" class="btn btn-rand btn-klein max-sm:min-h-11" data-pomodoro="<?= e($a['ref']) ?>">Pomodoro</button><?php endif; ?>
              <?= $knopf('hoch', $a['ref'], $symbol('m6 15 6-6 6 6'), 'btn btn-geist btn-klein max-sm:size-11', [], ' aria-label="' . e($a['titel']) . ' nach oben"' . ($i === 0 ? ' disabled' : '')) ?>
              <?= $knopf('runter', $a['ref'], $symbol('m6 9 6 6 6-6'), 'btn btn-geist btn-klein max-sm:size-11', [], ' aria-label="' . e($a['titel']) . ' nach unten"' . ($i === count($plan['plan']) - 1 ? ' disabled' : '')) ?>
              <?php if ($a['minuten_offen'] > 0 && $a['projekt'] !== null): ?><?= $knopf('buchen', $a['ref'], $a['minuten_offen'] . ' Min. buchen', 'btn btn-rand btn-klein max-sm:min-h-11') ?><?php endif; ?>
              <?= $knopf('ausplanen', $a['ref'], 'Entfernen', 'btn btn-geist btn-klein max-sm:min-h-11', [], ' aria-label="' . e($a['titel']) . ' aus dem Plan entfernen"') ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  </section>

  <div class="karte grid gap-4 p-4 sm:p-5">
    <?php if ($plan['frei'] !== []): ?>
      <form method="post" action="<?= e($hierUrl()) ?>" class="flex flex-wrap items-end gap-2">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="planen"><input type="hidden" name="datum" value="<?= e($tag) ?>">
        <div class="min-w-56 flex-1"><label class="label" for="plan-wahl">Vorhandene Aufgabe einplanen</label>
          <select class="select" id="plan-wahl" name="ref" required><option value="">bitte wählen</option>
            <?php foreach ($plan['frei'] as $a): ?><option value="<?= e($a['ref']) ?>"><?= e(kurz($a['titel'], 80) . ($a['faellig'] ? ' (fällig)' : '')) ?></option><?php endforeach; ?>
          </select></div>
        <button type="submit" class="btn btn-rand max-sm:min-h-11 sm:h-10">Einplanen</button>
      </form>
    <?php endif; ?>
    <?php $schnell('Anlegen und einplanen'); ?>
  </div>

<?php else: $weg = $todos->papierkorb(); ?>
  <section class="karte" aria-label="Papierkorb">
    <?php if ($weg === []): ?>
      <p class="px-4 py-6 text-sm text-leise">Der Papierkorb ist leer.</p>
    <?php else: ?>
      <ul class="divide-y divide-linie">
        <?php foreach ($weg as $a): ?>
          <li class="flex flex-wrap items-center gap-2 px-4 py-2">
            <span class="min-w-0 flex-1 [overflow-wrap:anywhere]"><?= e($a['titel']) ?><span class="block text-xs text-leise">Gelöscht am <?= e(datumDe($a['geloescht_am'])) ?></span></span>
            <?= $knopf('wiederherstellen', $a['ref'], 'Wiederherstellen', 'btn btn-rand btn-klein max-sm:min-h-11') ?>
            <?= $knopf('endgueltig', $a['ref'], 'Endgültig löschen', 'btn btn-gefahr btn-klein max-sm:min-h-11', [], ' data-bestaetigen="Diese Aufgabe endgültig löschen? Das lässt sich nicht rückgängig machen."') ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php'; ?>
