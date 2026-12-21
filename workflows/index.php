<?php
declare(strict_types=1);
// Übersicht der Workflows (Läufe): zu prüfende und fehlgeschlagene zuerst.
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$festAktiv = Workflows::chanceGewonnenAktiv($ich['org']);
$eigene = (new WorkflowEngine(db(), $ich['org_id']))->liste($ich['org']);
if (!workflowsMenueSichtbar()) {
    flash('Workflows brauchen die Apps „CRM“ und „Rechnungen“ oder eine App eines Fachbereichs mit eigenen Workflows (z. B. Bestellungen, Eingangsrechnungen, Verträge).', 'fehler');
    umleiten('index.php');
}
$wd = new WorkflowDefinitionen(db(), $ich['org_id']);
if (istPost()) {
    csrfPruefen();
    try {
        $neu = WorkflowAusloeser::manuell(db(), $ich['org_id'], (int)($_POST['id'] ?? 0), $ich['benutzer']);
        flash('Workflow gestartet – bitte die Schritte prüfen und ausführen.');
        umleiten('workflows/eigener-lauf.php', ['id' => $neu]);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
        umleiten('workflows/index.php');
    }
}
$startbar = $wd->manuellStartbar($ich['org']);
$mitCrm = Apps::an($ich['org'], 'crm');
$wf = new Workflows(db(), $ich['org_id']);
$liste = $festAktiv ? $wf->liste() : [];
// Feste und eigene Läufe in einer Tabelle, zu prüfende und fehlgeschlagene zuerst
foreach ($liste as &$l) {
    $l['link'] = url('workflows/lauf.php', ['id' => $l['id']]);
}
unset($l);
// Fester Workflow „Rechnung hochladen“ (App Eingangsrechnungen), für alle Organisationen gleich
if (WorkflowRechnungHochladen::aktiv($ich['org'])) {
    foreach ((new WorkflowRechnungHochladen(db(), $ich['org_id']))->liste() as $l) {
        $liste[] = ['id' => $l['id'], 'name' => $l['name'], 'bezug_titel' => $l['bezug_titel'], 'ausgeloest_am' => $l['ausgeloest_am'], 'ausgeloest_name' => $l['ausgeloest_name'],
            'ausgefuehrt_am' => $l['ausgefuehrt_am'], 'status' => $l['status'], 'link' => url('workflows/rechnung-hochladen.php', ['id' => $l['id']])];
    }
}
foreach ($eigene as $l) {
    $liste[] = ['id' => $l['id'], 'name' => $l['name'], 'bezug_titel' => $l['bezug_titel'], 'ausgeloest_am' => $l['ausgeloest_am'], 'ausgeloest_name' => $l['ausgeloest_name'],
        'ausgefuehrt_am' => $l['ausgefuehrt_am'], 'status' => $l['status'], 'link' => url('workflows/eigener-lauf.php', ['id' => $l['id']])];
}
// Treffer der Posteingang-Workflows (nur die, deren Postfach der Benutzer lesen darf)
$stand = ['offen' => 'zu_pruefen', 'gesendet' => 'erledigt', 'fehler' => 'fehler', 'uebersprungen' => 'verworfen'];
foreach ((new PosteingangWorkflow(db(), $ich['org_id']))->treffer((int)$ich['benutzer']['id']) as $t) {
    $liste[] = ['id' => $t['id'], 'name' => $t['regel_name'], 'bezug_titel' => 'Mail: ' . $t['betreff'] . ' (' . $t['absender'] . ')', 'ausgeloest_am' => $t['erstellt_am'],
        'ausgeloest_name' => null, 'ausgefuehrt_am' => $t['gesendet_am'], 'status' => $stand[$t['status']], 'link' => url('workflows/posteingang.php')];
}
$rang = ['zu_pruefen' => 0, 'fehler' => 1, 'erledigt' => 2, 'verworfen' => 3];
usort($liste, fn($a, $b) => [$rang[$a['status']] ?? 9, $b['ausgeloest_am']] <=> [$rang[$b['status']] ?? 9, $a['ausgeloest_am']]);

