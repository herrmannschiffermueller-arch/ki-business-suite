<?php
// Jahresabschluss: Prüfliste, Anfangsbestände für das Folgejahr (Doppik), Abschließen, PDF-Ablage und Wiederöffnen.
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht();

$doppik = $modus === 'doppik';
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$abschluss = new Jahresabschluss(db(), $ich['org'], (int)$ich['benutzer_id']);
$jahre = $abschluss->jahre();
// Ohne Auswahl: das älteste abgelaufene Jahr, das noch offen ist
$offene = $abschluss->offeneJahre();
$jahr = in_array((int)($_GET['jahr'] ?? 0), $jahre, true) ? (int)$_GET['jahr'] : ($offene !== [] ? min($offene) : ($jahre[0] ?? 0));
$vortrag = $doppik ? new DpVortrag(db(), $ich['org']) : null;

/** Legt die PDFs ab und gibt den Zusatz für die Meldung zurück; ein Fehler ändert nichts am Abschluss. */
$ablegen = static function (int $j) use ($abschluss, $fibuArchiv): string {
    try {
        $abschluss->ablegen($j, $fibuArchiv);
        return ' Die PDFs für Finanzamt und Steuerberater liegen im Archiv.';
    } catch (EingabeFehler | RuntimeException $ex) {
        error_log('[KBS] Jahresabschluss ' . $j . ', Ablage im Archiv: ' . $ex->getMessage());
        return ' Die PDFs konnten nicht vollständig im Archiv abgelegt werden. Bitte unten „PDFs ablegen“ wählen.';
    }
};

