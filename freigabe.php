<?php
// Freigabe einer neuen Registrierung über den Link aus der Freigabe-Mail (Organisation + geheimer Schlüssel).
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/eingang.php';

$orgId = (int)($_POST['org'] ?? $_GET['org'] ?? 0);
$schluessel = (string)($_POST['s'] ?? $_GET['s'] ?? '');
$ergebnis = null;   // ['art' => ok|fehler, 'titel' => …, 'text' => …]

if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    if ($aktion === 'genehmigen' && ($org = Freigabe::genehmigen(db(), $orgId, $schluessel)) !== null) {
        $text = 'Die Organisation „' . $org['name'] . '“ ist freigeschaltet. ';
        try {
            Mail::senden((string)$org['admin']['email'], (string)$org['admin']['name'], Freigabe::bestaetigungMail($org, $org['admin'], absoluteUrl('anmelden.php')));
            $text .= 'Der Administrator ' . $org['admin']['name'] . ' wurde per E-Mail an ' . $org['admin']['email'] . ' benachrichtigt.';
        } catch (Throwable $ex) {
            error_log('[KBS] Freischalt-Mail für Organisation ' . $orgId . ' nicht gesendet: ' . $ex->getMessage());
            $text .= 'Die Benachrichtigung an ' . $org['admin']['email'] . ' ließ sich nicht senden – bitte selbst Bescheid geben.';
        }
        // Vertragsstart: Jahreskunden bekommen ihre erste Rechnung sofort (Fehler brechen die Freischaltung nicht ab)
        PlattformAbrechnung::vertragsstart(db(), (int)$org['id']);
        $ergebnis = ['art' => 'ok', 'titel' => 'Genehmigt', 'text' => $text];
    } elseif ($aktion === 'ablehnen' && ($org = Freigabe::ablehnen(db(), $orgId, $schluessel)) !== null) {
        Logo::loeschen($org['logo_datei'] ?: null);
        $ergebnis = ['art' => 'ok', 'titel' => 'Abgelehnt', 'text' => 'Die Registrierung „' . $org['name'] . '“ wurde abgelehnt und mit allen Angaben gelöscht. Der Benutzername ist wieder frei.'];
    } else {
        $ergebnis = ['art' => 'fehler', 'titel' => 'Nicht mehr möglich', 'text' => 'Diese Registrierung wurde schon bearbeitet oder der Link ist ungültig.'];
    }
}

$org = $ergebnis === null ? Freigabe::finden(db(), $orgId, $schluessel) : null;
if ($ergebnis === null && $org === null) {
    $ergebnis = ['art' => 'fehler', 'titel' => 'Link ungültig', 'text' => 'Diese Registrierung wurde schon bearbeitet oder der Link ist ungültig.'];
}

eingangKopf('Registrierung freigeben', 'hanse', '', suiteCss());
?>
<header class="bg-flaeche/85">
  <div class="mx-auto flex h-16 max-w-3xl items-center gap-2.5 px-4 sm:px-6"><?= suiteMarke() ?></div>
  <?= suiteLinie() ?>
</header>

<main class="mx-auto max-w-3xl px-4 pb-20 pt-10 sm:px-6">
  <p class="text-xs font-semibold uppercase tracking-[0.18em] text-[#085ec6]">Betreiber-Freigabe</p>
  <h1 class="mt-3 text-[2rem] font-bold leading-tight tracking-tight">Registrierung freigeben</h1>

  <?php if ($ergebnis !== null): ?>
    <div class="hinweis <?= $ergebnis['art'] === 'ok' ? 'hinweis-ok' : 'hinweis-fehler' ?> mt-6" role="<?= $ergebnis['art'] === 'ok' ? 'status' : 'alert' ?>">
      <strong class="font-semibold"><?= e($ergebnis['titel']) ?>.</strong> <?= e($ergebnis['text']) ?>
    </div>
  <?php else:
      $zeilen = [
          'Organisation' => $org['name'] . ($org['rechtsform'] !== '' ? ' (' . $org['rechtsform'] . ')' : ''),
          'Branche' => $org['branche'],
          'Anschrift' => trim($org['strasse'] . ', ' . trim($org['plz'] . ' ' . $org['ort']) . ', ' . $org['land'], ', '),
          'E-Mail' => $org['email'],
          'Telefon' => $org['telefon'],
          'Website' => $org['website'],
          'Geschäftsführung' => $org['geschaeftsfuehrung'],
          'Administrator' => $org['admin']['name'] . ' · ' . $org['admin']['email'],
          'Benutzername' => $org['admin']['benutzername'],
          'Buchführung' => (['euer' => 'EÜR', 'doppik' => 'Doppelte Buchführung'][$org['fibu_modus'] ?? ''] ?? 'später entscheiden') . ' · ' . Kontenrahmen::name(Kontenrahmen::vonOrg($org)),
          'Registriert am' => date('d.m.Y, H:i', strtotime((string)$org['erstellt_am'])) . ' Uhr',
      ]; ?>
    <p class="mt-3 text-[15px] leading-relaxed text-leise">Diese Organisation hat sich selbst registriert und wartet auf die Freigabe. Bis dahin kann sich niemand aus ihr anmelden.</p>

    <div class="mt-8 overflow-hidden rounded-2xl border border-linie bg-flaeche shadow-sm">
      <dl class="divide-y divide-linie text-sm">
        <?php foreach ($zeilen as $bezeichnung => $wert): if (trim((string)$wert) === '') continue; ?>
          <div class="grid gap-1 px-5 py-3 sm:grid-cols-[180px_minmax(0,1fr)] sm:gap-4">
            <dt class="text-leise"><?= e($bezeichnung) ?></dt>
            <dd class="break-words text-tinte"><?= e((string)$wert) ?></dd>
          </div>
        <?php endforeach; ?>
      </dl>
    </div>

    <form method="post" class="mt-8 flex flex-col gap-3 sm:flex-row">
      <?= csrfFeld() ?>
      <input type="hidden" name="org" value="<?= (int)$org['id'] ?>">
      <input type="hidden" name="s" value="<?= e($schluessel) ?>">
      <button type="submit" name="aktion" value="genehmigen" class="btn btn-akzent btn-gross sm:px-10">Genehmigen</button>
      <button type="submit" name="aktion" value="ablehnen" class="btn btn-geist btn-gross" data-bestaetigen="Registrierung ablehnen und alle Angaben löschen?">Ablehnen und löschen</button>
    </form>
    <p class="mt-3 text-xs text-leise">Genehmigen schaltet die Organisation frei und benachrichtigt den Administrator per E-Mail. Ablehnen löscht die Registrierung endgültig.</p>
  <?php endif; ?>
</main>
<?php eingangFuss(['js/app.js']);
