<?php
declare(strict_types=1);
// App „Personal“ (Administratoren): Mitarbeiter anlegen, ändern und löschen; dazu Urlaubskonto, Abwesenheiten, Lohn und Dokumente.
require __DIR__ . '/_personal.php';
adminPflicht();
$id = (int)($_GET['id'] ?? 0);
$m = $id > 0 ? ($pers->mitarbeiter($id) ?? null) : null;
if ($id > 0 && $m === null) {
    flash('Mitarbeiter nicht gefunden.', 'fehler');
    umleiten('personal/index.php');
}
$e = $pers->einstellungen();
$w = $m ?? ['personalnummer' => '', 'vorname' => '', 'nachname' => '', 'geburtsdatum' => null, 'email' => '', 'telefon' => '', 'strasse' => '', 'plz' => '', 'ort' => '',
    'iban' => '', 'position' => '', 'abteilung' => '', 'vertragsart' => 'unbefristet', 'wochenstunden' => '40', 'arbeitstage' => '1,2,3,4,5',
    'urlaubstage' => $e['urlaubstage'], 'eintritt' => date('Y-m-d'), 'probezeit_bis' => null, 'vertrag_bis' => null, 'austritt' => null, 'gehalt' => '', 'benutzer_id' => null, 'notiz' => ''];
$w['gehalt'] = $m !== null ? (Personal::gehalt($m) > 0 ? Geld::format(Personal::gehalt($m)) : '') : '';
$w['wochenstunden'] = str_replace('.', ',', (string)(float)$w['wochenstunden']);
$fehler = '';
if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['loeschen']) && $m !== null) {
            $pers->mitarbeiterLoeschen($id);
            flash('Mitarbeiter „' . Personal::name($m) . '“ gelöscht.');
            umleiten('personal/index.php');
        }
        $d = array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST);
        $neueId = $pers->mitarbeiterSpeichern($m !== null ? $id : null, $d);
        if ($m === null) {
            workflowNachMitarbeiter($neueId);
        }
        flash($m !== null ? 'Gespeichert.' : 'Mitarbeiter „' . trim($d['vorname'] . ' ' . $d['nachname']) . '“ angelegt.');
        umleiten('personal/mitarbeiter.php', ['id' => $neueId]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
        $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
        $w['arbeitstage'] = implode(',', (array)($_POST['arbeitstage'] ?? []));
    }
}
$titel = $m !== null ? Personal::name($m) : 'Neuer Mitarbeiter';
$unter = 'mitarbeiter';
$zusatzSkripte = ['js/spracheingabe.js']; // Mikrofon-Knöpfe an den Textfeldern mit data-sprache
if ($m !== null) {
    $kopfAktionen = '<a class="btn btn-rand" href="' . e(url('personal/abwesenheit.php', ['mitarbeiter' => $id])) . '">Abwesenheit eintragen</a>';
}
require __DIR__ . '/../includes/kopf.php';
$benutzer = [0 => '– kein Benutzer –'] + array_column((new Benutzer(db(), $ich['org_id']))->liste(), 'name', 'id');
$tage = Personal::arbeitstageListe((string)$w['arbeitstage']);
$feld = fn(string $name, string $text, string $typ = 'text', array $extra = []) => '<div' . (isset($extra['breit']) ? ' class="sm:col-span-2"' : '') . '><label class="label" for="f-' . $name . '">' . e($text) . '</label>'
    . '<input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '"'
    . (isset($extra['pflicht']) ? ' required' : '') . (isset($extra['max']) ? ' maxlength="' . (int)$extra['max'] . '"' : '') . (isset($extra['modus']) ? ' inputmode="' . e($extra['modus']) . '"' : '')
    . (isset($extra['sprache']) ? ' data-sprache="' . e($extra['sprache']) . '"' : '') . '>'
    . (isset($extra['hilfe']) ? '<p class="hilfe">' . e($extra['hilfe']) . '</p>' : '') . '</div>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($m !== null): ?>
  <nav class="reiter mb-5" aria-label="Bereiche"><a href="#stamm" aria-current="page">Stammdaten</a><a href="#abwesenheiten">Urlaub &amp; Abwesenheiten</a><a href="#lohn">Lohn</a><a href="#dokumente">Dokumente</a></nav>
