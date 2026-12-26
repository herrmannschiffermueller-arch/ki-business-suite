<?php
// Lizenzpakete und freigeschaltete Apps je Organisation: je Organisation ein Paket nach Rechtsform, KI-Assistent immer an,
// Zuordnung der Seiten, Mail an den Administrator, Rechnung ohne FIBU, KI-Assistent und Suche ohne abgeschaltete Apps
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'freischalt', 'euer');
$orgZeile = fn() => (new Organisationen($pdo))->nachId($org);

// Pakete
pruefe(array_keys(Apps::PAKETE) === ['komplett', 'verein'], 'Zwei Lizenzpakete');
pruefe(Apps::PAKETE['komplett'][2] === array_values(array_diff(array_keys(Apps::SCHALTBAR), ['mitglieder'])), 'Komplettes Paket: alle Apps außer Mitglieder');
pruefe(Apps::appsDerPakete(['verein']) === ['fibu', 'archiv', 'rechnungen', 'kontakte', 'projekte', 'reisekosten', 'personal', 'mitglieder', 'finanzcontrolling', 'projektcontrolling', 'wissen'], 'Vereinsverwaltung mit Archiv, Controlling und Wissen');
pruefe(Apps::paketFuer('e. V.') === 'verein' && Apps::paketFuer('GmbH') === 'komplett' && Apps::paketFuer('') === 'komplett', 'Paket nach Rechtsform');
pruefe(!isset(Apps::SCHALTBAR['webagent']) && Apps::an(['apps_aus' => 'fibu', 'paket' => 'komplett'], 'webagent') && Apps::ausPfad('einstellungen/webagent.php') === null,
    'KI-Assistent ist nicht schaltbar und immer freigeschaltet');
pruefe(Apps::pakete('komplett,xyz') === ['komplett'] && Apps::pakete('finanzen,arbeit') === [] && Apps::pakete(null) === [], 'Unbekannte Paketschlüssel werden verworfen');
pruefe(Apps::paketOhne('verein') === ['lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben', 'crm', 'marketing', 'agil', 'fahrtenbuch', 'vertriebscontrolling'] && Apps::paketOhne('komplett') === [], 'Mit Vereinsverwaltung keine weiteren Apps');

// Auswahl prüfen: genau ein Paket
erwarteFehler(fn() => Apps::auswahlPruefen([]), 'genau ein Paket', 'Ohne Paket keine Auswahl');
erwarteFehler(fn() => Apps::auswahlPruefen(['verein', 'komplett']), 'genau ein Paket', 'Nicht beide Pakete');
pruefe(Apps::auswahlPruefen(['x', 'komplett']) === ['komplett'], 'Auswahl bereinigt');

// Speichern
[$vorher, $nachher] = Apps::paketeSpeichern($pdo, $org, ['verein']);
$weg = implode(',', Apps::paketOhne('verein'));
pruefe($orgZeile()['paket'] === 'verein' && $orgZeile()['apps_aus'] === $weg, 'Gespeichert: Paket und abgeleitete abgeschaltete Apps');
pruefe(!Apps::an($orgZeile(), 'crm') && Apps::an($orgZeile(), 'archiv') && Apps::an($orgZeile(), 'mitglieder'), 'Nur die Apps des Pakets sind an');
pruefe($nachher === Apps::appsDerPakete(['verein']) && count($vorher) === 22, 'Vorher/Nachher für die Mail');
pruefe(Apps::aus(' crm , xyz,fibu') === ['fibu', 'crm'], 'Spaltenwert wird robust gelesen');
erwarteFehler(fn() => Apps::paketeSpeichern($pdo, 999999, ['komplett']), 'existiert nicht', 'Unbekannte Organisation abgelehnt');
pruefe(Apps::an(['apps_aus' => 'fibu,archiv', 'paket' => 'komplett'], 'fibu'), 'Apps des gebuchten Pakets sind immer an');

// Zuordnung von Seiten zu Apps (zentrale Sperre in appSperrePruefen)
pruefe(Apps::ausPfad('fibu/buchen.php') === 'fibu' && Apps::ausPfad('crm/phase.php') === 'crm', 'Seiten der App-Ordner werden erkannt');
pruefe(Apps::ausPfad('projekte/agil/api.php') === 'agil' && Apps::ausPfad('projekte/status.php') === 'projekte', 'Agile Projekte haben eine eigene Zuordnung');
pruefe(Apps::ausPfad('index.php') === null && Apps::ausPfad('plattform/index.php') === null && Apps::ausPfad('fibu') === null && Apps::ausPfad('webagent/index.php') === null,
    'Übersicht, Plattform und KI-Assistent gehören zu keiner schaltbaren App');
pruefe(Apps::ausPfad('rechnungen\\pdf.php') === 'rechnungen', 'Windows-Pfadtrenner');

// Anmeldung liefert die abgeschalteten Apps mit (für die zentrale Sperre)
$_SESSION = ['benutzer_id' => $admin, 'org_id' => $org, 'zuletzt' => time()];
$ich = (new Auth($pdo))->aktuell();
pruefe($ich !== null && !Apps::an($ich, 'crm') && Apps::an($ich, 'fibu'), 'Auth::aktuell() kennt die freigeschalteten Apps');
$_SESSION = [];

