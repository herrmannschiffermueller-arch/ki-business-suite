<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/ppm.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$proj = new Projekte(db(), $orgId);
$plan = new ProjektPlanung(db(), $orgId);
$id = (int)($_GET['id'] ?? 0);
$p = $proj->nachId($id);
if ($p === null) {
    http_response_code(404);
    exit('Projekt nicht gefunden.');
}

if (istPost()) {
    csrfPruefen();
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'aufgabe':
                $aid = (int)($_POST['aufgabe_id'] ?? 0);
                $proj->aufgabeSpeichern($aid > 0 ? $aid : null, ['projekt_id' => $id] + $_POST);
                flash($aid > 0 ? 'Aufgabe gespeichert.' : 'Aufgabe angelegt.');
                break;
            case 'aufgabe_status':
                $proj->aufgabeStatus((int)$_POST['aufgabe_id'], (string)$_POST['status']);
                break;
            case 'aufgabe_loeschen':
                $proj->aufgabeLoeschen((int)$_POST['aufgabe_id']);
                flash('Aufgabe gelöscht.');
                break;
            case 'zeit':
                $proj->zeitErfassen($id, $ich['benutzer_id'], (string)$_POST['datum'], (string)$_POST['stunden'], (string)($_POST['text'] ?? ''));
                flash('Zeit erfasst.');
                break;
            case 'zeit_loeschen':
                $proj->zeitLoeschen((int)$_POST['zeit_id']);
                flash('Zeiteintrag gelöscht.');
                break;
            case 'meilenstein':
                $mid = (int)($_POST['meilenstein_id'] ?? 0);
                $plan->meilensteinSpeichern($id, $mid > 0 ? $mid : null, $_POST);
                flash($mid > 0 ? 'Meilenstein gespeichert.' : 'Meilenstein angelegt.');
                umleiten('projekte/ansehen.php', ['id' => $id], 'meilensteine');
            case 'meilenstein_loeschen':
                $plan->meilensteinLoeschen((int)($_POST['meilenstein_id'] ?? 0));
                flash('Meilenstein gelöscht.');
                umleiten('projekte/ansehen.php', ['id' => $id], 'meilensteine');
            case 'risiko':
                $rid = (int)($_POST['risiko_id'] ?? 0);
                $plan->risikoSpeichern($id, $rid > 0 ? $rid : null, $_POST);
                flash($rid > 0 ? 'Risiko gespeichert.' : 'Risiko angelegt.');
                umleiten('projekte/ansehen.php', ['id' => $id], 'risiken');
            case 'risiko_loeschen':
                $plan->risikoLoeschen((int)($_POST['risiko_id'] ?? 0));
                flash('Risiko gelöscht.');
                umleiten('projekte/ansehen.php', ['id' => $id], 'risiken');
            case 'ressource':
                $reid = (int)($_POST['ressource_id'] ?? 0);
                $plan->ressourceSpeichern($id, $reid > 0 ? $reid : null, $_POST);
                flash($reid > 0 ? 'Ressource gespeichert.' : 'Ressource geplant.');
                umleiten('projekte/ansehen.php', ['id' => $id], 'ressourcen');
            case 'ressource_loeschen':
                $plan->ressourceLoeschen((int)($_POST['ressource_id'] ?? 0));
                flash('Ressource gelöscht.');
                umleiten('projekte/ansehen.php', ['id' => $id], 'ressourcen');
            case 'abrechnen':
                if (!appAn('rechnungen')) {
                    throw new EingabeFehler('Die App „Rechnungen“ ist für eure Organisation nicht freigeschaltet.');
                }
                $rid = (new Rechnungen(db(), $orgId))->ausProjektzeiten($id);
                flash('Rechnungsentwurf aus den offenen Zeiten angelegt.');
                umleiten('rechnungen/bearbeiten.php', ['id' => $rid]);
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        // Eingaben eines fehlgeschlagenen Planungsformulars für die erneute Anzeige merken
        $aktion = (string)($_POST['aktion'] ?? '');
        $anker = ['meilenstein' => 'meilensteine', 'risiko' => 'risiken', 'ressource' => 'ressourcen'][$aktion] ?? '';
        if ($anker !== '') {
            $_SESSION['kbs_ppm_formular'] = ['projekt' => $id, 'aktion' => $aktion, 'werte' => array_map(fn($v) => is_string($v) ? $v : '', $_POST)];
            $param = ['meilenstein' => 'ms', 'risiko' => 'ri', 'ressource' => 're'][$aktion];
            $bid = (int)($_POST[$aktion . '_id'] ?? 0);
            umleiten('projekte/ansehen.php', ['id' => $id] + ($bid > 0 ? [$param => $bid] : []), $anker);
        }
    }
    umleiten('projekte/ansehen.php', ['id' => $id]);
}

