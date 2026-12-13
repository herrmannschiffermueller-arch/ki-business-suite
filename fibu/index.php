<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';

$titel = 'FIBU';
$unter = 'start';

if ($modus === null) {
    require __DIR__ . '/../includes/kopf.php';
    ?>
    <div class="max-w-3xl">
      <p class="text-[15px] leading-relaxed text-text">Wie führt <?= e($ich['org']['name']) ?> die Bücher? Wähle zuerst den Kontenrahmen, dann die Art der Buchführung. Die Wahl legt fest, welche Werkzeuge und Konten die FIBU zeigt. Solange noch nichts gebucht ist, kannst du sie ändern.</p>
      <form method="post" action="<?= e(url('fibu/modus.php')) ?>" class="mt-8">
        <?= csrfFeld() ?>
        <fieldset role="radiogroup" aria-labelledby="kr-titel">
          <legend class="label" id="kr-titel">Kontenrahmen</legend>
          <div class="grid gap-3 sm:grid-cols-2">
            <?php foreach (Kontenrahmen::NAMEN as $wert => $name): ?>
              <label class="thema-karte block cursor-pointer rounded-xl border border-linie bg-flaeche p-4">
                <input type="radio" name="kontenrahmen" value="<?= e($wert) ?>" class="sr-only" <?= $kontenrahmen === $wert ? 'checked' : '' ?>>
                <span class="block font-medium text-tinte"><?= e($name) ?></span>
                <span class="mt-1 block text-xs leading-snug text-leise"><?= e(Kontenrahmen::BESCHREIBUNG[$wert]) ?> Bank <?= e(Kontenrahmen::konto($wert, 'bank')) ?>, Erlöse 19 % <?= e(Kontenrahmen::konto($wert, 'erloese19')) ?>.</span>
              </label>
            <?php endforeach; ?>
          </div>
          <p class="hilfe">In der EÜR bekommen die Kategorien die passenden Sachkonten (z. B. für den Export an die Steuerberatung), in der doppelten Buchführung bestimmt er den Kontenplan.</p>
        </fieldset>
        <p class="label mt-6">Art der Buchführung</p>
        <div class="grid gap-4 sm:grid-cols-2">
        <button name="modus" value="euer" class="karte group cursor-pointer p-6 text-left transition hover:border-akzent">
          <span class="font-kopf text-xl font-semibold text-tinte">Einnahmen-Überschuss-Rechnung</span>
          <span class="mt-2 block text-sm leading-relaxed text-leise">Einnahmen und Ausgaben mit Kategorien, Bank- und Kassenkonten, Umsatzsteuer und Jahresauswertung. Für Freiberufler, Kleingewerbe und Vereine.</span>
          <span class="mt-5 inline-flex text-sm font-medium text-akzent-lesbar group-hover:underline">EÜR verwenden</span>
        </button>
        <button name="modus" value="doppik" class="karte group cursor-pointer p-6 text-left transition hover:border-akzent">
          <span class="font-kopf text-xl font-semibold text-tinte">Doppelte Buchführung</span>
          <span class="mt-2 block text-sm leading-relaxed text-leise">Soll und Haben nach dem gewählten Kontenrahmen mit Journal, Kontoblatt, Summen- und Saldenliste, GuV, Bilanz und UStVA. Für GmbH, UG und Kaufleute.</span>
          <span class="mt-5 inline-flex text-sm font-medium text-akzent-lesbar group-hover:underline">Doppelte Buchführung verwenden</span>
        </button>
        </div>
      </form>
    </div>
    <?php
    require __DIR__ . '/../includes/fuss.php';
    return;
}

if ($modus === 'euer') {
    $euer = new Euer(db(), $orgId);
    $jahr = fibuJahr();
    $a = $euer->auswertung($jahr);
    $konten = $euer->konten();
    $letzte = $euer->liste($jahr, '', '', 8);
    $kopfAktionen = jahrAuswahl(euerJahre($orgId), $jahr) . '<a class="btn btn-primaer" href="' . e(url('fibu/buchen.php')) . '">Neue Buchung</a>';
    require __DIR__ . '/../includes/kopf.php';
    ?>
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <?= kennzahl('Einnahmen ' . $jahr, geld($a['summe_einnahmen']), 'netto') ?>
      <?= kennzahl('Ausgaben ' . $jahr, geld($a['summe_ausgaben']), 'netto') ?>
      <?= kennzahl('Gewinn ' . $jahr, geld($a['gewinn']), 'Einnahmen − Ausgaben', $a['gewinn'] >= 0 ? 'plus' : 'minus') ?>
      <?= kennzahl('Umsatzsteuer-Zahllast', geld($a['zahllast']), $kleinunternehmer ? 'Kleinunternehmer: keine USt' : 'USt ' . geld($a['umsatzsteuer']) . ' − Vorsteuer ' . geld($a['vorsteuer'])) ?>
    </div>
    <div class="mt-6 grid gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
      <section class="karte"><div class="karte-kopf"><h2 class="karte-titel">Verlauf <?= $jahr ?></h2></div><div class="karte-inhalt"><?= Diagramm::monatsBalken($euer->monatsergebnisse($jahr)) ?></div></section>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Kontostände</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('fibu/stammdaten.php')) ?>">Verwalten</a></div>
        <ul class="divide-y divide-linie">
          <?php foreach ($konten as $k): ?>
            <li class="flex items-center justify-between px-5 py-3 text-sm"><span><?= e($k['name']) ?> <span class="text-xs text-leise"><?= $k['art'] === 'bank' ? 'Bank' : 'Kasse' ?></span></span><span class="zahl font-medium <?= $k['saldo_cent'] < 0 ? 'text-minus' : 'text-tinte' ?>"><?= geld($k['saldo_cent']) ?></span></li>
          <?php endforeach; ?>
          <li class="flex items-center justify-between px-5 py-3 text-sm font-semibold"><span>Gesamt</span><span class="zahl"><?= geld($euer->liquiditaet()) ?></span></li>
        </ul>
      </section>
    </div>
    <section class="karte mt-6">
      <div class="karte-kopf"><h2 class="karte-titel">Letzte Buchungen</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('fibu/buchungen.php', ['jahr' => $jahr])) ?>">Alle Buchungen</a></div>
      <?php if ($letzte === []): ?>
        <div class="p-5"><div class="leer">Noch keine Buchungen in <?= $jahr ?>. <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/buchen.php')) ?>">Erste Buchung erfassen</a></div></div>
      <?php else: ?>
        <div class="overflow-x-auto"><table class="tabelle">
          <thead><tr><th>Datum</th><th>Beleg</th><th>Text</th><th>Kategorie</th><th class="zahl">Betrag</th></tr></thead>
          <tbody>
          <?php foreach ($letzte as $b): $betrag = Geld::ausDb($b['brutto']) * ($b['typ'] === 'einnahme' ? 1 : -1); ?>
            <tr><td class="whitespace-nowrap"><?= datumDe($b['datum']) ?></td><td class="whitespace-nowrap text-leise"><?= e($b['belegnummer']) ?></td><td><?= e(kurz($b['text'], 60)) ?></td><td class="text-leise"><?= e($b['kategorie']) ?></td><td class="zahl font-medium <?= $betrag < 0 ? 'text-minus' : 'text-plus' ?>"><?= geld($betrag) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>
    <?php
    require __DIR__ . '/../includes/fuss.php';
    return;
}

