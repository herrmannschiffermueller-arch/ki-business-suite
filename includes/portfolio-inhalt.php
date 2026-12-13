<?php
declare(strict_types=1);

/**
 * Gemeinsamer Portfolio-Inhalt für Dashboard (projekte/index.php) und Portfoliobericht (projekte/bericht.php),
 * übernommen aus hsc-ppm. Erwartet $portfolio (Portfolio) und optional $istBericht (bool).
 */
$istBericht = $istBericht ?? false;
$kpis = $portfolio->kpis();
$matrix = $portfolio->ampelMatrix();
$anstehend = $portfolio->anstehendeMeilensteine(60);
$topRisiken = $portfolio->topRisiken(5);
$daten = $portfolio->diagrammDaten();
$auslastung = $daten['ressourcen'];
$anzahl = max(1, count($daten['budget']));
$link = fn(int $id, string $anker = '') => $istBericht ? '' : ' href="' . e(url('projekte/ansehen.php', ['id' => $id])) . ($anker !== '' ? '#' . $anker : '') . '"';
$kacheln = [
    ['Aktive Projekte', (string)$kpis['aktiv'], 'von ' . $kpis['projekte'] . ($portfolio->umfang() === 'alle' ? ' im Portfolio' : ' laufenden')],
    ['Gesamtbudget', euroGanz($kpis['budget_plan']), 'Plan über alle Projekte'],
    ['Budgetausschöpfung', number_format($kpis['ausschoepfung'], 1, ',', '.') . ' %', euroGanz($kpis['budget_ist']) . ' Ist (Aufwand + Kosten)'],
    ['Projekte rot / gelb', $kpis['rot'] . ' / ' . $kpis['gelb'], $kpis['gruen'] . ' im grünen Bereich'],
    ['Überfällige Meilensteine', (string)$kpis['meilensteine_ueberfaellig'], $kpis['risiken_offen'] . ' offene ' . ($kpis['risiken_offen'] === 1 ? 'Risiko' : 'Risiken')],
];
?>
<section class="grid grid-cols-2 gap-4 lg:grid-cols-5" aria-label="Kennzahlen">
  <?php foreach ($kacheln as $i => [$bez, $wert, $hinweis]): ?>
    <div class="karte p-4<?= $i === 4 ? ' col-span-2 lg:col-span-1' : '' ?>">
      <p class="text-xs font-medium text-leise"><?= e($bez) ?></p>
      <p class="mt-1.5 font-kopf text-2xl font-semibold tabular-nums <?= ($i === 3 && $kpis['rot'] > 0) || ($i === 4 && $kpis['meilensteine_ueberfaellig'] > 0) ? 'text-minus' : 'text-tinte' ?>"><?= e($wert) ?></p>
      <p class="mt-0.5 text-xs text-leise"><?= e($hinweis) ?></p>
    </div>
  <?php endforeach; ?>
</section>

<section class="karte mt-6">
  <div class="karte-kopf"><h2 class="karte-titel">Ampel-Matrix</h2><span class="text-xs text-leise">sortiert nach Gesamtstatus</span></div>
  <div class="overflow-x-auto">
    <table class="tabelle">
      <thead><tr><th>Projekt</th><th>Geschäftsfeld</th><th>Phase</th><th>Fortschritt</th><?php foreach (Projekte::AMPEL_FELDER as $bez): ?><th><?= e($bez) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($matrix as $p): ?>
        <tr>
          <td><a class="font-semibold text-tinte"<?= $link((int)$p['id']) ?>><?= e((string)$p['kuerzel']) ?></a><div class="text-xs text-leise"><?= e($p['name']) ?></div></td>
          <td><?= e((string)($p['bereich'] ?? '')) ?: '<span class="text-leise">–</span>' ?></td>
          <td class="whitespace-nowrap"><?= e(Projekte::PHASEN[$p['phase']]) ?></td>
          <td class="whitespace-nowrap"><?= fortschrittBalken((int)$p['fortschritt']) ?></td>
          <?php foreach (array_keys(Projekte::AMPEL_FELDER) as $f): ?><td><?= ampelBadge($p[$f]) ?></td><?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<div class="mt-6 grid gap-6 lg:grid-cols-2">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Budget Plan und Ist</h2><span class="text-xs text-leise">Ist = Zeitaufwand + Sach- und Fremdkosten</span></div>
    <div class="relative px-4 py-3" style="height: <?= 80 + 30 * $anzahl ?>px">
      <canvas data-diagramm="budget" role="img" aria-label="Balkendiagramm: Plan- und Ist-Kosten je Projekt"></canvas>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Portfolio-Matrix</h2><span class="text-xs text-leise">Größe = Budget, Farbe = Gesamtampel</span></div>
    <div class="relative px-4 py-3" style="height: <?= max(320, 80 + 30 * $anzahl) ?>px">
      <canvas data-diagramm="blasen" role="img" aria-label="Blasendiagramm: Risiko gegen strategische Bedeutung"></canvas>
    </div>
  </section>
</div>

<div class="mt-6 grid gap-6 lg:grid-cols-2">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Budget nach Geschäftsfeld</h2></div>
    <?php if ($daten['bereich'] === []): ?>
      <p class="px-5 py-4 text-sm text-leise">Noch keine Budgets erfasst.</p>
    <?php else: ?>
      <div class="relative px-4 py-3" style="height: 320px"><canvas data-diagramm="bereich" role="img" aria-label="Ringdiagramm: Budget nach Geschäftsfeld"></canvas></div>
    <?php endif; ?>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Projekte nach Projektart</h2></div>
    <div class="relative px-4 py-3" style="height: 320px"><canvas data-diagramm="art" role="img" aria-label="Ringdiagramm: Projekte nach Projektart"></canvas></div>
  </section>
