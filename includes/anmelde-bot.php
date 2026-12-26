<?php
declare(strict_types=1);

/**
 * Suite-Assistent (Hilfe-Chatbot) auf der Anmeldeseite: beantwortet Fragen zur KI Business Suite ganz im Browser
 * (Wissensbasis in assets/js/assistent-wissen.js, Logik in assets/js/anmelde-bot.js; keine Anfrage an den Server
 * oder an ein KI-Modell). Vorgelesen wird mit vorab erzeugten Aufnahmen einer Open-Source-Stimme
 * (bin/assistent-stimme.js → assets/audio/assistent/<id>.mp3), ersatzweise mit einer Stimme auf dem Gerät;
 * Spracheingabe nur mit Erkennung auf dem Gerät.
 */

/** Daten für den Assistenten; $mitPreisen = false für bin/assistent-stimme.js (ohne Datenbank). */
function anmeldeBotDaten(bool $mitPreisen = true): array
{
    $preise = [];
    if ($mitPreisen) {
        try {
            $preise = Apps::preise(db());
        } catch (Throwable) {
            $preise = [];
        }
    }
    $apps = [];
    foreach ([...Apps::SCHALTBAR, ...Apps::IMMER] as [$name, $text]) {
        $apps[] = ['name' => $name, 'text' => $text];
    }
    $pakete = [];
    foreach (Apps::PAKETE as $k => [$name, $text, $paketApps]) {
        $pakete[] = ['schluessel' => $k, 'name' => $name, 'text' => $text, 'apps' => Apps::namen($paketApps), 'cent' => (int)($preise[Apps::paketPreisSchluessel($k)] ?? 0)];
    }
    $audio = [];
    foreach (glob(KBS_WURZEL . '/assets/audio/assistent/*.mp3') ?: [] as $datei) {
        $id = basename($datei, '.mp3');
        if (preg_match('/^[a-z0-9-]+$/', $id)) {
            $audio[$id] = asset('audio/assistent/' . $id . '.mp3');
        }
    }
    // Diese beiden Aufnahmen nennen Telefon und E-Mail des Betreibers: bei eigenen Angaben liest der Browser vor.
    if (defined('SUPPORT_TELEFON')) {
        unset($audio['support'], $audio['nicht-gefunden']);
    }
    return [
        'apps' => $apps,
        'pakete' => $pakete,
        'testTage' => Apps::TEST_TAGE,
        'telefon' => Support::telefon(),
        'email' => Support::empfaenger(),
        'registrieren' => url('registrieren.php'),
        'passwort' => url('passwort-neu.php'),
        'audio' => $audio,
    ];
}

function anmeldeBot(): string
{
    $daten = anmeldeBotDaten();
    ob_start(); ?>
<script type="application/json" id="assistent-daten"><?= json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

<button type="button" id="assistent-knopf" class="assistent-knopf" aria-expanded="false" aria-controls="assistent-fenster" hidden>
  <img src="<?= e(asset('img/kbs-zeichen.webp')) ?>" width="228" height="251" alt="" class="assistent-zeichen">
  <span>Fragen zur Suite</span>
</button>

<section id="assistent-fenster" class="assistent-fenster" role="dialog" aria-modal="false" aria-labelledby="assistent-titel" hidden>
  <header class="assistent-kopf">
    <span class="assistent-kopfzeichen"><img src="<?= e(asset('img/kbs-zeichen.webp')) ?>" width="228" height="251" alt=""></span>
    <div class="min-w-0">
      <h2 id="assistent-titel" class="font-text text-base font-semibold text-white">Suite-Assistent</h2>
      <p class="text-xs text-white/75">Antworten zur KI Business Suite, direkt in deinem Browser</p>
    </div>
    <button type="button" id="assistent-leeren" class="assistent-kopfknopf ml-auto" aria-label="Chat leeren" title="Chat leeren">
      <svg viewBox="0 0 24 24" class="size-[18px]" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/></svg>
    </button>
    <button type="button" id="assistent-zu" class="assistent-kopfknopf" aria-label="Assistent schließen" title="Schließen">
      <svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
    </button>
  </header>

  <div id="assistent-verlauf" class="assistent-verlauf" aria-live="polite"></div>

  <div id="assistent-vorschlaege" class="flex flex-wrap gap-1.5 px-4 pb-2">
    <button type="button" class="assistent-vorschlag" data-assistent-frage>Wo finde ich die Organisations-ID?</button>
    <button type="button" class="assistent-vorschlag" data-assistent-frage>Was kostet die Suite?</button>
    <button type="button" class="assistent-vorschlag" data-assistent-frage>Welche Apps gibt es?</button>
    <button type="button" class="assistent-vorschlag" data-assistent-frage>Passwort vergessen</button>
  </div>

  <form id="assistent-form" class="assistent-eingabe">
    <label for="assistent-feld" class="sr-only">Deine Frage</label>
    <input id="assistent-feld" class="input h-10 flex-1" autocomplete="off" maxlength="300" placeholder="Frag mich etwas …">
    <button type="button" id="assistent-mikro" class="assistent-rund" aria-pressed="false" aria-label="Frage sprechen" title="Frage sprechen" hidden>
      <svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>
    </button>
    <button type="submit" class="btn btn-primaer h-10 px-3" aria-label="Frage senden">
      <svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12 20 4l-6 16-2.5-6.5z"/></svg>
    </button>
  </form>
  <div class="flex items-center justify-between gap-3 px-4 pb-3 text-xs text-leise">
    <label id="assistent-vorlesen-feld" class="inline-flex items-center gap-2" hidden>
      <input type="checkbox" id="assistent-vorlesen" class="size-4 accent-[#2563eb]"> Antworten vorlesen
    </label>
    <p id="assistent-hinweis" class="hidden" role="status"></p>
  </div>
</section>
<?php
    return (string)ob_get_clean();
}

