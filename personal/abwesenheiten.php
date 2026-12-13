<?php
declare(strict_types=1);
// App „Personal“: Monatsübersicht der Abwesenheiten (Mitarbeiter × Tage), offene Anträge genehmigen oder ablehnen (Administratoren),
// stornieren (Administratoren alle, Mitarbeiter eigene noch nicht begonnene) und löschen (Administratoren).
require __DIR__ . '/_personal.php';
if (istPost()) {
    csrfPruefen();
    $zurueck = ($_POST['zurueck'] ?? '') === 'mein' ? ($istAdmin ? 'personal/mein.php' : 'personal/index.php') : 'personal/abwesenheiten.php';
    try {
        if (isset($_POST['entscheiden'])) {
            adminPflicht();
            $genehmigt = ($_POST['aktion'] ?? '') === 'genehmigen';
            $pers->entscheiden((int)$_POST['entscheiden'], $genehmigt, (string)($_POST['antwort'] ?? ''), $ich['benutzer_id']);
            flash($genehmigt ? 'Antrag genehmigt – der Mitarbeiter wurde per Mail informiert.' : 'Antrag abgelehnt – der Mitarbeiter wurde per Mail informiert.');
        } elseif (isset($_POST['stornieren'])) {
            $pers->stornieren((int)$_POST['stornieren'], $istAdmin, $ichMa !== null ? (int)$ichMa['id'] : null);
            flash('Abwesenheit storniert.');
        } elseif (isset($_POST['loeschen'])) {
            adminPflicht();
            $pers->abwesenheitLoeschen((int)$_POST['loeschen']);
            flash('Abwesenheit gelöscht.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten($zurueck, array_filter(['jahr' => (int)($_POST['jahr'] ?? 0), 'monat' => (int)($_POST['monat'] ?? 0)]));
}
$jahr = max(2000, min(2100, (int)($_GET['jahr'] ?? date('Y'))));
$monat = max(1, min(12, (int)($_GET['monat'] ?? date('n'))));
$nurIch = !$istAdmin ? ($ichMa !== null ? (int)$ichMa['id'] : -1) : 0;
$raster = $nurIch === -1 ? ['tage' => [], 'zeilen' => []] : $pers->monat($jahr, $monat, $nurIch);
$offen = $istAdmin ? $pers->abwesenheiten(0, 'beantragt') : [];
$monate = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$vor = $monat === 1 ? ['jahr' => $jahr - 1, 'monat' => 12] : ['jahr' => $jahr, 'monat' => $monat - 1];
$nach = $monat === 12 ? ['jahr' => $jahr + 1, 'monat' => 1] : ['jahr' => $jahr, 'monat' => $monat + 1];
$zellFarbe = ['urlaub' => 'bg-blau', 'krank' => 'bg-rot', 'kind_krank' => 'bg-wein', 'sonderurlaub' => 'bg-gruen', 'fortbildung' => 'bg-akzent',
    'unbezahlt' => 'bg-leise', 'ueberstunden' => 'bg-gelb'];

$titel = 'Abwesenheiten';
$unter = 'abwesenheiten';
$kopfAktionen = $istAdmin
    ? '<a class="btn btn-primaer" href="' . e(url('personal/abwesenheit.php')) . '">Abwesenheit eintragen</a>'
    : ($ichMa !== null && Personal::istAktiv($ichMa) ? '<a class="btn btn-primaer" href="' . e(url('personal/abwesenheit.php')) . '">Urlaub beantragen</a>' : '');
require __DIR__ . '/../includes/kopf.php';
$namen = [];
foreach ($pers->mitarbeiterListe('') as $mm) {
    $namen[(int)$mm['id']] = Personal::name($mm);
}
?>
<?php if ($istAdmin && $offen !== []): ?>
  <section class="karte mb-6 scroll-mt-20" id="antraege">
    <div class="karte-kopf"><h2 class="karte-titel">Offene Anträge (<?= count($offen) ?>)</h2></div>
    <ul class="divide-y divide-linie">
      <?php foreach (array_reverse($offen) as $a): $mm = $pers->mitarbeiter((int)$a['mitarbeiter_id']); $konto = $pers->urlaubskonto($mm, (int)substr($a['von'], 0, 4)); ?>
        <li class="grid gap-3 px-5 py-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
          <div>
            <p class="font-medium text-tinte"><?= e(Personal::name($mm)) ?> <span class="badge ml-1 <?= e($artFarbe[$a['art']] ?? '') ?>"><?= e(Personal::ARTEN[$a['art']]) ?></span></p>
            <p class="text-sm tabular-nums text-text"><?= e(datumDe($a['von'])) ?><?= (int)$a['halb_beginn'] === 1 ? ' (½)' : '' ?><?= $a['bis'] !== $a['von'] ? ' – ' . e(datumDe($a['bis'])) . ((int)$a['halb_ende'] === 1 ? ' (½)' : '') : '' ?>
              · <?= e(Personal::tageText((float)$a['tage'])) ?></p>
            <?php if ($a['art'] === 'urlaub'): ?><p class="text-xs text-leise">Urlaub <?= e(substr($a['von'], 0, 4)) ?>: noch <?= e(Personal::tageText($konto['rest'])) ?> von <?= e(Personal::tageText($konto['anspruch'])) ?> (vor diesem Antrag)</p><?php endif; ?>
            <?php if ($a['bemerkung'] !== ''): ?><p class="mt-1 text-sm text-leise">„<?= e($a['bemerkung']) ?>“</p><?php endif; ?>
          </div>
          <form method="post" class="flex flex-wrap items-end gap-2"><?= csrfFeld() ?><input type="hidden" name="entscheiden" value="<?= (int)$a['id'] ?>">
            <div class="min-w-48 flex-1"><label class="sr-only" for="ant-<?= (int)$a['id'] ?>">Antwort</label>
              <input class="input" id="ant-<?= (int)$a['id'] ?>" name="antwort" maxlength="1000" placeholder="Antwort (bei Ablehnung Pflicht)"></div>
            <button class="btn btn-primaer btn-klein" name="aktion" value="genehmigen">Genehmigen</button>
            <button class="btn btn-rand btn-klein" name="aktion" value="ablehnen">Ablehnen</button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
  <div class="flex items-center gap-2">
    <a class="btn btn-rand btn-icon" href="<?= e(url('personal/abwesenheiten.php', $vor)) ?>" aria-label="Vormonat">‹</a>
    <h2 class="min-w-40 text-center font-kopf text-lg font-semibold text-tinte"><?= e($monate[$monat]) ?> <?= $jahr ?></h2>
    <a class="btn btn-rand btn-icon" href="<?= e(url('personal/abwesenheiten.php', $nach)) ?>" aria-label="Folgemonat">›</a>
    <?php if ($jahr !== (int)date('Y') || $monat !== (int)date('n')): ?><a class="btn btn-geist btn-klein" href="<?= e(url('personal/abwesenheiten.php')) ?>">Heute</a><?php endif; ?>
  </div>
  <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-leise" aria-label="Legende">
    <?php foreach (Personal::ARTEN as $k => $text): ?><li class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm <?= e($zellFarbe[$k]) ?>"></span><?= e($text) ?></li><?php endforeach; ?>
    <li class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm border border-dashed border-leise"></span>beantragt</li>
  </ul>
</div>
<section class="karte mb-6">
  <?php if ($raster['zeilen'] === []): ?>
    <div class="p-5"><div class="leer"><?= $nurIch === -1 ? 'Dein Benutzerkonto ist noch keinem Mitarbeiter zugeordnet.' : 'Keine Mitarbeiter in diesem Monat.' ?></div></div>
  <?php else: ?>
    <div class="overflow-x-auto">
      <table class="w-full border-collapse text-xs">
        <thead>
          <tr>
            <th scope="col" class="sticky left-0 z-10 min-w-40 bg-flaeche px-3 py-2 text-left font-medium text-leise">Mitarbeiter</th>
            <?php foreach ($raster['tage'] as $t => $info): $frei = $info['wochentag'] >= 6 || $info['feiertag'] !== null; ?>
              <th scope="col" class="w-7 min-w-7 px-0 py-2 text-center font-medium <?= $frei ? 'bg-papier text-leise' : 'text-text' ?><?= $info['datum'] === date('Y-m-d') ? ' text-akzent-lesbar underline' : '' ?>"
                <?= $info['feiertag'] !== null ? 'title="' . e($info['feiertag']) . '"' : '' ?>><?= $t ?><span class="block font-normal text-leise"><?= e(mb_substr(Personal::WOCHENTAGE[$info['wochentag']], 0, 2)) ?></span></th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($raster['zeilen'] as $z): $mm = $z['mitarbeiter']; $arbeit = Personal::arbeitstageListe($mm['arbeitstage']); ?>
            <tr class="border-t border-linie">
              <th scope="row" class="sticky left-0 z-10 bg-flaeche px-3 py-1.5 text-left text-sm font-normal">
                <?= $istAdmin ? '<a href="' . e(url('personal/mitarbeiter.php', ['id' => $mm['id']])) . '#abwesenheiten" class="text-tinte no-underline hover:underline">' . e(Personal::name($mm)) . '</a>' : e(Personal::name($mm)) ?></th>
              <?php foreach ($raster['tage'] as $t => $info):
                $a = $z['tage'][$t] ?? null;
                $frei = !in_array($info['wochentag'], $arbeit, true) || $info['feiertag'] !== null;
                $halb = $a !== null && (($info['datum'] === $a['von'] && (int)$a['halb_beginn'] === 1) || ($info['datum'] === $a['bis'] && (int)$a['halb_ende'] === 1)); ?>
                <td class="p-0.5 text-center <?= $frei ? 'bg-papier' : '' ?>">
                  <?php if ($a !== null && !$frei): ?>
                    <span class="mx-auto block h-5 w-full rounded-sm <?= e($zellFarbe[$a['art']]) ?> <?= $a['status'] === 'beantragt' ? 'opacity-40 outline-1 outline-dashed outline-leise' : '' ?> <?= $halb ? 'h-2.5' : '' ?>"
                      title="<?= e(Personal::ARTEN[$a['art']] . ' · ' . Personal::STATUS[$a['status']] . ($halb ? ' · halber Tag' : '')) ?>"></span>
                    <span class="sr-only"><?= e(Personal::ARTEN[$a['art']]) ?></span>
                  <?php endif; ?>
                </td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php
$liste = $nurIch === -1 ? [] : $pers->abwesenheiten($nurIch, '', sprintf('%04d-%02d-01', $jahr, $monat), date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $jahr, $monat))));
if ($liste !== []): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Abwesenheiten im <?= e($monate[$monat]) ?></h2></div>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><?php if ($istAdmin): ?><th>Mitarbeiter</th><?php endif; ?><th>Zeitraum</th><th>Art</th><th class="text-right">Tage</th><th>Status</th><th><span class="sr-only">Aktionen</span></th></tr></thead>
      <tbody>
      <?php foreach (array_reverse($liste) as $a): ?>
        <tr>
          <?php if ($istAdmin): ?><td><?= e($namen[(int)$a['mitarbeiter_id']] ?? '') ?></td><?php endif; ?>
          <td class="whitespace-nowrap tabular-nums"><?= e(datumDe($a['von'])) ?><?= $a['bis'] !== $a['von'] ? ' – ' . e(datumDe($a['bis'])) : '' ?></td>
          <td><span class="badge <?= e($artFarbe[$a['art']] ?? '') ?>"><?= e(Personal::ARTEN[$a['art']]) ?></span></td>
          <td class="text-right tabular-nums"><?= e(str_replace('.', ',', (string)(float)$a['tage'])) ?></td>
          <td><span class="badge <?= e($statusFarbe[$a['status']]) ?>"><?= e(Personal::STATUS[$a['status']]) ?></span></td>
          <td class="whitespace-nowrap text-right">
            <form method="post" class="inline-flex gap-1"><?= csrfFeld() ?><input type="hidden" name="jahr" value="<?= $jahr ?>"><input type="hidden" name="monat" value="<?= $monat ?>">
              <?php if (in_array($a['status'], ['beantragt', 'genehmigt'], true) && ($istAdmin || $a['von'] > date('Y-m-d'))): ?>
                <button class="btn btn-geist btn-klein" name="stornieren" value="<?= (int)$a['id'] ?>" data-bestaetigen="Diese Abwesenheit stornieren?">Stornieren</button>
              <?php endif; ?>
              <?php if ($istAdmin): ?>
                <button class="btn btn-geist btn-klein text-minus" name="loeschen" value="<?= (int)$a['id'] ?>" data-bestaetigen="Diese Abwesenheit endgültig löschen?">Löschen</button>
              <?php endif; ?>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
