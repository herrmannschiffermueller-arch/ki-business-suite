<?php
// Geschäftsfelder der Organisation (aus hsc-ppm) mit ihrer Kapazität in FTE – Grundlage für Ressourcenplanung und Budgetverteilung.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/ppm.php';
$ich = anmeldungPflicht();
$plan = new ProjektPlanung(db(), $ich['org_id']);

$bearbeiten = (int)($_GET['id'] ?? 0);
$w = ['name' => '', 'kapazitaet_fte' => ''];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    $bid = (int)($_POST['bereich_id'] ?? 0);
    try {
        if (($_POST['aktion'] ?? '') === 'loeschen') {
            $b = $plan->bereich($bid) ?? throw new EingabeFehler('Geschäftsfeld nicht gefunden.');
            $plan->bereichLoeschen($bid);
            flash('Geschäftsfeld „' . $b['name'] . '“ gelöscht.');
            umleiten('projekte/bereiche.php');
        }
        $plan->bereichSpeichern($bid > 0 ? $bid : null, (string)($_POST['name'] ?? ''), (string)($_POST['kapazitaet_fte'] ?? ''));
        flash($bid > 0 ? 'Geschäftsfeld gespeichert.' : 'Geschäftsfeld angelegt.');
        umleiten('projekte/bereiche.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
        $bearbeiten = $bid;
        $w = ['name' => (string)($_POST['name'] ?? ''), 'kapazitaet_fte' => (string)($_POST['kapazitaet_fte'] ?? '')];
    }
}
$bereiche = $plan->bereiche();
if ($bearbeiten > 0 && $fehler === '') {
    foreach ($bereiche as $b) {
        if ((int)$b['id'] === $bearbeiten) {
            $w = ['name' => $b['name'], 'kapazitaet_fte' => str_replace('.', ',', (string)(float)$b['kapazitaet_fte'])];
        }
    }
}
$summe = array_sum(array_map(fn($b) => (float)$b['kapazitaet_fte'], $bereiche));

$titel = 'Geschäftsfelder';
$app = 'projekte';
$unterNav = ppmUnterNav();
$unter = 'bereiche';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_360px]">
  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Geschäftsfelder</h2><span class="text-xs text-leise">Kapazität gesamt <?= number_format($summe, 1, ',', '.') ?> FTE</span></div>
    <?php if ($bereiche === []): ?>
      <p class="px-5 py-4 text-sm text-leise">Noch keine Geschäftsfelder. Lege rechts die Bereiche an, in denen eure Projekte laufen (z. B. Beratung, Entwicklung, Vertrieb), und tragt ein, wie viele Vollzeitkräfte (FTE) dort für Projekte zur Verfügung stehen.</p>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Name</th><th class="zahl">Kapazität</th><th class="zahl">Projekte</th><th><span class="sr-only">Aktionen</span></th></tr></thead>
        <tbody>
        <?php foreach ($bereiche as $b): ?>
          <tr<?= $bearbeiten === (int)$b['id'] ? ' class="bg-akzent-hauch/40"' : '' ?>>
            <td class="font-medium text-tinte"><?= e($b['name']) ?></td>
            <td class="zahl"><?= number_format((float)$b['kapazitaet_fte'], 1, ',', '.') ?> FTE</td>
            <td class="zahl"><?= (int)$b['projekte'] > 0 ? '<a href="' . e(url('projekte/liste.php', ['status' => 'alle', 'bereich' => $b['id']])) . '">' . (int)$b['projekte'] . '</a>' : '0' ?></td>
            <td class="whitespace-nowrap py-1.5 text-right">
              <a class="btn btn-geist btn-klein" href="<?= e(url('projekte/bereiche.php', ['id' => $b['id']])) ?>">Bearbeiten</a>
              <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="aktion" value="loeschen"><input type="hidden" name="bereich_id" value="<?= (int)$b['id'] ?>">
                <button class="btn btn-geist btn-klein" data-bestaetigen="Geschäftsfeld „<?= e($b['name']) ?>“ löschen? Die geplanten Ressourcen dieses Geschäftsfelds werden mit gelöscht, die Projekte bleiben erhalten." aria-label="Geschäftsfeld löschen">×</button></form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <form method="post" class="karte self-start">
    <?= csrfFeld() ?><?php if ($bearbeiten > 0): ?><input type="hidden" name="bereich_id" value="<?= $bearbeiten ?>"><?php endif; ?>
    <div class="karte-kopf"><h2 class="karte-titel"><?= $bearbeiten > 0 ? 'Geschäftsfeld bearbeiten' : 'Neues Geschäftsfeld' ?></h2></div>
    <div class="karte-inhalt space-y-4">
      <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler" role="alert"><?= e($fehler) ?></div><?php endif; ?>
      <div><label class="label" for="name">Name *</label><input class="input" id="name" name="name" value="<?= e($w['name']) ?>" maxlength="100" required></div>
      <div><label class="label" for="kap">Kapazität (FTE)</label><input class="input" id="kap" name="kapazitaet_fte" value="<?= e($w['kapazitaet_fte']) ?>" inputmode="decimal" placeholder="z. B. 4,5"><p class="hilfe">Vollzeitkräfte, die in diesem Geschäftsfeld für Projekte verfügbar sind. Die Ressourcenauslastung zeigt Überlastungen je Quartal.</p></div>
    </div>
    <div class="flex justify-end gap-2 border-t border-linie px-5 py-4">
      <?php if ($bearbeiten > 0): ?><a class="btn btn-rand" href="<?= e(url('projekte/bereiche.php')) ?>">Abbrechen</a><?php endif; ?>
      <button class="btn btn-primaer"><?= $bearbeiten > 0 ? 'Speichern' : 'Anlegen' ?></button>
    </div>
  </form>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
