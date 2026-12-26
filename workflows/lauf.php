<?php
declare(strict_types=1);
// Kontrollansicht eines Workflows: Auslöser, Schritte mit Vorschau, Ausführen bzw. Ergebnis je Schritt.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
if (!Workflows::chanceGewonnenAktiv($ich['org'])) {
    flash('Workflows brauchen die Apps „CRM“ und „Rechnungen“.', 'fehler');
    umleiten('index.php');
}
$wf = new Workflows(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$lauf = $wf->lauf($id);
if ($lauf === null) {
    http_response_code(404);
    exit('Workflow nicht gefunden.');
}

$fehler = '';
$eingabe = null;
if (istPost()) {
    csrfPruefen();
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'ausfuehren':
                $eingabe = ['mit_mail' => !empty($_POST['mit_mail']), 'an' => (string)($_POST['an'] ?? ''), 'betreff' => (string)($_POST['betreff'] ?? ''), 'text' => (string)($_POST['text'] ?? '')];
                $wf->ausfuehren($id, $eingabe, $ich['benutzer_id'], (string)$ich['benutzer']['name']);
                $nachher = $wf->lauf($id);
                flash($nachher['status'] === 'erledigt' ? 'Workflow ausgeführt – alle Schritte sind abgeschlossen.' : 'Der Workflow wurde angehalten – bitte den markierten Schritt prüfen.', $nachher['status'] === 'erledigt' ? 'ok' : 'fehler');
                umleiten('workflows/lauf.php', ['id' => $id]);
            case 'verwerfen':
                $wf->verwerfen($id);
                flash('Workflow verworfen. Der Rechnungsentwurf bleibt unter „Rechnungen“ erhalten.');
                umleiten('workflows/lauf.php', ['id' => $id]);
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
    $lauf = $wf->lauf($id);
}

$p = $wf->pruefen($lauf, $ich['benutzer_id']);
$r = $p['rechnung'];
$offen = in_array($lauf['status'], ['zu_pruefen', 'fehler'], true);
$chance = (new Crm(db(), $ich['org_id']))->nachId((int)$lauf['bezug_id']);
$summen = $r !== null ? (new Rechnungen(db(), $ich['org_id']))->summenJeSatz($r) : null;
// Mail vorausgefüllt; ohne Postfach der Organisation ist „per E-Mail senden“ zunächst abgewählt
$mail = $eingabe !== null ? array_merge($p['mail'], $eingabe) : $p['mail'] + ['mit_mail' => !str_contains($p['mail_hinweis'], 'Postfach')];

$titel = $lauf['definition']['name'];
$app = 'workflows';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('workflows/index.php')) . '">Alle Workflows</a>';
$zusatzSkripte = ['js/workflow.js'];
require __DIR__ . '/../includes/kopf.php';

