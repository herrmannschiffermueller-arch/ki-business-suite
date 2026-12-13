<?php
// Eigene Workflows – Engine: Lauf mit Schnappschuss, Vorschau, Ausführung (Schritt „hinweis“), Sichtbarkeit nach Bereichs-App, Mandantentrennung
$pdo = Db::get();

[$org, $adminId] = testOrg($pdo, 'we-a', 'euer');
[$orgB, $adminBId] = testOrg($pdo, 'we-b', 'euer');
$orgs = new Organisationen($pdo);
$ben = new Benutzer($pdo, $org);
$admin = $ben->nachId($adminId);
$benB = new Benutzer($pdo, $orgB);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$lief = new Lieferanten($pdo, $org);
$lid = $lief->anlegen(['firmenname' => 'Stahlwerk Nord GmbH']);
$best = new Bestellungen($pdo, $org);
$pos = [['bezeichnung' => 'Band', 'menge' => '1', 'einheit' => 'kg', 'preis' => '10,00']];
$neueBestellung = fn(?int $kontakt = null) => $best->speichern(null, ['kontakt_id' => $kontakt ?? $lid, 'liefertermin' => '2026-01-10', 'positionen' => $pos], $adminId);
$def = fn(string $text = '{nummer} überfällig') => ['name' => 'Verzug melden', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug',
    'schritte' => [['typ' => 'hinweis', 'text' => $text]]];
$neueDef = fn(array $ueber = []) => $wd->nachId($wd->speichern(null, array_replace($def(), $ueber), $admin));

// ---------- Lauf mit Schnappschuss ----------
$bestId = $neueBestellung();
$d = $neueDef();
$defId = (int)$d['id'];
$id = $eng->ausloesen($d, $bestId, $adminId);
$l = $eng->lauf((int)$id);
pruefe($id !== null && $l['definition']['name'] === 'Verzug melden' && $l['workflow'] === 'def_' . $defId && $l['bezug_typ'] === 'bestellung' && $l['status'] === 'zu_pruefen',
    'Lauf wird mit Schnappschuss der Definition angelegt');
pruefe(count($l['schritte']) === 1 && $l['schritte'][0]['status'] === 'geplant' && $l['schritte'][0]['typ'] === 'hinweis'
    && str_contains($l['schritte'][0]['vorschau'], 'BE-') && !str_contains($l['schritte'][0]['vorschau'], '{nummer}'), 'Vorschau mit eingesetzter Bestellnummer');
pruefe($l['bezug'] !== null && $l['bezug']['kontakt_id'] === $lid && str_contains($l['bezug']['link'], 'bestellungen/ansehen.php'), 'Bezug mit Kontakt und Link');
$roh = Db::verbinden(TEST_DB_NAME);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
$rohZeile = $roh->query('SELECT definition_name, definition_json FROM kbs_workflow_laeufe WHERE id = ' . (int)$id)->fetch(PDO::FETCH_NUM);
pruefe(str_starts_with((string)$rohZeile[0], Tresor::PRAEFIX) && str_starts_with((string)$rohZeile[1], Tresor::PRAEFIX), 'Schnappschuss liegt verschlüsselt in der Datenbank');

// ---------- Nur ein Lauf je Definition und Bezug ----------
pruefe($eng->ausloesen($d, $bestId, $adminId) === null, 'Zweites Auslösen ergibt null');

// ---------- Schnappschuss gilt weiter ----------
$wd->speichern($defId, array_replace($def('Neuer Text {nummer}'), ['name' => 'Umbenannt']), $admin);
$l = $eng->lauf((int)$id);
pruefe($l['definition']['name'] === 'Verzug melden' && str_ends_with($l['schritte'][0]['vorschau'], ' überfällig') && !str_contains($l['schritte'][0]['vorschau'], 'Neuer Text'),
    'Spätere Änderung der Definition ändert den Lauf nicht');
$wd->loeschen($defId, $admin);
pruefe($eng->lauf((int)$id) !== null && $eng->lauf((int)$id)['definition']['name'] === 'Verzug melden', 'Gelöschte Definition: Lauf bleibt lesbar');

// ---------- Ausführen ----------
$eng->ausfuehren((int)$id, $admin, 'Admin');
$l = $eng->lauf((int)$id);
pruefe($l['status'] === 'erledigt' && $l['schritte'][0]['status'] === 'erledigt' && (int)$l['ausgefuehrt_von'] === $adminId && str_contains($l['schritte'][0]['meldung'], 'BE-')
    && $l['ausgefuehrt_name'] === $admin['name'] && $l['ausgefuehrt_am'] !== null, 'Ausführen erledigt Lauf und Schritt (auch nach gelöschter Definition)');
