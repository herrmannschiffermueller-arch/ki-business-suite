<?php
declare(strict_types=1);
// Sieben Tage nach einer Bestandskunden-Kampagne: abgleichen, wer sich gemeldet hat, dann anrufen, wo es erlaubt ist (nur Pilotbetriebe).
require __DIR__ . '/_marketing.php';
if (!Bestandskunden::pilot($ich['org'])) {
    umleiten('marketing/index.php');
}
$bk = new Bestandskunden(db(), $ich['org_id']);
$heute = date('Y-m-d');
$unter = 'vorschlaege';
$id = (int)($_GET['kampagne'] ?? 0);

if ($id === 0) {
    $faellig = $bk->anruflisteFaellig($heute);
    $titel = 'Anruflisten';
    require __DIR__ . '/../includes/kopf.php';
    ?>
    <section class="karte max-w-3xl">
      <?php if ($faellig === []): ?>
        <div class="p-5"><div class="leer">Im Moment ist keine Anrufliste fällig. Sie erscheint <?= Bestandskunden::ANRUF_NACH_TAGEN ?> Tage nach dem Versand einer Bestandskunden-Kampagne.</div></div>
      <?php else: ?>
        <ul class="divide-y divide-linie">
          <?php foreach ($faellig as $f): ?>
            <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm"><div class="min-w-0"><p class="font-medium text-tinte"><?= e($f['name']) ?></p><p class="text-leise">versendet am <?= e(datumDe(substr((string)$f['gesendet_am'], 0, 10))) ?></p></div>
              <a class="btn btn-rand h-11 sm:h-9" href="<?= e(url('marketing/anrufliste.php', ['kampagne' => $f['id']])) ?>">Öffnen</a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
    <?php
    require __DIR__ . '/../includes/fuss.php';
    exit;
}