$aufgaben = $proj->aufgaben($id);
$zeiten = $proj->zeiten($id);
$offeneStunden = array_sum(array_map(fn($z) => $z['abgerechnet_rechnung_id'] === null ? (float)$z['stunden'] : 0, $zeiten));
$benutzer = array_column((new Benutzer(db(), $orgId))->liste(), 'name', 'id');
$bearbeiteAufgabe = (int)($_GET['aufgabe'] ?? 0);
$kunde = $p['kunde'];
$meilensteine = $plan->meilensteine($id);
$risiken = $plan->risiken($id);
$ressourcen = $plan->ressourcen($id);
$bereiche = $plan->bereichAuswahl();
$heute = date('Y-m-d');
$quartale = ProjektPlanung::quartale($p['start'], $p['ende']);
$quartale = array_combine($quartale, $quartale);
foreach ($ressourcen as $r) {
    $quartale[$r['quartal']] ??= $r['quartal'];
}
ksort($quartale);
// Formularzustand: Bearbeiten (?ms=, ?ri=, ?re=) oder Eingaben nach einem Fehler
$gemerkt = ($_SESSION['kbs_ppm_formular']['projekt'] ?? 0) === $id ? $_SESSION['kbs_ppm_formular'] : null;
unset($_SESSION['kbs_ppm_formular']);
$formular = function (string $aktion, string $param, array $zeilen, array $vorgabe) use ($gemerkt): array {
    $bid = (int)($_GET[$param] ?? 0);
    if ($gemerkt !== null && $gemerkt['aktion'] === $aktion) {
        return [$bid, array_merge($vorgabe, array_intersect_key($gemerkt['werte'], $vorgabe))];
    }
    foreach ($zeilen as $z) {
        if ((int)$z['id'] === $bid) {
            return [$bid, array_merge($vorgabe, array_map(fn($v) => $v === null ? '' : (string)$v, array_intersect_key($z, $vorgabe)))];
        }
    }
    return [0, $vorgabe];
};
[$msId, $msW] = $formular('meilenstein', 'ms', $meilensteine, ['titel' => '', 'plan_datum' => '', 'ist_datum' => '', 'status' => 'offen']);
[$riId, $riW] = $formular('risiko', 'ri', $risiken, ['titel' => '', 'wahrscheinlichkeit' => '3', 'auswirkung' => '3', 'massnahme' => '', 'status' => 'offen']);
[$reId, $reW] = $formular('ressource', 're', $ressourcen, ['bereich_id' => (string)($p['bereich_id'] ?? ''), 'quartal' => '', 'fte' => '']);
if ($reId > 0 && $gemerkt === null) {
    $reW['fte'] = str_replace('.', ',', (string)(float)$reW['fte']);
}
$fteSumme = array_sum(array_map(fn($r) => (float)$r['fte'], $ressourcen));
$quote = ausschoepfung($p['ist_cent'], $p['budget_cent']);

