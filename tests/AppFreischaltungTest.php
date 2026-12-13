<?php
// Lizenzpakete und freigeschaltete Apps je Organisation: Pakete speichern, Vereinsverwaltung abschließend, Zusatz Archiv,
// KI-Assistent immer an, Zuordnung der Seiten, Mail an den Administrator, Rechnung ohne FIBU, KI-Assistent und Suche ohne
// abgeschaltete Apps, Umstellung bisheriger Einzel-Apps auf Pakete
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'freischalt', 'euer');
$orgZeile = fn() => (new Organisationen($pdo))->nachId($org);

// Pakete
pruefe(array_keys(Apps::PAKETE) === ['finanzen', 'vertrieb', 'arbeit', 'controlling', 'wissen', 'verein'], 'Sechs Lizenzpakete');
pruefe(Apps::PAKETE['finanzen'][2] === ['fibu', 'archiv', 'rechnungen', 'lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben'] && Apps::PAKETE['vertrieb'][2] === ['crm', 'kontakte', 'marketing']
    && Apps::PAKETE['arbeit'][2] === ['projekte', 'agil', 'fahrtenbuch', 'personal'], 'Finanzen, Vertrieb und Arbeit mit ihren Apps');
pruefe(!isset(Apps::SCHALTBAR['webagent']) && Apps::an(['apps_aus' => 'fibu', 'paket' => 'vertrieb'], 'webagent') && Apps::ausPfad('einstellungen/webagent.php') === null,
    'KI-Assistent ist nicht schaltbar und immer freigeschaltet');
pruefe(Apps::pakete('arbeit, finanzen,xyz') === ['finanzen', 'arbeit'] && Apps::pakete(['verein', 'finanzen']) === ['verein'] && Apps::pakete(null) === [],
    'Pakete werden bereinigt, die Vereinsverwaltung bleibt allein');
pruefe(Apps::appsDerPakete(['vertrieb', 'finanzen']) === ['fibu', 'archiv', 'rechnungen', 'lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben', 'crm', 'kontakte', 'marketing'], 'Apps der Pakete in fester Reihenfolge');
pruefe(Apps::appsDerPakete(['verein'], ['archiv', 'crm']) === ['fibu', 'archiv', 'rechnungen', 'kontakte', 'projekte', 'personal', 'mitglieder'], 'Zusatz nur, wenn zum Paket buchbar');
pruefe(Apps::paketOhne('verein') === ['lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben', 'crm', 'marketing', 'agil', 'fahrtenbuch', 'vertriebscontrolling'] && Apps::paketOhne('finanzen,arbeit') === [], 'Mit Vereinsverwaltung keine Apps anderer Pakete');

// Auswahl prüfen
erwarteFehler(fn() => Apps::auswahlPruefen([]), 'mindestens ein Paket', 'Ohne Paket keine Auswahl');
erwarteFehler(fn() => Apps::auswahlPruefen(['verein', 'finanzen']), 'abschließend', 'Vereinsverwaltung nicht mit anderen Paketen');
pruefe(Apps::auswahlPruefen(['arbeit', 'x', 'finanzen'], ['archiv']) === [['finanzen', 'arbeit'], []], 'Auswahl bereinigt, Archiv-Zusatz nur zur Vereinsverwaltung');
pruefe(Apps::auswahlPruefen(['verein'], ['archiv', 'crm']) === [['verein'], ['archiv']], 'Vereinsverwaltung mit Archiv');

