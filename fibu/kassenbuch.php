<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht();

$kassenbuch = new Kassenbuch(db(), $ich['org']);
$kassen = $kassenbuch->kassen();
$jahre = $modus === 'doppik' ? array_map('intval', array_column((new DpJahre(db(), $orgId))->liste(), 'jahr')) : euerJahre($orgId);
$jahr = in_array(fibuJahr(), $jahre, true) ? fibuJahr() : ($jahre[0] ?? (int)date('Y'));
$monat = max(0, min(12, (int)($_GET['monat'] ?? 0)));
$kasse = isset($kassen[(int)($_GET['kasse'] ?? 0)]) ? (int)$_GET['kasse'] : (int)(array_key_first($kassen) ?? 0);
$buch = $kasse && $jahre !== [] ? $kassenbuch->lies($jahr, $kasse, $monat) : null;
$monate = [0 => 'Ganzes Jahr', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$buchenSeite = $modus === 'doppik' ? 'fibu/dp-buchen.php' : 'fibu/buchen.php';

$titel = 'Kassenbuch';
$unter = 'kassenbuch';
if ($buch) {
    $kopfAktionen = '<button type="button" class="btn btn-rand nicht-drucken" data-drucken>Drucken</button>';
}
require __DIR__ . '/../includes/kopf.php';

if ($jahre === []): ?>
  <div class="leer">Noch kein Geschäftsjahr angelegt. <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/jahre.php')) ?>">Geschäftsjahr anlegen</a></div>
<?php elseif (!$buch): ?>
  <div class="leer">Es gibt noch keine Kasse.
    <a class="text-akzent-lesbar underline" href="<?= e(url($modus === 'doppik' ? 'fibu/kontenplan.php' : 'fibu/stammdaten.php')) ?>">Kasse anlegen</a></div>
<?php else: ?>
  <form method="get" class="nicht-drucken mb-5 flex flex-wrap items-end gap-3">
    <div><label class="label" for="kb-jahr">Jahr</label>
      <select class="select w-28" id="kb-jahr" name="jahr" data-auto-absenden><?= optionen(array_combine($jahre, $jahre), $jahr) ?></select></div>
    <div><label class="label" for="kb-monat">Monat</label>
      <select class="select w-44" id="kb-monat" name="monat" data-auto-absenden><?= optionen($monate, $monat) ?></select></div>
    <?php if (count($kassen) > 1): ?>
      <div><label class="label" for="kb-kasse">Kasse</label>
        <select class="select w-56 max-w-full" id="kb-kasse" name="kasse" data-auto-absenden><?= optionen($kassen, $kasse) ?></select></div>
    <?php endif; ?>
    <noscript><button class="btn btn-rand">Zeigen</button></noscript>
  </form>
  <p class="mb-4 text-sm text-leise"><?= e($kassen[$kasse]) ?> · <?= datumDe($buch['von']) ?> bis <?= datumDe($buch['bis']) ?></p>

  <?php if ($buch['negativ']): ?><div class="hinweis hinweis-info mb-5">Der Kassenbestand ist in diesem Zeitraum negativ. Bargeld kann nicht unter null fallen: Meist fehlt eine Einnahme, <?= $modus === 'doppik' ? 'eine Einlage oder ' : '' ?>eine Abhebung von der Bank, oder ein Datum ist falsch.<?php if ($modus === 'euer'): ?> <a class="underline" href="<?= e(url('fibu/umbuchen.php')) ?>">Abhebung umbuchen</a><?php endif; ?></div><?php endif; ?>
  <?php if ($buch['eroeffnung_fehlt']): ?><div class="hinweis hinweis-info mb-5">Im Vorjahr blieb ein Kassenbestand, für <?= $jahr ?> fehlt aber der Anfangsbestand.
    <a class="underline" href="<?= e(url('fibu/abschluss.php', ['jahr' => $jahr - 1])) ?>">Anfangsbestände übernehmen</a></div><?php endif; ?>

  <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
    <?= kennzahl('Anfangsbestand', geld($buch['anfang'])) ?>
    <?= kennzahl('Einnahmen', geld($buch['einnahmen'])) ?>
    <?= kennzahl('Ausgaben', geld($buch['ausgaben'])) ?>
    <?= kennzahl('Endbestand', geld($buch['ende']), '', $buch['ende'] < 0 ? 'minus' : '') ?>
  </div>

  <section class="karte"><div class="overflow-x-auto" tabindex="0" role="region" aria-label="Kassenbewegungen"><table class="tabelle max-sm:text-[13px] max-sm:[&_td]:px-2 max-sm:[&_th]:px-2">
    <thead><tr><th class="max-sm:hidden">Datum</th><th class="max-sm:hidden">Beleg</th><th>Text</th><th class="zahl max-sm:hidden">Einnahme</th><th class="zahl max-sm:hidden">Ausgabe</th><th class="zahl sm:hidden">Betrag</th><th class="zahl">Bestand</th></tr></thead>
    <tbody>
      <tr><td class="whitespace-nowrap max-sm:hidden"><?= datumDe($buch['von']) ?></td><td class="max-sm:hidden"></td><td class="text-leise">Anfangsbestand</td><td class="max-sm:hidden"></td><td class="max-sm:hidden"></td><td class="sm:hidden"></td><td class="zahl whitespace-nowrap"><?= geld($buch['anfang'], false) ?></td></tr>
      <?php foreach ($buch['zeilen'] as $z): ?>
        <tr>
          <td class="whitespace-nowrap max-sm:hidden"><?= datumDe($z['datum']) ?></td>
          <td class="whitespace-nowrap max-sm:hidden"><?= e($z['belegnummer']) ?></td>
          <?php // Am Handy stehen Datum und Beleg unter dem Text, Einnahme und Ausgabe in einer Spalte mit Vorzeichen ?>
          <td class="hyphens-auto max-sm:[overflow-wrap:anywhere] sm:min-w-40"><?= e($z['text']) ?><span class="block text-xs text-leise sm:hidden"><?= datumDe($z['datum']) ?><span class="block whitespace-nowrap"><?= e($z['belegnummer']) ?></span></span></td>
          <td class="zahl whitespace-nowrap max-sm:hidden"><?= $z['ein'] ? geld($z['ein'], false) : '' ?></td>
          <td class="zahl whitespace-nowrap max-sm:hidden"><?= $z['aus'] ? geld($z['aus'], false) : '' ?></td>
          <td class="zahl whitespace-nowrap sm:hidden"><?= geld($z['ein'] - $z['aus'], false) ?></td>
          <td class="zahl whitespace-nowrap<?= $z['negativ'] ? ' font-semibold text-minus' : '' ?>"><?= geld($z['bestand'], false) ?></td>
        </tr>
      <?php endforeach; ?>
      <tr class="summe"><td class="max-sm:hidden"></td><td class="max-sm:hidden"></td><td>Summe und Endbestand</td><td class="zahl whitespace-nowrap max-sm:hidden"><?= geld($buch['einnahmen'], false) ?></td><td class="zahl whitespace-nowrap max-sm:hidden"><?= geld($buch['ausgaben'], false) ?></td><td class="zahl whitespace-nowrap sm:hidden"><?= geld($buch['einnahmen'] - $buch['ausgaben'], false) ?></td><td class="zahl whitespace-nowrap"><?= geld($buch['ende'], false) ?></td></tr>
    </tbody>
  </table></div></section>
  <?php if ($buch['zeilen'] === []): ?><p class="mt-4 text-sm text-leise">Keine Bargeld-Bewegungen in diesem Zeitraum.</p><?php endif; ?>
  <p class="nicht-drucken mt-4 text-sm text-leise">Erfasst wird in der FIBU: <a class="text-akzent-lesbar underline" href="<?= e(url($buchenSeite)) ?>">Neue Buchung</a><?php if ($modus === 'euer'): ?> · <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/umbuchen.php')) ?>">Umbuchen (Bank ↔ Kasse)</a><?php endif; ?></p>
<?php endif;
require __DIR__ . '/../includes/fuss.php';
