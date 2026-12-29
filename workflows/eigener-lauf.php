<?php
declare(strict_types=1);
// Kontrollansicht eines eigenen Workflows: Vorschau je Schritt (offene Mailschritte mit Eingabefeldern), „Workflow ausführen“, „Verwerfen“.
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$eng = new WorkflowEngine(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$lauf = $eng->lauf($id);
// Sichtbarkeit vor jeder Anzeige und Aktion: ausfuehren() und verwerfen() prüfen sie selbst nicht
if ($lauf === null || !$eng->sichtbar($lauf, $ich['org'])) {
    http_response_code(404);
    exit('Workflow nicht gefunden.');
}

$fehler = '';
$eingaben = [];
if (istPost()) {
    csrfPruefen();
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'ausfuehren':
                // Ohne Angaben zu einem offenen Mailschritt wird nichts ausgeführt – sonst ginge der Vorschlag ungesehen raus
                $eingaben = WorkflowEngine::eingabenAusFormular($lauf, is_array($_POST['eingaben'] ?? null) ? $_POST['eingaben'] : []);
                $eng->ausfuehren($id, $ich['benutzer'], (string)$ich['benutzer']['name'], $eingaben);
                $nachher = $eng->lauf($id);
                $ok = ($nachher['status'] ?? '') === 'erledigt';
                flash($ok ? 'Workflow ausgeführt – alle Schritte sind abgeschlossen.' : 'Der Workflow wurde angehalten – bitte den markierten Schritt prüfen.', $ok ? 'ok' : 'fehler');
                umleiten('workflows/eigener-lauf.php', ['id' => $id]);
            case 'verwerfen':
                $eng->verwerfen($id);
                flash('Workflow verworfen.');
                umleiten('workflows/eigener-lauf.php', ['id' => $id]);
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
    $lauf = $eng->lauf($id) ?? $lauf;
}

$offen = in_array($lauf['status'], ['zu_pruefen', 'fehler'], true);
$versendet = array_filter($lauf['schritte'], fn($s) => in_array($s['typ'], [...WorkflowEngine::MAIL_TYPEN, 'benachrichtigung'], true) && $s['status'] !== 'erledigt') !== [];
$frage = $versendet ? 'Workflow jetzt ausführen? Dabei werden E-Mails versendet (abgewählte nicht).' : 'Workflow jetzt ausführen?';
if (array_filter($lauf['schritte'], fn($s) => $s['typ'] === 'rechnung_stellen' && $s['status'] !== 'erledigt') !== []) {
    $frage .= ' Die Rechnung wird gestellt und ist danach unveränderlich.';
}
if (array_filter($lauf['schritte'], fn($s) => $s['typ'] === 'er_buchen' && $s['status'] !== 'erledigt') !== []) {
    $frage .= ' Die Zahlung wird in die FIBU gebucht.';
}
$bezug = $lauf['bezug'];
$titel = (string)$lauf['definition']['name'];
$app = 'workflows';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('workflows/index.php')) . '">Alle Workflows</a>';
require __DIR__ . '/../includes/kopf.php';

$statusBadge = ['zu_pruefen' => 'badge-warn', 'erledigt' => 'badge-plus', 'fehler' => 'badge-minus'][$lauf['status']] ?? '';
$schrittBadge = fn(string $s) => '<span class="badge ' . (['erledigt' => 'badge-plus', 'fehler' => 'badge-minus', 'geplant' => 'badge-akzent'][$s] ?? '') . '">' . e(Workflows::SCHRITT_STATUS[$s] ?? $s) . '</span>';
$ausloeser = WorkflowDefinitionen::ausloeserName($lauf['definition']);
// „In FIBU buchen“: Kontenlisten wie beim Bezahlen an der Eingangsrechnung
$fibu = (new Ueberweisungen(db(), $ich['org_id']))->fibu();
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($lauf['status'] === 'zu_pruefen'): ?>
  <div class="hinweis hinweis-info mb-5">Bitte prüft die Schritte. Ausgeführt wird erst, wenn ihr unten „Workflow ausführen“ klickt.</div>
