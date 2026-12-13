<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$aus = new Ausschreibungen(db(), $ich['org_id']);
$liste = $aus->liste();
$heute = date('Y-m-d');

$titel = 'Ausschreibungen';
$app = 'ausschreibungen';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('ausschreibungen/bearbeiten.php')) . '">Neue Ausschreibung</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Noch keine Ausschreibungen. Lege einen Bedarf mit gewichteten Zuschlagskriterien an; die KI schreibt die Unterlagen, die Auswertung bewertet die Angebote nachvollziehbar.</div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Ausschreibung</th><th>Frist</th><th class="text-right">Bieter</th><th class="text-right">Angebote</th><th>Gewichte (Preis/Qual./Lief./Nachh.)</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($liste as $a): $abgelaufen = $a['status'] === 'veroeffentlicht' && $a['frist'] !== null && $a['frist'] < $heute; ?>
        <tr data-href="<?= e(url('ausschreibungen/ansehen.php', ['id' => $a['id']])) ?>" class="cursor-pointer">
          <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('ausschreibungen/ansehen.php', ['id' => $a['id']])) ?>"><?= e($a['titel']) ?></a></td>
          <td class="whitespace-nowrap<?= $abgelaufen ? ' font-medium text-minus' : ' text-leise' ?>"><?= $a['frist'] ? e(date('d.m.Y', strtotime($a['frist']))) . ($abgelaufen ? ' (abgelaufen)' : '') : '–' ?></td>
          <td class="text-right tabular-nums"><?= (int)$a['bieter'] ?></td>
          <td class="text-right tabular-nums"><?= (int)$a['angebote'] ?></td>
          <td class="tabular-nums text-leise"><?= e(implode(' / ', Ausschreibungen::gewichte($a))) ?></td>
          <td><span class="badge<?= in_array($a['status'], ['veroeffentlicht', 'ausgewertet'], true) ? ' badge-akzent' : '' ?>"><?= e(Ausschreibungen::STATUS[$a['status']]) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
