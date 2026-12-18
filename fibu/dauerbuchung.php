<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht();

$dauer = new Dauerbuchungen(db(), $orgId, $ich['benutzer_id']);
$id = (int)($_GET['id'] ?? 0);
$d = $id > 0 ? $dauer->nachId($id) : null;
if ($id > 0 && $d === null) {
    http_response_code(404);
    exit('Dauerbuchung nicht gefunden.');
}
$euer = $modus === 'euer' ? new Euer(db(), $orgId) : null;
$dpKonten = $modus === 'doppik' ? new DpKonten(db(), $orgId) : null;

$felder = ['bezeichnung', 'text', 'brutto', 'intervall', 'start_am', 'ende_am', 'typ', 'konto_id', 'kategorie_id', 'ust_satz', 'soll_konto', 'haben_konto', 'ust'];
$w = $d ? [
    'bezeichnung' => $d['bezeichnung'], 'text' => $d['buchungstext'], 'brutto' => Geld::format(Geld::ausDb($d['brutto'])), 'intervall' => $d['intervall'],
    'start_am' => $d['start_am'], 'ende_am' => (string)$d['ende_am'], 'typ' => (string)$d['typ'], 'konto_id' => (string)$d['konto_id'], 'kategorie_id' => (string)$d['kategorie_id'],
    'ust_satz' => (string)$d['ust_satz'], 'soll_konto' => (string)$d['soll_konto'], 'haben_konto' => (string)$d['haben_konto'], 'ust' => (string)$d['ust_schluessel'],
] : [
    'bezeichnung' => '', 'text' => '', 'brutto' => '', 'intervall' => 'monatlich', 'start_am' => date('Y-m-d'), 'ende_am' => '', 'typ' => $_GET['typ'] ?? 'ausgabe', 'konto_id' => '',
    'kategorie_id' => '', 'ust_satz' => $kleinunternehmer ? '0' : '19', 'soll_konto' => '', 'haben_konto' => '', 'ust' => '',
];
/** Legt die hochgeladene Datei zur Dauerbuchung im Archiv ab (Vertrag, Police …); gibt einen Zusatz für die Meldung zurück. */
function dauerDateiAblegen(?Archiv $archiv, ?array $datei, int $id, string $start): string
{
    unset($_SESSION['dauer_beleg']);
    if ($archiv === null || $datei === null) {
        return '';
    }
    try {
        $aid = $archiv->ablegen($datei[0], $datei[1], 'fibu', $datei[2] ?? 'vertrag', 'dauerbuchung', $id, $start);
        return ' Datei archiviert als ' . $archiv->finden($aid)['archivnummer'] . '.';
    } catch (RuntimeException $ex) {
        return ' Die Datei konnte nicht archiviert werden (' . $ex->getMessage() . ') – bitte im Archiv unter „Hochladen“ nachreichen.';
    }
}

/** Nur Ablaufsteuerung: Die Rechnung wurde gelesen, die Felder sind vorbelegt, es wird nichts gespeichert. */
final class DauerEingelesen extends Exception
{
}

$fehler = '';
$info = '';
$rueckfrage = null; // Start in der Vergangenheit: Vorschau der nachzuholenden Buchungen, bevor gespeichert wird

