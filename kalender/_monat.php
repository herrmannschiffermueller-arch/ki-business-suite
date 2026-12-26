<?php
// Monatsraster (unter 768 px eine Liste der Tage mit Einträgen). Erwartet $tage, $z, $heute, $adresse, $terminUrl, $zeit.
declare(strict_types=1);
$monat = $z['datum']->format('Y-m');
?>
<div class="hidden grid-cols-7 gap-px px-px pb-1 text-center text-xs font-medium text-leise md:grid" aria-hidden="true">
  <?php foreach (Termine::WOCHENTAGE as $n): ?><span><?= e(mb_substr($n, 0, 2)) ?></span><?php endforeach; ?>
</div>
<ol class="grid grid-cols-1 gap-px overflow-hidden rounded-lg border border-linie bg-linie md:grid-cols-7">
  <?php foreach ($tage as $datum => $liste):
      $istHeute = $datum === $heute;
      $imMonat = str_starts_with($datum, $monat);
      $mehr = max(0, count($liste) - 3);
      $wochentag = Termine::WOCHENTAGE[(int)date('N', strtotime($datum)) - 1];
      ?>
    <li class="flex min-w-0 gap-3 p-2 md:block md:min-h-28 <?= $istHeute ? 'bg-akzent-hauch' : ($imMonat ? 'bg-flaeche' : 'bg-papier') ?><?= $imMonat && ($liste !== [] || $istHeute) ? '' : ' max-md:hidden' ?>"<?= $istHeute ? ' aria-current="date"' : '' ?>>
      <p class="w-16 shrink-0 md:mb-1 md:w-auto">
        <a class="inline-flex min-h-8 items-center gap-1 text-xs font-semibold no-underline hover:underline <?= $istHeute ? 'text-akzent-lesbar' : ($imMonat ? 'text-tinte' : 'text-leise') ?>" href="<?= e(url('kalender/termin.php', ['datum' => $datum])) ?>" title="Neuer Termin am <?= e(datumDe($datum)) ?>">
          <span class="md:sr-only"><?= e(mb_substr($wochentag, 0, 2)) ?></span><?= date('j.', strtotime($datum)) ?><span class="sr-only"> – neuer Termin<?= $istHeute ? ' (heute)' : '' ?></span></a>
      </p>
      <ul class="min-w-0 flex-1 space-y-0.5">
        <?php foreach ($liste as $i => $v): ?>
          <li class="min-w-0<?= $i >= 3 ? ' md:hidden' : '' ?>">
            <a class="block min-h-8 truncate rounded-sm py-1 text-xs no-underline hover:underline md:min-h-0 md:py-0.5 <?= $imMonat ? 'text-tinte' : 'text-leise' ?>" href="<?= e($terminUrl($v)) ?>" title="<?= e(trim($zeit($v, $datum) . ' ' . $v['titel'])) ?>">
              <?php if ((int)$v['freigegeben'] === 1): ?><span class="mr-1 inline-block size-2 rounded-full bg-akzent align-middle" aria-hidden="true"></span><span class="sr-only">Freigegeben: </span><?php endif; ?>
              <?php if ($zeit($v, $datum) !== ''): ?><span class="tabular-nums text-leise"><?= e($zeit($v, $datum)) ?></span> <?php endif; ?><?= e($v['titel']) ?></a>
          </li>
        <?php endforeach; ?>
        <?php if ($mehr > 0): ?><li class="max-md:hidden"><a class="text-xs text-akzent-lesbar" href="<?= e($adresse('tag', $datum)) ?>">+ <?= $mehr ?> weitere</a></li><?php endif; ?>
      </ul>
    </li>
  <?php endforeach; ?>
</ol>
<?php if (array_filter($tage) === []): ?><p class="mt-3 text-sm text-leise">In diesem Zeitraum steht noch kein Termin. <a href="<?= e(url('kalender/termin.php', ['datum' => $z['datum']->format('Y-m-d')])) ?>">Termin anlegen</a></p><?php endif; ?>
<p class="mt-3 flex items-center gap-2 text-xs text-leise"><span class="inline-block size-2 rounded-full bg-akzent" aria-hidden="true"></span> für die Organisation freigegeben</p>