erwarteFehler(fn() => $eng->ausfuehren((int)$id, $admin, 'Admin'), 'bereits', 'Erneutes Ausführen abgelehnt');

// ---------- Verwerfen: erneutes Auslösen bleibt null ----------
$d2 = $neueDef();
$bestId2 = $neueBestellung();
$id2 = $eng->ausloesen($d2, $bestId2, $adminId);
$eng->verwerfen((int)$id2);
pruefe($eng->lauf((int)$id2)['status'] === 'verworfen' && $eng->ausloesen($d2, $bestId2, $adminId) === null, 'Nach Verwerfen ergibt Auslösen ebenfalls null');
erwarteFehler(fn() => $eng->ausfuehren((int)$id2, $admin, 'Admin'), 'bereits', 'Verworfener Lauf lässt sich nicht ausführen');

// ---------- Eingeschleuste Platzhalter ----------
$lidX = $lief->anlegen(['firmenname' => '{verzug_tage}<b>x</b>']);
$defX = $neueDef(['name' => 'Inj', 'schritte' => [['typ' => 'hinweis', 'text' => '{lieferant} / {verzug_tage}']]]);
$idX = $eng->ausloesen($defX, $neueBestellung($lidX), $adminId);
$v = $eng->lauf((int)$idX)['schritte'][0]['vorschau'];
pruefe(str_starts_with($v, '{verzug_tage}<b>x</b> / ') && !str_contains($v, '{lieferant}'), 'Eingeschleuste Platzhalter im Firmennamen bleiben wörtlich stehen, kein HTML-Escaping in der Engine');

// ---------- Platzhalter-Werte der Bezüge ----------
$bestBestellt = $neueBestellung();
$best->anfordern($bestBestellt);
$best->bestellt($bestBestellt);
$bd = WorkflowKatalog::bezugDaten($pdo, $org, 'bestellung', $bestBestellt);
pruefe($bd['werte']['{liefertermin}'] === '10.01.2026' && (int)$bd['werte']['{verzug_tage}'] > 0 && $bd['werte']['{lieferant}'] === 'Stahlwerk Nord GmbH' && $bd['kontakt_id'] === $lid,
    'Bestellung: Datum d.m.Y, Verzugstage, Lieferant, Kontakt');
$vertr = new Vertraege($pdo, $org);
$vid = $vertr->speichern(null, ['kontakt_id' => $lid, 'titel' => 'Rahmenvertrag', 'beginn' => '2026-01-01', 'ende' => '2030-12-31', 'kuendigungsfrist' => '30', 'verlaengerung' => '12']);
$vd = WorkflowKatalog::bezugDaten($pdo, $org, 'vertrag', $vid);
pruefe($vd['werte']['{titel}'] === 'Rahmenvertrag' && $vd['werte']['{lieferant}'] === 'Stahlwerk Nord GmbH' && preg_match('/^\d\d\.\d\d\.\d{4}$/', $vd['werte']['{kuendigen_bis}']) === 1
    && $vd['kontakt_id'] === $lid && str_contains($vd['link'], 'vertraege/ansehen.php'), 'Vertrag: Titel, Lieferant, Kündigen bis');
$er = new Eingangsrechnungen($pdo, $org);
$eid = $er->speichern(null, ['kontakt_id' => $lid, 'rechnungsnummer' => 'RE-1', 'datum' => '2026-11-12', 'faellig' => '2026-12-12', 'netto' => '10.000,00', 'ust_satz' => '19']);
$ed = WorkflowKatalog::bezugDaten($pdo, $org, 'eingangsrechnung', $eid);
pruefe($ed['werte']['{betrag}'] === '11.900,00 €' && $ed['werte']['{faellig}'] === '12.12.2026' && $ed['werte']['{nummer}'] === 'RE-1' && $ed['kontakt_id'] === $lid,
    'Eingangsrechnung: Betrag mit €, Fälligkeit');
$crm = new Crm($pdo, $org);
$chId = $crm->speichern(null, ['titel' => 'Großauftrag', 'kontakt_id' => $lid, 'phase' => 'gewonnen', 'wert' => '5.000,00']);
$cd = WorkflowKatalog::bezugDaten($pdo, $org, 'chance', $chId);
pruefe($cd['werte']['{titel}'] === 'Großauftrag' && $cd['werte']['{wert}'] === '5.000,00 €' && $cd['werte']['{firma}'] === 'Stahlwerk Nord GmbH' && $cd['kontakt_id'] === $lid
    && str_contains($cd['link'], 'crm/ansehen.php'), 'Chance: Titel, Wert, Firma, Kontakt');