// Speichern
[$vorher, $nachher] = Apps::paketeSpeichern($pdo, $org, ['vertrieb', 'finanzen']);
pruefe($orgZeile()['paket'] === 'finanzen,vertrieb' && $orgZeile()['apps_aus'] === 'projekte,agil,fahrtenbuch,personal,mitglieder,finanzcontrolling,vertriebscontrolling,projektcontrolling,wissen', 'Gespeichert: Pakete und abgeleitete abgeschaltete Apps');
pruefe(!Apps::an($orgZeile(), 'projekte') && !Apps::an($orgZeile(), 'agil') && Apps::an($orgZeile(), 'marketing') && Apps::an($orgZeile(), 'archiv'), 'Nur die Apps der Pakete sind an');
pruefe($nachher === ['fibu', 'archiv', 'rechnungen', 'lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben', 'crm', 'kontakte', 'marketing'] && count($vorher) === 21, 'Vorher/Nachher für die Mail');
pruefe(Apps::aus(' crm , xyz,fibu') === ['fibu', 'crm'], 'Spaltenwert wird robust gelesen');
erwarteFehler(fn() => Apps::paketeSpeichern($pdo, 999999, ['finanzen']), 'existiert nicht', 'Unbekannte Organisation abgelehnt');
pruefe(Apps::an(['apps_aus' => 'fibu,archiv', 'paket' => 'finanzen'], 'fibu'), 'Apps eines gebuchten Pakets sind immer an');
pruefe(Apps::gebuchterZusatz(['apps_aus' => '', 'paket' => 'verein']) === ['archiv', 'finanzcontrolling', 'projektcontrolling', 'wissen']
    && Apps::gebuchterZusatz(['apps_aus' => 'archiv,finanzcontrolling,projektcontrolling,wissen', 'paket' => 'verein']) === []
    && !Apps::an(['apps_aus' => 'archiv,crm', 'paket' => 'verein'], 'archiv'), 'Archiv-Zusatz zur Vereinsverwaltung über apps_aus');

// Umstellung bisheriger Einzel-Apps auf Pakete
pruefe(Apps::paketeAusApps(['apps_aus' => 'archiv,rechnungen,kontakte,crm,marketing,agil,fahrtenbuch,personal,mitglieder', 'paket' => null]) === [['finanzen', 'arbeit'], []],
    'Umstellung: ein Paket, wenn mindestens eine seiner Apps an war');
pruefe(Apps::paketeAusApps(['apps_aus' => 'crm,marketing,agil,fahrtenbuch', 'paket' => 'verein']) === [['verein'], ['archiv']]
    && Apps::paketeAusApps(['apps_aus' => 'archiv,crm', 'paket' => 'verein']) === [['verein'], []], 'Umstellung: Vereine behalten Paket und Archiv');

// Zuordnung von Seiten zu Apps (zentrale Sperre in appSperrePruefen)
pruefe(Apps::ausPfad('fibu/buchen.php') === 'fibu' && Apps::ausPfad('crm/phase.php') === 'crm', 'Seiten der App-Ordner werden erkannt');
pruefe(Apps::ausPfad('projekte/agil/api.php') === 'agil' && Apps::ausPfad('projekte/status.php') === 'projekte', 'Agile Projekte haben eine eigene Zuordnung');
pruefe(Apps::ausPfad('index.php') === null && Apps::ausPfad('plattform/index.php') === null && Apps::ausPfad('fibu') === null && Apps::ausPfad('webagent/index.php') === null,
    'Übersicht, Plattform und KI-Assistent gehören zu keiner schaltbaren App');
pruefe(Apps::ausPfad('rechnungen\\pdf.php') === 'rechnungen', 'Windows-Pfadtrenner');

// Anmeldung liefert die abgeschalteten Apps mit (für die zentrale Sperre)
$_SESSION = ['benutzer_id' => $admin, 'org_id' => $org, 'zuletzt' => time()];
$ich = (new Auth($pdo))->aktuell();
pruefe($ich !== null && !Apps::an($ich, 'projekte') && Apps::an($ich, 'crm'), 'Auth::aktuell() kennt die freigeschalteten Apps');
$_SESSION = [];

