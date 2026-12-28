<?php
declare(strict_types=1);
// Eine Kampagne: Briefing und Vorlagen, Empfänger (Kontakte, CSV), Entwürfe per KI-Agent, Versand, Ergebnisse.
require __DIR__ . '/_marketing.php';
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;
$k = $id !== null ? $m->kampagne($id) : null;
if ($id !== null && $k === null) {
    flash('Kampagne nicht gefunden.', 'fehler');
    umleiten('marketing/index.php');
}
$fehler = '';
$importBericht = null;
$w = $k ?? ['name' => '', 'briefing' => '', 'betreff_vorlage' => '', 'text_vorlage' => '', 'followup_betreff' => '', 'followup_text' => '', 'followup_tage' => null, 'tracking' => 0];
$benutzerId = (int)$ich['benutzer_id'];

if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    $zurueck = fn() => umleiten('marketing/kampagne.php', ['id' => $id]);
    try {
        switch ($aktion) {
            case 'speichern':
                $w = array_merge($w, $_POST);
                $neueId = $m->kampagneSpeichern($id, $_POST, $benutzerId);
                flash($id === null ? 'Die Kampagne ist angelegt. Jetzt Empfänger hinzufügen.' : 'Die Kampagne ist gespeichert.');
                umleiten('marketing/kampagne.php', ['id' => $neueId]);
            case 'loeschen':
                $m->kampagneLoeschen((int)$id);
                flash('Die Kampagne ist gelöscht.');
                umleiten('marketing/index.php');
            case 'csv':
                $datei = $_FILES['csv'] ?? null;
                if (!is_array($datei) || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$datei['tmp_name'])) {
                    throw new EingabeFehler('Bitte eine CSV-Datei auswählen.');
                }
                $inhalt = (string)file_get_contents((string)$datei['tmp_name']);
                $zeilen = MarketingCsv::lesen($inhalt);
                Archiv::ablegenFallsAktiv(db(), $ich['org_id'], $inhalt, (string)$datei['name'], 'marketing', 'importdatei', null, null, null,
                    ['schlagwoerter' => 'Import Marketing', 'beschreibung' => 'Empfängerliste der Kampagne #' . (int)$id]);
                $importBericht = $m->csvImportieren((int)$id, $zeilen);
                $k = $m->kampagne((int)$id);
                break;
            case 'entfernen':
                $m->empfaengerEntfernen((int)($_POST['empfaenger'] ?? 0));
                flash('Empfänger entfernt.');
                $zurueck();
            case 'starten':
                $m->versandStarten((int)$id, !empty($_POST['einwilligung']));
                flash('Der Versand läuft – bitte die Seite geöffnet lassen, bis alle Mails gesendet sind.');
                $zurueck();
            case 'wiederholen':
                $n = $m->fehlerWiederholen((int)$id);
                flash($n > 0 ? "$n gescheiterte Mail(s) werden erneut gesendet." : 'Keine gescheiterten Mails.');
                $zurueck();
            case 'antwort':
                if ($m->antwortErhalten((int)($_POST['empfaenger'] ?? 0), $benutzerId)) {
                    workflowNachMarketingAntwort((int)$_POST['empfaenger']);
                }
                flash($k['anlass'] !== '' ? 'Antwort vermerkt. Dieser Kunde kommt nicht auf die Anrufliste.' : 'Antwort vermerkt – an diesen Empfänger geht kein Follow-up mehr.');
                $zurueck();
            case 'chance':
                if (!appAn('crm')) {
                    throw new EingabeFehler('Die App CRM ist für eure Organisation nicht freigeschaltet.');
                }
                $cid = $m->chanceAnlegen((int)($_POST['empfaenger'] ?? 0), $benutzerId);
                flash('Verkaufschance angelegt.');
                umleiten('crm/ansehen.php', ['id' => $cid]);
            default:
                throw new EingabeFehler('Unbekannte Aktion.');
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$bearbeitbar = $k === null || $k['status'] === 'entwurf';
$empfaenger = $k ? $m->empfaenger((int)$k['id']) : [];
$zaehl = array_count_values(array_column($empfaenger, 'status'));
$kiAn = MarketingAgent::verfuegbar($ich['org']);
$ohneEntwurf = array_map(fn($e) => (int)$e['id'], array_filter($empfaenger, fn($e) => $e['status'] === 'neu'));

// Kampagne aus den Bestandskunden-Vorschlägen; Werbestatus nur im Piloten bzw. bei Anlass
$mitAnlass = $k !== null && $k['anlass'] !== '';
$werbestatus = $k !== null && ($mitAnlass || Bestandskunden::pilot($ich['org'])) ? (new Werbestatus(db(), $ich['org_id']))->statusListe('mail', array_column($empfaenger, 'email')) : [];
$ungeklaert = count(array_filter($empfaenger, fn($e) => in_array($e['status'], ['neu', 'entwurf'], true) && ($werbestatus[$e['email']] ?? '') === 'ungeklaert'));

$titel = $k ? $k['name'] : 'Neue Kampagne';
$unter = 'kampagnen';
$zusatzSkripte = ['js/marketing.js'];
if ($k) {
    $kopfAktionen = '<span class="badge ' . ($k['status'] === 'versendet' ? 'badge-plus' : ($k['status'] === 'versand' ? 'badge-warn' : '')) . '">' . e(Marketing::KAMPAGNEN_STATUS[$k['status']]) . '</span>';
}
require __DIR__ . '/../includes/kopf.php';
$feldText = fn(string $name) => e((string)($w[$name] ?? ''));
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($importBericht !== null): ?>
  <div class="hinweis <?= $importBericht['fehler'] === [] ? 'hinweis-ok' : 'hinweis-info' ?> mb-5" role="status">
    CSV-Import: <?= (int)$importBericht['angelegt'] ?> neue Kontakte angelegt, <?= (int)$importBericht['vorhanden'] ?> vorhandene genutzt, <?= (int)$importBericht['empfaenger'] ?> Empfänger hinzugefügt.
    <?php if ($importBericht['fehler'] !== []): ?><ul class="mt-1 list-disc pl-5 text-xs"><?php foreach (array_slice($importBericht['fehler'], 0, 20) as $f): ?><li><?= e($f) ?></li><?php endforeach; ?></ul><?php endif; ?>
  </div>
<?php endif; ?>

<div class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.35fr)]">
<form method="post" class="space-y-6" id="kampagne-form" data-kampagne="<?= (int)($k['id'] ?? 0) ?>">
  <?= csrfFeld() ?>
  <input type="hidden" name="aktion" value="speichern">
  <fieldset class="karte" <?= $bearbeitbar ? '' : 'disabled' ?>>
    <div class="karte-kopf"><h2 class="karte-titel">1 · Kampagne und Briefing</h2></div>
    <div class="karte-inhalt space-y-4">
      <div><label class="label" for="f-name">Name der Kampagne *</label><input class="input" id="f-name" name="name" value="<?= $feldText('name') ?>" maxlength="150" required placeholder="z. B. Wartungsverträge Frühjahr"></div>
      <div>
        <label class="label" for="f-briefing">Briefing für den KI-Agenten</label>
        <textarea class="textarea min-h-32" id="f-briefing" name="briefing" maxlength="4000" placeholder="Worum geht es? Anlass, Angebot, Nutzen für den Empfänger, gewünschter nächster Schritt, Tonfall."><?= $feldText('briefing') ?></textarea>
        <p class="mt-1 text-xs text-leise"><?= $kiAn ? 'Der KI-Assistent schreibt daraus für jeden Empfänger einen eigenen Entwurf und nutzt dabei Kontaktdaten und CRM-Verlauf eurer Organisation.' : 'Im lokalen Modus ohne KI wird das Briefing nicht verwendet – die Entwürfe entstehen aus der Vorlage.' ?></p>
      </div>
      <details class="rounded-lg border border-linie p-3" <?= !$kiAn || trim((string)$w['text_vorlage']) !== '' ? 'open' : '' ?>>
        <summary class="cursor-pointer text-sm font-medium text-tinte">Vorlage für die erste Mail <?= $kiAn ? '(optional, Orientierung für den Agenten)' : '(Pflicht im lokalen Modus)' ?></summary>
        <div class="mt-3 space-y-3">
          <div><label class="label" for="f-bv">Betreff</label><input class="input" id="f-bv" name="betreff_vorlage" value="<?= $feldText('betreff_vorlage') ?>" maxlength="200"></div>
          <div><label class="label" for="f-tv">Text</label><textarea class="textarea min-h-40" id="f-tv" name="text_vorlage" maxlength="8000" placeholder="{anrede},&#10;&#10;…"><?= $feldText('text_vorlage') ?></textarea></div>
          <?php if ($kiAn && $bearbeitbar && $k && !$mitAnlass): ?><button type="button" class="btn btn-rand btn-klein" data-mkt-vorlage="erst" data-ziel-betreff="f-bv" data-ziel-text="f-tv">Vorlage vom KI-Agenten schreiben lassen</button><?php endif; ?>
        </div>
      </details>
      <?php if ($mitAnlass): ?>
      <p class="text-sm text-text">Statt einer zweiten Mail gibt es <?= Bestandskunden::ANRUF_NACH_TAGEN ?> Tage nach dem Versand eine Anrufliste.</p>
      <?php else: ?>
      <div class="rounded-lg border border-linie p-3">
        <label class="flex items-center gap-2 text-sm font-medium text-tinte"><input type="checkbox" name="followup" value="1" class="size-4 accent-akzent" <?= $w['followup_tage'] ? 'checked' : '' ?>> Follow-up an alle ohne Antwort nach
          <input class="input h-8 w-16 text-center" type="number" min="1" max="60" name="followup_tage" value="<?= e((string)($w['followup_tage'] ?: 7)) ?>" aria-label="Tage bis zum Follow-up"> Tagen</label>
        <div class="mt-3 space-y-3">
          <div><label class="label" for="f-fb">Betreff des Follow-ups</label><input class="input" id="f-fb" name="followup_betreff" value="<?= $feldText('followup_betreff') ?>" maxlength="200" placeholder="leer = „Re: “ + Betreff der ersten Mail"></div>
          <div><label class="label" for="f-ft">Text des Follow-ups</label><textarea class="textarea" id="f-ft" name="followup_text" maxlength="8000" placeholder="{anrede},&#10;&#10;…"><?= $feldText('followup_text') ?></textarea></div>
          <?php if ($kiAn && $bearbeitbar && $k): ?><button type="button" class="btn btn-rand btn-klein" data-mkt-vorlage="followup" data-ziel-betreff="f-fb" data-ziel-text="f-ft">Follow-up vom KI-Agenten schreiben lassen</button><?php endif; ?>
          <p class="text-xs text-leise">Das Follow-up wird mit dem Versand freigegeben und geht automatisch an alle, die nicht geantwortet und sich nicht abgemeldet haben. Antworten vermerkt ihr unten mit „Antwort erhalten“.</p>
        </div>
      </div>
      <?php endif; ?>
      <p class="text-xs text-leise">Platzhalter: <?= implode(', ', array_map(fn($p, $t) => '<code title="' . e($t) . '">' . e($p) . '</code>', array_keys(Marketing::PLATZHALTER), Marketing::PLATZHALTER)) ?></p>
      <?php if (!$mitAnlass): ?><label class="flex items-start gap-2 text-sm"><input type="checkbox" name="tracking" value="1" class="mt-0.5 size-4 accent-akzent" <?= $w['tracking'] ? 'checked' : '' ?>>
        <span><span class="font-medium text-tinte">Öffnungen zählen</span><br><span class="text-xs text-leise">Fügt ein Zählpixel ein. Nur einschalten, wenn die Empfänger in die Messung eingewilligt haben (DSGVO, § 25 TDDDG).</span></span></label><?php endif; ?>
    </div>
    <?php if ($bearbeitbar): ?>
    <div class="flex justify-between gap-2 border-t border-linie px-5 py-3">
      <?php if ($k): ?><button name="aktion" value="loeschen" class="btn btn-gefahr" formnovalidate data-bestaetigen="Kampagne mit allen Empfängern und Entwürfen löschen?">Löschen</button><?php else: ?><span></span><?php endif; ?>
      <button class="btn btn-primaer"><?= $k ? 'Speichern' : 'Kampagne anlegen' ?></button>
    </div>
    <?php endif; ?>
  </fieldset>
