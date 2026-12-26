<?php
// Kalender: Termin anlegen, ändern, löschen oder einen Serientag ausfallen lassen. Fremde freigegebene Termine nur lesen.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$termine = new Termine(db(), $ich['org_id'], (int)$ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin');
$id = (int)($_GET['id'] ?? 0) ?: null;
$tag = Termine::datum(is_string($_GET['datum'] ?? null) ? $_GET['datum'] : null);
try {
    $t = $id !== null ? $termine->laden($id) : null;
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
    umleiten('kalender/index.php');
}
$darf = $t === null || $termine->darfAendern($t);
$eigener = $t === null || (int)($t['benutzer_id'] ?? 0) === (int)$ich['benutzer_id'];
$ansicht = in_array($_GET['ansicht'] ?? '', ['woche', 'tag'], true) ? $_GET['ansicht'] : null;
$zurueck = static fn(string $datum): array => array_filter(['ansicht' => $ansicht, 'datum' => $datum]);
$fehler = '';

$zeit = is_string($_GET['zeit'] ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $_GET['zeit']) ? $_GET['zeit'] : '09:00';
if ($t === null) {
    $datum = ($tag ?? new DateTimeImmutable('today'))->format('Y-m-d');
    $beginn = new DateTimeImmutable("$datum $zeit");
    $w = ['titel' => '', 'ort' => '', 'notiz' => '', 'beginn_datum' => $datum, 'beginn_zeit' => $zeit, 'ende_datum' => $beginn->modify('+1 hour')->format('Y-m-d'),
        'ende_zeit' => $beginn->modify('+1 hour')->format('H:i'), 'ganztags' => '', 'serie' => '', 'serie_bis' => '', 'freigegeben' => '', 'erinnerung' => '',
        'kontakt_id' => (int)($_GET['kontakt'] ?? 0) ?: ''];
} else {
    $start = new DateTimeImmutable($t['start_am']);
    $ende = new DateTimeImmutable($t['ende_am']);
    $ganz = (int)$t['ganztags'] === 1;
    $w = ['titel' => $t['titel'], 'ort' => $t['ort'], 'notiz' => $t['notiz'], 'beginn_datum' => $start->format('Y-m-d'), 'beginn_zeit' => $ganz ? '09:00' : $start->format('H:i'),
        'ende_datum' => ($ganz ? $ende->modify('-1 day') : $ende)->format('Y-m-d'), 'ende_zeit' => $ganz ? '10:00' : $ende->format('H:i'), 'ganztags' => $ganz ? '1' : '',
        'serie' => $t['serie'], 'serie_bis' => (string)$t['serie_bis'], 'freigegeben' => (int)$t['freigegeben'] ? '1' : '', 'erinnerung' => $t['erinnerung'],
        'kontakt_id' => (string)$t['kontakt_id']];
}

