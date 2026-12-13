<?php
/** Ansicht der Berichtsseite; Variablen aus ctlBericht() in includes/controlling.php. */
$ampel = ['gruen' => ['badge-plus', 'gut'], 'gelb' => ['badge-warn', 'beachten'], 'rot' => ['badge-minus', 'kritisch']];
?>
<p class="hilfe mb-4"><?= e($d['titel'] . ' · ' . $d['zeitraum']) ?></p>
<div class="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
  <?php foreach ($d['kennzahlen'] as $k): ?>
    <?= ctlKachel($k['name'], $k['wert'], ($k['ampel'] !== '' ? '<span class="badge ' . $ampel[$k['ampel']][0] . '">' . $ampel[$k['ampel']][1] . '</span> ' : '') . e($k['zusatz'])) ?>
  <?php endforeach; ?>
</div>
<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel">Hinweise</h2></div>
  <div class="karte-inhalt">
    <ul class="list-disc space-y-1 pl-5 text-sm text-tinte"><?php foreach ($d['hinweise'] as $h): ?><li><?= e($h) ?></li><?php endforeach; ?></ul>
  </div>
</section>
<section class="karte">
  <div class="karte-kopf"><h2 class="karte-titel">Kommentar und PDF</h2></div>
  <div class="karte-inhalt">
    <form method="post" action="?jahr=<?= $jahr ?>&amp;bis=<?= $bis ?>"><?= csrfFeld() ?>
      <label class="label" for="kommentar">Kommentar im Bericht (freiwillig, vor dem Laden änderbar)</label>
      <textarea class="input h-auto min-h-40 py-2" id="kommentar" name="kommentar" rows="8" maxlength="3000"><?= e($kommentar) ?></textarea>
      <p class="hilfe mt-1"><?= $kiDa
          ? 'Die KI erhält nur die Summen des Berichts. Personentabellen bleiben hier, Kunden- und Projektnamen gehen als Platzhalter hinaus.'
          : 'Ohne KI-Modell fasst der Knopf die regelbasierten Hinweise zusammen.' ?> Bitte den Text vor der Weitergabe prüfen.</p>
      <div class="mt-4 flex flex-wrap gap-2">
        <button class="btn btn-primaer" name="aktion" value="pdf">PDF laden</button>
        <button class="btn btn-rand" name="aktion" value="erklaeren">Abweichungen erklären</button>
        <?php if ($mitArchiv): ?><button class="btn btn-rand" name="aktion" value="archiv">Im Archiv ablegen</button><?php endif; ?>
      </div>
    </form>
  </div>
</section>
