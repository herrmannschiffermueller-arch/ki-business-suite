<?php
declare(strict_types=1);
// Kunden-Organisation: gebuchte Apps und Zahlungsweise ansehen und ändern; Kosten vorher/nachher, Mail an den Betreiber (KundeWerden::appsAendern).
// Neues gilt sofort, Abbestelltes und ein Wechsel der Zahlungsweise zum Ende des Monats bzw. der Laufzeit (PaketWechsel); Vormerkungen mit Datum.
// Dazu den Vertrag kündigen bzw. eine laufende Kündigung zurücknehmen (Kuendigung).
require __DIR__ . '/_einstellungen.php';
adminPflicht();
$orgId = (int)$ich['org']['id'];
$org = (new Organisationen(db()))->nachId($orgId);
if ($org === null || Apps::imTestmodus($org)) {
    umleiten('einstellungen/kunde-werden.php');
}
$preise = Apps::preiseFuer(Apps::preise(db()), $org);
$aktuell = KundeWerden::aktuelleKosten(db(), $org);
// Geplanter Stand samt Vormerkungen: Vorauswahl des Formulars (sonst nähme erneutes Speichern eine Abbestellung zurück)
$geplant = KundeWerden::aktuelleKosten(db(), PaketWechsel::geplant($org));
$fehler = '';
$aktion = istPost() ? (string)($_POST['aktion'] ?? '') : '';
$auswahlGesendet = istPost() && $aktion === ''; // nur das Paketformular schickt keine Aktion
$paketeEingabe = $auswahlGesendet ? array_values(array_filter((array)($_POST['pakete'] ?? []), 'is_string')) : $geplant['pakete'];
$paketeGewaehlt = Apps::pakete($paketeEingabe);
$zusatzGewaehlt = $auswahlGesendet ? array_values(array_filter((array)($_POST['zusatz'] ?? []), 'is_string')) : $geplant['zusatz'];
$zahlungsweise = $auswahlGesendet ? Apps::zahlungsweise((string)($_POST['zahlungsweise'] ?? '')) : $geplant['zahlungsweise'];
$kuendigungen = new Kuendigung(db());

