<?php
declare(strict_types=1);
// App „Mitglieder“: Mitgliederliste mit Suche, Filter nach Status und Mitgliedsart, Kennzahlen und CSV-Export.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$mitglieder = new Mitglieder(db(), $ich['org_id']);

$suche = trim((string)($_GET['suche'] ?? ''));
$status = in_array($_GET['status'] ?? 'aktuell', ['aktuell', 'ausgetreten', ''], true) ? (string)($_GET['status'] ?? 'aktuell') : 'aktuell';
$art = isset(Mitglieder::ARTEN[$_GET['art'] ?? '']) ? (string)$_GET['art'] : '';
$liste = $mitglieder->liste($suche, $status, $art);
$kz = $mitglieder->kennzahlen();

$titel = 'Mitglieder';
$app = 'mitglieder';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('mitglieder/import.php')) . '">CSV-Import</a>'
    . '<a class="btn btn-rand" href="' . e(url('mitglieder/export.php', ['status' => $status, 'art' => $art, 'suche' => $suche])) . '">CSV-Export</a>'
    . '<a class="btn btn-primaer" href="' . e(url('mitglieder/bearbeiten.php')) . '">Neues Mitglied</a>';
require __DIR__ . '/../includes/kopf.php';
$artenText = implode(' · ', array_filter(array_map(fn($k, $n) => $n > 0 ? $n . ' ' . (['aktiv' => 'aktiv', 'passiv' => 'passiv', 'jugend' => 'Jugend', 'ehren' => 'Ehren', 'foerder' => 'Förder'][$k]) : '', array_keys($kz['je_art']), $kz['je_art'])));
?>
<section class="karte mb-5 grid sm:grid-cols-3">
  <div class="p-5">
    <p class="text-sm text-leise">Mitglieder</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= (int)$kz['anzahl'] ?></p>
    <p class="mt-1 text-xs text-leise"><?= $artenText !== '' ? e($artenText) : 'Noch keine Mitglieder' ?></p>
  </div>
  <div class="border-t border-linie p-5 sm:border-l sm:border-t-0">
    <p class="text-sm text-leise">Beiträge pro Jahr</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= geld($kz['beitraege_jahr']) ?></p>
    <p class="mt-1 text-xs text-leise"><?= (int)$kz['lastschrift'] ?> per SEPA-Lastschrift</p>
  </div>
  <div class="border-t border-linie p-5 sm:border-l sm:border-t-0">
    <p class="text-sm text-leise">Ausgetreten</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= (int)$kz['ausgetreten'] ?></p>
    <p class="mt-1 text-xs text-leise">Daten bleiben erhalten</p>
  </div>
</section>
<form method="get" class="mb-4 flex flex-wrap items-end gap-3">
  <div class="min-w-64 flex-1"><label class="label" for="suche">Suche</label><input class="input" id="suche" name="suche" value="<?= e($suche) ?>" placeholder="Name, Mitgliedsnummer, E-Mail oder Ort" autofocus></div>
  <div><label class="label" for="status">Status</label><select class="select w-40" id="status" name="status" data-auto-absenden><?= optionen(['aktuell' => 'Aktuelle', 'ausgetreten' => 'Ausgetretene', '' => 'Alle'], $status) ?></select></div>
  <div><label class="label" for="art">Mitgliedsart</label><select class="select w-48" id="art" name="art" data-auto-absenden><?= optionen(['' => 'Alle Arten'] + Mitglieder::ARTEN, $art) ?></select></div>
  <button class="btn btn-rand">Suchen</button>
</form>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer"><?= $suche !== '' || $art !== '' || $status !== 'aktuell' ? 'Keine Mitglieder gefunden.' : 'Noch keine Mitglieder. Lege das erste Mitglied an oder importiere eure Liste als CSV-Datei.' ?></div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Nr.</th><th>Name</th><th>Mitgliedsart</th><th>Eintritt</th><th>Ort</th><th class="text-right">Beitrag</th><th>Zahlart</th></tr></thead>
      <tbody>
      <?php foreach ($liste as $m): $link = url('mitglieder/bearbeiten.php', ['id' => $m['id']]); ?>
        <tr data-href="<?= e($link) ?>" class="cursor-pointer">
          <td class="whitespace-nowrap tabular-nums text-leise"><?= e($m['nummer']) ?></td>
          <td class="font-medium text-tinte">
            <span class="mr-2 inline-grid size-7 place-items-center rounded-full bg-akzent-hauch align-middle text-[11px] font-semibold text-akzent-lesbar"><?= e(initialen(Mitglieder::name($m))) ?></span>
            <a class="no-underline hover:underline" href="<?= e($link) ?>"><?= e(Mitglieder::name($m)) ?></a>
            <?php if (Mitglieder::ausgetreten($m)): ?><span class="badge ml-1">ausgetreten <?= e(datumDe((string)$m['austritt'])) ?></span><?php endif; ?>
          </td>
          <td class="whitespace-nowrap"><?= e(Mitglieder::ARTEN[$m['art']] ?? '') ?></td>
          <td class="whitespace-nowrap tabular-nums"><?= e(datumDe($m['eintritt'])) ?></td>
          <td class="text-leise"><?= e($m['ort']) ?></td>
          <td class="whitespace-nowrap text-right tabular-nums"><?= (int)$m['beitrag'] > 0 ? geld((int)$m['beitrag']) . ' <span class="text-xs text-leise">' . e(Mitglieder::TURNUS[$m['turnus']][0]) . '</span>' : '<span class="text-leise">–</span>' ?></td>
          <td class="whitespace-nowrap text-leise"><?= e(Mitglieder::ZAHLARTEN[$m['zahlart']] ?? '') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
