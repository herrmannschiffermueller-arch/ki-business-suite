<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/controlling.php';
$ich = anmeldungPflicht();
$cp = new ControllingProjekt(db(), $ich['org_id']);
$jahr = ctlJahr();
$bis = ctlMonat($jahr);
$a = $cp->auslastung($ich['org'], $jahr, $bis);
$std = fn(?float $h) => $h === null ? '–' : number_format($h, 1, ',', '.');
if (isset($_GET['csv'])) {
    $zeilen = [];
    foreach ($a['zeilen'] as $z) {
        foreach ($z['monate'] as $m => $w) {
            $zeilen[] = [$z['name'], Ausgaben::MONAT[$m], number_format($w['stunden'], 2, ',', ''), $w['kapazitaet'] === null ? '' : number_format($w['kapazitaet'], 2, ',', '')];
        }
    }
    ctlCsv("auslastung-$jahr-bis-$bis", ['Person', 'Monat', 'Projektstunden', 'Kapazität (Stunden)'], $zeilen);
}

$titel = 'Auslastung';
$app = 'projektcontrolling';
$unterNav = ctlReiter($app, $ich['benutzer']['rolle'] === 'admin');
$unter = 'auslastung';
$kopfAktionen = ctlWahl($jahr, $bis, true);
require __DIR__ . '/../includes/kopf.php';
?>
<?php if (!$a['personal']): ?><p class="hinweis hinweis-info mb-5" role="note">Ohne Zugriff auf die Personal-App gibt es keine Kapazität; gezeigt werden nur die erfassten Stunden.</p><?php endif; ?>
<?php if ($a['zeilen'] === []): ?><div class="leer">Für diesen Zeitraum sind keine Projektzeiten erfasst.</div>
<?php else: ?>
<section class="karte">
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Person</th><?php for ($m = 1; $m <= $bis; $m++): ?><th class="zahl"><?= Diagramm::MONATE[$m - 1] ?></th><?php endfor; ?><th class="zahl">Stunden</th><th class="zahl">Auslastung</th><th class="zahl">Abrechenbar</th></tr></thead>
    <tbody><?php foreach ($a['zeilen'] as $z): ?>
      <tr><td class="text-tinte"><?= e($z['name']) ?></td>
        <?php foreach ($z['monate'] as $w): ?><td class="zahl"><?= $std($w['stunden']) ?><?php if ($w['kapazitaet'] !== null): ?><br><span class="text-xs text-leise">von <?= $std($w['kapazitaet']) ?></span><?php endif; ?></td><?php endforeach; ?>
        <td class="zahl"><?= $std($z['stunden']) ?></td><td class="zahl"><?= e(ctlProzent($z['auslastung'])) ?></td><td class="zahl"><?= e(ctlProzent($z['abrechenbar'])) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <div class="karte-inhalt"><p class="hilfe">Kapazität: Arbeitstage laut Personalstamm ohne Feiertage und genehmigte Abwesenheiten, nur für Mitarbeiter mit verknüpftem Benutzer. Auslastung zählt allein die erfassten Projektstunden; „abrechenbar“ ist deren Anteil in Kundenprojekten.</p></div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
