<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$crm = new Crm(db(), $ich['org_id']);
$kontakte = new Kontakte(db(), $ich['org_id']);

$id = (int)($_GET['id'] ?? 0);
$c = $id > 0 ? $crm->nachId($id) : null;
if ($id > 0 && $c === null) {
    http_response_code(404);
    exit('Verkaufschance nicht gefunden.');
}
$w = $c ? array_merge($c, ['wert' => Geld::format(Geld::ausDb($c['wert']))]) : [
    'titel' => '', 'kontakt_id' => '', 'ansprechpartner_id' => '', 'phase' => 'neu', 'wert' => '', 'wahrscheinlichkeit' => '', 'erwartet_am' => '', 'projektstart_am' => '',
    'naechster_schritt' => '', 'naechster_schritt_am' => '', 'verantwortlich_id' => $ich['benutzer_id'], 'notiz' => '',
    'angebot_erstellt' => 0, 'unterlagen_erstellt' => 0, 'reise' => 'nein', 'unterkunft_gebucht' => 0,
];
// Aus einem Kontakt heraus angelegt: Firma vorbelegen, bei einer Person zusätzlich den Ansprechpartner.
if (!$c && ($vorgabe = $kontakte->nachId((int)($_GET['kontakt'] ?? 0)))) {
    if ($vorgabe['typ'] === 'firma') {
        $w['kontakt_id'] = (int)$vorgabe['id'];
    } else {
        $w['ansprechpartner_id'] = (int)$vorgabe['id'];
        $w['kontakt_id'] = $vorgabe['firma_id'] !== null ? (int)$vorgabe['firma_id'] : '';
    }
}
$fehler = '';
if (istPost()) {
    csrfPruefen();
    if (isset($_POST['loeschen']) && $c) {
        $crm->loeschen($id);
        flash('Verkaufschance gelöscht.');
        umleiten('crm/index.php');
    }
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    $w['angebot_erstellt'] = !empty($_POST['angebot_erstellt']);
    $w['unterlagen_erstellt'] = !empty($_POST['unterlagen_erstellt']);
    $w['unterkunft_gebucht'] = !empty($_POST['unterkunft_gebucht']);
    try {
        // Gewählte Unterlagen (mehrere möglich) werden beim Speichern gleich im Archiv abgelegt.
        $erg = $crm->speichernMitUnterlagen($c ? $id : null, $w, Crm::dateienAusUpload($_FILES['datei'] ?? null), (string)($_POST['dokumentart'] ?? ''), $ich['benutzer_id']);
        $neu = $erg['id'];
        $meldung = 'Verkaufschance gespeichert.';
        foreach ($erg['unterlagen'] as $u) {
            $meldung .= $u['neu'] ? ' „' . $u['dateiname'] . '“ ist als ' . $u['archivnummer'] . ' im Archiv abgelegt.'
                : ' „' . $u['dateiname'] . '“ lag schon im Archiv (' . $u['archivnummer'] . ') und wurde nicht noch einmal abgelegt.';
        }
        flash($meldung);
        // Neu auf „Gewonnen“ gesetzt: Workflow „Rechnung“ zur Kontrolle anzeigen
        if ($w['phase'] === 'gewonnen' && ($c['phase'] ?? '') !== 'gewonnen' && ($weiter = workflowNachGewinn($neu)) !== null) {
            flash('Der Workflow „Rechnung“ wurde ausgelöst – bitte prüfen und ausführen.');
            header('Location: ' . $weiter, true, 303);
            exit;
        }
        if ($w['phase'] === 'verloren' && ($c['phase'] ?? '') !== 'verloren') {
            workflowNachVerlust($neu);
        }
        umleiten('crm/ansehen.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$archivAn = Archiv::fuerOrg(db(), $ich['org_id']) !== null;
$unterlagen = $c ? $crm->unterlagen($id) : [];
$historieSchritt = $c ? $crm->historie($id, 'schritt') : [];
$historieNotiz = $c ? $crm->historie($id, 'notiz') : [];
/** Frühere Eingaben als aufklappbare Liste unter dem Feld. */
$historieListe = function (array $eintraege, string $titel, bool $mitDatum): string {
    if ($eintraege === []) {
        return '';
    }
    $html = '<details class="group sm:col-span-2 -mt-1 rounded-md border border-linie bg-papier text-sm">'
        . '<summary class="flex cursor-pointer list-none items-center gap-2 px-3 py-2 font-medium text-leise hover:text-tinte">'
        . '<svg class="h-4 w-4 transition-transform group-open:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>'
        . e($titel) . ' <span class="badge">' . count($eintraege) . '</span></summary><ol class="divide-y divide-linie border-t border-linie">';
    foreach ($eintraege as $h) {
        $html .= '<li class="px-3 py-2"><div class="whitespace-pre-line text-tinte">' . e(trim((string)$h['text']) !== '' ? (string)$h['text'] : '–')
            . ($mitDatum && $h['faellig_am'] ? ' <span class="text-leise">· fällig ' . datumDe($h['faellig_am']) . '</span>' : '') . '</div>'
            . '<div class="text-xs text-leise">ersetzt am ' . e(date('d.m.Y H:i', strtotime((string)$h['ersetzt_am']))) . ($h['benutzer'] ? ' von ' . e((string)$h['benutzer']) : '') . '</div></li>';
    }
    return $html . '</ol></details>';
};
$titel = $c ? 'Verkaufschance bearbeiten' : 'Neue Verkaufschance';
$app = 'crm';
$zusatzSkripte = ['js/crm-chance.js'];
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('crm/index.php')) . '">← Zurück zur CRM-Startseite</a>';
require __DIR__ . '/../includes/kopf.php';
$benutzer = array_column((new Benutzer(db(), $ich['org_id']))->liste(), 'name', 'id');
$firmen = $kontakte->auswahl('firma');
// Bestehende Chance mit einer Person ohne Firma als Kontakt: bleibt wählbar.
if ($w['kontakt_id'] !== '' && $w['kontakt_id'] !== null && !isset($firmen[(int)$w['kontakt_id']]) && ($alt = $kontakte->nachId((int)$w['kontakt_id']))) {
    $firmen[(int)$alt['id']] = Kontakte::name($alt);
}
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl"<?= $archivAn ? ' enctype="multipart/form-data"' : '' ?>>
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
    <div class="sm:col-span-2"><label class="label" for="titel">Titel *</label><input class="input" id="titel" name="titel" value="<?= e((string)$w['titel']) ?>" maxlength="190" required autofocus placeholder="z. B. Website-Relaunch Muster AG"></div>
    <div class="sm:col-span-2">
      <label class="label" for="kontakt">Firmenname</label>
      <select class="select" id="kontakt" name="kontakt_id" data-firma-auswahl><option value="">– ohne –</option><?= optionen($firmen, $w['kontakt_id']) ?></select>
      <?php if (appAn('kontakte')): ?><p class="hilfe">Fehlt die Firma? <a class="underline" href="<?= e(url('kontakte/bearbeiten.php', ['typ' => 'firma'])) ?>">Zuerst anlegen</a>.</p><?php endif; ?>
    </div>
    <div class="sm:col-span-2">
      <label class="label" for="ansprechpartner">Ansprechpartner</label>
      <select class="select" id="ansprechpartner" name="ansprechpartner_id" data-ansprechpartner-auswahl>
        <option value="">– ohne –</option>
        <?php foreach ($kontakte->personen() as $p): $zusatz = implode(', ', array_filter([$p['rolle'], $p['position']])); ?>
          <option value="<?= $p['id'] ?>" data-firma="<?= (int)$p['firma_id'] ?>" <?= (string)$p['id'] === (string)$w['ansprechpartner_id'] ? 'selected' : '' ?>><?= e($p['name'] . ($zusatz !== '' ? ' – ' . $zusatz : '')) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="hilfe" data-ansprechpartner-hinweis>Personen der gewählten Firma (und Personen ohne Firma).<?php if (appAn('kontakte')): ?> <a class="underline" href="<?= e(url('kontakte/bearbeiten.php', ['typ' => 'person'])) ?>">Person anlegen</a>.<?php endif; ?></p>
    </div>
    <div><label class="label" for="phase">Phase</label><select class="select" id="phase" name="phase"><?= optionen(array_map(fn($p) => $p[0] . ' (' . $p[1] . ' %)', Crm::PHASEN), $w['phase']) ?></select></div>
    <div><label class="label" for="wkt">Wahrscheinlichkeit (%)</label><input class="input" id="wkt" name="wahrscheinlichkeit" type="number" min="0" max="100" value="<?= e((string)$w['wahrscheinlichkeit']) ?>" placeholder="Vorgabe der Phase"></div>
    <div><label class="label" for="wert">Wert netto (€)</label><input class="input zahl text-left" id="wert" name="wert" value="<?= e((string)$w['wert']) ?>" inputmode="decimal" placeholder="0,00"></div>
    <div class="hidden sm:block" aria-hidden="true"></div>
    <div><label class="label" for="projektstart">Start des Projekts</label><input class="input" type="date" id="projektstart" name="projektstart_am" value="<?= e((string)($w['projektstart_am'] ?? '')) ?>"></div>
    <div><label class="label" for="erwartet">Erwarteter Abschluss</label><input class="input" type="date" id="erwartet" name="erwartet_am" value="<?= e((string)$w['erwartet_am']) ?>"></div>
    <div><label class="label" for="schritt">Nächster Schritt</label><input class="input" id="schritt" name="naechster_schritt" value="<?= e((string)$w['naechster_schritt']) ?>" maxlength="190" placeholder="z. B. Angebot nachfassen"></div>
    <div><label class="label" for="schritt-am">Fällig am</label><input class="input" type="date" id="schritt-am" name="naechster_schritt_am" value="<?= e((string)$w['naechster_schritt_am']) ?>"></div>
    <?= $historieListe($historieSchritt, 'Frühere Schritte', true) ?>
    <div><label class="label" for="verantw">Verantwortlich</label><select class="select" id="verantw" name="verantwortlich_id"><option value="">– niemand –</option><?= optionen($benutzer, $w['verantwortlich_id']) ?></select></div>
    <fieldset class="grid gap-4 rounded-md border border-linie p-4 sm:col-span-2 sm:grid-cols-3">
      <legend class="px-1 text-sm font-medium text-tinte">Vorbereitung</legend>
      <div class="flex flex-col justify-end gap-3 pb-2">
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="angebot_erstellt" value="1" class="size-4" <?= $w['angebot_erstellt'] ? 'checked' : '' ?>> Angebot erstellt</label>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="unterlagen_erstellt" value="1" class="size-4" <?= $w['unterlagen_erstellt'] ? 'checked' : '' ?>> Unterlagen erstellt</label>
      </div>
      <div><label class="label" for="reise">Reise gebucht?</label><select class="select" id="reise" name="reise"><?= optionen(Crm::REISE, $w['reise']) ?></select></div>
      <div class="flex items-end pb-2"><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="unterkunft_gebucht" value="1" class="size-4" <?= $w['unterkunft_gebucht'] ? 'checked' : '' ?>> Unterkunft gebucht</label></div>
    </fieldset>
    <div class="sm:col-span-2"><label class="label" for="notiz">Notiz</label><textarea class="textarea" id="notiz" name="notiz" maxlength="5000"><?= e((string)$w['notiz']) ?></textarea></div>
    <?= $historieListe($historieNotiz, 'Frühere Notizen', false) ?>
    <?php if ($archivAn): ?>
    <fieldset class="grid gap-4 rounded-md border border-linie p-4 sm:col-span-2 sm:grid-cols-[minmax(0,1fr)_12rem]">
      <legend class="px-1 text-sm font-medium text-tinte">Unterlagen<?= $c ? '' : ' (optional)' ?></legend>
      <?php if ($unterlagen !== []): ?>
      <ul class="divide-y divide-linie rounded-md border border-linie sm:col-span-2">
        <?php foreach ($unterlagen as $u): ?>
          <li class="flex items-center justify-between gap-4 px-3 py-2 text-sm">
            <span class="min-w-0"><span class="block truncate font-medium text-tinte"><?= appAn('archiv') ? '<a href="' . e(url('archiv/eintrag.php', ['id' => $u['id']])) . '">' . e($u['dateiname']) . '</a>' : e($u['dateiname']) ?></span>
              <span class="text-xs text-leise"><?= e($u['archivnummer']) ?> · <?= e(Archiv::DOKUMENTARTEN[$u['dokumentart']]['name'] ?? $u['dokumentart']) ?> · <?= e(Archiv::groesseText((int)$u['groesse'])) ?> · <?= e(date('d.m.Y H:i', strtotime((string)$u['angelegt_am']))) ?></span></span>
            <span class="badge <?= $u['status'] === 'aktiv' ? 'badge-plus' : '' ?> shrink-0"><?= $u['status'] === 'aktiv' ? 'im Archiv' : 'vernichtet' ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <div><label class="label" for="u-datei"><?= $unterlagen !== [] ? 'Weitere Dateien' : 'Dateien' ?></label>
        <div class="relative">
          <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-leise" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M12 12v6"/><path d="m15 15-3-3-3 3"/></svg>
          <input class="input cursor-pointer py-1.5 pl-10 text-leise file:mr-3 file:h-7 file:cursor-pointer file:rounded-md file:border file:border-linie file:bg-papier file:px-3 file:text-sm file:font-medium file:text-tinte hover:file:bg-flaeche" type="file" id="u-datei" name="datei[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv" aria-describedby="u-hilfe">
        </div></div>
      <div><label class="label" for="u-art">Dokumentart</label><select class="select" id="u-art" name="dokumentart"><?php foreach (Crm::UNTERLAGEN_ARTEN as $art): ?><option value="<?= e($art) ?>" <?= $art === ($w['dokumentart'] ?? 'geschaeftsbrief') ? 'selected' : '' ?>><?= e(Archiv::DOKUMENTARTEN[$art]['name']) ?></option><?php endforeach; ?></select></div>
      <p class="hilfe sm:col-span-2" id="u-hilfe">Angebot, Anfrage oder Korrespondenz – PDF, Bild, Word, Excel, Text oder CSV bis <?= Archiv::MAX_BYTES / 1048576 ?> MB. Mehrere Dateien auf einmal möglich. Sie werden beim Speichern unveränderlich im Archiv abgelegt; bereits archivierte Dateien werden nicht noch einmal abgelegt.</p>
    </fieldset>
    <?php endif; ?>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <div><?php if ($c): ?><button name="loeschen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Verkaufschance samt Verlauf löschen?">Löschen</button><?php endif; ?></div>
    <div class="flex gap-2"><a class="btn btn-rand" href="<?= e($c ? url('crm/ansehen.php', ['id' => $id]) : url('crm/index.php')) ?>">Abbrechen</a><button class="btn btn-primaer">Speichern</button></div>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
