<?php
// Projekt-Auslöser „Projektende rückt näher“ und „Projektampel auf Rot“ sowie die Vorlagen für überfällige Aufgaben und Meilensteine
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-projekte2');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$proj = new Projekte($pdo, $org);
$heute = date('Y-m-d');
$tag = fn(int $n) => date('Y-m-d', strtotime("$heute {$n} days"));
$de = fn(string $d) => date('d.m.Y', strtotime($d));
$neu = fn(string $name, array $d = []) => $proj->speichern(null, $d + ['name' => $name, 'projektart' => 'intern', 'status' => 'aktiv', 'phase' => 'durchfuehrung', 'prioritaet' => 'mittel',
    'budget' => '1000', 'stundensatz' => '0', 'ampel_gesamt' => 'gruen', 'ampel_termine' => 'gruen', 'ampel_kosten' => 'gruen', 'ampel_qualitaet' => 'gruen']);

pruefe(WorkflowKatalog::AUSLOESER['projekt_ende_naht']['art'] === 'zeit' && WorkflowKatalog::AUSLOESER['projekt_ampel_rot']['art'] === 'ereignis'
    && isset(WorkflowKatalog::platzhalter('projekt')['{ampel}']), 'Katalog: Auslöser und Platzhalter {ampel}');
foreach (['projekt_ende_naht', 'projekt_ampel_rot', 'aufgabe_ueberfaellig', 'meilenstein_ueberfaellig'] as $v) {
    $id = $wd->speichern(null, WorkflowVorlagen::VORLAGEN[$v], $admin);
    pruefe((int)$wd->nachId($id)['aktiv'] === 0, "Vorlage $v ist inaktiv und gültig");
    $wd->loeschen($id, $admin);
}

// ---------- Projektende rückt näher ----------
$eid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['projekt_ende_naht'], $admin);
pruefe(($wd->nachId($eid)['parameter']['tage'] ?? null) === 14, 'Ende-Vorlage: 14 Tage');
$wd->aktivSetzen($eid, true, $admin);
$bald = $neu('Bald fertig', ['ende' => $tag(10)]);
$spaet = $neu('Noch lange', ['ende' => $tag(20)]);
$vorbei = $neu('Schon vorbei', ['ende' => $tag(-1)]);
$geplant = $neu('Geplant', ['ende' => $tag(5), 'status' => 'geplant']);
$ohne = $neu('Ohne Ende');
$fertig = $neu('Fertig', ['ende' => $tag(3), 'status' => 'abgeschlossen']);
WorkflowAusloeser::zeit($pdo, $heute);
$an = fn(int $id, string $def) => $pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $id")->fetchAll(PDO::FETCH_COLUMN);
pruefe($an($bald, (string)$eid) === [$tag(10)], 'Aktives Projekt mit Ende in 10 Tagen: ein Lauf, Anlass = Enddatum');
pruefe($an($spaet, (string)$eid) === [] && $an($vorbei, (string)$eid) === [] && $an($geplant, (string)$eid) === [] && $an($ohne, (string)$eid) === [] && $an($fertig, (string)$eid) === [],
    'Zu spät, vorbei, geplant, ohne Ende und abgeschlossen: kein Lauf');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Zweiter Cron-Lauf ohne Dubletten');
$lid = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$eid' AND bezug_id = $bald")->fetchColumn();
pruefe(str_starts_with((string)$eng->lauf($lid)['schritte'][0]['vorschau'], 'Das Projekt „Bald fertig“ endet am ' . $de($tag(10)) . '.'), 'Vorschau mit Projekt und Enddatum');
$proj->speichern($bald, ['name' => 'Bald fertig', 'projektart' => 'intern', 'status' => 'aktiv', 'phase' => 'durchfuehrung', 'prioritaet' => 'mittel', 'budget' => '1000', 'stundensatz' => '0', 'ende' => $tag(12)]);
WorkflowAusloeser::zeit($pdo, $heute);
pruefe(count($an($bald, (string)$eid)) === 2, 'Verschobenes Ende: neuer Lauf');

// ---------- Projektampel auf Rot ----------
$rid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['projekt_ampel_rot'], $admin);
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'projekt_ampel_rot', $bald, $adminId, 'k:' . $heute) === 0, 'Inaktiv: kein Lauf');
$wd->aktivSetzen($rid, true, $admin);
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'projekt_ampel_rot', $bald, $adminId, 'k:' . $heute) === 1
    && WorkflowAusloeser::ereignis($pdo, $org, 'projekt_ampel_rot', $bald, $adminId, 'k:' . $heute) === 0
    && WorkflowAusloeser::ereignis($pdo, $org, 'projekt_ampel_rot', $bald, $adminId, 't:' . $heute) === 1, 'Je Projekt, Ampel und Tag ein Lauf');
$rl = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$rid' AND anlass = 'k:$heute'")->fetchColumn();
pruefe($eng->lauf($rl)['schritte'][0]['vorschau'] === 'Die Ampel „Kosten“ des Projekts „Bald fertig“ steht auf Rot. Bitte die Ursache klären, Gegenmaßnahmen festlegen und im Projekt festhalten.', 'Vorschau nennt die Ampel');

// Nur neu auf Rot gesetzte Ampeln lösen aus
pruefe(ampelnNeuRot([], ['ampel_kosten' => 'rot', 'ampel_gesamt' => 'gelb']) === ['k'], 'Neues Projekt mit roter Kostenampel: k');
pruefe(ampelnNeuRot(['ampel_kosten' => 'gelb', 'ampel_termine' => 'rot'], ['ampel_kosten' => 'rot', 'ampel_termine' => 'rot', 'ampel_qualitaet' => 'rot', 'ampel_gesamt' => 'rot']) === ['g', 'k', 'q'],
    'Schon rote Ampeln lösen nicht erneut aus');
pruefe(ampelnNeuRot(['ampel_kosten' => 'rot'], ['ampel_kosten' => 'gruen']) === [], 'Rot zu Grün: nichts');

// ---------- Aufgabe und Meilenstein ----------
$aid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['aufgabe_ueberfaellig'], $admin);
$wd->aktivSetzen($aid, true, $admin);
$auf = $proj->aufgabeSpeichern(null, ['projekt_id' => $bald, 'titel' => 'Konzept prüfen', 'faellig_am' => $tag(-3), 'status' => 'offen', 'prioritaet' => 'normal']);
WorkflowAusloeser::zeit($pdo, $heute);
$al = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$aid'")->fetchColumn();
$t = (string)$eng->lauf($al)['schritte'][0]['vorschau'];
pruefe(str_contains($t, 'Die Aufgabe „Konzept prüfen“ im Projekt „Bald fertig“') && str_contains($t, 'war am ' . $de($tag(-3)) . ' fällig') && !str_contains($t, '{'), 'Aufgabe überfällig: Vorschau');

$mid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['meilenstein_ueberfaellig'], $admin);
$wd->aktivSetzen($mid, true, $admin);
(new ProjektPlanung($pdo, $org))->meilensteinSpeichern($bald, null, ['titel' => 'Prototyp', 'plan_datum' => $tag(-2), 'status' => 'offen']);
WorkflowAusloeser::zeit($pdo, $heute);
$ml = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$mid'")->fetchColumn();
pruefe((string)$eng->lauf($ml)['schritte'][0]['vorschau'] === 'Der Meilenstein „Prototyp“ im Projekt „Bald fertig“ war für den ' . $de($tag(-2)) . ' geplant und ist noch nicht erreicht. Bitte den Plantermin neu festlegen und die Ampel „Termine“ des Projekts prüfen.', 'Meilenstein überfällig: Vorschau');
