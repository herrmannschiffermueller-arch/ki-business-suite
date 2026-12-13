<?php
// Workflow-Schritt „E-Mail senden“: Eingaben im Lauf, nur auf Klick, kein Doppelversand
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wm-a');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$e = new WorkflowEngine($pdo, $org);
$crm = new Crm($pdo, $org);
$kontakte = new Kontakte($pdo, $org);
$kid = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'email' => 'info@kunde.test', 'kunde' => 1]);
$ap = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Eva', 'nachname' => 'Ap', 'email' => 'eva@kunde.test', 'firma_id' => $kid]);
$post = [];
MarketingMail::$abfangen = function (array $m) use (&$post): void { $post[] = $m; };
$mail = ['typ' => 'mail_senden', 'betreff' => 'Danke {firma}', 'text' => "Guten Tag,\n{titel}"];
$d = $wd->nachId($wd->speichern(null, ['name' => 'M', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [$mail]], $admin));
$wd->aktivSetzen((int)$d['id'], true, $admin);
$chance = fn(array $x = []) => $crm->speichern(null, $x + ['titel' => 'Beratung', 'phase' => 'angebot', 'kontakt_id' => $kid, 'ansprechpartner_id' => $ap]);
$neu = fn(?int $c = null) => $e->ausloesen($d, $c ?? $chance(), null);
$c = $chance();
$id = $neu($c);
WorkflowAusloeser::zeit($pdo);
$ein = $e->lauf($id)['schritte'][0]['eingabe'];
pruefe($post === [] && $ein === ['an' => 'eva@kunde.test', 'betreff' => 'Danke Kunde AG', 'text' => "Guten Tag,\nBeratung", 'senden' => true], 'Mail: Vorschlag mit Ansprechpartner, ohne Versand');
$e->ausfuehren($id, $admin, 'Admin', ['s1' => ['an' => 'chef@kunde.test', 'betreff' => "Neu\r\nBcc: x@y.test", 'text' => 'Anders', 'senden' => true]]);
pruefe(count($post) === 1 && $post[0]['an'] === 'chef@kunde.test' && !str_contains($post[0]['betreff'], "\n") && str_contains($post[0]['text'], 'Anders') && $post[0]['anhaenge'] === [], 'Mail: geänderte Eingaben, Betreff einzeilig, ohne Anhang');
pruefe(str_contains($e->lauf($id)['schritte'][0]['meldung'], 'chef@kunde.test') && $crm->aktivitaeten($c)[0]['art'] === 'mail', 'Mail: Meldung und Verlaufseintrag');
erwarteFehler(fn() => $e->ausfuehren($id, $admin, 'Admin'), 'bereits', 'Mail: kein zweiter Versand');
pruefe(count($post) === 1, 'Mail: weiterhin genau eine');
$post = [];
foreach (['a@x.test, b@x.test', "a@x.test\r\nBcc: b@x.test", ''] as $an) {
    $id = $neu();
    $e->ausfuehren($id, $admin, 'Admin', ['s1' => ['an' => $an, 'betreff' => 'B', 'text' => 'T', 'senden' => true]]);
    pruefe($post === [] && $e->lauf($id)['schritte'][0]['status'] === 'fehler', 'Mail: ungültiger Empfänger abgelehnt');
}
pruefe($e->lauf($id)['schritte'][0]['eingabe']['betreff'] === 'B', 'Mail: Eingaben bleiben nach Fehler');
$ohne = Db::verbinden(TEST_DB_NAME);
$ohne->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]); // liest ohne Entschlüsseln
$roh = (string)$ohne->query("SELECT eingabe FROM kbs_workflow_schritte WHERE lauf_id = $id")->fetchColumn();
pruefe(str_starts_with($roh, Tresor::PRAEFIX) && !str_contains($roh, '"betreff"'), 'Mail: Eingaben verschlüsselt gespeichert');
$id = $neu();
$e->ausfuehren($id, $admin, 'Admin', ['s1' => ['an' => '', 'betreff' => '', 'text' => '', 'senden' => false]]);
pruefe($post === [] && $e->lauf($id)['status'] === 'erledigt' && $e->lauf($id)['schritte'][0]['status'] === 'uebersprungen', 'Mail: abgewählt wird übersprungen');
// Verlauf scheitert nach dem Versand
$pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_verlauf');
$pdo->exec("CREATE TRIGGER kbs_wf_test_verlauf BEFORE INSERT ON kbs_crm_aktivitaeten FOR EACH ROW IF NEW.org_id = $org THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test'; END IF");
$id = $neu();
$e->ausfuehren($id, $admin, 'Admin');
$pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_verlauf');
pruefe(count($post) === 1 && $e->lauf($id)['schritte'][0]['status'] === 'erledigt', 'Mail: Verlaufsfehler macht den Versand nicht ungeschehen');
// Eigener Auslöser ohne Kontakt, Abbruch nach der Mail
$post = [];
$pr = new Projekte($pdo, $org);
$pid = $pr->speichern(null, ['name' => 'P', 'status' => 'aktiv']);
$md = $wd->nachId($wd->speichern(null, ['name' => 'H', 'bereich' => 'crm', 'ausloeser' => 'manuell', 'parameter' => ['name' => 'Los'],
    'schritte' => [['typ' => 'mail_senden', 'betreff' => 'B', 'text' => 'T'], ['typ' => 'aufgabe', 'projekt_id' => (string)$pid, 'titel' => 'Danach']]], $admin));