<?php elseif ($lauf['status'] === 'fehler'): ?>
  <div class="hinweis hinweis-fehler mb-5">Ein Schritt ist fehlgeschlagen. Behebt die Ursache und klickt „Erneut versuchen“ – bereits erledigte Schritte werden nicht wiederholt.</div>
<?php elseif ($lauf['status'] === 'verworfen'): ?>
  <div class="hinweis mb-5">Dieser Workflow wurde verworfen.</div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Schritte</h2><span class="badge <?= $statusBadge ?>"><?= e(Workflows::STATUS[$lauf['status']] ?? $lauf['status']) ?></span></div>
    <ol class="p-5">
      <?php foreach ($lauf['schritte'] as $i => $s): $geplant = $s['status'] === 'geplant'; ?>
        <li class="relative flex gap-4 <?= $i === count($lauf['schritte']) - 1 ? '' : 'pb-7' ?>">
          <span class="grid size-8 shrink-0 place-items-center rounded-full border-2 border-primaer bg-flaeche text-sm font-semibold text-primaer" aria-hidden="true"><?= $i + 1 ?></span>
          <div class="min-w-0 flex-1 pt-1">
            <div class="flex flex-wrap items-center gap-2"><h3 class="font-text text-sm font-semibold text-tinte"><?= e($s['name']) ?></h3><?= $schrittBadge((string)$s['status']) ?>
              <?php if ($s['zeitpunkt'] && !$geplant): ?><span class="text-xs text-leise"><?= e(date('d.m.Y H:i', strtotime((string)$s['zeitpunkt']))) ?></span><?php endif; ?></div>
            <?php if (!$geplant && trim((string)$s['meldung']) !== ''): ?>
              <p class="mt-1 whitespace-pre-line text-sm <?= $s['status'] === 'fehler' ? 'text-minus' : 'text-leise' ?>"><?= e((string)$s['meldung']) ?></p>
            <?php endif; ?>
            <?php
              // Verweis auf das Angelegte bzw. Geänderte: Notiz im Kontakt, Aufgabe im Projekt, Chance, Rechnung (nur bei erledigtem Schritt)
              $schrittDef = $lauf['definition']['schritte'][$i] ?? [];
              $verweisUrl = null; $verweisText = '';
              if ($s['status'] === 'erledigt' && $s['verweis_typ'] === 'aktivitaet' && $bezug !== null && $bezug['kontakt_id'] !== null) {
                  $verweisUrl = url('kontakte/ansehen.php', ['id' => $bezug['kontakt_id']]); $verweisText = 'Notiz ansehen';
              } elseif ($s['status'] === 'erledigt' && $s['verweis_typ'] === 'aufgabe' && (int)($schrittDef['projekt_id'] ?? 0) > 0) {
                  $verweisUrl = url('projekte/ansehen.php', ['id' => (int)$schrittDef['projekt_id']]); $verweisText = 'Aufgabe ansehen';
              } elseif ($s['status'] === 'erledigt' && $s['verweis_typ'] === 'chance') {
                  $verweisUrl = url('crm/ansehen.php', ['id' => (int)$s['verweis_id']]); $verweisText = 'Verkaufschance ansehen';
              } elseif ($s['verweis_typ'] === 'bestellung') {
                  $verweisUrl = url('bestellungen/ansehen.php', ['id' => (int)$s['verweis_id']]); $verweisText = 'Bestellung ansehen';
              } elseif ($s['status'] === 'erledigt' && $s['verweis_typ'] === 'projekt') {
                  $verweisUrl = url('projekte/ansehen.php', ['id' => (int)$s['verweis_id']]); $verweisText = 'Projekt ansehen';
              } elseif ($s['status'] === 'erledigt' && $s['verweis_typ'] === 'eingangsrechnung') {
                  $verweisUrl = url('eingangsrechnungen/ansehen.php', ['id' => (int)$s['verweis_id']]); $verweisText = 'Eingangsrechnung ansehen';
              } elseif ($s['status'] === 'erledigt' && $s['verweis_typ'] === 'rechnung') {
                  $verweisUrl = url('rechnungen/ansehen.php', ['id' => (int)$s['verweis_id']]); $verweisText = 'Rechnung ansehen';
              }
            ?>
            <?php if ($verweisUrl !== null): ?><p class="mt-1 text-sm"><a href="<?= e($verweisUrl) ?>"><?= e($verweisText) ?></a></p><?php endif; ?>
            <?php if ($offen && $s['typ'] === 'rechnung_stellen' && $s['status'] !== 'erledigt' && ($r = $eng->chancenRechnung((int)$lauf['bezug_id'])) !== null):
              $summen = (new Rechnungen(db(), $ich['org_id']))->summenJeSatz($r); ?>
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
            <?php if ($offen && in_array($s['typ'], WorkflowEngine::MAIL_TYPEN, true) && $s['status'] !== 'erledigt'):
              // Nach einer abgelehnten Eingabe bleibt stehen, was gerade abgeschickt wurde
              $m = $eingaben[$s['schritt']] ?? $s['eingabe'];
              $nr = e($s['schritt']);
              $name = 'eingaben[' . $nr . ']';
              // Offener Ausgang beim letzten Versuch: Häkchen nur, wenn es in Kenntnis dieses Hinweises gesetzt wurde
              $unklar = (string)($s['eingabe']['unklar'] ?? '');
              $haken = $m['senden'] && ($unklar === '' || ($m['unklar_gesehen'] ?? '') === $unklar);
            ?>
              <?php if ($unklar !== ''): ?>
                <div class="hinweis hinweis-fehler mt-3" role="alert">Beim letzten Versuch blieb offen, ob diese Mail schon rausging. Bitte prüft das im Postfach. Zum erneuten Senden setzt das Häkchen.</div>
                <input type="hidden" form="wf-ausfuehren" name="<?= $name ?>[unklar_gesehen]" value="<?= e($unklar) ?>">
              <?php endif; ?>
              <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" form="wf-ausfuehren" name="<?= $name ?>[senden]" value="1" class="size-4 accent-[var(--kbs-akzent)]" <?= $haken ? 'checked' : '' ?>> Diese Mail senden</label>
              <div class="mt-3 grid gap-3">
                <div><label class="label" for="wf-an-<?= $nr ?>">Empfänger</label><input class="input" id="wf-an-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[an]" value="<?= e($m['an']) ?>" inputmode="email" autocomplete="off" maxlength="320" placeholder="kunde@beispiel.de"></div>
                <div><label class="label" for="wf-betreff-<?= $nr ?>">Betreff</label><input class="input" id="wf-betreff-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[betreff]" value="<?= e($m['betreff']) ?>" maxlength="190"></div>
                <div><label class="label" for="wf-text-<?= $nr ?>">Text</label><textarea class="textarea min-h-40" id="wf-text-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[text]" maxlength="10000"><?= e($m['text']) ?></textarea>
                  <p class="hilfe mt-1">Genau eine Empfängeradresse.<?= $s['typ'] === 'rechnung_senden' ? ' [Rechnungsnummer] wird durch die Nummer ersetzt, das Rechnungs-PDF hängt an.' : '' ?> Gruß und Signatur hängt die Mail an; Absender ist <?= e(MarketingMail::absenderFuer($ich['org'], $ich['benutzer_id'])['adresse'] ?? 'das Postfach eurer Organisation') ?>.</p></div>
              </div>
            <?php elseif ($offen && $s['typ'] === 'projekt_anlegen' && $s['status'] !== 'erledigt'):
              $m = $eingaben[$s['schritt']] ?? $s['eingabe'];
              $nr = e($s['schritt']);
              $name = 'eingaben[' . $nr . ']';
            ?>
              <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <div class="sm:col-span-2"><label class="label" for="wf-pname-<?= $nr ?>">Projektname</label><input class="input" id="wf-pname-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[name]" value="<?= e($m['name']) ?>" maxlength="150"></div>
                <div><label class="label" for="wf-pbudget-<?= $nr ?>">Budget netto (€)</label><input class="input zahl text-left" id="wf-pbudget-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[budget]" value="<?= e($m['budget']) ?>" inputmode="decimal" maxlength="30" placeholder="0,00"></div>
                <div><label class="label" for="wf-pstart-<?= $nr ?>">Start</label><input class="input" type="date" id="wf-pstart-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[start]" value="<?= e($m['start']) ?>"></div>
                <div class="sm:col-span-2"><label class="label" for="wf-pleitung-<?= $nr ?>">Projektleitung</label>
                  <select class="select" id="wf-pleitung-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[leitung_id]"><?= optionen((new WorkflowDefinitionen(db(), $ich['org_id']))->benutzerOptionen($m['leitung_id'] === '' ? null : (int)$m['leitung_id'], 'Wer ausführt'), (string)$m['leitung_id']) ?></select>
                  <p class="hilfe mt-1">Vorbelegt aus der Verkaufschance. Kontakt der Chance wird Auftraggeber; Art „Kunde“, Status „geplant“, Phase „Initiierung“.</p></div>
              </div>
            <?php elseif ($offen && $s['typ'] === 'chance_anlegen' && $s['status'] !== 'erledigt'):
              $m = $eingaben[$s['schritt']] ?? $s['eingabe'];
              $nr = e($s['schritt']);
              $name = 'eingaben[' . $nr . ']';
            ?>
              <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <div class="sm:col-span-2"><label class="label" for="wf-ctitel-<?= $nr ?>">Titel der Verkaufschance</label><input class="input" id="wf-ctitel-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[titel]" value="<?= e($m['titel']) ?>" maxlength="190"></div>
                <div><label class="label" for="wf-cwert-<?= $nr ?>">Wert netto (€)</label><input class="input zahl text-left" id="wf-cwert-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[wert]" value="<?= e($m['wert']) ?>" inputmode="decimal" maxlength="30" placeholder="0,00"></div>
                <div><label class="label" for="wf-cverantw-<?= $nr ?>">Verantwortlich</label>
                  <select class="select" id="wf-cverantw-<?= $nr ?>" form="wf-ausfuehren" name="<?= $name ?>[verantwortlich_id]"><?= optionen((new WorkflowDefinitionen(db(), $ich['org_id']))->benutzerOptionen($m['verantwortlich_id'] === '' ? null : (int)$m['verantwortlich_id'], 'Wer ausführt'), (string)$m['verantwortlich_id']) ?></select></div>
                <p class="hilfe sm:col-span-2">Kontakt ist der Empfänger; Phase „Neu“. Hat der Empfänger schon eine Chance aus einem Workflow, entsteht keine zweite.</p>
              </div>
            <?php elseif ($offen && $s['typ'] === 'er_buchen' && $s['status'] !== 'erledigt' && $fibu !== ''):
              $m = $eingaben[$s['schritt']] ?? $s['eingabe'];
              $nr = e($s['schritt']);
              if ($fibu === 'euer') {
                  $euer = new Euer(db(), $ich['org_id']);
                  $kontenFelder = [
                      'konto' => ['Geldkonto', array_column($euer->konten(true), 'name', 'id')],
                      'kategorie' => ['Ausgabenkategorie', array_column(array_filter($euer->kategorien('ausgabe', true), fn($k) => !Euer::istUstKategorie('ausgabe', $k['name'])), 'name', 'id')],
                  ];
              } else {
                  $zk = (new Eingangsrechnungen(db(), $ich['org_id']))->zahlungsKonten();
                  $liste = fn(array $konten) => array_combine(array_column($konten, 'nummer'), array_map(fn($k) => $k['nummer'] . ' ' . $k['bezeichnung'], $konten));
                  $kontenFelder = ['aufwand' => ['Aufwandskonto', $liste($zk['aufwand'])], 'geld' => ['Bank- oder Kassenkonto', $liste($zk['geld'])]];
                  // Wie beim Bezahlen: die Bank ist vorgewählt
                  if (($m['geld'] ?? '') === '') {
                      $m['geld'] = Kontenrahmen::konto(Kontenrahmen::fuerOrgId(db(), $ich['org_id']), 'bank');
                  }
              }
            ?>
              <div class="mt-3 grid gap-3 sm:grid-cols-2">
                <?php foreach ($kontenFelder as $feld => [$label, $werte]): ?>
                  <div><label class="label" for="wf-<?= $feld . '-' . $nr ?>"><?= e($label) ?></label>
                    <select class="select" id="wf-<?= $feld . '-' . $nr ?>" form="wf-ausfuehren" name="eingaben[<?= $nr ?>][<?= $feld ?>]"><option value="">– wählen –</option><?= optionen($werte, (string)($m[$feld] ?? '')) ?></select></div>
                <?php endforeach; ?>
                <p class="hilfe sm:col-span-2">Gebucht wird erst, wenn ihr unten „Workflow ausführen“ klickt.</p>
              </div>
            <?php elseif ($geplant && trim((string)$s['vorschau']) !== ''): ?>
              <div class="mt-3 rounded-lg border border-linie bg-papier p-4 text-sm">
                <p class="text-xs font-semibold uppercase tracking-wide text-leise">Vorschau</p>
                <p class="mt-1 whitespace-pre-line text-tinte"><?= e((string)$s['vorschau']) ?></p>
              </div>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php if ($offen): ?>
      <div class="flex flex-wrap items-center justify-between gap-3 border-t border-linie px-5 py-4">
        <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="verwerfen">
          <button class="btn btn-geist" data-bestaetigen="Workflow verwerfen? Er wird nicht ausgeführt.">Verwerfen</button></form>
        <form method="post" id="wf-ausfuehren"><?= csrfFeld() ?><input type="hidden" name="aktion" value="ausfuehren">
          <button class="btn btn-primaer" data-bestaetigen="<?= e($frage) ?>"><?= $lauf['status'] === 'fehler' ? 'Erneut versuchen' : 'Workflow ausführen' ?></button></form>
      </div>
    <?php endif; ?>
  </section>

  <aside class="space-y-4">
    <section class="karte p-5">
      <p class="text-xs font-semibold uppercase tracking-wide text-leise">Auslöser</p>
      <p class="mt-1 text-sm text-tinte"><?= e($ausloeser) ?></p>
      <dl class="mt-4 space-y-2 text-sm">
        <div class="flex justify-between gap-4"><dt class="text-leise">Bezug</dt><dd class="text-right"><?php if ($bezug !== null): ?><a href="<?= e($bezug['link']) ?>"><?= e($bezug['titel']) ?></a><?php else: ?><span class="text-leise">(gelöscht)</span><?php endif; ?></dd></div>
        <div class="flex justify-between gap-4 border-t border-linie pt-2"><dt class="text-leise">Ausgelöst</dt><dd class="text-right"><?= e(date('d.m.Y H:i', strtotime((string)$lauf['ausgeloest_am']))) ?><?= $lauf['ausgeloest_name'] ? '<br><span class="text-xs text-leise">' . e((string)$lauf['ausgeloest_name']) . '</span>' : '' ?></dd></div>
        <?php if ($lauf['ausgefuehrt_am']): ?><div class="flex justify-between gap-4"><dt class="text-leise">Ausgeführt</dt><dd class="text-right"><?= e(date('d.m.Y H:i', strtotime((string)$lauf['ausgefuehrt_am']))) ?><?= $lauf['ausgefuehrt_name'] ? '<br><span class="text-xs text-leise">' . e((string)$lauf['ausgefuehrt_name']) . '</span>' : '' ?></dd></div><?php endif; ?>
      </dl>
    </section>
  </aside>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