$statusBadge = ['zu_pruefen' => 'badge-warn', 'erledigt' => 'badge-plus', 'fehler' => 'badge-minus'][$lauf['status']] ?? '';
// Kreis je Schrittstatus (Stepper)
$kreis = function (string $status, int $nr): string {
    return match ($status) {
        'erledigt' => '<span class="grid size-8 shrink-0 place-items-center rounded-full bg-plus text-white" aria-hidden="true"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M5 12.5 10 17 19 7.5"/></svg></span>',
        'fehler' => '<span class="grid size-8 shrink-0 place-items-center rounded-full bg-minus font-semibold text-white" aria-hidden="true">!</span>',
        'uebersprungen' => '<span class="grid size-8 shrink-0 place-items-center rounded-full border border-dashed border-linie bg-papier text-leise" aria-hidden="true"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M6 12h12"/></svg></span>',
        default => '<span class="grid size-8 shrink-0 place-items-center rounded-full border-2 border-primaer bg-flaeche text-sm font-semibold text-primaer" aria-hidden="true">' . $nr . '</span>',
    };
};
$schrittBadge = fn(string $s) => '<span class="badge ' . (['erledigt' => 'badge-plus', 'fehler' => 'badge-minus', 'geplant' => 'badge-akzent'][$s] ?? '') . '">' . e(Workflows::SCHRITT_STATUS[$s]) . '</span>';
$verweis = function (array $s) use ($r): string {
    return match ($s['verweis_typ']) {
        'rechnung' => '<a href="' . e(url('rechnungen/ansehen.php', ['id' => $s['verweis_id']])) . '">Rechnung ansehen</a>',
        'dp_buchung' => '<a href="' . e(url('fibu/journal.php', ['jahr' => substr((string)($r['datum'] ?? date('Y')), 0, 4)])) . '">Im Journal ansehen</a>',
        'archiv' => '<a href="' . e(url('archiv/eintrag.php', ['id' => $s['verweis_id']])) . '">Archiv-Eintrag ansehen</a>',
        default => '',
    };
};
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($lauf['status'] === 'zu_pruefen'): ?>
  <div class="hinweis hinweis-info mb-5">Bitte prüft die Schritte. Gestellt, gebucht und versendet wird erst, wenn ihr unten „Workflow ausführen“ klickt.</div>