$id = $e->ausloesen($md, 1, null);
pruefe($e->lauf($id)['schritte'][0]['eingabe']['an'] === '', 'Mail: ohne Kontakt bleibt der Empfänger leer');
$pr->loeschen($pid);
$e->ausfuehren($id, $admin, 'Admin', ['s1' => ['an' => 'a@x.test', 'betreff' => 'B', 'text' => 'T', 'senden' => true]]);
$e->ausfuehren($id, $admin, 'Admin');
pruefe(count($post) === 1 && $e->lauf($id)['status'] === 'fehler', 'Mail: erneut versuchen sendet nicht noch einmal');
// Zu lange Angaben werden abgelehnt, nicht still gekürzt
$post = [];
foreach ([['betreff' => str_repeat('b', 190) . ' x'], ['text' => str_repeat('t', 10000) . ' x']] as $zuLang) {
    $id = $neu();
    $e->ausfuehren($id, $admin, 'Admin', ['s1' => $zuLang + ['an' => 'a@x.test', 'betreff' => 'B', 'text' => 'T', 'senden' => true]]);
    $e->ausfuehren($id, $admin, 'Admin');
    pruefe($post === [] && $e->lauf($id)['schritte'][0]['status'] === 'fehler', 'Mail: zu lange Angabe abgelehnt, auch beim Wiederholen');
}
// Ohne Häkchen-Angabe wird nicht gesendet
$id = $neu();
$e->ausfuehren($id, $admin, 'Admin', ['s1' => ['an' => 'a@x.test', 'betreff' => 'B', 'text' => 'T']]);
pruefe($post === [] && $e->lauf($id)['schritte'][0]['status'] === 'uebersprungen', 'Mail: ohne Häkchen-Angabe kein Versand');
// Versandfehler: Meldung am Schritt, Wiederholen sendet mit den gespeicherten Eingaben genau einmal
MarketingMail::$abfangen = function (array $m): void { throw new RuntimeException('SMTP weg'); };
$id = $neu();
$e->ausfuehren($id, $admin, 'Admin', ['s1' => ['an' => 'chef@kunde.test', 'betreff' => 'B', 'text' => 'T', 'senden' => true]]);
pruefe(str_contains($e->lauf($id)['schritte'][0]['meldung'], 'konnte nicht gesendet werden: SMTP weg'), 'Mail: Versandfehler steht am Schritt');
MarketingMail::$abfangen = function (array $m) use (&$post): void { $post[] = $m; };
$e->ausfuehren($id, $admin, 'Admin');
pruefe(count($post) === 1 && $post[0]['an'] === 'chef@kunde.test' && $e->lauf($id)['status'] === 'erledigt', 'Mail: Wiederholen sendet mit den gespeicherten Eingaben');
// Empfängervorschlag je Bezug
$rid = (new Rechnungen($pdo, $org))->entwurfSpeichern(null, ['kontakt_id' => $kid, 'datum' => date('Y-m-d'), 'betreff' => 'R'],
    [['text' => 'L', 'menge' => '1', 'einheit' => 'pauschal', 'einzelpreis' => 100, 'ust_satz' => 19]]);
$vor = fn(string $typ, int $bid) => WorkflowKatalog::mailEmpfaenger($pdo, $org, $typ, $bid, WorkflowKatalog::bezugDaten($pdo, $org, $typ, $bid));
pruefe($vor('rechnung', $rid) === 'info@kunde.test' && $vor('chance', $chance(['ansprechpartner_id' => null])) === 'info@kunde.test', 'Mail: Vorschlag bei Rechnung und bei Chance ohne Ansprechpartner');
$wd->aktivSetzen((int)$d['id'], false, $admin);
MarketingMail::$abfangen = null;
// Nachrüstung eines Bestands
$pdo->exec('ALTER TABLE kbs_workflow_schritte DROP COLUMN eingabe');
Db::nachruesten($pdo);
Db::nachruesten($pdo);
pruefe($pdo->query("SHOW COLUMNS FROM kbs_workflow_schritte LIKE 'eingabe'")->fetch() !== false, 'Mail: Spalte wird nachgerüstet');
