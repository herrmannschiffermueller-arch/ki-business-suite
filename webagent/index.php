<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
// Frage aus dem Feld der Übersicht: kurz in der Sitzung merken und umleiten, damit Neuladen sie nicht erneut stellt
if (istPost()) {
    csrfPruefen();
    $_SESSION['webagent_vorfrage'] = mb_substr(trim((string)($_POST['frage'] ?? '')), 0, 8000);
    umleiten('webagent/index.php');
}
$vorfrage = (string)($_SESSION['webagent_vorfrage'] ?? '');
unset($_SESSION['webagent_vorfrage']);
$agent = new Agent(db(), $ich['org_id'], $ich['benutzer_id']);
$verlauf = $agent->verlauf();
$freigabe = $agent->offeneFreigabe();
$bereit = Agent::bereit($ich['org']);
$lokal = Agent::lokal($ich['org']);
// Zur Wahl stehen nur die vom Administrator freigegebenen Modelle, deren API-Schlüssel nicht abgelehnt wird
if (!$lokal) {
    KiPruefung::pruefen(db(), $ich['org_id']);
    $bereit = KiModelle::bereit($ich['org_id']);
}
$modellGruppen = $lokal ? [] : KiModelle::auswahl($ich['org_id']);
$modellWahl = $lokal || !$bereit ? '' : $agent->modellId();

$titel = 'KI-Assistent';
$app = 'webagent';
$kopfAktionen = ($lokal ? '<span class="badge badge-akzent" title="Suche in euren Daten ohne KI-Modell – nichts verlässt den Server">Lokaler Modus</span>' : '')
    . ($verlauf !== [] ? '<button type="button" class="btn btn-rand" data-neues-gespraech>Neues Gespräch</button>' : '');
$zusatzSkripte = ['js/piper-stimme.js', 'js/webagent.js'];
require __DIR__ . '/../includes/kopf.php';

