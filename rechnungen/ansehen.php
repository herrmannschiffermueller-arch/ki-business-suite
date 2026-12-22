<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$rech = new Rechnungen(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$r = $rech->nachId($id);
if ($r === null) {
    http_response_code(404);
    exit('Rechnung nicht gefunden.');
}

$eRechnung = new ERechnung(db(), $orgId);

if (istPost()) {
    csrfPruefen();
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'stellen':
                flash('Rechnung ' . $rech->stellen($id) . ' gestellt.');
                break;
            case 'bezahlt':
                $rech->bezahlt($id, (string)($_POST['datum'] ?? date('Y-m-d')), !empty($_POST['konto_id']) ? (int)$_POST['konto_id'] : null);
                if ($r['art'] === 'gutschrift') {
                    flash('Als ausgezahlt markiert' . (appAn('fibu') && $ich['org']['fibu_modus'] ? ' und in der FIBU gebucht.' : '.'));
                    break;
                }
                workflowNachZahlung($id);
                flash('Als bezahlt markiert' . (!appAn('fibu') ? '.' : ($ich['org']['fibu_modus'] ? ' und in der FIBU gebucht.' : '. Tipp: Mit eingerichteter FIBU wird die Zahlung automatisch gebucht.')));
                break;
            case 'mail':
                ini_set('memory_limit', '256M'); // PDF und Anhänge liegen beim Versand im Speicher
                $rech->perMailSenden($id, (string)($_POST['an'] ?? ''), (string)($_POST['betreff'] ?? ''), (string)($_POST['text'] ?? ''), $ich['benutzer_id'], (string)$ich['benutzer']['name'],
                    (array)($_POST['anhang'] ?? []), !empty($_POST['erechnung'])); // ohne Häkchen: nur das PDF
                flash('Rechnung per E-Mail an ' . trim((string)$_POST['an']) . ' gesendet.');
                break;
            case 'bestaetigen':
                $eRechnung->bestaetigen($id, (string)($_POST['ust0_grund'] ?? ''), (string)($_POST['ust0_paragraf'] ?? ''),
                    (string)($_POST['leistung_von'] ?? ''), (string)($_POST['leistung_bis'] ?? ''));
                flash('Die E-Rechnung ist erzeugt.');
                break;
            case 'stornieren':
                $storno = $rech->stornieren($id);
                if ($storno !== null) {
                    flash('Storniert. Die E-Rechnung war schon herausgegeben, deshalb gibt es diese Stornorechnung – bitte an den Kunden senden.');
                    umleiten('rechnungen/ansehen.php', ['id' => $storno]);
                }
                flash('Rechnung storniert.');
                break;
            case 'loeschen':
                $rech->entwurfLoeschen($id);
                flash('Entwurf gelöscht.');
                umleiten('rechnungen/index.php');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    } catch (RuntimeException $ex) {
        flash('Versand gescheitert: ' . $ex->getMessage(), 'fehler');
    }
    umleiten('rechnungen/ansehen.php', ['id' => $id]);
}

// Gutschrift: Beträge positiv mit Gutschrift-Überschrift, Bezug auf die Ursprungsrechnung
$gutschrift = $r['art'] === 'gutschrift';
$storno = $r['art'] === 'storno';
$korrektur = $gutschrift || $storno;
$vz = $rech->vorzeichen($r);
$bezug = $rech->bezug($r);
$summen = $vz < 0 ? Rechnungen::betraege($rech->summenJeSatz($r)) : $rech->summenJeSatz($r);
$verrechnet = $gutschrift ? 0 : $rech->verrechnet($id);
$anhangListe = (new RechnungAnhaenge(db(), $orgId))->liste($id);
$zusatzSkripte = ['js/rechnung-anhang.js'];
$wort = $storno ? 'Stornorechnung' : ($gutschrift ? 'Gutschrift' : 'Rechnung');
$sendbar = in_array($r['status'], ['offen', 'bezahlt'], true) || $storno;
$titel = $r['nummer'] ? $wort . ' ' . $r['nummer'] : $wort . 'sentwurf';
$app = 'rechnungen';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('rechnungen/pdf.php', ['id' => $id])) . '" target="_blank" rel="noopener">PDF ansehen</a>'
    . '<a class="btn btn-rand" href="' . e(url('rechnungen/pdf.php', ['id' => $id, 'download' => 1])) . '">PDF herunterladen</a>';
