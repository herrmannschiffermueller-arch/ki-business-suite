<?php
// Workflow-Vorlagen: je Organisation einmal, inaktiv, nur bei freigeschalteter App, nie wieder nach dem Löschen
$pdo = Db::get();
[$org] = testOrg($pdo, 'wf-vorlage');
[$ohne] = testOrg($pdo, 'wf-vorlage-ohne');
$admin = ['rolle' => 'admin'];
// Vor dem ersten Nachrüsten: ohne die Apps Bestellungen und Verträge
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = 'bestellungen,vertraege' WHERE id = ?")->execute([$ohne]);

pruefe(count(WorkflowVorlagen::VORLAGEN) === 38, 'Achtunddreißig Vorlagen im Katalog');
// Jede Vorlage besteht die volle Prüfung der Definitionen (Auslöser, Schritte, Platzhalter)
$def = new WorkflowDefinitionen($pdo, $org);
foreach (WorkflowVorlagen::VORLAGEN as $schluessel => $vorlage) {
    try {
        $def->pruefen($vorlage);
        pruefe(true, "Vorlage $schluessel besteht die Prüfung");
    } catch (EingabeFehler $e) {
        pruefe(false, "Vorlage $schluessel besteht die Prüfung: " . $e->getMessage());
    }
}

// ---------- Anlegen ----------
$neu = WorkflowVorlagen::nachlegen($pdo, $org);
pruefe(count($neu) === 38, 'Alle achtunddreißig Vorlagen angelegt');
$liste = $def->liste();
pruefe(count($liste) === 38, 'Achtunddreißig Definitionen in der Organisation');
pruefe(array_sum(array_column($liste, 'aktiv')) === 0, 'Alle Kopien sind inaktiv');
$roh = Db::verbinden(TEST_DB_NAME);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
pruefe(str_starts_with((string)$roh->query("SELECT `name` FROM kbs_workflow_definitionen WHERE org_id = $org LIMIT 1")->fetchColumn(), Tresor::PRAEFIX), 'Name der Kopie verschlüsselt');
$mails = array_filter($liste, fn($d) => $d['schritte'][0]['typ'] === 'mail_senden');
pruefe(count($mails) === 6 && count(array_filter($liste, fn($d) => $d['schritte'][0]['typ'] === 'mail_entwurf')) === 0, 'Sechs Vorlagen mit „E-Mail senden“, keine mit Entwurf');
$skonto = array_values(array_filter($liste, fn($d) => $d['ausloeser'] === 'skonto_frist'))[0];
pruefe($skonto['parameter'] === ['tage' => 2], 'Skonto-Vorlage mit Parameter 2 Tage');

// ---------- Zweimal nachlegen: nichts doppelt ----------
pruefe(WorkflowVorlagen::nachlegen($pdo, $org) === [] && count($def->liste()) === 38, 'Zweites Nachlegen ändert nichts');
Db::nachruesten($pdo);
pruefe(count($def->liste()) === 38, 'Nachrüsten legt nichts doppelt an');

// ---------- Anpassungen bleiben, Löschen ist endgültig ----------
$id = (int)$skonto['id'];
$def->speichern($id, ['name' => 'Mein Skonto', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'skonto_frist', 'parameter' => ['tage' => 5],
    'schritte' => [['typ' => 'hinweis', 'text' => 'Eigener Text {nummer}']]], $admin);
$def->aktivSetzen($id, true, $admin);
WorkflowVorlagen::nachlegen($pdo, $org);
$k = $def->nachId($id);
pruefe($k['aktiv'] == 1 && $k['schritte'][0]['text'] === 'Eigener Text {nummer}' && $k['parameter'] === ['tage' => 5], 'Angepasste und eingeschaltete Kopie bleibt unverändert');
$def->loeschen($id, $admin);
WorkflowVorlagen::nachlegen($pdo, $org);
Db::nachruesten($pdo);
pruefe(count($def->liste()) === 37 && $def->nachId($id) === null, 'Gelöschte Vorlage kommt nicht wieder');

// ---------- Nur bei freigeschalteter App, später nachgelegt ----------
$schl = array_column((new WorkflowDefinitionen($pdo, $ohne))->liste(), 'ausloeser');
pruefe(count($schl) === 35 && !in_array('bestellung_freigegeben', $schl, true) && !in_array('bestellung_lieferverzug', $schl, true) && !in_array('vertrag_kuendigungsfrist', $schl, true), 'Ohne die Apps Bestellungen und Verträge fehlen deren Vorlagen');
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = '' WHERE id = ?")->execute([$ohne]);
$neu = WorkflowVorlagen::nachlegen($pdo, $ohne);
pruefe(sort($neu) && $neu === ['bestellung_freigegeben', 'bestellung_lieferverzug', 'vertrag_kuendigungsfrist'], 'Später freigeschaltete Apps bekommen ihre Vorlage nachgelegt');
pruefe(count((new WorkflowDefinitionen($pdo, $ohne))->liste()) === 38, 'Danach sind alle achtunddreißig da');

// ---------- Mandantentrennung ----------
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_definitionen WHERE org_id = $org")->fetchColumn() === 37, 'Kopien gehören je Organisation');
$pdo->prepare('DELETE FROM kbs_organisationen WHERE id = ?')->execute([$ohne]);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_vorlagen_vergeben WHERE org_id = $ohne")->fetchColumn() === 0, 'Löschen der Organisation löscht die Vergeben-Liste');
