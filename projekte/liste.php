<?php
// Projektliste (aus hsc-ppm) mit Filtern, Suche und Sortierung; dazu agile Projekte und die eigenen offenen Aufgaben.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/ppm.php';
$ich = anmeldungPflicht();
$proj = new Projekte(db(), $ich['org_id']);
$bereiche = (new ProjektPlanung(db(), $ich['org_id']))->bereichAuswahl();

$status = (string)($_GET['status'] ?? 'laufend');
if (!isset(Projekte::STATUS[$status]) && !in_array($status, ['laufend', 'alle'], true)) {
    $status = 'laufend';
}
$suche = trim((string)($_GET['suche'] ?? ''));
$filter = [
    'bereich' => (int)($_GET['bereich'] ?? 0),
    'phase' => (string)($_GET['phase'] ?? ''),
    'ampel' => (string)($_GET['ampel'] ?? ''),
    'projektart' => (string)($_GET['projektart'] ?? ''),
    'sort' => isset(Projekte::SORTIERUNGEN[$_GET['sort'] ?? '']) ? (string)$_GET['sort'] : 'kuerzel',
    'richtung' => ($_GET['richtung'] ?? '') === 'desc' ? 'desc' : 'asc',
];
$liste = $proj->liste($status, $suche, null, $filter);
$agilAn = appAn('agil');
$agil = !$agilAn ? [] : (new AgilProjekte(db(), $ich['org_id']))->liste(['laufend' => false, 'abgeschlossen' => true][$status] ?? null, $suche);
$meine = $proj->aufgaben(null, $ich['benutzer_id'], true);
$gefiltert = $filter['bereich'] > 0 || $filter['phase'] !== '' || $filter['ampel'] !== '' || $filter['projektart'] !== '' || $suche !== '';

$sortLink = function (string $spalte, string $text) use ($filter): string {
    $neu = $filter['sort'] === $spalte && $filter['richtung'] === 'asc' ? 'desc' : 'asc';
    $pfeil = $filter['sort'] === $spalte ? ($filter['richtung'] === 'asc' ? ' ↑' : ' ↓') : '';
    $q = array_merge($_GET, ['sort' => $spalte, 'richtung' => $neu]);
    return '<a class="text-inherit no-underline hover:text-tinte" href="' . e(url('projekte/liste.php', $q)) . '"' . ($pfeil !== '' ? ' aria-sort="' . ($filter['richtung'] === 'asc' ? 'ascending' : 'descending') . '"' : '') . '>' . e($text . $pfeil) . '</a>';
};

