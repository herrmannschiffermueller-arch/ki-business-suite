<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$crm = new Crm(db(), $ich['org_id']);

$ansicht = ($_GET['ansicht'] ?? 'board') === 'liste' ? 'liste' : 'board';
$suche = trim((string)($_GET['suche'] ?? ''));
$jahr = Crm::jahrWert($_GET['jahr'] ?? '');
$jahre = $crm->jahre();
if ($jahr !== '' && $jahr !== 'ohne' && !in_array($jahr, $jahre, true)) {
    $jahre[] = $jahr; // die Auswahl bleibt sichtbar, auch wenn es in dem Jahr keine Chance mehr gibt
    rsort($jahre);
}
$alle = $crm->liste($suche, '', null, $jahr);
$pipeline = $crm->pipeline($jahr);
$offenSumme = array_sum(array_map(fn($k) => $pipeline[$k]['summe'], Crm::OFFEN));
$gewichtet = array_sum(array_map(fn($k) => $pipeline[$k]['gewichtet'], Crm::OFFEN));

$titel = 'CRM';
$app = 'crm';
$mitJahr = $jahr === '' ? [] : ['jahr' => $jahr]; // die Auswahl bleibt beim Wechsel der Ansicht erhalten
$unterNav = [['Pipeline', 'crm/index.php' . ($jahr === '' ? '' : '?jahr=' . $jahr), 'board'], ['Liste', 'crm/index.php?ansicht=liste' . ($jahr === '' ? '' : '&jahr=' . $jahr), 'liste']];
$unter = $ansicht;
$kopfAktionen = ($ansicht === 'liste' ? '<a class="btn btn-rand" href="' . e(url('crm/export.php', ['suche' => $suche] + $mitJahr)) . '">CSV-Export</a><a class="btn btn-rand" href="' . e(url('crm/export.php', ['format' => 'pdf', 'suche' => $suche] + $mitJahr)) . '">PDF-Export</a>' : '')
    . '<a class="btn btn-primaer" href="' . e(url('crm/bearbeiten.php')) . '">Neue Verkaufschance</a>';
