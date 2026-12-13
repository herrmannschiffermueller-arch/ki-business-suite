<?php
declare(strict_types=1);
// App „Archiv“: Liste aller archivierten Dateien der Organisation mit Suche und Filtern.
require __DIR__ . '/_archiv.php';

$filter = Archiv::filterAusRequest($_GET);
$ergebnis = $archiv->suchen($filter, $mitPersonal, $filter['seite']);
$seiten = max(1, (int)ceil($ergebnis['gesamt'] / Archiv::PRO_SEITE));
$zahlen = $archiv->kennzahlen($mitPersonal);
$parameter = array_filter($filter, fn($v, $k) => $k !== 'seite' && $v !== '', ARRAY_FILTER_USE_BOTH);
$gefiltert = $parameter !== [];

$titel = 'Archiv';
$unter = 'liste';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('archiv/hochladen.php')) . '">Datei hochladen</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte mb-5 grid gap-px overflow-hidden bg-linie sm:grid-cols-2 lg:grid-cols-4">
  <div class="bg-flaeche p-5">
    <p class="text-sm text-leise">Archivierte Dateien</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= $zahlen['aktiv'] ?></p>
    <p class="mt-1 text-xs text-leise">zusammen <?= e(Archiv::groesseText($zahlen['bytes'])) ?>, verschlüsselt</p>
  </div>
  <a class="block bg-flaeche p-5 no-underline hover:bg-papier" href="<?= e(url('archiv/index.php', ['status' => 'entfernt'])) ?>">
    <p class="text-sm text-leise">In der Quelle entfernt</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= $zahlen['entfernt'] ?></p>
    <p class="mt-1 text-xs text-leise">die Kopie im Archiv bleibt</p>
  </a>
  <a class="block bg-flaeche p-5 no-underline hover:bg-papier" href="<?= e(url('archiv/index.php', ['status' => 'frei'])) ?>">
    <p class="text-sm text-leise">Frei zur Vernichtung</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight <?= $zahlen['frei'] > 0 ? 'text-warn' : 'text-tinte' ?>"><?= $zahlen['frei'] ?></p>
    <p class="mt-1 text-xs text-leise">Aufbewahrungsfrist abgelaufen</p>
  </a>
  <div class="bg-flaeche p-5">
    <p class="text-sm text-leise">Aufbewahrung</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte">GoBD</p>
    <p class="mt-1 text-xs text-leise">unveränderlich, jede Aktion protokolliert</p>
  </div>
</section>

<form method="get" class="karte mb-5 flex flex-wrap items-end gap-3 p-4">
  <div class="min-w-56 flex-1"><label class="label" for="q">Suche</label>
    <input class="input" type="search" id="q" name="q" value="<?= e($filter['q']) ?>" placeholder="Dateiname, Archivnummer, Schlagwort …"></div>
  <div><label class="label" for="quelle">Quelle</label>
    <select class="select w-40" id="quelle" name="quelle"><?= optionen(['' => 'Alle'] + Archiv::QUELLEN, $filter['quelle']) ?></select></div>
  <div><label class="label" for="dokumentart">Dokumentart</label>
    <select class="select w-52" id="dokumentart" name="dokumentart"><?= optionen(['' => 'Alle'] + array_map(fn($a) => $a['name'], Archiv::DOKUMENTARTEN), $filter['dokumentart']) ?></select></div>
  <div><label class="label" for="status">Status</label>
    <select class="select w-48" id="status" name="status"><?= optionen(['' => 'Alle', 'aktiv' => 'Aktiv', 'entfernt' => 'In Quelle entfernt', 'frei' => 'Frei zur Vernichtung', 'vernichtet' => 'Vernichtet'], $filter['status']) ?></select></div>
  <div><label class="label" for="von">Abgelegt von</label><input class="input w-40" type="date" id="von" name="von" value="<?= e($filter['von']) ?>"></div>
  <div><label class="label" for="bis">bis</label><input class="input w-40" type="date" id="bis" name="bis" value="<?= e($filter['bis']) ?>"></div>
  <?php if ($filter['bezug'] !== ''): ?><input type="hidden" name="bezug" value="<?= e($filter['bezug']) ?>"><?php endif; ?>
  <button class="btn btn-rand">Suchen</button>
  <?php if ($gefiltert): ?><a class="btn btn-geist" href="<?= e(url('archiv/index.php')) ?>">Zurücksetzen</a><?php endif; ?>
