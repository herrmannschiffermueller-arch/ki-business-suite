<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$best = new Bestellungen(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$b = $best->nachId($id);
if ($b === null) {
    http_response_code(404);
    exit('Bestellung nicht gefunden.');
}
$kiDa = EinkaufAgent::verfuegbar($ich['org']);
$absender = (string)$ich['benutzer']['name'];
$hatPostfach = Kommunikation::konten($ich['org'], (int)$ich['benutzer_id'], db()) !== []; // Versand aus der Suite im Design der Organisation

if (istPost()) {
    csrfPruefen();
    try {
        $aktion = (string)($_POST['aktion'] ?? '');
        $pos = $best->positionen($id);
        switch ($aktion) {
            case 'anfordern':
                $neuerStatus = $best->anfordern($id);
                if ($neuerStatus === 'freigegeben') {
                    workflowNachBestellfreigabe($id);
                }
                flash($neuerStatus === 'zur_freigabe' ? 'Die Bestellung liegt über der Wertgrenze und wartet auf die Freigabe durch eine zweite Person.' : 'Bestellung freigegeben.');
                break;
            case 'freigeben':
                $best->freigeben($id, (int)$ich['benutzer_id']);
                workflowNachBestellfreigabe($id);
                flash('Bestellung freigegeben.');
                break;
            case 'zurueckweisen':
                $best->zurueckweisen($id);
                flash('Zur Überarbeitung zurückgegeben.');
                break;
            case 'bestellt':
                $best->bestellt($id);
                flash('Als bestellt vermerkt.');
                break;
            case 'stornieren':
                $best->stornieren($id);
                flash('Bestellung storniert.');
                break;
            case 'loeschen':
                $best->loeschen($id);
                flash('Bestellung gelöscht.');
                umleiten('bestellungen/index.php');
                break;
            case 'mail':
            case 'mail_verzug':
                $art = $aktion === 'mail' ? 'bestellung' : 'verzug';
                $tage = Bestellungen::verzug($b);
                $m = $kiDa ? (new EinkaufAgent(db(), $orgId))->bestellMail($art, $b, $pos, $tage)
                    : ($art === 'bestellung' ? Bestellungen::mailVorlage($b, $pos, $absender) : Bestellungen::verzugVorlage($b, $tage, $absender));
                $best->mailSpeichern($id, $m['betreff'], $m['text']);
                flash($kiDa ? 'Entwurf von der KI erstellt – bitte prüfen.' : 'Entwurf aus der Vorlage erstellt.');
                break;
            case 'mail_speichern':
                $best->mailSpeichern($id, (string)($_POST['betreff'] ?? ''), (string)($_POST['text'] ?? ''));
                flash('Entwurf gespeichert.');
                break;
            case 'mail_senden':
                $best->mailSpeichern($id, (string)($_POST['betreff'] ?? ''), (string)($_POST['text'] ?? ''));
                umleiten('kommunikation/schreiben.php', ['bestellung' => $id]);
                break;
            case 'wareneingang':
                $s = $best->wareneingang($id, (array)($_POST['menge'] ?? []), (string)($_POST['datum'] ?? ''), (string)($_POST['notiz'] ?? ''));
                flash($s === 'geliefert' ? 'Wareneingang gebucht – die Bestellung ist vollständig geliefert.' : 'Wareneingang gebucht – Teillieferung.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('bestellungen/ansehen.php', ['id' => $id]);
}

$pos = $best->positionen($id);
$summe = array_sum(array_column($pos, 'wert'));
$abgleich = $best->abgleich($id);
$eingaenge = $best->wareneingaenge($id);
$verzug = Bestellungen::verzug($b);
$imWareneingang = in_array($b['status'], ['bestellt', 'teilgeliefert'], true);
$menge = fn($x) => rtrim(rtrim(number_format((float)$x, 3, ',', ''), '0'), ',');

$titel = 'Bestellung ' . $b['nummer'];
$app = 'bestellungen';
$zusatzSkripte = ['js/spracheingabe.js'];
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('bestellungen/index.php')) . '">Zur Liste</a>'
    . ($b['status'] === 'entwurf' ? '<a class="btn btn-primaer" href="' . e(url('bestellungen/bearbeiten.php', ['id' => $id])) . '">Bearbeiten</a>' : '');
$anhaenge = (new BestellungDateien(db(), $orgId))->liste($id);
require __DIR__ . '/../includes/kopf.php';
$zeile = fn(string $label, string $wert) => '<div class="grid grid-cols-[8rem_1fr] gap-3 py-2"><dt class="text-leise">' . e($label) . '</dt><dd class="min-w-0 text-tinte">' . $wert . '</dd></div>';
?>
<?php if ($anhaenge !== []): ?>
<section class="karte mb-5">
  <div class="karte-inhalt">
    <h2 class="mb-2 text-base font-semibold text-tinte">Dateien zur Bestellung</h2>
    <ul class="divide-y divide-linie text-sm">
      <?php foreach ($anhaenge as $d): ?><li class="py-2"><a class="break-all font-medium underline" href="<?= e(url('bestellungen/datei.php', ['id' => $d['id']])) ?>"><?= e($d['name']) ?></a> <span class="text-leise">(<?= e(Archiv::groesseText($d['groesse'])) ?>)</span></li><?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>

<div class="grid gap-5 lg:grid-cols-3">
  <section class="karte">
    <div class="karte-inhalt">
      <div class="mb-2 flex items-center justify-between"><h2 class="text-base font-semibold text-tinte">Bestellung</h2><span class="badge<?= in_array($b['status'], ['freigegeben', 'zur_freigabe'], true) ? ' badge-akzent' : '' ?>"><?= e(Bestellungen::STATUS[$b['status']]) ?></span></div>
      <dl class="divide-y divide-linie text-sm">
        <?= $zeile('Lieferant', '<a href="' . e(url('lieferanten/ansehen.php', ['id' => $b['kontakt_id']])) . '">' . e($b['firmenname']) . '</a>') ?>
        <?= $zeile('Datum', e(date('d.m.Y', strtotime($b['datum'])))) ?>
        <?= $zeile('Liefertermin', $b['liefertermin'] ? e(date('d.m.Y', strtotime($b['liefertermin']))) : '–') ?>
        <?= $zeile('Netto', '<strong>' . e(Geld::format($summe)) . ' €</strong>') ?>
        <?= $zeile('Bemerkung', e((string)$b['bemerkung'])) ?>
      </dl>
      <?php if ($b['status'] === 'zur_freigabe'): ?><p class="hinweis mt-3" role="note">Über <?= e(Geld::format(Bestellungen::FREIGABEGRENZE_CENT)) ?> € netto: Eine zweite Person muss freigeben.</p><?php endif; ?>
    </div>
  </section>

  <section class="karte min-w-0 lg:col-span-2">
    <div class="karte-inhalt">
      <h2 class="mb-3 text-base font-semibold text-tinte">Positionen</h2>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Pos.</th><th>Bezeichnung</th><th class="text-right">Menge</th><th class="text-right">Preis</th><th class="text-right">Wert</th><th class="text-right">Geliefert</th></tr></thead>
        <tbody>
        <?php foreach ($pos as $p): ?>
          <tr><td><?= (int)$p['pos'] ?></td><td class="text-tinte"><?= e($p['bezeichnung']) ?></td>
            <td class="text-right tabular-nums"><?= e($menge($p['menge'])) ?> <?= e($p['einheit']) ?></td>
            <td class="text-right tabular-nums"><?= e(Geld::format((int)$p['preis_cent'])) ?> €</td>
            <td class="text-right tabular-nums"><?= e(Geld::format($p['wert'])) ?> €</td>
            <td class="text-right tabular-nums<?= $p['offen'] <= 0.0005 ? ' text-tinte' : '' ?>"><?= e($menge($p['geliefert'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <form method="post" class="mt-4 flex flex-wrap gap-2"><?= csrfFeld() ?>
        <?php if ($b['status'] === 'entwurf'): ?><button class="btn btn-primaer" name="aktion" value="anfordern"><?= $summe > Bestellungen::FREIGABEGRENZE_CENT ? 'Zur Freigabe geben' : 'Freigeben' ?></button><a class="btn btn-rand" href="<?= e(url('bestellungen/bearbeiten.php', ['id' => $id])) ?>">Ändern</a><?php endif; ?>
        <?php if ($b['status'] === 'zur_freigabe'): ?><button class="btn btn-primaer" name="aktion" value="freigeben">Freigeben</button><button class="btn btn-rand" name="aktion" value="zurueckweisen">Zurückweisen</button><?php endif; ?>
        <?php if ($b['status'] === 'freigegeben'): ?><button class="btn btn-primaer" name="aktion" value="bestellt" title="Nach dem Versand der Bestellmail">Als bestellt vermerken</button><?php endif; ?>
        <?php if (in_array($b['status'], ['entwurf', 'zur_freigabe', 'freigegeben', 'bestellt'], true) && $eingaenge === []): ?><button class="btn btn-rand" name="aktion" value="stornieren" data-bestaetigen="Bestellung stornieren?">Stornieren</button><?php endif; ?>
        <?php if (in_array($b['status'], ['entwurf', 'storniert'], true)): ?><button class="btn btn-rand" name="aktion" value="loeschen" data-bestaetigen="Bestellung endgültig löschen?">Löschen</button><?php endif; ?>
      </form>
    </div>
  </section>
</div>

<?php if ($abgleich['befunde'] !== [] || $b['status'] !== 'entwurf'): ?>
<section class="karte mt-5">
  <div class="karte-inhalt">
    <h2 class="mb-3 text-base font-semibold text-tinte">3-Wege-Abgleich</h2>
    <div class="mb-3 grid gap-3 text-sm sm:grid-cols-3">
      <div><p class="text-leise">Bestellt (netto)</p><p class="text-lg font-semibold tabular-nums text-tinte"><?= e(Geld::format($abgleich['bestellt'])) ?> €</p></div>
      <div><p class="text-leise">Geliefert (netto)</p><p class="text-lg font-semibold tabular-nums text-tinte"><?= e(Geld::format($abgleich['geliefert'])) ?> €</p></div>
      <div><p class="text-leise">Berechnet (netto)</p><p class="text-lg font-semibold tabular-nums text-tinte"><?= e(Geld::format($abgleich['berechnet'])) ?> €</p></div>
    </div>
    <?php foreach ($abgleich['befunde'] as $bf): ?><p class="hinweis<?= $bf['stufe'] === 'warnung' ? ' hinweis-fehler' : '' ?> mb-2" role="note"><?= e($bf['text']) ?></p><?php endforeach; ?>
    <?php if (appAn('eingangsrechnungen')): ?><p class="hilfe">Rechnungen ordnest du beim Erfassen unter „Eingangsrechnungen“ dieser Bestellung zu.</p><?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($imWareneingang): ?>
<section class="karte mt-5">
  <form method="post" class="karte-inhalt grid gap-3 sm:grid-cols-4">
    <?= csrfFeld() ?><input type="hidden" name="aktion" value="wareneingang">
    <h2 class="text-base font-semibold text-tinte sm:col-span-4">Wareneingang buchen</h2>
    <?php foreach ($pos as $p): if ($p['offen'] <= 0.0005) continue; ?>
      <div class="sm:col-span-2"><label class="label" for="m-<?= (int)$p['id'] ?>">Pos. <?= (int)$p['pos'] ?> <?= e($p['bezeichnung']) ?> (offen: <?= e($menge($p['offen'])) ?> <?= e($p['einheit']) ?>)</label>
        <input class="input" id="m-<?= (int)$p['id'] ?>" name="menge[<?= (int)$p['id'] ?>]" inputmode="decimal" placeholder="eingegangene Menge"></div>
    <?php endforeach; ?>
    <div><label class="label" for="w-datum">Eingangsdatum</label><input class="input" id="w-datum" type="date" name="datum" value="<?= e(date('Y-m-d')) ?>" required></div>
    <div class="sm:col-span-3"><label class="label" for="w-notiz">Notiz (z. B. Lieferschein-Nr., Mängel)</label><input class="input" id="w-notiz" name="notiz" data-sprache="text" maxlength="500"></div>
    <div class="sm:col-span-4"><button class="btn btn-primaer">Wareneingang buchen</button></div>
  </form>
</section>
<?php endif; ?>

<?php if ($eingaenge !== []): ?>
<section class="karte mt-5">
  <div class="karte-inhalt"><h2 class="mb-3 text-base font-semibold text-tinte">Wareneingänge</h2></div>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Datum</th><th>Pos.</th><th>Bezeichnung</th><th class="text-right">Menge</th><th>Notiz</th></tr></thead>
    <tbody><?php foreach ($eingaenge as $w): ?><tr><td class="whitespace-nowrap"><?= e(date('d.m.Y', strtotime($w['datum']))) ?></td><td><?= (int)$w['pos'] ?></td><td><?= e($w['bezeichnung']) ?></td><td class="text-right tabular-nums"><?= e($menge($w['menge'])) ?> <?= e($w['einheit']) ?></td><td class="text-leise"><?= e((string)$w['notiz']) ?></td></tr><?php endforeach; ?></tbody>
  </table></div>
</section>
<?php endif; ?>

<?php if (in_array($b['status'], Bestellungen::MAIL_STATUS, true)): ?>
<section class="karte mt-5 max-w-3xl">
  <form method="post" class="karte-inhalt grid gap-3">
    <?= csrfFeld() ?>
    <h2 class="text-base font-semibold text-tinte"><?= $verzug > 0 ? 'Mail an den Lieferanten (Lieferverzug seit ' . $verzug . ' Tagen)' : 'Bestellmail' ?></h2>
    <div><label class="label" for="ml-b">Betreff</label><input class="input" id="ml-b" name="betreff" data-sprache="text" value="<?= e((string)$b['mail_betreff']) ?>" maxlength="200"></div>
    <div><label class="label" for="ml-t">Text</label><textarea class="textarea min-h-40" id="ml-t" name="text" data-sprache="brieftext" rows="8" maxlength="10000"><?= e((string)$b['mail_text']) ?></textarea></div>
    <div class="flex flex-wrap gap-2">
      <button class="btn btn-rand" name="aktion" value="<?= $verzug > 0 ? 'mail_verzug' : 'mail' ?>"><?= $kiDa ? 'Mit KI entwerfen' : 'Aus Vorlage entwerfen' ?></button>
      <button class="btn btn-rand" name="aktion" value="mail_speichern">Entwurf speichern</button>
      <?php if ($hatPostfach && $b['email'] !== ''): ?><button class="btn btn-primaer" name="aktion" value="mail_senden" title="Im Design eurer Organisation aus deinem Postfach senden">Vorschau und senden</button><?php elseif ($b['email'] !== '' && trim((string)$b['mail_text']) !== ''): ?><a class="btn btn-rand" href="mailto:<?= e($b['email']) ?>?subject=<?= rawurlencode((string)$b['mail_betreff']) ?>&body=<?= rawurlencode(Bestellungen::versandText($b, $pos, (string)$b['mail_text'])) ?>">In Mailprogramm öffnen</a><?php endif; ?>
    </div>
    <?php if ($b['email'] === ''): ?><p class="hilfe">Zum Senden fehlt beim Lieferanten die E-Mail-Adresse (<a href="<?= e(url('lieferanten/bearbeiten.php', ['id' => $b['kontakt_id']])) ?>">Lieferant bearbeiten</a>).</p>
    <?php elseif (!$hatPostfach): ?><p class="hilfe">Zum Senden aus der Suite braucht es ein Postfach: <a href="<?= e(url('einstellungen/index.php')) ?>">Postfach einrichten</a></p><?php endif; ?>
  </form>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
