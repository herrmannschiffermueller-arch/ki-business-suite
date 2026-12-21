<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$org = $ich['org'];
$jahr = (int)date('Y');
// Freigeschaltete Apps (Plattform-Verwaltung): Kacheln und Listen abgeschalteter Apps entfallen.
$an = array_fill_keys(Apps::freigeschaltet($org), true);

// FIBU
$fibu = ['ergebnis' => null, 'liquiditaet' => null, 'monate' => null, 'label' => 'Ergebnis'];
if (!isset($an['fibu'])) {
    // abgeschaltet
} elseif ($org['fibu_modus'] === 'euer') {
    $eu = new Euer(db(), $orgId);
    $fibu = ['ergebnis' => $eu->auswertung($jahr)['gewinn'], 'liquiditaet' => $eu->liquiditaet(), 'monate' => $eu->monatsergebnisse($jahr), 'label' => 'Gewinn ' . $jahr];
} elseif ($org['fibu_modus'] === 'doppik') {
    $jd = (new DpJahre(db(), $orgId))->nachJahr($jahr);
    $au = new DpAuswertung(db(), $orgId);
    $fibu = ['ergebnis' => $jd ? $au->guv((int)$jd['id'])['ergebnis'] : 0, 'liquiditaet' => $au->liquiditaet(),
        'monate' => $jd ? $au->monatsergebnisse((int)$jd['id']) : null, 'label' => 'Jahresergebnis ' . $jahr];
}
// Rechnungen, CRM, Projekte
$rech = new Rechnungen(db(), $orgId);
if (isset($an['rechnungen'])) {
    $kz = $rech->kennzahlen();
    $offeneRechnungen = array_slice($rech->liste('offen'), 0, 6);
}
if (isset($an['crm'])) {
    $crm = new Crm(db(), $orgId);
    $pipeline = $crm->pipeline();
    $pipeOffen = array_sum(array_map(fn($k) => $pipeline[$k]['gewichtet'], Crm::OFFEN));
    $pipeAnzahl = array_sum(array_map(fn($k) => $pipeline[$k]['anzahl'], Crm::OFFEN));
    $schritte = $crm->naechsteSchritte(6);
}
// Workflows (z. B. Chance gewonnen → Rechnung), die auf Prüfung warten oder fehlgeschlagen sind
$workflowsOffen = (Workflows::chanceGewonnenAktiv($org) ? (new Workflows(db(), $orgId))->anzahlOffen() : 0)
    + (new WorkflowEngine(db(), $orgId))->anzahlOffen($org);
if (isset($an['projekte'])) {
    $proj = new Projekte(db(), $orgId);
    $laufend = $proj->liste('laufend');
    $alleMeineAufgaben = $proj->aufgaben(null, $ich['benutzer_id'], true);
    $meineAufgaben = array_slice($alleMeineAufgaben, 0, 6);
}
$kontakte = (new Kontakte(db(), $orgId))->anzahl();
// App „Personal“ für Administratoren: offene Urlaubsanträge und anstehende Fristen
$personalOffen = [];
$personalFristen = [];
if (isset($an['personal']) && $ich['benutzer']['rolle'] === 'admin') {
    $personal = new Personal(db(), $orgId);
    $personalOffen = $personal->abwesenheiten(0, 'beantragt');
    $personalFristen = array_slice($personal->fristen(), 0, 6);
}

// App „Wissensdatenbank“: zur Freigabe vorgelegte Entwürfe (Administratoren) und fällige Prüfungen (Prüfer, Administratoren)
$wissenZahlen = ['freigabe' => 0, 'pruefen' => 0];
if (isset($an['wissen'])) {
    $wissenZahlen = (new Wissen(db(), $orgId, (int)$ich['benutzer_id']))->zaehler();
}

