<?php
// Vertriebs-Workflows: Chance verloren, Chance steht lange in derselben Phase, Dankesmail bei Gewinn
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-vertrieb');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$crm = new Crm($pdo, $org);
$heute = date('Y-m-d');
$de = fn(string $d) => date('d.m.Y', strtotime($d));
$kunde = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde Süd GmbH', 'email' => 'info@kunde-sued.test']);
$chance = fn(string $titel, string $phase) => $crm->speichern(null, ['titel' => $titel, 'kontakt_id' => $kunde, 'wert' => '8.000,00', 'phase' => $phase]);

pruefe(WorkflowKatalog::AUSLOESER['chance_verloren']['art'] === 'ereignis' && WorkflowKatalog::AUSLOESER['chance_phase_dauer']['art'] === 'zeit'
    && WorkflowKatalog::parameterName('chance_phase_dauer', 'tage') === 'Tage in der Phase', 'Katalog: Auslöser und Parameterbeschriftung');

// ---------- Chance verloren ----------
$vid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['chance_verloren'], $admin);
pruefe((int)$wd->nachId($vid)['aktiv'] === 0, 'Vorlage „verloren“ inaktiv');
$c1 = $chance('Wartungsvertrag', 'angebot');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'chance_verloren', $c1, $adminId) === 0, 'Inaktiv: kein Lauf');
$wd->aktivSetzen($vid, true, $admin);
$crm->setzePhase($c1, 'verloren', $adminId);
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'chance_verloren', $c1, $adminId) === 1 && WorkflowAusloeser::ereignis($pdo, $org, 'chance_verloren', $c1, $adminId) === 0, 'Aktiv: ein Lauf je Chance');
$lauf = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$vid' AND bezug_id = $c1")->fetchColumn();
$l = $eng->lauf($lauf);
pruefe(str_contains($l['schritte'][0]['vorschau'], 'Die Verkaufschance „Wartungsvertrag“ (Kunde Süd GmbH, 8.000,00 €) ist verloren.') && $l['schritte'][1]['typ'] === 'notiz_kontakt', 'Hinweis und Notiz-Schritt');
$eng->ausfuehren($lauf, $admin, 'Admin');
$l = $eng->lauf($lauf);
pruefe($l['status'] === 'erledigt' && $l['schritte'][1]['status'] === 'erledigt', 'Lauf erledigt: Notiz am Kontakt angelegt');

// ---------- Chance steht lange in derselben Phase ----------
$pid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['chance_phase_dauer'], $admin);
pruefe(($wd->nachId($pid)['parameter']['tage'] ?? null) === 30, 'Phase-Vorlage: 30 Tage');
$wd->aktivSetzen($pid, true, $admin);
$alt = $chance('Altes Angebot', 'angebot');
$frisch = $chance('Frisches Angebot', 'angebot');
$gewonnen = $chance('Schon gewonnen', 'gewonnen');
$altbestand = $chance('Altbestand', 'verhandlung');
$vor = fn(int $t) => date('Y-m-d H:i:s', strtotime("-$t days"));
$pdo->prepare('UPDATE kbs_crm_phasen SET zeitpunkt = ? WHERE chance_id IN (?, ?)')->execute([$vor(40), $alt, $gewonnen]);
$pdo->prepare('UPDATE kbs_crm_phasen SET zeitpunkt = ? WHERE chance_id = ?')->execute([$vor(10), $frisch]);
$pdo->prepare('DELETE FROM kbs_crm_phasen WHERE chance_id = ?')->execute([$altbestand]);
$pdo->prepare('UPDATE kbs_crm_chancen SET erstellt_am = ? WHERE id = ?')->execute([$vor(35), $altbestand]);
WorkflowAusloeser::zeit($pdo, $heute);
$an = fn(int $id) => $pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$pid' AND bezug_id = $id")->fetchAll(PDO::FETCH_COLUMN);
pruefe($an($alt) === ['p3:' . date('Y-m-d', strtotime('-40 days'))], 'Alte Chance in „Angebot“: ein Lauf mit Phase und Datum im Anlass');
pruefe($an($frisch) === [] && $an($gewonnen) === [] && $an($c1) === [], 'Frische, gewonnene und verlorene Chancen ohne Lauf');
pruefe($an($altbestand) === ['p4:' . date('Y-m-d', strtotime('-35 days'))], 'Altbestand ohne Protokoll: Anlegedatum zählt');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Zweiter Cron-Lauf ohne Dubletten');
$lid = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$pid' AND bezug_id = $alt")->fetchColumn();
$t = (string)$eng->lauf($lid)['schritte'][0]['vorschau'];
pruefe($t === 'Die Verkaufschance „Altes Angebot“ (Kunde Süd GmbH, 8.000,00 €) steht seit 40 Tagen auf „Angebot“. Bitte nachfassen oder die Phase aktualisieren.', 'Vorschau: ' . $t);
// Phase wechselt und bleibt wieder lange: neuer Lauf (anderer Anlass)
$crm->setzePhase($alt, 'verhandlung', $adminId);
$pdo->prepare("UPDATE kbs_crm_phasen SET zeitpunkt = ? WHERE chance_id = ? AND nach = 'verhandlung'")->execute([$vor(31), $alt]);
WorkflowAusloeser::zeit($pdo, $heute);
pruefe(count($an($alt)) === 2, 'Neue Phase, wieder lange: zweiter Lauf');

// ---------- Dankesmail ----------
$did = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['chance_gewonnen_dank'], $admin);
$wd->aktivSetzen($did, true, $admin);
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', $gewonnen, $adminId) === 1, 'Gewonnen: Lauf der Dankesmail');
$dl = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$did' AND bezug_id = $gewonnen")->fetchColumn();
$m = $eng->lauf($dl)['schritte'][0];
pruefe($m['typ'] === 'mail_senden' && $m['eingabe']['an'] === 'info@kunde-sued.test' 
    && str_contains($m['eingabe']['text'], 'Beauftragung („Schon gewonnen“)') && str_contains($m['eingabe']['text'], 'Kunde Süd GmbH') && !str_contains($m['eingabe']['text'], '{'), 'Dankesmail: Empfänger, Betreff und Text mit Titel und Firma');
