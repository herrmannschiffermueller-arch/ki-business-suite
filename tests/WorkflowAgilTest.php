<?php
// Agile Projekte: Auslöser „Sprintende rückt näher“, „Sprint überfällig“, „Agiles Projekt ruht“ und ihre Vorlagen
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-agil');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$agil = new AgilProjekte($pdo, $org);
$heute = date('Y-m-d');
$tag = fn(int $n) => date('Y-m-d', strtotime("$heute {$n} days"));
$de = fn(string $d) => date('d.m.Y', strtotime($d));

// ---------- Sprintende rechnen ----------
pruefe(AgilProjekte::sprintEnde('2026-12-07', 10) === '2026-12-21', 'Montag + 10 Arbeitstage = übernächster Montag');
pruefe(AgilProjekte::sprintEnde('2026-12-11', 1) === '2026-12-14' && AgilProjekte::sprintEnde('2026-12-12', 1) === '2026-12-14', 'Wochenenden zählen nicht');
pruefe(AgilProjekte::sprintEnde('2026-12-07', 0) === '2026-12-07' && AgilProjekte::sprintEnde('kaputt', 5) === '' && AgilProjekte::sprintEnde('2026-12-07', -1) === '', 'Dauer 0 und unbrauchbare Angaben');

$sprint = fn(string $start, int $dauer, string $status = 'aktiv', int $nr = 1) => ['id' => 'sp' . $nr, 'nr' => $nr, 'ziel' => 'Checkout fertig', 'dauer' => $dauer, 'start' => $start, 'status' => $status];
$stories = fn(string $sp = 'sp1') => [['id' => 's1', 'status' => 'sprint', 'sprintId' => $sp], ['id' => 's2', 'status' => 'fertig', 'sprintId' => $sp],
    ['id' => 's3', 'status' => 'sprint', 'sprintId' => $sp], ['id' => 's4', 'status' => 'backlog', 'sprintId' => null]];
$neu = fn(string $name, array $sprints, string $typ = 'scrum') => (int)$agil->anlegen(['version' => 1, 'projekt' => ['name' => $name, 'framework' => $typ, 'sprintDauer' => 10],
    'sprints' => $sprints, 'stories' => $stories(), 'karten' => [], 'personen' => []], $adminId)['id'];
$s = AgilProjekte::sprintAus(['sprints' => [$sprint('2026-12-07', 10)], 'stories' => $stories()]);
pruefe($s !== null && $s['nr'] === 1 && $s['ende'] === '2026-12-21' && $s['offen'] === 2 && $s['ziel'] === 'Checkout fertig', 'sprintAus: Nummer, Ende, offene Stories (2 von 3 im Sprint)');
pruefe(AgilProjekte::sprintAus(['sprints' => [$sprint('2026-12-07', 10, 'abgeschlossen')]]) === null, 'Ohne aktiven Sprint kein Ergebnis');

// ---------- Sprintende rückt näher ----------
$eid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['agil_sprint_ende'], $admin);
pruefe((int)$wd->nachId($eid)['aktiv'] === 0 && ($wd->nachId($eid)['parameter']['tage'] ?? null) === 2, 'Vorlage Sprintende: inaktiv, 2 Tage');
$wd->speichern($eid, ['name' => 'Sprintende', 'bereich' => 'agil', 'ausloeser' => 'agil_sprint_ende', 'parameter' => ['tage' => 10],
    'schritte' => WorkflowVorlagen::VORLAGEN['agil_sprint_ende']['schritte']], $admin);