if (!istPost()) {
    unset($_SESSION['dauer_beleg']);
}
if (istPost()) {
    csrfPruefen();
    foreach ($felder as $f) {
        if (array_key_exists($f, $_POST)) {
            $w[$f] = trim((string)$_POST[$f]);
        }
    }
    try {
        // Datei fürs Archiv: neu hochgeladen oder – nach der Rückfrage zum Startdatum – aus der Sitzung vorgemerkt
        $datei = fibuBelegLesen($fibuArchiv);
        if ($datei === null && $fibuArchiv !== null && !empty($_SESSION['dauer_beleg'])) {
            $vorgemerkt = json_decode((string)Krypto::entschluesseln((string)$_SESSION['dauer_beleg']), true);
            if (is_array($vorgemerkt) && isset($vorgemerkt['name'], $vorgemerkt['inhalt'])) {
                $datei = [(string)base64_decode((string)$vorgemerkt['inhalt']), (string)$vorgemerkt['name'], (string)($vorgemerkt['art'] ?? 'vertrag')];
            }
        }
        if (!$d && isset($_POST['einlesen'])) {
            // Rechnung vom KI-Assistenten lesen lassen: Felder vorbelegen, noch nichts speichern
            if ($datei === null || ($_FILES['beleg']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new EingabeFehler('Bitte zuerst eine Rechnung auswählen.');
            }
            $gelesen = DauerbuchungKi::lesen(db(), $orgId, $datei[0], $datei[1]);
            foreach (['bezeichnung', 'text', 'brutto', 'typ', 'intervall', 'start_am'] as $k) {
                if ($gelesen[$k] !== '') {
                    $w[$k] = $gelesen[$k];
                }
            }
            if (!$kleinunternehmer && $gelesen['ust_satz'] !== '') {
                $w['ust_satz'] = $gelesen['ust_satz'];
                $w['ust'] = $gelesen['ust_satz'] === '0' ? '' : ($w['typ'] === 'einnahme' ? 'ust' : 'vst') . $gelesen['ust_satz'];
            }
            $_SESSION['dauer_beleg'] = Krypto::verschluesseln((string)json_encode(['name' => $datei[1], 'inhalt' => base64_encode($datei[0]), 'art' => 'buchungsbeleg']));
            $info = 'Der KI-Assistent hat die Rechnung gelesen und die Felder vorbelegt. Bitte alles prüfen' . ($modus === 'euer' ? ', Konto und Kategorie wählen' : ' und die Konten eintragen') . ' und dann „Anlegen“ drücken. Die Rechnung wird dabei im Archiv abgelegt.';
            throw new DauerEingelesen();
        }
        $eingabe = [
            'bezeichnung' => $w['bezeichnung'], 'text' => $w['text'], 'brutto' => $w['brutto'] === '' ? 0 : Geld::parse($w['brutto']), 'intervall' => $w['intervall'],
            'start_am' => $w['start_am'], 'ende_am' => $w['ende_am'], 'typ' => $w['typ'], 'konto_id' => (int)$w['konto_id'], 'kategorie_id' => (int)$w['kategorie_id'],
            'ust_satz' => (int)$w['ust_satz'], 'soll_konto' => $w['soll_konto'], 'haben_konto' => $w['haben_konto'], 'ust' => $w['ust'],
        ];
        $rueck = (string)($_POST['rueck'] ?? '');
        // Rückfrage nur, wenn ein Start neu gesetzt wird: beim Anlegen oder beim Ändern ohne gebuchten Termin
        $neuerStart = !$d || ((int)$d['gebucht'] === 0 && $w['start_am'] !== $d['start_am']);
        if ($neuerStart && $w['start_am'] < date('Y-m-d') && $rueck === '') {
            $rueckfrage = $dauer->vorschau($eingabe);
            if ($rueckfrage['anzahl'] === 0) {
                $rueckfrage = null;
                $rueck = 'nein';
            } elseif ($datei !== null) {
                $_SESSION['dauer_beleg'] = Krypto::verschluesseln((string)json_encode(['name' => $datei[1], 'inhalt' => base64_encode($datei[0]), 'art' => $datei[2] ?? 'vertrag']));
            }
        }
        if ($rueckfrage === null) {
            if ($d) {
                $dauer->aendern($id, $eingabe, $rueck === 'ja');
                $neuId = $id;
                $meldung = 'Gespeichert. Die Änderung gilt für alle noch nicht gebuchten Termine.';
            } else {
                $neuId = $dauer->anlegen($eingabe, $rueck === 'ja');
                $meldung = 'Dauerbuchung angelegt.';
            }
            $erg = $dauer->nachholen();
            flash($meldung . ($erg['gebucht'] > 0 ? ' ' . $erg['gebucht'] . ($erg['gebucht'] === 1 ? ' Buchung' : ' Buchungen') . ' gebucht.' : '') . dauerDateiAblegen($fibuArchiv, $datei, $neuId, $w['start_am']));
            foreach ($erg['fehler'] as $f) {
                if ((int)$f['id'] === $neuId) {
                    flash('Der Termin vom ' . datumDe($f['termin']) . ' konnte nicht gebucht werden: ' . $f['grund'], 'fehler');
                }
            }
            umleiten('fibu/dauerbuchungen.php');
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
        $info = '';
    } catch (DauerEingelesen) {
        // Formular mit den gelesenen Werten erneut anzeigen
    }
}

$konten = $euer?->konten(true) ?? [];
$kategorien = $euer?->kategorien(null, true) ?? [];
$laeufe = $d ? array_slice($dauer->laeufe($id), 0, 24) : [];
$dateien = $d && $fibuArchiv !== null ? $fibuArchiv->zuBezug('dauerbuchung', $id) : [];
$titel = $d ? 'Dauerbuchung bearbeiten' : 'Neue Dauerbuchung';
$unter = 'dauer';
$zusatzSkripte = $modus === 'euer' ? ['js/euer-buchen.js', 'js/spracheingabe.js'] : ['js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
$ustOptionen = ['' => '–'] + ($kleinunternehmer ? [] : DpBuchungen::UST_BEZEICHNUNG);
?>
<?php if ($modus === 'doppik'): ?>
<datalist id="konten-liste">
  <?php foreach ($dpKonten->liste('', true) as $k): ?><option value="<?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?>"></option><?php endforeach; ?>
</datalist>
<?php endif; ?>
<?php if ($info !== ''): ?><div class="hinweis hinweis-info mb-5 max-w-3xl" role="status"><?= e($info) ?></div><?php endif; ?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($d && $d['letzter_fehler']): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert">Der Termin vom <?= datumDe($d['naechster_termin']) ?> konnte nicht gebucht werden: <?= e($d['letzter_fehler']) ?> Er bleibt offen und wird gebucht, sobald der Grund behoben ist.</div><?php endif; ?>
<form method="post" class="karte max-w-3xl" id="euer-buchen" enctype="multipart/form-data">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-5 sm:grid-cols-2">
    <div class="sm:col-span-2"><label class="label" for="bezeichnung">Bezeichnung</label><input class="input" id="bezeichnung" name="bezeichnung" data-sprache="text" value="<?= e($w['bezeichnung']) ?>" maxlength="120" required autofocus placeholder="z. B. Büromiete, Haftpflichtversicherung"></div>
    <?php if ($modus === 'euer'): ?>
      <fieldset class="sm:col-span-2">
        <legend class="label">Art</legend>
        <div class="inline-flex rounded-lg border border-linie bg-papier p-1">
          <?php foreach (['einnahme' => 'Einnahme', 'ausgabe' => 'Ausgabe'] as $wert => $text): ?>
            <label class="cursor-pointer rounded-md px-4 py-1.5 text-sm font-medium has-[:checked]:bg-flaeche has-[:checked]:text-tinte has-[:checked]:shadow-sm text-leise">
              <input type="radio" name="typ" value="<?= $wert ?>" class="sr-only" <?= $w['typ'] === $wert ? 'checked' : '' ?>><?= $text ?>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <div><label class="label" for="konto">Konto</label><select class="select" id="konto" name="konto_id" required><?php foreach ($konten as $k): ?><option value="<?= (int)$k['id'] ?>" <?= (string)$k['id'] === $w['konto_id'] ? 'selected' : '' ?>><?= e($k['name']) ?></option><?php endforeach; ?></select></div>
      <div>
        <label class="label" for="kategorie">Kategorie</label>
        <select class="select" id="kategorie" name="kategorie_id" required>
          <?php foreach ($kategorien as $k): ?><option value="<?= (int)$k['id'] ?>" data-typ="<?= e($k['typ']) ?>" <?= (string)$k['id'] === $w['kategorie_id'] ? 'selected' : '' ?>><?= e($k['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
    <?php else: ?>
      <div><label class="label" for="soll">Sollkonto</label><input class="input" id="soll" name="soll_konto" value="<?= e($w['soll_konto']) ?>" list="konten-liste" required autocomplete="off" placeholder="Nummer oder Name"><p class="hilfe">Bei Kosten das Aufwandskonto, bei Einnahmen das Bankkonto.</p></div>
      <div><label class="label" for="haben">Habenkonto (Gegenkonto)</label><input class="input" id="haben" name="haben_konto" value="<?= e($w['haben_konto']) ?>" list="konten-liste" required autocomplete="off" placeholder="Nummer oder Name"><p class="hilfe">Bei Kosten das Bankkonto, bei Einnahmen das Erlöskonto.</p></div>
    <?php endif; ?>
    <div class="sm:col-span-2"><label class="label" for="text">Buchungstext</label><input class="input" id="text" name="text" data-sprache="text" value="<?= e($w['text']) ?>" maxlength="255" required placeholder="z. B. Büromiete Muster-Straße 1"></div>
    <div><label class="label" for="brutto">Betrag brutto (€)</label><input class="input zahl text-left" id="brutto" name="brutto" value="<?= e($w['brutto']) ?>" inputmode="decimal" required placeholder="0,00"></div>
    <?php if ($modus === 'euer'): ?>
      <div>
        <label class="label" for="ust">Umsatzsteuer</label>
        <select class="select" id="ust" name="ust_satz" <?= $kleinunternehmer ? 'disabled' : '' ?>><?= optionen(['19' => '19 %', '7' => '7 %', '0' => 'ohne (0 %)'], $w['ust_satz']) ?></select>
        <?php if ($kleinunternehmer): ?><input type="hidden" name="ust_satz" value="0"><p class="hilfe">Kleinunternehmer: ohne Umsatzsteuer.</p><?php endif; ?>
      </div>
      <p class="text-sm text-leise sm:col-span-2" id="aufteilung" aria-live="polite"></p>
    <?php else: ?>
      <div>
        <label class="label" for="ust">Steuerschlüssel</label>
        <select class="select" id="ust" name="ust" <?= $kleinunternehmer ? 'disabled' : '' ?>><?= optionen($ustOptionen, $w['ust']) ?></select>
        <p class="hilfe">Mit Schlüssel gilt der Betrag als brutto. Vorsteuer wirkt auf das Sollkonto, Umsatzsteuer auf das Habenkonto.</p>
      </div>
    <?php endif; ?>
    <div><label class="label" for="intervall">Intervall</label><select class="select" id="intervall" name="intervall"><?php foreach (Dauerbuchungen::INTERVALLE as $k => [$name]): ?><option value="<?= $k ?>" <?= $w['intervall'] === $k ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select></div>
    <div>
      <label class="label" for="start">Erster Termin</label>
      <?php if ($d && (int)$d['gebucht'] > 0): ?>
        <input class="input" type="date" id="start" value="<?= e($w['start_am']) ?>" disabled><input type="hidden" name="start_am" value="<?= e($w['start_am']) ?>">
        <p class="hilfe">Nächster Termin: <?= $d['status'] === 'aktiv' ? datumDe($d['naechster_termin']) : 'keiner (beendet)' ?>. Seit der ersten Buchung steht der erste Termin fest; für einen anderen Rhythmus beenden und neu anlegen.</p>
      <?php else: ?>
        <input class="input" type="date" id="start" name="start_am" value="<?= e($w['start_am']) ?>" required>
        <?php if ($d): ?><p class="hilfe">Noch nichts gebucht, der Termin ist änderbar. Nächster Termin: <?= $d['status'] === 'aktiv' ? datumDe($d['naechster_termin']) : 'keiner (beendet)' ?>.</p><?php endif; ?>
      <?php endif; ?>
    </div>
    <div><label class="label" for="ende">Letzter Termin (optional)</label><input class="input" type="date" id="ende" name="ende_am" value="<?= e($w['ende_am']) ?>"><p class="hilfe">Leer lassen, wenn die Buchung unbefristet läuft.</p></div>
    <?php if ($fibuArchiv !== null): ?>
      <div class="sm:col-span-2">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= Archiv::MAX_BYTES ?>">
        <label class="label" for="beleg"><?= $d ? 'Datei zur Dauerbuchung (optional)' : 'Rechnung oder Vertrag (optional)' ?></label>
        <input class="input py-1.5" type="file" id="beleg" name="beleg" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv">
        <p class="hilfe">PDF, Bild, Word, Excel, Text oder CSV, höchstens <?= Archiv::MAX_BYTES / 1048576 ?> MB. Die Datei wird unveränderlich im Archiv abgelegt.<?php if (!empty($_SESSION['dauer_beleg'])): ?> <strong>Die gewählte Datei ist vorgemerkt.</strong><?php endif; ?></p>
        <?php if (!$d): ?>
          <button class="btn btn-rand mt-2" name="einlesen" value="1" formnovalidate>Rechnung einlesen und Felder ausfüllen</button>
          <p class="hilfe">Der KI-Assistent liest Betrag, Text, Steuersatz und Datum aus PDF, JPG, PNG, WEBP, DOCX, XLSX oder CSV. Dazu geht der Inhalt an das KI-Modell Ihrer Organisation; Fotos und Scans liest nur ein Claude-Modell. Sie prüfen die Vorschläge, gespeichert wird erst mit „Anlegen“.</p>
        <?php endif; ?>
        <?php if ($dateien !== []): ?>
          <ul class="mt-2 space-y-1 text-sm">
            <?php foreach ($dateien as $a): ?><li><a class="underline" href="<?= e(url('archiv/eintrag.php', ['id' => (int)$a['id']])) ?>"><?= e($a['archivnummer'] . ' – ' . $a['dateiname']) ?></a></li><?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if ($rueckfrage !== null): ?>
      <div class="hinweis hinweis-warn sm:col-span-2" role="alert">
        <strong>Der Start liegt in der Vergangenheit.</strong>
        Rückwirkend <?= (int)$rueckfrage['anzahl'] === 1 ? 'würde 1 Buchung' : 'würden ' . (int)$rueckfrage['anzahl'] . ' Buchungen' ?> nachgeholt, zusammen <?= e(Geld::format($rueckfrage['summe'], true)) ?>, vom <?= datumDe($rueckfrage['erster']) ?> bis <?= datumDe($rueckfrage['letzter']) ?>.
        Wollen Sie sie nachbuchen, oder soll es erst mit dem nächsten künftigen Termin losgehen?
      </div>
    <?php endif; ?>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <a class="btn btn-geist" href="<?= e(url('fibu/dauerbuchungen.php')) ?>">Abbrechen</a>
    <div class="flex flex-wrap gap-2">
      <?php if ($rueckfrage !== null): ?>
        <button class="btn btn-rand" name="rueck" value="nein">Erst ab dem nächsten Termin</button>
        <button class="btn btn-primaer" name="rueck" value="ja">Rückwirkend buchen</button>
      <?php else: ?>
        <button class="btn btn-primaer"><?= $d ? 'Speichern' : 'Anlegen' ?></button>
      <?php endif; ?>
    </div>
  </div>
</form>
<?php if ($laeufe !== []): ?>
<section class="karte mt-6 max-w-3xl">
  <div class="karte-inhalt"><h2 class="font-kopf text-base font-semibold text-tinte">Gebuchte Termine</h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Termin</th><th>Beleg</th><th>Gebucht am</th></tr></thead>
    <tbody>
    <?php foreach ($laeufe as $l):
        $b = (int)$l['buchung_id'] > 0 ? ($l['buchung_art'] === 'euer' ? $euer?->buchung((int)$l['buchung_id']) : (new DpBuchungen(db(), $orgId))->buchung((int)$l['buchung_id'])) : null; ?>
      <tr><td><?= datumDe($l['termin']) ?></td><td><?= e((string)($b['belegnummer'] ?? '–')) ?></td><td class="text-leise"><?= date('d.m.Y H:i', strtotime((string)$l['gebucht_am'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
