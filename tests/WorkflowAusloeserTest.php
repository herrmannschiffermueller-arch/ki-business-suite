<?php
// Eigene Workflows – Auslöser: Zeitauslöser (Cron) ohne Dubletten, Parameter, Ereignisauslöser, Mandantentrennung
$pdo = Db::get();

[$org, $adminId] = testOrg($pdo, 'wa-a', 'euer', ['steuernummer' => '203/111/22222']);
[$orgB, $adminBId] = testOrg($pdo, 'wa-b', 'euer');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$adminB = (new Benutzer($pdo, $orgB))->nachId($adminBId);
$wd = new WorkflowDefinitionen($pdo, $org);
$wdB = new WorkflowDefinitionen($pdo, $orgB);
$lief = new Lieferanten($pdo, $org);
$lid = $lief->anlegen(['firmenname' => 'Stahlwerk Nord GmbH']);
$heute = date('Y-m-d');
$tag = fn(int $n) => date('Y-m-d', strtotime("$heute {$n} days"));
$neueDef = function (WorkflowDefinitionen $w, array $b, array $ben) {
    $id = $w->speichern(null, array_replace(['name' => 'Test', 'schritte' => [['typ' => 'hinweis', 'text' => 'Hinweis']]], $b), $ben);
    $w->aktivSetzen($id, true, $ben);
    return $w->nachId($id);
};
$laeufe = fn(int $o, int $bezug, string $typ) => (int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $o AND bezug_typ = '$typ' AND bezug_id = $bezug")->fetchColumn();
$pos = [['bezeichnung' => 'Band', 'menge' => '1', 'einheit' => 'kg', 'preis' => '10,00']];

// ---------- Zeitauslöser erzeugt Läufe, keine Dubletten ----------
$best = new Bestellungen($pdo, $org);
$bid = $best->speichern(null, ['kontakt_id' => $lid, 'liefertermin' => $tag(-1), 'positionen' => $pos], $adminId);
$best->anfordern($bid);
$best->bestellt($bid);
$defB = $neueDef($wd, ['bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug'], $admin);
$erg = WorkflowAusloeser::zeit($pdo, $heute);
pruefe($erg['laeufe'] === 1 && $erg['organisationen'] >= 2 && $laeufe($org, $bid, 'bestellung') === 1, 'Zeitauslöser erzeugt Läufe');
$erg = WorkflowAusloeser::zeit($pdo, $heute);
pruefe($erg['laeufe'] === 0 && $laeufe($org, $bid, 'bestellung') === 1, 'Zweiter Cron-Lauf am selben Tag: keine Dubletten');

// ---------- Inaktive Definition ----------
$bid2 = $best->speichern(null, ['kontakt_id' => $lid, 'liefertermin' => $tag(-3), 'positionen' => $pos], $adminId);
$best->anfordern($bid2);
$best->bestellt($bid2);
$wd->aktivSetzen((int)$defB['id'], false, $admin);
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0 && $laeufe($org, $bid2, 'bestellung') === 0, 'Inaktive Definition löst nicht aus');
$wd->aktivSetzen((int)$defB['id'], true, $admin);
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 1, 'Wieder aktiv: Lauf für die Bestellung im Verzug');

// ---------- Vertrag: Parameter tage ----------
$vt = new Vertraege($pdo, $org);
$vid = $vt->speichern(null, ['kontakt_id' => $lid, 'titel' => 'Rahmen', 'beginn' => '2020-01-01', 'ende' => $tag(50), 'kuendigungsfrist' => '30', 'verlaengerung' => '12']);
pruefe(Vertraege::fristen($vt->nachId($vid), $heute)['tage'] === 20, 'Testdaten: Kündigungstermin in 20 Tagen');
$defV = $neueDef($wd, ['bereich' => 'vertraege', 'ausloeser' => 'vertrag_kuendigungsfrist', 'parameter' => ['tage' => 10]], $admin);
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0 && $laeufe($org, $vid, 'vertrag') === 0, 'Vertrag: bei tage = 10 kein Lauf');
$wd->speichern((int)$defV['id'], ['name' => 'Test', 'bereich' => 'vertraege', 'ausloeser' => 'vertrag_kuendigungsfrist', 'parameter' => ['tage' => 30],
    'schritte' => [['typ' => 'hinweis', 'text' => 'Hinweis']]], $admin);
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 1 && $laeufe($org, $vid, 'vertrag') === 1, 'Vertrag: bei tage = 30 ein Lauf');

