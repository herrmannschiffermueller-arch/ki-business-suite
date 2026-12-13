<?php
// Eigene Workflows – Anlass: ein neuer Termin ergibt genau einen weiteren Lauf; Nachrüstung eines Bestands
$pdo = Db::get();

[$org, $adminId] = testOrg($pdo, 'wan', 'euer');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$chId = (new Crm($pdo, $org))->speichern(null, ['titel' => 'Anlass-Chance', 'phase' => 'gewonnen', 'wert' => '100,00']);
$defId = $wd->speichern(null, ['name' => 'Anlass', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [['typ' => 'hinweis', 'text' => 'Hinweis']]], $admin);
$d = $wd->nachId($defId);
$e = new WorkflowEngine($pdo, $org);

$a = $e->ausloesen($d, $chId, null);
pruefe($a !== null && $e->ausloesen($d, $chId, null) === null, 'Leerer Anlass: nur ein Lauf');
$b = $e->ausloesen($d, $chId, null, '2026-12-10');
pruefe($b !== null && $e->ausloesen($d, $chId, null, '2026-12-10') === null, 'Neuer Anlass: genau ein weiterer Lauf');

// Bestand nachstellen: Läufe mit Anlass löschen, alten Schlüssel ohne Spalte herstellen
$pdo->exec("DELETE FROM kbs_workflow_laeufe WHERE anlass <> ''");
$pdo->exec('ALTER TABLE kbs_workflow_laeufe DROP INDEX uq_kbs_workflow_bezug, ADD UNIQUE KEY uq_kbs_workflow_bezug (org_id, workflow, bezug_typ, bezug_id), DROP COLUMN anlass');
Db::nachruesten($pdo);
Db::nachruesten($pdo);
$spalten = $pdo->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_workflow_laeufe' AND INDEX_NAME = 'uq_kbs_workflow_bezug'")->fetchColumn();
pruefe($spalten === 'org_id,workflow,bezug_typ,bezug_id,anlass', 'Nachrüstung: Schlüssel enthält den Anlass, zweimal ausführbar');
pruefe($e->lauf($a) !== null && $e->ausloesen($d, $chId, null) === null, 'Nachrüstung: alter Lauf bleibt, kein Duplikat');

// ---------- Cron: für schon vorhandene Läufe wird gar kein Anlegen mehr versucht ----------
$pr = new Projekte($pdo, $org);
$pId = $pr->speichern(null, ['name' => 'Cron', 'status' => 'aktiv']);
$aufgabe = fn() => $pr->aufgabeSpeichern(null, ['projekt_id' => $pId, 'titel' => 'Alt', 'faellig_am' => date('Y-m-d', strtotime('-1 day'))]);
$aufgabe();
$cronDef = $wd->speichern(null, ['name' => 'Cron', 'bereich' => 'projekte', 'ausloeser' => 'aufgabe_ueberfaellig', 'schritte' => [['typ' => 'hinweis', 'text' => 'Hinweis']]], $admin);
$wd->aktivSetzen($cronDef, true, $admin);
$zaehle = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE workflow = 'def_$cronDef'")->fetchColumn();
WorkflowAusloeser::zeit($pdo);
// Der Auslöser im Datenbankserver meldet jeden Anlegeversuch für diese Definition, auch einen, der am Duplikat scheitern würde
$pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_versuch');
$pdo->exec("CREATE TRIGGER kbs_wf_test_versuch BEFORE INSERT ON kbs_workflow_laeufe FOR EACH ROW IF NEW.workflow = 'def_{$cronDef}' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Anlegeversuch'; END IF");
$erg = WorkflowAusloeser::zeit($pdo);
pruefe($zaehle() === 1 && $erg['fehler'] === 0, 'Cron: kein Anlegeversuch für schon vorhandene Läufe');
$aufgabe();
$erg = WorkflowAusloeser::zeit($pdo);
pruefe($erg['fehler'] === 1, 'Cron: für einen neuen Datensatz wird weiterhin angelegt');
$pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_versuch');
$wd->aktivSetzen($cronDef, false, $admin); // der Cron läuft über alle Organisationen – spätere Tests nicht stören
