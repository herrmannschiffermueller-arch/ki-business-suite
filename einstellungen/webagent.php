<?php
declare(strict_types=1);
require __DIR__ . '/_einstellungen.php';
adminPflicht();

// Mehrere KI-Anbieter gleichzeitig (KiModelle, Tabelle kbs_agent_zugaenge); die Benutzer wählen das Modell im Chat.
if (istPost()) {
    csrfPruefen();
    $anbieter = (string)($_POST['anbieter'] ?? '');
    try {
        if (isset($_POST['schalter'])) {
            AgentBausteine::schalten(db(), $ich['org_id'], $ich['benutzer_id'], array_filter((array)($_POST['an'] ?? []), 'is_string'));
            flash('Gespeichert.');
            header('Location: ' . url('einstellungen/webagent.php') . '#bausteine', true, 303);
            exit;
        }
        if (isset($_POST['persoenlich'])) {
            $was = (string)$_POST['persoenlich'];
            if ($was === 'uebernehmen') {
                AgentBausteine::uebernehmen(db(), $ich['org_id'], $ich['benutzer_id']);
                flash('Die persönlichen Zugänge gehören jetzt dir. Bitte deine Angaben eintragen: Gmail und Google unter Kommunikation → Konnektoren, alles Weitere hier unten.');
            } elseif ($was === 'entfernen') {
                AgentBausteine::mailEntfernen(db(), $ich['org_id'], $ich['benutzer_id'], ['imap_host']);
                flash('Der IMAP-Server ist gelöscht.');
            } else {
                AgentBausteine::mailSpeichern(db(), $ich['org_id'], $ich['benutzer_id'], array_intersect_key($_POST, ['imap_host' => 1]));
                $meldungen = [];
                $fehlerhaft = false;
                if ($was === 'testen') {
                    $konto = AgentBausteine::konten((new Organisationen(db()))->nachId($ich['org_id']))['firma'] ?? null;
                    if ($konto === null) {
                        $meldungen[] = 'Es ist noch kein Postfach eingetragen.';
                    } else {
                        try {
                            AgentMail::testen($konto);
                            $meldungen[] = $konto['adresse'] . ': Anmeldung gelungen.';
                        } catch (EingabeFehler $ex) {
                            $fehlerhaft = true;
                            $meldungen[] = $konto['adresse'] . ': ' . $ex->getMessage();
                        }
                    }
                }
                flash('Gespeichert.' . ($meldungen !== [] ? ' ' . implode(' ', $meldungen) : ''), $fehlerhaft ? 'fehler' : 'ok');
            }
            header('Location: ' . url('einstellungen/webagent.php') . '#postfaecher', true, 303);
            exit;
        }
        if (isset($_POST['stimme'])) {
            $was = (string)$_POST['stimme'];
            if ($was === 'entfernen') {
                AgentBausteine::stimmeEntfernen(db(), $ich['org_id'], $ich['benutzer_id']);
                flash('Dein ElevenLabs-Schlüssel ist gelöscht.');
            } else {
                AgentBausteine::stimmeSpeichern(db(), $ich['org_id'], $ich['benutzer_id'], $_POST);
                $meldung = 'Gespeichert.';
                if ($was === 'testen') {
                    $anzahl = AgentStimme::testen((string)AgentBausteine::stimmeSchluessel((new Organisationen(db()))->nachId($ich['org_id'])));
                    $meldung .= " ElevenLabs meldet $anzahl " . ($anzahl === 1 ? 'Stimme.' : 'Stimmen.');
                }
                flash($meldung);
            }
            header('Location: ' . url('einstellungen/webagent.php') . '#elevenlabs', true, 303);
            exit;
        }
        if (isset($_POST['modus'])) {
            if ($_POST['modus'] === 'ki' && !KiModelle::bereit($ich['org_id'])) {
                // Noch kein Anbieter: Wunsch merken und nach dem Einrichten unten automatisch einschalten.
                $_SESSION['kbs_ki_einschalten'] = $ich['org_id'];
                flash('„Mit KI-Modell“ ist vorgemerkt. Bitte jetzt unten mindestens einen Anbieter mit API-Schlüssel und Modell einrichten und speichern – danach ist das KI-Modell eingeschaltet.');
                header('Location: ' . url('einstellungen/webagent.php') . '#ki-anbieter', true, 303);
                exit;
            }
            Agent::modusSetzen(db(), $ich['org_id'], (string)$_POST['modus']);
            unset($_SESSION['kbs_ki_einschalten']);
            flash($_POST['modus'] === 'ki' ? 'Der KI-Assistent arbeitet jetzt mit dem KI-Modell.' : 'Der KI-Assistent arbeitet jetzt lokal – ohne KI-Modell.');
        } elseif (isset($_POST['standard'])) {
            KiModelle::standardSetzen(db(), $ich['org_id'], (string)$_POST['standard']);
            flash('Standardmodell gespeichert. Es gilt für alle, die im KI-Assistenten noch kein eigenes Modell gewählt haben, und für den Marketing-Agenten.');
        } elseif (isset($_POST['entfernen'])) {
            KiModelle::zugangEntfernen(db(), $ich['org_id'], $anbieter);
            unset($_SESSION['kbs_ki_modelle'][$anbieter]);
            $nochBereit = KiModelle::bereit($ich['org_id']);
            if (!$nochBereit) {
                Agent::modusSetzen(db(), $ich['org_id'], 'lokal');
                unset($_SESSION['kbs_ki_einschalten']);
            }
            flash('Der Zugang zu ' . KiAnbieter::name($anbieter) . ' wurde entfernt.' . ($nochBereit ? '' : ' Der KI-Assistent arbeitet wieder lokal.'));
        } elseif (isset($_POST['laden'])) {
            $liste = KiModelle::anbieterClient($ich['org_id'], $anbieter)->modelle();
            $_SESSION['kbs_ki_modelle'][$anbieter] = array_slice($liste, 0, 300);
            flash($liste === [] ? 'Der Anbieter hat keine Modelle gemeldet.' : count($liste) . ' Modelle geladen – bitte die gewünschten ankreuzen und speichern.', $liste === [] ? 'fehler' : 'ok');
            header('Location: ' . url('einstellungen/webagent.php') . '#anbieter-' . rawurlencode($anbieter), true, 303);
            exit;
        } else {
            $modelle = array_map('strval', (array)($_POST['modelle'] ?? []));
            foreach (preg_split('/[\s,;]+/', (string)($_POST['weitere'] ?? '')) as $m) {
                $modelle[] = $m;
            }
            $ziel = $anbieter === 'bedrock' ? (string)($_POST['region'] ?? '') : (string)($_POST['url'] ?? '');
            $aws = null;
            if ($anbieter === 'bedrock') {
                if (!empty($_POST['aws_entfernen'])) {
                    $aws = [];
                } elseif (trim((string)($_POST['aws_kennung'] ?? '')) !== '' || trim((string)($_POST['aws_geheim'] ?? '')) !== '') {
                    $aws = ['kennung' => (string)($_POST['aws_kennung'] ?? ''), 'geheim' => (string)($_POST['aws_geheim'] ?? '')];
                }
            }
            KiModelle::zugangSpeichern(db(), $ich['org_id'], $anbieter, (string)($_POST['schluessel'] ?? ''), $modelle, $ziel, null, $aws, !empty($_POST['bestaetigt']) ? $ich['benutzer_id'] : null);
            KiPruefung::pruefen(db(), $ich['org_id'], null, $anbieter);
            $jetztBereit = KiModelle::bereit($ich['org_id']);
            if (($_SESSION['kbs_ki_einschalten'] ?? null) === $ich['org_id'] && $jetztBereit) {
                Agent::modusSetzen(db(), $ich['org_id'], 'ki');
                unset($_SESSION['kbs_ki_einschalten']);
                flash(KiAnbieter::name($anbieter) . ' gespeichert. Der KI-Assistent arbeitet jetzt mit dem KI-Modell.');
            } elseif (KiModelle::zugaenge($ich['org_id'])[$anbieter]['abgelehnt'] ?? false) {
                flash('Gespeichert, aber ' . KiAnbieter::name($anbieter) . ' lehnt den API-Schlüssel ab. Seine Modelle stehen im KI-Assistenten erst zur Auswahl, wenn der Schlüssel gilt.', 'fehler');
            } else {
                $org = (new Organisationen(db()))->nachId($ich['org_id']) ?? [];
                flash(array_filter($modelle, fn($m) => trim($m) !== '') === []
                    ? 'Gespeichert. Jetzt „Verfügbare Modelle laden“ und mindestens ein Modell ankreuzen.'
                    : KiAnbieter::name($anbieter) . ' gespeichert.' . (Agent::lokal($org) ? ' Zum Einschalten oben „Mit KI-Modell“ wählen.' : ''));
            }
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        if ($anbieter !== '' && KiAnbieter::gibt($anbieter)) {
            header('Location: ' . url('einstellungen/webagent.php') . '#anbieter-' . rawurlencode($anbieter), true, 303);
            exit;
        }
    }
    umleiten('einstellungen/webagent.php');
}

$titel = 'KI-Assistent';
$unter = 'webagent';
require __DIR__ . '/../includes/kopf.php';
$org = $ich['org'];
KiPruefung::pruefen(db(), $ich['org_id']);
$zugaenge = KiModelle::zugaenge($ich['org_id']);
$gruppen = KiModelle::liste($ich['org_id']);
$bereit = KiModelle::bereit($ich['org_id']);
$standard = KiModelle::standard($org);
$altClaude = ($org['agent_anbieter'] ?? null) === null && $org['agent_schluessel'] !== null;
$lokal = Agent::lokal($org);
$vorgemerkt = $lokal && !$bereit && ($_SESSION['kbs_ki_einschalten'] ?? null) === $ich['org_id'];
$geladen = (array)($_SESSION['kbs_ki_modelle'] ?? []);
$eingerichtet = array_filter($gruppen, fn($g) => $g['verfuegbar']);
// Reine Chat-Anbieter (Bildmodelle) können nicht Standardmodell sein
$standardGruppen = array_filter(array_map(fn($g) => ['modelle' => array_values(array_filter($g['modelle'], fn($m) => !KiAnbieter::nurChat($g['anbieter'], KiModelle::modellName($m['id']))))] + $g, $eingerichtet), fn($g) => $g['modelle'] !== []);
$eigeneOrg = AgentBausteine::eigeneOrg($org);
?>
<section class="karte mb-6 max-w-3xl">
  <div class="karte-kopf"><h2 class="karte-titel">Arbeitsweise</h2><span class="badge <?= $lokal ? 'badge-akzent' : 'badge-plus' ?>"><?= $lokal ? 'Lokal' : 'Mit KI-Modell' ?></span><?= $vorgemerkt ? '<span class="badge badge-warn ml-2">KI-Modell vorgemerkt</span>' : '' ?></div>
  <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
    <div class="grid gap-3 sm:grid-cols-2">
      <label class="thema-karte block cursor-pointer rounded-xl border border-linie bg-flaeche p-4">
        <input type="radio" name="modus" value="lokal" class="sr-only" <?= $lokal && !$vorgemerkt ? 'checked' : '' ?>>
        <span class="block font-medium text-tinte">Lokal – ohne KI-Modell <span class="font-normal text-leise">(Standard)</span></span>
        <span class="mt-1 block text-xs leading-snug text-leise">Stichwortsuche in den Daten eurer Organisation und in der Hilfe zur Suite, dazu Übersichten zu Rechnungen, Vertrieb, FIBU und Projekten. Kein Anbieter, keine Kosten, nichts verlässt den Server.</span>
      </label>
      <label class="thema-karte block cursor-pointer rounded-xl border border-linie bg-flaeche p-4">
        <input type="radio" name="modus" value="ki" class="sr-only" <?= !$lokal || $vorgemerkt ? 'checked' : '' ?>>
        <span class="block font-medium text-tinte">Mit KI-Modell</span>
        <span class="mt-1 block text-xs leading-snug text-leise">Versteht Fragen in eigenen Worten, fasst zusammen und legt nach Freigabe Aufgaben, Notizen und To-dos an. <?= $bereit ? 'Nutzt die unten eingerichteten Anbieter; das Modell wählt jeder im Chat.' : 'Auswählen und speichern, dann unten Anbieter, Schlüssel und Modelle einrichten – danach ist es eingeschaltet.' ?></span>
      </label>
    </div>
    <div class="flex justify-end"><button class="btn btn-primaer">Arbeitsweise speichern</button></div>
  </form>
</section>
<section class="karte mb-6 max-w-3xl scroll-mt-24" id="bausteine">
  <div class="karte-kopf"><h2 class="karte-titel">Websuche und Postfächer</h2></div>
  <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
    <p class="max-w-[65ch] text-sm text-leise">Beides ist aus, bis ein Administrator es einschaltet, und wirkt nur mit der Arbeitsweise „Mit KI-Modell“.</p>
    <?php foreach (AgentBausteine::SCHALTER as $kennung => [$sName, $sText]): ?>
      <label class="flex cursor-pointer items-start gap-3">
        <input type="checkbox" role="switch" class="mt-0.5" name="an[]" value="<?= e($kennung) ?>" aria-describedby="schalter-<?= e($kennung) ?>"<?= AgentBausteine::eingeschaltet($org, $kennung) ? ' checked' : '' ?>>
        <span><span class="block text-sm font-medium text-tinte"><?= e($sName) ?></span><span class="block max-w-[60ch] text-sm text-leise" id="schalter-<?= e($kennung) ?>"><?= e($sText) ?></span></span>
      </label>
    <?php endforeach; ?>
    <div class="flex justify-end"><button name="schalter" value="1" class="btn btn-primaer">Speichern</button></div>
  </form>
</section>

<?php if ($standardGruppen !== []): ?>
<section class="karte mb-6 max-w-3xl">
  <div class="karte-kopf"><h2 class="karte-titel">Standardmodell</h2></div>
  <form method="post" class="karte-inhalt space-y-3"><?= csrfFeld() ?>
    <div>
      <label class="label" for="standard">Modell, mit dem der KI-Assistent startet</label>
      <select class="select" id="standard" name="standard">
        <?php foreach ($standardGruppen as $g): ?>
          <optgroup label="<?= e($g['anbieterName']) ?>"><?php foreach ($g['modelle'] as $m): ?><option value="<?= e($m['id']) ?>"<?= $m['id'] === $standard ? ' selected' : '' ?>><?= e($m['name']) ?></option><?php endforeach; ?></optgroup>
        <?php endforeach; ?>
      </select>
      <p class="hilfe">Jeder Benutzer kann im KI-Assistenten unter „Modell“ ein anderes der freigegebenen Modelle wählen; die Wahl wird gemerkt. Der Marketing-Agent nutzt immer das Standardmodell.</p>
    </div>
    <div class="flex justify-end"><button class="btn btn-primaer">Standardmodell speichern</button></div>
  </form>
</section>
<?php endif; ?>

<section class="karte max-w-3xl scroll-mt-24" id="ki-anbieter">
  <div class="karte-kopf"><h2 class="karte-titel">KI-Anbieter <span class="font-normal text-leise">(nur für „Mit KI-Modell“)</span></h2><?= $bereit ? '<span class="badge badge-plus">' . count($eingerichtet) . ' eingerichtet</span>' : '<span class="badge badge-warn">fehlt</span>' ?></div>
  <div class="karte-inhalt space-y-4">
    <p class="text-sm text-leise">Ihr könnt mehrere Anbieter gleichzeitig einrichten; im KI-Assistenten stehen nur die angekreuzten Modelle der Anbieter zur Auswahl, deren API-Schlüssel gilt. <strong class="font-medium text-text">In der EU</strong> laufen die Modelle über Amazon Bedrock und Mistral über den EU-Endpunkt. <strong class="font-medium text-text">In den USA</strong> laufen Claude direkt bei Anthropic und GPT direkt bei OpenAI; beides nutzt ihr auf eigene Verantwortung beim Datenschutz und bestätigt das beim Einrichten. Auch die Bildmodelle von Stability AI auf Amazon Bedrock laufen in den USA. Wo ein eigener Server steht, bestimmt ihr. Die Anfragen laufen mit den Schlüsseln deiner Organisation, die Kosten über euer Konto beim jeweiligen Anbieter. Schlüssel werden verschlüsselt gespeichert und nie wieder vollständig angezeigt.</p>
    <?php if ($altClaude): ?>
      <div class="hinweis hinweis-fehler" role="alert">Der bisher hinterlegte direkte Claude-Zugang wird nicht übernommen. Bitte den Schlüssel unten unter „Claude direkt bei Anthropic“ neu eintragen.</div>
    <?php endif; ?>

    <?php foreach (KiAnbieter::fuerOrg($org) as $kennung => [$name, $url, $hinweis]):
        $z = $zugaenge[$kennung] ?? null;
        $mitSchluessel = $z !== null && $z['schluessel'] !== null;
        $abgelehnt = $mitSchluessel && $z['abgelehnt'];
        $gespeichert = $z['modelle'] ?? [];
        $angekreuzt = $z !== null ? $gespeichert : KiModelle::vorgaben($kennung, $org);
        $katalog = in_array($kennung, ['bedrock', 'anthropic', 'openai'], true); // feste Modellliste
        $kandidaten = array_values(array_unique([...KiModelle::katalog($kennung, $org), ...$gespeichert, ...($katalog ? [] : (array)($geladen[$kennung] ?? []))]));
        $offen = $z !== null || isset($geladen[$kennung]);
        ?>
      <details id="anbieter-<?= e($kennung) ?>" class="group scroll-mt-24 rounded-xl border border-linie bg-flaeche" <?= $offen ? 'open' : '' ?>>
        <summary class="flex cursor-pointer list-none items-center justify-between gap-3 p-4">
          <span>
            <span class="block font-medium text-tinte"><?= e($name) ?></span>
            <span class="mt-0.5 block text-xs text-leise"><?= $mitSchluessel ? e(count($gespeichert) . ' ' . (count($gespeichert) === 1 ? 'Modell' : 'Modelle') . ' freigegeben') : 'nicht eingerichtet' ?></span>
          </span>
          <span class="flex items-center gap-2">
            <?= $abgelehnt ? '<span class="badge badge-warn">Schlüssel abgelehnt</span>' : ($mitSchluessel && $gespeichert !== [] ? '<span class="badge badge-plus">eingerichtet</span>' : ($mitSchluessel ? '<span class="badge badge-warn">Modell fehlt</span>' : '')) ?>
            <svg class="size-4 text-leise transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
          </span>
        </summary>
        <form method="post" class="space-y-4 border-t border-linie p-4"><?= csrfFeld() ?>
          <input type="hidden" name="anbieter" value="<?= e($kennung) ?>">
          <p class="text-xs leading-snug text-leise"><?= e($hinweis) ?></p>
          <?php if ($kennung === 'bedrock'): ?>
            <div>
              <label class="label" for="region-<?= e($kennung) ?>">AWS-Region</label>
              <select class="select" id="region-<?= e($kennung) ?>" name="region"><?= optionen(KiAnbieter::BEDROCK_REGIONEN, (string)($z['url'] ?? 'eu-west-1')) ?></select>
              <p class="hilfe">Nur EU-Regionen. Welche Modelle in welcher Region laufen, steht hinter dem Modellnamen.</p>
            </div>
          <?php elseif ($kennung === 'eigen'): ?>
            <div>
              <label class="label" for="url-<?= e($kennung) ?>">Adresse des eigenen Servers</label>
              <input class="input" id="url-<?= e($kennung) ?>" name="url" type="url" spellcheck="false" placeholder="https://ki.beispiel.de/v1" value="<?= e((string)($z['url'] ?? '')) ?>">
            </div>
          <?php endif; ?>
          <div>
            <label class="label" for="schluessel-<?= e($kennung) ?>">API-Schlüssel</label>
            <input class="input" id="schluessel-<?= e($kennung) ?>" name="schluessel" type="password" autocomplete="off" spellcheck="false"
              placeholder="<?= $mitSchluessel ? 'gespeichert: …' . e(substr((string)$z['schluessel'], -4)) . ' (leer lassen, um ihn zu behalten)' : 'Schlüssel für ' . e($name) ?>">
          </div>
          <?php if ($kennung === 'bedrock'): ?>
            <div class="space-y-3 rounded-lg border border-linie p-3">
              <p class="text-sm font-medium text-text">AWS-Zugang für Claude und Bilder <span class="font-normal text-leise">(optional)</span></p>
              <p class="hilfe">Der API-Schlüssel oben gilt für die offenen Modelle. Sperrt eure AWS-Organisation Claude für API-Schlüssel, genügt hier stattdessen die Zugangskennung eines IAM-Benutzers mit dem Recht „bedrock:InvokeModel“; Claude und die Bilder melden sich dann damit an.</p>
              <div>
                <label class="label" for="aws-kennung">Zugangskennung</label>
                <input class="input" id="aws-kennung" name="aws_kennung" autocomplete="off" spellcheck="false"
                  placeholder="<?= !empty($z['aws']) ? 'gespeichert: …' . e(substr($z['aws']['kennung'], -4)) . ' (leer lassen, um sie zu behalten)' : 'AKIA…' ?>">
              </div>
              <div>
                <label class="label" for="aws-geheim">Geheimschlüssel</label>
                <input class="input" id="aws-geheim" name="aws_geheim" type="password" autocomplete="off" spellcheck="false"
                  placeholder="<?= !empty($z['aws']) ? 'gespeichert (leer lassen, um ihn zu behalten)' : 'Geheimer Zugangsschlüssel' ?>">
              </div>
              <?php if (!empty($z['aws'])): ?>
                <label class="flex items-center gap-2 text-sm text-text"><input type="checkbox" name="aws_entfernen" value="1" class="size-4 accent-[var(--kbs-akzent)]"> AWS-Zugang entfernen</label>
              <?php endif; ?>
            </div>
          <?php endif; ?>
          <fieldset>
            <legend class="label">Modelle für die Auswahl im KI-Assistenten</legend>
            <?php if ($kandidaten !== []): ?>
              <div class="max-h-64 space-y-1.5 overflow-y-auto rounded-lg border border-linie p-3">
                <?php foreach ($kandidaten as $m): ?>
                  <label class="flex items-center gap-2 text-sm text-text">
                    <input type="checkbox" name="modelle[]" value="<?= e($m) ?>" class="size-4 accent-[var(--kbs-akzent)]" <?= in_array($m, $angekreuzt, true) ? 'checked' : '' ?>>
                    <span><?= e(KiModelle::name($kennung, $m)) ?><?= KiModelle::name($kennung, $m) !== $m ? ' <span class="text-xs text-leise">' . e($m) . '</span>' : '' ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <?php if (!$katalog): ?>
              <label class="sr-only" for="weitere-<?= e($kennung) ?>">Weitere Modelle</label>
              <input class="input mt-2" id="weitere-<?= e($kennung) ?>" name="weitere" spellcheck="false" placeholder="Weitere Modellnamen, durch Komma getrennt">
            <?php endif; ?>
            <p class="hilfe"><?= $kennung === 'bedrock' ? 'Die offenen Modelle (gpt-oss, Qwen3, Nemotron, DeepSeek) sind nicht in jeder Region verfügbar. Die Bildmodelle von Stability AI (Region Oregon, USA) erzeugen Bilder; jedes kostet einige Cent auf eurer AWS-Rechnung. Für den Chat bitte Claude-Modelle wählen, die Werkzeugaufrufe (Function Calling) beherrschen.' : 'Bitte Chat-Modelle wählen, die Werkzeugaufrufe (Function Calling) beherrschen.' ?><?= !$katalog ? ($mitSchluessel ? ' Mit „Verfügbare Modelle laden“ holst du die aktuelle Liste beim Anbieter.' : ' Nach dem ersten Speichern lässt sich die Liste der Modelle beim Anbieter laden.') : '' ?></p>
          </fieldset>
          <?php if (KiAnbieter::eigeneVerantwortung($kennung)): $bestaetigt = KiModelle::bestaetigung(db(), $ich['org_id'], $z); ?>
            <?php if ($bestaetigt !== ''): ?>
              <p class="text-sm text-text"><?= e(KiAnbieter::BESTAETIGUNG) ?> <span class="text-leise">(<?= e($bestaetigt) ?>)</span></p>
            <?php else: ?>
              <label class="flex cursor-pointer items-start gap-3 text-sm text-text"><input type="checkbox" name="bestaetigt" value="1" required class="mt-0.5 size-4 shrink-0 accent-[var(--kbs-akzent)]"> <span><?= e(KiAnbieter::BESTAETIGUNG) ?></span></label>
            <?php endif; ?>
          <?php endif; ?>
          <div class="flex flex-wrap justify-between gap-2">
            <div class="flex flex-wrap gap-2">
              <?php if ($mitSchluessel): ?>
                <button name="entfernen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Zugang zu <?= e($name) ?> entfernen? Seine Modelle stehen im KI-Assistenten dann nicht mehr zur Auswahl.">Zugang entfernen</button>
                <?php if (!$katalog): ?><button name="laden" value="1" class="btn btn-rand" formnovalidate>Verfügbare Modelle laden</button><?php endif; ?>
              <?php endif; ?>
            </div>
            <button class="btn btn-primaer">Speichern</button>
          </div>
        </form>
      </details>
    <?php endforeach; ?>
  </div>
</section>
<?php $besitzer = AgentBausteine::besitzer($org);
$mitMail = AgentBausteine::eingeschaltet($org, 'mail');
$mitSuche = AgentBausteine::eingeschaltet($org, 'websuche');
$meine = $besitzer === $ich['benutzer_id'];
$persoenlich = $meine ? AgentBausteine::zugaenge($org) : []; ?>
<?php if ($besitzer !== null && !$meine): ?>
<section class="karte mt-6 max-w-3xl scroll-mt-24" id="postfaecher">
  <div class="karte-kopf"><h2 class="karte-titel">Persönliche Zugänge</h2></div>
  <form method="post" class="karte-inhalt space-y-3"><?= csrfFeld() ?>
    <p class="text-sm text-text">Die persönlichen Zugänge (<?= e(implode(', ', array_map(fn($b) => AgentBausteine::LISTE[$b][0], AgentBausteine::PERSOENLICH))) ?>) gehören <strong class="font-medium"><?= e((string)((new Benutzer(db(), $ich['org_id']))->nachId($besitzer)['name'] ?? 'einem anderen Benutzer')) ?></strong>. Nur diese Person kann sie nutzen und sehen.</p>
    <div class="flex justify-end"><button name="persoenlich" value="uebernehmen" class="btn btn-gefahr" data-bestaetigen="Zugänge übernehmen? Alle gespeicherten persönlichen Zugänge werden dabei gelöscht.">Übernehmen (Angaben werden gelöscht)</button></div>
  </form>
</section>
<?php else: ?>
<?php $firma = MarketingMail::postfach($org);
    $hatImap = isset($persoenlich['imap_host']); ?>
<section class="karte mt-6 max-w-3xl scroll-mt-24" id="postfaecher">
  <div class="karte-kopf"><h2 class="karte-titel">Postfach der Organisation <span class="font-normal text-leise">(im KI-Assistenten)</span></h2><?= $hatImap ? '<span class="badge badge-plus">eingerichtet</span>' : '' ?></div>
    <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
      <p class="text-sm text-leise">Nur du kannst dieses Postfach im KI-Assistenten nutzen. Er sucht und liest ohne Nachfrage; senden und in den Papierkorb legen nur nach deiner Freigabe. Anhängen kann er hochgeladene Dateien, Einträge aus dem Archiv, Anhänge vorhandener Mails und Dateien aus Google Drive; den Inhalt von Anhängen bekommt das KI-Modell nicht. Mails nutzt er nur mit der Arbeitsweise „Mit KI-Modell“; gelesene Inhalte gehen dann an das gewählte KI-Modell.</p>
      <div>
        <label class="label" for="imap_host">IMAP-Server zum Postfach der Organisation</label>
        <input class="input" id="imap_host" name="imap_host" spellcheck="false" placeholder="mail.ihre-domain.de (leer = nicht lesen)" value="<?= e((string)($persoenlich['imap_host'] ?? '')) ?>"<?= $firma === null ? ' disabled' : '' ?>>
        <p class="hilfe"><?php if ($firma === null): ?>Zuerst unter <a class="text-akzent-lesbar underline" href="<?= e(url('einstellungen/postfach.php')) ?>">Einstellungen → Postfach</a> das Postfach eintragen.<?php else: ?>Anmeldung und Versand wie unter <a class="text-akzent-lesbar underline" href="<?= e(url('einstellungen/postfach.php')) ?>">Einstellungen → Postfach</a> (<?= e((string)$firma['absender']) ?>), Lesen über IMAP mit SSL/TLS, Port <?= AgentBausteine::IMAP_PORT ?>.<?php endif; ?></p>
      </div>
      <div class="flex flex-wrap justify-between gap-2">
        <?php if ($hatImap): ?><button name="persoenlich" value="entfernen" class="btn btn-gefahr" formnovalidate data-bestaetigen="Den IMAP-Server für den KI-Assistenten löschen?">Angaben löschen</button><?php else: ?><span></span><?php endif; ?>
        <div class="flex flex-wrap gap-2">
          <button name="persoenlich" value="testen" class="btn btn-rand">Speichern und Verbindung testen</button>
          <button name="persoenlich" value="speichern" class="btn btn-primaer">Speichern</button>
        </div>
      </div>
    </form>
</section>
<?php $hatStimme = isset($persoenlich['elevenlabs']); ?>
<section class="karte mt-6 max-w-3xl scroll-mt-24" id="elevenlabs">
  <div class="karte-kopf"><h2 class="karte-titel">ElevenLabs-Stimmen <span class="font-normal text-leise">(persönlich)</span></h2><?= $hatStimme ? '<span class="badge badge-plus">eingerichtet</span>' : '' ?></div>
  <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
    <p class="text-sm text-leise">Nur du hörst im KI-Assistenten zusätzlich die Stimmen deines ElevenLabs-Kontos; die Open-Source-Stimme „Thorsten“ bleibt der Standard. Wählst du eine ElevenLabs-Stimme, geht der vorgelesene Text an ElevenLabs und verbraucht dort Guthaben. Nur mit der Arbeitsweise „Mit KI-Modell“.</p>
    <div>
      <label class="label" for="elevenlabs_schluessel">API-Schlüssel</label>
      <input class="input" id="elevenlabs_schluessel" name="elevenlabs_schluessel" type="password" autocomplete="new-password" spellcheck="false" placeholder="<?= $hatStimme ? 'gespeichert (leer lassen, um ihn zu behalten)' : 'API-Schlüssel aus dem ElevenLabs-Konto' ?>">
      <p class="hilfe">Der Schlüssel braucht nur die Rechte „Text to Speech“ und „Voices: Read“.</p>
    </div>
    <div class="flex flex-wrap justify-between gap-2">
      <?php if ($hatStimme): ?><button name="stimme" value="entfernen" class="btn btn-gefahr" formnovalidate data-bestaetigen="Deinen ElevenLabs-Schlüssel löschen?">Schlüssel löschen</button><?php else: ?><span></span><?php endif; ?>
      <div class="flex flex-wrap gap-2">
        <button name="stimme" value="testen" class="btn btn-rand">Speichern und Verbindung testen</button>
        <button name="stimme" value="speichern" class="btn btn-primaer">Speichern</button>
      </div>
    </div>
  </form>
</section>
<?php endif; ?>
<p class="mt-6 max-w-3xl text-sm text-leise">Gmail und die Google-Apps verbindest du unter <a class="text-akzent-lesbar underline" href="<?= e(url('kommunikation/konnektoren.php')) ?>">Kommunikation → Konnektoren</a>.</p>
<section class="karte mt-6 max-w-3xl">
  <div class="karte-kopf"><h2 class="karte-titel">Was der KI-Assistent darf</h2></div>
  <ul class="karte-inhalt list-disc space-y-1.5 pl-9 text-sm">
    <li>Lokal (Standard): Stichwortsuche und Übersichten ohne KI-Modell – liest nur, ändert nichts.</li>
    <li>Lesen: Kontakte, CRM, Rechnungen, Projekte und Kennzahlen der FIBU – nur die Daten eurer Organisation.</li>
    <li>Mit KI-Modell zusätzlich, nur nach Freigabe im Browser: Aufgaben in Projekten anlegen, Notizen an Kontakte hängen, Aufgaben auf die eigene To-Do-Liste setzen.</li>
    <li>Postfächer (Gmail und Postfach der Organisation nur für den Besitzer der Zugänge<?= $mitMail ? ', das eigene Firmenpostfach für jeden Benutzer' : '' ?>): Mails suchen und lesen, Anhänge zum Herunterladen anzeigen; senden (auch mit Anhängen) und in den Papierkorb legen nur nach Freigabe.</li>
    <li>Google (nur für den Besitzer der Zugänge): Kalender, Meet, Drive und weitere Apps lesen – nur die unter Kommunikation → Konnektoren freigegebenen; ändern nur nach Freigabe.</li>
    <li>ElevenLabs (nur für den Besitzer der Zugänge): Antworten mit ElevenLabs-Stimmen vorlesen; der Text geht dafür an ElevenLabs.</li>
    <?php if ($mitSuche): ?><li>Websuche (für alle Benutzer, mit KI-Modell): im Internet suchen und öffentliche Webseiten lesen; Adressen, die weder aus der Suche noch aus der Frage stammen, nur nach Freigabe.</li><?php endif; ?>
    <li>Keine Buchungen, keine Rechnungen, keine Änderungen an Stammdaten<?= $mitSuche ? '' : ', keine Websuche' ?>.</li>
    <li>KI-Modelle nur von den oben eingerichteten Anbietern: Amazon Bedrock und Mistral (EU), ein eigener Server sowie auf eigene Verantwortung beim Datenschutz Claude direkt bei Anthropic und GPT direkt bei OpenAI (USA). An die Bildmodelle von Stability AI (USA) geht nur die Bildbeschreibung, ohne eure Daten. Jeder Benutzer wählt sein Modell im Chat und hat seinen eigenen Gesprächsverlauf.</li>
  </ul>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