// Erste Schritte für neue Organisationen (nur zu freigeschalteten Apps)
$schritteStart = array_values(array_filter([
    ['Angaben der Organisation vervollständigen', 'einstellungen/organisation.php', $rech->fehlendeAngaben() === [] && $org['iban'] !== '', 'start'],
    ['Buchführung wählen (EÜR oder doppelt)', 'fibu/index.php', $org['fibu_modus'] !== null, 'fibu'],
    ['Ersten Kontakt anlegen', 'kontakte/bearbeiten.php?typ=firma', $kontakte['person'] + $kontakte['firma'] > 0, 'kontakte'],
    ['KI-Assistent ausprobieren (lokal, ohne KI-Modell)', 'webagent/index.php', Agent::bereit($org), 'webagent'],
], fn($s) => $s[3] === 'start' || isset($an[$s[3]])));
$offeneStartSchritte = count(array_filter($schritteStart, fn($s) => !$s[2]));

// „Heute wichtig“: was auf eine Handlung wartet (Reihenfolge nach Dringlichkeit)
$heute = date('Y-m-d');
$wichtig = [];
$ueberfaellig = 0;
if (isset($an['rechnungen']) && $kz['ueberfaellig_anzahl'] > 0) {
    $ueberfaellig = (int)$kz['ueberfaellig_anzahl'];
    $faellige = array_filter(array_column($rech->liste('offen'), 'faellig_am'), fn($d) => $d < $heute);
    $tage = $faellige === [] ? 0 : (int)(new DateTime(min($faellige)))->diff(new DateTime($heute))->days;
    $wichtig[] = ['bg-minus', $ueberfaellig === 1 ? '1 Rechnung ist überfällig' : "$ueberfaellig Rechnungen sind überfällig",
        'Zusammen ' . geld($kz['ueberfaellig_summe']) . ($tage > 0 ? ', die älteste seit ' . ($tage === 1 ? '1 Tag' : "$tage Tagen") : ''),
        'Ansehen', url('rechnungen/index.php', ['status' => 'ueberfaellig'])];
}
if ($workflowsOffen > 0) {
    $wichtig[] = ['bg-warn', $workflowsOffen === 1 ? '1 Workflow wartet auf Prüfung' : "$workflowsOffen Workflows warten auf Prüfung",
        Apps::an($org, 'crm') ? 'Zum Beispiel eine gewonnene Verkaufschance: Rechnung stellen und versenden' : 'Schritte prüfen und ausführen', 'Prüfen', url('workflows/index.php')];
}
if ($wissenZahlen['freigabe'] > 0 || $wissenZahlen['pruefen'] > 0) {
    $n = $wissenZahlen['freigabe'] + $wissenZahlen['pruefen'];
    $wichtig[] = ['bg-warn', $n === 1 ? '1 Aufgabe in der Wissensdatenbank' : "$n Aufgaben in der Wissensdatenbank",
        ($wissenZahlen['freigabe'] > 0 ? $wissenZahlen['freigabe'] . ' zur Freigabe' : '') . ($wissenZahlen['freigabe'] > 0 && $wissenZahlen['pruefen'] > 0 ? ', ' : '')
        . ($wissenZahlen['pruefen'] > 0 ? $wissenZahlen['pruefen'] . ' zu prüfen' : ''), 'Öffnen', url('wissen/pruefen.php')];
}
if ($personalOffen !== []) {
    $n = count($personalOffen);
    $wichtig[] = ['bg-warn', $n === 1 ? '1 Antrag ist offen' : "$n Anträge sind offen", 'Urlaub oder Abwesenheit', 'Entscheiden', url('personal/abwesenheiten.php') . '#antraege'];
}
$notizFaellig = (new Notizen(db(), $orgId, (int)$ich['benutzer_id']))->faelligAnzahl();
if ($notizFaellig > 0) {
    $wichtig[] = ['bg-warn', $notizFaellig === 1 ? '1 Erinnerung aus dem Notizblock' : "$notizFaellig Erinnerungen aus dem Notizblock",
        'Fällig bis heute, nur für dich sichtbar', 'Ansehen', url('notizen/index.php')];
}
// Nur eigene Aufgaben: fällige Projektaufgaben stehen hier schon bei den Projekten
$todoFaellig = (new Todos(db(), $orgId, (int)$ich['benutzer_id']))->faelligAnzahl(false);
if ($todoFaellig > 0) {
    $wichtig[] = ['bg-warn', $todoFaellig === 1 ? '1 Aufgabe auf deiner To-Do-Liste ist fällig' : "$todoFaellig Aufgaben auf deiner To-Do-Liste sind fällig",
        'Fällig bis heute, nur für dich sichtbar', 'Ansehen', url('todos/index.php')];
}
if (isset($an['crm'])) {
    $dran = array_values(array_filter($crm->naechsteSchritte(100), fn($c) => $c['naechster_schritt_am'] && $c['naechster_schritt_am'] <= $heute));
    if ($dran !== []) {
        $n = count($dran);
        $wichtig[] = ['bg-warn', $n === 1 ? '1 Schritt im Vertrieb ist fällig' : "$n Schritte im Vertrieb sind fällig", $dran[0]['naechster_schritt'] . ': ' . $dran[0]['titel'], 'Öffnen', url('crm/ansehen.php', ['id' => $dran[0]['id']])];
    }
}
if (isset($an['projekte'])) {
    $sonntag = date('Y-m-d', strtotime('sunday this week'));
    $bald = array_values(array_filter($alleMeineAufgaben, fn($a) => $a['faellig_am'] && $a['faellig_am'] <= $sonntag));
    if ($bald !== []) {
        usort($bald, fn($x, $y) => strcmp($x['faellig_am'], $y['faellig_am']));
        $n = count($bald);
        $wichtig[] = ['bg-primaer', $n === 1 ? '1 Aufgabe ist bis Sonntag fällig' : "$n Aufgaben sind bis Sonntag fällig", 'Nächste: ' . $bald[0]['titel'],
            'Öffnen', url('projekte/ansehen.php', ['id' => $bald[0]['projekt_id']]) . '#aufgabe-' . (int)$bald[0]['id']];
    }
}
$anzahlWichtig = count($wichtig);
$schlagzeile = match ($anzahlWichtig) {
    0 => 'Heute wartet nichts auf dich.',
    1 => 'Eine Sache wartet heute auf dich.',
    default => ([2 => 'Zwei', 3 => 'Drei', 4 => 'Vier', 5 => 'Fünf'][$anzahlWichtig] ?? $anzahlWichtig) . ' Dinge warten heute auf dich.',
};
$schnell = array_values(array_filter([
    isset($an['rechnungen']) ? ['Rechnung schreiben', url('rechnungen/bearbeiten.php')] : null,
    isset($an['fibu']) && $org['fibu_modus'] !== null ? ['Buchung erfassen', url($org['fibu_modus'] === 'doppik' ? 'fibu/dp-buchen.php' : 'fibu/buchen.php')] : null,
    isset($an['kontakte']) ? ['Kontakt anlegen', url('kontakte/bearbeiten.php', ['typ' => 'firma'])] : null,
    isset($an['fahrtenbuch']) ? ['Fahrt eintragen', url('fahrtenbuch/fahrt.php')] : null,
]));

