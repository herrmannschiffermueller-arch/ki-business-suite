<?php
declare(strict_types=1);
// App „Mitglieder“: Mitglieder aus CSV, XLSX, DOCX, PDF, PNG oder JPG importieren – hochladen, Vorschau prüfen, importieren
// (MitgliederDateien, MitgliederImport). Tabellen werden ohne KI gelesen; das KI-Modell wählt ein Administrator.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = (int)$ich['org_id'];
$mitglieder = new Mitglieder(db(), $orgId);
$istAdmin = $ich['benutzer']['rolle'] === 'admin';

// Vorlage zum Ausfüllen (CSV, Semikolon, UTF-8 mit BOM, gleiche Spalten wie der Export)
if (isset($_GET['vorlage'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mitglieder-vorlage.csv"');
    echo "\xEF\xBB\xBF" . MitgliederImport::VORLAGE;
    exit;
}

// Die geprüfte Vorschau liegt verschlüsselt in der Sitzung (sie enthält Anschriften und IBAN).
$sitzung = null;
if (isset($_SESSION['mitglieder_import'])) {
    $roh = Krypto::entschluesseln((string)$_SESSION['mitglieder_import']);
    $sitzung = $roh !== null ? json_decode($roh, true) : null;
    if (!is_array($sitzung) || (int)($sitzung['org'] ?? 0) !== $orgId) {
        $sitzung = null;
    }
}
$fehler = '';

if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    try {
        if ($aktion === 'pruefen') {
            $datei = $_FILES['datei'] ?? null;
            if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$datei['tmp_name'])) {
                throw new EingabeFehler('Bitte eine Datei auswählen (höchstens ' . (MitgliederDateien::MAX_BYTES / 1048576) . ' MB).');
            }
            if ((int)filesize((string)$datei['tmp_name']) > MitgliederDateien::MAX_BYTES) {
                throw new EingabeFehler('Die Datei ist zu groß (höchstens ' . (MitgliederDateien::MAX_BYTES / 1048576) . ' MB).');
            }
            set_time_limit(600);
            $inhalt = (string)file_get_contents((string)$datei['tmp_name']);
            $gelesen = MitgliederDateien::lesen(db(), $orgId, $inhalt, (string)$datei['name'], $istAdmin ? (string)($_POST['modell'] ?? '') : '');
            $geprueft = MitgliederImport::pruefen($mitglieder, $gelesen['zeilen']);
            if ($gelesen['quelle'] === 'ki') {
                $geprueft = MitgliederKi::ibanPruefen($geprueft);
            }
            Archiv::ablegenFallsAktiv(db(), $orgId, $inhalt, (string)$datei['name'], 'mitglieder', 'importdatei', null, null, null,
                ['schlagwoerter' => 'Import Mitglieder']);
            $_SESSION['mitglieder_import'] = Krypto::verschluesseln((string)json_encode([
                'org' => $orgId, 'token' => bin2hex(random_bytes(16)), 'datei' => mb_substr((string)$datei['name'], 0, 120),
                'spalten' => $gelesen['spalten'], 'zeilen' => $geprueft,
                'quelle' => $gelesen['quelle'], 'modell' => $gelesen['modell'], 'hinweis' => $gelesen['hinweis'],
            ], JSON_UNESCAPED_UNICODE));
            umleiten('mitglieder/import.php');
        }
        if ($aktion === 'importieren') {
            if ($sitzung === null || !hash_equals((string)$sitzung['token'], (string)($_POST['token'] ?? ''))) {
                throw new EingabeFehler('Die Vorschau ist abgelaufen – bitte die Datei noch einmal hochladen.');
            }
            $anzahl = MitgliederImport::importieren(db(), $mitglieder, $sitzung['zeilen']);
            unset($_SESSION['mitglieder_import']);
            flash($anzahl === 1 ? '1 Mitglied importiert.' : "$anzahl Mitglieder importiert.");
            umleiten('mitglieder/index.php', ['status' => '']);
        }
        if ($aktion === 'verwerfen') {
            unset($_SESSION['mitglieder_import']);
            umleiten('mitglieder/import.php');
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Mitglieder importieren';
$app = 'mitglieder';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('mitglieder/index.php')) . '">Zur Mitgliederliste</a>';
require __DIR__ . '/../includes/kopf.php';
$modelle = $sitzung === null ? MitgliederKi::modelle(db(), $orgId) : [];
$standard = $modelle !== [] ? KiModelle::standard((new Organisationen(db()))->nachId($orgId), db()) : '';
$feldNamen = ['nummer' => 'Mitgliedsnummer', 'anrede' => 'Anrede', 'vorname' => 'Vorname', 'nachname' => 'Nachname', 'name' => 'Name',
    'geburtsdatum' => 'Geburtsdatum', 'email' => 'E-Mail', 'telefon' => 'Telefon', 'strasse' => 'Straße', 'plz' => 'PLZ', 'ort' => 'Ort',
    'art' => 'Mitgliedsart', 'eintritt' => 'Eintritt', 'austritt' => 'Austritt', 'beitrag' => 'Beitrag', 'turnus' => 'Turnus',
    'zahlart' => 'Zahlart', 'iban' => 'IBAN', 'mandat' => 'Mandatsreferenz', 'notiz' => 'Notiz'];
$kachel = fn(string $titel, string $wert, string $zusatz): string => '<div class="karte p-5"><p class="text-sm text-leise">' . e($titel) . '</p>'
    . '<p class="mt-1 font-kopf text-2xl font-semibold text-tinte">' . e($wert) . '</p><p class="mt-1 text-xs text-leise">' . e($zusatz) . '</p></div>';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-5xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>

<?php if ($sitzung === null): ?>
  <div class="grid max-w-5xl gap-6 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Datei hochladen</h2></div>
      <form method="post" enctype="multipart/form-data" class="karte-inhalt space-y-4">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="pruefen">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= MitgliederDateien::MAX_BYTES ?>">
        <div><label class="label" for="f-datei">Datei mit Mitgliedern</label><input class="input py-1.5" type="file" id="f-datei" name="datei" accept="<?= e(MitgliederDateien::ENDUNGEN) ?>" required>
          <p class="hilfe">CSV, Excel (XLSX), Word (DOCX), PDF oder Foto bzw. Scan (PNG, JPG). Höchstens <?= MitgliederDateien::MAX_BYTES / 1048576 ?> MB (CSV 2 MB) und <?= MitgliederImport::MAX_ZEILEN ?> Mitglieder je Datei.</p></div>
        <?php if ($modelle !== []): ?>
          <?php if ($istAdmin): ?>
          <div><label class="label" for="f-modell">KI-Modell</label><select class="input" id="f-modell" name="modell">
            <?php foreach ($modelle as $m): ?><option value="<?= e($m['id']) ?>"<?= $m['id'] === $standard ? ' selected' : '' ?>><?= e($m['name'] . ($m['dokumente'] ? ' – liest auch Fotos und Scans' : '')) ?></option><?php endforeach; ?>
          </select></div>
          <?php endif; ?>
          <p class="hinweis hinweis-info"><strong>Wann die KI liest:</strong> bei PDF, Fotos und Dateien ohne Tabelle mit der Spalte „Nachname“. Dann geht der ganze Inhalt, auch Anschriften, Geburtsdaten und IBAN, an <?= $istAdmin ? 'den Anbieter des gewählten Modells' : 'das Standardmodell eurer Organisation (' . e(array_column($modelle, 'name', 'id')[$standard] ?? $modelle[0]['name']) . ')' ?>. CSV sowie Excel- und Word-Tabellen werden ohne KI gelesen.</p>
        <?php else: ?>
          <p class="hinweis hinweis-info">Es ist kein KI-Modell eingerichtet: Möglich sind CSV sowie Excel- und Word-Tabellen mit der Spalte „Nachname“. Für PDF und Fotos braucht es ein KI-Modell (Einstellungen → KI-Assistent).</p>
        <?php endif; ?>
        <div class="flex justify-end"><button class="btn btn-primaer">Datei prüfen</button></div>
      </form>
    </section>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">So klappt der Import</h2></div>
      <div class="karte-inhalt space-y-3 text-sm text-text">
        <p><strong class="text-tinte">1. Liste vorbereiten:</strong> Eine Zeile je Mitglied, in der ersten Zeile die Spaltennamen. Pflicht ist der <strong>Nachname</strong> (oder eine Spalte „Name“ mit Vor- und Nachname).</p>
        <p><strong class="text-tinte">2. Prüfen:</strong> Die Vorschau zeigt jede Zeile mit Mitgliedsart, Beitrag und Zahlart. Zeilen mit Fehlern und Mitgliedsnummern, die es schon gibt, werden übersprungen. Von der KI gelesene Angaben bitte mit der Datei vergleichen, vor allem IBAN und Beträge.</p>
        <p><strong class="text-tinte">3. Importieren:</strong> Erst mit dem Knopf in der Vorschau werden die Mitglieder angelegt. Ohne Mitgliedsnummer gibt es die nächste freie Zahl.</p>
        <p class="rounded-md bg-papier p-3 text-leise">Erkannte Spalten: Mitgliedsnummer, Anrede, Vorname, Nachname, Geburtsdatum, E-Mail, Telefon, Straße, PLZ, Ort, Mitgliedsart (aktiv, passiv, Jugend, Ehren, Förder), Eintritt, Austritt, Beitrag, Turnus (monatlich … jährlich), Zahlart (Überweisung, Lastschrift, bar), IBAN, Mandatsreferenz, Notiz. Datum als TT.MM.JJJJ. Bei Excel und Word gelten dieselben Spaltennamen. Der CSV-Export der Mitgliederliste lässt sich wieder einlesen.
          <a class="mt-2 block font-medium text-akzent-lesbar underline" href="<?= e(url('mitglieder/import.php', ['vorlage' => 1])) ?>">Vorlage herunterladen (CSV)</a></p>
      </div>
    </section>
  </div>
<?php else:
    $zeilen = $sitzung['zeilen'];
    $vonKi = ($sitzung['quelle'] ?? '') === 'ki';
    $zaehl = array_count_values(array_column($zeilen, 'status')) + ['ok' => 0, 'vorhanden' => 0, 'fehler' => 0];
    $beitraege = 0;
    foreach ($zeilen as $z) {
        if ($z['status'] === 'ok') {
            $beitraege += Mitglieder::jahresbeitrag(['beitrag' => $z['werte']['beitrag'], 'turnus' => $z['werte']['turnus']]);
        }
    }
    ?>
  <section class="karte">
    <div class="karte-kopf flex-wrap gap-2">
      <h2 class="karte-titel">Vorschau: <?= e($sitzung['datei']) ?></h2>
      <span class="text-sm text-leise">Erkannte Spalten: <?= e(implode(', ', array_map(fn($s) => $feldNamen[$s] ?? $s, $sitzung['spalten']))) ?></span>
    </div>
    <div class="karte-inhalt space-y-3">
      <?php if ($vonKi): ?><p class="hinweis hinweis-info"><strong>Gelesen von der KI (<?= e((string)$sitzung['modell']) ?>).</strong> Bitte die Zeilen mit der Datei vergleichen: Die KI kann sich verlesen oder Mitglieder auslassen.</p><?php endif; ?>
      <?php if (($sitzung['hinweis'] ?? '') !== ''): ?><p class="hinweis hinweis-info"><?= e($sitzung['hinweis']) ?></p><?php endif; ?>
      <div class="grid gap-3 sm:grid-cols-3">
        <?= $kachel('Werden angelegt', (string)$zaehl['ok'], 'Mitglieder') ?>
        <?= $kachel('Beiträge pro Jahr', geld($beitraege), 'der neuen Mitglieder') ?>
        <?= $kachel('Übersprungen', (string)($zaehl['vorhanden'] + $zaehl['fehler']), $zaehl['vorhanden'] . ' schon vorhanden, ' . $zaehl['fehler'] . ' mit Fehler') ?>
      </div>
    </div>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Zeile</th><th>Nr.</th><th>Name</th><th>Mitgliedsart</th><th>Eintritt</th><th>Ort</th><th class="zahl">Beitrag</th><th>Zahlart</th><th>Status</th><?php if ($vonKi): ?><th>IBAN</th><th>Geburtsdatum</th><th>Anschrift</th><th>E-Mail</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($zeilen as $z): $w = $z['werte']; $ok = $z['status'] === 'ok'; ?>
        <tr class="<?= $ok ? '' : 'opacity-70' ?>">
          <td class="text-leise"><?= (int)$z['nr'] ?></td>
          <td class="whitespace-nowrap tabular-nums"><?= ($w['nummer'] ?? '') !== '' ? e((string)$w['nummer']) : '<span class="text-leise">neu</span>' ?></td>
          <td class="font-medium text-tinte"><?= e(trim(($w['vorname'] ?? '') . ' ' . ($w['nachname'] ?? ''))) ?></td>
          <td class="whitespace-nowrap"><?= e(Mitglieder::ARTEN[$w['art'] ?? ''] ?? '–') ?></td>
          <td class="whitespace-nowrap"><?= e(datumDe($w['eintritt'] ?? null)) ?></td>
          <td class="text-leise"><?= e((string)($w['ort'] ?? '')) ?></td>
          <td class="zahl whitespace-nowrap"><?= isset($w['beitrag']) && (int)$w['beitrag'] > 0 ? geld((int)$w['beitrag']) . ' <span class="text-xs text-leise">' . e(Mitglieder::TURNUS[$w['turnus']][0] ?? '') . '</span>' : '<span class="text-leise">–</span>' ?></td>
          <td class="whitespace-nowrap text-leise"><?= e(Mitglieder::ZAHLARTEN[$w['zahlart'] ?? ''] ?? '–') ?></td>
          <td><?= $ok ? '<span class="badge badge-akzent">wird angelegt</span>' : '<span class="badge">' . ($z['status'] === 'vorhanden' ? 'übersprungen' : 'Fehler') . '</span> <span class="text-xs text-leise">' . e($z['grund']) . '</span>' ?></td>
          <?php if ($vonKi): ?>
          <td class="whitespace-nowrap tabular-nums text-leise"><?= e((string)($w['iban'] ?? '')) ?></td>
          <td class="whitespace-nowrap text-leise"><?= e((string)($w['geburtsdatum'] ?? '')) ?></td>
          <td class="text-leise"><?= e(trim(($w['strasse'] ?? '') . ' ' . ($w['plz'] ?? ''))) ?></td>
          <td class="text-leise"><?= e((string)($w['email'] ?? '')) ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <form method="post" class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
      <?= csrfFeld() ?><input type="hidden" name="token" value="<?= e((string)$sitzung['token']) ?>">
      <button name="aktion" value="verwerfen" class="btn btn-rand" formnovalidate>Andere Datei wählen</button>
      <button name="aktion" value="importieren" class="btn btn-primaer"<?= $zaehl['ok'] === 0 ? ' disabled' : '' ?>><?= $zaehl['ok'] === 1 ? '1 Mitglied importieren' : (int)$zaehl['ok'] . ' Mitglieder importieren' ?></button>
    </form>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
