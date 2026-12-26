<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht();
$euer = $modus === 'euer'; // EÜR: AfA wird gerechnet und je Jahr festgeschrieben statt gebucht

$anlagen = new Anlagen(db(), $orgId);
$jahre = new DpJahre(db(), $orgId);
$jahrDs = $euer ? null : dpJahr($jahre);
$jahr = $euer ? fibuJahr() : (int)($jahrDs['jahr'] ?? date('Y'));

if (istPost() && $euer) {
    csrfPruefen();
    try {
        if (isset($_POST['festschreiben'])) {
            $anlagen->festschreiben((int)$_POST['festschreiben']);
            flash('AfA ' . (int)$_POST['festschreiben'] . ' ist festgeschrieben.');
        } elseif (isset($_POST['aufheben'])) {
            $anlagen->festschreibungAufheben((int)$_POST['aufheben']);
            flash('Festschreibung ' . (int)$_POST['aufheben'] . ' aufgehoben.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/anlagen.php', ['jahr' => (int)($_POST['festschreiben'] ?? $_POST['aufheben'] ?? $jahr)]);
}

if (istPost()) {
    csrfPruefen();
    $buchJahr = (int)($_POST['buchen'] ?? 0);
    try {
        $n = $anlagen->buchen($buchJahr);
        flash($n === 0 ? 'Für ' . $buchJahr . ' ist keine AfA offen.' : 'AfA ' . $buchJahr . ' gebucht: ' . $n . ($n === 1 ? ' Buchung' : ' Buchungen') . ' zum 31.12., zu sehen im Journal.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/anlagen.php', ['jahr' => $buchJahr]);
}

$spiegel = $anlagen->spiegel($jahr);
$summen = ['ak' => 0, 'afa_vorher' => 0, 'afa' => 0, 'abgang' => 0, 'rest' => 0];
foreach ($spiegel as $z) {
    foreach ($summen as $k => $_) {
        $summen[$k] += $z[$k];
    }
}

if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="anlagenspiegel-' . $jahr . '.csv"');
    $aus = fopen('php://output', 'w');
    fwrite($aus, "\xEF\xBB\xBF");
    $zelle = fn($wert) => is_string($wert) && preg_match('/^[=+\-@]/', $wert) ? "'" . $wert : $wert; // Formel-Einschleusung verhindern
    $konten = fn(array $werte) => $euer ? [] : $werte; // Sachkonten gibt es nur in der Doppik
    fputcsv($aus, ['Nummer', 'Bezeichnung', 'Anschaffung', 'Art', 'Nutzungsdauer (Jahre)', ...$konten(['Anlagekonto', 'AfA-Konto']), 'Anschaffungskosten', "AfA bis " . ($jahr - 1), "AfA $jahr", "Abgang $jahr", "Restbuchwert 31.12.$jahr", 'Abgang am'], ';');
    foreach ($spiegel as $z) {
        $a = $z['anlage'];
        fputcsv($aus, array_map($zelle, [$a['nummer'], $a['bezeichnung'], datumDe($a['datum']), Anlagen::METHODEN[$a['methode']], (int)$a['nd'], ...$konten([$a['anlage_konto'], $a['afa_konto']]),
            Geld::format($z['ak']), Geld::format($z['afa_vorher']), Geld::format($z['afa']), Geld::format($z['abgang']), Geld::format($z['rest']), $a['abgang_am'] ? datumDe($a['abgang_am']) : '']), ';');
    }
    fclose($aus);
    exit;
}

$offen = $jahrDs !== null ? $anlagen->vorschau($jahr) : [];
$fehlend = $offen !== [] ? $anlagen->offeneJahreVor($jahr) : [];
$gesperrt = (int)($jahrDs['gesperrt'] ?? 0) === 1;
$posten = $anlagen->euerPosten($jahr);
$fest = $euer && in_array($jahr, $anlagen->festgeschrieben(), true);
$abweichung = $euer ? $anlagen->abstimmung($jahr) : null;

$titel = 'Anlagen und Abschreibungen';
$unter = 'anlagen';
$kopfAktionen = ($euer ? jahrAuswahl(euerJahre($orgId), $jahr) : ($jahrDs !== null ? jahrAuswahl(array_column($jahre->liste(), 'jahr'), $jahr) : ''))
    . ($spiegel !== [] ? '<a class="btn btn-rand" href="' . e(url('fibu/anlagen.php', ['jahr' => $jahr, 'export' => 1])) . '">CSV-Export</a>' : '')
    . '<a class="btn btn-primaer" href="' . e(url('fibu/anlage.php')) . '">Neue Anlage</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($euer): ?>
<p class="mb-4 max-w-[62ch] text-base text-leise">Wirtschaftsgüter einmal erfassen, die Abschreibung zählt jedes Jahr von selbst als Betriebsausgabe. Den Kauf unter <a class="text-akzent-lesbar underline underline-offset-2" href="<?= e(url('fibu/buchen.php')) ?>">Neue Buchung</a> auf „<?= e(Fibu::ANLAGE_KATEGORIE) ?>“ erfassen: Die Vorsteuer zählt sofort, der Nettobetrag nur über die AfA.</p>
<?php else: ?>
<p class="mb-4 max-w-3xl text-sm text-leise">Wirtschaftsgüter einmal erfassen, die Abschreibung wird gerechnet und je Geschäftsjahr mit einem Klick zum 31.12. gebucht. Die Anschaffung selbst wird wie gewohnt unter „Buchen“ erfasst.</p>
<?php endif; ?>
<?php if ($abweichung !== null): ?>
  <div class="hinweis hinweis-warn mb-5 max-w-3xl">Für <?= $jahr ?> sind <?= geld($abweichung['gebucht']) ?> netto als „<?= e(Fibu::ANLAGE_KATEGORIE) ?>“ gebucht, im Verzeichnis stehen <?= geld($abweichung['erfasst']) ?> Anschaffungskosten. Bitte Buchungen und Anlagen abgleichen.</div>
<?php endif; ?>
<?php if ($euer && ($posten['afa'] !== 0 || $posten['restbuchwert'] !== 0 || $fest)): ?>
<section class="karte mb-6 max-w-3xl">
  <div class="karte-kopf"><h2 class="karte-titel">Betriebsausgaben <?= $jahr ?> aus dem Verzeichnis</h2><?= $fest ? '<span class="badge badge-plus">festgeschrieben</span>' : '' ?></div>
  <table class="tabelle"><tbody>
    <tr><td>Absetzung für Abnutzung (AfA)</td><td class="zahl"><?= geld($posten['afa']) ?></td></tr>
    <?php if ($posten['restbuchwert'] !== 0): ?><tr><td>Restbuchwert abgegangener Anlagen</td><td class="zahl"><?= geld($posten['restbuchwert']) ?></td></tr><?php endif; ?>
  </tbody></table>
  <?php if ($fest || $jahr < (int)date('Y')): ?>
  <form method="post" class="flex flex-wrap items-center justify-between gap-3 border-t border-linie px-5 py-4"><?= csrfFeld() ?>
    <p class="max-w-[52ch] text-sm text-leise"><?= $fest ? 'Anlagen, die ' . $jahr . ' berühren, lassen sich nicht ändern.' : 'Nach der Abgabe der Erklärung festschreiben, damit sich die AfA ' . $jahr . ' nicht mehr ändert.' ?></p>
    <?php if ($fest): ?>
      <button class="btn btn-rand" name="aufheben" value="<?= $jahr ?>" data-bestaetigen="Festschreibung <?= $jahr ?> aufheben?">Festschreibung aufheben</button>
    <?php else: ?>
      <button class="btn btn-primaer" name="festschreiben" value="<?= $jahr ?>" data-bestaetigen="AfA <?= $jahr ?> festschreiben?">AfA <?= $jahr ?> festschreiben</button>
    <?php endif; ?>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if (!$euer && $jahrDs === null): ?><div class="hinweis hinweis-info mb-5 max-w-3xl">Noch kein Geschäftsjahr angelegt.</div><?php endif; ?>

<?php if ($offen !== []): ?>
<section class="karte mb-6 max-w-3xl">
  <div class="karte-inhalt">
    <h2 class="font-kopf text-base font-semibold text-tinte">Offene AfA <?= $jahr ?></h2>
    <?php if ($fehlend !== []): ?><div class="hinweis hinweis-warn mt-3">Auch für <?= e(implode(', ', $fehlend)) ?> ist noch AfA offen. Bitte die früheren Jahre zuerst buchen.</div><?php endif; ?>
    <?php if ($gesperrt): ?><div class="hinweis hinweis-info mt-3">Das Geschäftsjahr <?= $jahr ?> ist gesperrt. Zum Buchen unter „Jahresabschluss“ wieder öffnen.</div><?php endif; ?>
  </div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Anlage</th><th>Buchung (Soll an Haben)</th><th class="zahl">AfA <?= $jahr ?></th></tr></thead>
    <tbody>
    <?php foreach ($offen as ['anlage' => $a, 'betrag' => $betrag]): ?>
      <tr><td><?= e($a['bezeichnung']) ?></td><td class="text-leise"><?= e($a['afa_konto']) ?> an <?= e($a['anlage_konto']) ?></td><td class="zahl"><?= geld($betrag, false) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="summe"><td colspan="2">Summe</td><td class="zahl"><?= geld(array_sum(array_column($offen, 'betrag')), false) ?></td></tr></tfoot>
  </table></div>
  <?php if (!$gesperrt): ?>
  <form method="post" class="flex justify-end border-t border-linie px-5 py-4"><?= csrfFeld() ?>
    <button class="btn btn-primaer" name="buchen" value="<?= $jahr ?>" data-bestaetigen="AfA <?= $jahr ?> jetzt zum 31.12.<?= $jahr ?> buchen?">AfA <?= $jahr ?> buchen</button>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="karte">
  <?php if ($spiegel === []): ?>
    <div class="p-5"><div class="leer">Keine Anlagen für <?= $jahr ?>. Erfassen Sie zum Beispiel Computer, Büromöbel, Maschinen oder Fahrzeuge.</div></div>
  <?php else: ?>
    <div class="karte-inhalt"><h2 class="font-kopf text-base font-semibold text-tinte">Anlagenspiegel <?= $jahr ?></h2></div>
    <div class="overflow-x-auto"><table class="tabelle min-w-[860px]">
      <thead><tr><th>Anlage</th><th>Angeschafft</th><th class="zahl">Anschaffung</th><th class="zahl">AfA bis <?= $jahr - 1 ?></th><th class="zahl">AfA <?= $jahr ?></th><th class="zahl">Abgang</th><th class="zahl">Restwert 31.12.</th></tr></thead>
      <tbody>
      <?php foreach ($spiegel as $z): $a = $z['anlage']; ?>
        <tr>
          <td><a class="font-medium underline-offset-2 hover:underline" href="<?= e(url('fibu/anlage.php', ['id' => (int)$a['id']])) ?>"><?= e($a['bezeichnung']) ?></a><br>
            <span class="text-xs text-leise"><?= e($a['nummer']) ?> · <?= e(Anlagen::METHODEN[$a['methode']]) ?><?= in_array($a['methode'], ['linear', 'degressiv'], true) ? ', ' . (int)$a['nd'] . ((int)$a['nd'] === 1 ? ' Jahr' : ' Jahre') : '' ?></span>
            <?php if ($a['abgang_am']): ?> <span class="badge">Abgang <?= datumDe($a['abgang_am']) ?></span><?php endif; ?></td>
          <td class="whitespace-nowrap"><?= datumDe($a['datum']) ?></td>
          <td class="zahl"><?= geld($z['ak'], false) ?></td>
          <td class="zahl"><?= geld($z['afa_vorher'], false) ?></td>
          <td class="zahl"><?= geld($z['afa'], false) ?><?= $z['gebucht'] ? '<br><span class="badge badge-plus">gebucht</span>' : '' ?></td>
          <td class="zahl"><?= geld($z['abgang'], false) ?></td>
          <td class="zahl font-medium"><?= geld($z['rest'], false) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="summe"><td colspan="2">Summe</td><?php foreach ($summen as $s): ?><td class="zahl"><?= geld($s, false) ?></td><?php endforeach; ?></tr></tfoot>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
