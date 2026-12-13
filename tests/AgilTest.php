<?php
// Agile Projekte (Scrum, Nexus, Kanban): Speichern, Versionskonflikt, Verschlüsselung, Mandantentrennung, Archiv
$pdo = Db::get();

[$a, $adminA] = testOrg($pdo, 'agil-a');
[$b, $adminB] = testOrg($pdo, 'agil-b');
$agA = new AgilProjekte($pdo, $a);
$agB = new AgilProjekte($pdo, $b);

$scrum = ['version' => 1, 'projekt' => ['name' => 'Kundenportal', 'framework' => 'scrum', 'vision' => 'Self-Service für Kunden'],
    'personen' => [['id' => 'p1', 'name' => 'Eva', 'rolle' => 'po']], 'epics' => [], 'teams' => [], 'abhaengigkeiten' => [],
    'stories' => [['id' => 's1', 'titel' => 'Login', 'status' => 'fertig'], ['id' => 's2', 'titel' => 'Profil', 'status' => 'backlog']],
    'aufgaben' => [], 'sprints' => [['id' => 'sp1', 'nr' => 1, 'status' => 'aktiv', 'start' => '2026-11-16', 'dauer' => 10, 'ziel' => 'Anmeldung']],
    'karten' => []];

$p = $agA->anlegen($scrum, $adminA);
pruefe($p['version'] === 1 && $p['name'] === 'Kundenportal' && $p['typ'] === 'scrum' && $p['daten']['stories'][0]['titel'] === 'Login', 'Agiles Projekt angelegt und geladen');
pruefe($p['erstellt_von'] === 'Admin agil-a', 'Name des anlegenden Benutzers wird mitgeliefert');

$rohText = (new PDO('mysql:host=' . DB_HOST . ';dbname=' . TEST_DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS))
    ->query('SELECT CONCAT(`name`, `daten`) FROM kbs_agil_projekte WHERE id = ' . (int)$p['id'])->fetchColumn();
pruefe(str_starts_with((string)$rohText, Tresor::PRAEFIX) && !str_contains((string)$rohText, 'Kundenportal') && !str_contains((string)$rohText, 'Login'),
    'Name und Projektdaten stehen verschlüsselt in der Datenbank');

$liste = $agA->liste(false);
pruefe(count($liste) === 1 && !isset($liste[0]['daten']) && $liste[0]['kennzahlen']['sprintNr'] === 1
    && $liste[0]['kennzahlen']['stories'] === 2 && $liste[0]['kennzahlen']['storiesFertig'] === 1, 'Liste mit Kennzahlen, ohne Projektdaten');
pruefe(count($agA->liste(false, 'self-service')) === 1 && $agA->liste(false, 'gibtsnicht') === [], 'Suche über Name und Vision');

// Speichern und Versionskonflikt
$scrum['projekt']['name'] = 'Kundenportal 2';
$p2 = $agA->speichern($p['id'], 1, $scrum, $adminA);
pruefe($p2['version'] === 2 && $p2['name'] === 'Kundenportal 2', 'Speichern erhöht die Version');
try {
    $agA->speichern($p['id'], 1, $scrum, $adminA);
    pruefe(false, 'Veralteter Stand wird abgelehnt (kein Konflikt)');
} catch (AgilKonflikt $k) {
    pruefe($k->aktuell['version'] === 2 && $k->aktuell['geaendert_von'] === 'Admin agil-a', 'Veralteter Stand ergibt Konflikt mit aktuellem Stand');
}

// Prüfung der Daten
erwarteFehler(fn() => $agA->anlegen(['version' => 1, 'projekt' => ['name' => '', 'framework' => 'scrum']], $adminA), 'Projektnamen', 'Projekt ohne Namen abgelehnt');
erwarteFehler(fn() => $agA->anlegen(['version' => 1, 'projekt' => ['name' => 'X', 'framework' => 'wasserfall']], $adminA), 'Projekttyp', 'Unbekannter Typ abgelehnt');
erwarteFehler(fn() => $agA->anlegen(['projekt' => ['name' => 'X']], $adminA), 'kein gültiges', 'Fremdes Format abgelehnt');
erwarteFehler(fn() => $agA->anlegen(['version' => 1, 'projekt' => ['name' => 'X', 'framework' => 'kanban'], 'karten' => 'kaputt'], $adminA), 'karten', 'Fehlerhafte Liste abgelehnt');

// Mandantentrennung
pruefe($agB->laden($p['id']) === null && $agB->liste(null) === [], 'Org B sieht die agilen Projekte von Org A nicht');
try {
    $agB->speichern($p['id'], 2, $scrum, $adminB);
    pruefe(false, 'Org B kann Projekt von Org A nicht speichern (kein Fehler)');
} catch (EingabeFehler $ex) {
    pruefe(str_contains($ex->getMessage(), 'nicht mehr'), 'Org B kann Projekt von Org A nicht speichern');
}
erwarteFehler(fn() => $agB->archivieren($p['id'], true), 'nicht', 'Org B kann Projekt von Org A nicht archivieren');
erwarteFehler(fn() => $agB->loeschen($p['id']), 'nicht', 'Org B kann Projekt von Org A nicht löschen');
pruefe($agA->laden($p['id'])['version'] === 2, 'Projekt von Org A unverändert');

// Kanban, Archiv, Löschen
$k = $agA->anlegen(['version' => 1, 'projekt' => ['name' => 'Support', 'framework' => 'kanban'],
    'karten' => [['id' => 'k1', 'phase' => 'fertig'], ['id' => 'k2', 'phase' => 'in']]], $adminA);
pruefe($agA->liste(false)[0]['id'] === $k['id'] && $agA->liste(false)[0]['kennzahlen']['kartenOffen'] === 1, 'Kanban-Projekt zählt offene Karten');
$agA->archivieren($p['id'], true);
pruefe(count($agA->liste(false)) === 1 && count($agA->liste(true)) === 1 && count($agA->liste(null)) === 2, 'Archiv trennt laufende und abgeschlossene Projekte');
$agA->loeschen($p['id']);
pruefe($agA->laden($p['id']) === null && count($agA->liste(null)) === 1, 'Projekt gelöscht');

// Export der Organisation enthält die agilen Projekte entschlüsselt
$sql = (new OrgExport($pdo, $a))->sql('kbs_agil_projekte');
$sqlText = is_array($sql) ? implode("\n", array_map('strval', $sql)) : (string)$sql;
pruefe(str_contains($sqlText, 'Support') && !str_contains($sqlText, 'kbs1:'), 'Organisations-Export enthält agile Projekte im Klartext');
