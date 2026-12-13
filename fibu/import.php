<?php
declare(strict_types=1);
// Buchungen in die EÜR importieren (Umstieg aus einem anderen Programm): DATEV-Buchungsstapel oder CSV, Vorschau, Import (EuerImport).
require __DIR__ . '/_fibu.php';
fibuModusPflicht('euer');

$euer = new Euer(db(), $orgId);

// Vorlage zum Ausfüllen (CSV, Semikolon, UTF-8 mit BOM)
if (isset($_GET['vorlage'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="buchungen-vorlage.csv"');
    $erloese = Kontenrahmen::konto($kontenrahmen, 'erloese19');
    $buero = Kontenrahmen::euerKonto($kontenrahmen, 'Bürobedarf');
    echo "\xEF\xBB\xBF" . "Datum;Beleg;Text;Art;Betrag;USt-Satz;Sachkonto;Kategorie;Konto\r\n"
        . "15.01.2026;RE-1001;Beratung Muster GmbH;Einnahme;1190,00;19;$erloese;;Geschäftskonto\r\n"
        . "20.01.2026;ER-17;Druckerpapier;Ausgabe;23,80;19;$buero;;Kasse\r\n";
    exit;
}

$sitzung = $_SESSION['euer_import'] ?? null;
if (($sitzung['org'] ?? 0) !== $orgId) {
    $sitzung = null;
}
$fehler = '';
$rahmenDatei = Kontenrahmen::pruefen((string)($_POST['kontenrahmen'] ?? '')) ?? $kontenrahmen;
$standardKonto = (int)($_POST['konto_id'] ?? 0);

if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    try {
        if ($aktion === 'pruefen') {
            $datei = $_FILES['datei'] ?? null;
            if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$datei['tmp_name'])) {
                throw new EingabeFehler('Bitte eine CSV-Datei auswählen (höchstens 2 MB).');
            }
            $inhalt = (string)file_get_contents((string)$datei['tmp_name']);
            $gelesen = EuerImport::lesen($inhalt, $rahmenDatei);
            $geprueft = EuerImport::pruefen(db(), $orgId, $gelesen['zeilen'], $rahmenDatei, $standardKonto);
            // Die hochgeladene Datei ist Buchungsunterlage: unverändert ins Archiv (wenn gebucht)
            Archiv::ablegenFallsAktiv(db(), $orgId, $inhalt, (string)$datei['name'], 'fibu', 'buchungsbeleg', null, null, null,
                ['schlagwoerter' => 'Import EÜR', 'beschreibung' => 'Importdatei der EÜR (' . $gelesen['format'] . ')']);
            $_SESSION['euer_import'] = ['org' => $orgId, 'token' => bin2hex(random_bytes(16)), 'format' => $gelesen['format'],
                'rahmen' => $rahmenDatei, 'datei' => mb_substr((string)$datei['name'], 0, 120)] + $geprueft;
            umleiten('fibu/import.php');
        }
        if ($aktion === 'importieren') {
            if ($sitzung === null || !hash_equals((string)$sitzung['token'], (string)($_POST['token'] ?? ''))) {
                throw new EingabeFehler('Die Vorschau ist abgelaufen – bitte die Datei noch einmal hochladen.');
            }
            $anzahl = EuerImport::importieren(db(), $orgId, $sitzung['zeilen'], $kleinunternehmer);
            unset($_SESSION['euer_import']);
            flash($anzahl === 1 ? '1 Buchung importiert.' : "$anzahl Buchungen importiert.");
            umleiten('fibu/buchungen.php', ['jahr' => (int)substr((string)(array_values(array_filter($sitzung['zeilen'], fn($z) => $z['status'] === 'ok'))[0]['datum'] ?? date('Y')), 0, 4)]);
        }
        if ($aktion === 'verwerfen') {
            unset($_SESSION['euer_import']);
            umleiten('fibu/import.php');
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Buchungen importieren';
$unter = 'buchungen';
require __DIR__ . '/../includes/kopf.php';
$konten = $euer->konten(true);
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-5xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>

<?php if ($sitzung === null): ?>
  <div class="grid max-w-5xl gap-6 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Datei hochladen</h2></div>
      <form method="post" enctype="multipart/form-data" class="karte-inhalt space-y-4">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="pruefen">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= EuerImport::MAX_BYTES ?>">
        <div><label class="label" for="f-datei">CSV-Datei</label><input class="input py-1.5" type="file" id="f-datei" name="datei" accept=".csv,.txt,text/csv,text/plain" required>
          <p class="hilfe">DATEV-Buchungsstapel (z. B. aus DATEV, lexoffice, sevDesk, WISO, Buchhaltungsbutler) oder eine eigene CSV-Liste. Höchstens <?= EuerImport::MAX_ZEILEN ?> Buchungen je Datei.</p></div>
        <fieldset role="radiogroup" aria-labelledby="kr-titel">
          <legend class="label" id="kr-titel">Kontenrahmen der Datei</legend>
          <div class="grid gap-3 sm:grid-cols-2">
            <?php foreach (Kontenrahmen::NAMEN as $wert => $name): ?>
              <label class="thema-karte block cursor-pointer rounded-xl border border-linie bg-flaeche p-3">
                <input type="radio" name="kontenrahmen" value="<?= e($wert) ?>" class="sr-only" <?= $rahmenDatei === $wert ? 'checked' : '' ?>>
                <span class="block font-medium text-tinte"><?= e($name) ?><?= $wert === $kontenrahmen ? ' <span class="text-xs font-normal text-leise">(eure FIBU)</span>' : '' ?></span>
                <span class="mt-0.5 block text-xs text-leise">Bank <?= e(Kontenrahmen::konto($wert, 'bank')) ?>, Erlöse 19 % <?= e(Kontenrahmen::konto($wert, 'erloese19')) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <div><label class="label" for="f-konto">Bank- oder Kassenkonto</label>
          <select class="select" id="f-konto" name="konto_id"><?php foreach ($konten as $k): ?><option value="<?= (int)$k['id'] ?>" <?= (int)$k['id'] === $standardKonto ? 'selected' : '' ?>><?= e($k['name']) ?> (<?= $k['art'] === 'bank' ? 'Bank' : 'Kasse' ?>)</option><?php endforeach; ?></select>
          <p class="hilfe">Für Zeilen ohne eigenes Konto. Im DATEV-Format entscheidet das Konto der Buchung (Kasse oder Bank).</p></div>
        <div class="flex justify-end"><button class="btn btn-primaer">Datei prüfen</button></div>
      </form>
    </section>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Umstieg in drei Schritten</h2></div>
      <div class="karte-inhalt space-y-3 text-sm text-text">
        <p><strong class="text-tinte">1. Exportieren:</strong> Im bisherigen Programm die Buchungen als DATEV-Buchungsstapel (CSV) oder als Liste exportieren – am besten je Jahr.</p>
        <p><strong class="text-tinte">2. Prüfen:</strong> Die Vorschau zeigt jede Buchung mit Kategorie, Konto und Steuersatz. Kategorien werden über das Sachkonto (<?= e(Kontenrahmen::name($kontenrahmen)) ?>) gefunden oder neu angelegt; schon vorhandene Buchungen werden übersprungen.</p>
        <p><strong class="text-tinte">3. Importieren:</strong> Erst mit dem Knopf in der Vorschau wird gebucht. Danach die Anfangsbestände unter <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/stammdaten.php')) ?>">Konten und Kategorien</a> prüfen.</p>
        <p class="rounded-md bg-papier p-3 text-leise">Eigene Liste? Nötig sind die Spalten <strong>Datum</strong>, <strong>Text</strong> und <strong>Betrag</strong>; dazu optional Beleg, Art (Einnahme/Ausgabe, sonst Vorzeichen), USt-Satz, Sachkonto, Kategorie und Konto. Auch der CSV-Export der KBS lässt sich wieder einlesen.
          <a class="mt-2 block font-medium text-akzent-lesbar underline" href="<?= e(url('fibu/import.php', ['vorlage' => 1])) ?>">Vorlage herunterladen (CSV)</a></p>
      </div>
    </section>
  </div>
<?php else:
    $zeilen = $sitzung['zeilen'];
    $zaehl = array_count_values(array_column($zeilen, 'status')) + ['ok' => 0, 'doppelt' => 0, 'fehler' => 0];
    $summe = ['einnahme' => 0, 'ausgabe' => 0];
    foreach ($zeilen as $z) {
        if ($z['status'] === 'ok') {
            $summe[$z['typ']] += $z['brutto'];
        }
    }
    ?>
  <section class="karte">
    <div class="karte-kopf flex-wrap gap-2">
      <h2 class="karte-titel">Vorschau: <?= e($sitzung['datei']) ?></h2>
      <span class="text-sm text-leise"><?= $sitzung['format'] === 'datev' ? 'DATEV-Buchungsstapel' : 'CSV-Liste' ?> · <?= e(Kontenrahmen::name($sitzung['rahmen'])) ?></span>
    </div>
    <div class="karte-inhalt">
      <div class="grid gap-3 sm:grid-cols-4">
        <?= kennzahl('Werden gebucht', (string)$zaehl['ok'], 'Buchungen') ?>
        <?= kennzahl('Einnahmen', geld($summe['einnahme']), 'brutto', 'plus') ?>
        <?= kennzahl('Ausgaben', geld($summe['ausgabe']), 'brutto', 'minus') ?>
        <?= kennzahl('Übersprungen', (string)($zaehl['doppelt'] + $zaehl['fehler']), $zaehl['doppelt'] . ' schon gebucht, ' . $zaehl['fehler'] . ' mit Fehler') ?>
      </div>
      <?php if ($sitzung['neue_kategorien'] !== []): ?>
        <p class="mt-4 text-sm text-text"><strong class="text-tinte">Neue Kategorien:</strong> <?= e(implode(', ', array_map(fn($k) => $k[0] . ' (' . ($k[1] === 'einnahme' ? 'Einnahme' : 'Ausgabe') . ')', $sitzung['neue_kategorien']))) ?></p>
      <?php endif; ?>
    </div>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Zeile</th><th>Datum</th><th>Text</th><th>Sachkonto</th><th>Kategorie</th><th>Konto</th><th class="zahl">USt</th><th class="zahl">Brutto</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($zeilen as $z): $ok = $z['status'] === 'ok'; ?>
        <tr class="<?= $ok ? '' : 'opacity-60' ?>">
          <td class="text-leise"><?= (int)$z['nr'] ?></td>
          <td class="whitespace-nowrap"><?= $z['datum'] !== '' ? datumDe($z['datum']) : '–' ?></td>
          <td><?= e(kurz($z['text'], 60)) ?></td>
          <td class="font-mono text-xs text-leise"><?= e($z['sachkonto']) ?></td>
          <td><?= e($z['kategorie_name'] ?? '') ?><?= !empty($z['kategorie_neu']) ? ' <span class="badge">neu</span>' : '' ?></td>
          <td class="text-leise"><?= e($z['konto_name'] ?? '') ?></td>
          <td class="zahl text-leise"><?= $ok ? ($kleinunternehmer ? '–' : (int)$z['satz'] . ' %') : '' ?></td>
          <td class="zahl font-medium <?= $z['typ'] === 'einnahme' ? 'text-plus' : 'text-minus' ?>"><?= $z['brutto'] > 0 ? geld($z['typ'] === 'einnahme' ? $z['brutto'] : -$z['brutto']) : '' ?></td>
          <td class="text-xs"><?= $ok ? '<span class="text-plus">wird gebucht</span>' : '' ?><?= $z['hinweis'] !== '' ? '<span class="block text-leise">' . e($z['hinweis']) . '</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <div class="mt-5 flex flex-wrap justify-end gap-2">
    <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="verwerfen"><button class="btn btn-rand">Andere Datei wählen</button></form>
    <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="importieren"><input type="hidden" name="token" value="<?= e((string)$sitzung['token']) ?>">
      <button class="btn btn-primaer" <?= $zaehl['ok'] === 0 ? 'disabled' : '' ?>><?= $zaehl['ok'] === 1 ? '1 Buchung importieren' : $zaehl['ok'] . ' Buchungen importieren' ?></button></form>
  </div>
<?php endif;
require __DIR__ . '/../includes/fuss.php';