// ---------- Rechnung überfällig, Eingangsrechnung fällig ----------
$rg = new Rechnungen($pdo, $org);
$kunde = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'kunde' => 1, 'firmenname' => 'Kunde AG', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg']);
$neueRechnung = function (string $faellig) use ($rg, $kunde): int {
    $id = $rg->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => date('Y-m-d', strtotime('-60 days')), 'faellig_am' => $faellig], [['text' => 'Beratung', 'menge' => '1', 'einzelpreis' => '100,00', 'ust_satz' => 19]]);
    $rg->stellen($id);
    return $id;
};
$rUeber = $neueRechnung($tag(-5));
$rBezahlt = $neueRechnung($tag(-5));
$rg->bezahlt($rBezahlt, $heute);
$rNichtFaellig = $neueRechnung($tag(5));
$er = new Eingangsrechnungen($pdo, $org);
$eBasis = ['kontakt_id' => $lid, 'datum' => $tag(-10), 'netto' => '100,00', 'ust_satz' => '19'];
$eFaellig = $er->speichern(null, $eBasis + ['rechnungsnummer' => 'E-1', 'faellig' => $tag(2)]);
$eSpaet = $er->speichern(null, $eBasis + ['rechnungsnummer' => 'E-2', 'faellig' => $tag(10)]);
$eBezahlt = $er->speichern(null, $eBasis + ['rechnungsnummer' => 'E-3', 'faellig' => $tag(1)]);
$pdo->prepare("UPDATE kbs_einkauf_eingangsrechnungen SET status = 'bezahlt' WHERE id = ? AND org_id = ?")->execute([$eBezahlt, $org]);
$neueDef($wd, ['bereich' => 'rechnungen', 'ausloeser' => 'rechnung_ueberfaellig'], $admin);
$neueDef($wd, ['bereich' => 'eingangsrechnungen', 'ausloeser' => 'eingangsrechnung_faellig', 'parameter' => ['tage' => 3]], $admin);
$erg = WorkflowAusloeser::zeit($pdo, $heute);
pruefe($erg['laeufe'] === 2 && $laeufe($org, $rUeber, 'rechnung') === 1 && $laeufe($org, $rBezahlt, 'rechnung') === 0 && $laeufe($org, $rNichtFaellig, 'rechnung') === 0, 'Rechnung: nur überfällige gestellte Rechnung');
pruefe($laeufe($org, $eFaellig, 'eingangsrechnung') === 1 && $laeufe($org, $eSpaet, 'eingangsrechnung') === 0 && $laeufe($org, $eBezahlt, 'eingangsrechnung') === 0, 'Eingangsrechnung: fällig in 2 Tagen bei tage = 3, bezahlte und späte nicht');

// ---------- Ereignis ----------
$crm = new Crm($pdo, $org);
$chId = $crm->speichern(null, ['titel' => 'Großauftrag', 'kontakt_id' => $lid, 'phase' => 'gewonnen', 'wert' => '5.000,00']);
$neueDef($wd, ['bereich' => 'crm', 'ausloeser' => 'chance_gewonnen'], $admin);
$e1 = WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', $chId, $adminId);
$e2 = WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', $chId, $adminId);
pruefe($e1 === 1 && $e2 === 0 && $laeufe($org, $chId, 'chance') === 1, 'Ereignis zweimal: erst 1, dann 0');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', 999999, $adminId) === 0, 'Ereignis mit unbekanntem Bezug erzeugt keinen Lauf');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'rechnung_ueberfaellig', $rUeber, $adminId) === 0, 'Zeitauslöser wird nicht als Ereignis ausgelöst');

// ---------- Mandantentrennung ----------
$neueDef($wdB, ['bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug'], $adminB);
$neueDef($wdB, ['bereich' => 'crm', 'ausloeser' => 'chance_gewonnen'], $adminB);
WorkflowAusloeser::zeit($pdo, $heute);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $orgB")->fetchColumn() === 0, 'Mandantentrennung: Definition der Org B erzeugt keine Läufe für Bezüge der Org A');
pruefe(WorkflowAusloeser::ereignis($pdo, $orgB, 'chance_gewonnen', $chId, $adminBId) === 0, 'Mandantentrennung: Ereignis in Org B mit Chance der Org A ergibt 0');

// ---------- Eine fehlerhafte Definition stoppt die anderen nicht (Ereignis und Zeit) ----------
$trigger = function (int $defId) use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_fehler');
    $pdo->exec("CREATE TRIGGER kbs_wf_test_fehler BEFORE INSERT ON kbs_workflow_laeufe FOR EACH ROW IF NEW.workflow = 'def_{$defId}' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Testfehler'; END IF");
};
$chX = $crm->speichern(null, ['titel' => 'Zweite Chance', 'phase' => 'gewonnen', 'wert' => '50,00']);
$schlecht = $neueDef($wd, ['name' => 'Kaputt E', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen'], $admin);
$gut = $neueDef($wd, ['name' => 'Gut E', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen'], $admin);
$trigger((int)$schlecht['id']);
$zaehle = fn(int $defId, int $bezug) => (int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$defId' AND bezug_id = $bezug")->fetchColumn();
$neuE = WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', $chX, $adminId);
pruefe($zaehle((int)$schlecht['id'], $chX) === 0 && $zaehle((int)$gut['id'], $chX) === 1 && $neuE >= 1, 'Ereignis: eine fehlerhafte Definition stoppt die anderen nicht');

$bid3 = $best->speichern(null, ['kontakt_id' => $lid, 'liefertermin' => $tag(-2), 'positionen' => $pos], $adminId);
$best->anfordern($bid3);
$best->bestellt($bid3);
$schlechtZ = $neueDef($wd, ['name' => 'Kaputt Z', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug'], $admin);
$gutZ = $neueDef($wd, ['name' => 'Gut Z', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug'], $admin);
$trigger((int)$schlechtZ['id']);
$ergZ = WorkflowAusloeser::zeit($pdo, $heute);
pruefe($ergZ['fehler'] === 1 && $zaehle((int)$gutZ['id'], $bid3) === 1 && $zaehle((int)$schlechtZ['id'], $bid3) === 0 && $zaehle((int)$defB['id'], $bid3) === 1,
    'Zeit: eine fehlerhafte Definition stoppt die anderen nicht, zeit() meldet fehler = 1');
$pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_fehler');