<?php endif; ?>
<form method="post" class="max-w-4xl space-y-6" id="stamm">
  <?= csrfFeld() ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Person</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
      <?= $feld('vorname', 'Vorname', 'text', ['pflicht' => 1, 'max' => 80, 'sprache' => 'text']) ?>
      <?= $feld('nachname', 'Nachname', 'text', ['pflicht' => 1, 'max' => 80, 'sprache' => 'text']) ?>
      <?= $feld('personalnummer', 'Personalnummer', 'text', ['max' => 20, 'hilfe' => 'Leer = nächste freie Nummer.']) ?>
      <?= $feld('geburtsdatum', 'Geburtsdatum', 'date') ?>
      <?= $feld('email', 'E-Mail', 'email', ['max' => 190, 'sprache' => 'email', 'hilfe' => 'Für Antworten auf Urlaubsanträge (sonst die Adresse des verknüpften Benutzers).']) ?>
      <?= $feld('telefon', 'Telefon', 'tel', ['max' => 40, 'sprache' => 'telefon']) ?>
      <?= $feld('strasse', 'Straße und Hausnummer', 'text', ['max' => 120, 'breit' => 1, 'sprache' => 'text']) ?>
      <?= $feld('plz', 'PLZ', 'text', ['max' => 10, 'modus' => 'numeric']) ?>
      <?= $feld('ort', 'Ort', 'text', ['max' => 80, 'sprache' => 'text']) ?>
      <?= $feld('iban', 'IBAN', 'text', ['max' => 42, 'breit' => 1, 'sprache' => 'kennung']) ?>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Vertrag</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
      <?= $feld('position', 'Position', 'text', ['max' => 100, 'sprache' => 'text']) ?>
      <?= $feld('abteilung', 'Abteilung', 'text', ['max' => 80, 'sprache' => 'text']) ?>
      <div><label class="label" for="f-vertragsart">Vertragsart</label><select class="select" id="f-vertragsart" name="vertragsart"><?= optionen(Personal::VERTRAGSARTEN, $w['vertragsart']) ?></select></div>
      <?= $feld('gehalt', 'Bruttogehalt monatlich in €', 'text', ['modus' => 'decimal', 'hilfe' => 'Vorschlag für den monatlichen Lohnlauf.']) ?>
      <?= $feld('eintritt', 'Eintritt', 'date', ['pflicht' => 1]) ?>
      <?= $feld('probezeit_bis', 'Probezeit bis', 'date') ?>
      <?= $feld('vertrag_bis', 'Befristet bis', 'date') ?>
      <?= $feld('austritt', 'Austritt', 'date', ['hilfe' => 'Letzter Arbeitstag. Danach erscheint der Mitarbeiter unter „Ausgetretene“.']) ?>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Arbeitszeit und Urlaub</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
      <fieldset class="sm:col-span-2">
        <legend class="label">Arbeitstage der Woche</legend>
        <div class="flex flex-wrap gap-2">
          <?php foreach (Personal::WOCHENTAGE as $nr => $kurz): ?>
            <label class="flex cursor-pointer items-center gap-1.5 rounded-md border border-linie px-3 py-1.5 text-sm has-checked:border-akzent has-checked:bg-akzent-hauch">
              <input type="checkbox" name="arbeitstage[]" value="<?= $nr ?>" class="accent-akzent"<?= in_array($nr, $tage, true) ? ' checked' : '' ?>> <?= e($kurz) ?></label>
          <?php endforeach; ?>
        </div>
        <p class="hilfe">Nur diese Tage zählen bei Urlaub und Abwesenheiten (ohne gesetzliche Feiertage in <?= e(Personal::BUNDESLAENDER[$e['bundesland']]) ?>).</p>
      </fieldset>
      <?= $feld('wochenstunden', 'Wochenstunden', 'text', ['modus' => 'decimal']) ?>
      <?= $feld('urlaubstage', 'Urlaubstage im Jahr', 'text', ['pflicht' => 1, 'modus' => 'numeric', 'hilfe' => 'Bei vollem Jahr; im Ein- und Austrittsjahr anteilig nach vollen Monaten.']) ?>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Zugang und Notiz</h2></div>
    <div class="karte-inhalt grid gap-4">
      <div>
        <label class="label" for="f-benutzer">Benutzer der Suite</label>
        <select class="select" id="f-benutzer" name="benutzer_id"><?= optionen($benutzer, (int)($w['benutzer_id'] ?? 0)) ?></select>
        <p class="hilfe">Verknüpft den Mitarbeiter mit seinem Benutzerkonto: Er sieht dann unter „Personal“ sein Urlaubskonto, seine Abwesenheiten und freigegebene Dokumente und kann Urlaub beantragen.</p>
      </div>
      <div><label class="label" for="f-notiz">Notiz (nur für Administratoren)</label><textarea class="textarea" id="f-notiz" name="notiz" rows="3" maxlength="4000" data-sprache="text"><?= e((string)$w['notiz']) ?></textarea></div>
    </div>
  </section>
  <div class="flex flex-wrap items-center justify-between gap-3">
    <button class="btn btn-primaer"><?= $m !== null ? 'Speichern' : 'Mitarbeiter anlegen' ?></button>
    <?php if ($m !== null): ?>
      <button class="btn btn-gefahr" name="loeschen" value="1" formnovalidate data-bestaetigen="Mitarbeiter „<?= e(Personal::name($m)) ?>“ mit allen Abwesenheiten und Dokumenten endgültig löschen?">Mitarbeiter löschen</button>
    <?php endif; ?>
  </div>