</form>

<?php if ($k): ?>
<div class="space-y-6">
  <section class="karte">
    <div class="karte-kopf">
      <h2 class="karte-titel">2 · Empfänger <span class="font-normal text-leise">(<?= count($empfaenger) ?>)</span></h2>
      <?php if ($bearbeitbar): ?><a class="btn btn-rand btn-klein" href="<?= e(url('marketing/empfaenger.php', ['kampagne' => $k['id']])) ?>">Aus Kontakten hinzufügen</a><?php endif; ?>
    </div>
    <?php if ($bearbeitbar): ?>
      <form method="post" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3 border-b border-linie px-5 py-3">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="csv">
        <div class="min-w-56 flex-1"><label class="label" for="f-csv">CSV importieren</label><input class="input py-1.5" type="file" id="f-csv" name="csv" accept=".csv,text/csv,text/plain" required></div>
        <button class="btn btn-rand">Importieren</button>
        <p class="w-full text-xs text-leise">Kopfzeile mit „E-Mail“, dazu z. B. Vorname, Nachname, Firma, Position, Anrede. Neue Adressen werden als Kontakte angelegt, vorhandene genutzt.</p>
      </form>
    <?php endif; ?>
    <?php if ($empfaenger === []): ?>
      <div class="p-5"><div class="leer">Noch keine Empfänger.</div></div>
    <?php else: ?>
      <div class="max-h-[34rem] overflow-auto"><table class="tabelle">
        <thead><tr><th>Empfänger</th><th>Status</th><th>Betreff</th><?php if (!$bearbeitbar): ?><th>Gesendet</th><?php if ($k['tracking']): ?><th>Geöffnet</th><?php endif; ?><th>Antwort</th><?php endif; ?><th></th></tr></thead>
        <tbody>
        <?php foreach ($empfaenger as $e): ?>
          <tr data-empfaenger="<?= (int)$e['id'] ?>">
            <td><span class="font-medium text-tinte"><?= e($e['name']) ?></span><br><span class="text-xs text-leise"><?= e($e['email']) ?></span><?= isset($werbestatus[$e['email']]) ? '<br>' . werbestatusBadge($werbestatus[$e['email']]) : '' ?></td>
            <td class="whitespace-nowrap" data-status><?= mktStatusBadge($e['status']) ?><?= in_array($e['status'], ['fehler', 'ausgelassen'], true) && $e['fehler'] ? '<br><span class="text-xs text-minus">' . e(kurz((string)$e['fehler'], 80)) . '</span>' : '' ?></td>
            <td class="text-sm" data-betreff><?= e(kurz((string)$e['betreff'], 60)) ?></td>
            <?php if (!$bearbeitbar): ?>
              <td class="whitespace-nowrap text-xs text-leise"><?= $e['gesendet_am'] ? e(date('d.m.Y H:i', strtotime((string)$e['gesendet_am']))) : '' ?><?= $e['followup_am'] ? '<br>Follow-up ' . e(date('d.m.Y', strtotime((string)$e['followup_am']))) : '' ?></td>
              <?php if ($k['tracking']): ?><td class="whitespace-nowrap text-xs"><?= $e['geoeffnet_am'] ? e(date('d.m.Y', strtotime((string)$e['geoeffnet_am']))) : '–' ?></td><?php endif; ?>
              <td class="whitespace-nowrap text-xs"><?= $e['geantwortet_am'] ? '<span class="badge badge-plus">' . e(date('d.m.Y', strtotime((string)$e['geantwortet_am']))) . '</span>' : '' ?></td>
            <?php endif; ?>
            <td class="whitespace-nowrap text-right">
              <?php if ($bearbeitbar): ?>
                <?php if ($e['status'] !== 'gesperrt'): ?><a class="btn btn-geist btn-klein" href="<?= e(url('marketing/entwurf.php', ['id' => $e['id']])) ?>"><?= $e['status'] === 'neu' ? 'Schreiben' : 'Bearbeiten' ?></a><?php endif; ?>
                <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="aktion" value="entfernen"><input type="hidden" name="empfaenger" value="<?= (int)$e['id'] ?>"><button class="btn btn-geist btn-klein text-minus" aria-label="Empfänger entfernen">Entfernen</button></form>
              <?php elseif ($e['status'] === 'gesendet'): ?>
                <a class="btn btn-geist btn-klein" href="<?= e(url('marketing/entwurf.php', ['id' => $e['id']])) ?>">Ansehen</a>
                <?php if (!$e['geantwortet_am']): ?><form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="aktion" value="antwort"><input type="hidden" name="empfaenger" value="<?= (int)$e['id'] ?>"><button class="btn btn-rand btn-klein">Antwort erhalten</button></form><?php endif; ?>
                <?php if (appAn('crm') && $e['kontakt_id']): ?><form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="aktion" value="chance"><input type="hidden" name="empfaenger" value="<?= (int)$e['id'] ?>"><button class="btn btn-rand btn-klein">Verkaufschance</button></form><?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">3 · Entwürfe und Versand</h2></div>
    <div class="karte-inhalt space-y-4">
      <?php if ($bearbeitbar): ?>
        <p class="text-sm text-text">
          <?= (int)($zaehl['entwurf'] ?? 0) ?> Entwürfe bereit, <?= count($ohneEntwurf) ?> ohne Entwurf, <?= (int)($zaehl['ausgelassen'] ?? 0) ?> ausgelassen<?= !empty($zaehl['gesperrt']) ? ', ' . (int)$zaehl['gesperrt'] . ' abgemeldet (werden nicht angeschrieben)' : '' ?>.
        </p>
        <?php if ($ungeklaert > 0): ?>
          <div class="hinweis hinweis-warn">Bei <?= $ungeklaert === 1 ? '1 Empfänger' : $ungeklaert . ' Empfängern' ?> ist der Werbestatus ungeklärt. <?= $mitAnlass ? 'Ungeklärte Kontakte werden nicht angeschrieben.' : 'Bitte vor dem Versand prüfen, ob ihr dorthin Werbung schicken dürft.' ?></div>
        <?php endif; ?>
        <?php if ($ohneEntwurf !== []): ?>
          <div>
            <button type="button" class="btn btn-akzent" data-mkt-entwuerfe="<?= e(implode(',', $ohneEntwurf)) ?>"><?= $kiAn ? 'Entwürfe vom KI-Agenten erstellen' : 'Entwürfe aus der Vorlage erstellen' ?> (<?= count($ohneEntwurf) ?>)</button>
            <p class="mt-2 hidden text-sm text-leise" data-mkt-fortschritt role="status" aria-live="polite"></p>
            <p class="mt-1 text-xs text-leise"><?= $kiAn ? 'Je Empfänger eine Anfrage an euer KI-Modell; das kann pro Entwurf einige Sekunden dauern. Bitte die Seite geöffnet lassen.' : 'Vorher die Vorlage speichern.' ?></p>
          </div>
        <?php endif; ?>
        <form method="post" class="space-y-3 border-t border-linie pt-4">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="starten">
          <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="einwilligung" value="1" class="mt-0.5 size-4 accent-akzent" required>
            <span>Ich bestätige, dass alle Empfänger eingewilligt haben oder bestehende Kunden sind, denen wir zu ähnlichen Angeboten schreiben dürfen (§ 7 UWG). Jede Mail enthält einen Abmeldelink.</span></label>
          <button class="btn btn-primaer" <?= empty($zaehl['entwurf']) || $ohneEntwurf !== [] ? 'disabled' : '' ?> data-bestaetigen="<?= (int)($zaehl['entwurf'] ?? 0) ?> Mail(s) jetzt senden? Danach lässt sich die Kampagne nicht mehr ändern.">Kampagne senden (<?= (int)($zaehl['entwurf'] ?? 0) ?>)</button>
        </form>
      <?php elseif ($k['status'] === 'versand'): ?>
        <div data-mkt-senden="<?= (int)$k['id'] ?>">
          <p class="text-sm text-text" data-mkt-fortschritt role="status" aria-live="polite">Versand läuft … noch <?= (int)($zaehl['entwurf'] ?? 0) ?> Mail(s).</p>
          <p class="mt-1 text-xs text-leise">Bitte die Seite geöffnet lassen. Die Mails gehen in Schritten zu je <?= Marketing::SENDEN_JE_SCHRITT ?> über euer Postfach.</p>
        </div>
      <?php else: ?>
        <p class="text-sm text-text">Versendet am <?= e(date('d.m.Y H:i', strtotime((string)$k['gesendet_am']))) ?>: <?= (int)($zaehl['gesendet'] ?? 0) ?> gesendet<?= !empty($zaehl['fehler']) ? ', <span class="text-minus">' . (int)$zaehl['fehler'] . ' gescheitert</span>' : '' ?><?= !empty($zaehl['gesperrt']) ? ', ' . (int)$zaehl['gesperrt'] . ' abgemeldet' : '' ?><?= !empty($zaehl['ausgelassen']) ? ', ' . (int)$zaehl['ausgelassen'] . ' ausgelassen' : '' ?>.
          <?= $k['followup_tage'] ? 'Follow-up nach ' . (int)$k['followup_tage'] . ' Tagen an alle ohne Antwort.' : '' ?></p>
        <?php if ($mitAnlass): $erg = (new Bestandskunden(db(), $ich['org_id']))->ergebnis((int)$k['id']); ?>
          <dl class="divide-y divide-linie rounded-lg border border-linie text-sm">
            <?php foreach (['Angenommene Vorschläge' => 'angenommen', 'Zuvor übersprungen' => 'uebersprungen', 'Verkaufschancen' => 'chancen', 'Folgeaufträge mit Rechnung' => 'auftraege'] as $text => $feld): ?>
              <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-leise"><?= e($text) ?></dt><dd class="font-medium tabular-nums text-tinte"><?= (int)$erg[$feld] ?></dd></div>
            <?php endforeach; ?>
          </dl>
          <?php if (Bestandskunden::pilot($ich['org'])): ?><a class="btn btn-rand" href="<?= e(url('marketing/anrufliste.php', ['kampagne' => $k['id']])) ?>">Anrufliste öffnen</a><?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($zaehl['fehler'])): ?>
          <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="wiederholen"><button class="btn btn-rand">Gescheiterte erneut senden</button></form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </section>
</div>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
