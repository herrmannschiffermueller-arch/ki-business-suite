<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$modus = (string)($ich['org']['fibu_modus'] ?? 'euer');
$ausgaben = new Ausgaben(db(), $orgId, $modus);
$jahre = $ausgaben->jahre();
$jahr = (int)($_GET['jahr'] ?? ($jahre[0] ?? (int)date('Y')));
$kiDa = EinkaufAgent::verfuegbar($ich['org']);
$kommentar = '';

if (istPost()) {
    csrfPruefen();
    try {
        $a0 = $ausgaben->analyse($jahr);
        if ($a0['summe'] <= 0) {
            throw new EingabeFehler('Für dieses Jahr gibt es keine Ausgaben zum Auswerten.');
        }
        $kommentar = (new EinkaufAgent(db(), $orgId))->ausgabenKommentar(Ausgaben::zusammenfassung($jahr, $a0));
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
}

$a = $ausgaben->analyse($jahr);
$maxMonat = max(1, ...array_values($a['monate']));
$titel = 'Ausgabenanalyse';
$app = 'ausgaben';
$kopfAktionen = '<form method="get" class="flex items-center gap-2"><label class="text-sm text-leise" for="jahr-wahl">Jahr</label><select id="jahr-wahl" name="jahr" class="select h-9 w-28" data-auto-absenden>'
    . implode('', array_map(fn($j) => '<option' . ((int)$j === $jahr ? ' selected' : '') . '>' . (int)$j . '</option>', $jahre !== [] ? $jahre : [$jahr])) . '</select></form>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($a['summe'] === 0): ?>
  <div class="leer">Für <?= $jahr ?> sind noch keine Ausgaben in der FIBU gebucht.</div>
<?php else: ?>
<div class="mb-5 grid gap-4 sm:grid-cols-3">
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Ausgaben <?= $jahr ?> (netto)</p><p class="text-2xl font-semibold tabular-nums text-tinte"><?= e(Geld::format($a['summe'])) ?> €</p></div></div>
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Vorjahr</p><p class="text-2xl font-semibold tabular-nums text-tinte"><?= $a['vorjahr'] > 0 ? e(Geld::format($a['vorjahr'])) . ' €' : '–' ?></p>
    <?php if ($a['vorjahr'] > 0): $d = ($a['summe'] - $a['vorjahr']) * 100 / $a['vorjahr']; ?><p class="text-sm text-leise"><?= ($d >= 0 ? '+' : '') . e(number_format($d, 1, ',', '')) ?> %</p><?php endif; ?></div></div>
  <div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">Posten</p><p class="text-2xl font-semibold tabular-nums text-tinte"><?= count($a['posten']) ?></p><p class="text-sm text-leise"><?= count(array_filter($a['posten'], fn($p) => $p['klasse'] === 'A')) ?> A-Posten</p></div></div>
</div>

<section class="karte mb-5">
  <div class="karte-inhalt">
    <h2 class="mb-3 text-base font-semibold text-tinte">Hinweise für den Einkauf</h2>
    <?php foreach ($a['hinweise'] as $h): ?><p class="hinweis mb-2" role="note"><?= e($h) ?></p><?php endforeach; ?>
    <?php if ($kiDa): ?><form method="post" class="mt-3"><?= csrfFeld() ?><button class="btn btn-rand">KI-Empfehlung einholen</button></form><?php endif; ?>
    <?php if ($kommentar !== ''): ?>
      <div class="mt-4 rounded-md border border-linie p-4"><h3 class="mb-2 text-sm font-semibold text-tinte">KI-Empfehlung</h3><div class="whitespace-pre-line text-sm text-tinte"><?= e($kommentar) ?></div>
      <p class="hilfe mt-2">Von der KI aus den Summen erstellt – ohne Zugriff auf einzelne Buchungen.</p></div>
    <?php endif; ?>
  </div>
</section>

<div class="grid gap-5 lg:grid-cols-3">
  <section class="karte lg:col-span-2">
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Posten</th><th class="text-right">Betrag netto</th><th class="text-right">Anteil</th><th>Klasse</th><th class="text-right">Vorjahr</th></tr></thead>
      <tbody>
      <?php foreach ($a['posten'] as $p): ?>
        <tr>
          <td class="text-tinte"><?= e($p['name']) ?></td>
          <td class="text-right tabular-nums"><?= e(Geld::format($p['betrag'])) ?> €</td>
          <td class="text-right tabular-nums"><?= e(number_format($p['anteil'], 1, ',', '')) ?> %</td>
          <td><span class="badge<?= $p['klasse'] === 'A' ? ' badge-akzent' : '' ?>"><?= e($p['klasse']) ?></span></td>
          <td class="text-right tabular-nums"><?= $p['veraenderung'] !== null ? ($p['veraenderung'] >= 0 ? '+' : '') . e(number_format($p['veraenderung'], 1, ',', '')) . ' %' : '–' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <section class="karte">
    <div class="karte-inhalt">
      <h2 class="mb-3 text-base font-semibold text-tinte">Monatsverlauf</h2>
      <ul class="grid gap-1.5 text-sm">
        <?php foreach ($a['monate'] as $m => $betrag): ?>
          <li class="grid grid-cols-[5.5rem_1fr_6rem] items-center gap-2">
            <span class="text-leise"><?= e(Ausgaben::MONAT[$m]) ?></span>
            <span class="h-2 rounded-full bg-papier" aria-hidden="true"><span class="block h-2 rounded-full <?= in_array($m, $a['auffaellig'], true) ? 'bg-akzent' : 'bg-leise/50' ?>" style="width: <?= (int)round($betrag * 100 / $maxMonat) ?>%"></span></span>
            <span class="text-right tabular-nums"><?= e(Geld::format($betrag)) ?> €</span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