<?php elseif ($lauf['status'] === 'fehler'): ?>
  <div class="hinweis hinweis-fehler mb-5">Ein Schritt ist fehlgeschlagen. Behebt die Ursache und klickt „Erneut versuchen“ – bereits erledigte Schritte werden nicht wiederholt.</div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Schritte</h2><span class="badge <?= $statusBadge ?>"><?= e(Workflows::STATUS[$lauf['status']]) ?></span></div>
    <form method="post" id="wf-form"><?= csrfFeld() ?><input type="hidden" name="aktion" value="ausfuehren">
    <ol class="p-5">
      <?php $nr = 0; foreach ($lauf['schritte'] as $schritt => $s): $nr++; $letzter = $nr === count($lauf['schritte']); $geplant = $s['status'] === 'geplant'; ?>
        <li class="relative flex gap-4 <?= $letzter ? '' : 'pb-7' ?>">
          <?php if (!$letzter): ?><span class="absolute left-4 top-9 bottom-0 w-px -translate-x-1/2 bg-linie" aria-hidden="true"></span><?php endif; ?>
          <?= $kreis($s['status'], $nr) ?>
          <div class="min-w-0 flex-1 pt-1">
            <div class="flex flex-wrap items-center gap-2"><h3 class="font-text text-sm font-semibold text-tinte"><?= e($s['name']) ?></h3><?= $schrittBadge($s['status']) ?>
              <?php if ($s['zeitpunkt'] && !$geplant): ?><span class="text-xs text-leise"><?= e(date('d.m.Y H:i', strtotime($s['zeitpunkt']))) ?></span><?php endif; ?></div>
            <?php if (!$geplant && trim((string)$s['meldung']) !== ''): ?>
              <p class="mt-1 text-sm <?= $s['status'] === 'fehler' ? 'text-minus' : 'text-leise' ?>"><?= e($s['meldung']) ?><?= $verweis($s) !== '' ? ' · ' . $verweis($s) : '' ?></p>
            <?php endif; ?>

            <?php if ($schritt === 'entwurf' && $r !== null): ?>
              <div class="mt-3 rounded-lg border border-linie bg-papier p-4 text-sm">
                <div class="grid gap-x-6 gap-y-1 sm:grid-cols-[auto_minmax(0,1fr)]">
                  <span class="text-leise">Empfänger</span><span class="whitespace-pre-line text-tinte"><?= e($r['empfaenger']) ?></span>
                  <span class="text-leise">Betreff</span><span class="text-tinte"><?= e($r['betreff']) ?></span>
                  <span class="text-leise">Positionen</span><span><?php foreach ($r['positionen'] as $pos): ?><span class="block"><?= e($pos['text']) ?> · <?= geld((int)round((float)$pos['menge'] * Geld::ausDb($pos['einzelpreis']))) ?> netto, <?= (int)$pos['ust_satz'] ?> % USt</span><?php endforeach; ?></span>
                  <span class="text-leise">Rechnungsbetrag</span><span class="zahl font-semibold text-tinte"><?= geld($summen['brutto']) ?></span>
                </div>
                <p class="mt-3 flex flex-wrap gap-2">
                  <?php if ($r['status'] === 'entwurf'): ?><a class="btn btn-rand btn-klein" href="<?= e(url('rechnungen/bearbeiten.php', ['id' => $r['id']])) ?>">Entwurf bearbeiten</a><?php endif; ?>
                  <a class="btn btn-rand btn-klein" href="<?= e(url('rechnungen/pdf.php', ['id' => $r['id']])) ?>" target="_blank" rel="noopener">PDF-Vorschau</a>
                </p>
              </div>
            <?php endif; ?>

            <?php if ($schritt === 'stellen' && $geplant && $r !== null): ?>
              <p class="mt-1 text-sm text-leise">Die Rechnung bekommt die nächste feste Nummer (RE-…-<?= e(substr($r['datum'], 0, 4)) ?>), Datum <?= datumDe($r['datum']) ?>, fällig am <?= datumDe($r['faellig_am']) ?>. Danach ist sie unveränderlich.</p>
            <?php endif; ?>

            <?php if ($schritt === 'buchen' && $geplant): ?>
              <?php if ($p['buchung'] !== []): ?>
                <p class="mt-1 text-sm text-leise">Buchung zum Rechnungsdatum (doppelte Buchführung); beim Zahlungseingang folgt Bank an Forderungen.</p>
                <div class="mt-3 overflow-x-auto rounded-lg border border-linie"><table class="tabelle">
                  <thead><tr><th>Konto</th><th>Bezeichnung</th><th class="zahl">Soll</th><th class="zahl">Haben</th></tr></thead>
                  <tbody><?php foreach ($p['buchung'] as $z): ?><tr><td class="font-medium"><?= e($z['konto']) ?></td><td><?= e($z['bezeichnung']) ?></td><td class="zahl"><?= $z['soll'] ? geld($z['soll']) : '' ?></td><td class="zahl"><?= $z['haben'] ? geld($z['haben']) : '' ?></td></tr><?php endforeach; ?></tbody>
                </table></div>
              <?php elseif ($p['fibu'] === 'euer'): ?>
                <p class="mt-1 text-sm text-leise">Wird übersprungen: Bei der Einnahmen-Überschuss-Rechnung wird erst der Zahlungseingang gebucht (Zuflussprinzip).</p>
              <?php elseif ($r !== null && $r['status'] !== 'entwurf'): ?>
                <p class="mt-1 text-sm text-leise">Die Rechnung ist schon gestellt – das Ergebnis wird beim Ausführen übernommen.</p>
              <?php else: ?>
                <p class="mt-1 text-sm text-leise">Wird übersprungen: Die FIBU ist nicht eingerichtet oder nicht freigeschaltet.</p>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($schritt === 'mail' && $geplant && $offen && $r !== null && $r['status'] === 'bezahlt'): ?>
              <p class="mt-1 text-sm text-leise">Wird übersprungen: Die Rechnung ist schon bezahlt.</p>
            <?php elseif ($schritt === 'mail' && $geplant && $offen && $r !== null): ?>
              <?php if ($p['mail_hinweis'] !== ''): ?><div class="hinweis hinweis-info mt-3 text-sm"><?= e($p['mail_hinweis']) ?><?= str_contains($p['mail_hinweis'], 'Postfach') && $ich['benutzer']['rolle'] === 'admin' ? ' <a class="underline" href="' . e(url('einstellungen/postfach.php')) . '">Postfach einrichten</a>' : '' ?></div><?php endif; ?>
              <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" name="mit_mail" value="1" class="size-4 accent-[var(--kbs-akzent)]" <?= $mail['mit_mail'] ? 'checked' : '' ?> data-mail-schalter> Rechnung per E-Mail senden</label>
              <div class="mt-3 grid gap-3" data-mail-felder>
                <div><label class="label" for="wf-an">An</label><input class="input" type="email" id="wf-an" name="an" value="<?= e($mail['an']) ?>" maxlength="190" placeholder="kunde@beispiel.de"></div>
                <div><label class="label" for="wf-betreff">Betreff</label><input class="input" id="wf-betreff" name="betreff" value="<?= e($mail['betreff']) ?>" maxlength="190"></div>
                <div><label class="label" for="wf-text">Text</label><textarea class="textarea min-h-40" id="wf-text" name="text" maxlength="10000"><?= e($mail['text']) ?></textarea>
                  <p class="hilfe mt-1"><?= e(Rechnungen::PLATZHALTER_NUMMER) ?> wird durch die Rechnungsnummer ersetzt. Gruß und Signatur hängt die Mail an; Absender ist <?= e(MarketingMail::absenderFuer($ich['org'], $ich['benutzer_id'])['adresse'] ?? 'das Postfach eurer Organisation') ?>, das PDF kommt als Anhang dazu.</p></div>
              </div>
            <?php endif; ?>

            <?php if ($schritt === 'archiv' && $geplant): ?>
              <p class="mt-1 text-sm text-leise"><?= $p['archiv'] ? 'Das Rechnungs-PDF wird beim Stellen revisionssicher im Archiv abgelegt (Dokumentart Buchungsbeleg mit gesetzlicher Aufbewahrungsfrist).' : 'Wird übersprungen: Die App „Archiv“ ist für eure Organisation nicht freigeschaltet.' ?></p>
            <?php endif; ?>
            <?php if ($schritt === 'archiv' && $p['unterlagen'] !== []): ?>
              <div class="mt-3 rounded-lg border border-linie bg-papier p-4 text-sm">
                <p class="font-medium text-tinte">Bereits im Archiv – wird nicht erneut abgelegt</p>
                <ul class="mt-2 space-y-1">
                  <?php foreach ($p['unterlagen'] as $u): ?>
                    <li class="flex flex-wrap items-center gap-x-2"><span class="badge badge-plus">im Archiv</span>
                      <?= appAn('archiv') ? '<a href="' . e(url('archiv/eintrag.php', ['id' => $u['id']])) . '">' . e($u['dateiname']) . '</a>' : e($u['dateiname']) ?>
                      <span class="text-xs text-leise"><?= e($u['archivnummer']) ?> · im CRM hochgeladen am <?= e(date('d.m.Y', strtotime((string)$u['angelegt_am']))) ?></span></li>
                  <?php endforeach; ?>
                </ul>
              </div>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php if ($offen): ?>
      <div class="flex flex-wrap items-center justify-between gap-3 border-t border-linie px-5 py-4">
        <?php if ($p['sperren'] !== [] && $lauf['schritte']['entwurf']['status'] !== 'fehler'): ?>
          <div class="hinweis hinweis-fehler w-full text-sm" role="alert"><?= e(implode(' ', $p['sperren'])) ?></div>
        <?php endif; ?>
        <button form="wf-verwerfen" class="btn btn-geist" data-bestaetigen="Workflow verwerfen? Der Rechnungsentwurf bleibt erhalten.">Verwerfen</button>
        <button class="btn btn-primaer" <?= $p['sperren'] !== [] && $lauf['schritte']['entwurf']['status'] !== 'fehler' ? 'disabled' : '' ?>
          data-bestaetigen="Workflow jetzt ausführen? Die Rechnung wird gestellt (danach unveränderlich), gebucht, archiviert und – wenn gewählt – an den Kunden gesendet."><?= $lauf['status'] === 'fehler' ? 'Erneut versuchen' : 'Workflow ausführen' ?></button>
      </div>
    <?php endif; ?>
    </form>
    <form method="post" id="wf-verwerfen" hidden><?= csrfFeld() ?><input type="hidden" name="aktion" value="verwerfen"></form>
  </section>

  <aside class="space-y-4">
    <section class="karte p-5">
      <p class="text-xs font-semibold uppercase tracking-wide text-leise">Auslöser</p>
      <p class="mt-1 text-sm text-tinte"><?= e($lauf['definition']['ausloeser']) ?></p>
      <dl class="mt-4 space-y-2 text-sm">
        <?php if ($chance !== null): ?>
          <div class="flex justify-between gap-4"><dt class="text-leise">Verkaufschance</dt><dd class="text-right"><a href="<?= e(url('crm/ansehen.php', ['id' => $chance['id']])) ?>"><?= e($chance['titel']) ?></a></dd></div>
          <?php if (Crm::firmaName($chance) !== ''): ?><div class="flex justify-between gap-4"><dt class="text-leise">Firma</dt><dd class="text-right"><?= e(Crm::firmaName($chance)) ?></dd></div><?php endif; ?>
          <?php if (Crm::ansprechpartnerName($chance) !== ''): ?><div class="flex justify-between gap-4"><dt class="text-leise">Ansprechpartner</dt><dd class="text-right"><?= e(Crm::ansprechpartnerName($chance)) ?></dd></div><?php endif; ?>
          <div class="flex justify-between gap-4"><dt class="text-leise">Wert netto</dt><dd class="zahl font-semibold text-tinte"><?= geldDb($chance['wert']) ?></dd></div>
        <?php else: ?>
          <div class="text-leise">Die Verkaufschance wurde gelöscht.</div>
        <?php endif; ?>
        <div class="flex justify-between gap-4 border-t border-linie pt-2"><dt class="text-leise">Ausgelöst</dt><dd class="text-right"><?= e(date('d.m.Y H:i', strtotime($lauf['ausgeloest_am']))) ?><?= $lauf['ausgeloest_name'] ? '<br><span class="text-xs text-leise">' . e($lauf['ausgeloest_name']) . '</span>' : '' ?></dd></div>
        <?php if ($lauf['ausgefuehrt_am']): ?><div class="flex justify-between gap-4"><dt class="text-leise">Ausgeführt</dt><dd class="text-right"><?= e(date('d.m.Y H:i', strtotime($lauf['ausgefuehrt_am']))) ?><?= $lauf['ausgefuehrt_name'] ? '<br><span class="text-xs text-leise">' . e($lauf['ausgefuehrt_name']) . '</span>' : '' ?></dd></div><?php endif; ?>
      </dl>
    </section>
    <?php if ($r !== null): ?>
      <section class="karte p-5 text-sm">
        <p class="text-xs font-semibold uppercase tracking-wide text-leise">Rechnung</p>
        <p class="mt-1 font-kopf text-lg font-semibold text-tinte"><?= e($r['nummer'] ?? 'Entwurf') ?></p>
        <p class="mt-1"><span class="badge <?= ['bezahlt' => 'badge-plus', 'storniert' => 'badge-minus', 'offen' => 'badge-akzent'][$r['status']] ?? '' ?>"><?= e(Rechnungen::STATUS[$r['status']]) ?></span></p>
        <p class="mt-3 text-leise">Betrag <span class="zahl font-medium text-tinte"><?= geld($summen['brutto']) ?></span></p>
        <?php if ($r['versendet_am']): ?><p class="mt-1 text-leise">Versendet am <?= e(date('d.m.Y H:i', strtotime($r['versendet_am']))) ?> an <?= e((string)$r['versendet_an']) ?></p><?php endif; ?>
        <p class="mt-3"><a href="<?= e(url('rechnungen/ansehen.php', ['id' => $r['id']])) ?>">Zur Rechnung</a></p>
      </section>
    <?php endif; ?>
  </aside>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