</div>

<section class="karte seitenumbruch mt-6">
  <div class="karte-kopf"><h2 class="karte-titel">Roadmap</h2><span class="text-xs text-leise">Laufzeiten, Meilensteine (◆, rot = überfällig) und heute</span></div>
  <?php if ($daten['roadmap'] === []): ?>
    <p class="px-5 py-4 text-sm text-leise">Die Roadmap zeigt Projekte mit Start- und Enddatum.</p>
  <?php else: ?>
    <div class="relative px-4 py-3" style="height: <?= 90 + 36 * count($daten['roadmap']) ?>px">
      <canvas data-diagramm="roadmap" role="img" aria-label="Roadmap der Projekte mit Meilensteinen"></canvas>
    </div>
  <?php endif; ?>
</section>

<div class="mt-6 grid gap-6 lg:grid-cols-2">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Anstehende Meilensteine</h2><span class="text-xs text-leise">nächste 60 Tage und überfällige</span></div>
    <?php if ($anstehend === []): ?>
      <p class="px-5 py-4 text-sm text-leise">Keine offenen Meilensteine im Zeitraum.</p>
    <?php else: ?>
      <ul class="divide-y divide-linie">
        <?php foreach ($anstehend as $m): ?>
          <li class="flex items-baseline gap-3 px-5 py-2.5 text-sm">
            <span class="w-24 shrink-0 font-medium tabular-nums <?= $m['ueberfaellig'] ? 'text-minus' : 'text-tinte' ?>"><?= datumDe($m['plan_datum']) ?></span>
            <span class="min-w-0 flex-1"><a class="badge no-underline"<?= $link((int)$m['projekt_id'], 'meilensteine') ?>><?= e((string)$m['kuerzel']) ?></a> <?= e($m['titel']) ?></span>
            <?php if ($m['ueberfaellig']): ?><span class="badge badge-minus">überfällig</span><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Top-5-Risiken</h2><span class="text-xs text-leise">offene Risiken nach Score</span></div>
    <?php if ($topRisiken === []): ?>
      <p class="px-5 py-4 text-sm text-leise">Keine offenen Risiken.</p>
    <?php else: ?>
      <ul class="divide-y divide-linie">
        <?php foreach ($topRisiken as $r): ?>
          <li class="flex items-start gap-3 px-5 py-2.5 text-sm">
            <span class="shrink-0"><?= risikoBadge($r['score']) ?></span>
            <span class="min-w-0 flex-1"><a class="badge no-underline"<?= $link((int)$r['projekt_id'], 'risiken') ?>><?= e((string)$r['kuerzel']) ?></a> <span class="font-medium text-tinte"><?= e($r['titel']) ?></span>
              <?php if ((string)$r['massnahme'] !== ''): ?><span class="mt-0.5 block text-xs text-leise">Maßnahme: <?= e($r['massnahme']) ?></span><?php endif; ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>

<section class="karte mt-6">
  <div class="karte-kopf"><h2 class="karte-titel">Ressourcenauslastung</h2><span class="text-xs text-leise">FTE-Bedarf je Quartal gegen die Kapazität (<?= number_format($auslastung['kapazitaet_gesamt'], 1, ',', '.') ?> FTE)</span></div>
  <?php if ($auslastung['quartale'] === []): ?>
    <p class="px-5 py-4 text-sm text-leise">Noch kein Personalbedarf geplant. Lege <?= $istBericht ? 'Geschäftsfelder' : '<a class="text-akzent-lesbar underline" href="' . e(url('projekte/bereiche.php')) . '">Geschäftsfelder</a>' ?> mit ihrer Kapazität an und plane in den Projekten unter „Ressourcen“ die FTE je Quartal.</p>
  <?php else: ?>
    <div class="relative px-4 py-3" style="height: 320px"><canvas data-diagramm="ressourcen" role="img" aria-label="Gestapeltes Balkendiagramm: FTE-Bedarf je Quartal und Geschäftsfeld"></canvas></div>
    <?php if ($auslastung['ueberlastungen'] === []): ?>
      <p class="border-t border-linie px-5 py-3 text-sm text-leise">Kein Geschäftsfeld ist überlastet.</p>
    <?php else: ?>
      <div class="overflow-x-auto border-t border-linie">
        <table class="tabelle">
          <thead><tr><th>Überlastung</th><th>Quartal</th><th class="zahl">Bedarf</th><th class="zahl">Kapazität</th><th class="zahl">Differenz</th></tr></thead>
          <tbody>
          <?php foreach ($auslastung['ueberlastungen'] as $u): ?>
            <tr><td class="font-medium"><?= e($u['bereich']) ?></td><td><?= e($u['quartal']) ?></td>
              <td class="zahl"><?= number_format($u['bedarf'], 1, ',', '.') ?> FTE</td><td class="zahl"><?= number_format($u['kapazitaet'], 1, ',', '.') ?> FTE</td>
              <td class="zahl font-semibold text-minus">+<?= number_format($u['bedarf'] - $u['kapazitaet'], 1, ',', '.') ?> FTE</td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</section>

<script type="application/json" id="portfolio-daten"><?= jsonFuerSkript($daten) ?></script>
