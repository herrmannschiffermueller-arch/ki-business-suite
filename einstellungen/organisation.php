<?php
declare(strict_types=1);
require __DIR__ . '/_einstellungen.php';
adminPflicht();
$orgs = new Organisationen(db());
$org = $ich['org'];
$w = $org;
$fehler = '';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['logo_entfernen'])) {
        Logo::loeschen($org['logo_datei']);
        $orgs->setzeLogo((int)$org['id'], null);
        flash('Logo entfernt.');
        umleiten('einstellungen/organisation.php');
    }
    $w = array_merge($org, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    $w['kleinunternehmer'] = !empty($_POST['kleinunternehmer']) ? 1 : 0;
    $w['vertraege_archiv_mitglieder'] = !empty($_POST['vertraege_archiv_mitglieder']) ? 1 : 0;
    $neuesLogo = null;
    try {
        $neuesLogo = Logo::speichern($_FILES['logo'] ?? null);
        if ($w['thema'] === 'logo' && $neuesLogo === null && Logo::pfad($org['logo_datei']) === null) {
            throw new EingabeFehler('Für das Thema „Aus dem Logo“ bitte ein Logo hochladen.');
        }
        $orgs->aendern((int)$org['id'], $w);
        if (appAn('vertraege') && appAn('archiv')) {
            $orgs->vertraegeArchivSetzen((int)$org['id'], !empty($_POST['vertraege_archiv_mitglieder']));
        }
        if ($neuesLogo !== null) {
            Logo::loeschen($org['logo_datei']);
            $orgs->setzeLogo((int)$org['id'], $neuesLogo);
        }
        flash('Die Angaben der Organisation sind gespeichert.');
        umleiten('einstellungen/organisation.php');
    } catch (EingabeFehler $ex) {
        Logo::loeschen($neuesLogo);
        $fehler = $ex->getMessage();
    }
}

$titel = 'Organisation';
$unter = 'organisation';
$zusatzSkripte = ['js/registrierung.js', 'js/branche.js'];
require __DIR__ . '/../includes/kopf.php';
$feld = function (string $name, string $typ = 'text', string $extra = '') use ($w): string {
    [$label, $max, $pflicht] = Organisationen::FELDER[$name];
    if ($name === 'handelsregister') {
        $label = Organisationen::registerBezeichnung((string)$w['rechtsform']);
    }
    return '<div><label class="label" for="f-' . $name . '">' . e($label) . ($pflicht ? ' *' : '') . '</label><input class="input" id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . e((string)$w[$name]) . '" maxlength="' . $max . '"' . ($pflicht ? ' required' : '') . ' ' . $extra . '></div>';
};
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" enctype="multipart/form-data" class="max-w-4xl space-y-6">
  <?= csrfFeld() ?>
  <input type="hidden" name="MAX_FILE_SIZE" value="<?= Logo::MAX_BYTES ?>">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Stammdaten</h2><span class="text-sm text-leise">Organisations-ID <strong class="font-mono font-semibold text-tinte"><?= e((string)$ich['org']['kennung']) ?></strong></span></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
      <div class="sm:col-span-6"><?= $feld('name') ?></div>
      <div class="sm:col-span-3"><label class="label" for="f-rechtsform">Rechtsform</label><select class="select" id="f-rechtsform" name="rechtsform"><option value="">–</option><?= optionen(array_combine(Organisationen::RECHTSFORMEN, Organisationen::RECHTSFORMEN), $w['rechtsform']) ?></select></div>
      <div class="sm:col-span-3"><label class="label" for="f-branche">Branche</label><?= Branchen::auswahl((string)$w['branche'], '–') ?></div>
      <div class="sm:col-span-3"><?= $feld('email', 'email') ?></div>
      <div class="sm:col-span-3"><?= $feld('telefon', 'tel') ?></div>
      <div class="sm:col-span-3"><?= $feld('website') ?></div>
      <div class="sm:col-span-3"><?= $feld('geschaeftsfuehrung') ?></div>
      <div class="sm:col-span-6"><?= $feld('strasse') ?></div>
      <div class="sm:col-span-2"><?= $feld('plz') ?></div>
      <div class="sm:col-span-4"><?= $feld('ort') ?></div>
      <div class="sm:col-span-3"><div><label class="label" for="f-land">Land</label><?= Laender::auswahl((string)$w['land']) ?></div></div>
      <div class="sm:col-span-3"><?= $feld('handelsregister') ?></div>
      <div class="sm:col-span-3"><?= $feld('steuernummer') ?></div>
      <div class="sm:col-span-3"><?= $feld('ust_id') ?></div>
      <div class="sm:col-span-3"><?= $feld('finanzamt') ?></div>
      <div class="sm:col-span-3"><?= $feld('steuerberater') ?></div>
      <div class="sm:col-span-2"><?= $feld('bank') ?></div>
      <div class="sm:col-span-4"><?= $feld('iban') ?></div>
      <div class="sm:col-span-2"><?= $feld('bic') ?></div>
      <label class="flex items-center gap-2 text-sm sm:col-span-4"><input type="checkbox" name="kleinunternehmer" value="1" class="size-4" <?= $w['kleinunternehmer'] ? 'checked' : '' ?>> Kleinunternehmer nach § 19 UStG (ohne Umsatzsteuer)</label>
    </div>
  </section>
  <?php if (appAn('vertraege') && appAn('archiv')): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Verträge</h2></div>
    <div class="karte-inhalt">
      <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="vertraege_archiv_mitglieder" value="1" class="mt-0.5 size-4" aria-describedby="vertraege-archiv-hilfe"<?= (int)$w['vertraege_archiv_mitglieder'] === 1 ? ' checked' : '' ?>> Mitglieder dürfen Verträge selbst archivieren</label>
      <p class="hilfe mt-1" id="vertraege-archiv-hilfe">Ohne Häkchen stellen Mitglieder eine Anfrage. Die Administratoren bekommen eine E-Mail und entscheiden.</p>
    </div>
  </section>
  <?php endif; ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Erscheinungsbild</h2><span class="text-xs text-leise">Die Seite zeigt die Auswahl sofort als Vorschau.</span></div>
    <div class="karte-inhalt">
      <?php $themaGewaehlt = $w['thema']; $themaPrimaer = $w['thema_primaer']; $themaAkzent = $w['thema_akzent'];
      $logoUrl = Logo::pfad($org['logo_datei']) ? url('logo.php') . '?v=' . e((string)$org['logo_datei']) : null;
      require __DIR__ . '/../includes/themen-karten.php'; ?>
    </div>
  </section>
  <div class="flex flex-wrap justify-between gap-2">
    <?php if (Logo::pfad($org['logo_datei'])): ?><button name="logo_entfernen" value="1" class="btn btn-rand" formnovalidate data-bestaetigen="Logo entfernen?">Logo entfernen</button><?php else: ?><span></span><?php endif; ?>
    <button class="btn btn-primaer">Speichern</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
