<?php
// Schritt „KI-Zugang“: Bedrock, Mistral, Claude oder GPT (Einrichtung::KI_ANBIETER); der eigene Server und mehrere Anbieter
// zugleich über die KI-Einstellungen. Der Anbieter steht in der Adresse, damit er nach einer Fehlermeldung erhalten bleibt.
$ergebnis = null;
if (!istPost() && isset($_SESSION['kbs_einrichtung_ki'])) {
    $gemerkt = $_SESSION['kbs_einrichtung_ki'];
    unset($_SESSION['kbs_einrichtung_ki']);
    if (count($gemerkt) === 3 && $gemerkt[0] === $ich['org_id']) {
        $ergebnis = $gemerkt;
    }
}
$zugaenge = KiModelle::zugaenge($ich['org_id'], db());
$anbieter = istPost() ? ($_POST['anbieter'] ?? '') : ($_GET['anbieter'] ?? $ergebnis[1] ?? '');
if (!is_string($anbieter) || !isset(Einrichtung::KI_ANBIETER[$anbieter])) {
    // Ohne Wahl der schon eingerichtete Anbieter, sonst Bedrock
    $anbieter = array_key_first(array_intersect_key(Einrichtung::KI_ANBIETER, $zugaenge)) ?? 'bedrock';
}
$zugang = $zugaenge[$anbieter] ?? null;
$region = istPost() ? (string)($_POST['region'] ?? '') : (string)($zugang['url'] ?? '');
$region = isset(KiAnbieter::BEDROCK_REGIONEN[$region]) ? $region : 'eu-central-1';
// Jedes angekreuzte Modell wird beim Test bezahlt: bei den direkten Anbietern nur eines vorschlagen
$gewaehlt = istPost() ? array_filter((array)($_POST['modelle'] ?? []), 'is_string')
    : ($zugang['modelle'] ?? ($anbieter === 'bedrock' ? Einrichtung::vorauswahl($region) : [KiAnbieter::LISTE[$anbieter][3]]));
$anleitung = [
    'bedrock' => ['Ein AWS-Konto anlegen (aws.amazon.com). Für die Claude-Modelle braucht es voraussichtlich den kostenpflichtigen Tarif, der kostenlose reicht dafür nicht.',
        'In der AWS-Konsole „Amazon Bedrock“ öffnen und oben rechts die Region wählen, z. B. Frankfurt.',
        'Unter „API-Schlüssel“ einen Schlüssel erzeugen und kopieren.', 'Im Modellkatalog die gewünschten Modelle freischalten, falls AWS das verlangt.'],
    'mistral' => ['Ein Konto bei Mistral anlegen (console.mistral.ai) und eine Zahlungsart hinterlegen.',
        'In den Einstellungen des Kontos prüfen, dass eure Eingaben nicht zum Training verwendet werden.', 'Unter „API Keys“ einen Schlüssel erzeugen und kopieren.'],
    'anthropic' => ['Ein Konto bei Anthropic anlegen (platform.claude.com) und Guthaben aufladen. Ein Claude-Abo reicht nicht, die API wird getrennt abgerechnet.',
        'Unter „API Keys“ einen Schlüssel erzeugen und kopieren.'],
    'openai' => ['Ein Konto bei OpenAI anlegen (platform.openai.com) und Guthaben aufladen. Ein ChatGPT-Abo reicht nicht, die API wird getrennt abgerechnet.',
        'Unter „API keys“ einen Schlüssel erzeugen und kopieren.'],
][$anbieter];
$ort = ['bedrock' => 'Verarbeitung in der EU', 'mistral' => 'EU-Endpunkt', 'anthropic' => 'Verarbeitung in den USA', 'openai' => 'Verarbeitung in den USA'];

