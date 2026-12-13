<?php
declare(strict_types=1);
// Nach (oder während) des kostenlosen Testzeitraums: Apps und Zahlungsweise wählen, Kunde werden (KundeWerden); die erste
// Rechnung kommt von der Plattform-Abrechnung (jährlich und am 1. sofort, sonst monatlich am 1. des Folgemonats).
require __DIR__ . '/_einstellungen.php';
adminPflicht();
$orgId = (int)$ich['org']['id'];
$org = (new Organisationen(db()))->nachId($orgId);
if ($org === null || !Apps::imTestmodus($org)) {
    flash('Eure Organisation ist bereits Kunde – die gebuchten Apps könnt ihr hier ändern.');
    umleiten('einstellungen/apps.php');
}
$preise = Apps::preiseFuer(Apps::preise(db()), $org);
$fehler = '';
// Im Testzeitraum vorgemerktes Paket (Registrierung mit Vereinsverwaltung) ist vorausgewählt
$paketeEingabe = istPost() ? array_values(array_filter((array)($_POST['pakete'] ?? []), 'is_string')) : Apps::pakete($org['paket'] ?? null);
$paketeGewaehlt = Apps::pakete($paketeEingabe);
$zusatzGewaehlt = istPost() ? array_values(array_filter((array)($_POST['zusatz'] ?? []), 'is_string')) : [];
$zahlungsweise = Apps::zahlungsweise(istPost() ? (string)($_POST['zahlungsweise'] ?? '') : 'monatlich');

if (istPost()) {
    csrfPruefen();
    try {
        if (empty($_POST['agb'])) {
            throw new EingabeFehler('Bitte bestätige die AGB und die Auftragsverarbeitungsvereinbarung.');
        }
        $kosten = KundeWerden::abschliessen(db(), $orgId, $paketeEingabe, $zusatzGewaehlt, $zahlungsweise);
        $ab = Apps::abrechnung($kosten);
        flash('Willkommen als Kunde! Die gewählten Pakete sind freigeschaltet'
            . (PlattformAbrechnung::ersteRechnungSatz($kosten, true) === '' ? '.'
                : ($ab['monate'] > 1 || PlattformAbrechnung::amErsten() ? '; die erste Rechnung kommt in wenigen Augenblicken per E-Mail an ' . $ich['benutzer']['email'] . '.'
                    : '; der angebrochene Monat ist kostenfrei, die erste Rechnung kommt am 1. des Folgemonats.')));
        umleiten('index.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Kunde werden';
$unter = 'kunde';
$zusatzSkripte = ['js/app-auswahl.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="max-w-4xl space-y-6">
  <?= csrfFeld() ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Pakete und Zahlungsweise</h2><span class="text-xs text-leise">Preise pro Paket und Monat, netto zzgl. <?= Apps::UST_SATZ ?> % USt</span></div>
    <div class="karte-inhalt">
      <p class="mb-4 text-sm text-text">
        <?= Apps::testAbgelaufen($org) ? 'Euer kostenloser Testzeitraum ist am ' . e(Apps::testBisText($org)) . ' abgelaufen.' : 'Euer kostenloser Testzeitraum läuft noch bis ' . e(Apps::testBisText($org)) . '.' ?>
        Wählt die Pakete, mit denen ihr weiterarbeiten möchtet – Finanzen, Vertrieb und Arbeit beliebig kombiniert oder die Vereinsverwaltung –, und die Zahlungsweise. Danach sind die Apps sofort freigeschaltet,
        und die erste Rechnung kommt per E-Mail – bei jährlicher Zahlung sofort, bei monatlicher <?= PlattformAbrechnung::amErsten() ? 'heute am 1. ebenfalls sofort' : 'am 1. des Folgemonats (der angebrochene Monat ist kostenfrei)' ?>;
        zahlbar innerhalb von <?= RegistrierungsRechnung::ZAHLUNGSZIEL_TAGE ?> Tagen. Alle Daten aus dem Testzeitraum bleiben erhalten.
      </p>
      <fieldset id="app-auswahl" data-ust="<?= Apps::UST_SATZ ?>">
        <legend class="sr-only">Pakete</legend>
        <?php $zwTexte = ['monatlich' => 'Jeden Monat am 1. für den laufenden Monat; ein angebrochener erster Monat ist kostenfrei.',
                          'jaehrlich' => 'Einmal im Jahr für 12 Monate im Voraus, mit ' . AbrechnungPlan::RABATT_PROZENT . ' % Jahresrabatt; die erste Rechnung kommt gleich per E-Mail.'];
              require __DIR__ . '/../includes/paket-auswahl.php'; ?>
      </fieldset>
      <label class="mt-5 flex items-start gap-2 text-sm">
        <input type="checkbox" name="agb" value="1" class="mt-0.5 size-4 shrink-0 accent-akzent" required<?= !empty($_POST['agb']) ? ' checked' : '' ?>>
        <span>Ich bestätige die <a href="<?= e(url(Agb::DATEI)) ?>" target="_blank" rel="noopener" class="font-medium text-akzent-lesbar underline underline-offset-2">AGB (PDF)</a> und die <a href="<?= e(url(Avv::DATEI)) ?>" target="_blank" rel="noopener" class="font-medium text-akzent-lesbar underline underline-offset-2">Auftragsverarbeitungsvereinbarung (PDF)</a> und beauftrage die gewählten Pakete kostenpflichtig.</span>
      </label>
    </div>
  </section>
  <div class="flex justify-end">
    <button class="btn btn-primaer">Kostenpflichtig Kunde werden</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
