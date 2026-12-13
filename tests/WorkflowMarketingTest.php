<?php
// Marketing-Workflows: Antwort auf eine Kampagne (mit Schritt „Verkaufschance anlegen“), Auswertung nach X Tagen, Abmeldung
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-mkt');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$mk = new Marketing($pdo, $org);
$crm = new Crm($pdo, $org);
$heute = date('Y-m-d');

pruefe(isset(WorkflowKatalog::SCHRITTE['chance_anlegen']) && WorkflowKatalog::passt('chance_anlegen', WorkflowKatalog::AUSLOESER['marketing_antwort'])
    && !WorkflowKatalog::passt('chance_anlegen', WorkflowKatalog::AUSLOESER['marketing_auswertung']), 'Chance anlegen passt nur zu Empfänger-Auslösern');
pruefe(WorkflowKatalog::parameterName('marketing_auswertung', 'tage') === 'Tage nach Versand' && WorkflowKatalog::parameterName('personal_frist', 'tage') === 'Tage vorher', 'Parameter-Beschriftung je Auslöser');

// Kampagne mit drei Empfängern, alle gesendet
$kontakte = new Kontakte($pdo, $org);
$k1 = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Anna', 'nachname' => 'Beispiel', 'email' => 'anna@beispiel.test']);
$k2 = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Ben', 'nachname' => 'Muster', 'email' => 'ben@beispiel.test']);
$k3 = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Cora', 'nachname' => 'Probe', 'email' => 'cora@beispiel.test']);
$kid = $mk->kampagneSpeichern(null, ['name' => 'Frühjahrsaktion', 'tracking' => '1'], $adminId);
$mk->kontakteHinzufuegen($kid, [$k1, $k2, $k3]);
$emp = array_column($mk->empfaenger($kid), 'id', 'name');
$eAnna = (int)$emp['Anna Beispiel']; $eBen = (int)$emp['Ben Muster']; $eCora = (int)$emp['Cora Probe'];
$vor = date('Y-m-d H:i:s', strtotime('-8 days'));
$pdo->prepare("UPDATE kbs_mkt_empfaenger SET status = 'gesendet', gesendet_am = ? WHERE kampagne_id = ? AND id <> ?")->execute([$vor, $kid, $eCora]);
$pdo->prepare("UPDATE kbs_mkt_empfaenger SET status = 'fehler' WHERE id = ?")->execute([$eCora]);
$pdo->prepare("UPDATE kbs_mkt_kampagnen SET status = 'versendet', gesendet_am = ? WHERE id = ?")->execute([$vor, $kid]);
$pdo->prepare("UPDATE kbs_mkt_empfaenger SET geoeffnet_am = ? WHERE id = ?")->execute([$vor, $eBen]);

// ---------- Antwort erhalten ----------
$antw = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['marketing_antwort'], $admin);
pruefe((int)$wd->nachId($antw)['aktiv'] === 0 && WorkflowAusloeser::ereignis($pdo, $org, 'marketing_antwort', $eAnna, $adminId) === 0, 'Vorlage inaktiv: kein Lauf');
$wd->aktivSetzen($antw, true, $admin);
pruefe($mk->antwortErhalten($eAnna, $adminId) === true && $mk->antwortErhalten($eAnna, $adminId) === false, 'antwortErhalten meldet nur die erste Antwort');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'marketing_antwort', $eAnna, $adminId) === 1, 'Aktiv: ein Lauf je Empfänger');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'marketing_antwort', $eAnna, $adminId) === 0, 'Nicht zweimal');
$lauf = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$antw' AND bezug_id = $eAnna")->fetchColumn();
$l = $eng->lauf($lauf);
pruefe($l['bezug']['titel'] === 'Empfänger Anna Beispiel (Kampagne „Frühjahrsaktion“)' && (int)$l['bezug']['kontakt_id'] === $k1, 'Bezug: Titel und Kontakt');
pruefe(str_contains($l['schritte'][0]['vorschau'], 'Anna Beispiel hat auf die Kampagne „Frühjahrsaktion“ geantwortet'), 'Hinweistext mit Name und Kampagne');
$e = $l['schritte'][1]['eingabe'];
pruefe($l['schritte'][1]['typ'] === 'chance_anlegen' && $e['titel'] === 'Frühjahrsaktion – Anna Beispiel' && $e['wert'] === '' && $e['verantwortlich_id'] === '', 'Vorschlag der Chance: Kampagne – Name');

$roh = ['s2' => ['titel' => 'Anna: Angebot Frühjahr', 'wert' => '1.500,00', 'verantwortlich_id' => '']];
$eingaben = WorkflowEngine::eingabenAusFormular($l, $roh);
pruefe(($eingaben['s2']['titel'] ?? '') === 'Anna: Angebot Frühjahr', 'Eingaben aus dem Formular');
$eng->ausfuehren($lauf, $admin, 'Admin', $eingaben);
$l = $eng->lauf($lauf);
pruefe($l['status'] === 'erledigt' && $l['schritte'][1]['status'] === 'erledigt' && $l['schritte'][1]['verweis_typ'] === 'chance', 'Lauf erledigt, Chance als Verweis');
$c = $crm->nachId((int)$l['schritte'][1]['verweis_id']);
pruefe($c !== null && $c['titel'] === 'Anna: Angebot Frühjahr' && (int)$c['kontakt_id'] === $k1 && $c['phase'] === 'neu' && Geld::ausDb($c['wert']) === 150000 && (int)$c['verantwortlich_id'] === $adminId,
    'Chance: Titel, Kontakt, Phase, Wert, Verantwortlich = wer ausführt');