</form>

<?php if ($filter['bezug'] !== '' && preg_match('/^([a-z_]+)-(\d+)$/', $filter['bezug'], $bz)): ?>
  <div class="hinweis hinweis-info mb-4 flex flex-wrap items-center justify-between gap-3">
    <span>Dateien zu <?= e((Archiv::BEZUG_TYPEN[$bz[1]] ?? $bz[1]) . ' #' . $bz[2]) ?></span>
    <a class="btn btn-rand btn-klein" href="<?= e(url('archiv/hochladen.php', ['bezug_typ' => $bz[1], 'bezug_id' => $bz[2]])) ?>">Beleg hinzufügen</a>
  </div>
<?php endif; ?>

<p class="mb-3 text-sm text-leise"><?= $ergebnis['gesamt'] ?> <?= $ergebnis['gesamt'] === 1 ? 'Eintrag' : 'Einträge' ?></p>
<section class="karte">
  <?php if ($ergebnis['eintraege'] === []): ?>
    <div class="p-5"><div class="leer"><?= $gefiltert
        ? ($filter['q'] !== '' ? 'Nichts zu „' . e($filter['q']) . '“ gefunden.' : 'Für diese Auswahl gibt es keine archivierten Dateien.')
        : 'Noch keine Dateien im Archiv. Belege aus der FIBU, gestellte Rechnungen, Personaldokumente und Importdateien landen hier automatisch; eigene Unterlagen ladet ihr mit „Datei hochladen“ hoch.' ?></div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Datei</th><th>Quelle</th><th>Bezug</th><th>Dokumentart</th><th>Abgelegt</th><th>Aufbewahren bis</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($ergebnis['eintraege'] as $eintrag):
          $link = url('archiv/eintrag.php', ['id' => $eintrag['id']]);
          $bezug = archivBezug($eintrag, $istAdmin);
          [$statusText, $statusKlasse] = archivStatus($eintrag); ?>
        <tr data-href="<?= e($link) ?>" class="cursor-pointer">
          <td class="min-w-56"><a class="font-medium text-tinte no-underline hover:underline" href="<?= e($link) ?>"><?= e($eintrag['dateiname']) ?></a>
            <span class="block text-xs text-leise"><?= e($eintrag['archivnummer']) ?> · <?= e(Archiv::groesseText((int)$eintrag['groesse'])) ?></span></td>
          <td><?= e(Archiv::QUELLEN[$eintrag['quelle']] ?? $eintrag['quelle']) ?></td>
          <td class="whitespace-nowrap"><?php if ($bezug === null): ?><span class="text-leise">–</span><?php elseif ($bezug['url'] === null): ?><?= e($bezug['text']) ?><?php else: ?><a href="<?= e($bezug['url']) ?>"><?= e($bezug['text']) ?></a><?php endif; ?></td>
          <td><?= e(Archiv::DOKUMENTARTEN[$eintrag['dokumentart']]['name'] ?? $eintrag['dokumentart']) ?></td>
          <td class="whitespace-nowrap tabular-nums"><?= e(archivZeit($eintrag['angelegt_am'])) ?></td>
          <td class="whitespace-nowrap tabular-nums"><?= e(datumDe($eintrag['aufbewahren_bis'])) ?></td>
          <td><span class="badge <?= $statusKlasse ?>"><?= e($statusText) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php if ($seiten > 1): ?>
  <nav class="mt-4 flex flex-wrap gap-2 text-sm" aria-label="Seiten">
    <?php for ($s = 1; $s <= $seiten; $s++): ?>
      <a class="btn btn-klein <?= $s === $filter['seite'] ? 'btn-primaer' : 'btn-rand' ?>" href="<?= e(url('archiv/index.php', $parameter + ($s > 1 ? ['seite' => $s] : []))) ?>"<?= $s === $filter['seite'] ? ' aria-current="page"' : '' ?>><?= $s ?></a>
    <?php endfor; ?>
  </nav>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
