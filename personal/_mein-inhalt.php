<?php
/**
 * „Mein Bereich“ der App „Personal“ (für personal/index.php bei Mitgliedern und personal/mein.php): Urlaubskonto,
 * eigene Abwesenheiten mit Storno, freigegebene eigene Dokumente. Erwartet die Variablen aus _personal.php.
 */
declare(strict_types=1);
$jahr = max(2000, min(2100, (int)($_GET['jahr'] ?? date('Y'))));
$titel = 'Mein Bereich';
$unter = 'mein';
$kopfAktionen = $ichMa !== null && Personal::istAktiv($ichMa)
    ? '<a class="btn btn-primaer" href="' . e(url('personal/abwesenheit.php')) . '">Urlaub beantragen</a>' : '';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($ichMa === null): ?>
  <div class="hinweis hinweis-info max-w-3xl" role="status">
    Dein Benutzerkonto ist noch keinem Mitarbeiter zugeordnet. Bitte einen Administrator, dich in der App „Personal“ bei deinen Stammdaten mit deinem Benutzer zu verknüpfen – dann siehst du hier dein Urlaubskonto und kannst Urlaub beantragen.
  </div>
<?php else:
  $konto = $pers->urlaubskonto($ichMa, $jahr);
  $liste = $pers->abwesenheiten((int)$ichMa['id'], '', "$jahr-01-01", "$jahr-12-31");
  $doks = PersonalDokument::liste(db(), $ich['org_id'], (int)$ichMa['id'], true);
  $heute = date('Y-m-d');
?>
  <form method="get" class="mb-4 flex items-end gap-3">
    <div><label class="label" for="jahr">Jahr</label><select class="select w-28" id="jahr" name="jahr" data-auto-absenden><?php for ($j = (int)date('Y') + 1; $j >= max((int)substr($ichMa['eintritt'], 0, 4), (int)date('Y') - 5); $j--): ?><option value="<?= $j ?>"<?= $j === $jahr ? ' selected' : '' ?>><?= $j ?></option><?php endfor; ?></select></div>
    <noscript><button class="btn btn-rand">Anzeigen</button></noscript>
  </form>
  <section class="karte mb-5 grid gap-px overflow-hidden bg-linie sm:grid-cols-2 lg:grid-cols-4" aria-label="Urlaubskonto <?= $jahr ?>">
    <?php foreach ([['Anspruch ' . $jahr, $konto['anspruch'], (int)$ichMa['urlaubstage'] . ' Tage bei vollem Jahr'], ['Genehmigt', $konto['genehmigt'], 'genommen oder fest eingeplant'],
        ['Beantragt', $konto['beantragt'], 'warten auf Freigabe'], ['Verfügbar', $konto['verfuegbar'], 'Rest ' . Personal::tageText($konto['rest']) . ' ohne offene Anträge']] as $i => [$text, $wert, $hinweis]): ?>
      <div class="bg-flaeche p-5">
        <p class="text-sm text-leise"><?= e($text) ?></p>
        <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight <?= $i === 3 && $wert < 0 ? 'text-minus' : 'text-tinte' ?>"><?= e(Personal::tageText($wert)) ?></p>
        <p class="mt-1 text-xs text-leise"><?= e($hinweis) ?></p>
      </div>
    <?php endforeach; ?>
  </section>
  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
    <section class="karte self-start">
      <div class="karte-kopf"><h2 class="karte-titel">Meine Abwesenheiten <?= $jahr ?></h2></div>
      <?php if ($liste === []): ?>
        <div class="p-5"><div class="leer">Keine Abwesenheiten in <?= $jahr ?>.</div></div>
      <?php else: ?>
        <div class="overflow-x-auto"><table class="tabelle">
          <thead><tr><th>Zeitraum</th><th>Art</th><th class="text-right">Tage</th><th>Status</th><th><span class="sr-only">Aktion</span></th></tr></thead>
          <tbody>
          <?php foreach ($liste as $a): ?>
            <tr>
              <td class="whitespace-nowrap tabular-nums"><?= e(datumDe($a['von'])) ?><?= $a['bis'] !== $a['von'] ? ' – ' . e(datumDe($a['bis'])) : '' ?>
                <?php if ($a['bemerkung'] !== ''): ?><span class="block text-xs text-leise"><?= e(kurz($a['bemerkung'], 80)) ?></span><?php endif; ?>
                <?php if ($a['antwort'] !== ''): ?><span class="block text-xs text-text">Antwort: <?= e($a['antwort']) ?></span><?php endif; ?></td>
              <td><span class="badge <?= e($artFarbe[$a['art']] ?? '') ?>"><?= e(Personal::ARTEN[$a['art']]) ?></span></td>
              <td class="text-right tabular-nums"><?= e(str_replace('.', ',', (string)(float)$a['tage'])) ?></td>
              <td><span class="badge <?= e($statusFarbe[$a['status']]) ?>"><?= e(Personal::STATUS[$a['status']]) ?></span></td>
              <td class="text-right">
                <?php if (in_array($a['status'], ['beantragt', 'genehmigt'], true) && $a['von'] > $heute): ?>
                  <form method="post" action="<?= e(url('personal/abwesenheiten.php')) ?>"><?= csrfFeld() ?><input type="hidden" name="zurueck" value="mein">
                    <button class="btn btn-geist btn-klein" name="stornieren" value="<?= (int)$a['id'] ?>" data-bestaetigen="Diese Abwesenheit stornieren?">Stornieren</button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>
    <div class="space-y-6">
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Meine Angaben</h2></div>
        <dl class="karte-inhalt grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
          <dt class="text-leise">Personalnummer</dt><dd><?= e($ichMa['personalnummer']) ?></dd>
          <dt class="text-leise">Eintritt</dt><dd><?= e(datumDe($ichMa['eintritt'])) ?></dd>
          <?php if ($ichMa['position'] !== ''): ?><dt class="text-leise">Position</dt><dd><?= e($ichMa['position']) ?></dd><?php endif; ?>
          <dt class="text-leise">Arbeitstage</dt><dd><?= e(implode(', ', array_map(fn($t) => Personal::WOCHENTAGE[$t], Personal::arbeitstageListe($ichMa['arbeitstage'])))) ?></dd>
          <dt class="text-leise">Wochenstunden</dt><dd><?= e(str_replace('.', ',', (string)(float)$ichMa['wochenstunden'])) ?></dd>
        </dl>
      </section>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Meine Dokumente</h2></div>
        <?php if ($doks === []): ?>
          <div class="karte-inhalt text-sm text-leise">Für dich sind keine Dokumente freigegeben.</div>
        <?php else: ?>
          <ul class="divide-y divide-linie">
            <?php foreach ($doks as $d): ?>
              <li class="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                <a href="<?= e(url('personal/dokument.php', ['id' => $d['id']])) ?>" class="font-medium"><?= e($d['titel']) ?></a>
                <span class="text-xs text-leise"><?= e(PersonalDokument::KATEGORIEN[$d['kategorie']]) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    </div>
  </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
