<?php
// Workflow-Auslöser Paket 1: Skontofrist, nächster Schritt einer Chance, Aufgabe und Meilenstein überfällig, Rechnung bezahlt
$pdo = Db::get();

[$org, $adminId] = testOrg($pdo, 'wp-a', 'euer', ['steuernummer' => '203/111/22222']);
[$orgB, $adminBId] = testOrg($pdo, 'wp-b', 'euer');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$adminB = (new Benutzer($pdo, $orgB))->nachId($adminBId);
$wd = new WorkflowDefinitionen($pdo, $org);
$wdB = new WorkflowDefinitionen($pdo, $orgB);
$e = new WorkflowEngine($pdo, $org);
$heute = date('Y-m-d');
$tag = fn(int $n) => date('Y-m-d', strtotime("$heute {$n} days"));
$de = fn(string $d) => date('d.m.Y', strtotime($d));
$neueDef = function (WorkflowDefinitionen $w, array $b, array $ben) {
    $id = $w->speichern(null, array_replace(['name' => 'Test', 'schritte' => [['typ' => 'hinweis', 'text' => 'Hinweis']]], $b), $ben);
    $w->aktivSetzen($id, true, $ben);
    return $w->nachId($id);
};
$laeufe = fn(int $bezug, string $typ) => (int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $org AND bezug_typ = '$typ' AND bezug_id = $bezug")->fetchColumn();
$laufId = fn(int $bezug, string $typ) => (int)$pdo->query("SELECT MIN(id) FROM kbs_workflow_laeufe WHERE org_id = $org AND bezug_typ = '$typ' AND bezug_id = $bezug")->fetchColumn();

// ---------- Testdaten Skonto ----------
$lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Papier Süd GmbH']);
$er = new Eingangsrechnungen($pdo, $org);
$skonto = fn(string $nr, string $datum, string $prozent, int $tage) => $er->speichern(null, ['kontakt_id' => $lid, 'rechnungsnummer' => $nr, 'datum' => $datum,
    'faellig' => $tag(30), 'netto' => '100,00', 'ust_satz' => '19', 'skonto_prozent' => $prozent, 'skonto_tage' => (string)$tage]);
$sTreffer = $skonto('S-1', $tag(-8), '2', 10);   // Skonto bis in 2 Tagen
$sSpaeter = $skonto('S-2', $tag(-7), '2', 10);   // bis in 3 Tagen
$sVorbei = $skonto('S-3', $tag(-11), '2', 10);   // gestern abgelaufen
$sOhne = $skonto('S-4', $tag(-8), '', 0);
$sBezahlt = $skonto('S-5', $tag(-8), '2', 10);
$pdo->prepare("UPDATE kbs_einkauf_eingangsrechnungen SET status = 'bezahlt' WHERE id = ? AND org_id = ?")->execute([$sBezahlt, $org]);

// ---------- Testdaten Chancen ----------
$crm = new Crm($pdo, $org);
$chance = fn(string $titel, string $phase, string $am) => $crm->speichern(null, ['titel' => $titel, 'phase' => $phase, 'naechster_schritt' => 'Anrufen', 'naechster_schritt_am' => $am]);
$cTreffer = $chance('Offen alt', 'bestaetigt', $tag(-1));
$cHeute = $chance('Heute', 'angebot', $heute);
$cGewonnen = $chance('Gewonnen', 'gewonnen', $tag(-1));
$cVerloren = $chance('Verloren', 'verloren', $tag(-1));
$cOhne = $chance('Ohne Datum', 'neu', '');

// ---------- Testdaten Projekte ----------
$pr = new Projekte($pdo, $org);
$pAktiv = $pr->speichern(null, ['name' => 'Aktiv', 'status' => 'aktiv']);
$pPause = $pr->speichern(null, ['name' => 'Pause', 'status' => 'pausiert']);
$pFertig = $pr->speichern(null, ['name' => 'Fertig', 'status' => 'abgeschlossen']);
$aufgabe = fn(int $p, string $am, string $status = 'offen') => $pr->aufgabeSpeichern(null, ['projekt_id' => $p, 'titel' => 'Angebot prüfen', 'faellig_am' => $am, 'status' => $status, 'zustaendig_id' => $adminId]);
$aTreffer = $aufgabe($pAktiv, $tag(-1));
$aErledigt = $aufgabe($pAktiv, $tag(-1), 'erledigt');
$aHeute = $aufgabe($pAktiv, $heute);
$aPause = $aufgabe($pPause, $tag(-1));
$aFertig = $aufgabe($pFertig, $tag(-1));
$plan = new ProjektPlanung($pdo, $org);
$stein = fn(int $p, string $status) => $plan->meilensteinSpeichern($p, null, ['titel' => 'Abnahme', 'plan_datum' => $tag(-1), 'status' => $status]);
$mOffen = $stein($pAktiv, 'offen');
$mVerschoben = $stein($pAktiv, 'verschoben');
$mErreicht = $stein($pAktiv, 'erreicht');
$mPause = $stein($pPause, 'offen');

// ---------- Cron ----------
$defS = $neueDef($wd, ['bereich' => 'eingangsrechnungen', 'ausloeser' => 'skonto_frist'], $admin);
$neueDef($wd, ['bereich' => 'crm', 'ausloeser' => 'chance_schritt_ueberfaellig'], $admin);
$neueDef($wd, ['bereich' => 'projekte', 'ausloeser' => 'aufgabe_ueberfaellig', 'schritte' => [['typ' => 'notiz_kontakt', 'text' => '{titel} in {projekt}, fällig {faellig}, {zustaendig}']]], $admin);
$neueDef($wd, ['bereich' => 'projekte', 'ausloeser' => 'meilenstein_ueberfaellig'], $admin);
foreach (['skonto_frist' => 'eingangsrechnungen', 'chance_schritt_ueberfaellig' => 'crm', 'aufgabe_ueberfaellig' => 'projekte', 'meilenstein_ueberfaellig' => 'projekte'] as $a => $bereich) {
    $neueDef($wdB, ['bereich' => $bereich, 'ausloeser' => $a], $adminB);
}
pruefe(($defS['parameter']['tage'] ?? null) === 2, 'Skonto: Standard 2 Tage vorher');
WorkflowAusloeser::zeit($pdo, $heute);

pruefe($laeufe($sTreffer, 'eingangsrechnung') === 1, 'Skonto: Frist in 2 Tagen ergibt einen Lauf');
pruefe($laeufe($sSpaeter, 'eingangsrechnung') === 0, 'Skonto: Frist in 3 Tagen noch nicht');
pruefe($laeufe($sVorbei, 'eingangsrechnung') === 0, 'Skonto: abgelaufene Frist nicht');
pruefe($laeufe($sOhne, 'eingangsrechnung') === 0, 'Skonto: ohne Skonto nicht');
pruefe($laeufe($sBezahlt, 'eingangsrechnung') === 0, 'Skonto: bezahlte Rechnung nicht');
$w = WorkflowKatalog::bezugDaten($pdo, $org, 'eingangsrechnung', $sTreffer)['werte'];
pruefe($w['{skonto}'] === '2,38 €' && $w['{skonto_bis}'] === $de($tag(2)), 'Platzhalter Skontobetrag und Skonto bis');
$w = WorkflowKatalog::bezugDaten($pdo, $org, 'eingangsrechnung', $sOhne)['werte'];
pruefe($w['{skonto}'] === '' && $w['{skonto_bis}'] === '', 'Ohne Skonto sind beide Platzhalter leer');
$w = WorkflowKatalog::bezugDaten($pdo, $org, 'eingangsrechnung', $sVorbei)['werte'];
pruefe($w['{skonto}'] === '' && $w['{skonto_bis}'] === '', 'Abgelaufene Skontofrist: beide Platzhalter leer');
$w = WorkflowKatalog::bezugDaten($pdo, $org, 'eingangsrechnung', $sVorbei, $tag(-1))['werte'];
pruefe($w['{skonto}'] === '2,38 €' && $w['{skonto_bis}'] === $de($tag(-1)), 'Skontolauf nach Fristablauf: zeigt weiter seinen Termin und Betrag');

pruefe($laeufe($cTreffer, 'chance') === 1, 'Chance: nächster Schritt gestern ergibt einen Lauf');
pruefe($laeufe($cHeute, 'chance') === 0, 'Chance: heute fällig nicht');
pruefe($laeufe($cGewonnen, 'chance') === 0 && $laeufe($cVerloren, 'chance') === 0, 'Chance: gewonnen und verloren nicht');
pruefe($laeufe($cOhne, 'chance') === 0, 'Chance: ohne Datum nicht');
$w = $e->lauf($laufId($cTreffer, 'chance'))['bezug']['werte'];
pruefe($w['{naechster_schritt}'] === 'Anrufen' && $w['{termin}'] === $de($tag(-1)), 'Chance: Platzhalter nächster Schritt und Termin');

pruefe($laeufe($aTreffer, 'aufgabe') === 1, 'Aufgabe: gestern offen ergibt einen Lauf');
pruefe($laeufe($aErledigt, 'aufgabe') === 0 && $laeufe($aHeute, 'aufgabe') === 0, 'Aufgabe: erledigt und heute fällig nicht');
pruefe($laeufe($aPause, 'aufgabe') === 0 && $laeufe($aFertig, 'aufgabe') === 0, 'Aufgabe: pausiertes und abgeschlossenes Projekt nicht');
$aLauf = $laufId($aTreffer, 'aufgabe');
$l = $e->lauf($aLauf);
pruefe($l['bezug']['titel'] === 'Aufgabe „Angebot prüfen“' && $l['schritte'][0]['vorschau'] === 'Angebot prüfen in Aktiv, fällig ' . $de($tag(-1)) . ', ' . $admin['name'], 'Aufgabe: Titel und Platzhalter');

pruefe($laeufe($mOffen, 'meilenstein') === 1 && $laeufe($mVerschoben, 'meilenstein') === 1, 'Meilenstein: offen und verschoben je ein Lauf');
pruefe($laeufe($mErreicht, 'meilenstein') === 0 && $laeufe($mPause, 'meilenstein') === 0, 'Meilenstein: erreicht und pausiertes Projekt nicht');
$w = $e->lauf($laufId($mOffen, 'meilenstein'))['bezug']['werte'];
pruefe($w === ['{titel}' => 'Abnahme', '{projekt}' => 'Aktiv', '{termin}' => $de($tag(-1))], 'Meilenstein: Platzhalter');

pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $orgB")->fetchColumn() === 0, 'Mandantentrennung: Org B bekommt keine Läufe für Org A');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Zweiter Cron-Lauf: keine Dubletten');

// ---------- Verschobene Termine ----------
$verschieben = fn(string $am) => $pr->aufgabeSpeichern($aTreffer, ['projekt_id' => $pAktiv, 'titel' => 'Angebot prüfen', 'faellig_am' => $am]);
$verschieben($tag(-2));
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 1 && $laeufe($aTreffer, 'aufgabe') === 2, 'Verschobene Fälligkeit: genau ein neuer Lauf');
$verschieben($tag(-1));
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Zurück auf den alten Termin: kein weiterer Lauf');
$verschieben('');
pruefe($e->lauf($aLauf)['bezug']['werte']['{faellig}'] === $de($tag(-1)), 'Gelöschtes Datum: der Lauf zeigt weiter seinen Termin');