$rid = (new Rechnungen($pdo, $org))->ausChance($chId);
$rd = WorkflowKatalog::bezugDaten($pdo, $org, 'rechnung', $rid);
pruefe($rd !== null && array_keys($rd['werte']) === array_keys(WorkflowKatalog::platzhalter('rechnung')) && str_contains($rd['link'], 'rechnungen/ansehen.php')
    && WorkflowKatalog::bezugDaten($pdo, $org, 'rechnung', 999999) === null && WorkflowKatalog::bezugDaten($pdo, $org, 'unbekannt', 1) === null, 'Rechnung: alle Platzhalter, fehlender Bezug null');
pruefe(WorkflowKatalog::bezugDaten($pdo, $orgB, 'bestellung', $bestBestellt) === null && WorkflowKatalog::bezugDaten($pdo, $orgB, 'chance', $chId) === null, 'Bezug einer anderen Organisation ist nicht lesbar');

// ---------- Bezug gelöscht ----------
$bestG = $neueBestellung();
$defG = $neueDef(['name' => 'Gone']);
$idG = $eng->ausloesen($defG, $bestG, $adminId);
$best->loeschen($bestG);
$lG = $eng->lauf((int)$idG);
pruefe($lG !== null && $lG['bezug'] === null, 'Bezug gelöscht: lauf() liefert bezug null');
$eng->ausfuehren((int)$idG, $admin, 'Admin');
$lG = $eng->lauf((int)$idG);
pruefe($lG['status'] === 'fehler' && $lG['schritte'][0]['status'] === 'fehler' && str_contains((string)$lG['schritte'][0]['meldung'], 'Bezug existiert nicht mehr'),
    'Bezug gelöscht: Ausführen setzt den Lauf auf Fehler mit Meldung');

// ---------- Fehler im Schritt: Folgeschritte bleiben geplant ----------
$defF = $neueDef(['name' => 'Drei', 'schritte' => [['typ' => 'hinweis', 'text' => 'Eins {nummer}'], ['typ' => 'hinweis', 'text' => 'Zwei'], ['typ' => 'hinweis', 'text' => 'Drei']]]);
$idF = $eng->ausloesen($defF, $neueBestellung(), $adminId);
$pdo->prepare('UPDATE kbs_workflow_laeufe SET definition_json = ? WHERE id = ?')->execute([Tresor::zu($org, json_encode(['name' => 'Drei', 'bereich' => 'bestellungen',
    'ausloeser' => 'bestellung_lieferverzug', 'parameter' => [], 'schritte' => [['typ' => 'hinweis', 'text' => 'Eins'], ['typ' => 'gibtesnicht', 'text' => 'X'], ['typ' => 'hinweis', 'text' => 'Drei']]])), $idF]);
$eng->ausfuehren((int)$idF, $admin, 'Admin');
$lF = $eng->lauf((int)$idF);
pruefe($lF['status'] === 'fehler' && array_column($lF['schritte'], 'status') === ['erledigt', 'fehler', 'geplant'], 'Schrittfehler: Lauf Fehler, kein weiterer Schritt wird ausgeführt');

