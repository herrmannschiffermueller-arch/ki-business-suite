<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$rech = new Rechnungen(db(), $ich['org_id']);
$kontakte = new Kontakte(db(), $ich['org_id']);
$ku = (int)$ich['org']['kleinunternehmer'] === 1;

$id = (int)($_GET['id'] ?? 0);
$r = $id > 0 ? $rech->nachId($id) : null;
if ($id > 0 && $r === null) {
    http_response_code(404);
    exit('Rechnung nicht gefunden.');
}
if ($r && $r['status'] !== 'entwurf') {
    flash('Gestellte Rechnungen können nicht mehr geändert werden.', 'fehler');
    umleiten('rechnungen/ansehen.php', ['id' => $id]);
}
if ($r && $r['art'] === 'gutschrift') {
    flash('Gutschriften entstehen in der Plattform-Abrechnung und werden hier nicht bearbeitet.', 'fehler');
    umleiten('rechnungen/ansehen.php', ['id' => $id]);
}
$w = $r ?? ['kontakt_id' => (int)($_GET['kontakt'] ?? 0) ?: '', 'datum' => date('Y-m-d'), 'faellig_am' => date('Y-m-d', strtotime('+14 days')), 'leistungsdatum' => '',
    'betreff' => 'Rechnung', 'einleitung' => '', 'schluss' => ''];
$positionen = $r ? array_map(fn($p) => ['text' => $p['text'], 'menge' => rtrim(rtrim(number_format((float)$p['menge'], 2, ',', ''), '0'), ','), 'einheit' => $p['einheit'],
    'einzelpreis' => Geld::format(Geld::ausDb($p['einzelpreis'])), 'ust_satz' => (int)$p['ust_satz']], $r['positionen'])
    : [['text' => '', 'menge' => '1', 'einheit' => 'Stk.', 'einzelpreis' => '', 'ust_satz' => $ku ? 0 : 19]];
// Nach einer Rechnungsmail (Kommunikation): Empfänger und Betreff vorbelegen; gestellt wird erst mit der Bestätigung hier
$mail = $r === null && ($_GET['aus'] ?? '') === 'mail' ? ($_SESSION['kbs_rechnungsmail'] ?? null) : null;
if ($mail !== null && $mail['org_id'] !== $ich['org_id']) {
    $mail = null;
}
$mailKontakt = null;
if ($mail !== null) {
    $mailKontakt = Kommunikation::kontaktZuAdressen(db(), $ich['org_id'], $mail['an']);
    $w['kontakt_id'] = $mailKontakt ?? '';
    $w['betreff'] = mb_substr($mail['betreff'], 0, 190);
}
$fehler = '';
$anhaenge = new RechnungAnhaenge(db(), $ich['org_id']);
// Neue Rechnung: Anhänge hängen bis zum Speichern an diesem Schlüssel (bleibt bei Eingabefehlern erhalten)
$formular = (string)($_POST['formular'] ?? '');
$formular = RechnungAnhaenge::gueltigerSchluessel($formular) ? $formular : RechnungAnhaenge::neuerSchluessel();

