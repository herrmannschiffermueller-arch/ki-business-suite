<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = adminPflicht();
$orgId = $ich['org_id'];
$ueb = new Ueberweisungen(db(), $orgId);
$er = new Eingangsrechnungen(db(), $orgId);
$pfad = 'eingangsrechnungen/ueberweisungen.php';

if (istPost()) {
    csrfPruefen();
    try {
        $id = (int)($_POST['id'] ?? 0);
        $konten = is_array($_POST['konten'] ?? null) ? array_filter($_POST['konten'], 'is_string') : null;
        switch ((string)($_POST['aktion'] ?? '')) {
            case 'vorbereiten':
                $ueb->vorbereiten($id, $ich['benutzer']);
                flash('Überweisung vorbereitet. Bezahlt wird erst, wenn du sie bei deiner Bank freigibst.');
                break;
            case 'verwerfen':
                $ueb->verwerfen($id, $ich['benutzer']);
                flash('Überweisung verworfen. Die Rechnung ist wieder frei.');
                break;
            case 'bestaetigen':
                $ueb->bestaetigen($id, (string)($_POST['datum'] ?? ''), $ich['benutzer'], $konten);
                flash('Überweisung als ausgeführt vermerkt.');
                break;
            case 'qr':
                $ueb->qr($id, $ich['benutzer']);
                umleiten($pfad, ['qr' => $id], 'u' . $id);
            case 'datei':
                $ueb->dateiAnlegen(array_filter(is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [], 'is_string'), $ich['benutzer']);
                flash('SEPA-Datei erstellt. Lade sie herunter, reiche sie bei deiner Bank ein und bestätige danach jede Überweisung.');
                break;
            case 'buchen':
                flash($ueb->buchen($id, $konten ?? [], $ich['benutzer']) ? 'Als bezahlt übernommen.' : 'Diese Rechnung war schon erledigt.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten($pfad);
}

// Download ändert nichts und darf deshalb ein Link sein
if (isset($_GET['laden'])) {
    try {
        $datei = $ueb->dateiInhalt((int)$_GET['laden'], $ich['benutzer']);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        umleiten($pfad);
    }
    header('Content-Type: application/xml; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9.-]/', '-', $datei['name']) . '"');
    header('Cache-Control: no-store');
    echo $datei['xml'];
    exit;
}

$vorbereitbar = $ueb->vorbereitbar();
$offene = $ueb->offene();
// Je Datei: lässt sie sich noch laden? Nach einer Bestätigung gilt sie als eingereicht
$ladbar = [];
foreach (array_unique(array_filter(array_map(fn($z) => (int)($z['datei_id'] ?? 0), $offene))) as $dateiId) {
    try {
        $ueb->dateiInhalt($dateiId, $ich['benutzer']);
        $ladbar[$dateiId] = true;
    } catch (EingabeFehler) {
        $ladbar[$dateiId] = false;
    }
}
$waehlbar = array_filter($offene, fn($z) => $z['weg'] === null && !$z['verwaist']);
$ungebuchte = $ueb->ungebuchte();
$ohneRechnung = $ueb->verwaisteBezahlte();
$fibu = $ueb->fibu();
$euer = $fibu === 'euer' ? new Euer(db(), $orgId) : null;
$zk = $fibu === 'doppik' ? $er->zahlungsKonten() : null;
$bankNr = $fibu === 'doppik' ? Kontenrahmen::konto(Kontenrahmen::vonOrg($ich['org']), 'bank') : '';

/** Kontenwahl für die Buchung, vorbelegt mit den zuletzt beim Lieferanten benutzten Konten. */
$kontenFelder = function (string $anhang, int $rechnungId) use ($fibu, $euer, $zk, $bankNr, $er, $ueb): string {
    $vorschlag = $ueb->kontenVorschlag((int)($er->nachId($rechnungId)['kontakt_id'] ?? 0));
    if ($fibu === 'euer') {
        $felder = [
            'konto' => ['Bank- oder Kassenkonto', array_column($euer->konten(true), 'name', 'id'), ''],
            'kategorie' => ['Kategorie der Ausgabe', array_column(array_filter($euer->kategorien('ausgabe', true), fn($k) => !Euer::istUstKategorie('ausgabe', $k['name'])), 'name', 'id'), '– wählen –'],
        ];
    } else {
        $liste = fn(array $k): array => array_combine(array_column($k, 'nummer'), array_map(fn($z) => $z['nummer'] . ' ' . $z['bezeichnung'], $k));
        $felder = ['aufwand' => ['Aufwandskonto', $liste($zk['aufwand']), '– wählen –'], 'geld' => ['Bank- oder Kassenkonto', $liste($zk['geld']), '']];
        $vorschlag += ['geld' => $bankNr];
    }
    $html = '';
    foreach ($felder as $name => [$titel, $werte, $leer]) {
        $html .= '<div class="min-w-0"><label class="label" for="k-' . e($name . $anhang) . '">' . e($titel) . '</label><select class="select" id="k-' . e($name . $anhang) . '" name="konten[' . e($name) . ']" required>'
            . optionen(($leer !== '' ? ['' => $leer] : []) + $werte, (string)($vorschlag[$name] ?? '')) . '</select></div>';
    }
    return $html;
};
$iban = fn(string $i): string => '<span class="select-all tabular-nums">' . e(trim(chunk_split($i, 4, ' '))) . '</span>';
$rechnungLink = fn(int $id, string $nr): string => '<a href="' . e(url('eingangsrechnungen/ansehen.php', ['id' => $id])) . '">' . e($nr) . '</a>';
$knopf = fn(string $aktion, int $id): string => csrfFeld() . '<input type="hidden" name="aktion" value="' . e($aktion) . '"><input type="hidden" name="id" value="' . $id . '">';

$titel = 'Überweisungen';
$app = 'eingangsrechnungen';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('eingangsrechnungen/index.php')) . '">Eingangsrechnungen</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<p class="mb-6 max-w-[62ch] text-pretty text-sm text-leise">Die Suite bewegt kein Geld. Du bereitest eine Überweisung vor, gibst sie selbst bei deiner Bank frei und bestätigst danach hier, dass sie ausgeführt wurde.</p>

<?php if ($offene !== []): ?><?php /* Was bei der Bank zu tun ist, steht zuoberst */ ?>
<section class="karte mb-6">
  <div class="karte-kopf"><h2 class="karte-titel">Offene Überweisungen</h2><span class="badge badge-akzent"><?= count($offene) ?></span></div>
  <ul class="divide-y divide-linie">
  <?php foreach ($offene as $z): $uid = (int)$z['id']; $rid = (int)$z['rechnung_id']; ?>
    <li class="p-5" id="u<?= $uid ?>">
      <?php if ($z['verwaist']): ?><p class="hinweis hinweis-warn mb-3">Die Rechnung dazu gibt es nicht mehr. Bitte beim Konto prüfen, ob schon gezahlt wurde.</p><?php endif; ?>
      <dl class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[10rem_1fr]">
        <dt class="text-leise">Empfänger</dt><dd class="mb-2 min-w-0 break-words font-medium text-tinte sm:mb-0"><?= e($z['empfaenger']) ?></dd>
        <dt class="text-leise">IBAN</dt><dd class="mb-2 text-base text-tinte sm:mb-0"><?= $iban((string)$z['iban']) ?></dd>
        <dt class="text-leise">Betrag</dt><dd class="mb-2 text-base font-semibold text-tinte sm:mb-0"><span class="select-all tabular-nums"><?= e(Geld::format((int)$z['betrag_cent'])) ?></span> €</dd>
        <dt class="text-leise">Verwendungszweck</dt><dd class="mb-2 min-w-0 break-words text-tinte sm:mb-0"><span class="select-all"><?= e($z['zweck']) ?></span></dd>
        <?php if (!$z['verwaist']): ?><dt class="text-leise">Rechnung</dt><dd><?= $rechnungLink($rid, (string)$z['er_nummer']) ?></dd><?php endif; ?>
      </dl>
      <?php foreach ($ueb->hinweise($z) as $hinweis): ?><p class="hinweis hinweis-warn mt-3 max-w-[62ch]"><?= e($hinweis) ?></p><?php endforeach; ?>
      <?php $weg = (string)$z['weg']; $dateiId = (int)($z['datei_id'] ?? 0); $inDatei = $weg === 'datei'; ?>
      <?php if ($weg === 'qr' && (int)($_GET['qr'] ?? 0) === $uid): ?>
        <figure class="mt-4">
          <div class="max-w-[32rem] overflow-hidden rounded-md border border-linie [&>svg]:block [&>svg]:h-auto [&>svg]:w-full"><?= $ueb->qr($uid, $ich['benutzer']) ?></div>
          <figcaption class="mt-2 max-w-[62ch] text-pretty text-sm text-leise">GiroCode: In der Banking-App scannen, die Angaben prüfen und dort freigeben. Nur einmal bezahlen.</figcaption>
        </figure>
      <?php endif; ?>
      <?php if ($inDatei): ?>
        <p class="mt-3 max-w-[62ch] text-pretty text-sm text-leise"><?= ($ladbar[$dateiId] ?? false) ? 'Steht in einer SEPA-Datei.' : 'Die SEPA-Datei dazu gilt als eingereicht. Hat die Bank diese Zahlung abgelehnt, verwirf sie und bereite sie neu vor.' ?></p>
      <?php elseif ($weg === '' && !$z['verwaist']): ?>
        <label class="mt-3 flex min-h-11 items-center gap-2 text-sm text-tinte"><input type="checkbox" class="size-4" name="ids[]" value="<?= $uid ?>" form="dateiform">In die SEPA-Datei aufnehmen</label>
      <?php endif; ?>
      <div class="mt-4 flex flex-wrap items-start gap-2">
        <?php if (!$z['verwaist'] && !$inDatei && !($weg === 'qr' && (int)($_GET['qr'] ?? 0) === $uid)): ?><form method="post"><?= $knopf('qr', $uid) ?><button class="btn btn-rand">QR-Code anzeigen</button></form><?php endif; ?>
        <?php if ($inDatei && ($ladbar[$dateiId] ?? false)): ?><a class="btn btn-rand" href="<?= e(url($pfad, ['laden' => $dateiId])) ?>">SEPA-Datei laden</a><?php endif; ?>
        <details data-bleibt class="min-w-0 open:w-full">
          <summary class="btn btn-primaer cursor-pointer list-none">Bei der Bank ausgeführt</summary>
          <form method="post" class="mt-4 grid max-w-3xl gap-4 sm:grid-cols-3"><?= $knopf('bestaetigen', $uid) ?>
            <div><label class="label" for="d-<?= $uid ?>">Ausführungsdatum</label><input class="input" id="d-<?= $uid ?>" type="date" name="datum" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required></div>
            <?= !$z['verwaist'] && $ueb->brauchtKonten() ? $kontenFelder((string)$uid, $rid) : '' ?>
            <div class="sm:col-span-3"><button class="btn btn-primaer">Ausführung bestätigen</button></div>
          </form>
        </details>
        <form method="post"><?= $knopf('verwerfen', $uid) ?><button class="btn btn-rand" data-bestaetigen="<?= $inDatei && ($ladbar[$dateiId] ?? false) ? 'Die ganze SEPA-Datei wird verworfen, mit allen Überweisungen darin. Hast du sie schon bei der Bank hochgeladen, lösche sie auch dort.' : 'Überweisung verwerfen? Hast du sie schon bei der Bank eingegeben, lösche sie auch dort.' ?>">Verwerfen</button></form>
      </div>
    </li>
  <?php endforeach; ?>
  </ul>
  <?php if ($waehlbar !== []): ?>
  <form method="post" id="dateiform" class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-linie p-5"><?= csrfFeld() ?><input type="hidden" name="aktion" value="datei">
    <button class="btn btn-rand">SEPA-Datei erstellen</button>
    <p class="text-sm text-leise">Für mehrere Überweisungen auf einmal: oben ankreuzen.</p>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="karte mb-6">
  <div class="karte-kopf"><h2 class="karte-titel">Freigegebene Rechnungen</h2><span class="badge"><?= count($vorbereitbar) ?></span></div>
  <?php if ($vorbereitbar === []): ?>
    <p class="p-5 text-sm text-leise">Keine freigegebene Rechnung ohne Überweisung. Rechnungen gibst du unter „Eingangsrechnungen“ zur Zahlung frei.</p>
  <?php else: ?>
  <ul class="divide-y divide-linie">
  <?php foreach ($vorbereitbar as $r): $rid = (int)$r['id']; $v = null; $hindernis = ''; try { $v = $ueb->vorschau($rid); } catch (EingabeFehler $ex) { $hindernis = $ex->getMessage(); } ?>
    <li class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 p-5">
      <div class="min-w-0 max-w-[62ch] text-sm">
        <p class="break-words font-medium text-tinte"><?= e($r['firmenname']) ?></p>
        <p class="text-leise"><?= $rechnungLink($rid, (string)$r['er_nummer']) ?><?= $r['faellig'] ? ', fällig am ' . e(datumDe($r['faellig'])) : '' ?></p>
        <?php if ($v !== null): ?>
          <p class="mt-1 text-tinte"><?= $iban($v['iban']) ?></p>
          <?php if ($v['abweichung']): ?><p class="hinweis hinweis-warn mt-2">Die IBAN der Rechnung weicht von der beim Lieferanten ab (dort <?= $iban(strtoupper((string)preg_replace('/\s+/', '', (string)((new Kontakte(db(), $orgId))->nachId((int)$r['kontakt_id'])['iban'] ?? '')))) ?>). Bitte vor dem Zahlen nachprüfen.</p><?php endif; ?>
          <?php if ($v['iban_quelle'] === 'lieferant'): ?><p class="mt-1 text-leise">IBAN vom Lieferanten, auf der Rechnung steht keine.</p><?php endif; ?>
          <?php if ($v['schon_bezahlt'] !== null): ?><p class="hinweis hinweis-warn mt-2">Am <?= e(datumDe($v['schon_bezahlt'])) ?> wurde derselbe Betrag an diese IBAN überwiesen, die Rechnung dazu fehlt. Bitte beim Konto prüfen, ob es diese hier war.</p><?php endif; ?>
          <?php if ($v['lastschrift']): ?><p class="hinweis hinweis-warn mt-2">Laut Rechnung wird per Lastschrift eingezogen. Dann nicht überweisen.</p><?php endif; ?>
          <?php if ($v['skonto_abgelaufen']): ?><p class="mt-2 text-leise">Die Skontofrist ist abgelaufen, es gilt der volle Betrag.</p><?php endif; ?>
        <?php else: ?><p class="hinweis hinweis-warn mt-2"><?= e($hindernis) ?></p><?php endif; ?>
      </div>
      <div class="flex flex-wrap items-center gap-4">
        <p class="text-base font-semibold tabular-nums text-tinte"><?= e(Geld::format($v['betrag_cent'] ?? (int)$r['brutto_cent'])) ?> €</p>
        <?php if ($v !== null): ?><form method="post"><?= $knopf('vorbereiten', $rid) ?><button class="btn btn-primaer">Überweisung vorbereiten</button></form><?php endif; ?>
      </div>
    </li>
  <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<?php if ($offene === []): ?>
<section class="karte mb-6">
  <div class="karte-kopf"><h2 class="karte-titel">Offene Überweisungen</h2><span class="badge">0</span></div>
  <p class="p-5 text-sm text-leise">Nichts wartet auf die Freigabe bei deiner Bank.</p>
</section>
<?php endif; ?>

<section class="karte">
  <div class="karte-kopf"><h2 class="karte-titel">Bezahlt, noch nicht gebucht</h2><span class="badge"><?= count($ungebuchte) ?></span></div>
  <?php if ($ohneRechnung !== []): ?>
    <ul class="divide-y divide-linie border-b border-linie">
    <?php foreach ($ohneRechnung as $z): ?>
      <li class="p-5 text-sm text-tinte"><span class="break-words font-medium"><?= e($z['empfaenger']) ?></span>, <?= e(Geld::format((int)$z['betrag_cent'])) ?> €, bezahlt am <?= e(datumDe($z['ausgefuehrt_am'])) ?>, „<span class="break-words"><?= e($z['zweck']) ?></span>“. Die Rechnung dazu fehlt: Erfasse sie neu und wähle „Rechnung bezahlt“, nicht noch einmal überweisen.</li>
    <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if ($ungebuchte === []): ?>
    <p class="p-5 text-sm text-leise">Alle ausgeführten Überweisungen sind erledigt.</p>
  <?php else: ?>
  <ul class="divide-y divide-linie">
  <?php foreach ($ungebuchte as $z): $rid = (int)$z['rechnung_id']; ?>
    <li class="p-5">
      <p class="text-sm text-tinte"><span class="break-words font-medium"><?= e($z['empfaenger']) ?></span>, <?= e(Geld::format((int)$z['betrag_cent'])) ?> €, ausgeführt am <?= e(datumDe($z['ausgefuehrt_am'])) ?> (<?= $rechnungLink($rid, (string)$z['er_nummer']) ?>)</p>
      <form method="post" class="mt-3 grid max-w-3xl items-end gap-4 sm:grid-cols-3"><?= $knopf('buchen', $rid) ?>
        <?= $fibu !== '' ? $kontenFelder('u' . (int)$z['id'], $rid) : '' ?>
        <div><button class="btn btn-primaer"><?= $fibu !== '' ? 'Jetzt buchen' : 'Als bezahlt übernehmen' ?></button></div>
      </form>
    </li>
  <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
