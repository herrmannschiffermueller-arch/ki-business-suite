<?php
// Workflow „Chance gewonnen → Projekt anlegen“ (Schritt projekt_anlegen) und Auslöser „Kundenprojekt abgeschlossen“
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-projekt');
$ben = new Benutzer($pdo, $org);
$admin = $ben->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$kontakte = new Kontakte($pdo, $org);
$crm = new Crm($pdo, $org);
$proj = new Projekte($pdo, $org);
$kunde = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde Nord GmbH', 'email' => 'info@kunde-nord.test']);

pruefe(isset(WorkflowKatalog::SCHRITTE['projekt_anlegen']) && isset(WorkflowKatalog::AUSLOESER['projekt_abgeschlossen']), 'Schritt und Auslöser im Katalog');
pruefe(WorkflowKatalog::passt('projekt_anlegen', WorkflowKatalog::AUSLOESER['chance_gewonnen']) && !WorkflowKatalog::passt('projekt_anlegen', WorkflowKatalog::AUSLOESER['rechnung_bezahlt']),
    'Projekt anlegen passt nur zu Auslösern mit Verkaufschance');

// ---------- Projekt aus der Chance ----------
$chanceId = $crm->speichern(null, ['titel' => 'Webshop Relaunch', 'kontakt_id' => $kunde, 'wert' => '12.500,00', 'phase' => 'gewonnen', 'projektstart_am' => '2027-02-01']);
$defId = $wd->speichern(null, ['name' => 'Projekt', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [['typ' => 'projekt_anlegen']]], $admin);
$d = $wd->nachId($defId);
$lauf = $eng->ausloesen($d, $chanceId, $adminId);
$l = $eng->lauf((int)$lauf);
$e = $l['schritte'][0]['eingabe'];
pruefe($e['name'] === 'Webshop Relaunch' && $e['budget'] === '12.500,00' && $e['start'] === '2027-02-01' && $e['leitung_id'] === '', 'Vorschlag aus Titel, Wert und Projektstart der Chance');

// Eingaben aus der Laufansicht ändern: Name und Budget
$roh = ['s1' => ['name' => 'Relaunch Shop', 'budget' => '10.000,00', 'start' => '2027-03-01', 'leitung_id' => '']];
$eingaben = WorkflowEngine::eingabenAusFormular($l, $roh);
pruefe(isset($eingaben['s1']['name']) && $eingaben['s1']['name'] === 'Relaunch Shop', 'Eingaben des Projekts aus dem Formular');
$eng->ausfuehren((int)$lauf, $admin, 'Admin', $eingaben);
$l = $eng->lauf((int)$lauf);
pruefe($l['status'] === 'erledigt' && $l['schritte'][0]['verweis_typ'] === 'projekt', 'Lauf erledigt mit Verweis auf das Projekt');
$p = $proj->nachId((int)$l['schritte'][0]['verweis_id']);
pruefe($p['name'] === 'Relaunch Shop' && (int)$p['kontakt_id'] === $kunde && $p['projektart'] === 'kunde' && $p['status'] === 'geplant' && $p['phase'] === 'initiierung'
    && (int)$p['leitung_id'] === $adminId && $p['start'] === '2027-03-01' && Geld::ausDb($p['budget']) === 1000000, 'Projekt mit geänderten Angaben, Kontakt der Chance und Leitung = wer ausführt');

// ---------- Kein zweites Projekt zur selben Chance ----------
$zweite = $wd->speichern(null, ['name' => 'Projekt 2', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [['typ' => 'projekt_anlegen']]], $admin);
$lauf2 = $eng->ausloesen($wd->nachId($zweite), $chanceId, $adminId);
$eng->ausfuehren((int)$lauf2, $admin, 'Admin', WorkflowEngine::eingabenAusFormular($eng->lauf((int)$lauf2), ['s1' => ['name' => 'Doppelt', 'budget' => '', 'start' => '', 'leitung_id' => '']]));
$l2 = $eng->lauf((int)$lauf2);
pruefe($l2['status'] === 'erledigt' && (int)$l2['schritte'][0]['verweis_id'] === (int)$p['id'] && str_contains((string)$l2['schritte'][0]['meldung'], 'schon ein Projekt')
    && count(array_filter($proj->liste(), fn($x) => $x['name'] === 'Doppelt')) === 0, 'Hat die Chance schon ein Projekt, entsteht kein zweites');

