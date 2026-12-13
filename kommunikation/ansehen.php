<?php
declare(strict_types=1);
// Eine E-Mail lesen. HTML-Mails zeigt inhalt.php in einem abgeschotteten Rahmen.
require __DIR__ . '/_kommunikation.php';

if ($konto === null) {
    umleiten('kommunikation/index.php');
}
$uid = (int)($_GET['uid'] ?? 0);
$bilder = !empty($_GET['bilder']);
try {
    $mail = Kommunikation::lesen($konto, $ordner, $uid);
} catch (RuntimeException | EingabeFehler $ex) {
    flash(postfachMeldung($ex), 'fehler');
    umleiten('kommunikation/index.php', ['konto' => $kontoWahl, 'ordner' => $ordner]);
}
$bezug = ['konto' => $kontoWahl, 'ordner' => $ordner, 'uid' => $uid];
$namen = static fn(array $liste): string => implode(', ', array_map(static fn(array $a): string => $a['name'] !== '' ? $a['name'] . ' <' . $a['adresse'] . '>' : $a['adresse'], $liste));
$mitExtern = preg_match('/(src|background)\s*=\s*["\']?\s*https?:|url\(\s*["\']?https?:/i', $mail['html']) === 1;

$titel = $mail['betreff'] !== '' ? $mail['betreff'] : '(ohne Betreff)';
$kopfAktionen = '';
foreach (['antworten' => ['Antworten', 'btn-primaer'], 'allen' => ['Allen antworten', 'btn-rand'], 'weiter' => ['Weiterleiten', 'btn-rand']] as $art => [$text, $stil]) {
    $kopfAktionen .= '<a class="btn ' . $stil . '" href="' . e(url('kommunikation/schreiben.php', $bezug + ['art' => $art])) . '">' . $text . '</a>';
}
$kopfAktionen .= loeschFormular($kontoWahl, $ordner, $uid, '<button class="btn btn-rand" data-bestaetigen="Diese E-Mail in den Papierkorb verschieben?">Löschen</button>');
require __DIR__ . '/../includes/kopf.php';
?>
<p class="mb-4 text-sm"><a class="text-akzent-lesbar underline" href="<?= e(url('kommunikation/index.php', ['konto' => $kontoWahl, 'ordner' => $ordner])) ?>">← <?= e(Kommunikation::ORDNER[$ordner]) ?></a></p>
<section class="karte">
  <dl class="karte-inhalt grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 border-b border-linie text-sm">
    <dt class="text-leise">Von</dt><dd class="break-all"><?= e($mail['von']) ?></dd>
    <dt class="text-leise">An</dt><dd class="break-all"><?= e($namen($mail['an'])) ?></dd>
    <?php if ($mail['cc'] !== []): ?><dt class="text-leise">Kopie</dt><dd class="break-all"><?= e($namen($mail['cc'])) ?></dd><?php endif; ?>
    <?php if ($mail['datum'] !== ''): ?><dt class="text-leise">Datum</dt><dd><?= e(date('d.m.Y H:i', strtotime($mail['datum']))) ?></dd><?php endif; ?>
  </dl>
  <?php if ($mail['anhaenge'] !== []): ?>
    <ul class="flex flex-wrap gap-2 border-b border-linie px-5 py-3" aria-label="Anhänge">
      <?php foreach ($mail['anhaenge'] as $nr => $a): ?>
        <li><a class="btn btn-rand btn-klein" href="<?= e(url('kommunikation/anhang.php', $bezug + ['nr' => $nr])) ?>"><?= e($a['name']) ?> <span class="text-leise">(<?= e(number_format(max(1, strlen($a['inhalt']) / 1024), 0, ',', '.')) ?> KB)</span></a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if ($mail['unvollstaendig']): ?><p class="hinweis hinweis-info m-4">Diese E-Mail ist sehr groß und wurde nur teilweise geladen. Anhänge können unvollständig sein – bitte öffne sie in deinem Mailprogramm.</p><?php endif; ?>
  <?php if ($mail['html'] !== ''): ?>
    <?php if ($mitExtern && !$bilder): ?>
      <p class="flex flex-wrap items-center justify-between gap-2 border-b border-linie bg-papier px-5 py-2.5 text-sm text-leise">Bilder aus dem Internet sind ausgeblendet, damit der Absender nicht sieht, wann du liest.
        <a class="btn btn-rand btn-klein" href="<?= e(url('kommunikation/ansehen.php', $bezug + ['bilder' => 1])) ?>">Bilder laden</a></p>
    <?php endif; ?>
    <iframe class="block h-[70vh] w-full rounded-b-xl bg-white" title="Inhalt der E-Mail" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer"
      src="<?= e(url('kommunikation/inhalt.php', $bezug + ($bilder ? ['bilder' => 1] : []))) ?>"></iframe>
  <?php else: ?>
    <div class="karte-inhalt text-sm leading-relaxed break-words whitespace-pre-wrap"><?= e($mail['text']) ?></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