$titel = $p['name'];
$app = 'projekte';
$unterNav = ppmUnterNav();
$unter = '';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('projekte/bearbeiten.php', ['id' => $id])) . '">Projekt bearbeiten</a>';
$zusatzSkripte = ['js/board.js', 'js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
$prioTon = ['hoch' => 'badge-minus', 'normal' => '', 'niedrig' => ''];
?>
<nav class="mb-5 flex flex-wrap gap-2 text-sm nicht-drucken" aria-label="Abschnitte">
  <?php foreach (['meilensteine' => 'Meilensteine (' . count($meilensteine) . ')', 'risiken' => 'Risiken (' . count(array_filter($risiken, fn($r) => $r['status'] === 'offen')) . ' offen)',
      'ressourcen' => 'Ressourcen', 'aufgaben' => 'Aufgaben (' . count($aufgaben) . ')', 'zeiten' => 'Zeiterfassung'] as $anker => $text): ?>
    <a class="badge no-underline hover:bg-flaeche" href="#<?= $anker ?>"><?= e($text) ?></a>
  <?php endforeach; ?>
</nav>

<div class="grid gap-6 lg:grid-cols-3">
  <section class="karte lg:col-span-2">
    <div class="karte-kopf"><h2 class="karte-titel">Stammdaten</h2><span class="badge"><?= e((string)$p['kuerzel']) ?></span></div>
    <div class="karte-inhalt">
      <?php if (trim((string)$p['beschreibung']) !== ''): ?><p class="mb-5 max-w-3xl whitespace-pre-line text-sm leading-relaxed"><?= e($p['beschreibung']) ?></p><?php endif; ?>
      <dl class="grid grid-cols-2 gap-x-6 gap-y-4 text-sm md:grid-cols-3">
        <?php foreach ([
            'Projektleitung' => e((string)($p['leitung'] ?? '')) ?: '–',
            'Geschäftsfeld' => e((string)($p['bereich'] ?? '')) ?: '–',
            'Projektart' => e(Projekte::PROJEKTARTEN[$p['projektart']]),
            'Kunde' => $p['kontakt_id'] ? (appAn('kontakte') ? '<a href="' . e(url('kontakte/ansehen.php', ['id' => $p['kontakt_id']])) . '">' . e($kunde) . '</a>' : e($kunde)) : '–',
            'Fördergeber / Auftraggeber' => e((string)($p['foerdergeber'] ?? '')) ?: '–',
            'Status' => e(Projekte::STATUS[$p['status']]),
            'Phase' => e(Projekte::PHASEN[$p['phase']]),
            'Priorität' => e(Projekte::PROJEKT_PRIORITAETEN[$p['prioritaet']]),
            'Laufzeit' => (datumDe($p['start']) ?: 'offen') . ' – ' . (datumDe($p['ende']) ?: 'offen'),
            'Strategische Bedeutung' => e(Projekte::SKALA[(int)$p['bedeutung']] ?? ''),
            'Risiko' => e(Projekte::SKALA[(int)$p['risiko']] ?? ''),
            'Stundensatz' => Geld::ausDb($p['stundensatz']) > 0 ? geldDb($p['stundensatz']) : '–',
        ] as $bez => $html): ?>
          <div><dt class="text-xs font-medium text-leise"><?= e($bez) ?></dt><dd class="mt-0.5 font-medium text-tinte"><?= $html ?></dd></div>
        <?php endforeach; ?>
      </dl>
      <?php if ($p['geaendert_am']): ?><p class="mt-5 text-xs text-leise">Zuletzt geändert am <?= e(date('d.m.Y, H:i', strtotime((string)$p['geaendert_am']))) ?> Uhr</p><?php endif; ?>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Status</h2><?= ampelBadge($p['ampel_gesamt']) ?></div>
    <div class="karte-inhalt">
      <dl class="space-y-2.5 text-sm">
        <?php foreach (Projekte::AMPEL_FELDER as $f => $bez): if ($f === 'ampel_gesamt') { continue; } ?>
          <div class="flex items-center justify-between"><dt><?= e($bez) ?></dt><dd><?= ampelBadge($p[$f]) ?></dd></div>
        <?php endforeach; ?>
      </dl>
      <p class="mt-5 text-xs font-medium text-leise">Fortschritt</p>
      <div class="mt-1.5"><?= fortschrittBalken((int)$p['fortschritt'], 'w-40') ?></div>
      <?php if ((int)$p['aufgaben'] > 0): ?><p class="mt-1 text-xs text-leise"><?= (int)$p['erledigt'] ?> von <?= (int)$p['aufgaben'] ?> Aufgaben erledigt</p><?php endif; ?>
      <p class="mt-5 text-xs font-medium text-leise">Budget</p>
      <?php if ($p['budget_cent'] > 0): ?>
        <p class="mt-1 text-sm"><span class="font-semibold <?= $p['ist_cent'] > $p['budget_cent'] ? 'text-minus' : 'text-tinte' ?>"><?= euroGanz($p['ist_cent']) ?></span> von <?= euroGanz($p['budget_cent']) ?> (<?= $quote ?> %)</p>
        <div class="mt-2 h-2 overflow-hidden rounded-full bg-papier"><div class="h-full rounded-full <?= $p['ist_cent'] > $p['budget_cent'] ? 'bg-minus' : 'bg-akzent' ?>" style="width: <?= min(100, $quote) ?>%"></div></div>
      <?php else: ?>
        <p class="mt-1 text-sm">Ist <?= euroGanz($p['ist_cent']) ?> <span class="text-leise">· kein Budget geplant</span></p>
      <?php endif; ?>
      <p class="mt-1.5 text-xs text-leise">Zeitaufwand <?= euroGanz($p['aufwand_cent']) ?> (<?= number_format((float)$p['stunden'], 1, ',', '.') ?> Std.) + Sach- und Fremdkosten <?= euroGanz($p['kosten_ist_cent']) ?></p>
    </div>
  </section>
</div>

<section id="meilensteine" class="karte mt-6 scroll-mt-24">
  <div class="karte-kopf"><h2 class="karte-titel">Meilensteine</h2><span class="text-xs text-leise"><?= count($meilensteine) ?> Einträge</span></div>
  <?php if ($meilensteine !== []): ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Meilenstein</th><th>Plan</th><th>Ist</th><th>Status</th><th><span class="sr-only">Aktionen</span></th></tr></thead>
      <tbody>
      <?php foreach ($meilensteine as $m): $ueberfaellig = $m['status'] !== 'erreicht' && $m['plan_datum'] < $heute; ?>
        <tr<?= $msId === (int)$m['id'] ? ' class="bg-akzent-hauch/40"' : '' ?>>
          <td class="font-medium text-tinte"><?= e($m['titel']) ?></td>
          <td class="whitespace-nowrap tabular-nums <?= $ueberfaellig ? 'font-medium text-minus' : '' ?>"><?= datumDe($m['plan_datum']) ?></td>
          <td class="whitespace-nowrap tabular-nums"><?= datumDe($m['ist_datum']) ?: '–' ?></td>
          <td class="whitespace-nowrap"><span class="badge <?= $m['status'] === 'erreicht' ? 'badge-plus' : '' ?>"><?= e(ProjektPlanung::MEILENSTEIN_STATUS[$m['status']]) ?></span><?php if ($ueberfaellig): ?> <span class="badge badge-minus">überfällig</span><?php endif; ?></td>
          <td class="whitespace-nowrap py-1.5 text-right">
            <a class="btn btn-geist btn-klein" href="<?= e(url('projekte/ansehen.php', ['id' => $id, 'ms' => $m['id']])) ?>#meilensteine">Bearbeiten</a>
            <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="aktion" value="meilenstein_loeschen"><input type="hidden" name="meilenstein_id" value="<?= (int)$m['id'] ?>"><button class="btn btn-geist btn-klein" data-bestaetigen="Meilenstein „<?= e($m['titel']) ?>“ löschen?" aria-label="Meilenstein löschen">×</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php else: ?>
    <p class="px-5 py-4 text-sm text-leise">Noch keine Meilensteine erfasst.</p>
  <?php endif; ?>
  <form method="post" class="flex flex-wrap gap-3 border-t border-linie bg-papier/50 p-5">
    <?= csrfFeld() ?><input type="hidden" name="aktion" value="meilenstein"><?php if ($msId > 0): ?><input type="hidden" name="meilenstein_id" value="<?= $msId ?>"><?php endif; ?>
    <div class="min-w-[14rem] flex-1"><label class="label" for="ms-titel"><?= $msId > 0 ? 'Meilenstein bearbeiten' : 'Neuer Meilenstein' ?></label><input class="input" id="ms-titel" name="titel" data-sprache="text" value="<?= e($msW['titel']) ?>" maxlength="200" required></div>
    <div class="w-40"><label class="label" for="ms-plan">Plandatum</label><input class="input" type="date" id="ms-plan" name="plan_datum" value="<?= e($msW['plan_datum']) ?>" required></div>
    <div class="w-40"><label class="label" for="ms-ist">Ist-Datum</label><input class="input" type="date" id="ms-ist" name="ist_datum" value="<?= e($msW['ist_datum']) ?>"></div>
    <div class="w-36"><label class="label" for="ms-status">Status</label><select class="select" id="ms-status" name="status"><?= optionen(ProjektPlanung::MEILENSTEIN_STATUS, $msW['status']) ?></select></div>
    <div class="flex items-end gap-2"><button class="btn btn-primaer"><?= $msId > 0 ? 'Speichern' : 'Hinzufügen' ?></button><?php if ($msId > 0): ?><a class="btn btn-rand" href="<?= e(url('projekte/ansehen.php', ['id' => $id])) ?>#meilensteine">Abbrechen</a><?php endif; ?></div>
  </form>
</section>

<section id="risiken" class="karte mt-6 scroll-mt-24">
  <div class="karte-kopf"><h2 class="karte-titel">Risiken</h2><span class="text-xs text-leise">Score = Wahrscheinlichkeit × Auswirkung</span></div>
  <?php if ($risiken !== []): ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Risiko</th><th class="zahl" title="Wahrscheinlichkeit">W</th><th class="zahl" title="Auswirkung">A</th><th>Score</th><th>Maßnahme</th><th>Status</th><th><span class="sr-only">Aktionen</span></th></tr></thead>
      <tbody>
      <?php foreach ($risiken as $r): ?>
        <tr class="<?= $r['status'] === 'geschlossen' ? 'text-leise' : '' ?><?= $riId === (int)$r['id'] ? ' bg-akzent-hauch/40' : '' ?>">
          <td class="font-medium"><?= e($r['titel']) ?></td>
          <td class="zahl"><?= (int)$r['wahrscheinlichkeit'] ?></td><td class="zahl"><?= (int)$r['auswirkung'] ?></td>
          <td><?= risikoBadge((int)$r['score']) ?></td>
          <td class="min-w-[14rem] text-xs"><?= e((string)$r['massnahme']) ?></td>
          <td><span class="badge"><?= e(ProjektPlanung::RISIKO_STATUS[$r['status']]) ?></span></td>
          <td class="whitespace-nowrap py-1.5 text-right">
            <a class="btn btn-geist btn-klein" href="<?= e(url('projekte/ansehen.php', ['id' => $id, 'ri' => $r['id']])) ?>#risiken">Bearbeiten</a>
            <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="aktion" value="risiko_loeschen"><input type="hidden" name="risiko_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-geist btn-klein" data-bestaetigen="Risiko „<?= e($r['titel']) ?>“ löschen?" aria-label="Risiko löschen">×</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php else: ?>
    <p class="px-5 py-4 text-sm text-leise">Noch keine Risiken erfasst.</p>
  <?php endif; ?>
  <form method="post" class="grid gap-3 border-t border-linie bg-papier/50 p-5 sm:grid-cols-3">
    <?= csrfFeld() ?><input type="hidden" name="aktion" value="risiko"><?php if ($riId > 0): ?><input type="hidden" name="risiko_id" value="<?= $riId ?>"><?php endif; ?>
    <div class="sm:col-span-3"><label class="label" for="ri-titel"><?= $riId > 0 ? 'Risiko bearbeiten' : 'Neues Risiko' ?></label><input class="input" id="ri-titel" name="titel" data-sprache="text" value="<?= e($riW['titel']) ?>" maxlength="200" required></div>
    <div><label class="label" for="ri-w">Wahrscheinlichkeit</label><select class="select" id="ri-w" name="wahrscheinlichkeit"><?= optionen(Projekte::SKALA, $riW['wahrscheinlichkeit']) ?></select></div>
    <div><label class="label" for="ri-a">Auswirkung</label><select class="select" id="ri-a" name="auswirkung"><?= optionen(Projekte::SKALA, $riW['auswirkung']) ?></select></div>
    <div><label class="label" for="ri-status">Status</label><select class="select" id="ri-status" name="status"><?= optionen(ProjektPlanung::RISIKO_STATUS, $riW['status']) ?></select></div>
    <div class="sm:col-span-3"><label class="label" for="ri-massnahme">Maßnahme</label><textarea class="textarea min-h-16" id="ri-massnahme" name="massnahme" data-sprache="text" maxlength="2000"><?= e($riW['massnahme']) ?></textarea></div>
    <div class="flex gap-2 sm:col-span-3"><button class="btn btn-primaer"><?= $riId > 0 ? 'Speichern' : 'Risiko hinzufügen' ?></button><?php if ($riId > 0): ?><a class="btn btn-rand" href="<?= e(url('projekte/ansehen.php', ['id' => $id])) ?>#risiken">Abbrechen</a><?php endif; ?></div>
  </form>
</section>

<section id="ressourcen" class="karte mt-6 scroll-mt-24">
  <div class="karte-kopf"><h2 class="karte-titel">Ressourcen</h2><span class="text-xs text-leise">Personalbedarf je Quartal · Summe <?= number_format($fteSumme, 1, ',', '.') ?> FTE</span></div>
  <?php if ($ressourcen !== []): ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Quartal</th><th>Geschäftsfeld</th><th class="zahl">FTE</th><th><span class="sr-only">Aktionen</span></th></tr></thead>
      <tbody>
      <?php foreach ($ressourcen as $r): ?>
        <tr<?= $reId === (int)$r['id'] ? ' class="bg-akzent-hauch/40"' : '' ?>>
          <td class="font-medium"><?= e($r['quartal']) ?></td><td><?= e($r['bereich']) ?></td><td class="zahl"><?= number_format((float)$r['fte'], 1, ',', '.') ?></td>
          <td class="whitespace-nowrap py-1.5 text-right">
            <a class="btn btn-geist btn-klein" href="<?= e(url('projekte/ansehen.php', ['id' => $id, 're' => $r['id']])) ?>#ressourcen">Bearbeiten</a>
            <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="aktion" value="ressource_loeschen"><input type="hidden" name="ressource_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-geist btn-klein" data-bestaetigen="Eintrag <?= e($r['quartal']) ?> löschen?" aria-label="Ressource löschen">×</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php else: ?>
    <p class="px-5 py-4 text-sm text-leise">Noch keine Ressourcen geplant.</p>
  <?php endif; ?>
  <?php if ($bereiche === []): ?>
    <p class="border-t border-linie bg-papier/50 px-5 py-4 text-sm text-leise">Für die Ressourcenplanung zuerst <a class="text-akzent-lesbar underline" href="<?= e(url('projekte/bereiche.php')) ?>">Geschäftsfelder mit ihrer Kapazität anlegen</a>.</p>
  <?php else: ?>
    <form method="post" class="grid gap-3 border-t border-linie bg-papier/50 p-5 sm:grid-cols-[minmax(0,1fr)_10rem_8rem_auto]">
      <?= csrfFeld() ?><input type="hidden" name="aktion" value="ressource"><?php if ($reId > 0): ?><input type="hidden" name="ressource_id" value="<?= $reId ?>"><?php endif; ?>
      <div><label class="label" for="re-bereich">Geschäftsfeld</label><select class="select" id="re-bereich" name="bereich_id" required><option value="">– bitte wählen –</option><?= optionen($bereiche, $reW['bereich_id']) ?></select></div>
      <div><label class="label" for="re-quartal">Quartal</label><select class="select" id="re-quartal" name="quartal" required><option value="">– wählen –</option><?= optionen($quartale, $reW['quartal']) ?></select></div>
      <div><label class="label" for="re-fte">FTE</label><input class="input" id="re-fte" name="fte" value="<?= e($reW['fte']) ?>" inputmode="decimal" placeholder="z. B. 1,5" required></div>
      <div class="flex items-end gap-2"><button class="btn btn-primaer"><?= $reId > 0 ? 'Speichern' : 'Hinzufügen' ?></button><?php if ($reId > 0): ?><a class="btn btn-rand" href="<?= e(url('projekte/ansehen.php', ['id' => $id])) ?>#ressourcen">Abbrechen</a><?php endif; ?></div>
    </form>
  <?php endif; ?>
</section>

<h2 id="aufgaben" class="mb-3 mt-8 scroll-mt-24 text-lg font-semibold">Aufgaben</h2>
<div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4" data-board data-ziel-url="<?= e(url('projekte/status.php')) ?>">
  <?php foreach (Projekte::AUFGABEN_STATUS as $st => $name): $karten = array_filter($aufgaben, fn($a) => $a['status'] === $st); ?>
    <section class="spalte flex min-h-40 flex-col rounded-xl border border-linie bg-flaeche/60 p-2" data-spalte="<?= e($st) ?>" aria-label="<?= e($name) ?>">
      <h3 class="px-2 pb-2 pt-1 font-text text-sm font-semibold text-tinte"><?= e($name) ?> <span class="font-normal text-leise"><?= count($karten) ?></span></h3>
      <div class="flex flex-1 flex-col gap-2" data-karten>
        <?php foreach ($karten as $a): ?>
          <?php if ($bearbeiteAufgabe === (int)$a['id']): ?>
            <form method="post" class="space-y-2 rounded-lg border border-akzent bg-flaeche p-3" id="aufgabe-<?= (int)$a['id'] ?>">
              <?= csrfFeld() ?><input type="hidden" name="aktion" value="aufgabe"><input type="hidden" name="aufgabe_id" value="<?= (int)$a['id'] ?>">
              <input class="input" name="titel" value="<?= e($a['titel']) ?>" data-sprache="text" required maxlength="190" aria-label="Titel">
              <textarea class="textarea min-h-16" name="beschreibung" aria-label="Beschreibung" data-sprache="brieftext" maxlength="5000"><?= e((string)$a['beschreibung']) ?></textarea>
              <div><label class="label" for="a-status">Status</label><select class="select" id="a-status" name="status"><?= optionen(Projekte::AUFGABEN_STATUS, $a['status']) ?></select></div>
              <div class="flex flex-wrap gap-2">
                <?php foreach (['beginn_am' => 'Beginn', 'faellig_am' => 'Ende'] as $feldName => $label): ?>
                  <div class="min-w-36 flex-1"><label class="label" for="a-<?= $feldName ?>"><?= $label ?></label><input class="input" type="date" id="a-<?= $feldName ?>" name="<?= $feldName ?>" value="<?= e((string)($a[$feldName] ?? '')) ?>"></div>
                <?php endforeach; ?>
              </div>
              <div><label class="label" for="a-prioritaet">Priorität</label><select class="select" id="a-prioritaet" name="prioritaet"><?= optionen(Projekte::PRIORITAETEN, $a['prioritaet']) ?></select></div>
              <div><label class="label" for="a-zustaendig">Zuständig</label><select class="select" id="a-zustaendig" name="zustaendig_id"><option value="">– niemand –</option><?= optionen($benutzer, $a['zustaendig_id']) ?></select></div>
              <div class="flex justify-between gap-2"><a class="btn btn-geist btn-klein" href="<?= e(url('projekte/ansehen.php', ['id' => $id])) ?>">Abbrechen</a><button class="btn btn-primaer btn-klein">Speichern</button></div>
            </form>
          <?php else: ?>
            <article class="cursor-grab rounded-lg border border-linie bg-flaeche p-3 text-sm shadow-xs" draggable="true" data-karte="<?= (int)$a['id'] ?>" id="aufgabe-<?= (int)$a['id'] ?>">
              <div class="flex items-start justify-between gap-2">
                <p class="font-medium <?= $a['status'] === 'erledigt' ? 'text-leise line-through' : 'text-tinte' ?>"><?= e($a['titel']) ?></p>
                <a class="shrink-0 text-xs text-leise hover:text-tinte" href="<?= e(url('projekte/ansehen.php', ['id' => $id, 'aufgabe' => $a['id']])) ?>#aufgabe-<?= (int)$a['id'] ?>">Bearbeiten</a>
              </div>
              <?php if ($a['beschreibung']): ?><p class="mt-1 line-clamp-3 text-xs text-leise"><?= e($a['beschreibung']) ?></p><?php endif; ?>
              <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
                <?php if ($a['prioritaet'] !== 'normal'): ?><span class="badge <?= $prioTon[$a['prioritaet']] ?>"><?= e(Projekte::PRIORITAETEN[$a['prioritaet']]) ?></span><?php endif; ?>
                <?php if (($zeitraum = Projekte::zeitraum($a)) !== ''): ?><span class="<?= $a['faellig_am'] && $a['faellig_am'] < date('Y-m-d') && $a['status'] !== 'erledigt' ? 'font-medium text-minus' : 'text-leise' ?>"><?= e($zeitraum) ?></span><?php endif; ?>
                <?php if ($a['zustaendig']): ?><span class="ml-auto grid size-6 place-items-center rounded-full bg-akzent-hauch text-[10px] font-semibold text-akzent-lesbar" title="<?= e($a['zustaendig']) ?>"><?= e(initialen($a['zustaendig'])) ?></span><?php endif; ?>
              </div>
              <form method="post" class="mt-2 flex gap-1 md:hidden"><?= csrfFeld() ?><input type="hidden" name="aktion" value="aufgabe_status"><input type="hidden" name="aufgabe_id" value="<?= (int)$a['id'] ?>">
                <?php foreach (Projekte::AUFGABEN_STATUS as $s2 => $n2): if ($s2 !== $st): ?><button name="status" value="<?= e($s2) ?>" class="btn btn-rand btn-klein">→ <?= e($n2) ?></button><?php endif; endforeach; ?>
              </form>
            </article>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <?php if ($st === 'offen'): ?>
        <form method="post" class="mt-2 flex gap-2"><?= csrfFeld() ?><input type="hidden" name="aktion" value="aufgabe"><input type="hidden" name="status" value="offen">
          <input class="input h-9" name="titel" data-sprache="text" required maxlength="190" placeholder="Neue Aufgabe" aria-label="Neue Aufgabe"><button class="btn btn-primaer btn-klein h-9">Anlegen</button>
        </form>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
</div>

<section class="karte mt-8 scroll-mt-24" id="zeiten">
  <div class="karte-kopf">
    <h2 class="karte-titel">Zeiterfassung</h2>
    <?php if ($offeneStunden > 0 && $p['kontakt_id'] && appAn('rechnungen')): ?>
      <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="abrechnen"><button class="btn btn-rand btn-klein" data-bestaetigen="<?= e(number_format($offeneStunden, 2, ',', '.')) ?> offene Stunden als Rechnungsentwurf abrechnen?">Offene Zeiten abrechnen (<?= number_format($offeneStunden, 2, ',', '.') ?> Std.)</button></form>
    <?php endif; ?>
  </div>
  <form method="post" class="grid gap-3 border-b border-linie p-5 sm:grid-cols-[10rem_7rem_1fr_auto]"><?= csrfFeld() ?><input type="hidden" name="aktion" value="zeit">
    <input class="input" type="date" name="datum" value="<?= date('Y-m-d') ?>" required aria-label="Datum">
    <input class="input" name="stunden" required inputmode="decimal" placeholder="Std., z. B. 1,5" aria-label="Stunden">
    <input class="input" name="text" data-sprache="text" maxlength="255" placeholder="Was wurde gemacht?" aria-label="Beschreibung">
    <button class="btn btn-primaer">Erfassen</button>
  </form>
  <?php if ($zeiten === []): ?><p class="px-5 py-4 text-sm text-leise">Noch keine Zeiten erfasst.</p><?php else: ?>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Datum</th><th>Wer</th><th>Tätigkeit</th><th class="zahl">Stunden</th><th>Abgerechnet</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($zeiten as $z): ?>
      <tr><td><?= datumDe($z['datum']) ?></td><td class="text-leise"><?= e((string)$z['benutzer']) ?></td><td><?= e($z['text']) ?></td><td class="zahl"><?= number_format((float)$z['stunden'], 2, ',', '.') ?></td>
        <td><?= $z['abgerechnet_rechnung_id'] ? (!appAn('rechnungen') ? '<span class="text-leise">abgerechnet</span>' : '<a class="badge no-underline" href="' . e(url('rechnungen/ansehen.php', ['id' => $z['abgerechnet_rechnung_id']])) . '">Rechnung</a>') : '<span class="text-leise">offen</span>' ?></td>
        <td class="text-right"><?php if (!$z['abgerechnet_rechnung_id']): ?><form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="zeit_loeschen"><input type="hidden" name="zeit_id" value="<?= (int)$z['id'] ?>"><button class="btn btn-geist btn-klein" data-bestaetigen="Zeiteintrag löschen?" aria-label="Löschen">×</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <tr class="summe"><td colspan="3">Summe</td><td class="zahl"><?= number_format(array_sum(array_map(fn($z) => (float)$z['stunden'], $zeiten)), 2, ',', '.') ?></td><td colspan="2"></td></tr>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