// Mail an den Administrator
$p = new Plattform($pdo);
$o = $p->organisation($org);
$mail = Plattform::appsMail($o, $o['admin'], $vorher, $nachher, 'https://example.test/anmelden.php');
$angaben = array_column($mail['angaben'], 1, 0);
pruefe(str_contains($mail['betreff'], 'Paket') && str_contains($mail['anrede'], 'Admin freischalt'), 'Mail mit Betreff und Anrede');
pruefe($angaben['Verfügbare Apps'] === Apps::verfuegbarText($nachher) && str_contains($angaben['Verfügbare Apps'], 'KI-Assistent'), 'Mail nennt die verfügbaren Apps samt KI-Assistent');
pruefe($angaben['Nicht mehr verfügbar'] === implode(', ', Apps::namen(array_values(array_diff($vorher, $nachher)))) && $angaben['Neu freigeschaltet'] === 'Mitglieder', 'Mail nennt weggefallene und neue Apps');
pruefe(str_contains(MailVorlage::text($mail), 'bleiben vollständig'), 'Hinweis: Daten bleiben erhalten');
$wieder = Plattform::appsMail($o, $o['admin'], $nachher, Apps::appsDerPakete(['komplett']), 'https://example.test/anmelden.php');
pruefe(array_column($wieder['angaben'], 1, 0)['Neu freigeschaltet'] === implode(', ', Apps::namen(array_values(array_diff(Apps::appsDerPakete(['komplett']), $nachher)))), 'Mail nennt neu freigeschaltete Apps');
$preisMail = MailVorlage::text(Plattform::appsMail($o, $o['admin'], $nachher, $nachher, 'https://example.test/anmelden.php'));
pruefe(str_contains($preisMail, 'Preise') && !str_contains($preisMail, 'freigeschalteten Apps'), 'Nur Preise geändert: die Mail sagt das');
pruefe(in_array($org, array_map(fn($x) => (int)$x['id'], array_filter($p->organisationen(), fn($x) => $x['paket'] === 'verein'))), 'Plattform-Liste enthält das Paket');

// Rechnung bezahlt ohne FIBU: nur Status, keine Buchung
// Ohne Paket entscheidet apps_aus: so lassen sich einzelne Apps für die Querbezüge abschalten
$pdo->prepare("UPDATE kbs_organisationen SET paket = NULL, apps_aus = ? WHERE id = ?")
    ->execute(['fibu,archiv,rechnungen,lieferanten,anfragen,ausschreibungen,bestellungen,eingangsrechnungen,vertraege,ausgaben,projekte,agil,fahrtenbuch,personal,mitglieder,finanzcontrolling,vertriebscontrolling,projektcontrolling,wissen', $org]);
$k = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Ohne-FIBU AG', 'strasse' => 'Weg 2', 'plz' => '91541', 'ort' => 'Rothenburg']);
$pdo->prepare("UPDATE kbs_organisationen SET steuernummer = ? WHERE id = ?")->execute([Tresor::zu($org, '203/999/00000'), $org]);
$r = new Rechnungen($pdo, $org);
$rid = $r->entwurfSpeichern(null, ['kontakt_id' => $k, 'datum' => '2026-11-10'], [['text' => 'Beratung', 'menge' => '1', 'einzelpreis' => '100', 'ust_satz' => 19]]);
$r->stellen($rid);
$r->bezahlt($rid, '2026-11-20');
pruefe($r->nachId($rid)['status'] === 'bezahlt', 'Rechnung ohne FIBU als bezahlt markiert');
pruefe((new Euer($pdo, $org))->auswertung(2026)['summe_einnahmen'] === 0, 'Ohne FIBU wird nichts gebucht');

// KI-Assistent: Werkzeuge und Suche nur für freigeschaltete Apps
$werkzeuge = array_column(Agent::werkzeugeFuer($orgZeile()), 'name');
pruefe(!in_array('fibu_kennzahlen', $werkzeuge, true) && !in_array('projekte_uebersicht', $werkzeuge, true) && !in_array('aufgabe_anlegen', $werkzeuge, true),
    'Werkzeuge abgeschalteter Apps werden nicht angeboten');
pruefe(in_array('crm_uebersicht', $werkzeuge, true) && in_array('organisation_durchsuchen', $werkzeuge, true), 'Übrige Werkzeuge bleiben');
$agent = new Agent($pdo, $org, $admin);
erwarteFehler(fn() => $agent->ausfuehren('fibu_kennzahlen', ['jahr' => 2026]), 'nicht freigeschaltet', 'Werkzeug einer abgeschalteten App wird nicht ausgeführt');
(new Projekte($pdo, $org))->speichern(null, ['name' => 'Ohne-FIBU Projekt', 'status' => 'aktiv']);
$treffer = json_decode($agent->ausfuehren('organisation_durchsuchen', ['begriff' => 'Ohne-FIBU']), true);
pruefe(isset($treffer['kontakte']) && !isset($treffer['projekte']), 'Suche lässt abgeschaltete Bereiche aus');
$hilfe = array_column(json_decode($agent->ausfuehren('suite_hilfe', ['frage' => '']), true), 'thema');
pruefe(!in_array('FIBU', $hilfe, true) && !in_array('Projekte', $hilfe, true) && in_array('CRM', $hilfe, true) && in_array('KI-Assistent', $hilfe, true), 'Hilfe ohne Themen abgeschalteter Apps');
$lokal = (new AgentLokal($agent))->antworten('Wie hoch ist der Gewinn?');
pruefe(!str_contains($lokal['antwort'], '**FIBU'), 'Lokaler Agent zeigt keine FIBU-Übersicht ohne FIBU');

// Wieder alles an
Apps::paketeSpeichern($pdo, $org, ['komplett']);
pruefe($orgZeile()['apps_aus'] === 'mitglieder' && Apps::an($orgZeile(), 'agil') && !Apps::an($orgZeile(), 'mitglieder'), 'Komplettes Paket: alle Apps außer Mitglieder');