$titel = 'Workflows';
$app = 'workflows';
// Eigene Workflows beschreiben die Benutzer im KI-Assistenten
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('webagent/index.php')) . '">Neuen Workflow anlegen</a>';
require __DIR__ . '/../includes/kopf.php';
$badge = fn(string $s) => '<span class="badge ' . (['zu_pruefen' => 'badge-warn', 'erledigt' => 'badge-plus', 'fehler' => 'badge-minus'][$s] ?? '') . '">' . e(Workflows::STATUS[$s] ?? $s) . '</span>';
?>
<nav class="mb-5 flex gap-2" aria-label="Workflows">
  <a class="btn btn-klein btn-primaer" href="<?= e(url('workflows/index.php')) ?>" aria-current="page">Läufe</a>
  <?php if ($istAdmin): ?><a class="btn btn-klein btn-rand" href="<?= e(url('workflows/definitionen.php')) ?>">Definitionen</a><?php endif; ?>
  <a class="btn btn-klein btn-rand" href="<?= e(url('workflows/posteingang.php')) ?>">Posteingang</a>
</nav>
<p class="mb-5 text-justify text-sm text-leise hyphens-auto">Ein Workflow startet, sobald sein Auslöser eintritt – etwa wenn <?= $mitCrm ? 'eine Verkaufschance auf „Gewonnen“ gesetzt wird' : 'eine Rechnung überfällig wird' ?>. Er wird euch zuerst zur Kontrolle angezeigt und läuft erst, wenn ihr „Workflow ausführen“ klickt. <?php if ($mitCrm): ?>„Verkaufschance gewonnen → Rechnung“ (Rechnung stellen, in der FIBU buchen, im Archiv ablegen, per E-Mail senden) steht unter „Definitionen“ und lässt sich dort anpassen oder ausschalten. <?php endif; ?><?php if (WorkflowRechnungHochladen::aktiv($ich['org'])): ?>Der Workflow „Rechnung hochladen“ (unter Eingangsrechnungen → „Rechnung hochladen“) liest eine hochgeladene Lieferantenrechnung mit dem KI-Assistenten aus und trägt sie nach eurer Kontrolle als Eingangsrechnung ein.<?php endif; ?></p>
<?php if ($istAdmin): ?>
<p class="mb-5 text-justify text-sm text-leise hyphens-auto">Zeitgesteuerte eigene Workflows (<?= Apps::an($ich['org'], 'vertraege') ? 'überfällige Rechnung, Kündigungsfrist, Lieferverzug, fällige Eingangsrechnung' : 'etwa überfällige Rechnung oder Aufgabe, ablaufende Frist' ?>) startet das tägliche Cron-Skript <code>bin/workflow-ausloeser.php</code> – ohne Cron keine Zeit-Läufe.</p>
<?php endif; ?>
<?php if ($startbar !== []): ?>
<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel">Von Hand starten</h2></div>
  <ul class="divide-y divide-linie">
    <?php foreach ($startbar as $d): ?>
      <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
        <span class="min-w-0"><span class="block font-medium text-tinte"><?= e($d['name']) ?></span><span class="block text-xs text-leise">Auslöser: <?= e(WorkflowDefinitionen::ausloeserName($d)) ?></span></span>
        <form method="post"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><button class="btn btn-rand btn-klein">Jetzt starten</button></form>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Noch keine Workflows. Läufe entstehen, sobald ein Auslöser eintritt – etwa <?= $mitCrm ? 'eine gewonnene Verkaufschance oder ' : '' ?>eine überschrittene Frist – und ein Administrator den passenden Workflow eingeschaltet hat.</div></div>
  <?php else: ?>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Workflow</th><th>Bezug</th><th>Ausgelöst</th><th>Ausgeführt</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($liste as $l): $link = $l['link']; ?>
      <tr data-href="<?= e($link) ?>" class="cursor-pointer">
        <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e($link) ?>"><?= e($l['name']) ?></a></td>
        <td><?= e(kurz((string)$l['bezug_titel'], 60)) ?></td>
        <td class="whitespace-nowrap text-leise"><?= e(date('d.m.Y H:i', strtotime($l['ausgeloest_am']))) ?><?= $l['ausgeloest_name'] ? ' · ' . e($l['ausgeloest_name']) : '' ?></td>
        <td class="whitespace-nowrap text-leise"><?= $l['ausgefuehrt_am'] ? e(date('d.m.Y H:i', strtotime($l['ausgefuehrt_am']))) : '–' ?></td>
        <td><?= $badge($l['status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
