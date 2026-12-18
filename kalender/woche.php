<?php
// HTML-Ausschnitt „Meine Woche“ für die Übersicht (assets/js/woche.js lädt ihn nach dem Seitenaufbau nach, damit ein
// langsamer Kalender die Übersicht nicht aufhält).
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$kalender = new Kalender(db(), $ich['org'], (int)$ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin', appAn('projekte'));
session_write_close(); // der Abruf beim Kalenderdienst darf die übrigen Seiten nicht sperren

$datum = is_string($_GET['datum'] ?? null) ? $_GET['datum'] : null;
$w = $kalender->woche($datum);
$angebot = $kalender->angebot();
$einstellung = $kalender->einstellung();
$server = $kalender->kurzadresse();
$heute = date('Y-m-d');
$monate = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$tagnamen = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
$von = strtotime($w['von']);
$bis = strtotime($w['bis']);
$zeitraum = date('j', $von) . '.' . (date('n', $von) !== date('n', $bis) ? ' ' . $monate[(int)date('n', $von) - 1] : '') . ' bis ' . date('j', $bis) . '. ' . $monate[(int)date('n', $bis) - 1]
    . (date('Y', $bis) !== date('Y') ? ' ' . date('Y', $bis) : '');
$laufend = $heute >= $w['von'] && $heute <= $w['bis'];
$zurueck = date('Y-m-d', strtotime($w['von'] . ' -7 days'));
$weiter = date('Y-m-d', strtotime($w['von'] . ' +7 days'));
$pfeil = static fn(string $pfad): string => '<svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $pfad . '"/></svg>';

header('X-KBS-Woche: 1');
header('Content-Type: text/html; charset=utf-8');

// Formular zum Einrichten und Ändern
$formular = static function () use ($angebot, $einstellung): void {
    $gewaehlt = $einstellung['quelle'] ?? array_key_first($angebot);
    ?>
    <form method="post" action="<?= e(url('kalender/speichern.php')) ?>" class="max-w-xl space-y-3">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="speichern">
      <?php if (count($angebot) > 1): ?>
        <div><label class="label" for="woche-quelle">Kalender</label>
          <select class="select" id="woche-quelle" name="quelle" data-woche-quelle><?= optionen($angebot, $gewaehlt) ?></select></div>
      <?php else: ?>
        <input type="hidden" name="quelle" value="ical">
      <?php endif; ?>
      <div data-woche-adresse>
        <label class="label" for="woche-adresse">Kalender-Adresse (iCal)</label>
        <input class="input" type="url" id="woche-adresse" name="adresse" autocomplete="off" maxlength="2000" placeholder="https://… oder webcal://…">
        <p class="hilfe">Die Adresse ist wie ein Passwort: Sie wird verschlüsselt gespeichert, nur gelesen und nicht wieder angezeigt.</p>
        <details class="mt-2 text-sm text-leise">
          <summary class="cursor-pointer text-akzent-lesbar">Wo finde ich die Adresse?</summary>
          <ul class="mt-2 space-y-1">
            <li><strong class="font-medium text-tinte">Google:</strong> Einstellungen → Kalender wählen → „Privatadresse im iCal-Format“</li>
            <li><strong class="font-medium text-tinte">Outlook im Web:</strong> Einstellungen → Kalender → Freigegebene Kalender → Kalender veröffentlichen → ICS-Link</li>
            <li><strong class="font-medium text-tinte">iCloud:</strong> Kalender teilen → „Öffentlicher Kalender“ (jeder mit dem Link kann ihn lesen)</li>
            <li><strong class="font-medium text-tinte">Nextcloud:</strong> Kalender teilen → Link teilen → Abonnement-Link</li>
          </ul>
        </details>
      </div>
      <button type="submit" class="btn btn-primaer">Kalender speichern</button>
    </form>
    <?php
};
?>
<div class="mb-3 flex flex-wrap items-center justify-between gap-2">
  <p class="text-sm text-leise"><?= e($zeitraum) ?><?php if ($einstellung !== null): ?> · <?= e(Kalender::QUELLEN[$einstellung['quelle']]) ?><?= $server !== '' ? ' (' . e($server) . ')' : '' ?><?php endif; ?></p>
  <div class="flex items-center gap-1" role="group" aria-label="Woche wählen">
    <button type="button" class="btn btn-rand btn-klein" data-woche-datum="<?= e($zurueck) ?>" data-woche-richtung="zurueck" aria-label="Vorherige Woche" title="Vorherige Woche"><?= $pfeil('m15 18-6-6 6-6') ?></button>
    <?php if (!$laufend): ?><button type="button" class="btn btn-rand btn-klein" data-woche-datum="" data-woche-richtung="heute">Diese Woche</button><?php endif; ?>
    <button type="button" class="btn btn-rand btn-klein" data-woche-datum="<?= e($weiter) ?>" data-woche-richtung="weiter" aria-label="Nächste Woche" title="Nächste Woche"><?= $pfeil('m9 18 6-6-6-6') ?></button>
  </div>
</div>
<?php if ($w['fehler'] !== ''): ?><div class="hinweis hinweis-fehler mb-3" role="alert"><?= e($w['fehler']) ?></div><?php endif; ?>
<ol class="grid divide-y divide-linie rounded-lg border border-linie xl:grid-cols-7 xl:divide-x xl:divide-y-0">
  <?php $i = 0; foreach ($w['tage'] as $datum => $tag): $istHeute = $datum === $heute; ?>
    <li class="flex min-w-0 gap-3 p-3 xl:flex-col xl:gap-2<?= $istHeute ? ' bg-akzent-hauch/60' : '' ?>"<?= $istHeute ? ' aria-current="date"' : '' ?>>
      <p class="w-14 shrink-0 text-sm font-semibold <?= $istHeute ? 'text-akzent-lesbar' : 'text-tinte' ?>"><?= $tagnamen[$i++] ?> <?= date('j.', strtotime($datum)) ?><?php if ($istHeute): ?><span class="sr-only"> (heute)</span><?php endif; ?></p>
      <ul class="min-w-0 flex-1 space-y-2">
        <?php if ($tag['termine'] === [] && $tag['aufgaben'] === []): ?><li class="text-sm text-leise"><span aria-hidden="true">–</span><span class="sr-only">nichts eingetragen</span></li><?php endif; ?>
        <?php foreach ($tag['termine'] as $t): ?>
          <li class="min-w-0 break-words text-sm">
            <span class="block text-xs tabular-nums text-leise"><?= e($t['zeit'] !== '' ? $t['zeit'] : 'ganztägig') ?></span>
            <span class="block text-tinte"><?= e($t['titel']) ?></span>
            <?php if ($t['ort'] !== ''): ?><span class="block truncate text-xs text-leise"><?= e($t['ort']) ?></span><?php endif; ?>
          </li>
        <?php endforeach; ?>
        <?php foreach ($tag['aufgaben'] as $a): ?>
          <li class="min-w-0 break-words text-sm">
            <a class="flex items-start gap-2 text-tinte no-underline hover:underline" href="<?= e($a['projekt_id'] !== null ? url('projekte/ansehen.php', ['id' => $a['projekt_id']]) . '#aufgabe-' . (int)substr($a['ref'], 1) : url('todos/index.php')) ?>">
              <span class="mt-1 size-3 shrink-0 rounded-sm border border-leise" aria-hidden="true"></span>
              <span class="min-w-0"><span class="sr-only">Aufgabe: </span><?= e($a['titel']) ?><?php if ($a['projekt'] !== null): ?><span class="block truncate text-xs text-leise"><?= e($a['projekt']) ?></span><?php endif; ?></span>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    </li>
  <?php endforeach; ?>
</ol>
<?php if ($einstellung === null): ?>
  <div class="mt-4 border-t border-linie pt-4">
    <h3 class="mb-1 font-medium text-tinte">Kalender einrichten</h3>
    <p class="mb-3 text-sm text-leise">Wähle, aus welchem Kalender deine Termine der Woche hier stehen sollen. Nur du siehst sie.</p>
    <?php $formular(); ?>
  </div>
<?php else: ?>
  <details class="mt-3 text-sm">
    <summary class="cursor-pointer text-akzent-lesbar">Kalender ändern oder trennen</summary>
    <div class="mt-3 space-y-3">
      <?php $formular(); ?>
      <form method="post" action="<?= e(url('kalender/speichern.php')) ?>">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="trennen">
        <button type="submit" class="btn btn-rand btn-klein">Kalender trennen</button>
      </form>
    </div>
  </details>
<?php endif; ?>