if (istPost()) {
    csrfPruefen();
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'loeschen':
                $termine->loeschen((int)$id);
                flash('Termin gelöscht.');
                umleiten('kalender/index.php', $zurueck($w['beginn_datum']));
                // no break
            case 'ausfallen':
                $termine->ausfallen((int)$id, (string)($_POST['tag'] ?? ''));
                flash('Der Termin fällt an diesem Tag aus.');
                umleiten('kalender/index.php', $zurueck((string)$_POST['tag']));
                // no break
            default:
                foreach (array_keys($w) as $k) {
                    if ($k === 'kontakt_id' && !appAn('kontakte')) {
                        continue;
                    }
                    $w[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
                }
                $termine->speichern($id, $w);
                flash('Termin gespeichert.');
                umleiten('kalender/index.php', $zurueck($w['beginn_datum']));
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

// Ohne Recht auf „Kontakte“ keine Namensliste; eine vorhandene Verknüpfung bleibt erhalten
$mitKontakten = appAn('kontakte');
$auswahl = [];
if ($mitKontakten) {
    $kontakte = new Kontakte(db(), $ich['org_id']);
    $auswahl = $kontakte->auswahl();
    if ($w['kontakt_id'] !== '' && !isset($auswahl[(int)$w['kontakt_id']]) && ($alt = $kontakte->nachId((int)$w['kontakt_id']))) {
        $auswahl[(int)$w['kontakt_id']] = Kontakte::name($alt);
    }
}
// Der angeklickte Tag einer Serie (nur dann lässt er sich ausfallen lassen)
$serientag = $t !== null && $t['serie'] !== '' && $tag !== null
    && array_filter(Termine::vorkommen($t, $tag, $tag->modify('+1 day')), static fn(array $v): bool => $v[0]->format('Y-m-d') === $tag->format('Y-m-d')) !== [] ? $tag->format('Y-m-d') : null;

$titel = $t === null ? 'Neuer Termin' : ($darf ? 'Termin ändern' : 'Termin');
$app = 'kalender';
$zusatzSkripte = $darf ? ['js/kalender.js', 'js/spracheingabe.js'] : [];
require __DIR__ . '/../includes/kopf.php';
$feld = static fn(string $k): string => e((string)$w[$k]);
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if (!$darf): ?><div class="hinweis hinweis-info mb-5" role="status">Diesen freigegebenen Termin hat jemand anderes angelegt. Du kannst ihn lesen, aber nicht ändern.</div><?php endif; ?>
<?php $serienStart = $darf && $t !== null && $t['serie'] !== '' ? substr($t['start_am'], 0, 10) : null; ?>
<form method="post" class="karte"<?= $serienStart !== null ? ' data-serie-start="' . e($serienStart) . '"' : '' ?>>
  <?= csrfFeld() ?>
  <fieldset class="karte-inhalt grid gap-4 sm:grid-cols-4"<?= $darf ? '' : ' disabled' ?>>
    <?php if ($serienStart !== null): ?>
      <div class="hinweis hinweis-info sm:col-span-4">Änderungen gelten für die ganze Serie. Beginn und Ende zeigen den ersten Termin am <?= e(datumDe($serienStart)) ?>; ein neues Datum verschiebt die ganze Serie.</div>
    <?php endif; ?>
    <div class="sm:col-span-4"><label class="label" for="t-titel">Titel *</label><input class="input" id="t-titel" name="titel" data-sprache="text" maxlength="200" required value="<?= $feld('titel') ?>"<?= $t === null ? ' autofocus' : '' ?>></div>
    <label class="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm sm:col-span-4"><input type="checkbox" name="ganztags" value="1" class="size-4 accent-akzent" data-ganztags<?= $w['ganztags'] ? ' checked' : '' ?>> ganztägig</label>
    <div><label class="label" for="t-bd">Beginn am</label><input class="input" type="date" id="t-bd" name="beginn_datum" required value="<?= $feld('beginn_datum') ?>" data-beginn></div>
    <div data-uhrzeit><label class="label" for="t-bz">um</label><input class="input" type="time" id="t-bz" name="beginn_zeit" value="<?= $feld('beginn_zeit') ?>" data-beginn-zeit></div>
    <div><label class="label" for="t-ed">Ende am</label><input class="input" type="date" id="t-ed" name="ende_datum" value="<?= $feld('ende_datum') ?>" data-ende></div>
    <div data-uhrzeit><label class="label" for="t-ez">um</label><input class="input" type="time" id="t-ez" name="ende_zeit" value="<?= $feld('ende_zeit') ?>" data-ende-zeit></div>
    <div class="sm:col-span-2"><label class="label" for="t-serie">Wiederholung</label><select class="select" id="t-serie" name="serie"><?= optionen(Termine::SERIEN, $w['serie']) ?></select></div>
    <div class="sm:col-span-2"><label class="label" for="t-bis">Wiederholen bis (leer = ohne Ende)</label><input class="input" type="date" id="t-bis" name="serie_bis" value="<?= $feld('serie_bis') ?>"></div>
    <div class="sm:col-span-2"><label class="label" for="t-ort">Ort</label><input class="input" id="t-ort" name="ort" data-sprache="text" maxlength="200" value="<?= $feld('ort') ?>"></div>
    <?php if ($mitKontakten): ?>
      <div class="sm:col-span-2"><label class="label" for="t-kontakt">Kontakt</label><select class="select" id="t-kontakt" name="kontakt_id"><option value="">– ohne –</option><?= optionen($auswahl, $w['kontakt_id']) ?></select></div>
    <?php endif; ?>
    <div class="sm:col-span-4"><label class="label" for="t-notiz">Notiz</label><textarea class="textarea" id="t-notiz" name="notiz" data-sprache="brieftext" maxlength="5000" rows="4"><?= $feld('notiz') ?></textarea></div>
    <div class="sm:col-span-2"><label class="label" for="t-erinnerung">Erinnerung per E-Mail</label><select class="select" id="t-erinnerung" name="erinnerung" aria-describedby="t-erinnerung-hilfe"><?= optionen(Termine::ERINNERUNGEN, $w['erinnerung']) ?></select>
      <p class="hilfe" id="t-erinnerung-hilfe">Geht an die Person, die den Termin angelegt hat. Ganztägige Termine erinnern am Vortag um 9 Uhr.</p></div>
    <div class="sm:col-span-2 sm:self-center">
      <?php if ($eigener): ?>
        <label class="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm"><input type="checkbox" name="freigegeben" value="1" class="size-4 accent-akzent"<?= $w['freigegeben'] ? ' checked' : '' ?>> für die Organisation freigeben</label>
      <?php else: ?><p class="text-sm text-leise">Für die Organisation freigegeben.</p><?php endif; ?>
    </div>
  </fieldset>
  <div class="flex flex-col gap-2 border-t border-linie px-5 py-4 sm:flex-row sm:flex-wrap sm:items-center">
    <?php if ($darf): ?><button type="submit" name="aktion" value="speichern" class="btn btn-primaer h-11 sm:h-9">Speichern</button><?php endif; ?>
    <a class="btn btn-rand h-11 sm:h-9" href="<?= e(url('kalender/index.php', $zurueck($tag?->format('Y-m-d') ?? $w['beginn_datum']))) ?>"><?= $darf ? 'Abbrechen' : 'Zurück' ?></a>
    <?php if ($darf && $serientag !== null): ?>
      <input type="hidden" name="tag" value="<?= e($serientag) ?>">
      <button type="submit" name="aktion" value="ausfallen" class="btn btn-rand h-11 sm:h-9" formnovalidate>Nur am <?= e(datumDe($serientag)) ?> ausfallen lassen</button>
    <?php endif; ?>
    <?php if ($darf && $t !== null): ?>
      <button type="submit" name="aktion" value="loeschen" class="btn btn-gefahr h-11 sm:ml-auto sm:h-9" formnovalidate data-bestaetigen="<?= $t['serie'] !== '' ? 'Die ganze Serie löschen, auch vergangene Termine?' : 'Diesen Termin löschen?' ?>"><?= $t['serie'] !== '' ? 'Serie löschen' : 'Löschen' ?></button>
    <?php endif; ?>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