$zusatzSkripte = ['js/board.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="karte p-5"><p class="text-sm text-leise">Offene Pipeline</p><p class="mt-1 font-kopf text-2xl font-semibold text-tinte"><?= geld($offenSumme) ?></p><p class="mt-1 text-xs text-leise"><?= array_sum(array_map(fn($k) => $pipeline[$k]['anzahl'], Crm::OFFEN)) ?> offene Chancen</p></div>
  <div class="karte p-5"><p class="text-sm text-leise">Gewichtet</p><p class="mt-1 font-kopf text-2xl font-semibold text-tinte"><?= geld($gewichtet) ?></p><p class="mt-1 text-xs text-leise">Wert × Wahrscheinlichkeit</p></div>
  <div class="karte p-5"><p class="text-sm text-leise">Gewonnen</p><p class="mt-1 font-kopf text-2xl font-semibold text-plus"><?= geld($pipeline['gewonnen']['summe']) ?></p><p class="mt-1 text-xs text-leise"><?= $pipeline['gewonnen']['anzahl'] ?> gewonnen, <?= $pipeline['verloren']['anzahl'] ?> verloren</p></div>
</div>

<form method="get" class="mb-4 flex flex-wrap gap-2"><input type="hidden" name="ansicht" value="<?= e($ansicht) ?>"><input class="input max-w-sm" name="suche" value="<?= e($suche) ?>" placeholder="Titel oder Kontakt suchen">
  <select class="select w-auto" name="jahr" aria-label="Jahr (Start des Projekts)"><?= optionen(['' => 'Alle Jahre'] + array_combine($jahre, $jahre) + ['ohne' => 'Ohne Startdatum'], $jahr) ?></select>
  <button class="btn btn-rand">Anzeigen</button></form>

<?php if ($ansicht === 'board'): ?>
  <p class="mb-3 text-xs text-leise">Karten zwischen den Spalten ziehen, um die Phase zu ändern.</p>
  <div class="grid gap-4 overflow-x-auto pb-2 md:grid-cols-3 xl:grid-cols-6" data-board data-ziel-url="<?= e(url('crm/phase.php')) ?>">
    <?php foreach (Crm::PHASEN as $phase => [$name]): $karten = array_filter($alle, fn($c) => $c['phase'] === $phase); ?>
      <section class="spalte flex min-h-48 min-w-56 xl:min-w-0 flex-col rounded-xl border border-linie bg-flaeche/60 p-2" data-spalte="<?= e($phase) ?>" aria-label="<?= e($name) ?>">
        <header class="flex items-baseline justify-between px-2 pb-2 pt-1">
          <h2 class="font-text text-sm font-semibold text-tinte"><?= e($name) ?> <span class="font-normal text-leise"><?= count($karten) ?></span></h2>
          <span class="zahl text-xs text-leise"><?= geld($pipeline[$phase]['summe']) ?></span>
        </header>
        <div class="flex flex-1 flex-col gap-2" data-karten>
          <?php foreach ($karten as $c): $faellig = $c['naechster_schritt_am'] && $c['naechster_schritt_am'] <= date('Y-m-d') && in_array($c['phase'], Crm::OFFEN, true); ?>
            <article class="cursor-grab rounded-lg border border-linie bg-flaeche p-3 text-sm shadow-xs active:cursor-grabbing" draggable="true" data-karte="<?= (int)$c['id'] ?>">
              <a class="font-medium text-tinte no-underline hover:underline" href="<?= e(url('crm/ansehen.php', ['id' => $c['id']])) ?>"><?= e($c['titel']) ?></a>
              <p class="mt-0.5 truncate text-xs text-leise"><?= e(Crm::kontaktName($c) ?: 'ohne Kontakt') ?></p>
              <p class="mt-1 text-xs text-tinte">Start: <span class="zahl"><?= datumDe($c['projektstart_am']) ?: 'offen' ?></span></p>
              <div class="mt-2 flex items-center justify-between gap-2 text-xs">
                <span class="zahl font-medium text-tinte"><?= geldDb($c['wert']) ?></span>
                <span class="text-leise"><?= (int)$c['wahrscheinlichkeit'] ?> %</span>
              </div>
              <?php if ($c['naechster_schritt'] !== '' && in_array($c['phase'], Crm::OFFEN, true)): ?>
                <p class="mt-2 border-t border-linie pt-2 text-xs <?= $faellig ? 'font-medium text-warn' : 'text-leise' ?>"><?= e($c['naechster_schritt']) ?><?= $c['naechster_schritt_am'] ? ' · ' . datumDe($c['naechster_schritt_am']) : '' ?></p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endforeach; ?>
  </div>
<?php else: ?>
  <section class="karte">
    <?php if ($alle === []): ?><div class="p-5"><div class="leer">Keine Verkaufschancen<?= $jahr === '' ? '' : ($jahr === 'ohne' ? ' ohne Startdatum' : ' mit Start ' . e($jahr)) ?>.</div></div><?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Titel</th><th>Kontakt</th><th>Phase</th><th class="zahl">Wert</th><th>Start</th><th>Ende</th><th>Nächster Schritt</th><th>Verantwortlich</th></tr></thead>
      <tbody>
      <?php foreach ($alle as $c): ?>
        <tr data-href="<?= e(url('crm/ansehen.php', ['id' => $c['id']])) ?>" class="cursor-pointer">
          <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('crm/ansehen.php', ['id' => $c['id']])) ?>"><?= e($c['titel']) ?></a></td>
          <td class="text-leise"><?= e(Crm::kontaktName($c)) ?></td>
          <td><span class="badge <?= $c['phase'] === 'gewonnen' ? 'badge-plus' : ($c['phase'] === 'verloren' ? 'badge-minus' : '') ?>"><?= e(Crm::PHASEN[$c['phase']][0]) ?></span></td>
          <td class="zahl"><?= geldDb($c['wert']) ?></td>
          <td class="whitespace-nowrap"><?= datumDe($c['projektstart_am']) ?: '–' ?></td>
          <td class="whitespace-nowrap"><?= datumDe($c['erwartet_am']) ?: '–' ?></td>
          <td><?= $c['naechster_schritt_am'] ? '<span class="text-leise">' . datumDe($c['naechster_schritt_am']) . '</span> ' : '' ?><?= e($c['naechster_schritt']) ?></td>
          <td class="text-leise"><?= e((string)$c['verantwortlich']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>
<?php endif;
require __DIR__ . '/../includes/fuss.php';
