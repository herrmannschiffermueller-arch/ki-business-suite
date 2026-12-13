<?php
/**
 * Teilvorlage „Anhänge“ einer Rechnung; die Liste baut assets/js/rechnung-anhang.js. Erwartet:
 * $anhangRechnung (?int, null = noch nicht gespeichert), $anhangFormular (Schlüssel dazu), $anhangListe (aus
 * RechnungAnhaenge::liste), $anhangEntfernbar (bool), $anhangNeuLaden (bool: Seite nach Änderungen neu laden).
 */
$anhangDaten = array_map(static fn(array $a): array => ['id' => $a['id'], 'name' => $a['name'], 'groesse' => Archiv::groesseText($a['groesse'])], $anhangListe);
?>
<div id="rechnung-anhaenge" data-api="<?= e(url('rechnungen/anhang.php')) ?>" data-csrf="<?= e(csrfToken()) ?>" data-rechnung="<?= (int)$anhangRechnung ?>"
     data-formular="<?= e($anhangFormular) ?>" data-entfernbar="<?= $anhangEntfernbar ? '1' : '0' ?>" data-neu-laden="<?= $anhangNeuLaden ? '1' : '0' ?>"
     data-max="<?= RechnungAnhaenge::MAX_ANZAHL ?>" data-max-bytes="<?= RechnungAnhaenge::MAX_BYTES ?>" data-liste="<?= e((string)json_encode($anhangDaten, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
  <div class="flex flex-wrap items-baseline justify-between gap-2">
    <h2 class="font-text text-sm font-semibold text-tinte">Anhänge</h2>
    <span class="text-xs text-leise" data-zaehler></span>
  </div>
  <ul class="mt-2 divide-y divide-linie rounded-md border border-linie empty:hidden" data-dateien></ul>
  <input type="file" multiple hidden data-eingabe aria-label="Dateien als Anhang wählen">
  <button type="button" class="btn btn-rand btn-klein mt-3" data-waehlen>Dateien auswählen</button>
  <p class="hilfe">Höchstens <?= RechnungAnhaenge::MAX_ANZAHL ?> Dateien, je <?= RechnungAnhaenge::MAX_BYTES / 1048576 ?> MB, jedes Format (auch ZIP).<?= $anhangEntfernbar ? '' : ' Nach dem Stellen kann man ergänzen, aber nichts mehr entfernen.' ?></p>
  <p class="mt-2 text-sm" data-meldung role="status" aria-live="polite" hidden></p>
  <noscript><p class="hilfe">Zum Hochladen bitte JavaScript einschalten.</p></noscript>
</div>
