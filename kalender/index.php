<?php
// Werkzeuge → Kalender: eigene und für die Organisation freigegebene Termine (Regeln in lib/Termine.php).
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$termine = new Termine(db(), $ich['org_id'], (int)$ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin');
$ansicht = in_array($_GET['ansicht'] ?? '', ['woche', 'tag'], true) ? $_GET['ansicht'] : 'monat';
$z = Termine::ansichtZeitraum($ansicht, is_string($_GET['datum'] ?? null) ? $_GET['datum'] : null);
$heute = date('Y-m-d');

// Vorkommen je Tag; mehrtägige stehen an jedem Tag
$tage = [];
for ($t = $z['von']; $t < $z['bis']; $t = $t->modify('+1 day')) {
    $tage[$t->format('Y-m-d')] = [];
}
foreach ($termine->zeitraum($z['von'], $z['bis']) as $v) {
    foreach ($tage as $datum => $_) {
        if (Termine::amTag($v, new DateTimeImmutable($datum))) {
            $tage[$datum][] = $v;
        }
    }
}

$titel = 'Kalender';
$app = 'kalender';
$zusatzSkripte = ['js/kalender.js'];
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('kalender/export.php')) . '" title="Eigene und freigegebene Termine als .ics-Datei für Outlook, Google oder Apple">Exportieren</a>'
    . '<a class="btn btn-primaer" href="' . e(url('kalender/termin.php', ['datum' => $z['datum']->format('Y-m-d'), 'ansicht' => $ansicht])) . '">Neuer Termin</a>';
require __DIR__ . '/../includes/kopf.php';

$adresse = static fn(string $a, string $datum): string => url('kalender/index.php', ['ansicht' => $a, 'datum' => $datum]);
$terminUrl = static fn(array $v): string => url('kalender/termin.php', ['id' => $v['id'], 'datum' => $v['start']->format('Y-m-d'), 'ansicht' => $ansicht]);
// Uhrzeit für Listen: am Folgetag eines Termins das Ende, an ganz belegten Tagen nichts
$zeit = static function (array $v, string $datum): string {
    if ((int)$v['ganztags'] === 1) {
        return '';
    }
    if ($v['start']->format('Y-m-d') === $datum) {
        return $v['start']->format('H:i');
    }
    return $v['ende']->format('Y-m-d') === $datum ? 'bis ' . $v['ende']->format('H:i') : '';
};
$pfeil = static fn(string $pfad): string => '<svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $pfad . '"/></svg>';
?>
<div class="mb-3 flex flex-wrap items-center justify-between gap-2">
  <h2 class="font-kopf text-lg font-semibold text-tinte"><?= e($z['titel']) ?></h2>
  <div class="flex w-full flex-wrap items-center justify-between gap-2 sm:w-auto">
    <nav class="flex gap-1" aria-label="Ansicht">
      <?php foreach (['monat' => 'Monat', 'woche' => 'Woche', 'tag' => 'Tag'] as $a => $name): ?>
        <a class="btn btn-klein <?= $a === $ansicht ? 'btn-primaer' : 'btn-rand' ?>" href="<?= e($adresse($a, $z['datum']->format('Y-m-d'))) ?>"<?= $a === $ansicht ? ' aria-current="page"' : '' ?>><?= $name ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="flex gap-1">
    <a class="btn btn-rand btn-klein" href="<?= e($adresse($ansicht, $z['zurueck'])) ?>" aria-label="Zurück" title="Zurück"><?= $pfeil('m15 18-6-6 6-6') ?></a>
    <a class="btn btn-rand btn-klein" href="<?= e($adresse($ansicht, $heute)) ?>">Heute</a>
    <a class="btn btn-rand btn-klein" href="<?= e($adresse($ansicht, $z['weiter'])) ?>" aria-label="Weiter" title="Weiter"><?= $pfeil('m9 18 6-6-6-6') ?></a>
    </div>
  </div>
</div>
<?php require __DIR__ . ($ansicht === 'monat' ? '/_monat.php' : '/_raster.php'); ?>
<?php require __DIR__ . '/../includes/fuss.php';