if (istPost()) {
    csrfPruefen();
    $pj = (int)($_POST['jahr'] ?? 0);
    try {
        $dpZeile = $doppik ? ((new DpJahre(db(), $orgId))->nachJahr($pj) ?? throw new EingabeFehler('Geschäftsjahr nicht gefunden.')) : null;
        switch ((string)($_POST['aktion'] ?? '')) {
            case 'abschliessen':
                $abschluss->abschliessen($pj);
                flash("Das Jahr $pj ist abgeschlossen." . ($fibuArchiv !== null ? $ablegen($pj) : ''));
                break;
            case 'oeffnen':
                $abschluss->oeffnen($pj, (string)($_POST['grund'] ?? ''));
                flash("Das Jahr $pj ist wieder offen." . ($doppik ? '' : ' Die Abschreibungen bleiben festgeschrieben, aufheben lässt sich das unter „Anlagen“.'));
                break;
            case 'ablegen':
                if ($fibuArchiv !== null) {
                    flash("Jahresabschluss $pj:" . $ablegen($pj));
                }
                break;
            case 'vortragen':
                if ($dpZeile !== null) {
                    $n = $vortrag->buchen((int)$dpZeile['id']);
                    flash($n === 0 ? 'Die Anfangsbestände ' . ($pj + 1) . ' stimmen schon.' : 'Anfangsbestände ' . ($pj + 1) . ' gebucht: ' . $n . ($n === 1 ? ' Konto' : ' Konten') . ', zu sehen im Journal zum 01.01.');
                }
                break;
            case 'ergebniskonto':
                if ($dpZeile !== null) {
                    $vortrag->setzeErgebnisKonto($dpZeile, (string)($_POST['konto'] ?? ''));
                    flash('Konto für das Jahresergebnis gespeichert.');
                }
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/abschluss.php', ['jahr' => $pj]);
}

$titel = 'Jahresabschluss';
$unter = 'abschluss';
if ($jahre !== []) {
    $kopfAktionen = jahrAuswahl($jahre, $jahr);
}
require __DIR__ . '/../includes/kopf.php';
if ($jahre === []): ?>
  <div class="leer">Es gibt noch kein Geschäftsjahr. <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/jahre.php')) ?>">Geschäftsjahr anlegen</a></div>
<?php
    require __DIR__ . '/../includes/fuss.php';
    return;
endif;

$zu = $abschluss->istAbgeschlossen($jahr);
$protokoll = $abschluss->protokoll($jahr);
$letzter = $protokoll[0] ?? null;
$felder = csrfFeld() . '<input type="hidden" name="jahr" value="' . $jahr . '">';
$zeit = fn(string $z) => date('d.m.Y, H:i', strtotime($z)) . ' Uhr';
?>
<div class="max-w-4xl space-y-6">
<?php if ($zu): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel"><?= $jahr ?> ist abgeschlossen</h2><span class="badge badge-plus">gesperrt</span></div>
    <div class="karte-inhalt space-y-4">
      <p class="max-w-[62ch]"><?= $letzter !== null && $letzter['aktion'] === 'abgeschlossen' ? 'Abgeschlossen am ' . e($zeit($letzter['erstellt_am'])) . ($letzter['benutzer'] ? ' von ' . e($letzter['benutzer']) : '') . '.' : 'Dieses Jahr wurde früher von Hand gesperrt.' ?>
        Das Jahr nimmt keine Buchungen und Stornos mehr an.</p>
      <div class="flex flex-wrap items-center gap-3">
        <?php if ($fibuArchiv !== null && Jahresabschluss::abgelegt($letzter)): ?>
          <?php foreach (array_combine(array_values(FibuPdf::VARIANTEN), explode(',', $letzter['archiv_ids'])) as $name => $aid): ?>
            <a class="btn btn-rand" href="<?= e(url('archiv/eintrag.php', ['id' => $aid])) ?>">PDF für <?= $name === 'Finanzamt' ? 'das Finanzamt' : 'den Steuerberater' ?></a>
          <?php endforeach; ?>
        <?php else: ?>
          <?php if ($fibuArchiv !== null && $letzter !== null && $letzter['aktion'] === 'abgeschlossen'): ?>
            <form method="post"><?= $felder ?><button class="btn btn-primaer" name="aktion" value="ablegen">PDFs ablegen</button></form>
          <?php endif; ?>
          <a class="btn btn-rand" href="<?= e(url('fibu/pdf.php', ['jahr' => $jahr])) ?>">PDF erstellen</a>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($istAdmin): ?>
      <details class="border-t border-linie px-5 py-4">
        <summary class="cursor-pointer font-medium text-tinte">Jahr wieder öffnen</summary>
        <form method="post" class="mt-3 space-y-3"><?= $felder ?>
          <p class="max-w-[62ch] text-sm text-leise">Nur nötig, wenn im alten Jahr noch etwas zu ändern ist. Grund, Zeitpunkt und Name werden protokolliert.<?= $doppik ? ' Die Anfangsbestände im Folgejahr bleiben und werden beim nächsten Abschluss angepasst.' : '' ?></p>
          <div><label class="label" for="grund">Grund</label><input class="input" id="grund" name="grund" maxlength="500" required></div>
          <button class="btn btn-gefahr" name="aktion" value="oeffnen" data-bestaetigen="Das Jahr <?= $jahr ?> wieder öffnen?">Jahr <?= $jahr ?> wieder öffnen</button>
        </form>
      </details>
    <?php endif; ?>
  </section>
<?php else:
    $liste = $abschluss->pruefliste($jahr);
    $rang = ['blockiert' => 0, 'hinweis' => 1, 'ok' => 2];
    usort($liste, fn($a, $b) => $rang[$a['stufe']] <=> $rang[$b['stufe']]);
    $blockiert = count(array_filter($liste, fn($p) => $p['stufe'] === 'blockiert'));
    $marke = ['blockiert' => ['badge-minus', 'zu klären'], 'hinweis' => ['badge-warn', 'ansehen'], 'ok' => ['badge-plus', 'erledigt']];
    ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Prüfliste <?= $jahr ?></h2></div>
    <ul class="divide-y divide-linie">
      <?php foreach ($liste as $p): [$klasse, $wort] = $marke[$p['stufe']]; ?>
        <li class="flex flex-col gap-2 px-5 py-3 sm:flex-row sm:items-start sm:gap-4">
          <span class="shrink-0 sm:w-24"><span class="badge <?= $klasse ?>"><?= $wort ?></span></span>
          <div class="min-w-0 flex-1">
            <p class="<?= $p['stufe'] === 'ok' ? '' : 'font-medium text-tinte' ?>"><?= e($p['titel']) ?></p>
            <?php if ($p['text'] !== ''): ?><p class="mt-0.5 max-w-[62ch] text-sm text-leise"><?= e($p['text']) ?></p><?php endif; ?>
          </div>
          <?php if ($p['link'] !== null): ?><a class="shrink-0 text-sm text-akzent-lesbar underline" href="<?= e(url($p['link'][0], $p['link'][1])) ?>"><?= e($p['link'][2]) ?></a><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <div class="flex flex-col gap-4 border-t border-linie px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
      <p class="max-w-[56ch] text-sm text-leise">
        <?php if ($blockiert > 0): ?>Abschließen geht, sobald <?= $blockiert === 1 ? 'der offene Punkt geklärt ist' : 'die ' . $blockiert . ' offenen Punkte geklärt sind' ?>.
        <?php elseif (!$istAdmin): ?>Alles Nötige ist geklärt. Abschließen kann ein Administrator.
        <?php else: ?>Der Abschluss <?= $doppik ? 'überträgt die Endbestände nach ' . ($jahr + 1) . ' und' : 'schreibt die Abschreibungen fest und' ?> sperrt <?= $jahr ?> für Buchungen.<?= $fibuArchiv !== null ? ' Die PDFs kommen ins Archiv.' : '' ?> Die Übermittlung ans Finanzamt (<?= $doppik ? 'E-Bilanz' : 'ELSTER' ?>) ersetzt er nicht.<?php endif; ?>
      </p>
      <?php if ($istAdmin && $blockiert === 0): ?>
        <form method="post" class="shrink-0"><?= $felder ?><button class="btn btn-primaer" name="aktion" value="abschliessen" data-bestaetigen="Das Jahr <?= $jahr ?> abschließen und für Buchungen sperren?">Jahr <?= $jahr ?> abschließen</button></form>
      <?php endif; ?>
    </div>
  </section>
<?php endif; ?>

<?php if ($vortrag !== null):
    $dpZeile = (new DpJahre(db(), $orgId))->nachJahr($jahr);
    $stand = $vortrag->stand($dpZeile);
    $folge = $jahr + 1;
    $sh = fn(int $c) => $c === 0 ? '–' : geld(abs($c), false) . ($c > 0 ? ' S' : ' H');
    ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Anfangsbestände <?= $folge ?></h2>
      <?php if ($stand['zeilen'] !== []): ?><span class="badge <?= $stand['offen'] === 0 ? 'badge-plus' : ($stand['gebucht'] ? 'badge-warn' : 'badge-blau') ?>"><?= $stand['offen'] === 0 ? 'aktuell' : ($stand['gebucht'] ? 'veraltet' : 'noch nicht übernommen') ?></span><?php endif; ?>
    </div>
    <?php if ($stand['zeilen'] === []): ?>
      <div class="p-5"><div class="leer">In <?= $jahr ?> gibt es keine Bestände, die zu übernehmen wären.</div></div>
    <?php else: ?>
      <div class="karte-inhalt space-y-4">
        <p class="max-w-[62ch] text-sm"><?php
          if ($stand['offen'] === 0) {
              echo 'Die Endbestände ' . $jahr . ' sind in ' . $folge . ' gebucht.' . ($zu ? '' : ' Ändert sich ' . $jahr . ' noch, lassen sie sich hier anpassen.');
          } elseif ($stand['gebucht']) {
              echo $jahr . ' hat sich seit der letzten Übernahme geändert oder die Anfangsbestände sind unvollständig. Gebucht werden nur die Unterschiede.';
          } else {
              echo 'Die Endbestände ' . $jahr . ' lassen sich schon jetzt vorläufig übernehmen, damit Kasse, Bank und Bilanz ' . $folge . ' stimmen. Spätere Änderungen in ' . $jahr . ' werden nachgebucht.';
          } ?></p>
        <?php if (!$zu): ?>
          <form method="post" class="flex flex-wrap items-end gap-3"><?= $felder ?>
            <div class="min-w-0 flex-1 basis-64"><label class="label" for="konto"><?= $stand['ergebnis'] >= 0 ? 'Jahresüberschuss' : 'Jahresfehlbetrag' ?> <?= geld(abs($stand['ergebnis'])) ?> übertragen auf</label>
              <select class="select w-full" id="konto" name="konto">
                <option value="">Nach Rechtsform<?= $dpZeile['ergebnis_konto'] === null ? ' (' . e($stand['ergebnis_konto']) . ')' : '' ?></option>
                <?php foreach ($vortrag->eigenkapitalKonten() as $k): ?><option value="<?= e($k['nummer']) ?>"<?= $dpZeile['ergebnis_konto'] === $k['nummer'] ? ' selected' : '' ?>><?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?></option><?php endforeach; ?>
              </select></div>
            <button class="btn btn-rand" name="aktion" value="ergebniskonto">Konto speichern</button>
          </form>
          <?php if ($vortrag->mehrereGesellschafter()): ?><p class="max-w-[62ch] text-sm text-leise">Bei mehreren Gesellschaftern das Ergebnis danach von Hand auf die einzelnen Kapitalkonten verteilen.</p><?php endif; ?>
        <?php endif; ?>
      </div>
      <details class="border-t border-linie"<?= $stand['offen'] > 0 ? ' open' : '' ?>>
        <summary class="cursor-pointer px-5 py-3 text-sm font-medium text-tinte"><?= count($stand['zeilen']) ?> <?= count($stand['zeilen']) === 1 ? 'Konto' : 'Konten' ?> ansehen</summary>
        <div class="overflow-x-auto"><table class="tabelle">
          <thead><tr><th>Konto</th><th class="text-right">Nötig zum 01.01.<?= $folge ?></th><th class="text-right">Gebucht</th><th class="text-right">Unterschied</th></tr></thead>
          <tbody>
          <?php foreach ($stand['zeilen'] as $z): ?>
            <tr><td><?= e($z['nummer'] . ' ' . $z['bezeichnung']) ?></td><td class="zahl whitespace-nowrap"><?= $sh($z['soll']) ?></td><td class="zahl whitespace-nowrap"><?= $sh($z['ist']) ?></td>
              <td class="zahl whitespace-nowrap<?= $z['differenz'] !== 0 ? ' font-medium text-tinte' : ' text-leise' ?>"><?= $sh($z['differenz']) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <p class="px-5 py-3 text-xs text-leise">Beträge in Euro, S = Soll, H = Haben. Das Jahresergebnis ist im Eigenkapital enthalten<?= $vortrag->mitPrivatkonten() ? ', ebenso die Privatkonten' : '' ?>.</p>
      </details>
      <?php if ($stand['offen'] > 0): ?>
        <div class="flex justify-end border-t border-linie px-5 py-4">
          <form method="post"><?= $felder ?><button class="btn btn-rand" name="aktion" value="vortragen"><?= $stand['gebucht'] ? 'Anfangsbestände aktualisieren' : 'Anfangsbestände übernehmen' ?></button></form>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if ($protokoll !== []): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Verlauf <?= $jahr ?></h2></div>
    <ul class="divide-y divide-linie text-sm">
      <?php foreach ($protokoll as $p): ?>
        <li class="px-5 py-3"><p><span class="font-medium text-tinte"><?= $p['aktion'] === 'abgeschlossen' ? 'Abgeschlossen' : 'Wieder geöffnet' ?></span> am <?= e($zeit($p['erstellt_am'])) ?><?= $p['benutzer'] ? ' von ' . e($p['benutzer']) : '' ?></p>
          <?php if ($p['grund'] !== ''): ?><p class="mt-0.5 max-w-[62ch] text-leise">Grund: <?= e($p['grund']) ?></p><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