// Gestellte Rechnungen liegen als PDF im Archiv (App „Archiv“)
if (appAn('archiv') && (new Archiv(db(), $orgId))->zuBezug('rechnung', $id) !== []) {
    $kopfAktionen .= '<a class="btn btn-rand" href="' . e(url('archiv/index.php', ['bezug' => 'rechnung-' . $id])) . '">Im Archiv</a>';
}
// E-Rechnung: vorhanden bzw. erzeugbar, oder bei alten Rechnungen erst nach Bestätigung der übernommenen Daten
$xmlDa = (string)($r['e_xml'] ?? '') !== '';
$gestellt = $r['status'] !== 'entwurf';
$vorschau = $gestellt && !$xmlDa ? $eRechnung->vorschau($id) : null;
$xmlMoeglich = $xmlDa || ($gestellt && in_array($r['status'], ['offen', 'bezahlt'], true) && ((string)($r['e_stand'] ?? '') !== '' || $vorschau !== null));
$offen = $xmlMoeglich && !$xmlDa ? ($vorschau ?? $eRechnung->offen($r)) : ['brauchtGrund' => false, 'brauchtZeitraum' => false];
$bestaetigenNoetig = in_array($r['status'], ['offen', 'bezahlt'], true) && ($vorschau !== null || $offen['brauchtGrund'] || $offen['brauchtZeitraum']);
$erhaelt = $eRechnung->erhaelt($r);
// Hinweis zur Pflicht ab 2027: inländische Firma ohne Häkchen
$rKontakt = !empty($r['kontakt_id']) ? (new Kontakte(db(), $orgId))->nachId((int)$r['kontakt_id']) : null;
$pflichtHinweis = !$erhaelt && $rKontakt !== null && ($rKontakt['typ'] === 'firma' || !empty($rKontakt['firma_id']))
    && Laender::iso((string)($rKontakt['typ'] === 'firma' ? $rKontakt['land'] : ((new Kontakte(db(), $orgId))->nachId((int)$rKontakt['firma_id'])['land'] ?? ''))) === 'DE';