$stunde = (int)date('G');
$titel = ($stunde < 11 ? 'Guten Morgen' : ($stunde < 18 ? 'Guten Tag' : 'Guten Abend')) . ', ' . explode(' ', $ich['benutzer']['name'])[0];
$datumLang = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'][(int)date('w')] . ', ' . date('j') . '. '
    . ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'][(int)date('n') - 1] . ' ' . $jahr;
$app = 'start';
$eigeneUeberschrift = true;
$zusatzSkripte = ['js/woche.js'];
require __DIR__ . '/includes/kopf.php';
$zahl = fn(?int $c) => $c === null ? '–' : geld($c);
?>
<section class="karte mb-6 overflow-hidden" aria-labelledby="seitentitel">
  <div class="grid grid-cols-1 xl:grid-cols-2">
    <div class="bg-primaer p-6 text-primaer-text sm:p-8">
      <p class="text-sm opacity-75"><?= e($titel) ?>. <?= e($datumLang) ?></p>
      <h1 id="seitentitel" class="mt-2 text-[1.75rem] font-semibold leading-tight text-primaer-text sm:text-[2rem]"><?= e($schlagzeile) ?></h1>
      <form method="post" action="<?= e(url('webagent/index.php')) ?>" class="mt-6">
        <?= csrfFeld() ?>
        <label for="hero-frage" class="mb-1.5 block text-sm font-medium">Frag den KI-Assistenten</label>
        <div class="flex gap-2 rounded-lg bg-flaeche p-1.5">
          <input id="hero-frage" name="frage" required maxlength="8000" autocomplete="off" class="min-w-0 flex-1 rounded-md bg-transparent px-2.5 text-sm text-text placeholder:text-leise" placeholder="Welche Kunden haben überfällige Rechnungen?">
          <button type="submit" class="btn btn-akzent">Fragen</button>
        </div>
      </form>
      <?php if ($schnell !== []): ?>
        <div class="mt-5 flex flex-wrap gap-2">
          <?php foreach ($schnell as [$text, $ziel]): ?>
            <a href="<?= e($ziel) ?>" class="inline-flex h-9 items-center rounded-md border border-current/25 px-3 text-sm font-medium text-primaer-text no-underline hover:bg-white/10"><?= e($text) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php if ($wichtig === []): ?>
      <p class="self-center px-6 py-8 text-sm text-leise">Nichts ist überfällig, wartet auf eine Entscheidung oder ist in dieser Woche fällig.</p>
    <?php else: ?>
      <ul class="divide-y divide-linie self-center py-1" aria-label="Heute wichtig">
        <?php foreach ($wichtig as [$punkt, $text, $unter2, $knopf, $ziel]): ?>
          <li class="flex items-center gap-3 px-5 py-3">
            <span class="size-2 shrink-0 rounded-full <?= $punkt ?>" aria-hidden="true"></span>
            <span class="min-w-0 flex-1"><span class="block text-sm font-medium text-tinte"><?= e($text) ?></span><span class="block truncate text-xs text-leise"><?= e($unter2) ?></span></span>
            <a href="<?= e($ziel) ?>" class="btn btn-rand btn-klein shrink-0" aria-label="<?= e($knopf . ': ' . $text) ?>"><?= e($knopf) ?></a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</section>
