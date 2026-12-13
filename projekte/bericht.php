<?php
// Portfoliobericht (aus hsc-ppm) für Druck und PDF: Kennzahlen, Diagramme, Roadmap, Meilensteine, Risiken,
// Ressourcen und Projektsteckbriefe. PDF über den Druckdialog des Browsers („Als PDF speichern“).
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/ppm.php';
$ich = anmeldungPflicht();
$umfang = ($_GET['umfang'] ?? '') === 'alle' ? 'alle' : 'laufend';
$portfolio = new Portfolio(db(), $ich['org_id'], $umfang);
$projekte = $portfolio->projekte();
$org = $ich['org'];
$istBericht = true;

$titel = 'Portfoliobericht';
$app = 'projekte';
$unterNav = ppmUnterNav();
$unter = 'bericht';
$zusatzSkripte = $projekte === [] ? [] : ['js/vendor/chart.umd.js', 'js/vendor/chartjs-adapter-date-fns.bundle.min.js', 'js/portfolio.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<div data-bericht>
<div class="mb-6 flex flex-wrap items-center gap-3 nicht-drucken">
  <button type="button" class="btn btn-primaer" data-drucken<?= $projekte === [] ? ' disabled' : '' ?>>PDF erstellen</button>
  <span class="text-sm text-leise">Im Druckdialog als Ziel „Als PDF speichern“ wählen.</span>
  <div class="ml-auto inline-flex rounded-md border border-linie bg-flaeche p-0.5 text-sm" role="group" aria-label="Umfang">
    <a class="rounded px-3 py-1 no-underline <?= $umfang === 'laufend' ? 'bg-primaer text-primaer-text' : 'text-tinte hover:bg-papier' ?>" href="<?= e(url('projekte/bericht.php')) ?>">Laufende</a>
    <a class="rounded px-3 py-1 no-underline <?= $umfang === 'alle' ? 'bg-primaer text-primaer-text' : 'text-tinte hover:bg-papier' ?>" href="<?= e(url('projekte/bericht.php', ['umfang' => 'alle'])) ?>">Alle</a>
  </div>
</div>

<div class="mb-6 flex items-center justify-between gap-4 border-b-2 border-primaer pb-4">
  <div>
    <p class="text-xs font-medium uppercase tracking-wide text-leise"><?= e($org['name']) ?> · Projekt- und Portfoliomanagement</p>
    <p class="mt-1 font-kopf text-xl font-semibold text-tinte">Portfoliobericht <?= $umfang === 'alle' ? '(alle Projekte)' : '(laufende Projekte)' ?></p>
    <p class="mt-0.5 text-sm text-leise">Stand <?= date('d.m.Y') ?> · erstellt am <?= date('d.m.Y, H:i') ?> Uhr</p>
  </div>
  <?php if (Logo::pfad($org['logo_datei']) !== null): ?><img src="<?= e(url('logo.php')) ?>" alt="Logo <?= e($org['name']) ?>" class="h-14 max-w-40 object-contain"><?php endif; ?>
</div>

<?php if ($projekte === []): ?>
  <div class="leer">Keine Projekte im gewählten Umfang. <a class="text-akzent-lesbar underline" href="<?= e(url('projekte/bearbeiten.php')) ?>">Neues Projekt anlegen</a></div>
<?php else: ?>
  <?php require __DIR__ . '/../includes/portfolio-inhalt.php'; ?>

  <section class="karte seitenumbruch mt-6">
    <div class="karte-kopf"><h2 class="karte-titel">Projektsteckbriefe</h2><span class="text-xs text-leise"><?= count($projekte) ?> Projekte</span></div>
    <div class="overflow-x-auto">
      <table class="tabelle">
        <thead><tr><th>Projekt</th><th>Geschäftsfeld / Leitung</th><th>Laufzeit</th><th class="zahl">Budget Plan / Ist</th><th>Fortschritt</th><th>Ampel</th></tr></thead>
        <tbody>
        <?php foreach ($projekte as $p): ?>
          <tr>
            <td><span class="font-semibold text-tinte"><?= e((string)$p['kuerzel']) ?></span><div class="text-xs text-leise"><?= e($p['name']) ?></div></td>
            <td class="text-xs"><?= e((string)($p['bereich'] ?? '')) ?: '–' ?><div class="text-leise"><?= e((string)($p['leitung'] ?? '')) ?: '–' ?> · <?= e(Projekte::PROJEKTARTEN[$p['projektart']]) ?><?= (string)$p['foerdergeber'] !== '' ? ' · ' . e($p['foerdergeber']) : '' ?></div></td>
            <td class="whitespace-nowrap text-xs"><?= datumDe($p['start']) ?: 'offen' ?> –<br><?= datumDe($p['ende']) ?: 'offen' ?></td>
            <td class="zahl whitespace-nowrap text-xs"><?= euroGanz($p['budget_cent']) ?><div class="text-leise"><?= euroGanz($p['ist_cent']) ?></div></td>
            <td class="whitespace-nowrap"><?= fortschrittBalken((int)$p['fortschritt'], 'w-16') ?></td>
            <td><?= ampelBadge($p['ampel_gesamt']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
