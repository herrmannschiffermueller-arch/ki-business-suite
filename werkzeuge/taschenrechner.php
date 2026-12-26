<?php
declare(strict_types=1);
// Werkzeuge → Taschenrechner: in jeder Organisation enthalten. Gerechnet wird im Browser (assets/js/taschenrechner/);
// Speicher und Verlauf bleiben im Browser-Tab, der Server erfährt nichts davon.
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$titel = 'Taschenrechner';
$app = 'taschenrechner';
$zusatzSkripte = ['js/taschenrechner/modell.js', 'js/taschenrechner/ansicht.js'];
require __DIR__ . '/../includes/kopf.php';

// Tasten zeilenweise: [Wert für das Modell, Beschriftung, Art, Name für Vorleser (leer = Beschriftung)]
$loeschZeichen = '<svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 5H9l-6 7 6 7h12zM17 9l-6 6M11 9l6 6"/></svg>';
$tasten = [
    ['mc', 'MC', 'speicher', 'Speicher löschen'], ['mr', 'MR', 'speicher', 'Speicher abrufen'],
    ['m+', 'M+', 'speicher', 'Zum Speicher addieren'], ['m-', 'M−', 'speicher', 'Vom Speicher abziehen'],
    ['loeschen', 'C', 'funktion', 'Rechnung löschen'], ['zurueck', $loeschZeichen, 'funktion', 'Letzte Ziffer löschen'],
    ['%', '%', 'funktion', 'Prozent'], ['/', '÷', 'operator', 'geteilt durch'],
    ['7', '7', 'ziffer', ''], ['8', '8', 'ziffer', ''], ['9', '9', 'ziffer', ''], ['*', '×', 'operator', 'mal'],
    ['4', '4', 'ziffer', ''], ['5', '5', 'ziffer', ''], ['6', '6', 'ziffer', ''], ['-', '−', 'operator', 'minus'],
    ['1', '1', 'ziffer', ''], ['2', '2', 'ziffer', ''], ['3', '3', 'ziffer', ''], ['+', '+', 'operator', 'plus'],
    ['vorzeichen', '±', 'ziffer', 'Vorzeichen wechseln'], ['0', '0', 'ziffer', ''], [',', ',', 'ziffer', 'Komma'],
    ['=', '=', 'ergebnis', 'ergibt'],
];
$arten = [
    'speicher' => 'btn-geist h-11 text-sm text-leise',
    'funktion' => 'h-12 border border-linie bg-papier text-lg text-tinte hover:bg-linie/60',
    'ziffer' => 'btn-rand h-12 text-lg',
    'operator' => 'h-12 border border-akzent/30 bg-akzent-hauch text-xl text-akzent-lesbar hover:border-akzent',
    'ergebnis' => 'btn-primaer h-12 text-xl',
];
$mwstTasten = [['mwst+19', '19 % aufschlagen'], ['mwst+7', '7 % aufschlagen'], ['mwst-19', '19 % herausrechnen'], ['mwst-7', '7 % herausrechnen']];
?>
<noscript><div class="hinweis hinweis-fehler mb-5" role="alert">Der Taschenrechner braucht JavaScript. Bitte schalte es im Browser ein.</div></noscript>

<div id="rechner" data-schluessel="kbs-rechner-<?= (int)$ich['org_id'] ?>-<?= (int)$ich['benutzer_id'] ?>" class="grid items-start gap-6 md:grid-cols-[minmax(0,24rem)_minmax(0,24rem)]">
  <section class="karte" aria-label="Taschenrechner">
    <div class="border-b border-linie px-4 py-3 text-right sm:px-5">
      <p id="rechner-rechnung" class="min-h-5 text-sm break-words text-leise tabular-nums"></p>
      <output id="rechner-anzeige" class="mt-1 flex min-h-11 items-center justify-end font-text text-4xl font-semibold break-all text-tinte tabular-nums" aria-live="polite">0</output>
      <p id="rechner-speicher" class="min-h-4 text-xs text-leise tabular-nums"></p>
    </div>
    <dl id="rechner-mwst" class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 border-b border-linie bg-papier/60 px-4 py-3 text-sm tabular-nums sm:px-5" hidden>
      <dt class="text-leise">Netto</dt><dd id="rechner-netto" class="text-right"></dd>
      <dt id="rechner-satz" class="text-leise">MwSt</dt><dd id="rechner-steuer" class="text-right"></dd>
      <dt class="font-semibold text-tinte">Brutto</dt><dd id="rechner-brutto" class="text-right font-semibold text-tinte"></dd>
    </dl>
    <div id="rechner-tasten" class="touch-manipulation p-3 sm:p-4">
      <div class="grid grid-cols-4 gap-2">
        <?php foreach ($tasten as [$wert, $text, $art, $name]): ?>
          <button type="button" class="btn px-0 tabular-nums active:translate-y-px <?= $arten[$art] ?>" data-taste="<?= e($wert) ?>"<?= $name !== '' ? ' aria-label="' . e($name) . '"' : '' ?>><?= $text === $loeschZeichen ? $text : e($text) ?></button>
        <?php endforeach; ?>
      </div>
      <fieldset class="mt-4 border-t border-linie pt-3">
        <legend class="float-left mb-2 w-full text-sm font-semibold text-tinte">Mehrwertsteuer</legend>
        <div class="clear-left grid grid-cols-2 gap-2">
          <?php foreach ($mwstTasten as [$wert, $text]): ?>
            <button type="button" class="btn btn-rand h-11 px-2 active:translate-y-px" data-taste="<?= e($wert) ?>"><?= e($text) ?></button>
          <?php endforeach; ?>
        </div>
      </fieldset>
    </div>
  </section>

  <section class="karte" aria-labelledby="rechner-verlauf-titel">
    <div class="karte-kopf">
      <h2 id="rechner-verlauf-titel" class="karte-titel">Verlauf</h2>
      <button type="button" id="rechner-verlauf-loeschen" class="btn btn-geist btn-klein" hidden>Verlauf leeren</button>
    </div>
    <div class="karte-inhalt">
      <p id="rechner-verlauf-leer" class="text-sm text-leise">Noch keine Rechnung. Fertige Ergebnisse erscheinen hier und lassen sich mit einem Klick weiterverwenden.</p>
      <ul id="rechner-verlauf" class="-mx-2 max-h-[30rem] space-y-1 overflow-y-auto"></ul>
      <template id="rechner-zeile">
        <li><button type="button" class="block w-full cursor-pointer rounded-md px-2 py-2 text-right tabular-nums hover:bg-primaer/5">
          <span data-rechnung class="block text-sm break-words text-leise"></span>
          <span data-wert class="block text-base font-semibold break-all text-tinte"></span>
        </button></li>
      </template>
    </div>
  </section>

  <p class="hilfe md:col-span-2">Tastatur: Ziffern, Komma oder Punkt, + − * /, %, Eingabetaste, Rücktaste und Esc. Speicher und Verlauf bleiben nur in diesem Browser-Tab.</p>
</div>
<?php require __DIR__ . '/../includes/fuss.php'; ?>