<section class="karte mb-6" aria-labelledby="woche-titel" data-woche="<?= e(url('kalender/woche.php')) ?>">
  <div class="karte-kopf"><h2 class="karte-titel" id="woche-titel">Meine Woche</h2></div>
  <div class="karte-inhalt" data-woche-inhalt><p class="text-sm text-leise">Die Woche wird geladen …</p></div>
</section>
<?php if ($offeneStartSchritte > 0): ?>
  <section class="mb-6 rounded-xl border border-akzent/40 bg-akzent-hauch/60 p-5">
    <h2 class="font-kopf text-lg font-semibold">Erste Schritte</h2>
    <ol class="mt-3 grid gap-2 sm:grid-cols-2 <?= ['', 'xl:grid-cols-1', 'xl:grid-cols-2', 'xl:grid-cols-3'][count($schritteStart)] ?? 'xl:grid-cols-4' ?>">
      <?php foreach ($schritteStart as $i => [$text, $pfad, $erledigt]): ?>
        <li>
          <a href="<?= e(url($pfad)) ?>" class="flex h-full items-center gap-3 rounded-lg bg-flaeche px-3 py-2.5 text-sm no-underline ring-1 ring-linie hover:ring-akzent/60 <?= $erledigt ? 'text-leise' : 'text-tinte' ?>">
            <span class="grid size-6 shrink-0 place-items-center rounded-full text-xs font-semibold <?= $erledigt ? 'bg-plus text-white' : 'bg-primaer text-primaer-text' ?>"><?= $erledigt ? '✓' : $i + 1 ?></span>
            <span class="<?= $erledigt ? 'line-through' : '' ?>"><?= e($text) ?></span>
          </a>
        </li>
      <?php endforeach; ?>
    </ol>
  </section>
<?php endif; ?>

