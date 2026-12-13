<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$crm = new Crm(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$c = $crm->nachId($id);
if ($c === null) {
    http_response_code(404);
    exit('Verkaufschance nicht gefunden.');
}

if (istPost()) {
    csrfPruefen();
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'phase':
                $vorher = (string)($crm->nachId($id)['phase'] ?? '');
                $gewonnen = $crm->setzePhase($id, (string)$_POST['phase'], $ich['benutzer_id']);
                if ((string)$_POST['phase'] === 'verloren' && $vorher !== 'verloren') {
                    workflowNachVerlust($id);
                }
                flash('Phase geändert: ' . Crm::PHASEN[$_POST['phase']][0] . '.');
                if ($gewonnen && ($weiter = workflowNachGewinn($id)) !== null) {
                    flash('Der Workflow „Rechnung“ wurde ausgelöst – bitte prüfen und ausführen.');
                    header('Location: ' . $weiter, true, 303);
                    exit;
                }
                break;
            case 'unterlage':
                $u = $crm->unterlageHochladen($id, $_FILES['datei'] ?? null, (string)($_POST['dokumentart'] ?? ''), $ich['benutzer_id']);
                flash($u['neu'] ? '„' . $u['dateiname'] . '“ ist als ' . $u['archivnummer'] . ' im Archiv abgelegt.'
                    : 'Diese Datei liegt schon im Archiv (' . $u['archivnummer'] . ') und wurde nicht noch einmal abgelegt.', $u['neu'] ? 'ok' : 'fehler');
                break;
            case 'notiz':
                $crm->aktivitaetAnlegen(['chance_id' => $id, 'kontakt_id' => $c['kontakt_id'], 'art' => $_POST['art'] ?? 'notiz', 'text' => $_POST['text'] ?? ''], $ich['benutzer_id']);
                flash('Eintrag gespeichert.');
                break;
            case 'rechnung':
                if (!appAn('rechnungen')) {
                    throw new EingabeFehler('Die App „Rechnungen“ ist für eure Organisation nicht freigeschaltet.');
                }
                $rid = (new Rechnungen(db(), $ich['org_id']))->ausChance($id);
                flash('Rechnungsentwurf angelegt – bitte prüfen und stellen.');
                umleiten('rechnungen/bearbeiten.php', ['id' => $rid]);
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('crm/ansehen.php', ['id' => $id]);
}

$aktivitaeten = $crm->aktivitaeten($id);
$unterlagen = $crm->unterlagen($id);
$archivAn = Archiv::fuerOrg(db(), $ich['org_id']) !== null;
$titel = $c['titel'];
$app = 'crm';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('crm/index.php')) . '">← Zurück zur CRM-Startseite</a>' . '<a class="btn btn-rand" href="' . e(url('crm/bearbeiten.php', ['id' => $id])) . '">Bearbeiten</a>';
require __DIR__ . '/../includes/kopf.php';
$phasen = array_keys(Crm::PHASEN);
?>
<nav class="mb-6 overflow-x-auto" aria-label="Phase">
  <form method="post" class="flex min-w-max gap-1"><?= csrfFeld() ?><input type="hidden" name="aktion" value="phase">
    <?php foreach (Crm::PHASEN as $p => [$name]): $aktiv = $p === $c['phase']; $vorbei = array_search($p, $phasen, true) < array_search($c['phase'], $phasen, true) && in_array($p, Crm::OFFEN, true); ?>
      <button name="phase" value="<?= e($p) ?>" class="h-9 cursor-pointer rounded-md border px-4 text-sm font-medium <?= $aktiv ? 'border-primaer bg-primaer text-primaer-text' : ($vorbei ? 'border-linie bg-akzent-hauch text-akzent-lesbar' : 'border-linie bg-flaeche text-leise hover:text-tinte') ?>" <?= $aktiv ? 'aria-current="step"' : '' ?>><?= e($name) ?></button>
    <?php endforeach; ?>
  </form>