return [
    'speichern' => static function (array $post) use ($e, $ich, $anbieter): array {
        if (($post['anbieter'] ?? '') !== $anbieter) {
            throw new EingabeFehler('Bitte einen KI-Anbieter aus der Liste wählen.');
        }
        $modelle = array_values(array_filter((array)($post['modelle'] ?? []), 'is_string'));
        // Die Modellaufrufe dauern: Sitzung freigeben, damit andere Tabs nicht warten
        set_time_limit(180);
        session_write_close();
        try {
            $ergebnis = $e->kiEinrichten((string)($post['region'] ?? ''), trim((string)($post['schluessel'] ?? '')), $modelle,
                anbieter: $anbieter, bestaetigtVon: !empty($post['bestaetigt']) ? $ich['benutzer_id'] : null);
        } finally {
            session_start();
        }
        $_SESSION['kbs_einrichtung_ki'] = [$ich['org_id'], $anbieter, $ergebnis];
        $antworten = count(array_filter($ergebnis, 'is_null'));
        if ($antworten === 0) {
            flash('Der Zugang ist gespeichert, aber noch antwortet kein Modell.', 'fehler');
            return ['', true];
        }
        $standard = KiModelle::standard((new Organisationen(db()))->nachId($ich['org_id']), db());
        [$standardAnbieter, $modell] = explode(':', $standard, 2) + [1 => ''];
        return ['Der KI-Zugang ist gespeichert. Der KI-Assistent arbeitet jetzt mit ' . KiModelle::name($standardAnbieter, $modell) . '.', true];
    },
    'zeigen' => static function () use ($anbieter, $anleitung, $ort, $zugang, $zugaenge, $region, $gewaehlt, $ich, $e, $ergebnis): void {
        $tests = $ergebnis !== null && $ergebnis[1] === $anbieter ? $ergebnis[2] : [];
        $modelle = $anbieter === 'bedrock' ? [...array_keys(KiAnbieter::BEDROCK_MODELLE), ...array_keys(KiAnbieter::BEDROCK_OFFEN), ...array_keys(KiAnbieter::BEDROCK_NOVA)]
            : array_values(array_unique([...KiModelle::vorgaben($anbieter), ...($zugang['modelle'] ?? [])]));
        $bestaetigt = KiModelle::bestaetigung(db(), $ich['org_id'], $zugang);
        ?>
        <nav class="mb-5" aria-label="KI-Anbieter">
          <ul class="grid gap-2 sm:grid-cols-2">
            <?php foreach (Einrichtung::KI_ANBIETER as $kennung => $name): ?>
              <li><a href="<?= e(url('einrichtung.php', ['schritt' => 'ki', 'anbieter' => $kennung])) ?>"<?= $kennung === $anbieter ? ' aria-current="true"' : '' ?> class="flex min-h-11 items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm no-underline <?= $kennung === $anbieter ? 'border-akzent bg-akzent-hauch text-tinte' : 'border-linie bg-flaeche text-text hover:bg-papier' ?>">
                <span><span class="block font-semibold"><?= e($name) ?></span><span class="block text-leise"><?= e($ort[$kennung]) ?></span></span>
                <?= isset($zugaenge[$kennung]) ? '<span class="badge badge-plus bg-flaeche">gespeichert</span>' : '' ?>
              </a></li>
            <?php endforeach; ?>
          </ul>
        </nav>
        <?php if ($tests !== []): ?>
          <ul class="mb-5 grid gap-2" aria-label="Ergebnis des Tests">
            <?php foreach ($tests as $m => $meldung): ?>
              <li class="rounded-md border border-linie p-3 text-sm"><span class="badge <?= $meldung === null ? 'badge-plus' : 'badge-warn' ?>"><?= $meldung === null ? 'antwortet' : ($meldung === Einrichtung::NICHT_GETESTET ? 'nicht getestet' : 'antwortet nicht') ?></span>
                <strong class="text-tinte"><?= e(KiModelle::name($anbieter, (string)$m)) ?></strong><?php if ($meldung !== null): ?><p class="mt-1 break-words text-leise"><?= e($meldung) ?></p><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <details class="mb-5 rounded-md border border-linie p-3"<?= $zugang === null ? ' open' : '' ?>>
          <summary class="cursor-pointer text-sm font-semibold text-tinte">So bekommt ihr den Schlüssel</summary>
          <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm">
            <?php foreach ($anleitung as $zeile): ?><li><?= e($zeile) ?></li><?php endforeach; ?>
          </ol>
        </details>
        <form method="post" action="<?= e(url('einrichtung.php', ['schritt' => 'ki', 'anbieter' => $anbieter])) ?>" class="grid gap-4 sm:grid-cols-6">
          <?= csrfFeld() ?>
          <input type="hidden" name="anbieter" value="<?= e($anbieter) ?>">
          <?php if ($anbieter === 'bedrock'): ?>
            <div class="sm:col-span-2"><label class="label" for="f-region">Region</label><select class="select" id="f-region" name="region"><?= optionen(KiAnbieter::BEDROCK_REGIONEN, $region) ?></select></div>
          <?php endif; ?>
          <div class="<?= $anbieter === 'bedrock' ? 'sm:col-span-4' : 'sm:col-span-6' ?>"><label class="label" for="f-schluessel">API-Schlüssel für <?= e(Einrichtung::KI_ANBIETER[$anbieter]) ?><?= $zugang === null ? ' *' : '' ?></label><input class="input" type="password" id="f-schluessel" name="schluessel" autocomplete="new-password" <?= $zugang === null ? 'required' : 'placeholder="leer lassen = unverändert"' ?>></div>
          <fieldset class="sm:col-span-6">
            <legend class="label">Modelle</legend>
            <div class="grid gap-x-4 sm:grid-cols-2">
              <?php foreach ($modelle as $m): ?>
                <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="modelle[]" value="<?= e($m) ?>" class="size-4 shrink-0" <?= in_array($m, $gewaehlt, true) ? 'checked' : '' ?>> <?= e(KiModelle::name($anbieter, $m)) ?></label>
              <?php endforeach; ?>
            </div>
            <?php foreach (array_intersect($gewaehlt, array_keys(KiAnbieter::STABILITY_MODELLE)) as $m): ?><input type="hidden" name="modelle[]" value="<?= e($m) ?>"><?php endforeach; ?>
          </fieldset>
          <?php if (KiAnbieter::eigeneVerantwortung($anbieter)): ?>
            <?php if ($bestaetigt !== ''): ?>
              <p class="text-sm text-text sm:col-span-6"><?= e(KiAnbieter::BESTAETIGUNG) ?> <span class="text-leise">(<?= e($bestaetigt) ?>)</span></p>
            <?php else: ?>
              <label class="flex cursor-pointer items-start gap-3 text-sm text-text sm:col-span-6"><input type="checkbox" name="bestaetigt" value="1" required class="mt-0.5 size-4 shrink-0"<?= istPost() && !empty($_POST['bestaetigt']) ? ' checked' : '' ?>> <span><?= e(KiAnbieter::BESTAETIGUNG) ?></span></label>
            <?php endif; ?>
          <?php endif; ?>
          <p class="text-sm text-leise sm:col-span-6">Jedes angekreuzte Modell wird einmal kurz aufgerufen; das läuft über euer Konto beim Anbieter. Antwortet ein Modell, arbeitet der KI-Assistent danach mit KI-Modell. Ein Standardmodell, das ihr schon nutzt, bleibt, solange es funktioniert.</p>
          <div class="flex flex-wrap items-center justify-between gap-2 sm:col-span-6">
            <a class="text-sm" href="<?= e(url('einstellungen/webagent.php')) ?>#ki-anbieter">Alle KI-Einstellungen, auch eigener Server</a>
            <button class="btn btn-primaer">Speichern und testen</button>
          </div>
        </form>
        <?php if (KiModelle::bereit($ich['org_id'], db())): ?><p class="mt-4 flex justify-end"><a class="btn btn-rand" href="<?= e(url('einrichtung.php?schritt=' . ($e->offen('ki') ?? 'weiter'))) ?>">Weiter</a></p><?php endif; ?>
        <?php
    },
];