// Keine zweite Chance, wenn dieselbe Antwort erneut einen Lauf bekommt (anderer Anlass)
$def = $wd->nachId($antw);
$zweit = $eng->ausloesen($def, $eAnna, $adminId, 'nochmal');
$eng->ausfuehren((int)$zweit, $admin, 'Admin');
$l2 = $eng->lauf((int)$zweit);
pruefe($l2['schritte'][1]['status'] === 'erledigt' && (int)$l2['schritte'][1]['verweis_id'] === (int)$c['id'] && str_contains((string)$l2['schritte'][1]['meldung'], 'schon eine Verkaufschance')
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_crm_chancen WHERE org_id = $org")->fetchColumn() === 1, 'Keine zweite Chance zum selben Empfänger');

// Empfänger ohne Kontakt: Schritt scheitert mit Hinweis, es entsteht keine Chance
$pdo->prepare('UPDATE kbs_mkt_empfaenger SET kontakt_id = NULL WHERE id = ?')->execute([$eBen]);
$mk->antwortErhalten($eBen, $adminId);
WorkflowAusloeser::ereignis($pdo, $org, 'marketing_antwort', $eBen, $adminId);
$lb = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$antw' AND bezug_id = $eBen")->fetchColumn();
$eng->ausfuehren($lb, $admin, 'Admin');
$lbl = $eng->lauf($lb);
pruefe($lbl['schritte'][1]['status'] === 'fehler' && str_contains((string)$lbl['schritte'][1]['meldung'], 'kein Kontakt') && (int)$pdo->query("SELECT COUNT(*) FROM kbs_crm_chancen WHERE org_id = $org")->fetchColumn() === 1,
    'Ohne Kontakt keine Chance, klare Meldung');

// ---------- Auswertung ----------
// Anna meldet sich ab
Marketing::abmelden($pdo, (string)$pdo->query("SELECT token FROM kbs_mkt_empfaenger WHERE id = $eAnna")->fetchColumn());
$k = $mk->kampagne($kid);
$text = $mk->auswertung($k);
pruefe($text === '2 gesendet, 2 Antworten (100 %), 1 Abmeldung, 1 Versandfehler, 1 Öffnung (nur erste Öffnung)', 'Auswertung: ' . $text);
$pdo->prepare('UPDATE kbs_mkt_kampagnen SET tracking = 0 WHERE id = ?')->execute([$kid]);
pruefe(str_ends_with($mk->auswertung($mk->kampagne($kid)), 'Öffnungen werden nicht gezählt'), 'Ohne Tracking: Öffnungen nicht gezählt');

$aw = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['marketing_auswertung'], $admin);
pruefe(($wd->nachId($aw)['parameter']['tage'] ?? null) === 7, 'Auswertung: 7 Tage nach Versand');
$wd->aktivSetzen($aw, true, $admin);
WorkflowAusloeser::zeit($pdo, $heute);
$n = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$aw' AND bezug_typ = 'kampagne' AND bezug_id = $kid")->fetchColumn();
pruefe($n() === 1, 'Versendet vor 8 Tagen: ein Lauf');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0 && $n() === 1, 'Kein zweiter Lauf');
$la = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$aw'")->fetchColumn();
$v = (string)$eng->lauf($la)['schritte'][0]['vorschau'];
pruefe(str_contains($v, 'Auswertung der Kampagne „Frühjahrsaktion“ (versendet am ' . date('d.m.Y', strtotime($vor)) . '): 2 gesendet') && !str_contains($v, '{'), 'Vorschau mit Auswertung');
$kneu = $mk->kampagneSpeichern(null, ['name' => 'Zu frisch'], $adminId);
$kalt = $mk->kampagneSpeichern(null, ['name' => 'Uralt'], $adminId);
$pdo->prepare("UPDATE kbs_mkt_kampagnen SET status = 'versendet', gesendet_am = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', strtotime('-3 days')), $kneu]);
$pdo->prepare("UPDATE kbs_mkt_kampagnen SET status = 'versendet', gesendet_am = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', strtotime('-200 days')), $kalt]);
WorkflowAusloeser::zeit($pdo, $heute);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$aw'")->fetchColumn() === 1, 'Zu frische und uralte Kampagnen ohne Lauf');

// ---------- Abmeldung ----------
$ab = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['marketing_abmeldung'], $admin);
$wd->aktivSetzen($ab, true, $admin);
$kontaktC = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Dora', 'nachname' => 'Neu', 'email' => 'dora@beispiel.test']);
$kid2 = $mk->kampagneSpeichern(null, ['name' => 'Sommeraktion'], $adminId);
$mk->kontakteHinzufuegen($kid2, [$kontaktC]);
$eDora = (int)array_column($mk->empfaenger($kid2), 'id', 'name')['Dora Neu'];
$tokenD = (string)$pdo->query("SELECT token FROM kbs_mkt_empfaenger WHERE id = $eDora")->fetchColumn();
Marketing::abmelden($pdo, $tokenD);
$ld = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$ab' AND bezug_id = $eDora")->fetchColumn();
pruefe($ld > 0 && str_contains((string)$eng->lauf($ld)['schritte'][0]['vorschau'], 'Dora Neu hat sich von den Marketing-Mails (Kampagne „Sommeraktion“) abgemeldet'), 'Abmeldung: Lauf mit Name und Kampagne, ohne Benutzer');
Marketing::abmelden($pdo, $tokenD);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$ab' AND bezug_id = $eDora")->fetchColumn() === 1, 'Zweite Abmeldung: kein zweiter Lauf');