<?php
$kacheln = array_values(array_filter(['fibu', 'rechnungen', 'crm', 'projekte'], fn($k) => isset($an[$k])));
$n = count($kacheln);
$gitter = $n === 4 ? 'divide-y divide-linie sm:grid-cols-2 sm:divide-y-0 xl:grid-cols-4 xl:divide-x' : 'divide-y divide-linie sm:divide-y-0 sm:divide-x ' . ['', '', 'sm:grid-cols-2', 'sm:grid-cols-3'][$n];
// Linie zwischen den Spalten der 2×2-Anordnung (nur bei vier Kacheln)
$rand = fn(int $i) => $n === 4 && $i % 2 === 1 ? ' sm:border-l sm:border-linie xl:border-l-0' : '';
?>
<?php if ($n > 0): ?>
<section class="karte grid <?= $gitter ?>" aria-label="Lagebild">
  <?php foreach ($kacheln as $i => $kachel): ?>
    <?php if ($kachel === 'fibu'): ?>
      <a href="<?= e(url('fibu/index.php')) ?>" class="block p-5 text-inherit no-underline hover:bg-papier/60<?= $rand($i) ?>">
        <p class="text-sm text-leise"><?= e($fibu['label']) ?></p>
        <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight <?= ($fibu['ergebnis'] ?? 0) < 0 ? 'text-minus' : 'text-tinte' ?>"><?= $zahl($fibu['ergebnis']) ?></p>
        <p class="mt-1 text-xs text-leise"><?= $org['fibu_modus'] ? 'Liquide Mittel ' . $zahl($fibu['liquiditaet']) : 'FIBU noch nicht eingerichtet' ?></p>
      </a>
    <?php elseif ($kachel === 'rechnungen'): ?>
      <a href="<?= e(url('rechnungen/index.php', ['status' => 'offen'])) ?>" class="block p-5 text-inherit no-underline hover:bg-papier/60<?= $rand($i) ?>">
        <p class="text-sm text-leise">Offene Rechnungen</p>
        <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= geld($kz['offen_summe']) ?></p>
        <p class="mt-1 text-xs <?= $kz['ueberfaellig_anzahl'] > 0 ? 'font-medium text-minus' : 'text-leise' ?>"><?= $kz['ueberfaellig_anzahl'] > 0 ? $kz['ueberfaellig_anzahl'] . ' überfällig: ' . geld($kz['ueberfaellig_summe']) : $kz['offen_anzahl'] . ' Rechnungen, nichts überfällig' ?></p>
      </a>
    <?php elseif ($kachel === 'crm'): ?>
      <a href="<?= e(url('crm/index.php')) ?>" class="block p-5 text-inherit no-underline hover:bg-papier/60<?= $rand($i) ?>">
        <p class="text-sm text-leise">Pipeline gewichtet</p>
        <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= geld($pipeOffen) ?></p>
        <p class="mt-1 text-xs text-leise"><?= $pipeAnzahl ?> offene Verkaufschancen, gewonnen <?= geld($pipeline['gewonnen']['summe']) ?></p>
      </a>
    <?php else: ?>
      <a href="<?= e(url('projekte/index.php')) ?>" class="block p-5 text-inherit no-underline hover:bg-papier/60<?= $rand($i) ?>">
        <p class="text-sm text-leise">Laufende Projekte</p>
        <p class="mt-1 font-kopf text-[1.7rem] font-semibold leading-tight text-tinte"><?= count($laufend) ?></p>
        <p class="mt-1 text-xs text-leise"><?= count($alleMeineAufgaben) ?> offene Aufgaben für dich<?= isset($an['rechnungen']) ? ' · Umsatz ' . $jahr . ': ' . geld($kz['umsatz_jahr']) : '' ?></p>
      </a>
    <?php endif; ?>
  <?php endforeach; ?>
</section>
<?php else: ?>
<section class="karte px-5 py-10 text-center text-sm text-leise">Für eure Organisation sind derzeit keine Apps freigeschaltet. Bei Fragen hilft der Betreiber der KI Business Suite weiter.</section>
<?php endif; ?>

