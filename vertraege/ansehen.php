<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$vertraege = new Vertraege(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$v = $vertraege->nachId($id);
if ($v === null) {
    http_response_code(404);
    exit('Vertrag nicht gefunden.');
}
$kiDa = EinkaufAgent::verfuegbar($ich['org']);
$ablage = new VertragArchiv(db(), $orgId, (int)$ich['benutzer_id']);
$istAdmin = $ich['benutzer']['rolle'] === 'admin';

if (istPost()) {
    csrfPruefen();
    if (isset($_POST['archiv'])) {
        require __DIR__ . '/_archivieren.php';
        archivAktion($ablage, $id, (string)$_POST['archiv'], (string)($_POST['stand'] ?? ''));
        umleiten('vertraege/ansehen.php', ['id' => $id]);
    }
    try {
        $vertraege->analyseSpeichern($id, (new EinkaufAgent(db(), $orgId))->vertragsAnalyse((string)$v['titel'], (string)$v['firmenname'], (string)$v['text']));
        flash('KI-Analyse erstellt – bitte fachlich prüfen.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('vertraege/ansehen.php', ['id' => $id]);
}

$f = Vertraege::fristen($v);
$pruefung = Vertraege::pruefen((string)$v['text']);
$titel = (string)$v['titel'];
$app = 'vertraege';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('vertraege/index.php')) . '">Zur Liste</a><a class="btn btn-primaer" href="' . e(url('vertraege/bearbeiten.php', ['id' => $id])) . '">Bearbeiten</a>';
$anhaenge = (new VertragDateien(db(), $orgId))->liste($id);
require __DIR__ . '/../includes/kopf.php';
$zeile = fn(string $label, string $wert) => '<div class="grid grid-cols-[9rem_1fr] gap-3 py-2"><dt class="text-leise">' . e($label) . '</dt><dd class="min-w-0 text-tinte">' . $wert . '</dd></div>';
?>
<?php if ($ablage->aktiv()):
    $angefragt = $v['archiv_angefragt_am'] !== null;
    $archiviert = $ablage->deckblattAktiv($v);
    $geaendert = $archiviert && $ablage->geaendert($v);
    $selbst = $ablage->darfSelbst();
    $aktuell = $archiviert && !$geaendert; ?>
<section class="karte mb-5">
  <div class="karte-inhalt flex flex-wrap items-center gap-x-6 gap-y-3">
    <div class="min-w-0 flex-1 basis-64">
      <h2 class="mb-1 flex flex-wrap items-center gap-2 text-base font-semibold text-tinte">Archiv
        <?php if ($geaendert): ?><span class="badge badge-warn">seit dem Archivieren geändert</span><?php elseif ($archiviert): ?><span class="badge badge-plus">archiviert</span><?php endif; ?>
        <?php if ($angefragt): ?><span class="badge badge-warn">wartet auf Freigabe</span><?php endif; ?>
      </h2>
      <p class="text-sm text-leise">
        <?php if ($archiviert): ?>Zuletzt archiviert am <?= e(date('d.m.Y', strtotime($v['archiviert_am']))) ?>.<?php if (appAn('archiv')): ?> <a class="underline" href="<?= e(url('archiv/eintrag.php', ['id' => $v['archiv_id']])) ?>">Deckblatt im Archiv ansehen</a><?php endif; ?>
        <?php elseif ($angefragt && !$istAdmin): ?>Ein Administrator entscheidet, ob der Vertrag ins Archiv kommt.
        <?php else: ?>Ins Archiv gehen alle Dateien des Vertrags und ein Deckblatt mit den Eckdaten. Der Vertrag bleibt hier erhalten.<?php endif; ?>
      </p>
    </div>
    <?php if (($selbst && !$aktuell) || ($istAdmin && $angefragt) || (!$selbst && !$angefragt && !$aktuell)): ?>
    <form method="post" class="flex flex-wrap gap-2">
      <?= csrfFeld() ?><input type="hidden" name="stand" value="<?= e($ablage->stand($v)) ?>">
      <?php if ($istAdmin && $angefragt): ?><button class="btn btn-rand" name="archiv" value="verwerfen">Anfrage verwerfen</button><?php endif; ?>
      <?php if ($selbst && !$aktuell): ?><button class="btn btn-primaer" name="archiv" value="archivieren"><?= $archiviert ? 'Erneut archivieren' : 'Ins Archiv' ?></button>
      <?php elseif (!$selbst && !$angefragt && !$aktuell): ?><button class="btn btn-rand" name="archiv" value="anfragen">Archivierung anfragen</button><?php endif; ?>
    </form>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($anhaenge !== []): ?>
<section class="karte mb-5">
  <div class="karte-inhalt">
    <h2 class="mb-2 text-base font-semibold text-tinte">Dateien zum Vertrag</h2>
    <ul class="divide-y divide-linie text-sm">
      <?php foreach ($anhaenge as $d): ?><li class="py-2"><a class="break-all font-medium underline" href="<?= e(url('vertraege/datei.php', ['id' => $d['id']])) ?>"><?= e($d['name']) ?></a> <span class="text-leise">(<?= e(Archiv::groesseText($d['groesse'])) ?>)</span></li><?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>

<div class="grid gap-5 lg:grid-cols-3">
  <section class="karte">
    <div class="karte-inhalt">
      <h2 class="mb-2 text-base font-semibold text-tinte">Eckdaten</h2>
      <dl class="divide-y divide-linie text-sm">
        <?= $zeile('Lieferant', '<a href="' . e(url('lieferanten/ansehen.php', ['id' => $v['kontakt_id']])) . '">' . e($v['firmenname']) . '</a>') ?>
        <?= $zeile('Beginn', e(date('d.m.Y', strtotime($v['beginn'])))) ?>
        <?= $zeile('Laufzeit bis', $f['ende'] ? e(date('d.m.Y', strtotime($f['ende']))) : 'unbefristet') ?>
        <?= $zeile('Kündigen bis', $f['kuendigen_bis'] ? e(date('d.m.Y', strtotime($f['kuendigen_bis']))) . ' (' . (int)$f['tage'] . ' Tage)' : '–') ?>
        <?= $zeile('Verlängerung', (int)$v['verlaengerung_monate'] > 0 ? 'automatisch um ' . (int)$v['verlaengerung_monate'] . ' Monate' : 'keine') ?>
        <?= $zeile('Volumen p. a.', $v['volumen_cent'] !== null ? e(Geld::format((int)$v['volumen_cent'])) . ' €' : '–') ?>
      </dl>
    </div>
  </section>
  <section class="karte lg:col-span-2">
    <div class="karte-inhalt">
      <h2 class="mb-3 text-base font-semibold text-tinte">Prüfkatalog</h2>
      <?php if (trim((string)$v['text']) === ''): ?>
        <p class="text-sm text-leise">Ohne Vertragstext ist keine Prüfung möglich. Füge den Text beim Bearbeiten ein.</p>
      <?php else: ?>
        <?php if ($pruefung['fehlend'] !== []): ?><p class="hinweis hinweis-fehler mb-3" role="alert"><strong>Nicht erkannt:</strong> <?= e(implode(', ', $pruefung['fehlend'])) ?>. Bitte im Vertrag nachsehen oder nachverhandeln.</p><?php endif; ?>
        <ul class="mb-3 grid gap-2 text-sm">
          <?php foreach ($pruefung['gefunden'] as $g): ?><li><span class="badge badge-akzent mr-2"><?= e($g['name']) ?></span><span class="text-leise"><?= e($g['fundstelle']) ?></span></li><?php endforeach; ?>
        </ul>
        <?php foreach ($pruefung['hinweise'] as $h): ?><p class="hinweis mb-2" role="note"><?= e($h) ?></p><?php endforeach; ?>
        <p class="hilfe">Regelbasierte Schlagwortsuche, keine Rechtsberatung.</p>
      <?php endif; ?>
    </div>
  </section>
</div>
<section class="karte mt-5">
  <div class="karte-inhalt">
    <div class="mb-3 flex flex-wrap items-center gap-3">
      <h2 class="text-base font-semibold text-tinte">KI-Analyse</h2>
      <?php if ($kiDa && trim((string)$v['text']) !== ''): ?><form method="post" class="ml-auto"><?= csrfFeld() ?><button class="btn btn-rand"><?= trim((string)$v['analyse']) === '' ? 'Vertrag mit KI analysieren' : 'Analyse neu erstellen' ?></button></form><?php endif; ?>
    </div>
    <?php if (trim((string)$v['analyse']) !== ''): ?>
      <div class="whitespace-pre-line text-sm text-tinte"><?= e((string)$v['analyse']) ?></div>
      <p class="hilfe mt-3">Von der KI erstellt, keine Rechtsberatung. Wichtige Verträge von Fachleuten prüfen lassen.</p>
    <?php else: ?>
      <p class="text-sm text-leise"><?= $kiDa ? 'Noch keine Analyse. Die KI fasst den Vertrag zusammen und nennt Risiken und Verhandlungspunkte.' : 'Die KI-Analyse braucht das KI-Modell (Einstellungen → KI-Assistent → „Mit KI-Modell“).' ?></p>
    <?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
