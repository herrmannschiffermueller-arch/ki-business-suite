<?php
declare(strict_types=1);
// Eigene Workflows (Administrator): Definitionen auflisten, ein- und ausschalten, löschen.
require __DIR__ . '/../includes/bootstrap.php';
$ich = adminPflicht();
$wd = new WorkflowDefinitionen(db(), $ich['org_id']);

if (istPost()) {
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'starten':
                $lauf = WorkflowAusloeser::manuell(db(), $ich['org_id'], $id, $ich['benutzer']);
                flash('Workflow gestartet – bitte die Schritte prüfen und ausführen.');
                umleiten('workflows/eigener-lauf.php', ['id' => $lauf]);
            case 'ein':
            case 'aus':
                $wd->aktivSetzen($id, $_POST['aktion'] === 'ein', $ich['benutzer']);
                flash($_POST['aktion'] === 'ein' ? 'Workflow eingeschaltet.' : 'Workflow ausgeschaltet.');
                break;
            case 'loeschen':
                $wd->loeschen($id, $ich['benutzer']);
                flash('Workflow gelöscht. Bereits angelegte Läufe bleiben erhalten.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('workflows/definitionen.php');
}

$liste = $wd->liste();
// Aufsteigend nach Bereich (angezeigter Name), innerhalb eines Bereichs nach Name
$bereichName = fn(array $d): string => mb_strtolower(Apps::SCHALTBAR[$d['bereich']][0] ?? (string)$d['bereich']);
usort($liste, fn($x, $y) => [$bereichName($x), mb_strtolower((string)$x['name']), (int)$x['id']] <=> [$bereichName($y), mb_strtolower((string)$y['name']), (int)$y['id']]);
$titel = 'Workflow-Definitionen';
$app = 'workflows';
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('webagent/index.php')) . '">Neu per KI-Assistent</a>'
    . '<a class="btn btn-primaer" href="' . e(url('workflows/definition.php')) . '">Neu im Editor</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<nav class="mb-5 flex gap-2" aria-label="Workflows">
  <a class="btn btn-klein btn-rand" href="<?= e(url('workflows/index.php')) ?>">Läufe</a>
  <a class="btn btn-klein btn-primaer" href="<?= e(url('workflows/definitionen.php')) ?>" aria-current="page">Definitionen</a>
  <a class="btn btn-klein btn-rand" href="<?= e(url('workflows/posteingang.php')) ?>">Posteingang</a>
</nav>
<p class="mb-5 text-justify text-sm text-leise hyphens-auto">Eigene Workflows legt nur ein Administrator an (Ausnahme: „Stichwort im Posteingang“ unter <a href="<?= e(url('workflows/posteingang.php')) ?>">Posteingang</a>, dort nach Postfach-Recht). Ein eingeschalteter Workflow startet, sobald sein Auslöser eintritt (mit eigenem Auslöser per „Jetzt starten“), und erscheint dann unter „Läufe“ zur Kontrolle; ausgeführt wird erst nach „Workflow ausführen“. Zeitgesteuerte Auslöser (<?= Apps::an($ich['org'], 'vertraege') ? 'überfällige Rechnung, Kündigungsfrist, Lieferverzug, fällige Eingangsrechnung' : 'etwa überfällige Rechnung oder Aufgabe, ablaufende Frist' ?>) prüft das tägliche Cron-Skript <code>bin/workflow-ausloeser.php</code> auf dem Server – ohne dessen Einrichtung starten sie nicht.</p>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Noch keine eigenen Workflows. Legt einen im Editor an oder beschreibt ihn im KI-Assistenten.</div></div>
  <?php else: ?>
  <div class="overflow-x-auto"><table class="tabelle">
    <thead><tr><th>Name</th><th>Auslöser</th><th>Bereich</th><th>Schritte</th><th>Status</th><th class="text-right">Aktionen</th></tr></thead>
    <tbody>
    <?php foreach ($liste as $d):
        $manuell = $d['ausloeser'] === 'manuell';
        $teile = [];
        foreach ($manuell ? [] : $d['parameter'] as $k => $v) {
            $teile[] = WorkflowKatalog::parameterName((string)$d['ausloeser'], (string)$k) . ': ' . $v;
        } ?>
      <tr>
        <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('workflows/definition.php', ['id' => $d['id']])) ?>"><?= e($d['name']) ?></a></td>
        <td><?= e(WorkflowDefinitionen::ausloeserName($d)) ?><?= $manuell ? ' <span class="badge">per Knopf</span>' : '' ?><?= $teile !== [] ? ' <span class="text-xs text-leise">(' . e(implode(', ', $teile)) . ')</span>' : '' ?></td>
        <td><?= e(Apps::SCHALTBAR[$d['bereich']][0] ?? (string)$d['bereich']) ?></td>
        <td><?= count($d['schritte']) ?></td>
        <td><span class="badge <?= $d['aktiv'] ? 'badge-plus' : '' ?>"><?= $d['aktiv'] ? 'eingeschaltet' : 'ausgeschaltet' ?></span></td>
        <td class="whitespace-nowrap text-right">
          <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
            <?php if ($manuell && $d['aktiv']): ?><button class="btn btn-primaer btn-klein" name="aktion" value="starten">Jetzt starten</button><?php endif; ?>
            <button class="btn btn-rand btn-klein" name="aktion" value="<?= $d['aktiv'] ? 'aus' : 'ein' ?>"><?= $d['aktiv'] ? 'Ausschalten' : 'Einschalten' ?></button>
            <a class="btn btn-rand btn-klein" href="<?= e(url('workflows/definition.php', ['id' => $d['id']])) ?>">Bearbeiten</a>
            <button class="btn btn-gefahr btn-klein" name="aktion" value="loeschen" data-bestaetigen="Workflow „<?= e($d['name']) ?>“ löschen? Bereits angelegte Läufe bleiben erhalten.">Löschen</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