// ---------- Fehlerfälle ----------
$chance2 = $crm->speichern(null, ['titel' => 'Zweite Chance', 'kontakt_id' => $kunde, 'wert' => '100,00', 'phase' => 'gewonnen']);
$lauf3 = $eng->ausloesen($d, $chance2, $adminId);
$eng->ausfuehren((int)$lauf3, $admin, 'Admin', WorkflowEngine::eingabenAusFormular($eng->lauf((int)$lauf3), ['s1' => ['name' => '', 'budget' => '', 'start' => '', 'leitung_id' => '']]));
$l3 = $eng->lauf((int)$lauf3);
pruefe($l3['status'] === 'fehler' && $l3['schritte'][0]['status'] === 'fehler', 'Leerer Projektname: Schritt scheitert, Lauf auf „Fehler“');
$eng->ausfuehren((int)$lauf3, $admin, 'Admin', WorkflowEngine::eingabenAusFormular($eng->lauf((int)$lauf3), ['s1' => ['name' => 'Zweites Projekt', 'budget' => '', 'start' => '', 'leitung_id' => '']]));
pruefe($eng->lauf((int)$lauf3)['status'] === 'erledigt', 'Erneut versuchen mit Namen gelingt');
try {
    WorkflowEngine::eingabenAusFormular($eng->lauf($eng->ausloesen($d, $crm->speichern(null, ['titel' => 'Dritte', 'kontakt_id' => $kunde, 'wert' => '1,00', 'phase' => 'gewonnen']), $adminId)), []);
    pruefe(false, 'Ohne Angaben zum Projekt wird nicht ausgeführt');
} catch (EingabeFehler) {
    pruefe(true, 'Ohne Angaben zum Projekt wird nicht ausgeführt');
}

// ---------- Auslöser „Kundenprojekt abgeschlossen“ ----------
$mailDef = $wd->speichern(null, ['name' => 'Abschluss', 'bereich' => 'projekte', 'ausloeser' => 'projekt_abgeschlossen',
    'schritte' => [['typ' => 'mail_senden', 'betreff' => 'Abschluss {name}', 'text' => 'Projekt {name} für {kontakt} endet {ende}.']]], $admin);
$wd->aktivSetzen($mailDef, true, $admin);
$projektId = $proj->speichern(null, ['name' => 'Beratung', 'kontakt_id' => $kunde, 'projektart' => 'kunde', 'status' => 'aktiv', 'ende' => '2027-06-30']);
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'projekt_abgeschlossen', $projektId, $adminId) === 1, 'Ereignis legt einen Lauf an');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'projekt_abgeschlossen', $projektId, $adminId) === 0, 'Je Projekt höchstens ein Lauf');
$l = $eng->lauf((int)$pdo->query("SELECT MAX(id) FROM kbs_workflow_laeufe WHERE org_id = $org")->fetchColumn());
$m = $l['schritte'][0]['eingabe'];
pruefe($l['bezug_typ'] === 'projekt' && $m['an'] === 'info@kunde-nord.test' && $m['betreff'] === 'Abschluss Beratung' && $m['text'] === 'Projekt Beratung für Kunde Nord GmbH endet 30.06.2027.',
    'Mailvorschlag mit Kontakt des Projekts und eingesetzten Platzhaltern');
pruefe(str_contains($l['bezug']['link'], 'projekte/ansehen.php'), 'Bezug verlinkt auf das Projekt');