</form>
<?php if ($m !== null):
  $jahr = (int)date('Y');
  $konto = $pers->urlaubskonto($m, $jahr);
  $abw = $pers->abwesenheiten($id);
  $lohn = $pers->lohnliste('', $id);
  $doks = PersonalDokument::liste(db(), $ich['org_id'], $id);
?>
  <section class="karte mt-8 max-w-4xl scroll-mt-20" id="abwesenheiten">
    <div class="karte-kopf flex flex-wrap items-center justify-between gap-2">
      <h2 class="karte-titel">Urlaub &amp; Abwesenheiten</h2>
      <p class="text-sm text-leise">Urlaub <?= $jahr ?>: Anspruch <?= e(Personal::tageText($konto['anspruch'])) ?>, genehmigt <?= e(Personal::tageText($konto['genehmigt'])) ?>,
        beantragt <?= e(Personal::tageText($konto['beantragt'])) ?>, <strong class="font-medium text-tinte">verfügbar <?= e(Personal::tageText($konto['verfuegbar'])) ?></strong></p>
    </div>
    <?php if ($abw === []): ?>
      <div class="p-5"><div class="leer">Noch keine Abwesenheiten.</div></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Zeitraum</th><th>Art</th><th class="text-right">Tage</th><th>Status</th><th>Bemerkung</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($abw, 0, 50) as $a): ?>
          <tr>
            <td class="whitespace-nowrap tabular-nums"><?= e(datumDe($a['von'])) ?><?= $a['bis'] !== $a['von'] ? ' – ' . e(datumDe($a['bis'])) : '' ?></td>
            <td><span class="badge <?= e($artFarbe[$a['art']] ?? '') ?>"><?= e(Personal::ARTEN[$a['art']]) ?></span></td>
            <td class="text-right tabular-nums"><?= e(str_replace('.', ',', (string)(float)$a['tage'])) ?></td>
            <td><span class="badge <?= e($statusFarbe[$a['status']]) ?>"><?= e(Personal::STATUS[$a['status']]) ?></span></td>
            <td class="text-sm text-leise"><?= e(kurz($a['bemerkung'] !== '' ? $a['bemerkung'] : $a['antwort'], 70)) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <section class="karte mt-6 max-w-4xl scroll-mt-20" id="lohn">
    <div class="karte-kopf flex items-center justify-between gap-2"><h2 class="karte-titel">Lohn</h2><a class="btn btn-rand btn-klein" href="<?= e(url('personal/lohn.php')) ?>">Zum Lohnlauf</a></div>
    <?php if ($lohn === []): ?>
      <div class="p-5"><div class="leer">Noch keine Lohnwerte. Sie werden im monatlichen Lohnlauf erfasst.</div></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Monat</th><th class="text-right">Brutto</th><th class="text-right">Lohnsteuer</th><th class="text-right">SV AN</th><th class="text-right">Netto</th><th class="text-right">SV AG</th><th>FIBU</th></tr></thead>
        <tbody>
        <?php foreach ($lohn as $l): ?>
          <tr>
            <td class="tabular-nums"><a href="<?= e(url('personal/lohn.php', ['monat' => $l['monat']])) ?>"><?= e(substr($l['monat'], 5, 2) . '/' . substr($l['monat'], 0, 4)) ?></a></td>
            <?php foreach (['brutto', 'lohnsteuer', 'sv_an', 'netto', 'sv_ag'] as $k): ?><td class="text-right tabular-nums"><?= geld($l[$k]) ?></td><?php endforeach; ?>
            <td><?= $l['buchungen'] !== '' ? '<span class="badge badge-plus">gebucht</span>' : '<span class="text-leise">–</span>' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <section class="karte mt-6 max-w-4xl scroll-mt-20" id="dokumente">
    <div class="karte-kopf"><h2 class="karte-titel">Dokumente</h2></div>
    <?php if ($doks !== []): ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Titel</th><th>Kategorie</th><th>Gültig bis</th><th>Für Mitarbeiter</th><th class="text-right">Größe</th><th><span class="sr-only">Aktion</span></th></tr></thead>
        <tbody>
        <?php foreach ($doks as $d): $abgelaufen = $d['gueltig_bis'] !== null && $d['gueltig_bis'] < date('Y-m-d'); ?>
          <tr>
            <td><a class="font-medium" href="<?= e(url('personal/dokument.php', ['id' => $d['id']])) ?>"><?= e($d['titel']) ?></a><span class="block text-xs text-leise">hochgeladen <?= e(datumDe(substr($d['hochgeladen_am'], 0, 10))) ?></span></td>
            <td><?= e(PersonalDokument::KATEGORIEN[$d['kategorie']]) ?></td>
            <td class="whitespace-nowrap tabular-nums"><?= $d['gueltig_bis'] !== null ? '<span class="' . ($abgelaufen ? 'text-minus' : '') . '">' . e(datumDe($d['gueltig_bis'])) . '</span>' : '<span class="text-leise">–</span>' ?></td>
            <td><?= (int)$d['sichtbar'] === 1 ? '<span class="badge badge-akzent">sichtbar</span>' : '<span class="text-leise">nein</span>' ?></td>
            <td class="whitespace-nowrap text-right tabular-nums text-leise"><?= e(PersonalDokument::groesseText((int)$d['groesse'])) ?></td>
            <td class="text-right"><form method="post" action="<?= e(url('personal/dokument.php')) ?>"><?= csrfFeld() ?>
              <button class="btn btn-geist btn-klein" name="loeschen" value="<?= (int)$d['id'] ?>" data-bestaetigen="Dokument „<?= e($d['titel']) ?>“ endgültig löschen?">Löschen</button></form></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
    <form method="post" action="<?= e(url('personal/dokument.php')) ?>" enctype="multipart/form-data" class="karte-inhalt grid gap-4 border-t border-linie sm:grid-cols-2">
      <?= csrfFeld() ?><input type="hidden" name="mitarbeiter_id" value="<?= $id ?>">
      <div class="sm:col-span-2"><label class="label" for="d-datei">Datei (PDF, JPG, PNG oder WebP, höchstens 10 MB)</label>
        <input class="input" id="d-datei" name="datei" type="file" accept="application/pdf,image/png,image/jpeg,image/webp" required></div>
      <div><label class="label" for="d-titel">Titel</label><input class="input" id="d-titel" name="titel" maxlength="150" required></div>
      <div><label class="label" for="d-kat">Kategorie</label><select class="select" id="d-kat" name="kategorie"><?= optionen(PersonalDokument::KATEGORIEN, 'vertrag') ?></select></div>
      <div><label class="label" for="d-gueltig">Gültig bis</label><input class="input" id="d-gueltig" name="gueltig_bis" type="date">
        <p class="hilfe">Optional, z. B. für Aufenthaltstitel oder Gesundheitszeugnis – erscheint dann bei den Fristen.</p></div>
      <div class="self-center"><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="sichtbar" value="1" class="accent-akzent"> Für den Mitarbeiter sichtbar</label></div>
      <?php if (appAn('archiv')): ?><p class="hilfe sm:col-span-2">Jedes Dokument wird zusätzlich unveränderlich im Archiv abgelegt (dort nur für Administratoren sichtbar). Löschen hier lässt die Kopie im Archiv bestehen.</p><?php endif; ?>
      <div class="sm:col-span-2"><button class="btn btn-primaer">Hochladen</button></div>
    </form>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