// Nur die sichtbaren Teile: Benutzertexte, Antworttexte und benutzte Werkzeuge
$blasen = [];
foreach ($verlauf as $n) {
    if ($n['role'] === 'user') {
        $t = is_string($n['content']) ? $n['content'] : implode("\n", array_map(fn($b) => $b['text'] ?? '', array_filter((array)$n['content'], fn($b) => ($b['type'] ?? '') === 'text')));
        if (trim($t) !== '') {
            $blasen[] = ['wer' => 'ich', 'text' => $t];
        }
        continue;
    }
    $werkzeuge = array_values(array_map(fn($b) => $b['name'] === 'web_search' ? 'Websuche' : (Agent::WERKZEUG_NAMEN[$b['name']] ?? $b['name']), array_filter((array)$n['content'],
        fn($b) => ($b['type'] ?? '') === 'tool_use' || (($b['type'] ?? '') === 'server_tool_use' && ($b['name'] ?? '') === 'web_search'))));
    $t = Agent::text((array)$n['content']);
    $medien = array_values(array_map(fn($b) => (int)($b['medium_id'] ?? 0), array_filter((array)$n['content'], fn($b) => ($b['type'] ?? '') === 'medium')));
    if ($t !== '' || $werkzeuge !== []) {
        $blasen[] = ['wer' => 'agent', 'text' => $t, 'werkzeuge' => $werkzeuge, 'medien' => $medien];
    }
}
$vorschlaege = ['Welche Rechnungen sind überfällig?', 'Wie steht die Vertriebspipeline?', 'Wie hoch ist der Gewinn in diesem Jahr?', 'Wie stelle ich eine Rechnung?'];
// Vereinsverwaltung: Anfragen aus dem Vereinsalltag (kein CRM; Texte schreibt nur ein KI-Modell). Keine Fragen zu einzelnen
// Mitgliedern – dafür hat der KI-Assistent kein Werkzeug.
$verein = in_array('verein', Apps::pakete((string)($ich['org']['paket'] ?? '')), true);
if ($verein) {
    $vorschlaege = array_values(array_filter([
        $lokal ? '' : 'Schreibe eine Einladung zur Mitgliederversammlung',
        appAn('rechnungen') ? 'Welche Rechnungen sind überfällig?' : '',
        appAn('fibu') ? 'Wie hoch sind Einnahmen und Ausgaben in diesem Jahr?' : '',
        appAn('projekte') ? 'Wie steht es um unsere Projekte?' : '',
        $lokal ? '' : 'Entwirf ein Dankschreiben an unsere Sponsoren',
        appAn('mitglieder') ? 'Wie lege ich Mitgliedsbeiträge fest?' : '',
    ]));
}
// Persönliche Postfächer (Baustein „mail“): nur für den Besitzer, nutzbar mit KI-Modell
$mailFrei = AgentBausteine::postfaecher($ich['org'], $ich['benutzer_id']) !== [];
$googleFrei = AgentBausteine::darf($ich['org'], $ich['benutzer_id'], 'google') && (AgentBausteine::google($ich['org'])['refresh_token'] ?? '') !== '' && AgentBausteine::googleApps($ich['org']) !== [];
if ($googleFrei && !$lokal) {
    $vorschlaege = ['Welche Termine habe ich diese Woche?', ...$vorschlaege];
}
if ($mailFrei && !$lokal) {
    $vorschlaege = ['Fasse die neuesten Mails zusammen', ...$vorschlaege];
}
// Symbol je Vorschlag (Pfade eines 24er-Rasters)
$zeichen = [
    'Fasse die neuesten Mails zusammen' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 7 8.5 6 8.5-6"/>',
    'Welche Termine habe ich diese Woche?' => '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M8 3v4M16 3v4M3.5 10h17"/>',
    'Welche Rechnungen sind überfällig?' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M12 7.5v5M12 15.5h.01"/>',
    'Wie steht die Vertriebspipeline?' => '<path d="M3.5 5h17L14 12.5V19l-4 2v-8.5z"/>',
    'Wie hoch ist der Gewinn in diesem Jahr?' => '<path d="M3.5 17 9 11.5l4 4 7.5-8"/><path d="M15 7.5h5.5V13"/>',
    'Wie stelle ich eine Rechnung?' => '<circle cx="12" cy="12" r="9"/><path d="M9.2 9.3a2.9 2.9 0 0 1 5.6.9c0 2-2.8 2.3-2.8 4M12 17.5h.01"/>',
    'Schreibe eine Einladung zur Mitgliederversammlung' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.8a3.5 3.5 0 0 1 0 6.4M17.5 14.2A6.5 6.5 0 0 1 21.5 20"/>',
    'Wie hoch sind Einnahmen und Ausgaben in diesem Jahr?' => '<path d="M3.5 17 9 11.5l4 4 7.5-8"/><path d="M15 7.5h5.5V13"/>',
    'Wie steht es um unsere Projekte?' => '<rect x="3.5" y="4" width="17" height="16" rx="2"/><path d="M8 8v8M12 8v5M16 8v3"/>',
    'Entwirf ein Dankschreiben an unsere Sponsoren' => '<path d="M12 20s-8-4.6-8-10.5A4.5 4.5 0 0 1 12 6.7a4.5 4.5 0 0 1 8 2.8C20 15.4 12 20 12 20z"/>',
    'Wie lege ich Mitgliedsbeiträge fest?' => '<circle cx="12" cy="12" r="9"/><path d="M9.2 9.3a2.9 2.9 0 0 1 5.6.9c0 2-2.8 2.3-2.8 4M12 17.5h.01"/>',
];
$zugriffe = implode(' und ', array_keys(array_filter(['deine Postfächer' => $mailFrei, 'deine Google-Apps' => $googleFrei])));
$webFrei = AgentWeb::fuer($ich['org']) !== null;
$elevenlabs = AgentStimme::fuer($ich['org'], $ich['benutzer_id'], db()) !== null;
// Mailanhänge: hochladen und erhaltene Anhänge laden
$anhaengeFrei = $mailFrei && !$lokal;
AgentUpload::aufraeumen(db());
// Bilder (Stability über Bedrock): Anzeige im Verlauf
$ablage = new AgentMedien(db(), $ich['org'], $ich['benutzer_id'], new BedrockBild('', KiAnbieter::STABILITY_MODELL_STANDARD));
$medienFrei = KiModelle::bildFrei($ich['org_id'], db());
AgentMedien::aufraeumen(db());
foreach ($blasen as &$bl) {
    foreach ($bl['medien'] ?? [] as $i => $id) {
        $bl['medien'][$i] = $ablage->info($id) ?? ['id' => $id, 'art' => '', 'status' => 'weg', 'meldung' => ''];
    }
}
unset($bl);
$uploads = $anhaengeFrei ? array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'groesse' => Archiv::groesseText($u['groesse'])], AgentUpload::liste(db(), $ich['org_id'], $ich['benutzer_id'])) : [];
?>
<?php if (!$bereit): ?>
  <div class="leer max-w-3xl">Der KI-Assistent ist auf „Mit KI-Modell“ gestellt, aber <?= array_filter(KiModelle::zugaenge($ich['org_id']), fn($z) => $z['abgelehnt']) !== [] ? 'der hinterlegte API-Schlüssel wird vom Anbieter abgelehnt.' : 'es ist noch kein KI-Anbieter eingerichtet.' ?>
    <?= $ich['benutzer']['rolle'] === 'admin' ? '<a class="text-akzent-lesbar underline" href="' . e(url('einstellungen/webagent.php')) . '">Jetzt einrichten</a>' : 'Bitte einen Administrator, ihn unter Einstellungen → KI-Assistent einzutragen.' ?></div>