if (istPost()) {
    csrfPruefen();
    foreach (['kontakt_id', 'datum', 'faellig_am', 'leistungsdatum', 'betreff', 'einleitung', 'schluss'] as $f) {
        $w[$f] = trim((string)($_POST[$f] ?? ''));
    }
    $positionen = array_values(array_map(fn($p) => array_map(fn($v) => trim((string)$v), (array)$p), (array)($_POST['pos'] ?? [])));
    try {
        $neu = $rech->entwurfSpeichern($r ? $id : null, $w + ['chance_id' => $r['chance_id'] ?? null, 'projekt_id' => $r['projekt_id'] ?? null], $positionen);
        // Ab hier gibt es den Entwurf: Anhänge gleich binden und die Vorbelegung aus der Rechnungsmail ist verbraucht
        if ($r === null) {
            $anhaenge->binden($formular, $ich['benutzer_id'], $neu);
        }
        if ($mail !== null) {
            unset($_SESSION['kbs_rechnungsmail']);
        }
        if (isset($_POST['stellen'])) {
            try {
                flash('Rechnung ' . $rech->stellen($neu) . ' gestellt.');
            } catch (EingabeFehler $ex) {
                // Auf den gespeicherten Entwurf wechseln, sonst legt der nächste Klick einen zweiten an
                flash('Der Entwurf ist gespeichert, aber noch nicht gestellt. ' . $ex->getMessage(), 'fehler');
                umleiten('rechnungen/bearbeiten.php', ['id' => $neu]);
            }
        } else {
            flash('Entwurf gespeichert.');
        }
        umleiten('rechnungen/ansehen.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = $r ? 'Rechnungsentwurf bearbeiten' : 'Neue Rechnung';
$app = 'rechnungen';
$zusatzSkripte = ['js/rechnung.js', 'js/rechnung-anhang.js'];
require __DIR__ . '/../includes/kopf.php';
$saetze = $ku ? ['0' => '0 %'] : ['19' => '19 %', '7' => '7 %', '0' => '0 %'];
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($mail !== null): ?>
  <div class="hinweis hinweis-info mb-5" role="status">
    <?= $mailKontakt !== null ? 'Prüfe den Empfänger, trage die Positionen ein und stelle die Rechnung.'
        : 'Zu ' . e(implode(', ', $mail['an'])) . ' gibt es keinen Kontakt. Wähle den Empfänger oder lege ihn unter Kontakte an.' ?>
    Ohne „Speichern“ entsteht keine Rechnung.
  </div>
<?php endif; ?>
<form method="post" class="karte" id="rechnung-form" data-kleinunternehmer="<?= $ku ? '1' : '0' ?>">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 md:grid-cols-4">
    <div class="md:col-span-2">
      <label class="label" for="kontakt">Empfänger *</label>
      <select class="select" id="kontakt" name="kontakt_id" required><option value="">– bitte wählen –</option><?= optionen($kontakte->auswahl(), $w['kontakt_id']) ?></select>
      <p class="hilfe">Die Anschrift kommt aus den Kontakten.<?php if (appAn('kontakte')): ?> <a class="underline" href="<?= e(url('kontakte/bearbeiten.php', ['typ' => 'firma'])) ?>">Neuen Kontakt anlegen</a><?php endif; ?></p>
    </div>
    <div><label class="label" for="datum">Rechnungsdatum</label><input class="input" type="date" id="datum" name="datum" value="<?= e($w['datum']) ?>" required></div>
    <div><label class="label" for="faellig">Fällig am</label><input class="input" type="date" id="faellig" name="faellig_am" value="<?= e($w['faellig_am']) ?>"></div>
    <div class="md:col-span-2"><label class="label" for="betreff">Betreff</label><input class="input" id="betreff" name="betreff" value="<?= e($w['betreff']) ?>" maxlength="190"></div>
    <div class="md:col-span-2"><label class="label" for="leistung">Leistungszeitraum</label><input class="input" id="leistung" name="leistungsdatum" value="<?= e($w['leistungsdatum']) ?>" maxlength="60" placeholder="z. B. Oktober 2026 (leer = Rechnungsdatum)"></div>
    <div class="md:col-span-4"><label class="label" for="einleitung">Einleitung</label><textarea class="textarea min-h-16" id="einleitung" name="einleitung" maxlength="3000" placeholder="vielen Dank für Ihren Auftrag. Wir berechnen Ihnen folgende Leistungen:"><?= e((string)$w['einleitung']) ?></textarea></div>
  </div>
  <div class="overflow-x-auto border-y border-linie">
    <table class="tabelle min-w-[820px]">
      <thead><tr><th class="w-[42%]">Bezeichnung</th><th class="zahl w-24">Menge</th><th class="w-24">Einheit</th><th class="zahl w-32">Einzelpreis netto</th><th class="w-24">USt</th><th class="zahl w-32">Betrag</th><th class="w-10"></th></tr></thead>
      <tbody id="positionen">
        <?php foreach ($positionen as $i => $p): ?>
          <tr data-pos>
            <td><input class="input" name="pos[<?= $i ?>][text]" value="<?= e($p['text']) ?>" maxlength="255" aria-label="Bezeichnung"></td>
            <td><input class="input zahl" name="pos[<?= $i ?>][menge]" value="<?= e((string)$p['menge']) ?>" inputmode="decimal" aria-label="Menge" data-menge></td>
            <td><input class="input" name="pos[<?= $i ?>][einheit]" value="<?= e($p['einheit']) ?>" maxlength="20" aria-label="Einheit" list="einheiten"></td>
            <td><input class="input zahl" name="pos[<?= $i ?>][einzelpreis]" value="<?= e((string)$p['einzelpreis']) ?>" inputmode="decimal" aria-label="Einzelpreis" data-preis></td>
            <td><select class="select" name="pos[<?= $i ?>][ust_satz]" aria-label="Steuersatz" data-satz><?= optionen($saetze, (string)$p['ust_satz']) ?></select></td>
            <td class="zahl align-middle font-medium" data-betrag>0,00</td>
            <td><button type="button" class="btn btn-geist btn-klein" data-entfernen aria-label="Position entfernen">×</button></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <datalist id="einheiten"><option value="Stk."><option value="Std."><option value="Tag"><option value="pauschal"><option value="Monat"><option value="km"></datalist>
  </div>
  <div class="grid gap-6 p-5 md:grid-cols-[1fr_320px]">
    <div class="space-y-4">
      <button type="button" class="btn btn-rand btn-klein" id="pos-dazu">Position hinzufügen</button>
      <div><label class="label" for="schluss">Schlusstext</label><textarea class="textarea min-h-16" id="schluss" name="schluss" maxlength="3000" placeholder="Leer lassen für den Standardtext mit Zahlungsziel und Bankverbindung."><?= e((string)$w['schluss']) ?></textarea></div>
    </div>
    <dl class="space-y-2 self-start rounded-lg bg-papier p-4 text-sm" id="summen">
      <div class="flex justify-between"><dt>Summe netto</dt><dd class="zahl" id="s-netto">0,00 €</dd></div>
      <div class="flex justify-between text-leise"><dt>Umsatzsteuer</dt><dd class="zahl" id="s-ust">0,00 €</dd></div>
      <div class="flex justify-between border-t border-linie pt-2 text-base font-semibold text-tinte"><dt>Rechnungsbetrag</dt><dd class="zahl" id="s-brutto">0,00 €</dd></div>
    </dl>
  </div>
  <div class="border-t border-linie p-5">
    <?php if ($r === null): ?><input type="hidden" name="formular" value="<?= e($formular) ?>"><?php endif; ?>
    <?php
    $anhangRechnung = $r ? $id : null;
    $anhangFormular = $r ? '' : $formular;
    $anhangListe = $anhaenge->liste($anhangRechnung, $anhangFormular, $ich['benutzer_id']);
    $anhangEntfernbar = true;
    $anhangNeuLaden = false;
    require __DIR__ . '/_anhaenge.php';
    ?>
  </div>
  <div class="flex flex-wrap justify-end gap-2 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e($r ? url('rechnungen/ansehen.php', ['id' => $id]) : url($mail !== null ? 'kommunikation/index.php' : 'rechnungen/index.php')) ?>">Abbrechen</a>
    <button class="btn btn-rand">Als Entwurf speichern</button>
    <button class="btn btn-primaer" name="stellen" value="1" data-bestaetigen="Rechnung jetzt stellen? Sie erhält eine Nummer und kann danach nicht mehr geändert werden.">Speichern und stellen</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
