<?php
// Wochen- und Tagesansicht als Stundenraster; die Woche ist unter 768 px eine Liste. Erwartet $tage, $z, $ansicht, $heute,
// $adresse, $terminUrl, $zeit.
declare(strict_types=1);
$spalten = [];
foreach ($tage as $datum => $liste) {
    $spalten[$datum] = Termine::raster($liste, new DateTimeImmutable($datum));
}
$woche = $ansicht === 'woche';
$gitter = 'grid-template-columns:3.25rem repeat(' . count($spalten) . ',minmax(0,1fr))';
$prozent = static fn(int $minuten): string => round($minuten / 14.4, 3) . '%';
$uhr = static fn(int $minuten): string => sprintf('%02d:%02d', intdiv($minuten, 60), $minuten % 60);
$kurz = static fn(string $datum): string => mb_substr(Termine::WOCHENTAGE[(int)date('N', strtotime($datum)) - 1], 0, 2) . ' ' . date('j.n.', strtotime($datum));
$neu = static fn(string $datum, int $stunde): string => url('kalender/termin.php', ['datum' => $datum, 'zeit' => sprintf('%02d:00', $stunde), 'ansicht' => $ansicht]);
$art = static fn(array $v): string => (int)$v['freigegeben'] === 1 ? 'border-akzent bg-akzent-hauch' : 'border-linie bg-flaeche';
?>
<div class="relative max-h-[70vh] overflow-y-auto rounded-lg border border-linie bg-flaeche<?= $woche ? ' max-md:hidden' : '' ?>" data-raster>
  <div class="sticky top-0 z-20 border-b border-linie bg-flaeche">
    <div class="grid" style="<?= $gitter ?>">
      <span></span>
      <?php foreach ($spalten as $datum => $s): ?>
        <a class="block truncate border-l border-linie px-1 py-2 text-center text-xs font-semibold no-underline hover:underline <?= $datum === $heute ? 'bg-akzent-hauch text-akzent-lesbar' : 'text-tinte' ?>" href="<?= e($adresse('tag', $datum)) ?>"<?= $datum === $heute ? ' aria-current="date"' : '' ?>><?= e($kurz($datum)) ?></a>
      <?php endforeach; ?>
    </div>
    <?php if (array_filter(array_column($spalten, 'ganztags')) !== []): ?>
      <div class="grid border-t border-linie" style="<?= $gitter ?>">
        <span class="py-1 pr-1 text-right text-[11px] leading-tight text-leise">ganz&shy;tägig</span>
        <?php foreach ($spalten as $s): ?>
          <ul class="min-w-0 space-y-0.5 border-l border-linie p-0.5">
            <?php foreach ($s['ganztags'] as $v): ?><li><a class="block truncate rounded-sm border px-1 py-0.5 text-xs text-tinte no-underline hover:underline <?= $art($v) ?>" href="<?= e($terminUrl($v)) ?>" title="<?= e($v['titel']) ?>"><?= e($v['titel']) ?></a></li><?php endforeach; ?>
          </ul>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <div class="grid" style="<?= $gitter ?>">
    <div aria-hidden="true">
      <?php for ($h = 0; $h < 24; $h++): ?><div class="h-12 pr-1 pt-0.5 text-right text-[11px] tabular-nums text-leise" data-stunde="<?= $h ?>"><?= $uhr($h * 60) ?></div><?php endfor; ?>
    </div>
    <?php foreach ($spalten as $datum => $s): ?>
      <div class="relative min-w-0 border-l border-linie">
        <?php for ($h = 0; $h < 24; $h++): ?>
          <a class="block h-12 border-b border-linie/70 hover:bg-akzent-hauch" href="<?= e($neu($datum, $h)) ?>" tabindex="<?= $h === 9 ? 0 : -1 ?>" aria-label="Neuer Termin am <?= e(datumDe($datum)) ?> um <?= $h ?> Uhr"></a>
        <?php endfor; ?>
        <?php foreach ($s['bloecke'] as $b):
            $v = $b['v'];
            $breite = 100 / $b['spalten'];
            $spanne = $v['start']->format('H:i') . '–' . $v['ende']->format('H:i');
            ?>
          <a class="absolute z-10 overflow-hidden rounded-sm border px-1 text-xs leading-tight text-tinte no-underline hover:z-20 hover:underline <?= $art($v) ?>" style="top:<?= $prozent($b['von']) ?>;height:<?= $prozent($b['bis'] - $b['von']) ?>;left:<?= round($b['spalte'] * $breite, 3) ?>%;width:<?= round($breite, 3) ?>%" href="<?= e($terminUrl($v)) ?>" title="<?= e($spanne . ' ' . $v['titel'] . ($v['ort'] !== '' ? ', ' . $v['ort'] : '')) ?>">
            <span class="font-medium"><?= e($v['titel']) ?></span> <span class="tabular-nums text-leise"><?= e($spanne) ?></span>
            <?php if ((int)$v['freigegeben'] === 1): ?><span class="sr-only">(freigegeben)</span><?php endif; ?></a>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php if ($woche): ?>
  <ol class="divide-y divide-linie overflow-hidden rounded-lg border border-linie bg-flaeche md:hidden">
    <?php foreach ($tage as $datum => $liste): ?>
      <li class="flex gap-3 p-2<?= $datum === $heute ? ' bg-akzent-hauch' : '' ?>">
        <a class="inline-flex min-h-11 w-16 shrink-0 items-center text-xs font-semibold text-tinte no-underline" href="<?= e($adresse('tag', $datum)) ?>"><?= e($kurz($datum)) ?></a>
        <ul class="min-w-0 flex-1">
          <?php foreach ($liste as $v): ?>
            <li><a class="flex min-h-11 items-center gap-2 text-sm text-tinte no-underline" href="<?= e($terminUrl($v)) ?>">
              <span class="shrink-0 tabular-nums text-leise"><?= e($zeit($v, $datum) ?: 'ganzt.') ?></span><span class="min-w-0 truncate"><?= e($v['titel']) ?></span></a></li>
          <?php endforeach; ?>
          <?php if ($liste === []): ?><li><a class="flex min-h-11 items-center text-sm text-leise" href="<?= e(url('kalender/termin.php', ['datum' => $datum, 'ansicht' => $ansicht])) ?>">frei – Termin anlegen</a></li><?php endif; ?>
        </ul>
      </li>
    <?php endforeach; ?>
  </ol>
<?php endif; ?>
<p class="mt-3 text-xs text-leise">Ein Klick auf eine Stunde legt dort einen Termin an. Farbig hinterlegte Termine sind für die Organisation freigegeben.</p>
