<?php
declare(strict_types=1);
// Ein Posten einer Reise mit seinen Belegen anlegen, ändern oder entfernen.
require __DIR__ . '/_reisekosten.php';
$zuGross = istPost() && $_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
if (istPost() && !$zuGross) {
    csrfPruefen();
}
$reiseId = (int)($_GET['reise'] ?? 0);
$r = rkReise($reisen, $reiseId);
if (!$reisen->bearbeitbar($r)) {
    flash('Diese Reise ist gesperrt: Sie ist eingereicht oder freigegeben.', 'fehler');
    umleiten('reisekosten/reise.php', ['id' => $reiseId]);
}
$id = (int)($_GET['id'] ?? 0);
$p = null;
foreach ($reisen->posten($reiseId) as $zeile) {
    if ((int)$zeile['id'] === $id) {
        $p = $zeile;
    }
}
if ($id > 0 && $p === null) {
    flash('Diesen Posten gibt es nicht (mehr).', 'fehler');
    umleiten('reisekosten/reise.php', ['id' => $reiseId]);
}
// Pauschale und Fahrtenbuch-Posten werden nicht von Hand geändert: nur Belege und Entfernen
$fest = $p !== null && ($p['art'] === 'verpflegung' || $p['fahrt_id'] !== null);

$geld = fn($cent) => $cent !== null && $cent !== '' ? Geld::format((int)$cent) : '';
$w = ['art' => $p['art'] ?? 'bahn', 'datum' => $p['datum'] ?? substr((string)$r['beginn'], 0, 10), 'text' => $p['text'] ?? '',
    'betrag' => $p !== null ? $geld($p['betrag_cent']) : '', 'km' => $p !== null && str_starts_with($p['art'], 'km_') ? (string)$p['menge'] : '',
    'naechte' => $p !== null && $p['art'] === 'uebernachtung_pauschale' ? (string)$p['menge'] : '', 'waehrung' => $p['waehrung'] ?? 'EUR',
    'original_betrag' => $geld($p['original_betrag'] ?? null), 'auslandsbeleg' => (int)($p['auslandsbeleg'] ?? 0), 'firma_bezahlt' => (int)($p['firma_bezahlt'] ?? 0),
    'steuer' => array_map($geld, $p['steuer'] ?? [])];
$fehler = $zuGross ? 'Die Dateien sind zusammen zu groß. Bitte kleinere Dateien oder weniger auf einmal wählen.' : '';