// ---------- Fehlender Kontakt, gelöschter Bezug ----------
$e->ausfuehren($aLauf, $admin, 'Test');
$l = $e->lauf($aLauf);
pruefe($l['status'] === 'fehler' && $l['schritte'][0]['meldung'] === 'Der Bezug hat keinen Kontakt.', 'Notiz bei Projekt ohne Kontakt: Fehler mit Meldung');
$pdo->prepare('DELETE FROM kbs_aufgaben WHERE id = ? AND org_id = ?')->execute([$aTreffer, $org]);
pruefe($e->lauf($aLauf)['bezug'] === null, 'Gelöschte Aufgabe: Lauf ohne Bezug');

// ---------- Rechnung bezahlt (Ereignis) ----------
$rg = new Rechnungen($pdo, $org);
$kunde = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'kunde' => 1, 'firmenname' => 'Kunde AG', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg']);
$rId = $rg->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => $tag(-10), 'faellig_am' => $tag(4)], [['text' => 'Beratung', 'menge' => '1', 'einzelpreis' => '100,00', 'ust_satz' => 19]]);
$rg->stellen($rId);
$rg->bezahlt($rId, $heute);
$neueDef($wd, ['bereich' => 'rechnungen', 'ausloeser' => 'rechnung_bezahlt', 'schritte' => [['typ' => 'hinweis', 'text' => '{nummer} bezahlt am {bezahlt_am}']]], $admin);
$e1 = WorkflowAusloeser::ereignis($pdo, $org, 'rechnung_bezahlt', $rId, $adminId);
$e2 = WorkflowAusloeser::ereignis($pdo, $org, 'rechnung_bezahlt', $rId, $adminId);
pruefe($e1 === 1 && $e2 === 0, 'Rechnung bezahlt: Ereignis ergibt genau einen Lauf');
$w = $e->lauf($laufId($rId, 'rechnung'))['bezug']['werte'];
pruefe($w['{bezahlt_am}'] === date('d.m.Y'), 'Platzhalter Bezahlt am');
