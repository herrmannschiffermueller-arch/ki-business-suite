<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$kontakte = new Kontakte(db(), $orgId);
$crm = new Crm(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$k = $kontakte->nachId($id);
if ($k === null) {
    http_response_code(404);
    exit('Kontakt nicht gefunden.');
}

require_once __DIR__ . '/../includes/bewertung.php';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['bewertung_art'])) {
        bewertungVerarbeiten((string)$_POST['bewertung_art'], $orgId, $id);
        umleiten('kontakte/ansehen.php', ['id' => $id]);
    }
    try {
        $crm->aktivitaetAnlegen(['kontakt_id' => $id, 'art' => $_POST['art'] ?? 'notiz', 'text' => $_POST['text'] ?? ''], $ich['benutzer_id']);
        flash('Eintrag gespeichert.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('kontakte/ansehen.php', ['id' => $id]);
}

$firma = $k['firma_id'] ? $kontakte->nachId((int)$k['firma_id']) : null;
$personen = $k['typ'] === 'firma' ? $kontakte->personenDerFirma($id) : [];
$chancen = appAn('crm') ? $crm->liste('', '', $id) : [];
$rechnungen = appAn('rechnungen') ? (new Rechnungen(db(), $orgId))->liste('', '', null, $id) : [];
$projekte = appAn('projekte') ? (new Projekte(db(), $orgId))->liste('', '', $id) : [];
$aktivitaeten = $crm->aktivitaeten(null, $id, 30);
$termine = (new Termine(db(), $orgId, (int)$ich['benutzer_id'], $ich['benutzer']['rolle'] === 'admin'))->fuerKontakt($id);

$titel = Kontakte::name($k);
$app = 'kontakte';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('kontakte/bearbeiten.php', ['id' => $id])) . '">Bearbeiten</a>'
    . (appAn('crm') ? '<a class="btn btn-rand" href="' . e(url('crm/bearbeiten.php', ['kontakt' => $id])) . '">Neue Verkaufschance</a>' : '')
    . (appAn('rechnungen') ? '<a class="btn btn-primaer" href="' . e(url('rechnungen/bearbeiten.php', ['kontakt' => $id])) . '">Neue Rechnung</a>' : '');
