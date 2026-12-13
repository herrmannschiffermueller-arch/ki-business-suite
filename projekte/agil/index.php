<?php
// Agile Projekte (Scrum, Nexus, Kanban) – Oberfläche aus PM-Agile der hsc-fbd-apps, Daten je Organisation über api.php.
declare(strict_types=1);
require __DIR__ . '/../../includes/bootstrap.php';
$ich = anmeldungPflicht();
$namensVorschlaege = array_filter((new Benutzer(db(), $ich['org_id']))->liste(), fn($b) => (int)$b['aktiv'] === 1);

$titel = 'Agile Projekte';
$app = 'projekte';
// Werkzeuge (Speicherstatus, Rolle, Sichern …) zeichnet assets/js/agil/app.js rechts neben den Titel.
$kopfAktionen = '<div id="kopf-werkzeuge" class="flex flex-wrap items-center gap-2"></div>';
$zusatzSkripte = array_map(fn($js) => "js/agil/$js.js", ['modell', 'ui', 'speicher', 'ansicht-projekte', 'ansicht-projekt', 'ansicht-backlog',
    'ansicht-sprint', 'ansicht-nexus', 'ansicht-review', 'ansicht-ueberblick', 'ansicht-kanban', 'app']);
require __DIR__ . '/../../includes/kopf.php';
?>
<div id="pm-agile" class="agil">
  <p id="projektname" class="-mt-2 mb-3 min-w-0 truncate text-sm text-leise">Scrum-, Nexus- und Kanban-Projekte deiner Organisation</p>
  <nav id="navigation" class="mb-5 flex gap-1 overflow-x-auto border-b border-linie pb-2" aria-label="Ablauf im Projekt"></nav>
  <div id="ansicht" tabindex="-1" class="outline-none"><p class="py-10 text-center text-leise">Wird geladen …</p></div>
  <p class="mt-8 text-xs text-leise">Agile Projekte sind für alle Benutzer deiner Organisation sichtbar und werden verschlüsselt gespeichert. Änderungen werden automatisch gesichert.</p>
</div>
<datalist id="agil-benutzer">
  <?php foreach ($namensVorschlaege as $b): ?><option value="<?= e($b['name']) ?>"></option><?php endforeach; ?>
</datalist>
<p id="meldung" class="sr-only" role="status" aria-live="polite"></p>
<div id="toast" hidden></div>
<dialog id="dlg" aria-labelledby="dlg-titel"></dialog>
<noscript><div class="hinweis hinweis-fehler">Für agile Projekte wird JavaScript benötigt.</div></noscript>
<?php require __DIR__ . '/../../includes/fuss.php';
