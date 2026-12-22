<?php
// Eigene Auslöser (Start per Knopf) und frei wählbarer Bereich der eigenen Workflows
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wm-a');
[$orgB, $adminBId] = testOrg($pdo, 'wm-b');
$orgs = new Organisationen($pdo);
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = 'marketing' WHERE id = ?")->execute([$org]);
$ben = new Benutzer($pdo, $org);
$admin = $ben->nachId($adminId);
$mitglied = $ben->nachId($ben->einladen(['name' => 'Mia Mitglied', 'email' => 'mia@wm.test', 'benutzername' => 'mia-wm'], 'mitglied', $orgs->nachId($org), 'u', fn() => null));
$wd = new WorkflowDefinitionen($pdo, $org);
$manuell = ['name' => 'Eingangsrechnung hochladen und verbuchen', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'manuell',
    'parameter' => ['name' => '  Neue Eingangsrechnung liegt vor  '], 'schritte' => [['typ' => 'hinweis', 'text' => '{ausloeser}, Start {lauf} am {datum}']]];

// ---------- Bereich frei wählbar ----------
$ereignis = ['name' => 'Chance', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'chance_gewonnen', 'schritte' => [['typ' => 'hinweis', 'text' => '{titel}']]];
pruefe($wd->pruefen($ereignis)['bereich'] === 'eingangsrechnungen', 'Jede freigeschaltete App ist als Bereich wählbar');
erwarteFehler(fn() => $wd->pruefen(['bereich' => 'marketing'] + $ereignis), 'Bereich', 'Abgeschaltete App ist kein Bereich');
erwarteFehler(fn() => $wd->pruefen(['bereich' => 'gibtsnicht'] + $ereignis), 'Bereich', 'Unbekannter Bereich abgelehnt');
$gruppen = WorkflowDefinitionen::bereichGruppen($orgs->nachId($org));
pruefe(array_keys($gruppen) === ['Kontakte', 'Finanzen', 'Einkauf', 'Vertrieb', 'Arbeit', 'Wissen', 'Controlling'] && $gruppen['Vertrieb']['crm'] === 'CRM' && $gruppen['Einkauf']['eingangsrechnungen'] === 'Eingangsrechnungen'
    && !isset($gruppen['Vertrieb']['marketing']), 'Bereiche nach Kategorien gruppiert, nur freigeschaltete Apps');

// ---------- Eigener Auslöser ----------
$id = $wd->speichern(null, $manuell, $admin);
$d = $wd->nachId($id);
pruefe($d['ausloeser'] === 'manuell' && $d['parameter'] === ['name' => 'Neue Eingangsrechnung liegt vor'], 'Eigener Auslöser mit Namen gespeichert');
pruefe(WorkflowDefinitionen::ausloeserName($d) === 'Neue Eingangsrechnung liegt vor' && WorkflowDefinitionen::ausloeserName(['ausloeser' => 'chance_gewonnen']) === 'Verkaufschance gewonnen', 'Anzeigename des Auslösers');
$wd->speichern(null, ['name' => 'Zweiter', 'parameter' => ['name' => 'Monatsabschluss']] + $manuell, $admin);
$wd->speichern(null, ['name' => 'Dritter'] + $manuell, $admin);
pruefe($wd->eigeneAusloeser() === ['Monatsabschluss', 'Neue Eingangsrechnung liegt vor'], 'Eigene Auslöser einmal je Name, sortiert');
$roh = Db::verbinden(KBS_TEST_DB);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
pruefe(!str_contains((string)$roh->query("SELECT `parameter` FROM kbs_workflow_definitionen WHERE id = $id")->fetchColumn(), 'Eingangsrechnung'), 'Name des Auslösers liegt verschlüsselt in der Datenbank');
erwarteFehler(fn() => $wd->pruefen(['parameter' => ['name' => '  ']] + $manuell), 'Auslöser', 'Eigener Auslöser braucht einen Namen');
erwarteFehler(fn() => $wd->pruefen(['parameter' => ['name' => str_repeat('x', 81)]] + $manuell), '80', 'Name höchstens 80 Zeichen');
erwarteFehler(fn() => $wd->pruefen(['schritte' => [['typ' => 'notiz_kontakt', 'text' => 'x']]] + $manuell), 'Kontakt', 'Ohne Bezug keine Notiz am Kontakt');
erwarteFehler(fn() => $wd->pruefen(['schritte' => [['typ' => 'hinweis', 'text' => '{nummer}']]] + $manuell), '{nummer}', 'Nur die Platzhalter des manuellen Starts');

// ---------- Starten ----------
$adminOrg = Apps::mitBenutzer($orgs->nachId($org), $admin);
erwarteFehler(fn() => WorkflowAusloeser::manuell($pdo, $org, $id, $admin), 'ausgeschaltet', 'Ausgeschaltet startet nicht');
$wd->aktivSetzen($id, true, $admin);
$l1 = WorkflowAusloeser::manuell($pdo, $org, $id, $admin);
$l2 = WorkflowAusloeser::manuell($pdo, $org, $id, $admin);
pruefe($l1 > 0 && $l2 > $l1, 'Jeder Start legt einen neuen Lauf an');
$eng = new WorkflowEngine($pdo, $org);
$lauf = $eng->lauf($l2);
pruefe($lauf['status'] === 'zu_pruefen' && $lauf['bezug']['titel'] === 'Manueller Start 2'
    && $lauf['schritte'][0]['vorschau'] === 'Neue Eingangsrechnung liegt vor, Start 2 am ' . date('d.m.Y'), 'Lauf mit Platzhaltern des Starts, erst zur Kontrolle');
$eng->ausfuehren($l2, $admin, 'Admin');
pruefe($eng->lauf($l2)['status'] === 'erledigt', 'Manueller Lauf lässt sich ausführen');
erwarteFehler(fn() => WorkflowAusloeser::manuell($pdo, $orgB, $id, (new Benutzer($pdo, $orgB))->nachId($adminBId)), 'nicht gefunden', 'Fremde Organisation startet nichts');
$gesperrt = ['apps_gesperrt' => 'eingangsrechnungen'] + $mitglied;
erwarteFehler(fn() => WorkflowAusloeser::manuell($pdo, $org, $id, $gesperrt), 'gesperrt', 'Ohne Zugriff auf den Bereich kein Start');
pruefe(WorkflowAusloeser::manuell($pdo, $org, $id, $mitglied) > 0, 'Mitglied mit der Bereichs-App darf starten');
pruefe(array_column($wd->manuellStartbar(Apps::mitBenutzer($orgs->nachId($org), $gesperrt)), 'id') === []
    && array_map('intval', array_column($wd->manuellStartbar($adminOrg), 'id')) === [$id], 'Startbar: eingeschaltete eigene Auslöser mit zugänglichem Bereich');
$fest = $wd->speichern(null, $ereignis, $admin);
$wd->aktivSetzen($fest, true, $admin);
erwarteFehler(fn() => WorkflowAusloeser::manuell($pdo, $org, $fest, $admin), 'eigenem Auslöser', 'Fest eingebaute Auslöser starten nicht per Knopf');
