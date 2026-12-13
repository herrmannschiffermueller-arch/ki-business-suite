<?php
declare(strict_types=1);
// App „Mitglieder“: Mitglied anlegen, bearbeiten oder löschen.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$mitglieder = new Mitglieder(db(), $ich['org_id']);

$id = (int)($_GET['id'] ?? 0);
$m = $id > 0 ? $mitglieder->nachId($id) : null;
if ($id > 0 && $m === null) {
    http_response_code(404);
    exit('Mitglied nicht gefunden.');
}
$w = $m !== null
    ? array_merge($m, ['beitrag' => (int)$m['beitrag'] > 0 ? Geld::format((int)$m['beitrag']) : '', 'eintritt' => datumDe($m['eintritt']), 'austritt' => datumDe($m['austritt'])])
    : array_fill_keys(array_keys(Mitglieder::FELDER), '') + ['nummer' => '', 'geburtsdatum' => '', 'art' => 'aktiv', 'eintritt' => date('d.m.Y'), 'austritt' => '',
        'beitrag' => '', 'turnus' => 'jaehrlich', 'zahlart' => 'ueberweisung', 'notiz' => ''];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['loeschen']) && $m) {
        $mitglieder->loeschen($id);
        flash('Mitglied „' . Mitglieder::name($m) . '“ gelöscht.');
        umleiten('mitglieder/index.php');
    }
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    try {
        $mitglieder->speichern($m ? $id : null, $w);
        flash('Mitglied gespeichert.');
        umleiten('mitglieder/index.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = $m ? Mitglieder::name($m) . ' bearbeiten' : 'Neues Mitglied';
$app = 'mitglieder';
$standard = $m ? [] : array_map(fn($s) => ['beitrag' => $s['beitrag'] > 0 ? Geld::format($s['beitrag']) : '0,00', 'turnus' => $s['turnus']], $mitglieder->standardBeitraege());
$zusatzSkripte = $standard !== [] ? ['js/mitglied-beitrag.js'] : [];
require __DIR__ . '/../includes/kopf.php';
$feld = function (string $name, string $label, string $typ = 'text', string $extra = '') use ($w): string {
    return '<div><label class="label" for="f-' . $name . '">' . e($label) . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)($w[$name] ?? '')) . '" maxlength="' . (Mitglieder::FELDER[$name] ?? 20) . '" ' . $extra . '></div>';
};
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <h2 class="font-kopf text-base font-semibold text-tinte sm:col-span-6">Person</h2>
    <div class="sm:col-span-2"><?= $feld('nummer', 'Mitgliedsnummer', 'text', 'placeholder="' . e($m ? '' : $mitglieder->naechsteNummer()) . '"') ?></div>
    <div class="sm:col-span-4"><label class="label" for="f-art">Mitgliedsart</label><select class="select" id="f-art" name="art"<?= $standard !== [] ? ' data-standardbeitraege="' . e((string)json_encode($standard)) . '"' : '' ?>><?= optionen(Mitglieder::ARTEN, (string)$w['art']) ?></select></div>
    <div class="sm:col-span-2"><label class="label" for="f-anrede">Anrede</label><select class="select" id="f-anrede" name="anrede"><?= optionen(array_combine(Mitglieder::ANREDEN, ['–', 'Frau', 'Herr', 'Divers']), (string)$w['anrede']) ?></select></div>
    <div class="sm:col-span-2"><?= $feld('vorname', 'Vorname', 'text', $m ? '' : 'autofocus') ?></div>
    <div class="sm:col-span-2"><?= $feld('nachname', 'Nachname *', 'text', 'required') ?></div>
    <div class="sm:col-span-2"><?= $feld('geburtsdatum', 'Geburtsdatum', 'text', 'placeholder="TT.MM.JJJJ" inputmode="numeric"') ?></div>
    <div class="sm:col-span-2"><?= $feld('email', 'E-Mail', 'email') ?></div>
    <div class="sm:col-span-2"><?= $feld('telefon', 'Telefon', 'tel') ?></div>
    <div class="sm:col-span-6"><?= $feld('strasse', 'Straße und Hausnummer') ?></div>
    <div class="sm:col-span-2"><?= $feld('plz', 'PLZ') ?></div>
    <div class="sm:col-span-4"><?= $feld('ort', 'Ort') ?></div>

    <h2 class="mt-2 border-t border-linie pt-4 font-kopf text-base font-semibold text-tinte sm:col-span-6">Mitgliedschaft und Beitrag</h2>
    <div class="sm:col-span-3"><?= $feld('eintritt', 'Eintritt', 'text', 'placeholder="TT.MM.JJJJ" inputmode="numeric"') ?></div>
    <div class="sm:col-span-3"><?= $feld('austritt', 'Austritt', 'text', 'placeholder="leer = Mitglied" inputmode="numeric"') ?></div>
    <div class="sm:col-span-2"><?= $feld('beitrag', 'Beitrag in €', 'text', 'inputmode="decimal" placeholder="0,00"') ?></div>
    <div class="sm:col-span-2"><label class="label" for="f-turnus">Turnus</label><select class="select" id="f-turnus" name="turnus"><?= optionen(array_map(fn($t) => $t[0], Mitglieder::TURNUS), (string)$w['turnus']) ?></select></div>
    <div class="sm:col-span-2"><label class="label" for="f-zahlart">Zahlart</label><select class="select" id="f-zahlart" name="zahlart"><?= optionen(Mitglieder::ZAHLARTEN, (string)$w['zahlart']) ?></select></div>
    <div class="sm:col-span-4"><?= $feld('iban', 'IBAN', 'text', 'autocomplete="off" spellcheck="false"') ?></div>
    <div class="sm:col-span-2"><?= $feld('mandat', 'SEPA-Mandatsreferenz', 'text', 'autocomplete="off"') ?></div>
    <p class="hilfe sm:col-span-6">Für die SEPA-Lastschrift sind IBAN und Mandatsreferenz Pflicht. Alle personenbezogenen Angaben und der Beitrag werden verschlüsselt gespeichert.<?= $m ? '' : ' Ohne Beitrag gilt der Standardbeitrag der Mitgliedsart (Einstellungen → Mitgliedsbeiträge).' ?></p>
    <div class="sm:col-span-6"><label class="label" for="f-notiz">Notiz</label><textarea class="textarea" id="f-notiz" name="notiz" maxlength="5000"><?= e((string)$w['notiz']) ?></textarea></div>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <div><?php if ($m): ?><button name="loeschen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Mitglied „<?= e(Mitglieder::name($m)) ?>“ wirklich löschen? Für ausgetretene Mitglieder besser den Austritt eintragen.">Löschen</button><?php endif; ?></div>
    <div class="flex gap-2"><a class="btn btn-rand" href="<?= e(url('mitglieder/index.php')) ?>">Abbrechen</a><button class="btn btn-primaer">Speichern</button></div>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