<?php if (isset($an['fibu']) || isset($an['rechnungen'])): ?>
<div class="mt-6 grid gap-6<?= isset($an['fibu'], $an['rechnungen']) ? ' xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]' : '' ?>">
  <?php if (isset($an['fibu'])): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel"><?= $org['fibu_modus'] === 'doppik' ? 'Erträge und Aufwendungen' : 'Einnahmen und Ausgaben' ?> <?= $jahr ?></h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('fibu/index.php')) ?>">FIBU öffnen</a></div>
    <div class="karte-inhalt">
      <?php if ($fibu['monate'] === null): ?>
        <div class="leer">Sobald die FIBU eingerichtet ist und Buchungen hat, zeigt sich hier der Verlauf. <a class="text-akzent-lesbar underline" href="<?= e(url('fibu/index.php')) ?>">FIBU einrichten</a></div>
      <?php else: ?>
        <?= $org['fibu_modus'] === 'doppik' ? Diagramm::monatsBalken($fibu['monate'], 'Erträge und Aufwendungen je Monat', 'Erträge', 'Aufwendungen') : Diagramm::monatsBalken($fibu['monate']) ?>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
  <?php if (isset($an['rechnungen'])): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Offene Rechnungen</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('rechnungen/index.php')) ?>">Alle</a></div>
    <ul class="divide-y divide-linie">
      <?php if ($offeneRechnungen === []): ?><li class="px-5 py-6 text-sm text-leise">Keine offenen Rechnungen.</li><?php endif; ?>
      <?php foreach ($offeneRechnungen as $r): $ueber = $r['faellig_am'] < date('Y-m-d'); ?>
        <li><a class="flex items-center justify-between gap-3 px-5 py-3 text-sm text-inherit no-underline hover:bg-papier/60" href="<?= e(url('rechnungen/ansehen.php', ['id' => $r['id']])) ?>">
          <span class="min-w-0"><span class="block truncate font-medium text-tinte"><?= e(strtok($r['empfaenger'], "\n")) ?></span><span class="text-xs <?= $ueber ? 'font-medium text-minus' : 'text-leise' ?>"><?= e($r['nummer']) ?> · fällig <?= datumDe($r['faellig_am']) ?></span></span>
          <span class="zahl shrink-0 font-medium"><?= geld($r['offen_betrag']) ?></span>
        </a></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (isset($an['crm']) || isset($an['projekte'])): ?>
<div class="mt-6 grid gap-6<?= isset($an['crm'], $an['projekte']) ? ' lg:grid-cols-2' : '' ?>">
  <?php if (isset($an['crm'])): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Nächste Schritte im Vertrieb</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('crm/index.php')) ?>">CRM</a></div>
    <ul class="divide-y divide-linie">
      <?php if ($schritte === []): ?><li class="px-5 py-6 text-sm text-leise">Keine geplanten Schritte. <a class="text-akzent-lesbar underline" href="<?= e(url('crm/bearbeiten.php')) ?>">Verkaufschance anlegen</a></li><?php endif; ?>
      <?php foreach ($schritte as $c): $faellig = $c['naechster_schritt_am'] && $c['naechster_schritt_am'] <= date('Y-m-d'); ?>
        <li><a class="flex items-start justify-between gap-3 px-5 py-3 text-sm text-inherit no-underline hover:bg-papier/60" href="<?= e(url('crm/ansehen.php', ['id' => $c['id']])) ?>">
          <span class="min-w-0"><span class="block font-medium text-tinte"><?= e($c['naechster_schritt']) ?></span><span class="block truncate text-xs text-leise"><?= e($c['titel']) ?><?= Crm::kontaktName($c) ? ' · ' . e(Crm::kontaktName($c)) : '' ?></span><span class="block text-xs text-leise">Start: <?= datumDe($c['projektstart_am']) ?: 'offen' ?></span></span>
          <span class="shrink-0 text-xs <?= $faellig ? 'font-medium text-warn' : 'text-leise' ?>"><?= datumDe($c['naechster_schritt_am']) ?: 'ohne Datum' ?></span>
        </a></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
  <?php if (isset($an['projekte'])): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Meine Aufgaben</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('projekte/index.php')) ?>">Projekte</a></div>
    <ul class="divide-y divide-linie">
      <?php if ($meineAufgaben === []): ?><li class="px-5 py-6 text-sm text-leise">Keine offenen Aufgaben.</li><?php endif; ?>
      <?php foreach ($meineAufgaben as $a): $spaet = $a['faellig_am'] && $a['faellig_am'] < date('Y-m-d'); ?>
        <li><a class="flex items-start justify-between gap-3 px-5 py-3 text-sm text-inherit no-underline hover:bg-papier/60" href="<?= e(url('projekte/ansehen.php', ['id' => $a['projekt_id']])) ?>#aufgabe-<?= (int)$a['id'] ?>">
          <span class="min-w-0"><span class="block font-medium text-tinte"><?= e($a['titel']) ?></span><span class="block truncate text-xs text-leise"><?= e($a['projekt']) ?> · <?= e(Projekte::AUFGABEN_STATUS[$a['status']]) ?></span></span>
          <span class="shrink-0 text-xs <?= $spaet ? 'font-medium text-minus' : 'text-leise' ?>"><?= datumDe($a['faellig_am']) ?></span>
        </a></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($personalOffen !== [] || $personalFristen !== []): ?>