if (istPost() && !$zuGross) {
    $aktion = (string)($_POST['aktion'] ?? '');
    try {
        if ($aktion === 'loeschen' && $p !== null) {
            $reisen->postenLoeschen($reiseId, $id);
            flash('Posten entfernt.');
            umleiten('reisekosten/reise.php', ['id' => $reiseId]);
        }
        if ($aktion === 'beleg_weg') {
            $reisen->belegLoeschen($reiseId, (int)($_POST['beleg'] ?? 0));
            flash('Beleg entfernt.');
            umleiten('reisekosten/posten.php', ['reise' => $reiseId, 'id' => $id]);
        }
        foreach (['art', 'datum', 'text', 'betrag', 'km', 'naechte', 'waehrung', 'original_betrag'] as $feld) {
            if (is_string($_POST[$feld] ?? null)) {
                $w[$feld] = trim($_POST[$feld]);
            }
        }
        $w['auslandsbeleg'] = !empty($_POST['auslandsbeleg']) ? 1 : 0;
        $w['firma_bezahlt'] = !empty($_POST['firma_bezahlt']) ? 1 : 0;
        $w['steuer'] = array_map(fn($v) => is_string($v) ? trim($v) : '', (array)($_POST['steuer'] ?? []));
        // Erst alle Dateien lesen, damit eine abgelehnte keinen halben Posten hinterlässt
        $dateien = VertragDateien::uploadsLesen($_FILES['belege'] ?? null);
        if (!$fest) {
            $id = $reisen->postenSpeichern($reiseId, $p !== null ? $id : null, ['steuer' => $w['steuer']] + $_POST);
        }
        try {
            foreach ($dateien as [$inhalt, $name]) {
                $reisen->belegSpeichern($reiseId, $id, $inhalt, $name);
            }
        } catch (EingabeFehler $ex) {
            flash('Der Posten ist gespeichert, aber ein Beleg fehlt: ' . $ex->getMessage(), 'fehler');
            umleiten('reisekosten/posten.php', ['reise' => $reiseId, 'id' => $id]);
        }
        flash('Posten gespeichert.');
        umleiten('reisekosten/reise.php', ['id' => $reiseId]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$arten = ReiseRechner::ARTEN;
if ($p === null || $p['art'] !== 'verpflegung') {
    unset($arten['verpflegung']);
}
if ($r['personenart'] !== 'arbeitnehmer') {
    unset($arten['uebernachtung_pauschale']);
}
$klein = (int)($ich['org']['kleinunternehmer'] ?? 0) === 1;
$ki = !$fest && KontakteKi::moeglich(db(), $orgId)['ok'];
$titel = $p === null ? 'Neuer Posten' : ReiseRechner::ARTEN[$p['art']];
$unter = 'reisen';
$zusatzSkripte = ['js/reise-beleg.js'];
require __DIR__ . '/../includes/kopf.php';
$feld = fn(string $name, string $label, string $typ = 'text', string $extra = '') => '<label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)$w[$name]) . '" ' . $extra . '>';
$beleghaft = 'bahn flug taxi parken uebernachtung nebenkosten';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<p class="mb-4 text-sm text-leise">Zur Reise „<?= e($r['anlass']) ?>, <?= e($r['ziel']) ?>“, <?= e(rkZeitraum($r)) ?></p>
<form method="post" enctype="multipart/form-data" class="karte max-w-3xl" data-posten<?= $ki ? ' data-lesen-ziel="' . e(url('reisekosten/auslesen.php')) . '"' : '' ?>>
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <?php if ($fest): ?>
      <ul class="sm:col-span-6"><?= rkPosten($r, $p) ?></ul>
    <?php else: ?>
      <div class="sm:col-span-3"><label class="label" for="f-art">Kostenart</label><select class="select" id="f-art" name="art"><?= optionen($arten, (string)$w['art']) ?></select></div>
      <div class="sm:col-span-3"><?= $feld('datum', 'Datum', 'date', 'required') ?></div>
      <div class="sm:col-span-6"><?= $feld('text', 'Beschreibung (z. B. Strecke oder Hotel)', 'text', 'maxlength="200"') ?></div>
      <div class="sm:col-span-3" data-arten="km_pkw km_motor"><?= $feld('km', 'Gefahrene Kilometer', 'number', 'min="1" max="20000"') ?></div>
      <div class="sm:col-span-3" data-arten="uebernachtung_pauschale"><?= $feld('naechte', 'Zahl der Übernachtungen', 'number', 'min="1"') ?></div>
      <div class="sm:col-span-2" data-arten="<?= $beleghaft ?>"><?= $feld('betrag', 'Betrag in €', 'text', 'inputmode="decimal"') ?></div>
      <div class="sm:col-span-2" data-arten="<?= $beleghaft ?>"><?= $feld('waehrung', 'Währung des Belegs', 'text', 'maxlength="3"') ?></div>
      <div class="sm:col-span-2" data-arten="<?= $beleghaft ?>"><?= $feld('original_betrag', 'Betrag in Fremdwährung', 'text', 'inputmode="decimal"') ?></div>
      <p class="hilfe sm:col-span-6" data-arten="<?= $beleghaft ?>">Bei fremder Währung: oben in € eintragen, was tatsächlich abgebucht wurde. Die Suite rechnet keine Kurse um.</p>
      <?php if (!$klein): ?>
      <fieldset class="sm:col-span-6" data-arten="<?= $beleghaft ?>">
        <legend class="label">Vorsteuer laut Beleg (freiwillig)</legend>
        <div class="grid gap-3 sm:grid-cols-2">
          <?php foreach (Reisen::UST_SAETZE as $satz): ?>
            <div><label class="label" for="f-steuer<?= $satz ?>">Bruttobetrag mit <?= $satz ?> % in €</label><input class="input" id="f-steuer<?= $satz ?>" name="steuer[<?= $satz ?>]" value="<?= e((string)($w['steuer'][$satz] ?? '')) ?>" inputmode="decimal"></div>
          <?php endforeach; ?>
        </div>
        <p class="hilfe">Die Abziehbarkeit prüft die Suite nicht.</p>
      </fieldset>
      <?php endif; ?>
      <label class="flex items-start gap-2 text-sm sm:col-span-3" data-arten="<?= $beleghaft ?>"><input type="checkbox" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]" name="auslandsbeleg" value="1"<?= $w['auslandsbeleg'] ? ' checked' : '' ?>> Ausländischer Beleg (keine Vorsteuer)</label>
      <label class="flex items-start gap-2 text-sm sm:col-span-3" data-arten="<?= $beleghaft ?>"><input type="checkbox" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]" name="firma_bezahlt" value="1"<?= $w['firma_bezahlt'] ? ' checked' : '' ?>> Von der Firma bezahlt (wird nicht erstattet)</label>
    <?php endif; ?>
    <div class="sm:col-span-6"><label class="label" for="f-belege">Belege hinzufügen</label><input class="input h-auto py-2" type="file" id="f-belege" name="belege[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp"><p class="hilfe">PDF oder Foto. Die Belege werden verschlüsselt gespeichert.</p></div>
    <?php if ($ki): ?>
      <div class="sm:col-span-6">
        <button type="button" class="btn btn-rand hidden" data-lesen>Mit KI auslesen</button>
        <p class="hilfe">Der gewählte Beleg geht dafür an dein KI-Modell. Prüfe die Werte, bevor du speicherst.</p>
      </div>
      <p class="hinweis sm:col-span-6 hidden" role="status" data-lesen-status></p>
    <?php endif; ?>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <div><?php if ($p !== null): ?><button class="btn btn-gefahr" name="aktion" value="loeschen" formnovalidate data-bestaetigen="Diesen Posten mit seinen Belegen entfernen?">Entfernen</button><?php endif; ?></div>
    <div class="flex gap-2"><a class="btn btn-rand" href="<?= e(url('reisekosten/reise.php', ['id' => $reiseId])) ?>">Abbrechen</a><button class="btn btn-primaer" name="aktion" value="speichern">Speichern</button></div>
  </div>
</form>
<?php if ($p !== null && $p['belege'] !== []): ?>
<section class="karte mt-5 max-w-3xl">
  <div class="karte-inhalt">
    <h2 class="karte-titel mb-2">Gespeicherte Belege</h2>
    <ul class="divide-y divide-linie text-sm">
      <?php foreach ($p['belege'] as $b): ?>
        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
          <a class="break-all font-medium underline" href="<?= e(url('reisekosten/beleg.php', ['reise' => $reiseId, 'beleg' => $b['id']])) ?>"><?= e($b['name']) ?></a>
          <form method="post"><?= csrfFeld() ?><input type="hidden" name="beleg" value="<?= (int)$b['id'] ?>"><button class="btn btn-rand btn-klein" name="aktion" value="beleg_weg" data-bestaetigen="Diesen Beleg entfernen?">Beleg entfernen</button></form>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
