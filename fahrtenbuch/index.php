<?php
declare(strict_types=1);
// App „Fahrtenbuch“: Fahrten eines Jahres mit Filtern, Kennzahlen (km dienstlich/privat, Kilometergeld, Verpflegung) und CSV-Export.
require __DIR__ . '/_fahrtenbuch.php';
$jahr = max(2000, min(2100, (int)($_GET['jahr'] ?? date('Y'))));
$monat = max(0, min(12, (int)($_GET['monat'] ?? 0)));
$fahrzeugId = (int)($_GET['fahrzeug'] ?? 0);
$fahrerId = (int)($_GET['fahrer'] ?? 0);
$art = isset(Fahrtenbuch::ARTEN[$_GET['art'] ?? '']) ? (string)$_GET['art'] : '';
$liste = $fb->liste($jahr, $monat, $fahrzeugId, $fahrerId, $art);
$s = Fahrtenbuch::summen($liste);
$fahrzeuge = $fb->fahrzeuge();
$fahrer = $fb->fahrerListe();
$e = $fb->einstellungen();
$filter = ['jahr' => $jahr, 'monat' => $monat, 'fahrzeug' => $fahrzeugId, 'fahrer' => $fahrerId, 'art' => $art];

$titel = 'Fahrtenbuch';
$unter = 'fahrten';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('fahrtenbuch/export.php', $filter)) . '">CSV-Export</a>'
    . ($fahrzeuge !== [] && $fahrer !== [] ? '<a class="btn btn-primaer" href="' . e(url('fahrtenbuch/fahrt.php')) . '">Neue Fahrt</a>' : '');
