<?php
declare(strict_types=1);
// Darf ein Kontakt Werbung per E-Mail oder Telefon bekommen? Für einen oder mehrere Kontakte, mit Verlauf (nur Pilotbetriebe).
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
if (!Bestandskunden::pilot($ich['org'])) {
    umleiten('kontakte/index.php');
}
$kontakte = new Kontakte(db(), $ich['org_id']);
$ws = new Werbestatus(db(), $ich['org_id']);
$w = $_POST + $_GET;
$kanal = ($w['kanal'] ?? '') === 'telefon' ? 'telefon' : 'mail';
$auswahl = [];
foreach (array_slice(array_unique(array_map('intval', (array)($w['ids'] ?? []))), 0, Marketing::MAX_EMPFAENGER) as $id) {
    $k = $kontakte->nachId($id);
    if ($k !== null) {
        $auswahl[$id] = $k;
    }
}
$zurueck = fn(): string => ($w['zurueck'] ?? '') === 'vorschlaege' ? 'marketing/vorschlaege.php' : (count($auswahl) === 1 ? 'kontakte/ansehen.php' : 'kontakte/index.php');
$zurueckParameter = fn(): array => $zurueck() === 'kontakte/ansehen.php' ? ['id' => array_key_first($auswahl)] : [];
if (istPost()) {
    csrfPruefen();
}
if ($auswahl === []) {
    flash('Bitte mindestens einen Kontakt auswählen.', 'fehler');
    umleiten($zurueck());
}
$fehler = '';
if (istPost() && ($_POST['aktion'] ?? '') === 'speichern') {
    try {
        $erg = $ws->sammelSetzen(array_keys($auswahl), $kanal, $_POST, (int)$ich['benutzer_id']);
        if ($erg['gesetzt'] === 0) {
            throw new EingabeFehler(implode(' ', $erg['uebersprungen']));
        }
        flash($erg['gesetzt'] === 1 ? 'Werbestatus gespeichert.' : 'Werbestatus für ' . $erg['gesetzt'] . ' Kontakte gespeichert.');
        foreach ($erg['uebersprungen'] as $grund) {
            flash($grund, 'fehler');
        }
        umleiten($zurueck(), $zurueckParameter());
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$einer = count($auswahl) === 1 ? reset($auswahl) : null;
$verlauf = [];
if ($einer !== null) {
    foreach ($kanal === 'mail' ? ['E-Mail' => $einer['email']] : ['Telefon' => $einer['telefon'], 'Mobil' => $einer['mobil']] as $art => $adresse) {
        if (trim((string)$adresse) !== '') {
            $verlauf[] = [$art, (string)$adresse, $ws->status($kanal, (string)$adresse), $ws->verlauf($kanal, (string)$adresse)];
        }
    }
}
$status = (string)($_POST['status'] ?? '');
$nummern = array_filter(['telefon' => 'Telefon', 'mobil' => 'Mobil'], fn(string $f) => array_filter($auswahl, fn($k) => trim((string)$k[$f]) !== '') !== [], ARRAY_FILTER_USE_KEY);
$gewaehlteNummern = isset($_POST['aktion']) ? (array)($_POST['nummern'] ?? []) : (count($nummern) === 1 ? array_keys($nummern) : []);
$erklaerung = [
    'mail' => ['einwilligung' => 'Hat ausdrücklich zugestimmt.', 'bestandskunde' => 'Werbung ohne Einwilligung, nur wenn alle vier Voraussetzungen erfüllt sind (§ 7 Abs. 3 UWG).',
        'widersprochen' => 'Möchte keine Werbung. Die Adresse kommt auf die Sperrliste.', 'ungeklaert' => 'Nichts bekannt oder nicht mehr sicher.'],
    'telefon' => ['einwilligung' => 'Hat ausdrücklich zugestimmt. Bei Privatpersonen der einzige zulässige Weg.', 'mutmasslich' => 'Nur bei Geschäftskunden und mit Begründung.',
        'widersprochen' => 'Möchte keine Anrufe. Gilt für alle Nummern des Kontakts.', 'ungeklaert' => 'Nichts bekannt oder nicht mehr sicher.'],
][$kanal];

$titel = $einer !== null ? 'Werbestatus von ' . Kontakte::name($einer) : 'Werbestatus für ' . count($auswahl) . ' Kontakte';
$app = 'kontakte';
$versteckt = implode('', array_map(fn(int $id) => '<input type="hidden" name="ids[]" value="' . $id . '">', array_keys($auswahl))) . '<input type="hidden" name="zurueck" value="' . e((string)($w['zurueck'] ?? '')) . '">';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="reiter mb-5" aria-label="Kanal">
  <?= csrfFeld() ?><?= $versteckt ?>
  <?php foreach (Werbestatus::KANAELE as $schluessel => $name): ?>
    <button class="btn h-11 sm:h-9 <?= $schluessel === $kanal ? 'btn-rand' : 'btn-geist' ?>" name="kanal" value="<?= $schluessel ?>" <?= $schluessel === $kanal ? 'aria-current="true"' : '' ?>><?= e($name) ?></button>
  <?php endforeach; ?>
</form>
<div class="max-w-3xl space-y-6">
<form method="post" class="karte group/wahl">
  <?= csrfFeld() ?><?= $versteckt ?><input type="hidden" name="kanal" value="<?= $kanal ?>">
  <div class="karte-inhalt space-y-5">
    <fieldset>
      <legend class="label"><?= $kanal === 'mail' ? 'Dürfen wir Werbung per E-Mail schicken?' : 'Dürfen wir für Werbung anrufen?' ?></legend>
      <div class="divide-y divide-linie rounded-lg border border-linie">
        <?php foreach ($erklaerung as $schluessel => $text): ?>
          <label class="flex cursor-pointer items-start gap-3 px-4 py-3 text-sm">
            <input type="radio" class="mt-0.5 size-5 shrink-0 accent-akzent" name="status" value="<?= $schluessel ?>" required <?= $status === $schluessel ? 'checked' : '' ?>>
            <span><span class="block font-medium text-tinte"><?= e(mb_strtoupper(mb_substr(Werbestatus::STATUS[$schluessel], 0, 1)) . mb_substr(Werbestatus::STATUS[$schluessel], 1)) ?></span><span class="text-leise"><?= e($text) ?></span></span>
          </label>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <?php if ($kanal === 'mail'): ?>
    <fieldset class="hidden group-has-[[value=bestandskunde]:checked]/wahl:block">
      <legend class="label">Voraussetzungen, bitte einzeln bestätigen</legend>
      <?php foreach (Werbestatus::VORAUSSETZUNGEN as $schluessel => $text): ?>
        <label class="flex min-h-11 items-center gap-3 text-sm sm:min-h-9"><input type="checkbox" class="size-5 shrink-0 accent-akzent" name="bestaetigt[]" value="<?= $schluessel ?>" <?= in_array($schluessel, isset($_POST['aktion']) ? (array)($_POST['bestaetigt'] ?? []) : [], true) ? 'checked' : '' ?>> <?= e($text) ?></label>
      <?php endforeach; ?>
    </fieldset>
    <?php else: ?>
    <fieldset class="hidden group-has-[[value=einwilligung]:checked]/wahl:block group-has-[[value=mutmasslich]:checked]/wahl:block">
      <legend class="label">Für welche Nummer?</legend>
      <?php foreach ($nummern as $schluessel => $text): ?>
        <label class="flex min-h-11 items-center gap-3 text-sm sm:min-h-9"><input type="checkbox" class="size-5 shrink-0 accent-akzent" name="nummern[]" value="<?= $schluessel ?>" <?= in_array($schluessel, $gewaehlteNummern, true) ? 'checked' : '' ?>> <?= e($text . ($einer !== null ? ' ' . $einer[$schluessel] : '')) ?></label>
      <?php endforeach; ?>
    </fieldset>
    <div class="hidden group-has-[[value=mutmasslich]:checked]/wahl:block"><label class="label" for="f-begruendung">Begründung</label>
      <textarea class="textarea" id="f-begruendung" name="begruendung" maxlength="2000" placeholder="Warum ist anzunehmen, dass der Betrieb den Anruf wünscht?"><?= e((string)($_POST['begruendung'] ?? '')) ?></textarea></div>
    <?php endif; ?>
    <div class="grid gap-4 group-has-[[value=ungeklaert]:checked]/wahl:hidden sm:grid-cols-[minmax(0,1fr)_11rem]">
      <div><label class="label" for="f-quelle">Quelle</label><input class="input" id="f-quelle" name="quelle" maxlength="500" value="<?= e((string)($_POST['quelle'] ?? '')) ?>" placeholder="z. B. Auftragsformular vom 12.03.2025"></div>
      <div><label class="label" for="f-stand">Datum</label><input class="input" type="date" id="f-stand" name="stand_am" max="<?= date('Y-m-d') ?>" value="<?= e((string)($_POST['stand_am'] ?? '')) ?>"></div>
    </div>
    <?php if ($einer === null): ?>
    <div class="rounded-lg border border-linie px-4 py-3 text-sm">
      <p class="font-medium text-tinte">Die Angabe gilt für jeden dieser <?= count($auswahl) ?> Kontakte:</p>
      <p class="mt-1 text-text [overflow-wrap:anywhere]"><?= e(implode(', ', array_map(Kontakte::name(...), $auswahl))) ?></p>
    </div>
    <?php endif; ?>
  </div>
  <div class="flex flex-wrap justify-end gap-2 border-t border-linie px-5 py-4">
    <a class="btn btn-rand h-11 sm:h-9" href="<?= e(url($zurueck(), $zurueckParameter())) ?>">Abbrechen</a>
    <button class="btn btn-primaer h-11 sm:h-9" name="aktion" value="speichern">Werbestatus speichern</button>
  </div>
</form>
<?php foreach ($verlauf as [$art, $adresse, $aktuell, $eintraege]): ?>
  <section class="karte">
    <div class="karte-kopf flex-wrap"><h2 class="karte-titel [overflow-wrap:anywhere]"><?= e($art . ': ' . $adresse) ?></h2><?= werbestatusBadge($aktuell) ?></div>
    <ol class="divide-y divide-linie">
      <?php if ($eintraege === []): ?><li class="px-5 py-4 text-sm text-leise">Noch keine Einträge.</li><?php endif; ?>
      <?php foreach ($eintraege as $x): ?>
        <li class="px-5 py-3 text-sm">
          <p class="text-tinte"><span class="font-medium"><?= e(Werbestatus::STATUS[$x['status']]) ?></span><?= $x['stand_am'] ? ' seit ' . e(datumDe($x['stand_am'])) : '' ?><?= (string)$x['quelle'] !== '' ? ', ' . e($x['quelle']) : '' ?></p>
          <?php if ((string)$x['begruendung'] !== ''): ?><p class="mt-0.5 whitespace-pre-line text-text"><?= e($x['begruendung']) ?></p><?php endif; ?>
          <p class="mt-0.5 text-xs text-leise">Eingetragen am <?= e(date('d.m.Y H:i', strtotime((string)$x['erstellt_am']))) ?><?= $x['benutzer'] ? ' von ' . e($x['benutzer']) : '' ?></p>
        </li>
      <?php endforeach; ?>
    </ol>
  </section>
<?php endforeach; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
