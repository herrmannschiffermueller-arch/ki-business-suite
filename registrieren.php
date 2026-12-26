<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/eingang.php';

if ((new Auth(db()))->aktuell() !== null) {
    umleiten('index.php');
}

$fehler = '';
$eingegangen = null;
$kennungNeu = '';
$kostenNeu = null;
$preise = Apps::preise(db());
// Kostenloser Testzeitraum: die Apps des Pakets für 30 Tage
$test = istPost() && !empty($_POST['test']);
$zahlungsweise = Apps::zahlungsweise(istPost() ? (string)($_POST['zahlungsweise'] ?? '') : 'monatlich');
$w = array_merge(array_fill_keys(array_keys(Organisationen::FELDER), ''), [
    'land' => 'Deutschland', 'thema' => 'hanse', 'thema_primaer' => '', 'thema_akzent' => '', 'fibu_modus' => 'euer', 'kontenrahmen' => Kontenrahmen::STANDARD,
    'kleinunternehmer' => '', 'admin_name' => '', 'admin_email' => '', 'benutzername' => '',
]);

if (istPost()) {
    csrfPruefen();
    foreach ($w as $k => $_) {
        $w[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $logo = null;
    try {
        if (empty($_POST['einwilligung'])) {
            throw new EingabeFehler('Bitte bestätigen Sie, dass die Daten Ihrer Organisation gespeichert werden dürfen.');
        }
        if (empty($_POST['agb'])) {
            throw new EingabeFehler('Bitte akzeptieren Sie die Allgemeinen Geschäftsbedingungen – ohne Zustimmung ist keine Registrierung möglich.');
        }
        Captcha::pruefen(db(), $_POST);
        Organisationen::pruefen($w);
        $admin = ['name' => $w['admin_name'], 'email' => $w['admin_email'], 'benutzername' => $w['benutzername'],
            'passwort' => (string)($_POST['passwort'] ?? ''), 'passwort2' => (string)($_POST['passwort2'] ?? '')];
        Benutzer::pruefeNeu($admin);
        $logo = Logo::speichern($_FILES['logo'] ?? null);
        if ($w['thema'] === 'logo' && $logo === null) {
            throw new EingabeFehler('Für das Thema „Aus dem Logo“ bitte ein Logo hochladen.');
        }
        [$orgId] = (new Organisationen(db()))->registrieren($w, $admin, $logo, true);
        // Das Paket ergibt sich aus der Rechtsform
        $paket = [Apps::paketFuer($w['rechtsform'])];
        if ($test) {
            Apps::testStarten(db(), $orgId, $paket);
        } else {
            Apps::paketeSpeichern(db(), $orgId, $paket);
            Apps::zahlungsweiseSpeichern(db(), $orgId, $zahlungsweise);
        }
        $schluessel = Freigabe::schluesselErzeugen(db(), $orgId);
        $org = (new Organisationen(db()))->nachId($orgId);
        $kostenNeu = Apps::kostenFuerOrg($preise, $org) + ($test ? ['test' => true] : ['zahlungsweise' => $zahlungsweise]);
        try {
            Mail::senden(Freigabe::empfaenger(), '', Freigabe::anfrageMail($org, $admin, absoluteUrl('freigabe.php', ['org' => $orgId, 's' => $schluessel]), $kostenNeu));
        } catch (Throwable $mailFehler) {
            // Die Registrierung bleibt gespeichert; der Betreiber sieht sie im Fehlerprotokoll.
            error_log('[KBS] Freigabe-Mail für Organisation ' . $orgId . ' nicht gesendet: ' . $mailFehler->getMessage());
            @file_put_contents(KBS_WURZEL . '/daten/fehler.log', date('c') . ' Freigabe-Mail für Organisation ' . $orgId . ' nicht gesendet: ' . $mailFehler->getMessage() . "
", FILE_APPEND);
        }
        try {
            // Ohne Rechnung: die erste kommt mit dem Vertragsstart (PlattformAbrechnung::vertragsstart() bei der Freischaltung)
            Mail::senden($w['admin_email'], $w['admin_name'], Freigabe::eingangMail($org, $admin, absoluteUrl('anmelden.php'), $kostenNeu));
        } catch (Throwable $mailFehler) {
            error_log('[KBS] Eingangs-Mail für Organisation ' . $orgId . ' nicht gesendet: ' . $mailFehler->getMessage());
        }
        $eingegangen = $w['name'];
        $kennungNeu = (string)$org['kennung'];
    } catch (EingabeFehler $ex) {
        Logo::loeschen($logo);
        $fehler = $ex->getMessage();
    }
}

function feld(array $w, string $name, string $label, string $typ = 'text', string $extra = '', string $hilfe = ''): string
{
    $pflicht = (Organisationen::FELDER[$name][2] ?? false) || str_contains($extra, 'required');
    // Spracheingabe (assets/js/spracheingabe.js): Art der Nachbearbeitung je Feld, sonst Text
    $sprache = ['email' => 'email', 'website' => 'website', 'telefon' => 'telefon', 'plz' => 'plz',
        'steuernummer' => 'steuernummer', 'ust_id' => 'kennung', 'iban' => 'kennung', 'bic' => 'kennung'][$name] ?? 'text';
    $html = '<div><label class="label" for="f-' . e($name) . '">' . e($label) . ($pflicht ? ' <span class="text-akzent-lesbar" aria-hidden="true">*</span>' : '') . '</label>'
        . '<input class="input" id="f-' . e($name) . '" name="' . e($name) . '" type="' . e($typ) . '" value="' . e($w[$name] ?? '') . '" data-sprache="' . $sprache . '"'
        . ($pflicht && !str_contains($extra, 'required') ? ' required' : '') . ' ' . $extra . '>';
    if ($hilfe !== '') {
        $html .= '<p class="hilfe">' . e($hilfe) . '</p>';
    }
    return $html . '</div>';
}

// Erst im Erscheinungsbild der Suite; das gewählte Thema zeigt die Seite, sobald es ausgewählt wird
// (nach einem Fehler beim Absenden gleich mit dem gewählten Thema).
$themaVorschau = istPost() && $eingegangen === null;
eingangKopf('Organisation registrieren', array_key_exists($w['thema'], Themen::THEMEN) && $w['thema'] !== 'logo' ? $w['thema'] : 'hanse', 'seite-wechsel waben-seite',
    $themaVorschau ? null : suiteCss());
?>
<header class="sticky top-0 z-10 bg-flaeche/85 backdrop-blur">
  <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-3 px-4 sm:px-6">
    <a href="<?= e(url('anmelden.php')) ?>" class="flex items-center gap-2.5 no-underline" aria-label="KI Business Suite – zur Anmeldung"><?= suiteMarke() ?></a>
    <a href="<?= e(url('anmelden.php')) ?>" class="btn btn-geist btn-klein"><span class="hidden sm:inline">Schon registriert?&nbsp;</span>Anmelden</a>
  </div>
  <?= suiteLinie() ?>
</header>

<div class="mx-auto max-w-4xl rounded-2xl border border-linie bg-flaeche px-4 pb-20 pt-10 sm:px-8" style="width:calc(100% - 1.5rem);margin-block:1.5rem">
  <div class="mx-auto max-w-3xl text-center">
    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-[#085ec6]">Intelligente und automatisierte Lösungen für Unternehmen</p>
    <h1 class="mt-3 text-[2.2rem] font-bold leading-tight tracking-tight sm:text-[2.6rem]">Organisation registrieren<img src="<?= e(asset('img/kbs-zeichen.webp')) ?>" width="228" height="251" alt="" style="display:inline-block;height:1.5em;width:auto;margin-left:.35em;vertical-align:-.45em"></h1>
    <p class="mt-3 text-justify text-[15px] leading-relaxed text-leise hyphens-auto">Legen Sie Ihre Organisation an, wobei man die meisten der Daten per Sprache eingeben kann. Sie werden ihr erster Administrator und können danach weitere Benutzer einladen. Nach dem Absenden wird die Registrierung geprüft und freigeschaltet; Sie bekommen dann eine <span class="whitespace-nowrap">E-Mail</span>. Alle Angaben lassen sich später unter „Einstellungen“ ändern.</p>
    <p class="mt-3 text-justify text-[15px] leading-relaxed text-leise hyphens-auto">Gerne unterstütze ich Sie bei Bedarf (auch schon während der kostenlosen <?= Apps::TEST_TAGE ?>-tägigen Testphase) zu den Grundeinstellungen, damit Sie alle Möglichkeiten der KI Business Suite umfangreich kennen lernen und später nutzen können.</p>
  </div>

  <?php if ($eingegangen !== null): ?>
    <div class="mx-auto mt-10 max-w-2xl rounded-2xl border border-linie bg-flaeche p-6 shadow-sm sm:p-8" role="status">
      <h2 class="font-kopf text-xl font-semibold text-tinte">Danke – Ihre Registrierung ist eingegangen.</h2>
      <p class="mt-3 text-[15px] leading-relaxed text-text">Die Organisation „<?= e($eingegangen) ?>“ ist angelegt und wird jetzt geprüft. Sobald sie freigeschaltet ist, bekommen Sie eine E-Mail an <strong class="font-medium"><?= e($w['admin_email']) ?></strong> und können sich mit Ihrem Benutzernamen „<?= e($w['benutzername']) ?>“ anmelden.</p>
      <div class="mt-5 rounded-xl border border-akzent/40 bg-akzent-hauch/60 px-5 py-4">
        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-leise">Ihre Organisations-ID</p>
        <p class="mt-1 font-mono text-2xl font-bold tracking-wider text-tinte"><?= e($kennungNeu) ?></p>
        <p class="mt-1 text-sm text-leise">Sie brauchen sie bei jeder Anmeldung zusätzlich zu Benutzername und Passwort. Wir haben sie Ihnen auch per E-Mail geschickt.</p>
      </div>
      <?php if ($kostenNeu !== null && !empty($kostenNeu['test'])): ?>
        <div class="mt-5 rounded-xl border border-linie px-5 py-4">
          <p class="text-xs font-semibold uppercase tracking-[0.14em] text-leise">Kostenloser Testzeitraum</p>
          <p class="mt-1 text-sm text-text"><?= Apps::TEST_TAGE ?> Tage ab der Freischaltung, <?= e(Apps::testUmfang($kostenNeu['pakete'] ?? null)) ?> freigeschaltet. Danach wählen Sie unter „Kunde werden“ die Zahlungsweise, damit Ihre Organisation weiterarbeiten kann.</p>
        </div>
      <?php elseif ($kostenNeu !== null): ?>
        <div class="mt-5">
          <p class="text-xs font-semibold uppercase tracking-[0.14em] text-leise">Ihr Paket</p>
          <ul class="mt-2 divide-y divide-linie rounded-xl border border-linie text-sm">
            <?php foreach ($kostenNeu['apps'] as [, $appName, $cent]): ?>
              <li class="flex justify-between gap-4 px-4 py-2"><span><?= e($appName) ?></span><span class="tabular-nums"><?= e(Apps::preisText($cent)) ?></span></li>
            <?php endforeach; ?>
            <li class="flex justify-between gap-4 bg-papier/60 px-4 py-2 font-semibold text-tinte"><span>Monatlich</span><span class="tabular-nums"><?= e(Apps::preisText($kostenNeu['netto'])) ?> zzgl. USt</span></li>
            <?php $abNeu = Apps::abrechnung($kostenNeu); ?>
            <li class="flex justify-between gap-4 px-4 py-2 text-tinte"><span><?= e(Apps::ZAHLUNGSWEISEN[$abNeu['zahlungsweise']]) ?></span><span class="tabular-nums"><?= e(Apps::preisText($abNeu['brutto'])) ?> brutto <?= $abNeu['monate'] > 1 ? 'pro Jahr, ' . e(Apps::rabattHinweis()) : 'pro Monat' ?></span></li>
          </ul>
          <p class="mt-1.5 text-xs text-leise"><?= e(Apps::preisText($kostenNeu['brutto'])) ?> brutto pro Monat inkl. <?= Apps::UST_SATZ ?> % USt. Die Übersicht steht auch in der E-Mail.<?php if (PlattformAbrechnung::ersteRechnungSatz($kostenNeu) !== ''): ?> <?= $abNeu['monate'] > 1 ? 'Die erste Rechnung kommt mit der Freischaltung per E-Mail.' : 'Erfolgt die Freischaltung am 1. eines Monats, kommt die erste Rechnung gleich mit ihr; sonst ist der angebrochene Monat kostenfrei und die erste Rechnung kommt am 1. des Folgemonats.' ?> Zahlbar innerhalb von <?= RegistrierungsRechnung::ZAHLUNGSZIEL_TAGE ?> Tagen.<?php endif; ?></p>
        </div>
      <?php endif; ?>
      <a href="<?= e(url('anmelden.php')) ?>" class="btn btn-geist mt-6">Zur Anmeldung</a>
    </div>
  </div>
<?php eingangFuss(); return; endif; ?>
  <?php if ($fehler !== ''): ?>
    <div class="hinweis hinweis-fehler mx-auto mt-6 max-w-2xl" role="alert"><?= e($fehler) ?></div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data" class="mx-auto mt-10 max-w-3xl" data-mit-captcha id="registrierung"<?= $themaVorschau ? ' data-thema-vorschau' : '' ?>>
    <?= csrfFeld() ?>
    <input type="hidden" name="MAX_FILE_SIZE" value="<?= Logo::MAX_BYTES ?>">
    <div class="space-y-12">

      <fieldset class="grid gap-x-5 gap-y-4 sm:grid-cols-2">
        <legend class="mb-4 flex items-baseline gap-3 font-kopf text-xl font-semibold text-tinte"><span class="text-sm font-medium text-akzent-lesbar">1</span> Organisation</legend>
        <div class="sm:col-span-2"><?= feld($w, 'name', 'Name der Organisation', 'text', 'autocomplete="organization" data-vorschau-name maxlength="150"') ?></div>
        <div>
          <label class="label" for="f-rechtsform">Rechtsform</label>
          <select class="select" id="f-rechtsform" name="rechtsform"><option value="">– bitte wählen –</option><?= optionen(array_combine(Organisationen::RECHTSFORMEN, Organisationen::RECHTSFORMEN), $w['rechtsform']) ?></select>
        </div>
        <div><label class="label" for="f-branche">Branche</label><?= Branchen::auswahl((string)$w['branche']) ?></div>
        <?= feld($w, 'email', 'E-Mail der Organisation', 'email', 'autocomplete="email" maxlength="190"') ?>
        <?= feld($w, 'telefon', 'Telefon', 'tel', 'autocomplete="tel" maxlength="40"') ?>
        <div class="sm:col-span-2"><?= feld($w, 'website', 'Website', 'text', 'inputmode="url" maxlength="190" placeholder="www.beispiel.de"') ?></div>
        <div class="sm:col-span-2"><?= feld($w, 'geschaeftsfuehrung', 'Geschäftsführung / Vorstand', 'text', 'maxlength="150"', 'Erscheint auf Rechnungen.') ?></div>
      </fieldset>

      <fieldset class="grid gap-x-5 gap-y-4 sm:grid-cols-6">
        <legend class="mb-4 flex items-baseline gap-3 font-kopf text-xl font-semibold text-tinte"><span class="text-sm font-medium text-akzent-lesbar">2</span> Anschrift, Steuern und Bank</legend>
        <div class="sm:col-span-6"><?= feld($w, 'strasse', 'Straße und Hausnummer', 'text', 'autocomplete="street-address" maxlength="150"') ?></div>
        <div class="sm:col-span-2"><?= feld($w, 'plz', 'PLZ', 'text', 'autocomplete="postal-code" inputmode="numeric" maxlength="10"') ?></div>
        <div class="sm:col-span-4"><?= feld($w, 'ort', 'Ort', 'text', 'autocomplete="address-level2" maxlength="100"') ?></div>
        <div class="sm:col-span-3"><div><label class="label" for="f-land">Land</label><?= Laender::auswahl((string)$w['land']) ?></div></div>
        <div class="sm:col-span-3"><?= feld($w, 'handelsregister', Organisationen::registerBezeichnung($w['rechtsform']), 'text', 'maxlength="100" placeholder="z. B. ' . ($w['rechtsform'] === Apps::VEREIN_RECHTSFORM ? 'VR' : 'HRB') . ' 1234, AG Ansbach"') ?></div>
        <div class="sm:col-span-3"><?= feld($w, 'steuernummer', 'Steuernummer', 'text', 'maxlength="30"') ?></div>
        <div class="sm:col-span-3"><?= feld($w, 'ust_id', 'USt-IdNr.', 'text', 'maxlength="20" placeholder="DE123456789"') ?></div>
        <div class="sm:col-span-6">
          <label class="flex items-start gap-3 rounded-lg border border-linie bg-flaeche px-4 py-3 text-sm">
            <input type="checkbox" name="kleinunternehmer" value="1" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]" <?= $w['kleinunternehmer'] !== '' ? 'checked' : '' ?>>
            <span><span class="font-medium text-tinte">Kleinunternehmer nach § 19 UStG</span><br><span class="text-leise">Rechnungen ohne Umsatzsteuer, Buchungen ohne Steueraufteilung.</span></span>
          </label>
        </div>
        <div class="sm:col-span-2"><?= feld($w, 'bank', 'Bank', 'text', 'maxlength="100"') ?></div>
        <div class="sm:col-span-4"><?= feld($w, 'iban', 'IBAN', 'text', 'maxlength="42" autocomplete="off" spellcheck="false"') ?></div>
        <div class="sm:col-span-2"><?= feld($w, 'bic', 'BIC', 'text', 'maxlength="11" autocomplete="off" spellcheck="false"') ?></div>
      </fieldset>

      <fieldset>
        <legend class="mb-2 flex items-baseline gap-3 font-kopf text-xl font-semibold text-tinte"><span class="text-sm font-medium text-akzent-lesbar">3</span> Erscheinungsbild</legend>
        <p class="mb-5 text-sm text-leise">Wählen Sie Farben und Schriften. Die Seite zeigt sofort, wie es aussieht.</p>

        <?php $themaGewaehlt = $w['thema']; $themaPrimaer = $w['thema_primaer']; $themaAkzent = $w['thema_akzent']; require __DIR__ . '/includes/themen-karten.php'; ?>
      </fieldset>

      <fieldset id="app-auswahl" data-ust="<?= Apps::UST_SATZ ?>">
        <legend class="mb-2 flex items-baseline gap-3 font-kopf text-xl font-semibold text-tinte"><span class="text-sm font-medium text-akzent-lesbar">4</span> Ihr Paket</legend>
        <p class="mb-4 text-sm text-leise">Das Paket richtet sich nach der Rechtsform: Eingetragene Vereine erhalten die Vereinsverwaltung, alle anderen das Komplette Paket. Sie buchen es direkt oder testen es zuerst kostenlos. Preis pro Monat, netto zzgl. <?= Apps::UST_SATZ ?> % USt.</p>
        <label class="app-karte mb-5 flex cursor-pointer items-start gap-3 rounded-xl border border-linie bg-flaeche p-4 hover:border-akzent/60 has-[:checked]:border-akzent has-[:checked]:bg-akzent-hauch/40">
          <input type="checkbox" name="test" value="1" id="app-test" class="mt-0.5 size-4 shrink-0 accent-akzent"<?= $test ? ' checked' : '' ?>>
          <span class="min-w-0 flex-1">
            <span class="flex items-baseline justify-between gap-3"><span class="font-medium text-tinte">Kostenloser Testzeitraum</span><span class="shrink-0 text-sm font-medium tabular-nums text-tinte">0,00 €<span class="text-xs font-normal text-leise"> / <?= Apps::TEST_TAGE ?> Tage</span></span></span>
            <span class="mt-0.5 block text-xs leading-snug text-leise"><?= Apps::TEST_TAGE ?> Tage ab der Freischaltung mit allen Apps Ihres Pakets. Danach wählen Sie unter „Kunde werden“ die Zahlungsweise; bis dahin sind die Apps gesperrt, Ihre Daten bleiben erhalten.</span>
          </span>
        </label>
        <?php $zwTexte = ['monatlich' => 'Jeden Monat am 1. für den laufenden Monat; ein angebrochener erster Monat ist kostenfrei.',
                          'jaehrlich' => 'Einmal im Jahr für 12 Monate im Voraus, mit ' . AbrechnungPlan::RABATT_PROZENT . ' % Jahresrabatt; die erste Rechnung kommt mit der Freischaltung.'];
              $paket = Apps::paketFuer($w['rechtsform']);
              $alleKarten = true;
              require __DIR__ . '/includes/paket-auswahl.php'; ?>
      </fieldset>

      <fieldset data-nur-mit-app="fibu">
        <legend class="mb-2 flex items-baseline gap-3 font-kopf text-xl font-semibold text-tinte"><span class="text-sm font-medium text-akzent-lesbar">5</span> Buchführung</legend>
        <p class="mb-4 text-sm text-leise">Wie führt Ihre Organisation ihre Bücher, und mit welchem Kontenrahmen? Solange noch nichts gebucht ist, lässt sich beides in der FIBU ändern.</p>
        <div class="grid gap-3 sm:grid-cols-3">
          <?php foreach (['euer' => ['EÜR', 'Einnahmen-Überschuss-Rechnung – für Freiberufler, Kleingewerbe und Vereine.'],
                          'doppik' => ['Doppelte Buchführung', 'Soll und Haben mit Kontenplan, GuV, Bilanz und UStVA – für GmbH, UG und Kaufleute.'],
                          '' => ['Später entscheiden', 'Die FIBU fragt beim ersten Öffnen nach.']] as $wert => [$name, $text]): ?>
            <label class="thema-karte block cursor-pointer rounded-xl border border-linie bg-flaeche p-4">
              <input type="radio" name="fibu_modus" value="<?= e($wert) ?>" class="sr-only" <?= $w['fibu_modus'] === $wert ? 'checked' : '' ?>>
              <span class="block font-medium text-tinte"><?= e($name) ?></span>
              <span class="mt-1 block text-xs leading-snug text-leise"><?= e($text) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <p class="label mt-5" id="kr-titel">Kontenrahmen</p>
        <div class="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-labelledby="kr-titel">
          <?php foreach (Kontenrahmen::NAMEN as $wert => $name): ?>
            <label class="thema-karte block cursor-pointer rounded-xl border border-linie bg-flaeche p-4">
              <input type="radio" name="kontenrahmen" value="<?= e($wert) ?>" class="sr-only" <?= $w['kontenrahmen'] === $wert ? 'checked' : '' ?>>
              <span class="block font-medium text-tinte"><?= e($name) ?></span>
              <span class="mt-1 block text-xs leading-snug text-leise"><?= e(Kontenrahmen::BESCHREIBUNG[$wert]) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>

      <fieldset class="grid gap-x-5 gap-y-4 sm:grid-cols-2">
        <legend class="mb-2 flex items-baseline gap-3 font-kopf text-xl font-semibold text-tinte"><span class="text-sm font-medium text-akzent-lesbar">6</span> Ihr Zugang</legend>
        <p class="text-sm text-leise sm:col-span-2">Damit melden Sie sich künftig an. Sie sind Administrator Ihrer Organisation.</p>
        <div><label class="label" for="f-admin_name">Ihr Name <span class="text-akzent-lesbar" aria-hidden="true">*</span></label><input class="input" id="f-admin_name" name="admin_name" data-sprache="text" value="<?= e($w['admin_name']) ?>" autocomplete="name" maxlength="120" required></div>
        <div><label class="label" for="f-admin_email">Ihre E-Mail <span class="text-akzent-lesbar" aria-hidden="true">*</span></label><input class="input" id="f-admin_email" name="admin_email" data-sprache="email" type="email" value="<?= e($w['admin_email']) ?>" autocomplete="email" maxlength="190" required></div>
        <div class="sm:col-span-2">
          <label class="label" for="f-benutzername">Benutzername <span class="text-akzent-lesbar" aria-hidden="true">*</span></label>
          <input class="input" id="f-benutzername" name="benutzername" data-sprache="benutzer" value="<?= e($w['benutzername']) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" pattern="[a-zA-Z0-9][a-zA-Z0-9._\-]{2,59}" maxlength="60" required>
          <p class="hilfe">3 bis 60 Zeichen: Buchstaben, Ziffern, Punkt, Binde- und Unterstrich. Muss in der ganzen Suite eindeutig sein.</p>
        </div>
        <div><label class="label" for="f-passwort">Passwort <span class="text-akzent-lesbar" aria-hidden="true">*</span></label><?= passwortFeld('f-passwort', 'passwort', 'new-password', 'minlength="' . Benutzer::MIN_PASSWORT . '" required') ?><p class="hilfe">Mindestens <?= Benutzer::MIN_PASSWORT ?> Zeichen, mit Ziffer oder Sonderzeichen.</p></div>
        <div><label class="label" for="f-passwort2">Passwort wiederholen <span class="text-akzent-lesbar" aria-hidden="true">*</span></label><?= passwortFeld('f-passwort2', 'passwort2', 'new-password', 'minlength="' . Benutzer::MIN_PASSWORT . '" required') ?></div>
      </fieldset>

      <div class="space-y-4 border-t border-linie pt-8">
        <label class="flex items-start gap-3 text-sm">
          <input type="checkbox" name="einwilligung" value="1" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]" required>
          <span class="text-leise">Ich bin berechtigt, die Organisation zu registrieren, und willige ein, dass ihre Daten zum Betrieb der Suite gespeichert werden.</span>
        </label>
        <label class="flex items-start gap-3 text-sm">
          <input type="checkbox" name="agb" value="1" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]" required<?= istPost() && !empty($_POST['agb']) ? ' checked' : '' ?>>
          <span class="text-leise">Ich habe die <a href="<?= e(url(Agb::DATEI)) ?>" target="_blank" rel="noopener" class="font-medium text-akzent-lesbar underline underline-offset-2">Allgemeinen Geschäftsbedingungen (PDF)</a> einschließlich der <a href="<?= e(url(Avv::DATEI)) ?>" target="_blank" rel="noopener" class="font-medium text-akzent-lesbar underline underline-offset-2">Auftragsverarbeitungsvereinbarung nach Art. 28 DSGVO (PDF)</a> gelesen und akzeptiere sie. Ohne Zustimmung zu den AGB ist keine Registrierung möglich. <span class="text-akzent-lesbar" aria-hidden="true">*</span></span>
        </label>
        <div class="max-w-md"><?= captchaFeld() ?></div>
        <button type="submit" class="btn btn-akzent btn-gross w-full sm:w-auto sm:px-10">Organisation registrieren</button>
      </div>
    </div>
  </form>
</div>
<?php eingangFuss(['js/captcha.js', 'js/registrierung.js', 'js/branche.js', 'js/app-auswahl.js', 'js/passwort-auge.js', 'js/spracheingabe.js']);