require __DIR__ . '/../includes/kopf.php';
$zeile = fn(string $label, string $wert) => $wert === '' ? '' : '<div class="grid grid-cols-[7.5rem_1fr] gap-3 py-2"><dt class="text-leise">' . e($label) . '</dt><dd class="min-w-0 break-words text-tinte">' . $wert . '</dd></div>';
?>
<div class="grid gap-6 xl:grid-cols-[360px_minmax(0,1fr)]">
  <div class="space-y-6">
    <section class="karte">
      <div class="karte-inhalt">
        <div class="flex items-center gap-3">
          <?= KontaktFoto::html($k, Kontakte::name($k), 'size-12 bg-akzent-hauch font-kopf text-lg font-semibold text-akzent-lesbar') ?>
          <div class="min-w-0">
            <p class="font-kopf text-lg font-semibold text-tinte"><?= e(Kontakte::name($k)) ?></p>
            <p class="text-sm text-leise"><?= e($k['typ'] === 'firma' ? 'Firma' : trim($k['position'] . ($firma ? ' bei ' . $firma['firmenname'] : ''))) ?></p>
          </div>
        </div>
        <div class="mt-3 flex flex-wrap gap-2"><?= Kontakte::rolleName($k) !== '' ? '<span class="badge badge-akzent">' . e(Kontakte::rolleName($k)) . '</span>' : '' ?><?= Kontakte::schilder($k) ?></div>
        <dl class="mt-4 divide-y divide-linie text-sm">
          <?= $zeile('E-Mail', $k['email'] ? '<a href="mailto:' . e($k['email']) . '">' . e($k['email']) . '</a>' : '') ?>
          <?= $zeile('Rechnungsmail', !empty($k['rechnungsmail']) ? '<a href="mailto:' . e($k['rechnungsmail']) . '">' . e($k['rechnungsmail']) . '</a>' : '') ?>
          <?= $zeile('Telefon', $k['telefon'] ? '<a href="tel:' . e(preg_replace('/[^\d+]/', '', $k['telefon'])) . '">' . e($k['telefon']) . '</a>' : '') ?>
          <?= $zeile('Mobil', $k['mobil'] ? '<a href="tel:' . e(preg_replace('/[^\d+]/', '', $k['mobil'])) . '">' . e($k['mobil']) . '</a>' : '') ?>
          <?= $zeile('Fax', e((string)$k['fax'])) ?>
          <?= $zeile('Kreditoren-Nr.', e((string)$k['lieferantennummer'])) ?>
          <?= $zeile('Anschrift', nl2br(e(implode("\n", array_slice($kontakte->anschrift($k), $k['typ'] === 'person' && $firma ? 2 : 1))))) ?>
          <?= $zeile('Land', in_array($k['land'], ['', 'Deutschland'], true) ? '' : e($k['land'])) ?>
          <?php $website = $k['website'] ?: (string)($firma['website'] ?? ''); ?>
          <?= $zeile('Website', $website ? '<a href="' . e($website) . '" rel="noopener noreferrer" target="_blank">' . e(preg_replace('#^https?://#', '', $website)) . '</a>' : '') ?>
          <?= $zeile('Firma', $firma ? '<a href="' . e(url('kontakte/ansehen.php', ['id' => $firma['id']])) . '">' . e($firma['firmenname']) . '</a>' : '') ?>
          <?= $zeile('USt-IdNr.', e($k['ust_id'])) ?>
          <?= $zeile('Letzter Auftrag', e(datumDe($k['letzter_auftrag_am'] ?? null))) ?>
        </dl>
        <?php if (trim((string)$k['notiz']) !== ''): ?><p class="mt-4 whitespace-pre-line rounded-md bg-papier p-3 text-sm"><?= e($k['notiz']) ?></p><?php endif; ?>
      </div>
    </section>
    <?php if (Bestandskunden::pilot($ich['org'])): $ws = new Werbestatus(db(), $orgId); ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Werbestatus</h2></div>
        <ul class="divide-y divide-linie">
          <?php foreach ([['E-Mail', 'mail', $k['email']], ['Telefon', 'telefon', $k['telefon']], ['Mobil', 'telefon', $k['mobil']]] as [$art, $kanal, $adresse]): if (trim((string)$adresse) === '') { continue; } ?>
            <li class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm"><span class="text-leise"><?= e($art) ?></span><span class="flex items-center gap-2"><?= werbestatusBadge($ws->status($kanal, (string)$adresse)) ?><a class="btn btn-geist btn-klein h-11 sm:h-8" href="<?= e(url('kontakte/werbestatus.php', ['ids' => [$id], 'kanal' => $kanal])) ?>" aria-label="Werbestatus <?= e($art) ?> ändern">Ändern</a></span></li>
          <?php endforeach; ?>
          <?php if (trim($k['email'] . $k['telefon'] . $k['mobil']) === ''): ?><li class="px-5 py-4 text-sm text-leise">Ohne E-Mail-Adresse und Telefonnummer gibt es nichts zu klären.</li><?php endif; ?>
        </ul>
      </section>
    <?php endif; ?>
    <?php if ($k['typ'] === 'firma'): ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Ansprechpartner</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('kontakte/bearbeiten.php', ['firma' => $id])) ?>">Person hinzufügen</a></div>
        <ul class="divide-y divide-linie">
          <?php if ($personen === []): ?><li class="px-5 py-4 text-sm text-leise">Noch keine Personen.</li><?php endif; ?>
          <?php foreach ($personen as $p): ?>
            <li class="px-5 py-3 text-sm"><a class="font-medium" href="<?= e(url('kontakte/ansehen.php', ['id' => $p['id']])) ?>"><?= e(Kontakte::name($p)) ?></a><span class="text-leise"><?= implode('', array_map(fn($t) => ' · ' . e($t), array_filter([Kontakte::rolleName($p), (string)$p['position']]))) ?></span></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
  </div>

  <div class="space-y-6">
    <?= bewertungKarten($k, $firma, $orgId) ?>
    <?php if (appAn('crm') || appAn('rechnungen')): ?>
    <div class="grid gap-6 lg:grid-cols-2">
      <?php if (appAn('crm')): ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Verkaufschancen</h2><span class="text-xs text-leise"><?= count($chancen) ?></span></div>
        <ul class="divide-y divide-linie">
          <?php if ($chancen === []): ?><li class="px-5 py-4 text-sm text-leise">Keine.</li><?php endif; ?>
          <?php foreach ($chancen as $c): ?>
            <li class="flex items-center justify-between gap-3 px-5 py-3 text-sm"><a href="<?= e(url('crm/ansehen.php', ['id' => $c['id']])) ?>" class="min-w-0 font-medium"><span class="block truncate"><?= e($c['titel']) ?></span><span class="block text-xs font-normal text-leise">Start: <?= datumDe($c['projektstart_am']) ?: 'offen' ?></span></a>
              <span class="flex shrink-0 items-center gap-2"><span class="zahl"><?= geldDb($c['wert']) ?></span><span class="badge <?= $c['phase'] === 'gewonnen' ? 'badge-plus' : ($c['phase'] === 'verloren' ? 'badge-minus' : '') ?>"><?= e(Crm::PHASEN[$c['phase']][0]) ?></span></span></li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>
      <?php if (appAn('rechnungen')): ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Rechnungen</h2><span class="text-xs text-leise"><?= count($rechnungen) ?></span></div>
        <ul class="divide-y divide-linie">
          <?php if ($rechnungen === []): ?><li class="px-5 py-4 text-sm text-leise">Keine.</li><?php endif; ?>
          <?php foreach ($rechnungen as $r): ?>
            <li class="flex items-center justify-between gap-3 px-5 py-3 text-sm"><a href="<?= e(url('rechnungen/ansehen.php', ['id' => $r['id']])) ?>" class="font-medium"><?= e($r['nummer'] ?? 'Entwurf') ?></a>
              <span class="flex items-center gap-2"><span class="zahl"><?= geldDb($r['brutto']) ?></span><span class="badge"><?= e(Rechnungen::STATUS[$r['status']]) ?></span></span></li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($projekte !== []): ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Projekte</h2></div>
        <ul class="divide-y divide-linie">
          <?php foreach ($projekte as $p): ?>
            <li class="flex items-center justify-between px-5 py-3 text-sm"><a class="font-medium" href="<?= e(url('projekte/ansehen.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a><span class="badge"><?= e(Projekte::STATUS[$p['status']]) ?></span></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
    <?php if ($termine !== []): ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Termine</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('kalender/termin.php', ['kontakt' => $id])) ?>">Neuer Termin</a></div>
        <ul class="divide-y divide-linie">
          <?php foreach (array_slice($termine, 0, 8) as $t): $vorbei = $t['start'] < new DateTimeImmutable('today'); ?>
            <li class="flex flex-wrap items-baseline justify-between gap-x-3 px-5 py-3 text-sm<?= $vorbei ? ' text-leise' : '' ?>">
              <a class="font-medium" href="<?= e(url('kalender/termin.php', ['id' => $t['id'], 'datum' => $t['start']->format('Y-m-d')])) ?>"><?= e($t['titel']) ?></a>
              <span class="tabular-nums text-leise"><?= e($t['start']->format((int)$t['ganztags'] === 1 ? 'd.m.Y' : 'd.m.Y, H:i')) ?><?= $t['serie'] !== '' ? ' · ' . e(Termine::SERIEN[$t['serie']]) : '' ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Verlauf</h2></div>
      <form method="post" class="flex flex-col gap-3 border-b border-linie p-5 sm:flex-row">
        <?= csrfFeld() ?>
        <select name="art" class="select sm:w-32" aria-label="Art"><?= optionen(Crm::AKTIVITAETEN, 'notiz') ?></select>
        <input name="text" class="input flex-1" required maxlength="5000" placeholder="Notiz, Gesprächsergebnis, Termin …" aria-label="Text">
        <button class="btn btn-primaer">Speichern</button>
      </form>
      <ol class="divide-y divide-linie">
        <?php if ($aktivitaeten === []): ?><li class="px-5 py-4 text-sm text-leise">Noch keine Einträge.</li><?php endif; ?>
        <?php foreach ($aktivitaeten as $a): ?>
          <li class="px-5 py-3 text-sm">
            <p class="text-xs text-leise"><?= e(Crm::AKTIVITAETEN[$a['art']]) ?> · <?= e(date('d.m.Y H:i', strtotime($a['zeitpunkt']))) ?><?= $a['benutzer'] ? ' · ' . e($a['benutzer']) : '' ?><?= $a['chance'] ? ' · ' . e($a['chance']) : '' ?></p>
            <p class="mt-0.5 whitespace-pre-line text-tinte"><?= e($a['text']) ?></p>
          </li>
        <?php endforeach; ?>
      </ol>
    </section>
  </div>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