<?php else: ?>
<div class="wa mx-auto flex w-full max-w-3xl flex-col" id="webagent" data-zustand="ruhe" data-api="<?= e(url('webagent/api.php')) ?>"<?= $vorfrage !== '' ? ' data-vorfrage="' . e($vorfrage) . '"' : '' ?><?= is_file(KBS_WURZEL . '/assets/stimme/de_DE-thorsten-medium.onnx') ? ' data-stimme="' . e(url('assets/stimme/')) . '"' : '' ?><?= $elevenlabs ? ' data-elevenlabs="' . e(url('webagent/stimme.php')) . '"' : '' ?><?= $medienFrei ? ' data-medien="' . e(url('webagent/medien.php')) . '"' : '' ?><?= $videoFrei ? '' : '' ?><?= $anhaengeFrei ? ' data-anhang="' . e(url('webagent/anhang.php')) . '" data-uploads="' . e((string)json_encode($uploads, JSON_UNESCAPED_UNICODE)) . '"' : '' ?>>
  <ol class="flex flex-1 flex-col gap-5" id="verlauf" aria-live="polite">
    <?php if ($blasen === []): ?>
      <li class="wa-start" id="begruessung">
        <span class="wa-kern wa-kern-gross" aria-hidden="true"></span>
        <h2 class="wa-titel">Wobei kann ich helfen, <?= e(explode(' ', $ich['benutzer']['name'])[0]) ?>?</h2>
        <?php if ($lokal): ?>
          <p class="wa-intro">Lokaler Modus: Ich suche nach Stichwörtern in den Kontakten, <?= $verein ? '' : 'im CRM, ' ?>in Rechnungen, Projekten und Buchungen von <?= e($ich['org']['name']) ?> und in der Hilfe zur Suite – ohne KI-Modell, nichts verlässt den Server. Am besten mit Namen, Firmen, Rechnungsnummern oder Begriffen wie „offene Rechnungen“, <?= $verein ? '' : '„Pipeline“, ' ?>„Gewinn“ oder „Projekte“ fragen.</p>
        <?php else: ?>
          <p class="wa-intro">Ich kenne die Kontakte, <?= $verein ? '' : 'das CRM, ' ?>die Rechnungen, Projekte und Zahlen der FIBU von <?= e($ich['org']['name']) ?> und weiß, wie die Suite funktioniert. <?= $zugriffe !== '' ? e("Außerdem nutze ich $zugriffe; senden, ändern und löschen nur nach deiner Freigabe. ") . ($webFrei ? 'Bei Bedarf suche ich auch im Internet.' : 'Im Internet suche ich nicht.') : ($webFrei ? 'Bei Bedarf suche ich auch im Internet.' : 'Ich suche nur hier – nicht im Internet.') ?></p>
        <?php endif; ?>
        <?php if ($zugriffe !== '' && $lokal): ?>
          <p class="wa-intro"><?= e(ucfirst($zugriffe)) ?> nutzt der KI-Assistent erst mit der Arbeitsweise „Mit KI-Modell“ (<a class="text-akzent-lesbar underline" href="<?= e(url('einstellungen/webagent.php')) ?>">Einstellungen → KI-Assistent</a>).</p>
        <?php endif; ?>
        <div class="wa-vorschlaege">
          <?php foreach ($vorschlaege as $v): ?><button type="button" class="wa-vorschlag" data-vorschlag><span class="wa-vorschlag-zeichen" aria-hidden="true"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><?= $zeichen[$v] ?? '' ?></svg></span><span><?= e($v) ?></span></button><?php endforeach; ?>
        </div>
      </li>
    <?php endif; ?>
    <?php foreach ($blasen as $bl): ?>
      <?php if ($bl['wer'] === 'ich'): ?>
        <li class="wa-ich"><div class="wa-frage"><?= e($bl['text']) ?></div></li>
      <?php else: ?>
        <li class="wa-agent"><span class="wa-kern wa-kern-klein" aria-hidden="true"></span><div class="wa-spalte">
          <?php if ($bl['werkzeuge']): ?><p class="wa-werkzeug">Nachgesehen: <?= e(implode(', ', array_unique($bl['werkzeuge']))) ?></p><?php endif; ?>
          <?php if ($bl['text'] !== ''): ?><div class="agent-text wa-antwort" data-markdown><?= e($bl['text']) ?></div><?php endif; ?>
          <?php foreach ($bl['medien'] as $medium): ?><div class="mt-2" data-medium-box="<?= e((string)json_encode($medium, JSON_UNESCAPED_UNICODE)) ?>"></div><?php endforeach; ?>
        </div></li>
      <?php endif; ?>
    <?php endforeach; ?>
  </ol>

  <div id="freigabe" class="<?= $freigabe ? '' : 'hidden ' ?>wa-freigabe" role="alertdialog" aria-labelledby="freigabe-titel">
    <p id="freigabe-titel" class="text-sm font-semibold text-tinte">Der KI-Assistent bittet um deine Freigabe</p>
    <p class="mt-1 max-h-80 overflow-y-auto whitespace-pre-wrap break-words text-sm text-text" id="freigabe-text"><?= e($freigabe['beschreibung'] ?? '') ?></p>
    <div class="mt-3 flex gap-2">
      <button type="button" class="btn btn-primaer btn-klein" data-entscheidung="ja">Ausführen</button>
      <button type="button" class="btn btn-rand btn-klein" data-entscheidung="nein">Ablehnen</button>
    </div>
    <input type="hidden" id="freigabe-token" value="<?= e($freigabe['token'] ?? '') ?>">
  </div>

  <form id="eingabe" class="wa-eingabe">
    <?php if ($anhaengeFrei): ?>
    <ul class="flex w-full flex-wrap gap-2 px-1 pt-1" id="upload-liste" aria-label="Vorgemerkte Anhänge" hidden></ul>
    <input type="file" id="upload-datei" multiple hidden>
    <?php endif; ?>
    <label for="frage" class="sr-only">Frage an den KI-Assistenten</label>
    <textarea id="frage" rows="1" maxlength="8000" class="wa-feld" placeholder="Frage stellen …" title="Enter sendet, Umschalt+Enter macht eine neue Zeile"></textarea>
    <div class="wa-leiste">
      <?php if ($anhaengeFrei): ?>
      <button type="button" class="wa-knopf" id="upload-knopf" aria-label="Datei als Mailanhang hochladen" title="Datei als Mailanhang hochladen (wird höchstens einen Tag gespeichert)"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 11.5-8.6 8.6a5.5 5.5 0 0 1-7.8-7.8l9-9a3.7 3.7 0 0 1 5.2 5.2l-8.9 9a1.8 1.8 0 0 1-2.6-2.6l8.2-8.2"/></svg></button>
      <?php endif; ?>
      <?php if ($modellGruppen !== []): ?>
        <label class="min-w-0" for="modell-wahl"><span class="sr-only">Modell</span>
          <select id="modell-wahl" class="wa-wahl max-w-56" title="Modell – gilt für deine nächsten Fragen und wird gemerkt">
            <?php foreach ($modellGruppen as $g): ?>
              <optgroup label="<?= e($g['anbieterName']) ?>">
                <?php foreach ($g['modelle'] as $m): ?><option value="<?= e($m['id']) ?>"<?php $art = $g['anbieter'] === 'bedrock' ? KiAnbieter::medienArt(KiModelle::modellName($m['id'])) : null; ?><?= $art !== null ? ' data-medium="' . $art . '"' : (KiAnbieter::nurChat($g['anbieter'], KiModelle::modellName($m['id'])) ? ' data-nurchat' : '') ?><?= $m['id'] === $modellWahl ? ' selected' : '' ?>><?= e($m['name']) ?></option><?php endforeach; ?>
              </optgroup>
            <?php endforeach; ?>
          </select>
        </label>
      <?php endif; ?>
      <div class="flex min-w-0 flex-wrap items-center gap-x-2.5 gap-y-2 max-sm:contents" id="vorlesen-schalter-feld" hidden>
        <label class="min-w-0" for="stimme-wahl"><span class="sr-only">Stimme</span>
          <select id="stimme-wahl" class="wa-wahl max-w-48" title="Stimme zum Vorlesen"></select>
        </label>
        <button type="button" class="wa-link" id="stimme-probe">Probe hören</button>
        <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs text-leise hover:text-tinte" title="Antworten automatisch vorlesen">
          <input type="checkbox" id="vorlesen-schalter" class="size-4 accent-[var(--kbs-akzent)]">
          <span>Vorlesen<span class="sr-only"> (Antworten automatisch)</span></span>
        </label>
      </div>
      <div class="ml-auto flex items-center gap-2">
        <button type="button" class="wa-knopf" id="mikro" hidden aria-pressed="false" aria-label="Frage sprechen" title="Frage sprechen (Spracherkennung auf dem Gerät)"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2.5" width="6" height="11.5" rx="3"/><path d="M5.5 10.5a6.5 6.5 0 0 0 13 0"/><path d="M12 17v4"/><path d="M8.5 21h7"/></svg></button>
        <button class="wa-senden" id="senden" aria-label="Senden" title="Senden"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5"/><path d="m5.5 11.5 6.5-6.5 6.5 6.5"/></svg></button>
      </div>
    </div>
  </form>
  <div class="px-3 text-center">
  <?php if ($anhaengeFrei): ?><p class="mt-1 text-xs text-leise" id="upload-hinweis" role="status" aria-live="polite" hidden></p><?php endif; ?>
  <p class="mt-1 hidden text-xs text-leise" id="mikro-hinweis" role="status" aria-live="polite"></p>
  <p class="mt-2 text-xs text-leise"><?= $lokal ? 'Lokaler Modus: Stichwortsuche ohne KI-Modell, es wird nichts geändert.' : 'Antworten können Fehler enthalten. Ändernde Aktionen laufen erst nach deiner Freigabe.' ?></p>
  <?php if ($modellGruppen !== []): ?><p class="mt-1 text-xs text-leise" id="nurchat-hinweis" hidden>Dieses Modell kann nur chatten<?= $webFrei ? ' und im Internet suchen' : '' ?>: Es sieht weder eure Daten noch Postfächer, Google oder das Gespräch mit den anderen Modellen. Für Fragen dazu bitte ein anderes Modell wählen.</p><?php endif; ?>
  <?php if ($medienFrei && !$lokal): ?><p class="mt-1 text-xs text-leise" id="medien-hinweis" hidden></p><?php endif; ?>
  <?php if ($elevenlabs): ?><p class="mt-1 text-xs text-leise" id="stimme-dienst" hidden>ElevenLabs-Stimme gewählt: Der vorgelesene Text geht an ElevenLabs und verbraucht dort Guthaben.</p><?php endif; ?>
  <p class="mt-1 text-xs text-leise" id="stimme-status" role="status" aria-live="polite" hidden></p>
  <p class="mt-1 hidden text-xs text-leise" id="vorlesen-hinweis">Vorlesen nicht möglich: Auf diesem Gerät ist keine deutsche Stimme installiert, die lokal arbeitet.</p>
  </div>
</div>
<?php endif;
require __DIR__ . '/../includes/fuss.php';
