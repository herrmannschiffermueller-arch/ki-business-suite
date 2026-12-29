<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$er = new Eingangsrechnungen(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$r = $er->nachId($id);
if ($r === null) {
    http_response_code(404);
    exit('Rechnung nicht gefunden.');
}
$modus = (string)($ich['org']['fibu_modus'] ?? '');
$euerMoeglich = $modus === 'euer' && appAn('fibu');
$euer = $euerMoeglich ? new Euer(db(), $orgId) : null;
$doppikMoeglich = $modus === 'doppik' && appAn('fibu');

if (istPost()) {
    csrfPruefen();
    try {
        $aktion = (string)($_POST['aktion'] ?? '');
        if ($aktion === 'loeschen') {
            $er->loeschen($id);
            flash('Rechnung gelöscht.');
            umleiten('eingangsrechnungen/index.php');
        } elseif ($aktion === 'bezahlt') {
            // Mit FIBU wird immer gebucht: Ohne Konto und Kategorie bleibt die Rechnung offen
            if ($euerMoeglich && (empty($_POST['konto']) || empty($_POST['kategorie']))) {
                throw new EingabeFehler('Bitte Konto und Kategorie für die Buchung wählen.');
            }
            $betrag = $er->bezahlen($id, (string)($_POST['datum'] ?? ''), (int)($_POST['konto'] ?? 0) ?: null, (int)($_POST['kategorie'] ?? 0) ?: null, $euerMoeglich, true,
                $doppikMoeglich ? ['aufwand' => (string)($_POST['aufwandskonto'] ?? ''), 'geld' => (string)($_POST['geldkonto'] ?? '')] : null);
            flash('Bezahlung erfasst: ' . Geld::format($betrag) . ' €' . ($euerMoeglich || $doppikMoeglich ? ' und in die FIBU gebucht.' : '.'));
        } else {
            $er->statusSetzen($id, $aktion);
            flash('Status gespeichert.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('eingangsrechnungen/ansehen.php', ['id' => $id]);
}

$dateien = (new EingangsrechnungDateien(db(), $orgId))->liste($id);
$befunde = $er->pruefung($id);
$kannFreigeben = !array_filter($befunde, fn($b) => $b['stufe'] === 'fehler');
$skonto = Eingangsrechnungen::skonto($r, date('Y-m-d'));
// Solange eine Überweisung besteht, ist die Rechnung gesperrt: die Knöpfe zum Ändern fehlen dann
$ueberweisung = (new Ueberweisungen(db(), $orgId))->fuerRechnung($id);
$fest = $r['status'] === 'bezahlt' || $ueberweisung !== null;
$titel = 'Eingangsrechnung ' . $r['er_nummer'];
$app = 'eingangsrechnungen';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('eingangsrechnungen/index.php')) . '">Zur Liste</a>'
    . (!$fest ? '<a class="btn btn-primaer" href="' . e(url('eingangsrechnungen/bearbeiten.php', ['id' => $id])) . '">Bearbeiten</a>' : '');
require __DIR__ . '/../includes/kopf.php';
$zeile = fn(string $label, string $wert) => '<div class="grid grid-cols-[9rem_1fr] gap-3 py-2"><dt class="text-leise">' . e($label) . '</dt><dd class="min-w-0 break-words text-tinte">' . $wert . '</dd></div>';
$stufen = ['fehler' => 'hinweis hinweis-fehler', 'warnung' => 'hinweis hinweis-fehler', 'info' => 'hinweis'];
?>
<?php if ($ueberweisung !== null && $r['status'] !== 'bezahlt'): ?>
  <p class="hinweis hinweis-info mb-5">In Überweisung: <?= $ueberweisung['status'] === 'offen' ? 'vorbereitet, noch nicht bezahlt' : 'bei der Bank ausgeführt, noch nicht verbucht' ?>. Solange lässt sich die Rechnung nicht ändern.
    <?php if ($ich['benutzer']['rolle'] === 'admin'): ?><a href="<?= e(url('eingangsrechnungen/ueberweisungen.php')) ?>">Zu den Überweisungen</a><?php endif; ?></p>
<?php endif; ?>
<div class="grid gap-5 lg:grid-cols-3">
  <section class="karte">
    <div class="karte-inhalt">
      <div class="mb-2 flex items-center justify-between"><h2 class="text-base font-semibold text-tinte">Rechnung</h2><span class="badge<?= $r['status'] === 'freigegeben' ? ' badge-akzent' : '' ?>"><?= e(Eingangsrechnungen::STATUS[$r['status']]) ?></span></div>
      <dl class="divide-y divide-linie text-sm">
        <?= $zeile('Lieferant', '<a href="' . e(url('lieferanten/ansehen.php', ['id' => $r['kontakt_id']])) . '">' . e($r['firmenname']) . '</a>') ?>
        <?= $zeile('Nr. des Lieferanten', $r['rechnungsnummer'] !== '' ? e($r['rechnungsnummer']) : '–') ?>
        <?= $zeile('Rechnungsdatum', e(date('d.m.Y', strtotime($r['datum'])))) ?>
        <?= $zeile('Fällig am', $r['faellig'] ? e(date('d.m.Y', strtotime($r['faellig']))) : '–') ?>
        <?= $zeile('Netto', e(Geld::format((int)$r['netto_cent'])) . ' €') ?>
        <?= $zeile('Umsatzsteuer', $r['steuer'] === null ? (int)$r['ust_satz'] . ' %' : implode('', array_map(fn($z) => '<span class="block">' . (int)$z[0] . ' %: ' . e(Geld::format($z[2])) . ' € <span class="block text-xs text-leise">auf ' . e(Geld::format($z[1])) . ' € netto</span></span>', Eingangsrechnungen::steuerzeilen($r)))) ?>
        <?= $zeile('Brutto', '<strong>' . e(Geld::format((int)$r['brutto_cent'])) . ' €</strong>') ?>
        <?= $zeile('IBAN laut Rechnung', (string)$r['iban'] !== '' ? '<span class="break-all">' . e(trim(chunk_split((string)$r['iban'], 4, ' '))) . '</span>' : '–') ?>
        <?php if ($dateien !== []): ?><?= $zeile('Datei', implode('<br>', array_map(fn($d) => '<a href="' . e(url('eingangsrechnungen/datei.php', ['id' => $d['id']])) . '">' . e($d['name']) . '</a> <span class="text-xs text-leise">' . e(Archiv::groesseText($d['groesse'])) . '</span>', $dateien))) ?><?php endif; ?>
        <?= $zeile('Skonto', (float)$r['skonto_prozent'] > 0 ? e(number_format((float)$r['skonto_prozent'], 1, ',', '')) . ' % bis ' . e(date('d.m.Y', strtotime((string)Eingangsrechnungen::skontoBis($r)))) : '–') ?>
        <?php if ($r['status'] === 'bezahlt'): ?><?= $zeile('Bezahlt', e(date('d.m.Y', strtotime($r['bezahlt_am']))) . ' · ' . e(Geld::format((int)$r['bezahlt_cent'])) . ' €' . ($r['euer_buchung_id'] || $r['dp_buchung_id'] ? ' · in der FIBU gebucht' : '')) ?><?php endif; ?>
      </dl>
    </div>
  </section>
  <section class="karte lg:col-span-2">
    <div class="karte-inhalt">
      <h2 class="mb-3 text-base font-semibold text-tinte">Prüfung</h2>
      <?php foreach ($befunde as $b): ?><p class="<?= $stufen[$b['stufe']] ?> mb-2" role="<?= $b['stufe'] === 'fehler' ? 'alert' : 'note' ?>"><?= e($b['text']) ?></p><?php endforeach; ?>
      <?php if ($befunde === []): ?><p class="text-sm text-leise">Keine Auffälligkeiten.</p><?php endif; ?>
      <?php if (!$fest): ?>
        <form method="post" class="mt-4 flex flex-wrap gap-2"><?= csrfFeld() ?>
          <?php if ($r['status'] === 'erfasst'): ?><button class="btn btn-primaer" name="aktion" value="geprueft"<?= $kannFreigeben ? '' : ' disabled' ?>>Als geprüft markieren</button><?php endif; ?>
          <?php if ($r['status'] === 'geprueft'): ?><button class="btn btn-primaer" name="aktion" value="freigegeben"<?= $kannFreigeben ? '' : ' disabled' ?>>Zur Zahlung freigeben</button><?php endif; ?>
          <?php if ($r['status'] !== 'erfasst'): ?><button class="btn btn-rand" name="aktion" value="erfasst">Zurück auf „Erfasst“</button><?php endif; ?>
        </form>
      <?php endif; ?>
    </div>
  </section>
</div>

<?php if (trim((string)$r['notiz']) !== ''): ?>
<section class="karte mt-5 max-w-3xl">
  <div class="karte-inhalt">
    <h2 class="mb-2 text-base font-semibold text-tinte">Notiz</h2>
    <?php // E-Rechnungen reihen Hinweise, IBAN, Verwendungszweck und Bedingungen mit „ · “ aneinander: je eine Zeile ?>
    <div class="space-y-1 break-words text-sm text-tinte"><?php foreach (preg_split('/ · |\R/u', trim((string)$r['notiz'])) as $teil): ?><p><?= e($teil) ?></p><?php endforeach; ?></div>
  </div>
</section>
<?php endif; ?>

<?php if (!$fest && ($r['status'] === 'freigegeben' || isset($_GET['zahlen']))): ?>
<section class="karte mt-5 max-w-3xl" id="zahlung">
  <form method="post" class="karte-inhalt grid gap-4 sm:grid-cols-3">
    <?= csrfFeld() ?><input type="hidden" name="aktion" value="bezahlt">
    <h2 class="text-base font-semibold text-tinte sm:col-span-3">Zahlung erfassen</h2>
    <div><label class="label" for="z-datum">Zahlungsdatum</label><input class="input" id="z-datum" type="date" name="datum" value="<?= e(date('Y-m-d')) ?>" required></div>
    <div class="sm:col-span-2 self-end text-sm text-tinte">Zu zahlen: <strong><?= e(Geld::format((int)$r['brutto_cent'] - $skonto)) ?> €</strong><?= $skonto > 0 ? ' (nach Abzug von ' . e(Geld::format($skonto)) . ' € Skonto bei Zahlung heute)' : '' ?></div>
    <?php if ($euerMoeglich): ?>
      <div><label class="label" for="z-konto">Bank-/Kassenkonto (für die EÜR-Buchung)</label><select class="select" id="z-konto" name="konto" required><?php foreach ($euer->konten(true) as $k): ?><option value="<?= (int)$k['id'] ?>"><?= e($k['name']) ?></option><?php endforeach; ?></select></div>
      <div class="sm:col-span-2"><label class="label" for="z-kat">Kategorie der Ausgabe</label><select class="select" id="z-kat" name="kategorie" required><option value="">– wählen –</option><?php foreach ($euer->kategorien('ausgabe', true) as $k): if (Euer::istUstKategorie('ausgabe', $k['name'])) continue; ?><option value="<?= (int)$k['id'] ?>"><?= e($k['name']) ?></option><?php endforeach; ?></select></div>
    <?php elseif ($doppikMoeglich): $zk = $er->zahlungsKonten(); $bankNr = Kontenrahmen::konto(Kontenrahmen::vonOrg($ich['org']), 'bank'); ?>
      <div><label class="label" for="z-geld">Bank-/Kassenkonto</label><select class="select" id="z-geld" name="geldkonto" required><?php foreach ($zk['geld'] as $k): ?><option value="<?= e($k['nummer']) ?>"<?= $k['nummer'] === $bankNr ? ' selected' : '' ?>><?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?></option><?php endforeach; ?></select></div>
      <div class="sm:col-span-2"><label class="label" for="z-aufwand">Aufwandskonto</label><select class="select" id="z-aufwand" name="aufwandskonto" required><option value="">– wählen –</option><?php foreach ($zk['aufwand'] as $k): ?><option value="<?= e($k['nummer']) ?>"><?= e($k['nummer'] . ' ' . $k['bezeichnung']) ?></option><?php endforeach; ?></select></div>
    <?php else: ?>
      <p class="hilfe sm:col-span-3">Die FIBU ist nicht freigeschaltet; die Zahlung wird nur vermerkt.</p>
    <?php endif; ?>
    <div class="sm:col-span-3"><button class="btn btn-primaer"><?= $euerMoeglich || $doppikMoeglich ? 'Bezahlt – in FIBU buchen' : 'Als bezahlt vermerken' ?></button></div>
  </form>
</section>
<?php endif; ?>
<?php if (!$fest): ?>
  <div class="mt-4 flex flex-wrap gap-2">
    <a class="btn btn-primaer" href="<?= e(url('eingangsrechnungen/ansehen.php', ['id' => $id, 'zahlen' => 1])) ?>#zahlung">Rechnung bezahlt</a>
    <form method="post" data-bestaetigen="Rechnung endgültig löschen?"><?= csrfFeld() ?><input type="hidden" name="aktion" value="loeschen"><button class="btn btn-rand">Rechnung löschen</button></form>
  </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