</nav>
<div class="grid gap-6 xl:grid-cols-[360px_minmax(0,1fr)]">
  <section class="karte self-start">
    <dl class="divide-y divide-linie text-sm">
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Wert netto</dt><dd class="zahl font-kopf text-lg font-semibold text-tinte"><?= geldDb($c['wert']) ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Wahrscheinlichkeit</dt><dd><?= (int)$c['wahrscheinlichkeit'] ?> %</dd></div>
      <div class="flex justify-between gap-4 px-5 py-3"><dt class="text-leise">Firma</dt><dd class="text-right"><?= $c['kontakt_id'] ? (appAn('kontakte') ? '<a href="' . e(url('kontakte/ansehen.php', ['id' => $c['kontakt_id']])) . '">' . e(Crm::firmaName($c)) . '</a>' : e(Crm::firmaName($c))) : '–' ?></dd></div>
      <div class="flex justify-between gap-4 px-5 py-3"><dt class="text-leise">Ansprechpartner</dt><dd class="text-right"><?= $c['ansprechpartner_id'] ? (appAn('kontakte') ? '<a href="' . e(url('kontakte/ansehen.php', ['id' => $c['ansprechpartner_id']])) . '">' . e(Crm::ansprechpartnerName($c)) . '</a>' : e(Crm::ansprechpartnerName($c))) . (isset(Kontakte::ROLLEN[$c['ap_rolle'] ?? '']) ? '<br><span class="text-xs text-leise">' . e(Kontakte::ROLLEN[$c['ap_rolle']]) . '</span>' : '') : '–' ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Erwarteter Abschluss</dt><dd><?= datumDe($c['erwartet_am']) ?: '–' ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Start des Projekts</dt><dd><?= datumDe($c['projektstart_am']) ?: '–' ?></dd></div>
      <div class="flex justify-between gap-4 px-5 py-3"><dt class="text-leise">Nächster Schritt</dt><dd class="text-right"><?= e($c['naechster_schritt'] ?: '–') ?><?= $c['naechster_schritt_am'] ? '<br><span class="text-xs text-leise">' . datumDe($c['naechster_schritt_am']) . '</span>' : '' ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Angebot erstellt</dt><dd><?= $c['angebot_erstellt'] ? 'Ja' : 'Nein' ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Unterlagen erstellt</dt><dd><?= $c['unterlagen_erstellt'] ? 'Ja' : 'Nein' ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Reise gebucht</dt><dd><?= e(Crm::REISE[$c['reise']] ?? 'Nein') ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Unterkunft gebucht</dt><dd><?= $c['unterkunft_gebucht'] ? 'Ja' : 'Nein' ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Verantwortlich</dt><dd><?= e((string)($c['verantwortlich'] ?? '–')) ?></dd></div>
    </dl>
    <?php if (trim((string)$c['notiz']) !== ''): ?><p class="mx-5 mb-5 whitespace-pre-line rounded-md bg-papier p-3 text-sm"><?= e($c['notiz']) ?></p><?php endif; ?>
    <?php if (appAn('rechnungen')): ?>
    <div class="border-t border-linie p-5">
      <?php $wfLauf = Workflows::chanceGewonnenAktiv($ich['org']) ? (new Workflows(db(), $ich['org_id']))->laufZuBezug('chance_gewonnen', $id) : null; ?>
      <?php if ($wfLauf !== null): ?>
        <a class="btn <?= in_array($wfLauf['status'], ['zu_pruefen', 'fehler'], true) ? 'btn-primaer' : 'btn-rand' ?> mb-2 w-full" href="<?= e(url('workflows/lauf.php', ['id' => $wfLauf['id']])) ?>">Workflow „Rechnung“ (<?= e(Workflows::STATUS[$wfLauf['status']]) ?>)</a>
      <?php endif; ?>
      <?php if ($c['rechnung_id']): ?>
        <a class="btn btn-rand w-full" href="<?= e(url('rechnungen/ansehen.php', ['id' => $c['rechnung_id']])) ?>">Zur Rechnung</a>
      <?php else: ?>
        <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="rechnung"><button class="btn <?= $c['phase'] === 'gewonnen' ? 'btn-primaer' : 'btn-rand' ?> w-full">Rechnung erstellen</button></form>
        <p class="hilfe mt-2">Legt einen Rechnungsentwurf mit dem Wert als Position an.</p>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </section>
  <div class="space-y-6">
  <section class="karte" aria-labelledby="unterlagen-titel">
    <div class="karte-kopf"><h2 class="karte-titel" id="unterlagen-titel">Unterlagen</h2><?php if ($unterlagen !== []): ?><span class="badge"><?= count($unterlagen) ?></span><?php endif; ?></div>
    <?php if (!$archivAn): ?>
      <p class="p-5 text-sm text-leise">Unterlagen zur Verkaufschance werden im Archiv abgelegt. Dafür muss die App „Archiv“ für eure Organisation freigeschaltet sein.</p>
    <?php else: ?>
      <form method="post" enctype="multipart/form-data" class="grid gap-3 border-b border-linie p-5 sm:grid-cols-[minmax(0,1fr)_12rem_auto] sm:items-end">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="unterlage">
        <div><label class="label" for="u-datei">Datei</label>
          <div class="relative">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-leise" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M12 12v6"/><path d="m15 15-3-3-3 3"/></svg>
            <input class="input cursor-pointer py-1.5 pl-10 text-leise file:mr-3 file:h-7 file:cursor-pointer file:rounded-md file:border file:border-linie file:bg-papier file:px-3 file:text-sm file:font-medium file:text-tinte hover:file:bg-flaeche" type="file" id="u-datei" name="datei" required accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv">
          </div></div>
        <div><label class="label" for="u-art">Dokumentart</label><select class="select" id="u-art" name="dokumentart"><?php foreach (Crm::UNTERLAGEN_ARTEN as $art): ?><option value="<?= e($art) ?>" <?= $art === 'geschaeftsbrief' ? 'selected' : '' ?>><?= e(Archiv::DOKUMENTARTEN[$art]['name']) ?></option><?php endforeach; ?></select></div>
        <button class="btn btn-primaer">Hochladen</button>
        <p class="hilfe sm:col-span-3">Angebot, Auftragsbestätigung, Vertrag oder Korrespondenz – PDF, Bild, Word, Excel, Text oder CSV bis <?= Archiv::MAX_BYTES / 1048576 ?> MB. Die Datei wird sofort unveränderlich im Archiv abgelegt; eine bereits archivierte Datei wird nicht noch einmal abgelegt.</p>
      </form>
      <ul class="divide-y divide-linie">
        <?php if ($unterlagen === []): ?><li class="px-5 py-4 text-sm text-leise">Noch keine Unterlagen.</li><?php endif; ?>
        <?php foreach ($unterlagen as $u): ?>
          <li class="flex items-center justify-between gap-4 px-5 py-3 text-sm">
            <span class="min-w-0"><span class="block truncate font-medium text-tinte"><?= appAn('archiv') ? '<a href="' . e(url('archiv/eintrag.php', ['id' => $u['id']])) . '">' . e($u['dateiname']) . '</a>' : e($u['dateiname']) ?></span>
              <span class="text-xs text-leise"><?= e($u['archivnummer']) ?> · <?= e(Archiv::DOKUMENTARTEN[$u['dokumentart']]['name'] ?? $u['dokumentart']) ?> · <?= e(Archiv::groesseText((int)$u['groesse'])) ?> · <?= e(date('d.m.Y H:i', strtotime((string)$u['angelegt_am']))) ?></span></span>
            <span class="badge <?= $u['status'] === 'aktiv' ? 'badge-plus' : '' ?> shrink-0"><?= $u['status'] === 'aktiv' ? 'im Archiv' : 'vernichtet' ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Verlauf</h2></div>
    <form method="post" class="flex flex-col gap-3 border-b border-linie p-5 sm:flex-row">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="notiz">
      <select name="art" class="select sm:w-32" aria-label="Art"><?= optionen(Crm::AKTIVITAETEN, 'notiz') ?></select>
      <input name="text" class="input flex-1" required maxlength="5000" placeholder="Was ist passiert?" aria-label="Text">
      <button class="btn btn-primaer">Speichern</button>
    </form>
    <ol class="divide-y divide-linie">
      <?php if ($aktivitaeten === []): ?><li class="px-5 py-4 text-sm text-leise">Noch keine Einträge.</li><?php endif; ?>
      <?php foreach ($aktivitaeten as $a): ?>
        <li class="px-5 py-3 text-sm"><p class="text-xs text-leise"><?= e(Crm::AKTIVITAETEN[$a['art']]) ?> · <?= e(date('d.m.Y H:i', strtotime($a['zeitpunkt']))) ?><?= $a['benutzer'] ? ' · ' . e($a['benutzer']) : '' ?></p><p class="mt-0.5 whitespace-pre-line text-tinte"><?= e($a['text']) ?></p></li>
      <?php endforeach; ?>
    </ol>
  </section>
  </div>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