$titel = 'Projekte';
$app = 'projekte';
$unterNav = ppmUnterNav();
$unter = 'liste';
$kopfAktionen = ppmKopfAktionen();
require __DIR__ . '/../includes/kopf.php';
?>
<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_320px]">
  <div class="min-w-0">
    <form method="get" class="karte mb-5 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-6">
      <input type="hidden" name="sort" value="<?= e($filter['sort']) ?>"><input type="hidden" name="richtung" value="<?= e($filter['richtung']) ?>">
      <div class="lg:col-span-2"><label class="label" for="suche">Suche</label><input class="input" type="search" id="suche" name="suche" value="<?= e($suche) ?>" placeholder="Kürzel, Name, Kunde, Leitung"></div>
      <div><label class="label" for="f-status">Status</label><select class="select" id="f-status" name="status"><?= optionen(['laufend' => 'Laufend', 'alle' => 'Alle'] + Projekte::STATUS, $status) ?></select></div>
      <div><label class="label" for="f-bereich">Geschäftsfeld</label><select class="select" id="f-bereich" name="bereich"><option value="">Alle</option><?= optionen($bereiche, $filter['bereich'] ?: '') ?></select></div>
      <div><label class="label" for="f-phase">Phase</label><select class="select" id="f-phase" name="phase"><option value="">Alle</option><?= optionen(Projekte::PHASEN, $filter['phase']) ?></select></div>
      <div><label class="label" for="f-ampel">Ampel</label><select class="select" id="f-ampel" name="ampel"><option value="">Alle</option><?= optionen(Projekte::AMPELN, $filter['ampel']) ?></select></div>
      <div class="flex flex-wrap items-end gap-2 sm:col-span-2 lg:col-span-6">
        <button class="btn btn-primaer">Filtern</button>
        <?php if ($gefiltert || $status !== 'laufend'): ?><a class="btn btn-rand" href="<?= e(url('projekte/liste.php')) ?>">Zurücksetzen</a><?php endif; ?>
        <span class="ml-auto text-sm text-leise"><?= count($liste) === 1 ? '1 Projekt' : count($liste) . ' Projekte' ?></span>
      </div>
    </form>

    <?php if ($liste === []): ?>
      <div class="leer"><?= $gefiltert ? 'Keine Projekte zu diesem Filter.' : 'Keine Projekte.' ?> <a class="text-akzent-lesbar underline" href="<?= e(url('projekte/bearbeiten.php')) ?>">Neues Projekt anlegen</a></div>
    <?php else: ?>
      <div class="karte overflow-x-auto">
        <table class="tabelle">
          <thead><tr>
            <th><?= $sortLink('kuerzel', 'Kürzel') ?></th><th><?= $sortLink('name', 'Projekt') ?></th><th><?= $sortLink('bereich', 'Geschäftsfeld') ?></th>
            <th>Leitung</th><th><?= $sortLink('phase', 'Phase') ?></th><th><?= $sortLink('ende', 'Laufzeit') ?></th>
            <th class="zahl"><?= $sortLink('budget', 'Budget Plan / Ist') ?></th><th><?= $sortLink('fortschritt', 'Fortschritt') ?></th><th><?= $sortLink('ampel', 'Ampel') ?></th>
          </tr></thead>
          <tbody>
          <?php foreach ($liste as $p): $ueber = $p['budget_cent'] > 0 && $p['ist_cent'] > $p['budget_cent']; ?>
            <tr>
              <td class="whitespace-nowrap"><a class="font-semibold text-tinte" href="<?= e(url('projekte/ansehen.php', ['id' => $p['id']])) ?>"><?= e((string)$p['kuerzel']) ?></a></td>
              <td class="min-w-[14rem]"><a class="text-tinte no-underline hover:underline" href="<?= e(url('projekte/ansehen.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a>
                <div class="text-xs text-leise"><?= e($p['kunde'] ?: Projekte::PROJEKTARTEN[$p['projektart']]) ?><?= $p['status'] !== 'aktiv' ? ' · ' . e(Projekte::STATUS[$p['status']]) : '' ?></div></td>
              <td><?= e((string)($p['bereich'] ?? '')) ?: '<span class="text-leise">–</span>' ?></td>
              <td class="whitespace-nowrap"><?= e((string)($p['leitung'] ?? '')) ?: '<span class="text-leise">–</span>' ?></td>
              <td class="whitespace-nowrap"><?= e(Projekte::PHASEN[$p['phase']]) ?></td>
              <td class="whitespace-nowrap text-xs"><?php if (!$p['start'] && !$p['ende']): ?><span class="text-leise">offen</span><?php else: ?><?= datumDe($p['start']) ?: 'offen' ?> –<br><span class="<?= $p['ende'] && $p['ende'] < date('Y-m-d') && $p['status'] !== 'abgeschlossen' ? 'font-medium text-minus' : '' ?>"><?= datumDe($p['ende']) ?: 'offen' ?></span><?php endif; ?></td>
              <td class="zahl whitespace-nowrap"><?= $p['budget_cent'] > 0 ? euroGanz($p['budget_cent']) : '–' ?><div class="text-xs <?= $ueber ? 'font-medium text-minus' : 'text-leise' ?>"><?= euroGanz($p['ist_cent']) ?><?= $p['budget_cent'] > 0 ? ' · ' . ausschoepfung($p['ist_cent'], $p['budget_cent']) . ' %' : '' ?></div></td>
              <td class="whitespace-nowrap"><?= fortschrittBalken((int)$p['fortschritt'], 'w-16') ?></td>
              <td><?= ampelBadge($p['ampel_gesamt']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <?php if ($agil !== []): $tonAgil = ['scrum' => 'badge-blau', 'nexus' => 'badge-wein', 'kanban' => 'badge-gruen']; ?>
      <h2 class="mb-3 mt-8 text-lg font-semibold">Agile Projekte</h2>
      <div class="grid gap-4 md:grid-cols-2">
        <?php foreach ($agil as $p):
            $k = $p['kennzahlen'];
            [$fertig, $gesamt, $einheit] = $p['typ'] === 'kanban' ? [$k['karten'] - $k['kartenOffen'], $k['karten'], 'Karten'] : [$k['storiesFertig'], $k['stories'], 'Stories'];
            $anteil = $gesamt > 0 ? (int)round($fertig / $gesamt * 100) : 0; ?>
          <a href="<?= e(url('projekte/agil/index.php')) ?>#p=<?= (int)$p['id'] ?>" class="karte block p-5 text-inherit no-underline transition hover:border-akzent/60">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0"><h3 class="truncate font-kopf text-lg font-semibold text-tinte"><?= e($p['name']) ?></h3><p class="truncate text-sm text-leise"><?= e($k['vision'] ?: 'Agiles Projekt') ?></p></div>
              <span class="flex shrink-0 flex-col items-end gap-1"><span class="badge <?= $tonAgil[$p['typ']] ?? '' ?>"><?= e(AgilProjekte::TYPEN[$p['typ']] ?? $p['typ']) ?></span><?php if ($p['archiviert']): ?><span class="badge">Archiviert</span><?php endif; ?></span>
            </div>
            <div class="mt-4 flex justify-between text-xs text-leise"><span><?= $fertig ?> von <?= $gesamt ?> <?= $einheit ?> erledigt</span><span><?= $anteil ?> %</span></div>
            <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-papier" role="progressbar" aria-valuenow="<?= $anteil ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Fortschritt"><div class="h-full rounded-full bg-akzent" style="width:<?= $anteil ?>%"></div></div>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Meine offenen Aufgaben</h2><span class="text-xs text-leise"><?= count($meine) ?></span></div>
    <ul class="divide-y divide-linie">
      <?php if ($meine === []): ?><li class="px-5 py-4 text-sm text-leise">Nichts zu tun.</li><?php endif; ?>
      <?php foreach (array_slice($meine, 0, 12) as $a): ?>
        <li class="px-5 py-3 text-sm">
          <a class="font-medium text-tinte" href="<?= e(url('projekte/ansehen.php', ['id' => $a['projekt_id']])) ?>#aufgabe-<?= (int)$a['id'] ?>"><?= e($a['titel']) ?></a>
          <p class="text-xs text-leise"><?= e($a['projekt']) ?><?= $a['faellig_am'] ? ' · fällig ' . datumDe($a['faellig_am']) : '' ?><?= $a['prioritaet'] === 'hoch' ? ' · hohe Priorität' : '' ?></p>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