require __DIR__ . '/../includes/kopf.php';
$monate = ['Ganzes Jahr', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$kmText = fn(int $km) => number_format($km, 0, ',', '.') . ' km';
?>
<?php if ($fahrzeuge === [] || $fahrer === []): ?>
  <div class="hinweis hinweis-info mb-5 max-w-3xl" role="status">
    Bevor ihr Fahrten erfasst, braucht das Fahrtenbuch mindestens ein Fahrzeug und einen Fahrer.
    <?= $istAdmin ? 'Legt sie unter <a class="font-medium underline" href="' . e(url('fahrtenbuch/fahrzeuge.php')) . '">Fahrzeuge</a> und <a class="font-medium underline" href="' . e(url('fahrtenbuch/fahrer.php')) . '">Fahrer</a> an.' : 'Bitte einen Administrator, sie anzulegen.' ?>
  </div>
<?php endif; ?>
<section class="karte mb-5 grid sm:grid-cols-2 lg:grid-cols-4">
  <div class="p-5">
    <p class="text-sm text-leise">Dienstlich</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= e($kmText($s['km_dienst'])) ?></p>
    <p class="mt-1 text-xs text-leise"><?= $s['km_dienst'] + $s['km_privat'] > 0 ? e(number_format($s['km_dienst'] * 100 / ($s['km_dienst'] + $s['km_privat']), 1, ',', '.')) . ' % der gefahrenen Strecke' : 'Noch keine Fahrten' ?></p>
  </div>
  <div class="border-t border-linie p-5 sm:border-l sm:border-t-0">
    <p class="text-sm text-leise">Privat</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= e($kmText($s['km_privat'])) ?></p>
    <p class="mt-1 text-xs text-leise">ohne Kosten und Buchung</p>
  </div>
  <div class="border-t border-linie p-5 lg:border-l lg:border-t-0">
    <p class="text-sm text-leise">Kilometergeld</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= geld($s['fahrtkosten']) ?></p>
    <p class="mt-1 text-xs text-leise">aktuell <?= e(Fahrtenbuch::satzText($e['km_satz'])) ?> je km</p>
  </div>
  <div class="border-t border-linie p-5 sm:border-l lg:border-t-0">
    <p class="text-sm text-leise">Verpflegungspauschalen</p>
    <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= geld($s['verpflegung']) ?></p>
    <p class="mt-1 text-xs text-leise"><?= (int)$s['anzahl'] ?> <?= $s['anzahl'] === 1 ? 'Fahrt' : 'Fahrten' ?> im Zeitraum</p>
  </div>
</section>
<form method="get" class="mb-4 flex flex-wrap items-end gap-3">
  <div><label class="label" for="jahr">Jahr</label><select class="select w-28" id="jahr" name="jahr" data-auto-absenden><?php for ($j = (int)date('Y') + 1; $j >= (int)date('Y') - 6; $j--): ?><option value="<?= $j ?>"<?= $j === $jahr ? ' selected' : '' ?>><?= $j ?></option><?php endfor; ?></select></div>
  <div><label class="label" for="monat">Monat</label><select class="select w-40" id="monat" name="monat" data-auto-absenden><?= optionen($monate, $monat) ?></select></div>
  <div><label class="label" for="fahrzeug">Fahrzeug</label><select class="select w-52" id="fahrzeug" name="fahrzeug" data-auto-absenden><?= optionen([0 => 'Alle Fahrzeuge'] + array_column(array_map(fn($f) => ['id' => $f['id'], 'n' => Fahrtenbuch::fahrzeugName($f)], $fahrzeuge), 'n', 'id'), $fahrzeugId) ?></select></div>
  <div><label class="label" for="fahrer">Fahrer</label><select class="select w-48" id="fahrer" name="fahrer" data-auto-absenden><?= optionen([0 => 'Alle Fahrer'] + array_column($fahrer, 'name', 'id'), $fahrerId) ?></select></div>
  <div><label class="label" for="art">Art</label><select class="select w-40" id="art" name="art" data-auto-absenden><?= optionen(['' => 'Alle Fahrten'] + Fahrtenbuch::ARTEN, $art) ?></select></div>
  <button class="btn btn-rand">Anzeigen</button>
</form>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Keine Fahrten im gewählten Zeitraum.</div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Datum</th><th>Fahrzeug</th><th>Fahrer</th><th>Art</th><th>Ziel und Zweck</th><th class="text-right">km</th><th class="text-right">Kilometergeld</th><th class="text-right">Verpflegung</th><th>FIBU</th></tr></thead>
      <tbody>
      <?php foreach ($liste as $t): $link = url('fahrtenbuch/fahrt.php', ['id' => $t['id']]); $km = (int)$t['km_ende'] - (int)$t['km_start']; ?>
        <tr data-href="<?= e($link) ?>" class="cursor-pointer">
          <td class="whitespace-nowrap tabular-nums"><a class="no-underline hover:underline" href="<?= e($link) ?>"><?= e(datumDe($t['datum'])) ?></a></td>
          <td class="whitespace-nowrap"><?= e($t['kennzeichen']) ?></td>
          <td class="whitespace-nowrap"><?= e($t['fahrer_name']) ?></td>
          <td><span class="badge <?= $t['art'] === 'dienst' ? 'badge-akzent' : '' ?>"><?= $t['art'] === 'dienst' ? 'Dienst' : 'Privat' ?></span></td>
          <td class="min-w-48">
            <span class="text-tinte"><?= e($t['ziel'] !== '' ? $t['ziel'] : '–') ?></span>
            <?php if ($t['zweck'] !== ''): ?><span class="block text-xs text-leise"><?= e($t['zweck']) ?><?= $t['partner'] !== '' ? ' · ' . e($t['partner']) : '' ?></span><?php endif; ?>
          </td>
          <td class="whitespace-nowrap text-right tabular-nums"><?= e(number_format($km, 0, ',', '.')) ?></td>
          <td class="whitespace-nowrap text-right tabular-nums"><?= (int)$t['fahrtkosten'] > 0 ? geld((int)$t['fahrtkosten']) : '<span class="text-leise">–</span>' ?></td>
          <td class="whitespace-nowrap text-right tabular-nums"><?= $t['reisekosten'] === 'pauschal' && (int)$t['verpflegung'] > 0 ? geld((int)$t['verpflegung']) : ($t['reisekosten'] === 'einzeln' ? '<span class="text-xs text-leise">Einzelnachweis</span>' : '<span class="text-leise">–</span>') ?></td>
          <td class="whitespace-nowrap"><?= $t['buchungen'] !== '' ? '<span class="badge badge-plus">gebucht</span>' : '<span class="text-leise">–</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
