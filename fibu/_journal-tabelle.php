<?php
/** Tabelle der Buchungssätze ($journal), optional mit Storno-Knopf ($mitStorno). */
$mitStorno = $mitStorno ?? false;
$belegAnzahl = $fibuArchiv?->anzahlJeBezug('dp_buchung') ?? [];
$dauerMarken = Dauerbuchungen::marken(db(), $orgId, 'dp', array_column($journal, 'id'));
?>
<div class="overflow-x-auto"><table class="tabelle">
  <thead><tr><th>Datum</th><th>Beleg</th><th>Text</th><th>Konto</th><th class="zahl">Soll</th><th class="zahl">Haben</th><?= $mitStorno ? '<th></th>' : '' ?></tr></thead>
  <?php foreach ($journal as $b): $n = count($b['zeilen']); ?>
    <tbody class="<?= $b['storniert'] || $b['storno_von_id'] ? 'text-leise' : '' ?>">
    <?php foreach ($b['zeilen'] as $i => $z): ?>
      <tr>
        <?php if ($i === 0): ?>
          <td rowspan="<?= $n ?>" class="whitespace-nowrap"><?= datumDe($b['datum']) ?></td>
          <td rowspan="<?= $n ?>" class="whitespace-nowrap"><?= e($b['belegnummer']) ?><?= isset($dauerMarken[(int)$b['id']]) ? ' <a class="badge no-underline" href="' . e(url('fibu/dauerbuchung.php', ['id' => $dauerMarken[(int)$b['id']]])) . '" title="Aus einer Dauerbuchung">Dauerbuchung</a>' : '' ?><?= fibuBelegLink($fibuArchiv, $belegAnzahl, 'dp_buchung', (int)$b['id']) ?><?= $b['storniert'] ? ' <span class="badge badge-minus">storniert</span>' : '' ?></td>
          <td rowspan="<?= $n ?>"><?= e($b['text']) ?></td>
        <?php endif; ?>
        <td class="whitespace-nowrap"><span class="font-medium"><?= e($z['nummer']) ?></span> <span class="text-leise"><?= e(kurz($z['bezeichnung'], 34)) ?></span><?= $z['automatisch'] ? ' <span class="text-xs text-leise">(Steuer)</span>' : '' ?></td>
        <td class="zahl"><?= $z['soll'] ? geld($z['soll'], false) : '' ?></td>
        <td class="zahl"><?= $z['haben'] ? geld($z['haben'], false) : '' ?></td>
        <?php if ($mitStorno && $i === 0): ?>
          <td rowspan="<?= $n ?>" class="text-right">
            <?php if (!$b['storniert'] && $b['storno_von_id'] === null): ?>
              <form method="post"><?= csrfFeld() ?><input type="hidden" name="storno" value="<?= (int)$b['id'] ?>"><button class="btn btn-rand btn-klein" data-bestaetigen="Buchung <?= e($b['belegnummer']) ?> stornieren? Es wird eine Gegenbuchung angelegt.">Stornieren</button></form>
            <?php endif; ?>
          </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  <?php endforeach; ?>
</table></div>
