<?php
declare(strict_types=1);
// Bestandskunden ohne aktuellen Auftrag: auswählen, klären, Anlass wählen und daraus eine Kampagne anlegen (nur Pilotbetriebe).
require __DIR__ . '/_marketing.php';
if (!Bestandskunden::pilot($ich['org'])) {
    umleiten('marketing/index.php');
}
$bk = new Bestandskunden(db(), $ich['org_id']);
$heute = date('Y-m-d');
$monate = (int)($_POST['monate'] ?? $_GET['monate'] ?? $bk->monateVorgabe());
$fehler = '';

if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['ueberspringen'])) {
            $bk->ueberspringen([(int)$_POST['ueberspringen']], (int)$ich['benutzer_id'], $heute);
            flash('Übersprungen. In den nächsten ' . Bestandskunden::PAUSE_MONATE . ' Monaten kommt für diesen Kunden kein Vorschlag.');
            umleiten('marketing/vorschlaege.php', ['monate' => $monate]);
        }
        switch ((string)($_POST['aktion'] ?? '')) {
            case 'annehmen':
                $empfaenger = (array)($_POST['empfaenger'] ?? []);
                $auswahl = [];
                foreach (array_map('intval', (array)($_POST['kunden'] ?? [])) as $kunde) {
                    $auswahl[$kunde] = (int)($empfaenger[$kunde] ?? 0);
                }
                $id = $bk->annehmen($auswahl, (string)($_POST['anlass'] ?? ''), (string)($_POST['anlass_text'] ?? ''), $monate, (int)$ich['benutzer_id'], $heute);
                flash('Die Kampagne ist angelegt. Jetzt die Entwürfe erstellen und prüfen, gesendet wird erst nach deiner Freigabe.');
                umleiten('marketing/kampagne.php', ['id' => $id]);
            case 'datum':
                $kontakte = new Kontakte(db(), $ich['org_id']);
                $daten = array_filter(array_map(fn($d) => trim((string)$d), (array)($_POST['datum'] ?? [])), fn(string $d) => $d !== '');
                foreach ($daten as $kunde => $datum) {
                    $k = $kontakte->nachId((int)$kunde) ?? throw new EingabeFehler('Kontakt nicht gefunden.');
                    try {
                        Kontakte::auftragsdatum($datum);
                    } catch (EingabeFehler $ex) {
                        throw new EingabeFehler(Kontakte::name($k) . ': ' . $ex->getMessage());
                    }
                }
                if ($daten === []) {
                    throw new EingabeFehler('Bitte mindestens ein Datum eintragen.');
                }
                foreach ($daten as $kunde => $datum) {
                    $kontakte->auftragVermerken((int)$kunde, $datum);
                }
                flash(count($daten) === 1 ? '1 Datum gespeichert.' : count($daten) . ' Daten gespeichert.');
                umleiten('marketing/vorschlaege.php', ['monate' => $monate]);
            default:
                throw new EingabeFehler('Unbekannte Aktion.');
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

try {
    $treffer = $bk->treffer($monate, $heute);
} catch (EingabeFehler $ex) {
    $fehler = $ex->getMessage();
    $monate = $bk->monateVorgabe();
    $treffer = $bk->treffer($monate, $heute);
}
['moeglich' => $moeglich, 'klaeren' => $klaeren, 'datum_fehlt' => $ohneDatum] = $treffer;
$anlaesse = MarketingAnlaesse::fuer((string)$ich['org']['branche'], (int)date('n'));
// Nach einem Fehler bleiben die Eingaben stehen, sonst sind alle möglichen Kunden vorgewählt
$gesendet = ($_POST['aktion'] ?? '') === 'annehmen';
$gewaehlt = $gesendet ? array_map('intval', (array)($_POST['kunden'] ?? [])) : array_slice(array_column($moeglich, 'kunde_id'), 0, Marketing::MAX_EMPFAENGER);
$anlassWahl = $gesendet && isset($anlaesse[$_POST['anlass'] ?? '']) ? (string)$_POST['anlass'] : (string)array_key_first($anlaesse);

$titel = 'Bestandskunden ansprechen';
$unter = 'vorschlaege';
$zusatzSkripte = ['js/marketing.js'];
require __DIR__ . '/../includes/kopf.php';
$ueberspringen = fn(array $t) => '<button class="btn btn-geist btn-klein h-11 sm:h-8" name="ueberspringen" value="' . (int)$t['kunde_id'] . '" formnovalidate aria-label="' . e($t['name']) . ' überspringen">Überspringen</button>';
$kundeLink = fn(array $t) => '<a class="font-medium text-tinte no-underline hover:underline [overflow-wrap:anywhere]" href="' . e(url('kontakte/ansehen.php', ['id' => $t['kunde_id']])) . '">' . e($t['name']) . '</a>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="get" class="mb-6 flex flex-wrap items-end gap-3">
  <div><label class="label" for="f-monate">Monate ohne Auftrag</label><input class="input w-36" type="number" id="f-monate" name="monate" min="<?= Bestandskunden::MONATE_MIN ?>" max="<?= Bestandskunden::MONATE_MAX ?>" value="<?= $monate ?>" required></div>
  <button class="btn btn-rand h-10">Vorschläge suchen</button>
</form>

<?php if ($moeglich === [] && $klaeren === [] && $ohneDatum === []): ?>
  <div class="leer">Alle Kunden hatten in den letzten <?= $monate ?> Monaten einen Auftrag oder sind ausgeschlossen, zum Beispiel wegen einer offenen Verkaufschance oder einer überfälligen Rechnung.</div>
<?php endif; ?>

<div class="max-w-5xl space-y-6">
<?php if ($moeglich !== []): ?>
<form method="post" class="karte" aria-labelledby="t-moeglich">
  <?php // Erster Knopf im Formular: Die Eingabetaste legt die Kampagne an und überspringt nicht den ersten Kunden ?>
  <button class="sr-only" name="aktion" value="annehmen" tabindex="-1" aria-hidden="true">Kampagne anlegen</button>
  <?= csrfFeld() ?><input type="hidden" name="monate" value="<?= $monate ?>">
  <div class="karte-kopf flex-wrap">
    <h2 class="karte-titel" id="t-moeglich">Anschreiben möglich <span class="font-normal text-leise">(<?= count($moeglich) ?>)</span></h2>
    <button type="button" class="btn btn-rand btn-klein" data-alle-markieren="kunden[]">Alle markieren</button>
  </div>
  <ul class="divide-y divide-linie">
    <?php foreach ($moeglich as $t): $kid = (int)$t['kunde_id']; ?>
      <li class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-2 px-5 py-3 sm:grid-cols-[auto_minmax(0,1fr)_minmax(0,18rem)_auto]">
        <input type="checkbox" class="size-5 accent-akzent" name="kunden[]" value="<?= $kid ?>" aria-label="<?= e($t['name']) ?> auswählen" <?= in_array($kid, $gewaehlt, true) ? 'checked' : '' ?>>
        <div class="min-w-0 text-sm"><?= $kundeLink($t) ?><p class="text-leise"><?= e($t['grund']) ?></p></div>
        <div class="col-start-2 min-w-0 text-sm sm:col-start-auto">
          <?php if (count($t['personen']) > 1): ?>
            <select class="select" name="empfaenger[<?= $kid ?>]" aria-label="Empfänger bei <?= e($t['name']) ?>"><?= optionen($t['personen'], $gesendet ? (int)($_POST['empfaenger'][$kid] ?? $t['empfaenger_id']) : $t['empfaenger_id']) ?></select>
          <?php else: ?>
            <input type="hidden" name="empfaenger[<?= $kid ?>]" value="<?= (int)$t['empfaenger_id'] ?>"><span class="text-text [overflow-wrap:anywhere]"><?= e($t['email']) ?></span>
          <?php endif; ?>
        </div>
        <div class="col-start-2 -ml-3 sm:col-start-auto sm:ml-0"><?= $ueberspringen($t) ?></div>
      </li>
    <?php endforeach; ?>
  </ul>
  <fieldset class="border-t border-linie px-5 pt-5 pb-2">
    <legend class="sr-only">Anlass</legend>
    <h3 class="font-kopf text-base font-semibold text-tinte" aria-hidden="true">Anlass der Mail</h3>
    <p class="mt-1 max-w-[62ch] text-sm text-leise">Der Text ist die Grundlage für die Entwürfe. Du kannst ihn danach in der Kampagne ändern.</p>
    <div class="mt-3 divide-y divide-linie rounded-lg border border-linie">
      <?php foreach ($anlaesse as $schluessel => $a): ?>
        <div class="group px-4">
          <label class="flex min-h-11 cursor-pointer items-center gap-3 py-2 text-sm">
            <input type="radio" class="size-5 shrink-0 accent-akzent" name="anlass" value="<?= e($schluessel) ?>" <?= $schluessel === $anlassWahl ? 'checked' : '' ?>>
            <span class="min-w-0 flex-1 font-medium text-tinte"><?= e($a['name']) ?></span>
            <?= !$a['passend'] ? '<span class="text-xs text-leise">andere Jahreszeit</span>' : '' ?>
          </label>
          <div class="hidden pb-4 pl-8 group-has-checked:block">
            <?php if ($schluessel === 'neutral'): ?>
              <label class="label" for="f-anlass">Womit meldet ihr euch? (ein Satz)</label>
              <input class="input mb-3" id="f-anlass" name="anlass_text" maxlength="500" value="<?= e((string)($_POST['anlass_text'] ?? '')) ?>" placeholder="z. B. Wir bieten jetzt auch Solaranlagen an.">
            <?php endif; ?>
            <p class="text-sm font-medium text-tinte"><?= e($a['betreff']) ?></p>
            <p class="mt-1 max-w-[62ch] whitespace-pre-line text-sm text-text"><?= e(strtr($a['text'], [MarketingAnlaesse::LUECKE => '… (euer Satz)', '{anrede}' => 'Sehr geehrte Frau Beispiel'])) ?></p>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </fieldset>
  <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
    <p class="text-sm text-leise">Dabei wird noch nichts gesendet.</p>
    <button class="btn btn-primaer h-11 sm:h-9" name="aktion" value="annehmen">Kampagne anlegen</button>
  </div>
</form>
<?php endif; ?>

<?php if ($klaeren !== []): $mitMail = array_filter($klaeren, fn($t) => $t['empfaenger_id'] !== null); ?>
<form method="post" class="karte" aria-labelledby="t-klaeren">
  <button class="sr-only" formaction="<?= e(url('kontakte/werbestatus.php')) ?>" tabindex="-1" aria-hidden="true">Klären</button>
  <?= csrfFeld() ?><input type="hidden" name="monate" value="<?= $monate ?>"><input type="hidden" name="kanal" value="mail"><input type="hidden" name="zurueck" value="vorschlaege">
  <div class="karte-kopf flex-wrap">
    <h2 class="karte-titel" id="t-klaeren">Erst klären <span class="font-normal text-leise">(<?= count($klaeren) ?>)</span></h2>
    <?php if (count($mitMail) > 1): ?><button type="button" class="btn btn-rand btn-klein" data-alle-markieren="ids[]">Alle markieren</button><?php endif; ?>
  </div>
  <ul class="divide-y divide-linie">
    <?php foreach ($klaeren as $t): ?>
      <li class="grid grid-cols-[2.25rem_minmax(0,1fr)] items-center gap-x-3 gap-y-1 px-5 py-3 text-sm sm:grid-cols-[2.25rem_minmax(0,1fr)_auto]">
        <?php if ($t['empfaenger_id'] !== null): ?><input type="checkbox" class="size-5 accent-akzent" name="ids[]" value="<?= (int)$t['empfaenger_id'] ?>" aria-label="<?= e($t['name']) ?> auswählen"><?php else: ?><span></span><?php endif; ?>
        <div class="min-w-0"><?= $kundeLink($t) ?><p class="text-leise"><?= e($t['grund']) ?>, letzter Auftrag <?= e(datumDe($t['letzter'])) ?><?= $t['email'] !== '' ? '<span class="block [overflow-wrap:anywhere]">' . e($t['email']) . '</span>' : '' ?></p></div>
        <div class="col-start-2 -ml-3 flex flex-wrap sm:col-start-auto sm:ml-0"><?php if ($t['empfaenger_id'] === null): ?><a class="btn btn-geist btn-klein h-11 sm:h-8" href="<?= e(url('kontakte/bearbeiten.php', ['id' => $t['kunde_id']])) ?>">E-Mail eintragen</a><?php endif; ?><?= $ueberspringen($t) ?></div>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php if ($mitMail !== []): ?>
  <div class="flex flex-wrap items-center justify-between gap-3 border-t border-linie px-5 py-4">
    <p class="max-w-[62ch] text-sm text-leise">Werbung per E-Mail braucht eine Einwilligung oder die Ausnahme für Bestandskunden.</p>
    <button class="btn btn-rand h-11 sm:h-9" formaction="<?= e(url('kontakte/werbestatus.php')) ?>">Werbestatus der Auswahl klären</button>
  </div>
  <?php endif; ?>
</form>
<?php endif; ?>

<?php if ($ohneDatum !== []): ?>
<form method="post" class="karte" aria-labelledby="t-datum">
  <button class="sr-only" name="aktion" value="datum" tabindex="-1" aria-hidden="true">Daten speichern</button>
  <?= csrfFeld() ?><input type="hidden" name="monate" value="<?= $monate ?>">
  <div class="karte-kopf"><h2 class="karte-titel" id="t-datum">Datum fehlt <span class="font-normal text-leise">(<?= count($ohneDatum) ?>)</span></h2></div>
  <p class="max-w-[62ch] px-5 pt-4 text-sm text-leise">Zu diesen Kunden gibt es in der Suite keine Rechnung. Trage ein, wann sie zuletzt beauftragt haben, dann werden sie bei der Suche berücksichtigt.</p>
  <ul class="mt-2 divide-y divide-linie">
    <?php foreach ($ohneDatum as $t): ?>
      <li class="grid items-center gap-x-3 gap-y-2 px-5 py-3 text-sm sm:grid-cols-[minmax(0,1fr)_11rem_auto]">
        <div class="min-w-0"><?= $kundeLink($t) ?></div>
        <input type="date" class="input" name="datum[<?= (int)$t['kunde_id'] ?>]" max="<?= $heute ?>" value="<?= e((string)($_POST['datum'][$t['kunde_id']] ?? '')) ?>" aria-label="Letzter Auftrag von <?= e($t['name']) ?>">
        <div class="-ml-3 sm:ml-0"><?= $ueberspringen($t) ?></div>
      </li>
    <?php endforeach; ?>
  </ul>
  <div class="flex justify-end border-t border-linie px-5 py-4"><button class="btn btn-rand h-11 sm:h-9" name="aktion" value="datum">Daten speichern</button></div>
</form>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