// Mail an den Administrator
$p = new Plattform($pdo);
$o = $p->organisation($org);
$mail = Plattform::appsMail($o, $o['admin'], $vorher, $nachher, 'https://example.test/anmelden.php');
$angaben = array_column($mail['angaben'], 1, 0);
pruefe(str_contains($mail['betreff'], 'Pakete') && str_contains($mail['anrede'], 'Admin freischalt'), 'Mail mit Betreff und Anrede');
pruefe($angaben['Verfügbare Apps'] === 'Übersicht, FIBU, Archiv, Rechnungen, Lieferanten, Anfragen, Ausschreibungen, Bestellungen, Eingangsrechnungen, Verträge, Ausgaben, CRM, Kontakte, Marketing, Kommunikation, KI-Assistent, Taschenrechner, Notizblock, Einstellungen', 'Mail nennt die verfügbaren Apps samt KI-Assistent');
pruefe($angaben['Nicht mehr verfügbar'] === 'Projekte, Agile Projekte, Fahrtenbuch, Personal, Finanzcontrolling, Vertriebscontrolling, Projektcontrolling, Wissensdatenbank' && !isset($angaben['Neu freigeschaltet']), 'Mail nennt die weggefallenen Apps');
pruefe(str_contains(MailVorlage::text($mail), 'bleiben vollständig'), 'Hinweis: Daten bleiben erhalten');
$wieder = Plattform::appsMail($o, $o['admin'], $nachher, Apps::appsDerPakete(['finanzen', 'vertrieb', 'arbeit']), 'https://example.test/anmelden.php');
pruefe(array_column($wieder['angaben'], 1, 0)['Neu freigeschaltet'] === 'Projekte, Agile Projekte, Fahrtenbuch, Personal', 'Mail nennt neu freigeschaltete Apps');
// Rücknahme einer vorgemerkten Abbestellung: kein „geänderte Preise ab sofort“
$alle = Apps::appsDerPakete(['finanzen', 'vertrieb']);
$zurueck = Plattform::appsMail($o, $o['admin'], $alle, $alle, 'https://example.test/anmelden.php', null, null, [], ['crm'], [], false);
$zurueckText = MailVorlage::text($zurueck);
pruefe(str_contains($zurueckText, 'Die vorgemerkte Änderung entfällt.') && !str_contains($zurueckText, 'Preise') && !str_contains($zurueckText, 'ab sofort')
    && array_column($zurueck['angaben'], 1, 0)['Vorgemerkte Änderung zurückgenommen'] === 'CRM bleibt gebucht', 'Mail bei zurückgenommener Abbestellung');
pruefe(str_contains(MailVorlage::text(Plattform::appsMail($o, $o['admin'], $alle, $alle, 'https://example.test/anmelden.php', null, null, [], ['crm'], [], true)),
    'Geänderte Preise gelten ab sofort.'), 'Mit geänderten Preisen nennt die Mail beides');
$verworfen = Plattform::appsMail($o, $o['admin'], $alle, $alle, 'https://example.test/anmelden.php', null, null, [], ['mitglieder'], [], false);
pruefe(array_column($verworfen['angaben'], 1, 0)['Vorgemerkte Änderung zurückgenommen'] === 'Mitglieder wird nicht freigeschaltet', 'Verworfene Vormerkung einer künftigen App');
// Nur Preise geändert, während eine Abbestellung vorgemerkt bleibt: die Mail nennt die Preisänderung
$preisUndVormerkung = fn(bool $preise) => MailVorlage::text(Plattform::appsMail($o, $o['admin'], $alle, $alle, 'https://example.test/anmelden.php', null, '2028-01-12', ['crm'], [], [], $preise));
pruefe(str_contains($preisUndVormerkung(true), 'Geänderte Preise gelten ab sofort.') && !str_contains($preisUndVormerkung(false), 'Geänderte Preise'), 'Preisänderung neben bestehender Vormerkung');
// Vorgemerkter Wechsel zur Vereinsverwaltung: auch die dann neuen Apps stehen in der Mail
$verein = Plattform::appsMail($o, $o['admin'], $alle, $alle, 'https://example.test/anmelden.php', null, '2028-01-12', ['crm', 'marketing'], [], ['mitglieder'], false);
$vereinAngaben = array_column($verein['angaben'], 1, 0);
pruefe(($vereinAngaben['Neu ab dem 12.01.2028'] ?? '') === 'Mitglieder' && $vereinAngaben['Abbestellt zum 12.01.2028'] === 'CRM, Marketing'
    && str_contains(MailVorlage::text($verein), 'ab dem 12.01.2028') && !str_contains(MailVorlage::text($verein), 'Preise'), 'Mail beim Wechsel zur Vereinsverwaltung nennt kommende und entfallende Apps');
pruefe(in_array($org, array_map(fn($x) => (int)$x['id'], array_filter($p->organisationen(), fn($x) => $x['paket'] === 'finanzen,vertrieb'))), 'Plattform-Liste enthält die Pakete');

// Rechnung bezahlt ohne FIBU: nur Status, keine Buchung
Apps::paketeSpeichern($pdo, $org, ['vertrieb']);
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = CONCAT(apps_aus, ',rechnungen') WHERE id = ?")->execute([$org]);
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
Apps::paketeSpeichern($pdo, $org, ['finanzen', 'vertrieb', 'arbeit']);
pruefe($orgZeile()['apps_aus'] === 'mitglieder,finanzcontrolling,vertriebscontrolling,projektcontrolling,wissen' && Apps::an($orgZeile(), 'agil') && !Apps::an($orgZeile(), 'mitglieder'), 'Drei Pakete: alle Apps außer Mitglieder');