<section class="karte mt-6">
  <div class="karte-kopf"><h2 class="karte-titel">Personal: Anträge und Fristen</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('personal/index.php')) ?>">Personal</a></div>
  <ul class="divide-y divide-linie">
    <?php if ($personalOffen !== []): ?>
      <li><a class="flex items-center justify-between gap-3 px-5 py-3 text-sm text-inherit no-underline hover:bg-papier/60" href="<?= e(url('personal/abwesenheiten.php')) ?>#antraege">
        <span class="font-medium text-tinte"><?= count($personalOffen) ?> offene<?= count($personalOffen) === 1 ? 'r Antrag' : ' Anträge' ?> auf Urlaub oder Abwesenheit</span><span class="badge badge-warn">entscheiden</span></a></li>
    <?php endif; ?>
    <?php foreach ($personalFristen as $f): ?>
      <li><a class="flex items-start justify-between gap-3 px-5 py-3 text-sm text-inherit no-underline hover:bg-papier/60" href="<?= e(url('personal/mitarbeiter.php', ['id' => $f['mitarbeiter_id']])) ?>">
        <span class="min-w-0"><span class="block font-medium text-tinte"><?= e($f['text']) ?></span><span class="block text-xs text-leise"><?= e($f['art']) ?></span></span>
        <span class="shrink-0 text-xs text-leise"><?= e(datumDe($f['datum'])) ?></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<?php if ($wissenZahlen['freigabe'] > 0 || $wissenZahlen['pruefen'] > 0): ?>
<section class="karte mt-6">
  <div class="karte-kopf"><h2 class="karte-titel">Wissen: zur Freigabe und zu prüfen</h2><a class="text-sm text-akzent-lesbar" href="<?= e(url('wissen/index.php')) ?>">Wissensdatenbank</a></div>
  <ul class="divide-y divide-linie">
    <?php if ($wissenZahlen['freigabe'] > 0): ?>
      <li><a class="flex items-center justify-between gap-3 px-5 py-3 text-sm text-inherit no-underline hover:bg-papier/60" href="<?= e(url('wissen/pruefen.php')) ?>">
        <span class="font-medium text-tinte"><?= $wissenZahlen['freigabe'] ?> <?= $wissenZahlen['freigabe'] === 1 ? 'Entwurf liegt' : 'Entwürfe liegen' ?> zur Freigabe vor</span><span class="badge badge-warn">freigeben</span></a></li>
    <?php endif; ?>
    <?php if ($wissenZahlen['pruefen'] > 0): ?>
      <li><a class="flex items-center justify-between gap-3 px-5 py-3 text-sm text-inherit no-underline hover:bg-papier/60" href="<?= e(url('wissen/pruefen.php')) ?>">
        <span class="font-medium text-tinte"><?= $wissenZahlen['pruefen'] ?> <?= $wissenZahlen['pruefen'] === 1 ? 'Artikel ist' : 'Artikel sind' ?> zu prüfen</span><span class="badge badge-warn">prüfen</span></a></li>
    <?php endif; ?>
  </ul>
</section>
<?php endif; ?>

<?php require __DIR__ . '/includes/fuss.php';
