<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht();
$euer = $modus === 'euer'; // EÜR: ohne Sachkonten, der Erlös geht auf ein Bank- oder Kassenkonto

$anlagen = new Anlagen(db(), $orgId);
$konten = new DpKonten(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$a = $id > 0 ? $anlagen->nachId($id) : null;
if ($id > 0 && $a === null) {
    http_response_code(404);
    exit('Anlage nicht gefunden.');
}

$felder = ['bezeichnung', 'datum', 'betrag', 'methode', 'nd', 'anlage_konto', 'afa_konto'];
$w = $a ? ['betrag' => Geld::format(Geld::ausDb($a['betrag']))] + array_intersect_key($a, array_flip($felder))
    : ['bezeichnung' => '', 'datum' => date('Y-m-d'), 'betrag' => '', 'methode' => 'linear', 'nd' => '', 'anlage_konto' => '', 'afa_konto' => ''];
$euerKonten = $euer ? (new Euer(db(), $orgId))->konten(true) : [];
$weg = ['datum' => date('Y-m-d'), 'erloes' => '', 'geldkonto' => $euer ? (string)($euerKonten[0]['id'] ?? '') : Kontenrahmen::konto($kontenrahmen, 'bank')];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['abgang'])) {
            foreach ($weg as $k => $_) {
                $weg[$k] = trim((string)($_POST[$k] ?? ''));
            }
            $anlagen->abgang($id, $weg['datum'], $weg['erloes'] === '' ? 0 : Geld::parse($weg['erloes']), $weg['geldkonto']);
            flash($euer ? 'Abgang erfasst.' : 'Abgang gebucht.');
            umleiten('fibu/anlage.php', ['id' => $id]);
        }
        if (isset($_POST['zuruecknehmen'])) {
            $anlagen->abgangZuruecknehmen($id);
            flash($euer ? 'Abgang zurückgenommen, ein gebuchter Erlös ist storniert.' : 'Abgang zurückgenommen, seine Buchungen sind storniert.');
            umleiten('fibu/anlage.php', ['id' => $id]);
        }
        if (isset($_POST['loeschen'])) {
            $anlagen->loeschen($id);
            flash('Anlage gelöscht.');
            umleiten('fibu/anlagen.php');
        }
        foreach ($felder as $f) {
            $w[$f] = trim((string)($_POST[$f] ?? ''));
        }
        $eingabe = ['betrag' => $w['betrag'] === '' ? 0 : Geld::parse($w['betrag'])] + $w;
        if ($a) {
            $anlagen->aendern($id, $eingabe);
            flash('Anlage gespeichert.');
        } else {
            $anlagen->anlegen($eingabe);
            flash($euer ? 'Anlage erfasst. Die AfA zählt jetzt in der EÜR.' : 'Anlage erfasst. Die AfA wird unter „Anlagen“ je Geschäftsjahr gebucht.');
        }
        umleiten('fibu/anlagen.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$gebucht = $a ? $anlagen->buchungen($id) : [];
$plan = $a ? Anlagen::planVon($a) : [];
$festJahre = $euer && $a ? array_values(array_intersect($anlagen->festgeschrieben(), array_keys($plan))) : [];
$fest = $a !== null && ($gebucht !== [] || $a['abgang_am'] !== null || $festJahre !== []);
$aus = $fest ? 'disabled' : '';
$aktive = $konten->liste('', true);
// Fehlt AfA aus früheren Jahren, bliebe nach einem Abgang ein Rest auf dem Anlagekonto
$offenFrueher = !$euer && $a && !$a['abgang_am'] ? $anlagen->offeneJahreVor((int)substr($weg['datum'], 0, 4)) : [];

$titel = $a ? 'Anlage ' . $a['nummer'] : 'Neue Anlage';
$unter = 'anlagen';
$zusatzSkripte = ['js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<datalist id="anlage-konten"><?php foreach ($aktive as $k): if ($k['art'] !== 'aktiv' || $k['nummer'] > Anlagen::anlageBis($kontenrahmen)) continue; ?><option value="<?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?>"></option><?php endforeach; ?></datalist>
<datalist id="afa-konten"><?php foreach ($aktive as $k): if ($k['art'] !== 'aufwand') continue; ?><option value="<?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?>"></option><?php endforeach; ?></datalist>
<datalist id="geld-konten"><?php foreach ($aktive as $k): if ($k['art'] !== 'aktiv' || $k['nummer'] <= '0999') continue; ?><option value="<?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?>"></option><?php endforeach; ?></datalist>
<datalist id="dauern">
  <?php foreach ([1 => 'Computer, Software', 3 => 'Smartphone, Tablet', 6 => 'Pkw', 7 => 'Drucker, Kopierer', 8 => 'Fotovoltaik-Zubehör, Geräte', 9 => 'Lkw', 13 => 'Büromöbel', 14 => 'Ladeneinrichtung', 33 => 'Geschäftsgebäude'] as $jahreZahl => $beispiel): ?>
    <option value="<?= $jahreZahl ?>"><?= e($beispiel) ?></option>
  <?php endforeach; ?>
</datalist>

<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<?php if ($fest): ?><div class="hinweis hinweis-info mb-5 max-w-3xl"><?= !$euer ? 'Zu dieser Anlage ist schon etwas gebucht, die Angaben sind deshalb fest. Zum Ändern zuerst die Buchungen im Journal stornieren bzw. den Abgang zurücknehmen.'
    : ($festJahre !== [] ? 'Die AfA ' . e(implode(', ', $festJahre)) . ' ist festgeschrieben, die Angaben sind deshalb fest. Zum Ändern unter „Anlagen“ die Festschreibung aufheben.'
        : 'Für diese Anlage ist ein Abgang erfasst. Zum Ändern zuerst den Abgang zurücknehmen.') ?></div><?php endif; ?>

<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-5 sm:grid-cols-2">
    <div class="sm:col-span-2"><label class="label" for="bezeichnung">Bezeichnung</label><input class="input" id="bezeichnung" name="bezeichnung"<?= $fest ? '' : ' data-sprache="text"' ?> value="<?= e($w['bezeichnung']) ?>" maxlength="120" required placeholder="z. B. Notebook Buchhaltung" <?= $aus ?>></div>
    <div><label class="label" for="datum">Anschaffungsdatum</label><input class="input" type="date" id="datum" name="datum" value="<?= e($w['datum']) ?>" required <?= $aus ?>></div>
    <div><label class="label" for="betrag">Anschaffungskosten <?= $kleinunternehmer ? 'brutto' : 'netto' ?> (€)</label><input class="input zahl text-left" id="betrag" name="betrag" value="<?= e($w['betrag']) ?>" inputmode="decimal" required placeholder="0,00" <?= $aus ?>></div>
    <div><label class="label" for="methode">Abschreibungsart</label><select class="select" id="methode" name="methode" <?= $aus ?>><?= optionen(Anlagen::METHODEN, $w['methode']) ?></select>
      <p class="hilfe">GWG bis 800 € netto, Sammelposten über 250 € bis 1.000 €, degressiv nur für bewegliche Güter mit Anschaffung vom 01.07.2025 bis 31.12.2027.</p></div>
    <div><label class="label" for="nd">Nutzungsdauer (Jahre)</label><input class="input" type="number" id="nd" name="nd" value="<?= e((string)$w['nd']) ?>" min="1" max="100" list="dauern" <?= $aus ?>>
      <p class="hilfe">Nach der amtlichen AfA-Tabelle. Bei GWG und Sammelposten nicht nötig.</p></div>
    <?php if (!$euer): ?>
    <div><label class="label" for="anlagekonto">Anlagekonto</label><input class="input" id="anlagekonto" name="anlage_konto" value="<?= e($w['anlage_konto']) ?>" list="anlage-konten" required autocomplete="off" placeholder="Nummer oder Name" <?= $aus ?>>
      <p class="hilfe">Das Konto, auf das die Anschaffung gebucht wurde.</p></div>
    <div><label class="label" for="afakonto">AfA-Konto (optional)</label><input class="input" id="afakonto" name="afa_konto" value="<?= e($w['afa_konto']) ?>" list="afa-konten" autocomplete="off" placeholder="leer = passendes Konto" <?= $aus ?>></div>
    <?php endif; ?>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-2 border-t border-linie px-5 py-4">
    <a class="btn btn-geist" href="<?= e(url('fibu/anlagen.php')) ?>"><?= $fest ? 'Zurück' : 'Abbrechen' ?></a>
    <?php if (!$fest): ?>
    <div class="flex flex-wrap gap-2">
      <button class="btn btn-primaer"><?= $a ? 'Speichern' : 'Erfassen' ?></button>
      <?php if ($a): ?><button class="btn btn-geist" name="loeschen" value="1" formnovalidate data-bestaetigen="Anlage „<?= e($a['bezeichnung']) ?>“ löschen?">Löschen</button><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</form>

<?php if ($a): ?>
<section class="karte mt-6 max-w-3xl">
  <div class="karte-inhalt"><h2 class="font-kopf text-base font-semibold text-tinte">AfA-Plan</h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Jahr</th><th class="zahl">AfA</th><th class="zahl">Restwert</th><th><?= $euer ? 'Stand' : 'Gebucht' ?></th></tr></thead>
    <tbody>
    <?php $rest = Geld::ausDb($a['betrag']); foreach ($plan as $j => $betrag): $rest -= $betrag;
        $belege = array_column(array_filter($gebucht, fn($b) => $b['jahr'] === $j), 'belegnummer'); ?>
      <tr><td><?= $j ?></td><td class="zahl"><?= geld($betrag, false) ?></td><td class="zahl"><?= geld($rest, false) ?></td><td class="text-leise"><?= $euer ? (in_array($j, $festJahre, true) ? 'festgeschrieben' : '–') : ($belege === [] ? '–' : e(implode(', ', $belege))) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>

<section class="karte mt-6 max-w-3xl">
  <?php if ($a['abgang_am']): ?>
    <form method="post" class="karte-inhalt flex flex-wrap items-center justify-between gap-3"><?= csrfFeld() ?>
      <p class="text-sm">Abgang am <strong><?= datumDe($a['abgang_am']) ?></strong> erfasst.</p>
      <button class="btn btn-rand" name="zuruecknehmen" value="1" data-bestaetigen="Abgang zurücknehmen? <?= $euer ? 'Ein gebuchter Erlös wird storniert.' : 'Seine Buchungen werden storniert.' ?>">Abgang zurücknehmen</button>
    </form>
  <?php else: ?>
    <form method="post"><?= csrfFeld() ?>
      <div class="karte-inhalt grid gap-5 sm:grid-cols-3">
        <div class="sm:col-span-3"><h2 class="font-kopf text-base font-semibold text-tinte">Abgang (Verkauf oder Verschrottung)</h2>
          <p class="hilfe"><?= $a['methode'] === 'sammel' ? 'Der Sammelposten wird unverändert weiter abgeschrieben, gebucht wird nur ein Verkaufserlös.'
            : ($euer ? 'Die AfA zählt bis zum Vormonat, der Restwert ist im Abgangsjahr Betriebsausgabe. Gebucht wird nur ein Verkaufserlös.' : 'Gebucht werden die AfA bis zum Vormonat und der Restwert als Verlust aus dem Abgang.') ?></p>
          <?php if ($offenFrueher !== []): ?><div class="hinweis hinweis-warn mt-3">Für <?= e(implode(', ', $offenFrueher)) ?> ist noch AfA offen. Bitte zuerst unter „Anlagen“ buchen.</div><?php endif; ?></div>
        <div><label class="label" for="weg-datum">Abgang am</label><input class="input" type="date" id="weg-datum" name="datum" value="<?= e($weg['datum']) ?>" required></div>
        <div><label class="label" for="erloes">Erlös brutto (€, optional)</label><input class="input zahl text-left" id="erloes" name="erloes" value="<?= e($weg['erloes']) ?>" inputmode="decimal" placeholder="0,00">
          <?php if (!$kleinunternehmer): ?><p class="hilfe">Wird mit 19 % Umsatzsteuer gebucht.</p><?php endif; ?></div>
        <div><label class="label" for="geldkonto">Geldkonto für den Erlös</label>
          <?php if ($euer): ?><select class="select" id="geldkonto" name="geldkonto"><?= optionen(array_column($euerKonten, 'name', 'id'), $weg['geldkonto']) ?></select>
          <?php else: ?><input class="input" id="geldkonto" name="geldkonto" value="<?= e($weg['geldkonto']) ?>" list="geld-konten" autocomplete="off"><?php endif; ?></div>
      </div>
      <div class="flex justify-end border-t border-linie px-5 py-4"><button class="btn btn-rand" name="abgang" value="1" data-bestaetigen="Abgang jetzt <?= $euer ? 'erfassen' : 'buchen' ?>?">Abgang <?= $euer ? 'erfassen' : 'buchen' ?></button></div>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
