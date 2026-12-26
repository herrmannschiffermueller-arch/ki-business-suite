<?php
declare(strict_types=1);
// App „Wissensdatenbank“: Fassungen eines Artikels, Vergleich zweier Fassungen (Zeilen) und Wiederherstellen.
require __DIR__ . '/_wissen.php';

$id = (int)($_GET['id'] ?? 0);
try {
    $artikel = $wissen->artikel($id);
    $fassungen = $wissen->fassungen($id);
} catch (EingabeFehler $ex) {
    flash($ex->getMessage(), 'fehler');
    umleiten('wissen/index.php');
}
$nachId = [];
foreach ($fassungen as $f) {
    $nachId[$f['id']] = $f;
}
$bis = $nachId[(int)($_GET['bis'] ?? 0)] ?? ($fassungen[0] ?? null);
$von = $nachId[(int)($_GET['von'] ?? 0)] ?? ($fassungen[1] ?? null);
$diff = $von !== null && $bis !== null
    ? WissenDiff::zeilen("# " . $von['titel'] . "\n" . $von['text'], "# " . $bis['titel'] . "\n" . $bis['text'])
    : [];
$geaendert = array_filter($diff, fn($z) => $z[0] !== '=');
$protokoll = $istAdmin ? $wissen->protokoll($id) : [];
$aktionen = ['angelegt' => 'Angelegt', 'neue_fassung' => 'Neue Fassung begonnen', 'vorgelegt' => 'Zur Freigabe vorgelegt', 'zurueckgegeben' => 'Zurückgegeben',
    'veroeffentlicht' => 'Veröffentlicht', 'verworfen' => 'Entwurf verworfen', 'geprueft' => 'Prüfung bestätigt', 'ueberholt' => 'Auf „überholt“ gesetzt',
    'eigenschaften' => 'Eigenschaften geändert', 'anhang_hinzugefuegt' => 'Anhang hinzugefügt', 'anhang_entfernt' => 'Anhang entfernt', 'ki_erkennung' => 'KI-Texterkennung'];

$titel = 'Historie: ' . ($artikel['veroeffentlichte_fassung']['titel'] ?? $artikel['offene_fassung']['titel'] ?? $artikel['nummer_text']);
$unter = 'suche';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('wissen/artikel.php', ['id' => $id])) . '">Zum Artikel</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte mb-6">
  <div class="karte-kopf"><h2 class="karte-titel">Fassungen</h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Nr.</th><th>Titel</th><th>Zustand</th><th>Autor</th><th>Geändert</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($fassungen as $f): [$zText, $zKlasse] = wissenZustand($f['zustand']); ?>
      <tr>
        <td><?= (int)$f['nummer'] ?></td>
        <td><?= e($f['titel']) ?><?php if ($f['notiz'] !== ''): ?><span class="block text-xs text-leise">Notiz: <?= e($f['notiz']) ?></span><?php endif; ?></td>
        <td><span class="badge <?= $zKlasse ?>"><?= e($zText) ?></span></td>
        <td><?= e($f['autor_name']) ?></td>
        <td class="whitespace-nowrap tabular-nums"><?= e(wissenZeit($f['geaendert_am'])) ?></td>
        <td class="whitespace-nowrap text-right">
          <a class="btn btn-geist btn-klein" href="<?= e(url('wissen/historie.php', ['id' => $id, 'von' => $f['id']])) ?>#vergleich">Als Alt wählen</a>
          <?php if ($istAdmin && in_array($f['zustand'], ['veroeffentlicht', 'ersetzt'], true) && $artikel['offene_fassung'] === null): ?>
            <form method="post" action="<?= e(url('wissen/artikel.php')) ?>" class="inline"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aktion" value="wiederherstellen"><input type="hidden" name="fassung" value="<?= (int)$f['id'] ?>">
              <button class="btn btn-rand btn-klein" data-bestaetigen="Diese Fassung als neuen Entwurf wiederherstellen?">Wiederherstellen</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>

<section class="karte mb-6" id="vergleich">
  <div class="karte-kopf"><h2 class="karte-titel">Vergleich</h2></div>
  <?php if (count($fassungen) < 2): ?>
    <div class="p-5"><div class="leer">Es gibt nur eine Fassung, nichts zu vergleichen.</div></div>
  <?php else: ?>
    <form method="get" class="flex flex-wrap items-end gap-3 border-b border-linie p-4">
      <input type="hidden" name="id" value="<?= $id ?>">
      <div><label class="label" for="von">Alt</label><select class="select w-64" id="von" name="von"><?php foreach ($fassungen as $f): ?><option value="<?= (int)$f['id'] ?>" <?= $von !== null && $von['id'] === $f['id'] ? 'selected' : '' ?>>Fassung <?= (int)$f['nummer'] ?> · <?= e(wissenZustand($f['zustand'])[0]) ?></option><?php endforeach; ?></select></div>
      <div><label class="label" for="bis">Neu</label><select class="select w-64" id="bis" name="bis"><?php foreach ($fassungen as $f): ?><option value="<?= (int)$f['id'] ?>" <?= $bis !== null && $bis['id'] === $f['id'] ? 'selected' : '' ?>>Fassung <?= (int)$f['nummer'] ?> · <?= e(wissenZustand($f['zustand'])[0]) ?></option><?php endforeach; ?></select></div>
      <button class="btn btn-rand">Vergleichen</button>
    </form>
    <?php if ($geaendert === []): ?>
      <div class="p-5"><div class="leer">Die beiden Fassungen sind im Text gleich.</div></div>
    <?php else: ?>
      <pre class="m-0 overflow-x-auto p-4 font-mono text-xs leading-relaxed"><?php foreach ($diff as [$zeichen, $zeile]): ?><span class="block whitespace-pre-wrap px-2 <?= $zeichen === '+' ? 'bg-plus/10 text-plus' : ($zeichen === '-' ? 'bg-minus/10 text-minus' : 'text-leise') ?>"><?= e($zeichen === '=' ? '  ' . $zeile : $zeichen . ' ' . $zeile) ?></span><?php endforeach; ?></pre>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php if ($istAdmin): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Protokoll</h2></div>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Zeitpunkt</th><th>Aktion</th><th>Benutzer</th></tr></thead>
      <tbody>
      <?php foreach ($protokoll as $p): ?>
        <tr><td class="whitespace-nowrap tabular-nums"><?= e(wissenZeit($p['zeit'])) ?></td><td><?= e($aktionen[$p['aktion']] ?? $p['aktion']) ?></td><td><?= e($p['benutzer_name']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