if ($xmlMoeglich && !$bestaetigenNoetig) {
    $kopfAktionen .= '<a class="btn btn-rand" href="' . e(url('rechnungen/xml.php', ['id' => $id])) . '">XRechnung herunterladen</a>';
}
require __DIR__ . '/../includes/kopf.php';
$ueber = !$gutschrift && $r['status'] === 'offen' && $r['faellig_am'] < date('Y-m-d');
$euerKonten = appAn('fibu') && $ich['org']['fibu_modus'] === 'euer' ? (new Euer(db(), $orgId))->konten(true) : [];
?>
<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_320px]">
  <article class="karte overflow-hidden">
    <div class="h-2 bg-primaer"></div>
    <div class="grid gap-6 p-6 sm:grid-cols-2 sm:p-8">
      <div>
        <p class="text-xs text-leise">Empfänger</p>
        <p class="mt-1 whitespace-pre-line text-sm text-tinte"><?= e($r['empfaenger']) ?></p>
      </div>
      <dl class="grid grid-cols-2 gap-x-4 gap-y-1 self-start text-sm">
        <dt class="text-leise">Nummer</dt><dd class="text-right font-medium text-tinte"><?= e($r['nummer'] ?? '– (Entwurf)') ?></dd>
        <dt class="text-leise">Datum</dt><dd class="text-right"><?= datumDe($r['datum']) ?></dd>
        <dt class="text-leise">Leistung</dt><dd class="text-right"><?= e($r['leistungsdatum'] ?: datumDe($r['datum'])) ?></dd>
        <?php if ($korrektur): ?>
          <dt class="text-leise">Zur Rechnung</dt><dd class="text-right"><?php if ($bezug !== null): ?><a href="<?= e(url('rechnungen/ansehen.php', ['id' => $bezug['id']])) ?>"><?= e($bezug['nummer']) ?></a> vom <?= datumDe($bezug['datum']) ?><?php endif; ?></dd>
        <?php else: ?>
          <dt class="text-leise">Fällig</dt><dd class="text-right <?= $ueber ? 'font-medium text-minus' : '' ?>"><?= datumDe($r['faellig_am']) ?></dd>
        <?php endif; ?>
      </dl>
    </div>
    <div class="px-6 sm:px-8">
      <h2 class="text-xl font-semibold"><?= e($r['betreff']) ?></h2>
      <?php if ($r['einleitung']): ?><p class="mt-2 whitespace-pre-line text-sm"><?= e($r['einleitung']) ?></p><?php endif; ?>
    </div>
    <div class="mt-4 overflow-x-auto"><table class="tabelle">
      <thead><tr><th class="pl-6 sm:pl-8">Pos.</th><th>Bezeichnung</th><th class="zahl">Menge</th><th class="zahl">Einzelpreis</th><th class="zahl">USt</th><th class="zahl pr-6 sm:pr-8">Betrag</th></tr></thead>
      <tbody>
      <?php foreach ($r['positionen'] as $p): ?>
        <tr><td class="pl-6 sm:pl-8"><?= (int)$p['pos'] ?></td><td><?= e($p['text']) ?></td>
          <td class="zahl"><?= e(rtrim(rtrim(number_format((float)$p['menge'], 2, ',', '.'), '0'), ',') . ' ' . $p['einheit']) ?></td>
          <td class="zahl"><?= geld($vz * Geld::ausDb($p['einzelpreis'])) ?></td><td class="zahl text-leise"><?= (int)$p['ust_satz'] ?> %</td>
          <td class="zahl pr-6 sm:pr-8"><?= geld($vz * (int)round((float)$p['menge'] * Geld::ausDb($p['einzelpreis']))) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <dl class="ml-auto max-w-sm space-y-1.5 p-6 text-sm sm:p-8">
      <div class="flex justify-between"><dt>Summe netto</dt><dd class="zahl"><?= geld($summen['netto']) ?></dd></div>
      <?php foreach ($summen['je_satz'] as $satz => $s): if ($satz > 0): ?>
        <div class="flex justify-between text-leise"><dt><?= $satz ?> % USt</dt><dd class="zahl"><?= geld($s['ust']) ?></dd></div>
      <?php endif; endforeach; ?>
      <div class="flex justify-between border-t border-linie pt-2 text-base font-semibold text-tinte"><dt><?= $storno ? 'Stornobetrag' : ($gutschrift ? 'Gutschriftsbetrag' : 'Rechnungsbetrag') ?></dt><dd class="zahl"><?= geld($summen['brutto']) ?></dd></div>
    </dl>
    <?php if ($gutschrift): ?><p class="px-6 pb-6 text-sm sm:px-8 sm:pb-8"><?= e($r['schluss'] ?: $rech->gutschriftSchluss($r)) ?></p><?php endif; ?>
  </article>

  <aside class="space-y-4">
    <section class="karte p-5">
      <p class="text-sm text-leise">Status</p>
      <p class="mt-1"><span class="badge <?= ['bezahlt' => 'badge-plus', 'storniert' => 'badge-minus', 'offen' => $ueber ? 'badge-warn' : 'badge-akzent'][$r['status']] ?? '' ?> text-sm"><?= $ueber ? 'überfällig' : e(Rechnungen::statusText($r)) ?></span><?php if ($gutschrift): ?> <span class="badge text-sm">Gutschrift</span><?php endif; ?></p>
      <?php if ($r['status'] === 'bezahlt'): ?><p class="mt-2 text-sm text-leise"><?= $gutschrift ? Rechnungen::statusText($r) : 'Bezahlt' ?> am <?= datumDe($r['bezahlt_am']) ?></p><?php endif; ?>
      <?php if ($verrechnet !== 0): ?><p class="mt-2 text-sm text-leise">Mit Gutschriften verrechnet: <?= geld(-$verrechnet) ?><?= $r['status'] === 'offen' ? ', noch offen: ' . geld($summen['brutto'] + $verrechnet) : '' ?></p><?php endif; ?>
      <?php if ($r['versendet_am']): ?><p class="mt-2 text-sm text-leise">Per E-Mail versendet am <?= e(date('d.m.Y H:i', strtotime($r['versendet_am']))) ?> an <?= e((string)$r['versendet_an']) ?></p><?php endif; ?>
      <?php if ($r['chance_id'] && appAn('crm')): ?><p class="mt-3 text-sm"><a href="<?= e(url('crm/ansehen.php', ['id' => $r['chance_id']])) ?>">Zur Verkaufschance</a></p><?php endif; ?>
      <?php if ($r['projekt_id'] && appAn('projekte')): ?><p class="mt-1 text-sm"><a href="<?= e(url('projekte/ansehen.php', ['id' => $r['projekt_id']])) ?>">Zum Projekt</a></p><?php endif; ?>
      <?php if ($r['kontakt_id'] && appAn('kontakte')): ?><p class="mt-1 text-sm"><a href="<?= e(url('kontakte/ansehen.php', ['id' => $r['kontakt_id']])) ?>">Zum Kontakt</a></p><?php endif; ?>
    </section>

    <?php if ($r['status'] === 'entwurf'): ?>
      <section class="karte space-y-2 p-5">
        <?php if (!$gutschrift): ?><a class="btn btn-rand w-full" href="<?= e(url('rechnungen/bearbeiten.php', ['id' => $id])) ?>">Bearbeiten</a><?php endif; ?>
        <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="stellen"><button class="btn btn-primaer w-full" data-bestaetigen="<?= $wort ?> jetzt stellen? Danach ist sie unveränderlich."><?= $wort ?> stellen</button></form>
        <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="loeschen"><button class="btn btn-gefahr w-full" data-bestaetigen="Entwurf löschen?">Entwurf löschen</button></form>
      </section>
    <?php elseif ($r['status'] === 'offen'): ?>
      <section class="karte p-5">
        <form method="post" class="space-y-3"><?= csrfFeld() ?><input type="hidden" name="aktion" value="bezahlt">
          <h2 class="font-text text-sm font-semibold text-tinte"><?= $gutschrift ? 'Auszahlung' : 'Zahlungseingang' ?></h2>
          <div><label class="label" for="zdatum"><?= $gutschrift ? 'Ausgezahlt am' : 'Bezahlt am' ?></label><input class="input" type="date" id="zdatum" name="datum" value="<?= date('Y-m-d') ?>" required></div>
          <?php if ($euerKonten !== []): ?>
            <div><label class="label" for="zkonto"><?= $gutschrift ? 'Auszahlung von' : 'Eingang auf' ?></label><select class="select" id="zkonto" name="konto_id"><?php foreach ($euerKonten as $k): ?><option value="<?= (int)$k['id'] ?>" <?= $k['art'] === 'bank' ? 'selected' : '' ?>><?= e($k['name']) ?></option><?php endforeach; ?></select></div>
          <?php elseif (appAn('fibu') && $ich['org']['fibu_modus'] === 'doppik'): ?>
            <?php $rahmen = Kontenrahmen::vonOrg($ich['org']); ?><?php if ($gutschrift): ?><p class="text-xs text-leise">Gebucht wird Forderungen (<?= e(Kontenrahmen::konto($rahmen, 'forderungen')) ?>) an Bank (<?= e(Kontenrahmen::konto($rahmen, 'bank')) ?>) – die Erlösminderung wurde schon beim Stellen gebucht (<?= e(Kontenrahmen::name($rahmen)) ?>).</p><?php else: ?><p class="text-xs text-leise">Gebucht wird Bank (<?= e(Kontenrahmen::konto($rahmen, 'bank')) ?>) an <?= $r['forderung_buchung_id'] !== null ? 'Forderungen (' . e(Kontenrahmen::konto($rahmen, 'forderungen')) . ') – die Erlöse wurden schon beim Stellen gebucht' : 'Erlöse mit Umsatzsteuer' ?> (<?= e(Kontenrahmen::name($rahmen)) ?>).</p><?php endif; ?>
          <?php endif; ?>
          <button class="btn btn-primaer w-full"><?= $gutschrift ? 'Als ausgezahlt markieren' : 'Als bezahlt markieren' ?></button>
        </form>
        <?php if ($verrechnet === 0): ?><form method="post" class="mt-3"><?= csrfFeld() ?><input type="hidden" name="aktion" value="stornieren"><button class="btn btn-geist w-full text-minus" data-bestaetigen="<?= $wort ?> stornieren? Die Nummer bleibt vergeben.">Stornieren</button></form><?php endif; ?>
      </section>
    <?php endif; ?>

    <section class="karte p-5">
      <?php
      $anhangRechnung = $id;
      $anhangFormular = '';
      $anhangEntfernbar = $r['status'] === 'entwurf';
      $anhangNeuLaden = true; // die Häkchen der Mail darunter sollen zur Liste passen
      require __DIR__ . '/_anhaenge.php';
      ?>
    </section>

    <?php if ($bestaetigenNoetig): ?>
      <section class="karte p-5">
        <form method="post" class="space-y-3"><?= csrfFeld() ?><input type="hidden" name="aktion" value="bestaetigen">
          <h2 class="font-text text-sm font-semibold text-tinte">Daten für die E-Rechnung bestätigen</h2>
          <?php if ($vorschau !== null): $vk = $vorschau['stand']['verkaeufer']; $kk = $vorschau['stand']['kaeufer']; ?>
            <p class="text-sm text-leise">Diese Rechnung wurde ohne E-Rechnung gestellt. Übernommen werden die heutigen Daten:</p>
            <dl class="space-y-2 text-sm">
              <dt class="text-leise">Absender</dt><dd><?= e(implode(', ', array_filter([$vk['name'], $vk['strasse'], trim($vk['plz'] . ' ' . $vk['ort']), $vk['ust_id'] ?: $vk['steuernummer'], $vk['iban'], $vk['telefon'], $vk['email']]))) ?></dd>
              <dt class="text-leise">Empfänger</dt><dd><?= e(implode(', ', array_filter([$kk['name'], $kk['zusatz'], $kk['strasse'], trim($kk['plz'] . ' ' . $kk['ort']), $kk['ust_id'], $kk['email']]))) ?></dd>
            </dl>
          <?php endif; ?>
          <?php if ($offen['brauchtGrund']): ?>
            <div><label class="label" for="b-grund">Grund für 0 % Umsatzsteuer</label><select class="select" id="b-grund" name="ust0_grund" required><?= optionen(Rechnungen::UST0_GRUENDE, (string)$r['ust0_grund']) ?></select></div>
            <div><label class="label" for="b-paragraf">Nummer zu § 4 UStG</label><input class="input" id="b-paragraf" name="ust0_paragraf" value="<?= e((string)$r['ust0_paragraf']) ?>" maxlength="40" placeholder="nur bei § 4"></div>
          <?php endif; ?>
          <?php if ($offen['brauchtZeitraum']): ?>
            <p class="text-sm text-leise">Leistungsangabe der Rechnung: „<?= e($r['leistungsdatum']) ?>“</p>
            <div><label class="label" for="b-von">Leistung von</label><input class="input" type="date" id="b-von" name="leistung_von" required></div>
            <div><label class="label" for="b-bis">bis (bei Zeitraum)</label><input class="input" type="date" id="b-bis" name="leistung_bis"></div>
          <?php endif; ?>
          <button class="btn btn-primaer w-full">Bestätigen und XRechnung erzeugen</button>
        </form>
      </section>
    <?php endif; ?>

    <?php if ($sendbar): $mv = $rech->mailVorgabe($r); ?>
      <details class="karte p-5" data-bleibt <?= $r['versendet_am'] ? '' : 'open' ?>>
        <summary class="cursor-pointer font-text text-sm font-semibold text-tinte"><?= $r['versendet_am'] ? 'Erneut per E-Mail senden' : 'Per E-Mail senden' ?></summary>
        <form method="post" class="mt-3 space-y-3"><?= csrfFeld() ?><input type="hidden" name="aktion" value="mail">
          <?php if (($von = MarketingMail::absenderFuer($ich['org'], $ich['benutzer_id'])) !== null): ?><p class="text-sm text-leise">Absender: <?= e($von['adresse']) ?></p><?php endif; ?>
          <div><label class="label" for="m-an">An</label><input class="input" type="email" id="m-an" name="an" value="<?= e($r['versendet_an'] ?: $mv['an']) ?>" required maxlength="190"></div>
          <div><label class="label" for="m-betreff">Betreff</label><input class="input" id="m-betreff" name="betreff" value="<?= e($mv['betreff']) ?>" required maxlength="190"></div>
          <div><label class="label" for="m-text">Text</label><textarea class="textarea min-h-40" id="m-text" name="text" required maxlength="10000"><?= e($mv['text']) ?></textarea></div>
          <?php if ($anhangListe !== []): ?>
            <fieldset>
              <legend class="label">Anhänge mitsenden</legend>
              <?php foreach ($anhangListe as $a): ?>
                <label class="flex items-center gap-2 py-0.5 text-sm"><input type="checkbox" name="anhang[]" value="<?= $a['id'] ?>" checked>
                  <span class="min-w-0 flex-1 truncate" title="<?= e($a['name']) ?>"><?= e($a['name']) ?></span><span class="shrink-0 text-xs text-leise"><?= e(Archiv::groesseText($a['groesse'])) ?></span></label>
              <?php endforeach; ?>
              <p class="hilfe">Zusammen mit dem PDF höchstens <?= RechnungAnhaenge::MAX_MAIL_BYTES / 1048576 ?> MB.</p>
            </fieldset>
          <?php endif; ?>
          <?php if ($xmlMoeglich): ?>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="erechnung" value="1" class="size-4" <?= $erhaelt || $storno ? 'checked' : '' ?>> XRechnung mitsenden</label>
          <?php endif; ?>
          <?php if ($pflichtHinweis): ?><p class="hilfe">Ab 2027 ist für inländische Unternehmen häufig eine E-Rechnung vorgeschrieben.</p><?php endif; ?>
          <p class="hilfe">Mit <?= e($r['nummer']) ?>.pdf im Anhang.</p>
          <button class="btn btn-primaer w-full" data-bestaetigen="<?= $wort ?> jetzt an den Kunden senden?">Senden</button>
        </form>
      </details>
    <?php endif; ?>
  </aside>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
