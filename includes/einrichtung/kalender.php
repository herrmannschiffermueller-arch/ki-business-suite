<?php
// Schritt „Kalender“: Kalender-Adresse (iCal), Google oder Outlook für „Meine Woche“, gespeichert über Kalender::speichern().
$kalender = new Kalender(db(), $org, $ich['benutzer_id'], true);

return [
    'speichern' => static function (array $post) use ($kalender, $ich, $e): array {
        $post = array_filter($post, 'is_string');
        switch ($post['teil'] ?? '') {
            case 'google':
                AgentBausteine::googleSpeichern(db(), $ich['org_id'], $ich['benutzer_id'], $post);
                return ['Gespeichert. Jetzt „Mit Google verbinden“ wählen.', true];
            case 'suite':
                $e->suiteKalender();
                return ['Der Kalender der Suite steht unter Werkzeuge → Kalender bereit.', false];
            case 'google_freigeben':
                $e->googleKalender($ich['benutzer_id']);
                return ['Dein Google Kalender ist freigegeben und verbunden.', false];
            case 'outlook':
                Konnektor::appSpeichern(db(), $ich['org_id'], $ich['benutzer_id'], 'microsoft', $post);
                return ['Gespeichert. Jetzt „Mit Microsoft verbinden“ wählen.', true];
            default:
                $kalender->speichern($post);
                return ['Dein Kalender ist verbunden.', false];
        }
    },
    'zeigen' => static function () use ($kalender, $org, $ich, $e): void {
        $angebot = $kalender->angebot();
        $einstellung = $kalender->einstellung();
        $besitzer = AgentBausteine::besitzer($org);
        $fremd = $besitzer !== null && $besitzer !== $ich['benutzer_id'];
        $google = $fremd ? null : AgentBausteine::google($org);
        $microsoft = Konnektor::app(db(), $ich['org_id'], 'microsoft');
        $verwenden = static function (string $quelle, string $text): void {
            ?>
            <form method="post" class="mb-3"><?= csrfFeld() ?><input type="hidden" name="quelle" value="<?= e($quelle) ?>"><button class="btn btn-primaer"><?= e($text) ?></button></form>
            <?php
        };
        ?>
        <p class="mb-4 text-sm text-leise">Dein Kalender erscheint auf der Übersicht unter „Meine Woche“. Die Suite liest ihn nur.<?= $einstellung !== null ? ' Verbunden: <strong class="text-tinte">' . e(Kalender::QUELLEN[$einstellung['quelle']] ?? $einstellung['quelle']) . '</strong>.' : '' ?></p>
        <form method="post" class="mb-5 flex flex-col gap-3 rounded-md border border-linie p-3 sm:flex-row sm:items-center sm:justify-between">
          <?= csrfFeld() ?><input type="hidden" name="teil" value="suite">
          <p class="text-sm">Ihr habt keinen anderen Kalender? Unter <strong class="text-tinte">Werkzeuge → Kalender</strong> führt ihr eure Termine direkt in der Suite.</p>
          <button class="btn btn-rand shrink-0">Der Kalender der Suite genügt</button>
        </form>
        <form method="post" class="space-y-3">
          <?= csrfFeld() ?>
          <input type="hidden" name="quelle" value="ical">
          <div><label class="label" for="f-adresse">Kalender-Adresse (iCal)</label><input class="input" type="url" id="f-adresse" name="adresse" required autocomplete="off" maxlength="2000" placeholder="https://… oder webcal://…"></div>
          <details class="rounded-md border border-linie p-3 text-sm">
            <summary class="cursor-pointer font-semibold text-tinte">Wo finde ich die Adresse?</summary>
            <ul class="mt-2 list-disc space-y-1 pl-5">
              <li>Google: Kalender-Einstellungen → dein Kalender → „Privatadresse im iCal-Format“</li>
              <li>Outlook im Web: Einstellungen → Kalender → Freigegebene Kalender → „Kalender veröffentlichen“ → ICS-Link</li>
              <li>iCloud: beim Kalender auf das Freigabe-Symbol → „Öffentlicher Kalender“</li>
              <li>Nextcloud: beim Kalender „Teilen“ → Abonnement-Link kopieren</li>
            </ul>
          </details>
          <div class="flex justify-end"><button class="btn btn-primaer">Kalender-Adresse speichern</button></div>
        </form>

        <details class="mt-5 border-t border-linie pt-4"<?= isset($angebot['google']) || $google !== null ? ' open' : '' ?>>
          <summary class="cursor-pointer text-sm font-semibold text-tinte">Google Kalender direkt verbinden</summary>
          <div class="mt-3">
          <?php if ($fremd): ?>
            <p class="text-sm">Die persönlichen Google-Zugänge eurer Organisation gehören einem anderen Administrator. Nimm die Kalender-Adresse oben.</p>
          <?php else: ?>
            <?php if (isset($angebot['google'])): $verwenden('google', 'Google Kalender verwenden'); elseif (($google['refresh_token'] ?? '') !== ''): ?>
              <form method="post" class="mb-3"><?= csrfFeld() ?><input type="hidden" name="teil" value="google_freigeben">
                <p class="mb-2 text-sm">Google ist verbunden, der Kalender aber für die Suite gesperrt.</p>
                <button class="btn btn-primaer">Kalender freigeben und verwenden</button></form>
            <?php endif; ?>
            <ol class="mb-3 list-decimal space-y-1 pl-5 text-sm">
              <li>In der Google Cloud Console ein Projekt anlegen und die „Google Calendar API“ aktivieren.</li>
              <li>Den OAuth-Zustimmungsbildschirm ausfüllen.</li>
              <li>Eine OAuth-Client-ID vom Typ „Webanwendung“ anlegen, mit dieser Weiterleitungsadresse:<br><code class="break-all font-mono text-xs"><?= e(AgentGoogle::ruecksprung()) ?></code></li>
            </ol>
            <form method="post" class="grid gap-3 sm:grid-cols-2">
              <?= csrfFeld() ?><input type="hidden" name="teil" value="google">
              <div><label class="label" for="f-gid">Client-ID</label><input class="input" id="f-gid" name="google_client_id" required autocomplete="off" spellcheck="false" placeholder="…apps.googleusercontent.com" value="<?= e((string)($google['client_id'] ?? '')) ?>"></div>
              <div><label class="label" for="f-gsecret">Clientschlüssel</label><input class="input" type="password" id="f-gsecret" name="google_client_secret" autocomplete="new-password" placeholder="<?= $google !== null ? 'leer lassen = unverändert' : '' ?>"></div>
              <div class="flex flex-wrap justify-end gap-2 sm:col-span-2">
                <button class="btn btn-rand">Speichern</button>
                <?php if ($google !== null): ?><a class="btn btn-rand" href="<?= e(url('einstellungen/google-anmelden.php', ['app' => 'calendar', 'ziel' => 'assistent'])) ?>">Mit Google verbinden</a><?php endif; ?>
              </div>
            </form>
          <?php endif; ?>
          </div>
        </details>

        <details class="mt-4 border-t border-linie pt-4"<?= isset($angebot['outlook']) || $microsoft !== null ? ' open' : '' ?>>
          <summary class="cursor-pointer text-sm font-semibold text-tinte">Outlook-Kalender direkt verbinden (Microsoft 365)</summary>
          <div class="mt-3">
            <?php if (isset($angebot['outlook'])): $verwenden('outlook', 'Outlook-Kalender verwenden'); elseif ($microsoft !== null && Konnektor::verbindung(db(), $ich['org_id'], $ich['benutzer_id'], 'microsoft') !== null): ?>
              <p class="mb-3 text-sm">Microsoft ist verbunden, der Outlook-Kalender aber noch nicht freigegeben. Erlaubt ihn unter <a href="<?= e(url('kommunikation/konnektoren.php', ['app' => 'outlookkalender'])) ?>">Konnektoren → Outlook-Kalender</a> und meldet euch dort neu an.</p>
            <?php endif; ?>
            <ol class="mb-3 list-decimal space-y-1 pl-5 text-sm">
              <?php foreach (Konnektor::DIENSTE['microsoft']['anleitung'] as $zeile): ?>
                <li><?= str_replace('{rechte}', implode(', ', array_map(fn($r) => '<code class="font-mono text-xs">' . e($r) . '</code>', Konnektor::rechte('microsoft'))), $zeile) ?></li>
              <?php endforeach; ?>
            </ol>
            <p class="mb-3 text-sm">Weiterleitungsadresse:<br><code class="break-all font-mono text-xs"><?= e(Konnektor::ruecksprung()) ?></code></p>
            <form method="post" class="grid gap-3 sm:grid-cols-2">
              <?= csrfFeld() ?><input type="hidden" name="teil" value="outlook">
              <div class="sm:col-span-2"><label class="label" for="f-tenant">Verzeichnis-ID (Mandant)</label><input class="input" id="f-tenant" name="tenant" required autocomplete="off" spellcheck="false" value="<?= e((string)($microsoft['tenant'] ?? '')) ?>"></div>
              <div><label class="label" for="f-mid">Anwendungs-ID (Client)</label><input class="input" id="f-mid" name="client_id" required autocomplete="off" spellcheck="false" value="<?= e((string)($microsoft['client_id'] ?? '')) ?>"></div>
              <div><label class="label" for="f-msecret">Clientschlüssel</label><input class="input" type="password" id="f-msecret" name="client_secret" autocomplete="new-password" placeholder="<?= $microsoft !== null ? 'leer lassen = unverändert' : '' ?>"></div>
              <div class="flex flex-wrap justify-end gap-2 sm:col-span-2">
                <button class="btn btn-rand">Speichern</button>
                <?php if ($microsoft !== null): ?><a class="btn btn-rand" href="<?= e(url('kommunikation/konnektor-anmelden.php', ['dienst' => 'microsoft', 'app' => 'outlookkalender', 'ziel' => 'assistent'])) ?>">Mit Microsoft verbinden</a><?php endif; ?>
              </div>
            </form>
          </div>
        </details>
        <?php if ($einstellung !== null): ?><p class="mt-4 flex justify-end"><a class="btn btn-rand" href="<?= e(url('einrichtung.php?schritt=' . ($e->offen('kalender') ?? 'weiter'))) ?>">Weiter</a></p><?php endif; ?>
        <?php
    },
];