$k = $m->kampagne($id);
if ($k === null || $k['anlass'] === '' || $k['status'] !== 'versendet') {
    flash('Zu dieser Kampagne gibt es keine Anrufliste.', 'fehler');
    umleiten('marketing/index.php');
}
$fehler = '';
if (istPost()) {
    csrfPruefen();
    try {
        switch ((string)($_POST['aktion'] ?? '')) {
            case 'abgleich':
                foreach ($bk->abgleich($id, (array)($_POST['gemeldet'] ?? []), (int)$ich['benutzer_id']) as $neu) {
                    workflowNachMarketingAntwort($neu);
                }
                flash('Abgeglichen. Hier sind die Kunden, die ihr anrufen dürft.');
                break;
            case 'anruf':
                $ergebnis = (string)($_POST['ergebnis'] ?? '');
                if ($ergebnis === 'chance' && !appAn('crm')) {
                    throw new EingabeFehler('Die App CRM ist für eure Organisation nicht freigeschaltet.');
                }
                $bk->anrufVermerken((int)($_POST['empfaenger'] ?? 0), $ergebnis, (int)$ich['benutzer_id']);
                flash(match ($ergebnis) {
                    'chance' => 'Verkaufschance angelegt.', 'keine_anrufe' => 'Vermerkt. Dieser Kontakt wird nicht mehr zu Werbezwecken angerufen.', 'nicht_erreicht' => 'Vermerkt. Der Kunde bleibt in der Liste.', default => 'Vermerkt.',
                });
                break;
            default:
                throw new EingabeFehler('Unbekannte Aktion.');
        }
        umleiten('marketing/anrufliste.php', ['kampagne' => $id]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$ab = date('Y-m-d', strtotime((string)$k['gesendet_am'] . ' +' . Bestandskunden::ANRUF_NACH_TAGEN . ' days'));
$offen = array_values(array_filter($m->empfaenger($id, 'gesendet'), fn($e) => $e['geantwortet_am'] === null));
$liste = $bk->anrufliste($id);
$auftraege = $liste === [] ? [] : $bk->letzteAuftraege(array_column($liste, 'kontakt_id'), $heute);
$betreff = array_column($offen, 'betreff', 'id');
// Ohne Antwort, aber ohne geklärte Telefonerlaubnis: zum Klären anbieten
$klaeren = [];
if ($k['abgleich_am'] !== null) {
    $kontakte = new Kontakte(db(), $ich['org_id']);
    $ws = new Werbestatus(db(), $ich['org_id']);
    $gesperrt = $m->gesperrteAus(array_column($offen, 'email'));
    $inListe = array_column($liste, 'id');
    foreach ($offen as $e) {
        $kontakt = $e['kontakt_id'] && $e['anruf'] === null && !in_array((int)$e['id'], $inListe, true) && !in_array($e['email'], $gesperrt, true) ? $kontakte->nachId((int)$e['kontakt_id']) : null;
        $nummern = $kontakt === null ? [] : array_values(array_filter([trim((string)$kontakt['telefon']), trim((string)$kontakt['mobil'])]));
        if ($nummern !== [] && !in_array('widersprochen', $ws->statusListe('telefon', $nummern), true)) {
            $klaeren[] = $kontakt;
        }
    }
}

$titel = 'Anrufliste';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('marketing/kampagne.php', ['id' => $id])) . '">Zur Kampagne</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-4xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<p class="mb-5 max-w-[62ch] text-sm text-leise"><?= e($k['name']) ?>, versendet am <?= e(datumDe(substr((string)$k['gesendet_am'], 0, 10))) ?>.</p>
<?php if ($heute < $ab): ?>
  <div class="leer max-w-4xl">Gebt euren Kunden Zeit zum Antworten. Die Anrufliste steht ab dem <?= e(datumDe($ab)) ?> bereit.</div>
<?php elseif ($k['abgleich_am'] === null): ?>
<form method="post" class="karte max-w-4xl">
  <?= csrfFeld() ?>
  <div class="karte-kopf"><h2 class="karte-titel">Wer hat sich schon gemeldet?</h2></div>
  <p class="max-w-[62ch] px-5 pt-4 text-sm text-leise">Hakt alle ab, die geantwortet oder angerufen haben. Sie kommen nicht auf die Anrufliste.</p>
  <ul class="mt-2 divide-y divide-linie">
    <?php if ($offen === []): ?><li class="px-5 py-4 text-sm text-leise">Alle haben sich schon gemeldet.</li><?php endif; ?>
    <?php foreach ($offen as $e): ?>
      <li><label class="flex min-h-11 cursor-pointer items-center gap-3 px-5 py-2.5 text-sm"><input type="checkbox" class="size-5 shrink-0 accent-akzent" name="gemeldet[]" value="<?= (int)$e['id'] ?>">
        <span class="min-w-0 [overflow-wrap:anywhere]"><span class="font-medium text-tinte"><?= e($e['name']) ?></span> <span class="text-leise"><?= e($e['email']) ?></span></span></label></li>
    <?php endforeach; ?>
  </ul>
  <div class="flex justify-end border-t border-linie px-5 py-4"><button class="btn btn-primaer h-11 sm:h-9" name="aktion" value="abgleich">Weiter zur Anrufliste</button></div>
</form>
<?php else: ?>
<div class="max-w-4xl space-y-6">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Anrufen <span class="font-normal text-leise">(<?= count($liste) ?>)</span></h2></div>
    <?php if ($liste === []): ?>
      <div class="p-5"><div class="leer">Niemand mehr anzurufen. Hier stehen nur Kunden ohne Antwort, die einem Anruf zugestimmt haben.</div></div>
    <?php else: ?>
    <ul class="divide-y divide-linie">
      <?php foreach ($liste as $x): ?>
        <li class="px-5 py-4 text-sm">
          <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2">
            <div class="min-w-0">
              <a class="font-medium text-tinte no-underline hover:underline [overflow-wrap:anywhere]" href="<?= e(url('kontakte/ansehen.php', ['id' => $x['kontakt_id']])) ?>"><?= e($x['name']) ?></a>
              <p class="text-leise">Letzter Auftrag: <?= $auftraege[$x['kontakt_id']] !== null ? e(datumDe($auftraege[$x['kontakt_id']])) : 'unbekannt' ?></p>
              <p class="text-leise [overflow-wrap:anywhere]">Mail: <?= e((string)$betreff[$x['id']]) ?></p>
              <?php if ($x['anruf'] === 'nicht_erreicht'): ?><p class="text-warn">Nicht erreicht am <?= e(date('d.m.Y H:i', strtotime((string)$x['anruf_am']))) ?></p><?php endif; ?>
            </div>
            <a class="btn btn-rand btn-gross" href="tel:<?= e((string)preg_replace('/[^\d+]/', '', $x['nummer'])) ?>"><?= e($x['nummer']) ?></a>
          </div>
          <form method="post" class="mt-3 flex flex-wrap gap-2" aria-label="Ergebnis des Anrufs bei <?= e($x['name']) ?>">
            <?= csrfFeld() ?><input type="hidden" name="aktion" value="anruf"><input type="hidden" name="empfaenger" value="<?= (int)$x['id'] ?>">
            <?php foreach (Bestandskunden::ANRUF as $schluessel => $text): if ($schluessel === 'chance' && !appAn('crm')) { continue; } ?>
              <button class="btn btn-klein h-11 sm:h-8 <?= $schluessel === 'keine_anrufe' ? 'btn-geist' : 'btn-rand' ?>" name="ergebnis" value="<?= $schluessel ?>"><?= e($text) ?></button>
            <?php endforeach; ?>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
  <?php if ($klaeren !== []): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Telefonerlaubnis klären <span class="font-normal text-leise">(<?= count($klaeren) ?>)</span></h2></div>
    <p class="max-w-[62ch] px-5 pt-4 text-sm text-leise">Diese Kunden haben nicht geantwortet. Anrufen dürft ihr erst, wenn eine Erlaubnis dafür eingetragen ist.</p>
    <ul class="mt-2 divide-y divide-linie">
      <?php foreach ($klaeren as $kontakt): ?>
        <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-2.5 text-sm"><span class="min-w-0 font-medium text-tinte [overflow-wrap:anywhere]"><?= e(Kontakte::name($kontakt)) ?></span>
          <a class="btn btn-geist btn-klein h-11 sm:h-8" href="<?= e(url('kontakte/werbestatus.php', ['ids' => [$kontakt['id']], 'kanal' => 'telefon'])) ?>">Erlaubnis eintragen</a></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
