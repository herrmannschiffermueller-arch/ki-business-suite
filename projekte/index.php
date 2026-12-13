<?php
// Portfolio-Dashboard der Projekte-App (aus hsc-ppm): Kennzahlen, Ampel-Matrix, Budget, Portfolio-Matrix, Roadmap,
// Meilensteine, Risiken und Ressourcenauslastung über alle Projekte der Organisation.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/ppm.php';
$ich = anmeldungPflicht();
// Frühere Links auf die Projektliste (index.php?status=…) führen zur neuen Liste.
if (isset($_GET['status']) || isset($_GET['suche'])) {
    umleiten('projekte/liste.php', array_intersect_key($_GET, ['status' => 1, 'suche' => 1]));
}

$umfang = ($_GET['umfang'] ?? '') === 'alle' ? 'alle' : 'laufend';
$portfolio = new Portfolio(db(), $ich['org_id'], $umfang);
$gesamt = count((new Projekte(db(), $ich['org_id']))->liste());
$agilAn = appAn('agil');
$agil = $agilAn ? (new AgilProjekte(db(), $ich['org_id']))->liste(false, '') : [];

$titel = 'Projekte';
$app = 'projekte';
$unterNav = ppmUnterNav();
$unter = 'portfolio';
$kopfAktionen = ppmKopfAktionen();
$zusatzSkripte = $portfolio->projekte() === [] ? [] : ['js/vendor/chart.umd.js', 'js/vendor/chartjs-adapter-date-fns.bundle.min.js', 'js/portfolio.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($gesamt === 0): ?>
  <section class="karte mx-auto max-w-3xl">
    <div class="karte-inhalt">
      <h2 class="font-kopf text-xl font-semibold text-tinte">Projekt- und Portfoliomanagement</h2>
      <p class="mt-2 text-sm leading-relaxed text-text">Hier steuert ihr alle Projekte eurer Organisation: mit Kürzel, Geschäftsfeld, Projektleitung, Phase, Budget und Ampeln, dazu Meilensteine, Risiken, Personalbedarf je Quartal, Aufgaben und Zeiterfassung. Das Portfolio-Dashboard fasst alles in Kennzahlen, Roadmap und Diagrammen zusammen; der Portfoliobericht lässt sich als PDF speichern.</p>
      <ol class="mt-4 list-decimal space-y-1.5 pl-5 text-sm text-text">
        <li><a class="text-akzent-lesbar underline" href="<?= e(url('projekte/bereiche.php')) ?>">Geschäftsfelder anlegen</a> (z. B. Beratung, Entwicklung) und ihre Kapazität in FTE eintragen – optional, aber nötig für die Ressourcenplanung.</li>
        <li><a class="text-akzent-lesbar underline" href="<?= e(url('projekte/bearbeiten.php')) ?>">Das erste Projekt anlegen</a> mit Laufzeit, Budget und Bewertung.</li>
        <li>Im Projekt Meilensteine, Risiken und Ressourcen pflegen, Aufgaben verteilen und Zeiten erfassen.</li>
      </ol>
      <div class="mt-5 flex flex-wrap gap-2"><?= ppmKopfAktionen() ?></div>
    </div>
  </section>
<?php else: ?>
  <div class="mb-5 flex flex-wrap items-center justify-between gap-3 nicht-drucken">
    <p class="text-sm text-leise">Stand <?= date('d.m.Y') ?> · <?= $umfang === 'alle' ? 'alle Projekte' : 'laufende Projekte (ohne abgeschlossene)' ?></p>
    <div class="inline-flex rounded-md border border-linie bg-flaeche p-0.5 text-sm" role="group" aria-label="Umfang">
      <a class="rounded px-3 py-1 no-underline <?= $umfang === 'laufend' ? 'bg-primaer text-primaer-text' : 'text-tinte hover:bg-papier' ?>" href="<?= e(url('projekte/index.php')) ?>"<?= $umfang === 'laufend' ? ' aria-current="true"' : '' ?>>Laufende</a>
      <a class="rounded px-3 py-1 no-underline <?= $umfang === 'alle' ? 'bg-primaer text-primaer-text' : 'text-tinte hover:bg-papier' ?>" href="<?= e(url('projekte/index.php', ['umfang' => 'alle'])) ?>"<?= $umfang === 'alle' ? ' aria-current="true"' : '' ?>>Alle</a>
    </div>
  </div>
  <?php if ($portfolio->projekte() === []): ?>
    <div class="leer">Alle Projekte sind abgeschlossen. <a class="text-akzent-lesbar underline" href="<?= e(url('projekte/index.php', ['umfang' => 'alle'])) ?>">Alle Projekte anzeigen</a></div>
  <?php else: ?>
    <?php require __DIR__ . '/../includes/portfolio-inhalt.php'; ?>
  <?php endif; ?>
<?php endif; ?>

<?php if ($agil !== []): ?>
  <section class="karte mt-6">
    <div class="karte-kopf"><h2 class="karte-titel">Agile Projekte</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('projekte/agil/index.php')) ?>">Zur agilen Projektarbeit</a></div>
    <ul class="divide-y divide-linie">
      <?php foreach ($agil as $p): ?>
        <li class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
          <a class="font-medium text-tinte" href="<?= e(url('projekte/agil/index.php')) ?>#p=<?= (int)$p['id'] ?>"><?= e($p['name']) ?></a>
          <span class="badge"><?= e(AgilProjekte::TYPEN[$p['typ']] ?? $p['typ']) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