// Doppelte Buchführung
$jahre = new DpJahre(db(), $orgId);
$jahrDs = dpJahr($jahre);
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('fibu/dp-buchen.php')) . '">Buchen</a>';
if ($jahrDs !== null) {
    $kopfAktionen = jahrAuswahl(array_column($jahre->liste(), 'jahr'), (int)$jahrDs['jahr']) . $kopfAktionen;
}
require __DIR__ . '/../includes/kopf.php';
if ($jahrDs === null): ?>
  <div class="leer">Es gibt noch kein Geschäftsjahr. <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/jahre.php')) ?>">Geschäftsjahr anlegen</a></div>
<?php else:
    $aus = new DpAuswertung(db(), $orgId);
    $guv = $aus->guv((int)$jahrDs['id']);
    $bilanz = $aus->bilanz((int)$jahrDs['id']);
    $ustva = $aus->ustva((int)$jahrDs['id'], $jahrDs['von'], $jahrDs['bis']);
    $journal = (new DpBuchungen(db(), $orgId))->journal((int)$jahrDs['id'], 8);
    ?>
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <?= kennzahl('Erträge ' . $jahrDs['jahr'], geld($guv['ertrag'])) ?>
      <?= kennzahl('Aufwendungen ' . $jahrDs['jahr'], geld($guv['aufwand'])) ?>
      <?= kennzahl('Jahresergebnis', geld($guv['ergebnis']), 'laut GuV', $guv['ergebnis'] >= 0 ? 'plus' : 'minus') ?>
      <?= kennzahl('Liquide Mittel', geld($aus->liquiditaet()), 'Kasse und Bank (' . $aus->liquideText() . ')') ?>
    </div>
    <?php if ($bilanz['differenz'] !== 0): ?>
      <div class="hinweis hinweis-info mt-6">Die Bilanz ist nicht ausgeglichen (Differenz <?= geld($bilanz['differenz']) ?>). Meist fehlen die Eröffnungsbuchungen gegen das Konto 9000 (Saldenvortrag).</div>
    <?php endif; ?>
    <div class="mt-6 grid gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
      <section class="karte"><div class="karte-kopf"><h2 class="karte-titel">Erträge und Aufwendungen <?= e((string)$jahrDs['jahr']) ?></h2></div><div class="karte-inhalt"><?= Diagramm::monatsBalken($aus->monatsergebnisse((int)$jahrDs['id']), 'Erträge und Aufwendungen je Monat', 'Erträge', 'Aufwendungen') ?></div></section>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Umsatzsteuer <?= e((string)$jahrDs['jahr']) ?></h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('fibu/ustva.php')) ?>">UStVA</a></div>
        <dl class="divide-y divide-linie text-sm">
          <div class="flex justify-between px-5 py-3"><dt>Umsatzsteuer</dt><dd class="zahl"><?= geld($ustva['ust_summe']) ?></dd></div>
          <div class="flex justify-between px-5 py-3"><dt>Vorsteuer</dt><dd class="zahl"><?= geld($ustva['vst_summe']) ?></dd></div>
          <div class="flex justify-between px-5 py-3 font-semibold"><dt>Zahllast</dt><dd class="zahl"><?= geld($ustva['zahllast']) ?></dd></div>
        </dl>
      </section>
    </div>
    <section class="karte mt-6">
      <div class="karte-kopf"><h2 class="karte-titel">Letzte Buchungen</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('fibu/journal.php', ['jahr' => $jahrDs['jahr']])) ?>">Journal</a></div>
      <?php if ($journal === []): ?>
        <div class="p-5"><div class="leer">Noch keine Buchungen. Beginne mit der Eröffnung: Anfangsbestände gegen Konto 9000 buchen. <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/dp-buchen.php')) ?>">Jetzt buchen</a></div></div>
      <?php else: require __DIR__ . '/_journal-tabelle.php'; endif; ?>
    </section>
<?php endif;
require __DIR__ . '/../includes/fuss.php';