// ---------- Sichtbarkeit nach Bereichs-App ----------
$mitId = $ben->einladen(['name' => 'Mia Mitglied', 'email' => 'mia@we.test', 'benutzername' => 'mia-we'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$orgApps = Apps::freigeschaltet($orgs->nachId($org));
$mitDaten = fn(array $apps) => ['name' => 'Mia Mitglied', 'email' => 'mia@we.test', 'benutzername' => 'mia-we', 'rolle' => 'mitglied', 'aktiv' => '1', 'apps' => $apps];
$ben->aendern($mitId, $mitDaten(array_values(array_diff($orgApps, ['bestellungen']))), $orgApps);
$ohne = Apps::mitBenutzer($orgs->nachId($org), $ben->nachId($mitId));
pruefe(!$eng->sichtbar($eng->lauf((int)$idF), $ohne) && $eng->liste($ohne) === [], 'Ohne App „Bestellungen“: Lauf unsichtbar, Liste leer');
$ben->aendern($mitId, $mitDaten($orgApps), $orgApps);
$mit = Apps::mitBenutzer($orgs->nachId($org), $ben->nachId($mitId));
$liste = $eng->liste($mit);
$status = array_column($liste, 'status');
pruefe($eng->sichtbar($eng->lauf((int)$idF), $mit) && in_array((int)$idF, array_map(fn($z) => (int)$z['id'], $liste), true)
    && $status === array_values(array_merge(array_filter($status, fn($s) => $s !== 'erledigt' && $s !== 'verworfen'), array_filter($status, fn($s) => $s === 'erledigt'), array_filter($status, fn($s) => $s === 'verworfen'))),
    'Mit App: Lauf in der Liste, zu prüfende und Fehler zuerst');

// ---------- Mandantentrennung ----------
$engB = new WorkflowEngine($pdo, $orgB);
pruefe($engB->lauf((int)$idF) === null && $engB->liste(Apps::mitBenutzer($orgs->nachId($orgB), $benB->nachId($adminBId))) === [], 'Org B sieht keine Läufe von Org A');
erwarteFehler(fn() => $engB->verwerfen((int)$idF), 'nicht gefunden', 'Org B kann nicht verwerfen');
erwarteFehler(fn() => $engB->ausfuehren((int)$idF, $benB->nachId($adminBId), 'X'), 'nicht gefunden', 'Org B kann nicht ausführen');

// ---------- Nur ein Aufruf führt aus (Sperre je Lauf) ----------
$defS = $neueDef(['name' => 'Sperre']);
$idS = $eng->ausloesen($defS, $neueBestellung(), $adminId);
$zweite = Db::verbinden(TEST_DB_NAME);
$sperrName = 'kbs_wf_' . $pdo->query('SELECT DATABASE()')->fetchColumn() . '_' . $idS;
$gehalten = $zweite->prepare('SELECT GET_LOCK(?, 0)');
$gehalten->execute([$sperrName]);
pruefe((int)$gehalten->fetchColumn() === 1, 'Testaufbau: andere Verbindung hält die Sperre des Laufs');
erwarteFehler(fn() => $eng->ausfuehren((int)$idS, $admin, 'Admin'), 'gerade ausgeführt', 'Zweiter gleichzeitiger Aufruf wird abgewiesen');
$lS = $eng->lauf((int)$idS);
pruefe($lS['status'] === 'zu_pruefen' && $lS['schritte'][0]['status'] === 'geplant' && $lS['ausgefuehrt_am'] === null, 'Abgewiesener Aufruf führt nichts aus');
$zweite->prepare('SELECT RELEASE_LOCK(?)')->execute([$sperrName]);
$eng->ausfuehren((int)$idS, $admin, 'Admin');
pruefe($eng->lauf((int)$idS)['status'] === 'erledigt', 'Nach Freigabe der Sperre läuft der Lauf');

// ---------- Wiederholen nach Fehler überspringt Erledigtes ----------
$defW = $neueDef(['name' => 'Wieder', 'schritte' => [['typ' => 'hinweis', 'text' => 'Eins'], ['typ' => 'hinweis', 'text' => 'Zwei']]]);
$idW = $eng->ausloesen($defW, $neueBestellung(), $adminId);
$json = fn(string $typ2) => Tresor::zu($org, json_encode(['name' => 'Wieder', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug', 'parameter' => [],
    'schritte' => [['typ' => 'hinweis', 'text' => 'Eins'], ['typ' => $typ2, 'text' => 'Zwei']]]));
$setzeJson = fn(string $typ2) => $pdo->prepare('UPDATE kbs_workflow_laeufe SET definition_json = ? WHERE id = ?')->execute([$json($typ2), $idW]);
$setzeJson('kaputt');
$eng->ausfuehren((int)$idW, $admin, 'Admin');
$w1 = $eng->lauf((int)$idW);
$zeit1 = $w1['schritte'][0]['zeitpunkt'];
pruefe($w1['status'] === 'fehler' && array_column($w1['schritte'], 'status') === ['erledigt', 'fehler'] && $w1['schritte'][0]['meldung'] === 'Eins', 'Erster Versuch: Schritt 1 erledigt, Schritt 2 Fehler');
$setzeJson('hinweis');
$eng->ausfuehren((int)$idW, $admin, 'Admin');
$w2 = $eng->lauf((int)$idW);
pruefe($w2['status'] === 'erledigt' && array_column($w2['schritte'], 'status') === ['erledigt', 'erledigt'] && $w2['schritte'][0]['meldung'] === 'Eins' && $w2['schritte'][0]['zeitpunkt'] === $zeit1
    && $w2['schritte'][1]['meldung'] === 'Zwei' && (int)$w2['ausgefuehrt_von'] === $adminId, 'Wiederholen führt nur den fehlgeschlagenen Schritt aus, Erledigtes bleibt unverändert');
pruefe($eng->ausloesen($defW, (int)$w2['bezug_id'], $adminId) === null, 'Nach „erledigt“ ergibt Auslösen null');

// ---------- Eigene Läufe stehen nicht in der Liste des festen Workflows, zählen aber bei den offenen ----------
$festeListe = new Workflows($pdo, $org);
$offenVorher = $festeListe->anzahlOffen();
$idF = $eng->ausloesen($neueDef(['name' => 'Nur eigene Liste']), $neueBestellung(), $adminId);
pruefe($idF !== null && !in_array('def_', array_map(fn($z) => substr((string)$z['workflow'], 0, 4), $festeListe->liste()), true), 'Eigener Lauf fehlt in Workflows::liste()');
pruefe($festeListe->anzahlOffen() === $offenVorher, 'Eigener Lauf zählt nicht in Workflows::anzahlOffen() (nur feste Workflows)');

// ---------- Schritte: Notiz am Kontakt, Aufgabe, E-Mail-Entwurf ----------
$projekte = new Projekte($pdo, $org);
$projId = $projekte->speichern(null, ['name' => 'Eskalation', 'status' => 'aktiv']);
$gesendet = 0;
Mail::$abfangen = function () use (&$gesendet) { $gesendet++; };
$mailOrdner = KBS_WURZEL . '/daten/test-mails';
$mailDateienVorher = is_dir($mailOrdner) ? count(scandir($mailOrdner)) : 0;
$bestNeu = $neueBestellung();
$defN = $neueDef(['name' => 'Drei neue', 'schritte' => [
    ['typ' => 'notiz_kontakt', 'text' => 'Verzug bei {nummer} ({verzug_tage})'],
    ['typ' => 'aufgabe', 'projekt_id' => $projId, 'titel' => 'Nachfassen {lieferant}'],
    ['typ' => 'mail_entwurf', 'betreff' => 'Lieferverzug {nummer}', 'text' => "Guten Tag,\n{lieferant} liefert verspätet."],
]]);
pruefe($defN['schritte'][1]['projekt_id'] === $projId, 'Definition speichert projekt_id als Zahl');
$verlaufVorher = count($crm->aktivitaeten(null, $lid));
$idN = $eng->ausloesen($defN, $bestNeu, $adminId);
$vorschauN = $eng->lauf((int)$idN)['schritte'];
pruefe($vorschauN[1]['vorschau'] === 'Nachfassen Stahlwerk Nord GmbH' && str_starts_with($vorschauN[2]['vorschau'], 'Lieferverzug BE-') && str_contains($vorschauN[2]['vorschau'], "\n\nGuten Tag"),
    'Vorschau: Aufgabentitel, Mailbetreff und -text mit Platzhaltern');
$eng->ausfuehren((int)$idN, $admin, 'Admin');
$lN = $eng->lauf((int)$idN);
pruefe($lN['status'] === 'erledigt' && array_column($lN['schritte'], 'status') === ['erledigt', 'erledigt', 'erledigt'], 'Alle drei neuen Schritte erledigt');
$verlauf = $crm->aktivitaeten(null, $lid);
pruefe(count($verlauf) === $verlaufVorher + 1 && str_contains(implode('|', array_column($verlauf, 'text')), 'Verzug bei BE-') && !str_contains(implode('|', array_column($verlauf, 'text')), '{nummer}')
    && $lN['schritte'][0]['verweis_typ'] === 'aktivitaet' && (int)$lN['schritte'][0]['verweis_id'] > 0, 'Notiz liegt im Verlauf des Kontakts, Platzhalter eingesetzt, verweis_typ aktivitaet');
$aufg = $projekte->aufgaben($projId);
pruefe(count($aufg) === 1 && $aufg[0]['titel'] === 'Nachfassen Stahlwerk Nord GmbH' && (int)$aufg[0]['zustaendig_id'] === $adminId
    && $lN['schritte'][1]['verweis_typ'] === 'aufgabe' && (int)$lN['schritte'][1]['verweis_id'] === (int)$aufg[0]['id'], 'Aufgabe im Projekt mit Titel, zuständig = ausführender Benutzer, verweis_typ aufgabe');
pruefe(str_starts_with($lN['schritte'][2]['meldung'], 'Lieferverzug BE-') && str_contains($lN['schritte'][2]['meldung'], "\n\nGuten Tag,\nStahlwerk Nord GmbH liefert verspätet.")
    && $lN['schritte'][2]['verweis_typ'] === null, 'Mailentwurf: Betreff, Leerzeile und Text als Schrittmeldung');
pruefe($gesendet === 0 && (is_dir($mailOrdner) ? count(scandir($mailOrdner)) : 0) === $mailDateienVorher, 'Mailentwurf sendet nichts (kein Mail-Aufruf, keine Datei in daten/test-mails)');
Mail::$abfangen = null;

// Teilfehler: Projekt gelöscht, danach ersetzt, Wiederholen überspringt Schritt 1
$projT = $projekte->speichern(null, ['name' => 'Wird gelöscht', 'status' => 'aktiv']);
$defT = $neueDef(['name' => 'Teilfehler', 'schritte' => [
    ['typ' => 'notiz_kontakt', 'text' => 'Teilfehler-Notiz'],
    ['typ' => 'aufgabe', 'projekt_id' => $projT, 'titel' => 'Folgeaufgabe'],
    ['typ' => 'hinweis', 'text' => 'Ende'],
]]);
$idT = $eng->ausloesen($defT, $neueBestellung(), $adminId);
$projekte->loeschen($projT);
$eng->ausfuehren((int)$idT, $admin, 'Admin');
$lT = $eng->lauf((int)$idT);
$notizen = fn() => count(array_filter($crm->aktivitaeten(null, $lid, 500), fn($a) => $a['text'] === 'Teilfehler-Notiz'));
pruefe($lT['status'] === 'fehler' && array_column($lT['schritte'], 'status') === ['erledigt', 'fehler', 'geplant'] && trim((string)$lT['schritte'][1]['meldung']) !== '' && $notizen() === 1,
    'Teilfehler: Schritt 1 erledigt, Schritt 2 Fehler mit Meldung, Schritt 3 geplant');
$neuesProjekt = $projekte->speichern(null, ['name' => 'Ersatz', 'status' => 'aktiv']);
$pdo->prepare('UPDATE kbs_workflow_laeufe SET definition_json = ? WHERE id = ?')->execute([Tresor::zu($org, json_encode(['name' => 'Teilfehler', 'bereich' => 'bestellungen',
    'ausloeser' => 'bestellung_lieferverzug', 'parameter' => [], 'schritte' => [['typ' => 'notiz_kontakt', 'text' => 'Teilfehler-Notiz'],
        ['typ' => 'aufgabe', 'projekt_id' => $neuesProjekt, 'titel' => 'Folgeaufgabe'], ['typ' => 'hinweis', 'text' => 'Ende']]])), $idT]);
$eng->ausfuehren((int)$idT, $admin, 'Admin');
$lT = $eng->lauf((int)$idT);
pruefe($lT['status'] === 'erledigt' && array_column($lT['schritte'], 'status') === ['erledigt', 'erledigt', 'erledigt'] && $notizen() === 1 && count($projekte->aufgaben($neuesProjekt)) === 1,
    'Wiederholen führt Schritt 1 nicht erneut aus (Notiz nur einmal), Rest läuft');

// Zur Ausführungszeit gesperrte App: Schritt scheitert
$idG2 = $eng->ausloesen($neueDef(['name' => 'Gesperrt', 'schritte' => [['typ' => 'aufgabe', 'projekt_id' => $neuesProjekt, 'titel' => 'Nie']]]), $neueBestellung(), $adminId);
$ben->aendern($mitId, $mitDaten(array_values(array_diff($orgApps, ['projekte']))), $orgApps);
$eng->ausfuehren((int)$idG2, $ben->nachId($mitId), 'Mia');
$lG2 = $eng->lauf((int)$idG2);
pruefe($lG2['status'] === 'fehler' && str_contains((string)$lG2['schritte'][0]['meldung'], 'nicht freigeschaltet') && count($projekte->aufgaben($neuesProjekt)) === 1,
    'Benutzer ohne App „Projekte“: Aufgabenschritt scheitert, keine Aufgabe');

// App fehlt bei der Definition
[$orgP] = testOrg($pdo, 'we-p');
Apps::paketeSpeichern($pdo, $orgP, ['vertrieb']);
$wdP = new WorkflowDefinitionen($pdo, $orgP);
$ohneProjekte = ['name' => 'X', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug', 'schritte' => [['typ' => 'aufgabe', 'projekt_id' => $projId, 'titel' => 'T']]];
erwarteFehler(fn() => $wdP->pruefen($ohneProjekte), 'nicht freigeschaltet', 'Definition mit Aufgabe ohne App „Projekte“ abgelehnt');
Apps::paketeSpeichern($pdo, $orgP, ['finanzen']);
erwarteFehler(fn() => $wdP->pruefen(['schritte' => [['typ' => 'notiz_kontakt', 'text' => 'X']]] + $ohneProjekte), 'nicht freigeschaltet', 'Definition mit Notiz ohne App „Kontakte“ abgelehnt');
pruefe($wdP->pruefen(['schritte' => [['typ' => 'mail_entwurf', 'betreff' => 'B', 'text' => 'T']]] + $ohneProjekte)['schritte'][0]['typ'] === 'mail_entwurf', 'Mailentwurf braucht keine App');

// Feldprüfung
$sd = fn(array $schritt) => ['schritte' => [$schritt]] + $def();
erwarteFehler(fn() => $wd->pruefen($sd(['typ' => 'aufgabe', 'projekt_id' => 999999, 'titel' => 'T'])), 'Projekt', 'Unbekanntes Projekt abgelehnt');
erwarteFehler(fn() => $wd->pruefen($sd(['typ' => 'aufgabe', 'projekt_id' => 'abc', 'titel' => 'T'])), 'Projekt', 'Projekt-ID keine Zahl');
erwarteFehler(fn() => $wd->pruefen($sd(['typ' => 'aufgabe', 'projekt_id' => $projId, 'titel' => str_repeat('t', 151)])), '150', 'Aufgabentitel über 150 Zeichen');
erwarteFehler(fn() => $wd->pruefen($sd(['typ' => 'mail_entwurf', 'betreff' => str_repeat('b', 201), 'text' => 'T'])), '200', 'Betreff über 200 Zeichen');
erwarteFehler(fn() => $wd->pruefen($sd(['typ' => 'mail_entwurf', 'betreff' => 'B', 'text' => str_repeat('t', 5001)])), '5000', 'Mailtext über 5000 Zeichen');
erwarteFehler(fn() => $wd->pruefen($sd(['typ' => 'mail_entwurf', 'betreff' => 'B {betrag}', 'text' => 'T'])), '{betrag}', 'Fremder Platzhalter im Betreff abgelehnt');
erwarteFehler(fn() => $wd->pruefen($sd(['typ' => 'notiz_kontakt', 'text' => ''])), 'Notiztext', 'Leere Notiz abgelehnt');

// Bezug ohne Kontakt: Notizschritt scheitert mit klarer Meldung
$chOhne = $crm->speichern(null, ['titel' => 'Ohne Kontakt', 'phase' => 'gewonnen', 'wert' => '100,00']);
$defO = $wd->nachId($wd->speichern(null, ['name' => 'Kontaktlos', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [['typ' => 'notiz_kontakt', 'text' => 'X']]], $admin));
$idO = $eng->ausloesen($defO, $chOhne, $adminId);
$eng->ausfuehren((int)$idO, $admin, 'Admin');
$lO = $eng->lauf((int)$idO);
pruefe($lO['status'] === 'fehler' && $lO['schritte'][0]['meldung'] === 'Der Bezug hat keinen Kontakt.', 'Notiz ohne Kontakt am Bezug: Schritt Fehler „Der Bezug hat keinen Kontakt.“');

// ---------- Mailentwurf über 2000 Zeichen wird vollständig gespeichert ----------
$langerText = str_repeat('Lieferverzug ', 230); // rund 3000 Zeichen
$idM = $eng->ausloesen($neueDef(['name' => 'Langer Entwurf', 'schritte' => [['typ' => 'mail_entwurf', 'betreff' => 'Verzug {nummer}', 'text' => $langerText . 'ENDE {nummer}']]]), $neueBestellung(), $adminId);
$eng->ausfuehren((int)$idM, $admin, 'Admin');
$lM = $eng->lauf((int)$idM);
pruefe($lM['status'] === 'erledigt' && mb_strlen($lM['schritte'][0]['meldung']) > 2990 && str_contains($lM['schritte'][0]['meldung'], 'ENDE BE-'), 'Mailentwurf über 2000 Zeichen wird vollständig gespeichert');

// ---------- Aufgabentitel nach dem Einsetzen über 190 Zeichen: wird gekürzt, Lauf erledigt ----------
$idLT = $eng->ausloesen($neueDef(['name' => 'Langer Titel', 'schritte' => [['typ' => 'aufgabe', 'projekt_id' => $projId, 'titel' => str_repeat('{lieferant}', 13)]]]), $neueBestellung(), $adminId);
$eng->ausfuehren((int)$idLT, $admin, 'Admin');
$lLT = $eng->lauf((int)$idLT);
pruefe($lLT['status'] === 'erledigt' && $lLT['schritte'][0]['status'] === 'erledigt' && mb_strlen(str_repeat('Stahlwerk Nord GmbH', 13)) > 190
    && count(array_filter($projekte->aufgaben($projId), fn($a) => mb_strlen($a['titel']) === 190)) === 1, 'Aufgabentitel über 190 Zeichen wird gekürzt, der Lauf gelingt');

// ---------- Zähler und Liste: nur sichtbare eigene Läufe, unsichtbare verbrauchen das Limit nicht ----------
$crmE = new Crm($pdo, $org);
$chanceDef = $neueDef(['name' => 'Chance gewonnen', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [['typ' => 'hinweis', 'text' => 'Gewonnen {titel}']]]);
$ch1 = $crmE->speichern(null, ['titel' => 'Chance eins', 'phase' => 'gewonnen', 'wert' => '100,00']);
$ch2 = $crmE->speichern(null, ['titel' => 'Chance zwei', 'phase' => 'gewonnen', 'wert' => '100,00']);
$idC1 = $eng->ausloesen($chanceDef, $ch1, $adminId);
$idC2 = $eng->ausloesen($chanceDef, $ch2, $adminId);
$eng->ausfuehren((int)$idC1, $admin, 'Admin'); // erledigt: rangiert in der Liste ganz hinten
$orgAppsE = Apps::freigeschaltet($orgs->nachId($org));
$ben->aendern($mitId, $mitDaten(array_values(array_diff($orgAppsE, ['bestellungen']))), $orgAppsE);
$ohneE = Apps::mitBenutzer($orgs->nachId($org), $ben->nachId($mitId));
$ben->aendern($mitId, $mitDaten($orgAppsE), $orgAppsE);
$mitE = Apps::mitBenutzer($orgs->nachId($org), $ben->nachId($mitId));
$offeneAlle = count(array_filter($eng->liste($mitE), fn($z) => in_array($z['status'], ['zu_pruefen', 'fehler'], true)));
pruefe($eng->anzahlOffen($mitE) === $offeneAlle && $eng->anzahlOffen($ohneE) === count(array_filter($eng->liste($ohneE), fn($z) => in_array($z['status'], ['zu_pruefen', 'fehler'], true)))
    && $eng->anzahlOffen($ohneE) >= 1 && $eng->anzahlOffen($ohneE) < $offeneAlle, 'WorkflowEngine::anzahlOffen zählt nur sichtbare eigene Läufe in „zu prüfen“/„Fehler“');
$begrenzt = $eng->liste($ohneE, 1);
pruefe(count($begrenzt) === 1 && (int)$begrenzt[0]['id'] === (int)$idC2, 'Unsichtbare Läufe verbrauchen das Limit der Liste nicht');
pruefe(count($eng->liste($mitE, 2)) === 2 && $eng->liste($mitE)[0]['status'] !== 'erledigt', 'Liste mit Limit und ohne: Reihenfolge unverändert');

// ---------- Ungültiges UTF-8 im Namen oder Text: ersetzt, nie false gespeichert ----------
$wdU = $wd->nachId($wd->speichern(null, ['name' => "Rohr\xB1leitung", 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug',
    'schritte' => [['typ' => 'hinweis', 'text' => "Zeichen \xB1 {nummer}"]]], $admin));
pruefe(str_contains($wdU['schritte'][0]['text'], "\u{FFFD}") && str_contains($wdU['schritte'][0]['text'], '{nummer}'), 'Definition mit ungültigem UTF-8 im Text: Zeichen ersetzt statt false gespeichert');
$idU = $eng->ausloesen($wdU, $neueBestellung(), $adminId);
$lU = $idU !== null ? $eng->lauf((int)$idU) : null;
pruefe($lU !== null && is_array($lU['definition']) && str_contains($lU['definition']['name'], "\u{FFFD}") && str_contains($lU['schritte'][0]['vorschau'], 'BE-'), 'Schnappschuss mit ungültigem UTF-8 im Namen: lesbar, Zeichen ersetzt');
