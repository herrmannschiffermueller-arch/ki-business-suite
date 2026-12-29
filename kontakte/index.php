<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$kontakte = new Kontakte(db(), $ich['org_id']);

$suche = trim((string)($_GET['suche'] ?? ''));
$typ = (string)($_GET['typ'] ?? '');
$rolle = (string)($_GET['rolle'] ?? '');
$rolle = isset(Kontakte::LISTEN[$rolle]) ? $rolle : '';
$liste = $kontakte->liste($suche, $typ, $rolle);
$anzahl = $kontakte->anzahl($rolle);

// Einstufung je Liste: Debitoren, Kreditoren oder in „Alle Kontakte“ beide; Personen mit Firma zeigen die der Firma
$spalten = ['' => ['kunde', 'lieferant'], 'kunde' => ['kunde'], 'lieferant' => ['lieferant']][$rolle] ?? [];
$noten = [
    'kunde' => in_array('kunde', $spalten, true) ? (new Debitoren(db(), $ich['org_id']))->noten() : [],
    'lieferant' => in_array('lieferant', $spalten, true) ? (new Lieferanten(db(), $ich['org_id']))->noten() : [],
];
$einstufung = static function (array $k) use ($spalten, $noten): string {
    $wessen = (int)($k['typ'] === 'person' && $k['firma_id'] ? $k['firma_id'] : $k['id']);
    $teile = [];
    foreach ($spalten as $art) {
        if (!$k[$art]) {
            continue;
        }
        $name = $art === 'kunde' ? 'Debitor' : 'Kreditor';
        $klasse = Lieferanten::klasse($noten[$art][$wessen] ?? null);
        $teile[] = '<span class="badge' . ($klasse === 'A' ? ' badge-akzent' : ($klasse === 'C' ? ' badge-warn' : '')) . '" title="Einstufung als ' . $name . '">'
            . (count($spalten) > 1 ? '<span aria-hidden="true">' . $name[0] . ': </span><span class="sr-only">' . $name . ': </span>' : '') . ($klasse === '–' ? '–<span class="sr-only"> nicht bewertet</span>' : $klasse) . '</span>';
    }
    return implode(' ', $teile);
};
$neu = $rolle === '' ? [] : ['rolle' => $rolle];

$titel = Kontakte::LISTEN[$rolle] ?? 'Kontakte';
$app = 'kontakte';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('kontakte/import.php')) . '">Kontakte importieren</a><a class="btn btn-rand" href="' . e(url('kontakte/import.php', ['typ' => 'firma'])) . '">Firmen importieren</a><a class="btn btn-rand" href="' . e(url('kontakte/bearbeiten.php', ['typ' => 'firma'] + $neu)) . '">Neue Firma</a><a class="btn btn-primaer" href="' . e(url('kontakte/bearbeiten.php', $neu)) . '">Neue Person</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<form method="get" class="mb-4 flex flex-wrap items-end gap-3">
  <div class="min-w-64 flex-1"><label class="label" for="suche">Suche</label><input class="input" id="suche" name="suche" value="<?= e($suche) ?>" placeholder="Name, Firma, E-Mail oder Ort" autofocus></div>
  <div><label class="label" for="typ">Art</label><select class="select w-40" id="typ" name="typ" data-auto-absenden><?= optionen(['' => 'Alle (' . ($anzahl['person'] + $anzahl['firma']) . ')', 'person' => 'Personen (' . $anzahl['person'] . ')', 'firma' => 'Firmen (' . $anzahl['firma'] . ')'], $typ) ?></select></div>
  <div><label class="label" for="rolle">Zuordnung</label><select class="select w-40" id="rolle" name="rolle" data-auto-absenden><?= optionen(['' => 'Alle'] + Kontakte::LISTEN, $rolle) ?></select></div>
  <button class="btn btn-rand">Suchen</button>
</form>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer"><?= $suche !== '' || $typ !== '' || $rolle !== '' ? 'Keine Kontakte gefunden.' : 'Noch keine Kontakte. Lege die erste Firma oder Person an.' ?></div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Name</th><th>Firma / Position</th><th>E-Mail</th><th>Telefon</th><th>Ort</th><th>Zuordnung</th><?php if ($spalten !== []): ?><th>Einstufung</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($liste as $k): ?>
        <tr data-href="<?= e(url('kontakte/ansehen.php', ['id' => $k['id']])) ?>" class="cursor-pointer">
          <td class="font-medium text-tinte">
            <span class="mr-2 inline-block align-middle"><?= KontaktFoto::html($k, Kontakte::name($k), 'size-7 bg-akzent-hauch text-[11px] font-semibold text-akzent-lesbar') ?></span>
            <a class="no-underline hover:underline" href="<?= e(url('kontakte/ansehen.php', ['id' => $k['id']])) ?>"><?= e(Kontakte::name($k)) ?></a>
          </td>
          <td class="text-leise"><?= e($k['typ'] === 'person' ? trim(($k['firma_name'] ?? '') . ($k['position'] ? ' · ' . $k['position'] : ''), ' ·') : 'Firma') ?></td>
          <td><?= $k['email'] ? '<a href="mailto:' . e($k['email']) . '">' . e($k['email']) . '</a>' : '' ?></td>
          <td class="whitespace-nowrap"><?= e($k['telefon'] ?: $k['mobil']) ?></td>
          <td class="text-leise"><?= e($k['ort'] !== '' ? $k['ort'] : (string)($k['firma_ort'] ?? '')) ?></td>
          <td class="whitespace-nowrap"><?= Kontakte::rolleName($k) !== '' ? '<span class="badge badge-akzent">' . e(Kontakte::rolleName($k)) . '</span> ' : '' ?><?= Kontakte::schilder($k) ?></td>
          <?php if ($spalten !== []): ?><td class="whitespace-nowrap"><?= $einstufung($k) ?></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