$wd->aktivSetzen($eid, true, $admin);
$bald = $neu('Shop Scrum', [$sprint($heute, 5)]);                // Ende in etwa einer Woche
$weit = $neu('Shop Spät', [$sprint($heute, 25)]);                // Ende in über einem Monat
$alt = $neu('Shop Alt', [$sprint($tag(-40), 5)]);                // Ende lange vorbei
$kanban = $neu('Kanban Board', [], 'kanban');
$geschlossen = $neu('Fertig', [$sprint($heute, 5, 'abgeschlossen')]);
WorkflowAusloeser::zeit($pdo, $heute);
$an = fn(int $id, int $def) => $pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $id")->fetchAll(PDO::FETCH_COLUMN);
pruefe($an($bald, $eid) === ['s1'], 'Sprint endet in der Frist: ein Lauf, Anlass s1');
pruefe($an($weit, $eid) === [] && $an($alt, $eid) === [] && $an($kanban, $eid) === [] && $an($geschlossen, $eid) === [], 'Zu weit weg, schon vorbei, Kanban, abgeschlossen: kein Lauf');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Zweiter Cron-Lauf ohne Dubletten');
$ende = AgilProjekte::sprintEnde($heute, 5);
$l = $eng->lauf((int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$eid' AND bezug_id = $bald")->fetchColumn());
pruefe($l['bezug']['titel'] === 'Agiles Projekt „Shop Scrum“, Sprint 1'
    && $l['schritte'][0]['vorschau'] === "Der Sprint 1 im Projekt Shop Scrum endet am " . $de($ende) . ". Ziel: Checkout fertig. Noch 2 Stories offen. Bitte Review und Retrospektive einplanen.", 'Vorschau mit Projekt, Ende, Ziel und offenen Stories');
pruefe(str_ends_with($l['bezug']['link'], '/projekte/agil/index.php#p=' . $bald), 'Link öffnet das Projekt');

// ---------- Sprint überfällig ----------
$uid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['agil_sprint_ueberfaellig'], $admin);
pruefe(($wd->nachId($uid)['parameter']['tage'] ?? null) === 1 && WorkflowKatalog::parameterName('agil_sprint_ueberfaellig', 'tage') === 'Tage nach Sprintende', 'Vorlage überfällig: 1 Tag');
$wd->aktivSetzen($uid, true, $admin);
WorkflowAusloeser::zeit($pdo, $heute);
pruefe($an($alt, $uid) === ['s1'] && $an($bald, $uid) === [] && $an($weit, $uid) === [] && $an($kanban, $uid) === [] && $an($geschlossen, $uid) === [], 'Nur der überfällige aktive Sprint löst aus');
$l = $eng->lauf((int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$uid'")->fetchColumn());
pruefe(str_contains((string)$l['schritte'][0]['vorschau'], 'Der Sprint 1 im Projekt Shop Alt war bis ' . $de(AgilProjekte::sprintEnde($tag(-40), 5)) . ' geplant und läuft noch (2 Stories offen).'), 'Vorschau überfällig');

// ---------- Agiles Projekt ruht ----------
$rid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['agil_ruht'], $admin);
pruefe(($wd->nachId($rid)['parameter']['tage'] ?? null) === 30 && WorkflowKatalog::parameterName('agil_ruht', 'tage') === 'Tage ohne Änderung', 'Vorlage ruht: 30 Tage');
$wd->aktivSetzen($rid, true, $admin);
$vor = fn(int $t) => date('Y-m-d H:i:s', strtotime("-$t days"));
$pdo->prepare('UPDATE kbs_agil_projekte SET geaendert_am = ? WHERE id = ?')->execute([$vor(45), $kanban]);
$pdo->prepare('UPDATE kbs_agil_projekte SET geaendert_am = ? WHERE id = ?')->execute([$vor(45), $geschlossen]);
$pdo->prepare('UPDATE kbs_agil_projekte SET archiviert = 1 WHERE id = ?')->execute([$geschlossen]);
WorkflowAusloeser::zeit($pdo, $heute);
pruefe($an($kanban, $rid) === [date('Y-m-d', strtotime('-45 days'))] && $an($bald, $rid) === [] && $an($geschlossen, $rid) === [], 'Altes Projekt: Lauf mit Datum; frisches und archiviertes ohne Lauf');
$l = $eng->lauf((int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$rid'")->fetchColumn());
pruefe($l['schritte'][0]['vorschau'] === 'Das agile Projekt Kanban Board wurde seit 45 Tagen nicht mehr geändert (zuletzt am ' . $de(date('Y-m-d', strtotime('-45 days'))) . '). Bitte klären, ob es noch läuft. Wenn nicht, bitte archivieren.', 'Vorschau ruht');
// Zwischendurch geändert und wieder lange ruhend: neuer Lauf
$pdo->prepare('UPDATE kbs_agil_projekte SET geaendert_am = ? WHERE id = ?')->execute([$vor(32), $kanban]);
WorkflowAusloeser::zeit($pdo, $heute);
pruefe(count($an($kanban, $rid)) === 2, 'Erneut ruhend nach einer Änderung: zweiter Lauf');
// Beschädigtes Dokument bricht den Cron nicht ab
$pdo->prepare('UPDATE kbs_agil_projekte SET `daten` = ? WHERE id = ?')->execute([Tresor::zu($org, 'kein json'), $weit]);
pruefe(is_array(WorkflowAusloeser::zeit($pdo, $heute)), 'Beschädigtes Dokument: Cron läuft weiter');
