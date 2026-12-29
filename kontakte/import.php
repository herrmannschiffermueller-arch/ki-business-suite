<?php
declare(strict_types=1);
// App „Kontakte“: Kontakte aus Dateien einlesen – hochladen, Vorschau prüfen, importieren. CSV mit bekannten Spalten liest KontakteImport
// direkt; alle anderen Dateien (PDF, Word, Excel, Text, vCard, Bilder, CSV ohne bekannte Spalten) liest der KI-Assistent (KontakteKi).
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = (int)$ich['org_id'];
$kontakte = new Kontakte(db(), $orgId);
$kiBereit = KontakteKi::moeglich(db(), $orgId);
// „Firmen importieren“ (?typ=firma): nur Firmendaten; „Kontakte importieren“: nur Personen
$nur = ($_GET['typ'] ?? '') === 'firma' ? 'firma' : 'person';
$istFirma = $nur === 'firma';
$wort = $istFirma ? 'Firmen' : 'Kontakte';

// Vorlage zum Ausfüllen (CSV, Semikolon, UTF-8 mit BOM)
if (isset($_GET['vorlage'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ($istFirma ? 'firmen' : 'kontakte') . '-vorlage.csv"');
    echo "\xEF\xBB\xBF" . ($istFirma ? KontakteImport::VORLAGE_FIRMEN : KontakteImport::VORLAGE_PERSONEN);
    exit;
}

// Die geprüfte Vorschau liegt verschlüsselt in der Sitzung (sie enthält Anschriften und Telefonnummern).
$sitzung = null;
if (isset($_SESSION['kontakte_import'])) {
    $roh = Krypto::entschluesseln((string)$_SESSION['kontakte_import']);
    $sitzung = $roh !== null ? json_decode($roh, true) : null;
    if (!is_array($sitzung) || (int)($sitzung['org'] ?? 0) !== $orgId || ($sitzung['nur'] ?? 'person') !== $nur) {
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
                throw new EingabeFehler('Bitte eine CSV-Datei auswählen (höchstens 2 MB).');
            }
            if ((int)filesize((string)$datei['tmp_name']) > KontakteKi::MAX_BYTES) {
                throw new EingabeFehler('Die Datei ist zu groß (höchstens ' . (KontakteKi::MAX_BYTES / 1048576) . ' MB).');
            }
            set_time_limit(300);
            $inhalt = (string)file_get_contents((string)$datei['tmp_name']);
            $gelesen = null;
            // CSV mit erkannten Spalten braucht keine KI (schneller, genau und die Daten bleiben im Haus)
            if (in_array(KontakteKi::endung((string)$datei['name']), ['csv', 'txt', 'tsv'], true)) {
                try {
                    $gelesen = KontakteImport::lesen($inhalt) + ['quelle' => 'csv'];
                } catch (EingabeFehler $ex) {
                    if (!$kiBereit['ok']) {
                        throw $ex;
                    }
                }
            }
            if ($gelesen === null) {
                $gelesen = KontakteKi::lesen(db(), $orgId, $inhalt, (string)$datei['name'], null, null, $nur) + ['quelle' => 'ki'];
            }
            // Importdateien kommen bewusst nicht ins Archiv (Kontaktlisten sind keine Aufbewahrungsunterlagen)
            $_SESSION['kontakte_import'] = Krypto::verschluesseln((string)json_encode([
                'org' => $orgId, 'nur' => $nur, 'token' => bin2hex(random_bytes(16)), 'datei' => mb_substr((string)$datei['name'], 0, 120),
                'spalten' => $gelesen['spalten'], 'quelle' => $gelesen['quelle'], 'zeilen' => KontakteImport::pruefen($kontakte, $gelesen['zeilen'], $nur),
            ], JSON_UNESCAPED_UNICODE));
            umleiten('kontakte/import.php', $istFirma ? ['typ' => 'firma'] : []);
        }
        if ($aktion === 'importieren') {
            if ($sitzung === null || !hash_equals((string)$sitzung['token'], (string)($_POST['token'] ?? ''))) {
                throw new EingabeFehler('Die Vorschau ist abgelaufen – bitte die Datei noch einmal hochladen.');
            }
            $nachgetragen = count(array_keys(array_column($sitzung['zeilen'], 'status'), 'datum', true));
            $anzahl = KontakteImport::importieren(db(), $kontakte, $sitzung['zeilen']);
            unset($_SESSION['kontakte_import']);
            flash($istFirma ? ($anzahl === 1 ? '1 Firma importiert.' : "$anzahl Firmen importiert.") : ($anzahl === 1 ? '1 Kontakt importiert.' : "$anzahl Kontakte importiert.")
                . ($nachgetragen > 0 ? " Bei $nachgetragen vorhandenen " . ($nachgetragen === 1 ? 'Kontakt' : 'Kontakten') . ' „Letzter Auftrag“ nachgetragen.' : ''));
            umleiten('kontakte/index.php');
        }
        if ($aktion === 'verwerfen') {
            unset($_SESSION['kontakte_import']);
            umleiten('kontakte/import.php', $istFirma ? ['typ' => 'firma'] : []);
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = $wort . ' importieren';
$app = 'kontakte';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('kontakte/index.php')) . '">Zur Kontaktliste</a>';
require __DIR__ . '/../includes/kopf.php';
$feldNamen = ['anrede' => 'Anrede', 'vorname' => 'Vorname', 'nachname' => 'Nachname', 'name' => 'Name', 'firmenname' => 'Firma', 'position' => 'Position',
    'email' => 'E-Mail', 'telefon' => 'Telefon', 'mobil' => 'Mobil', 'fax' => 'Fax', 'strasse' => 'Straße', 'plz' => 'PLZ', 'ort' => 'Ort', 'land' => 'Land',
    'website' => 'Website', 'ust_id' => 'USt-IdNr.', 'art' => 'Art', 'rolle' => 'Rolle', 'kunde' => 'Debitor', 'lieferant' => 'Kreditor', 'partner' => 'Partner', 'letzter_auftrag_am' => 'Letzter Auftrag', 'notiz' => 'Notiz'];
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
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= KontakteKi::MAX_BYTES ?>">
        <div><label class="label" for="f-datei"><?= $istFirma ? 'Datei mit Firmen' : 'Datei mit Kontakten' ?></label><input class="input py-1.5" type="file" id="f-datei" name="datei" accept="<?= e(KontakteKi::endungen()) ?>" required>
          <p class="hilfe">PDF, Word (DOCX), Excel (XLSX), CSV, Text, vCard (VCF) sowie Fotos und Scans (PNG, JPG, WEBP, GIF). Höchstens <?= KontakteKi::MAX_BYTES / 1048576 ?> MB und <?= KontakteImport::MAX_ZEILEN ?> <?= $wort ?> je Datei.</p></div>
        <?php if ($kiBereit['ok']): ?>
          <p class="hinweis hinweis-info"><strong>Der KI-Assistent liest die Datei.</strong> Dazu geht ihr Inhalt an das KI-Modell Ihrer Organisation (<?= e(KiModelle::name(...(KiModelle::zerlegen($kiBereit['modell']) ?? ['', '']))) ?>). Eine CSV-Datei mit bekannten Spalten wird ohne KI direkt eingelesen. Fotos, Scans und PDF ohne Text liest nur ein Claude-Modell<?= $kiBereit['dokumente'] ? '' : ' – das Standardmodell kann das nicht' ?>.</p>
        <?php else: ?>
          <p class="hinweis hinweis-fehler"><?= e($kiBereit['grund']) ?> Bis dahin lässt sich nur eine CSV-Datei mit bekannten Spaltennamen einlesen.</p>
        <?php endif; ?>
        <div class="flex justify-end"><button class="btn btn-primaer">Datei prüfen</button></div>
      </form>
    </section>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">So klappt der Import</h2></div>
      <div class="karte-inhalt space-y-3 text-sm text-text">
        <?php if ($istFirma): ?>
        <p><strong class="text-tinte">1. Datei wählen:</strong> Eine Firmenliste, ein Export aus Ihrer Buchhaltung oder einem CRM, ein PDF oder Foto mit Firmenadressen – der KI-Assistent erkennt die Firmen selbst. Hier werden <strong>nur Firmendaten</strong> eingelesen, Personen in der Datei werden übersprungen. Für Excel- oder CSV-Listen mit Spaltennamen wie in der Vorlage braucht es keine KI.</p>
        <p><strong class="text-tinte">2. Prüfen:</strong> Die Vorschau zeigt jede Firma mit E-Mail und Ort. Zeilen mit Fehlern und Firmen, die es schon gibt (gleicher Firmenname oder gleiche E-Mail), werden übersprungen. Von der KI gelesene Angaben bitte kurz gegenprüfen.</p>
        <p><strong class="text-tinte">3. Importieren:</strong> Erst mit dem Knopf in der Vorschau werden die Firmen angelegt. Die zugehörigen Personen lesen Sie danach über „Kontakte importieren“ ein; sie werden über den Firmennamen zugeordnet.</p>
        <?php else: ?>
        <p><strong class="text-tinte">1. Datei wählen:</strong> Eine Kontaktliste, ein Adressbuch-Export, eine Visitenkarte als Foto, ein PDF mit Adressen – der KI-Assistent erkennt die Personen selbst. Hier werden <strong>nur Personen</strong> eingelesen, Firmen in der Datei werden übersprungen (dafür gibt es „Firmen importieren“). Für Excel- oder CSV-Listen mit Spaltennamen wie in der Vorlage braucht es keine KI.</p>
        <p><strong class="text-tinte">2. Prüfen:</strong> Die Vorschau zeigt jede Zeile mit Name, Firma und Kontaktdaten. Zeilen mit Fehlern und Kontakte, die es schon gibt (gleiche E-Mail oder gleicher Name), werden übersprungen. Von der KI gelesene Angaben bitte kurz gegenprüfen.</p>
        <p><strong class="text-tinte">3. Importieren:</strong> Erst mit dem Knopf in der Vorschau werden die Kontakte angelegt. Eine Person wird ihrer Firma zugeordnet, wenn deren Name in der Datei steht und die Firma schon in den Kontakten besteht.</p>
        <?php endif; ?>
        <p class="rounded-md bg-papier p-3 text-leise">Spalten einer CSV-Datei, die ohne KI gelesen werden: <?= $istFirma ? 'Firma, E-Mail, Telefon, Fax, Straße, PLZ, Ort, Land, Website, USt-IdNr.' : 'Anrede, Vorname, Nachname, Firma, Position, E-Mail, Telefon, Mobil, Fax, Straße, PLZ, Ort, Land, Website' ?>, Rolle (Partner, Debitor, Rechnungskontakt, Geschäftsführer, Administrator), Debitor, Kreditor (ja oder nein), Letzter Auftrag (Datum), Notiz. Gibt es einen Kontakt schon, wird nur ein jüngeres Datum bei „Letzter Auftrag“ nachgetragen.
          <a class="mt-2 block font-medium text-akzent-lesbar underline" href="<?= e(url('kontakte/import.php', ['vorlage' => 1] + ($istFirma ? ['typ' => 'firma'] : []))) ?>">Vorlage herunterladen (CSV)</a></p>
      </div>
    </section>
  </div>
<?php else:
    $zeilen = $sitzung['zeilen'];
    $mitDatum = in_array('letzter_auftrag_am', $sitzung['spalten'], true);
    $zaehl = array_count_values(array_column($zeilen, 'status')) + ['ok' => 0, 'datum' => 0, 'vorhanden' => 0, 'fehler' => 0];
    ?>
  <section class="karte">
    <div class="karte-kopf flex-wrap gap-2">
      <h2 class="karte-titel">Vorschau: <?= e($sitzung['datei']) ?></h2>
      <span class="text-sm text-leise"><?= ($sitzung['quelle'] ?? 'csv') === 'ki' ? 'Vom KI-Assistenten gelesen – bitte prüfen. ' : '' ?>Erkannte Spalten: <?= e(implode(', ', array_map(fn($s) => $feldNamen[$s] ?? $s, $sitzung['spalten']))) ?></span>
    </div>
    <div class="karte-inhalt">
      <div class="grid gap-3 <?= $zaehl['datum'] > 0 ? 'sm:grid-cols-2 lg:grid-cols-4' : 'sm:grid-cols-3' ?>">
        <?= $kachel('Werden angelegt', (string)$zaehl['ok'], $wort) ?>
        <?= $zaehl['datum'] > 0 ? $kachel('Datum nachtragen', (string)$zaehl['datum'], 'nur „Letzter Auftrag“') : '' ?>
        <?= $kachel('Schon vorhanden', (string)$zaehl['vorhanden'], 'werden übersprungen') ?>
        <?= $kachel('Mit Fehler', (string)$zaehl['fehler'], 'werden übersprungen') ?>
      </div>
    </div>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Zeile</th><th><?= $istFirma ? 'Firma' : 'Name' ?></th><?= $istFirma ? '' : '<th>Firma</th>' ?><th>E-Mail</th><th>Ort</th><?= $mitDatum ? '<th>Letzter Auftrag</th>' : '' ?><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($zeilen as $z): $w = $z['werte']; $ok = in_array($z['status'], ['ok', 'datum'], true); $firma = $w['typ'] === 'firma'; ?>
        <tr class="<?= $ok ? '' : 'opacity-70' ?>">
          <td class="text-leise"><?= (int)$z['nr'] ?></td>
          <td class="font-medium text-tinte"><?= e($istFirma || $firma ? (string)$w['firmenname'] : trim($w['vorname'] . ' ' . $w['nachname'])) ?></td>
          <?php if (!$istFirma): ?><td class="text-leise"><?= e($firma ? '' : (string)$w['firmenname']) ?></td><?php endif; ?>
          <td><?= e((string)$w['email']) ?></td>
          <td class="text-leise"><?= e((string)$w['ort']) ?></td>
          <?php if ($mitDatum): ?><td class="whitespace-nowrap"><?= e(KontakteImport::datum((string)($w['letzter_auftrag_am'] ?? '')) !== null ? datumDe($w['letzter_auftrag_am']) : (string)($w['letzter_auftrag_am'] ?? '')) ?></td><?php endif; ?>
          <td><?= $ok ? '<span class="badge badge-akzent">' . ($z['status'] === 'datum' ? 'Datum wird nachgetragen' : 'wird angelegt') . '</span>' . ($z['grund'] !== '' ? ' <span class="text-xs text-leise">' . e($z['grund']) . '</span>' : '')
              : '<span class="badge">' . ($z['status'] === 'vorhanden' ? 'übersprungen' : 'Fehler') . '</span> <span class="text-xs text-leise">' . e($z['grund']) . '</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <form method="post" class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
      <?= csrfFeld() ?><input type="hidden" name="token" value="<?= e((string)$sitzung['token']) ?>">
      <button name="aktion" value="verwerfen" class="btn btn-rand" formnovalidate>Andere Datei wählen</button>
      <button name="aktion" value="importieren" class="btn btn-primaer"<?= $zaehl['ok'] + $zaehl['datum'] === 0 ? ' disabled' : '' ?>><?= $zaehl['ok'] === 0 && $zaehl['datum'] > 0 ? 'Daten nachtragen' : ($istFirma ? ($zaehl['ok'] === 1 ? '1 Firma importieren' : (int)$zaehl['ok'] . ' Firmen importieren') : ($zaehl['ok'] === 1 ? '1 Kontakt importieren' : (int)$zaehl['ok'] . ' Kontakte importieren')) ?></button>
    </form>
  </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