if (istPost()) {
    csrfPruefen();
    try {
        if ($aktion === 'kuendigen') {
            $neu = $kuendigungen->kuendigen($orgId, $ich['benutzer'], (string)($_POST['passwort'] ?? ''), (string)($_POST['kennung'] ?? ''));
            flash('Der Vertrag ist zum ' . Kuendigung::datumText($neu['vertragsende']) . ' gekündigt. Die Bestätigung geht per E-Mail an dich, der Betreiber der KI Business Suite ist informiert.');
        } elseif ($aktion === 'kuendigung_zuruecknehmen') {
            $vorher = $kuendigungen->laufende($orgId);
            $kuendigungen->zuruecknehmen($orgId, $ich['benutzer'], (string)($_POST['passwort'] ?? ''));
            $wechsel = $vorher !== null ? KuendigungMail::wechselEntfallen($vorher) : '';
            flash('Die Kündigung ist zurückgenommen. Euer Vertrag läuft unverändert weiter.' . ($wechsel !== '' ? ' ' . $wechsel : ''));
        } else {
            if (empty($_POST['bestaetigt'])) {
                throw new EingabeFehler('Bitte bestätige, dass die geänderte Auswahl zu den angezeigten Preisen gelten soll.');
            }
            $erg = KundeWerden::appsAendern(db(), $orgId, $paketeEingabe, $zusatzGewaehlt, $zahlungsweise, $ich['benutzer']);
            flash('Die Auswahl ist gespeichert. ' . KundeWerden::wechselText($erg['wechsel']) . ' Monatliche Kosten danach: ' . Apps::preisText($erg['nachher']['netto']) . ' netto ('
                . KundeWerden::differenzText($erg['vorher']['netto'], $erg['nachher']['netto']) . '). Der Betreiber der KI Business Suite ist informiert.');
        }
        umleiten('einstellungen/apps.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$laufende = $kuendigungen->laufende($orgId);
$kuendbar = $kuendigungen->moeglich($org) === null;
// Ende bei Eingang der Kündigung heute; zurücknehmen kann der Administrator bis einschließlich Vertragsende.
$endeBeiKuendigung = $kuendbar ? Kuendigung::datumText(Kuendigung::vertragsende($aktuell['zahlungsweise'], date('Y-m-d'), Kuendigung::laufzeitBeginn($org))) : '';
$ruecknehmbar = $laufende !== null && $laufende['status'] === 'gekuendigt' && date('Y-m-d') <= $laufende['vertragsende'];

$titel = 'Apps & Kosten';
$unter = 'apps';
$zusatzSkripte = $laufende === null ? ['js/app-auswahl.js', 'js/passwort-auge.js'] : ['js/passwort-auge.js'];
require __DIR__ . '/../includes/kopf.php';
$aktuellAbr = Apps::abrechnung($aktuell);
// Vormerkungen: Abbestelltes (jetzt gebucht, künftig nicht mehr), erst später Neues (Wechsel zur Vereinsverwaltung), Zahlungsweise
$paketeAb = (string)($org['pakete_ab'] ?? '');
$kuenftig = array_column($geplant['apps'], 0);
$spaeterNeu = array_values(array_filter($geplant['apps'], fn($a) => !in_array($a[0], array_column($aktuell['apps'], 0), true)));
$zwAb = $laufende === null ? (string)($org['zahlungsweise_ab'] ?? '') : '';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="max-w-4xl space-y-6">
  <?php if ($laufende !== null): $endeText = Kuendigung::datumText($laufende['vertragsende']); ?>
    <section class="karte border-warn/60" aria-labelledby="gekuendigt-titel">
      <div class="karte-kopf"><h2 class="karte-titel" id="gekuendigt-titel">Gekündigt zum <?= e($endeText) ?></h2><span class="badge badge-warn">Kündigung läuft</span></div>
      <div class="karte-inhalt space-y-4 text-sm text-text">
        <p><?= $ruecknehmbar ? 'Bis einschließlich ' . e($endeText) . ' nutzt ihr die KI Business Suite wie gewohnt.' : 'Euer Vertrag lief bis einschließlich ' . e($endeText) . '.' ?>
          Pakete und Zahlungsweise lassen sich während der Kündigung nicht ändern.
          Nach dem Vertragsende endet der Zugang für alle Benutzer. Der Administrator bekommt per E-Mail einen Link, über den ihr eure Daten als ZIP-Datei herunterladet.
          Gelöscht werden die Daten frühestens 30 Tage nach dem Vertragsende.</p>
        <?php if ($ruecknehmbar): ?>
          <form method="post" class="grid max-w-md gap-4 border-t border-linie pt-4">
            <?= csrfFeld() ?><input type="hidden" name="aktion" value="kuendigung_zuruecknehmen">
            <p>Doch weitermachen? Bis einschließlich <?= e($endeText) ?> kannst du die Kündigung zurücknehmen.</p>
            <div><label class="label" for="passwort">Dein Passwort</label><?= passwortFeld('passwort', 'passwort', 'current-password', 'required') ?></div>
            <div><button type="submit" class="btn btn-primaer" data-bestaetigen="Kündigung zurücknehmen? Euer Vertrag läuft dann unverändert weiter.">Kündigung zurücknehmen</button></div>
          </form>
        <?php else: ?>
          <p class="border-t border-linie pt-4">Das Vertragsende ist erreicht – du kannst die Kündigung nicht mehr selbst zurücknehmen. Bitte wende dich an <a class="font-medium text-akzent-lesbar underline underline-offset-2" href="mailto:<?= e(Freigabe::empfaenger()) ?>"><?= e(Freigabe::empfaenger()) ?></a>.</p>
        <?php endif; ?>
      </div>
    </section>
  <?php endif; ?>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Aktuell gebucht</h2><span class="text-xs text-leise"><?= e(Apps::ZAHLUNGSWEISEN[$aktuell['zahlungsweise']]) ?></span></div>
    <div class="karte-inhalt">
      <?php if ($aktuell['apps'] === []): ?>
        <p class="text-sm text-leise">Derzeit ist kein Paket gebucht.</p>
      <?php else: ?>
        <ul class="divide-y divide-linie text-sm">
          <?php foreach ($aktuell['apps'] as [$schluessel, $appName, $cent]): ?>
            <li class="flex items-baseline justify-between gap-3 py-2"><span class="font-medium text-tinte"><?= e($appName) ?><?php if ($paketeAb !== '' && !in_array($schluessel, $kuenftig, true)): ?> <span class="badge badge-warn ml-1 align-middle">abbestellt zum <?= e(Kuendigung::datumText($paketeAb)) ?></span><?php endif; ?></span><span class="tabular-nums text-text"><?= e(Apps::preisText($cent)) ?> <span class="text-xs text-leise">/ Monat</span></span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <div class="mt-3 flex flex-wrap items-baseline justify-between gap-2 border-t border-linie pt-3">
        <span class="text-sm text-text">Summe</span>
        <span class="text-right">
          <span class="block font-kopf text-lg font-semibold tabular-nums text-tinte"><?= e(Apps::preisText($aktuell['netto'])) ?> <span class="text-sm font-normal text-leise">/ Monat zzgl. USt</span></span>
          <span class="block text-xs text-leise"><?= e(Apps::preisText($aktuell['brutto'])) ?> brutto<?= $aktuellAbr['monate'] > 1 ? ' · jährlich ' . e(Apps::preisText($aktuellAbr['brutto'])) . ' brutto, ' . e(Apps::rabattHinweis()) : '' ?></span>
        </span>
      </div>
      <?php if ($paketeAb !== '' || $zwAb !== ''): ?>
        <div class="mt-3 rounded-md border border-warn/40 bg-warn/10 px-3 py-2 text-sm text-tinte" role="note">
          <p class="font-medium">Vorgemerkte Änderungen</p>
          <ul class="mt-1 list-disc space-y-0.5 pl-5">
            <?php if ($paketeAb !== ''): ?>
              <li>Ab dem <?= e(Kuendigung::datumText($paketeAb)) ?> gebucht: <?= e(implode(', ', array_column($geplant['apps'], 1))) ?> (<?= e(Apps::preisText($geplant['netto'])) ?> / Monat netto)<?= $spaeterNeu !== [] ? ' – neu dabei: ' . e(implode(', ', array_column($spaeterNeu, 1))) : '' ?>.</li>
            <?php endif; ?>
            <?php if ($zwAb !== ''): ?>
              <li><?= e(Apps::ZAHLUNGSWEISEN[Apps::zahlungsweise($org['zahlungsweise_neu'] ?? null)]) ?> ab dem <?= e(Kuendigung::datumText($zwAb)) ?><?= ($org['zahlungsweise_neu'] ?? '') === 'jaehrlich' ? ' (neue Laufzeit von 12 Monaten, Jahresrechnung an diesem Tag)' : '' ?>.</li>
            <?php endif; ?>
          </ul>
          <p class="mt-1 text-xs text-leise">Bis dahin bleibt alles nutzbar wie bisher. Wählt ihr unten wieder den jetzigen Stand, entfällt die Vormerkung.</p>
        </div>
      <?php endif; ?>
    </div>
  </section>

  <?php if ($laufende === null): ?>
  <form method="post" class="space-y-6">
    <?= csrfFeld() ?>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Auswahl ändern</h2><span class="text-xs text-leise">Preise pro Paket und Monat, netto zzgl. <?= Apps::UST_SATZ ?> % USt</span></div>
      <div class="karte-inhalt">
        <p class="mb-4 text-sm text-text">
          Bucht weitere Pakete dazu oder bestellt Pakete ab – mindestens eines bleibt gebucht. Neue Pakete gelten sofort für alle Benutzer eurer Organisation;
          bei jährlicher Zahlung werden sie anteilig für die vollen Monate bis zum Laufzeitende nachberechnet. Abbestellte Pakete bleiben bis zum Monatsende
          bzw. bei jährlicher Zahlung bis zum Laufzeitende nutzbar; auch ein Wechsel der Zahlungsweise gilt erst zum Ende des laufenden Zeitraums
          (monatlich → jährlich ab dem nächsten 1.). Ein Wechsel zur oder von der Vereinsverwaltung gilt als Ganzes zum Ende. Daten abbestellter Apps bleiben
          verschlüsselt erhalten und sind nach erneuter Buchung wieder da.
        </p>
        <fieldset id="app-auswahl" data-ust="<?= Apps::UST_SATZ ?>" data-bisher="<?= (int)$geplant['netto'] ?>">
          <legend class="sr-only">Pakete</legend>
          <?php $zwTexte = ['monatlich' => 'Jeden Monat für den laufenden Monat.', 'jaehrlich' => 'Einmal im Jahr für 12 Monate im Voraus, mit ' . AbrechnungPlan::RABATT_PROZENT . ' % Jahresrabatt.'];
                $gebucht = [...$aktuell['pakete'], ...$aktuell['zusatz']];
                $bisherNetto = (int)$geplant['netto'];
                require __DIR__ . '/../includes/paket-auswahl.php'; ?>
        </fieldset>
        <label class="mt-5 flex items-start gap-2 text-sm">
          <input type="checkbox" name="bestaetigt" value="1" class="mt-0.5 size-4 shrink-0 accent-akzent" required>
          <span>Die geänderte Auswahl soll zu den angezeigten Preisen gelten – neue Pakete ab sofort, Abbestelltes und Zahlungsweise zum Ende des Zeitraums (gemäß <a href="<?= e(url(Agb::DATEI)) ?>" target="_blank" rel="noopener" class="font-medium text-akzent-lesbar underline underline-offset-2">AGB</a>).</span>
        </label>
      </div>
    </section>
    <div class="flex justify-end">
      <button class="btn btn-primaer">Auswahl speichern</button>
    </div>
  </form>
  <?php endif; ?>

  <?php if ($kuendbar): ?>
    <section class="karte" aria-labelledby="kuendigen-titel">
      <div class="karte-kopf"><h2 class="karte-titel" id="kuendigen-titel">Vertrag kündigen</h2><span class="text-xs text-leise">alle Pakete</span></div>
      <div class="karte-inhalt space-y-4 text-sm text-text">
        <p>Kündigst du heute, endet euer Vertrag am <strong class="font-semibold text-tinte"><?= e($endeBeiKuendigung) ?></strong> (<?= e(Apps::ZAHLUNGSWEISEN[$aktuell['zahlungsweise']]) ?>). Das ist der letzte Tag, an dem ihr die KI Business Suite nutzen könnt.</p>
        <ul class="list-disc space-y-1 pl-5">
          <li>Nach dem Vertragsende endet der Zugang für alle Benutzer eurer Organisation.</li>
          <li>Der Administrator bekommt per E-Mail einen Link, über den ihr eure Daten als ZIP-Datei herunterladet.</li>
          <li>Gelöscht werden die Daten frühestens 30 Tage nach dem Vertragsende.</li>
          <li>Bis einschließlich Vertragsende kannst du die Kündigung hier zurücknehmen.</li>
        </ul>
        <form method="post" class="grid max-w-md gap-4 border-t border-linie pt-4">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="kuendigen">
          <div><label class="label" for="passwort">Dein Passwort</label><?= passwortFeld('passwort', 'passwort', 'current-password', 'required') ?></div>
          <div>
            <label class="label" for="kennung">Organisations-ID zur Bestätigung</label>
            <input class="input font-mono" id="kennung" name="kennung" autocomplete="off" spellcheck="false" required maxlength="20" aria-describedby="kennung-hilfe" value="<?= $aktion === 'kuendigen' ? e((string)($_POST['kennung'] ?? '')) : '' ?>">
            <p class="hilfe" id="kennung-hilfe">Gib eure Organisations-ID ein: <span class="font-mono"><?= e((string)$org['kennung']) ?></span></p>
          </div>
          <div><button type="submit" class="btn btn-gefahr" data-bestaetigen="Vertrag wirklich zum <?= e($endeBeiKuendigung) ?> kündigen?">Vertrag kündigen</button></div>
        </form>
      </div>
    </section>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
