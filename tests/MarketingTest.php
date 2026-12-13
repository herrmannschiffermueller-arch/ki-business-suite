<?php
// App Marketing: Kampagnen, Empfänger (Kontakte und CSV), KI-Entwürfe über den KI-Assistenten, Versand, Sperrliste,
// Öffnungen, Antworten mit CRM-Verlauf, Follow-ups, Mandantentrennung
$pdo = Db::get();
[$oa, $ua] = testOrg($pdo, 'mkt-a', 'euer');
[$ob, $ub] = testOrg($pdo, 'mkt-b', 'euer');
$mA = new Marketing($pdo, $oa);
$mB = new Marketing($pdo, $ob);
$kontakteA = new Kontakte($pdo, $oa);

$gesendet = [];
MarketingMail::$abfangen = function (array $mail) use (&$gesendet): void {
    $gesendet[] = $mail;
};

// App-Schalter: Marketing nur mit Kontakte
pruefe(isset(Apps::SCHALTBAR['marketing']) && Apps::ausPfad('marketing/index.php') === 'marketing', 'App Marketing ist schaltbar');
pruefe(Apps::PAKETE['vertrieb'][2] === ['crm', 'kontakte', 'marketing'], 'Marketing gehört mit Kontakte zum Paket Vertrieb');
pruefe(!Apps::an(['apps_aus' => 'kontakte'], 'marketing'), 'Ohne Kontakte ist Marketing aus');

// Kampagne anlegen
erwarteFehler(fn() => $mA->kampagneSpeichern(null, ['name' => ''], $ua), 'Namen', 'Kampagne braucht einen Namen');
erwarteFehler(fn() => $mA->kampagneSpeichern(null, ['name' => 'X', 'followup' => 1, 'followup_tage' => 3], $ua), 'Follow-ups', 'Follow-up braucht einen Text');
$kid = $mA->kampagneSpeichern(null, ['name' => 'Frühjahrsaktion', 'briefing' => 'Neue Wartungsverträge vorstellen.',
    'betreff_vorlage' => 'Wartung für {firma}', 'text_vorlage' => "{anrede},\n\nwir haben ein Angebot für {firma}.",
    'followup' => 1, 'followup_tage' => 7, 'followup_text' => "{anrede},\n\nkurze Nachfrage zu unserer Mail.", 'tracking' => 1], $ua);
$k = $mA->kampagne($kid);
pruefe($k['name'] === 'Frühjahrsaktion' && (int)$k['followup_tage'] === 7 && (int)$k['tracking'] === 1, 'Kampagne gespeichert');
$rohDb = Db::verbinden(TEST_DB_NAME);
$rohDb->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]); // liest ohne Entschlüsseln
$roh = $rohDb->query("SELECT name FROM kbs_mkt_kampagnen WHERE id = $kid")->fetchColumn();
pruefe(Tresor::istVerschluesselt($roh), 'Kampagnenname steht verschlüsselt in der Datenbank');
pruefe($mB->kampagne($kid) === null, 'Andere Organisation sieht die Kampagne nicht');

// Empfänger aus Kontakten
$firma = $kontakteA->speichern(null, ['typ' => 'firma', 'firmenname' => 'Müller Haustechnik']);
$p1 = $kontakteA->speichern(null, ['typ' => 'person', 'anrede' => 'Frau', 'vorname' => 'Eva', 'nachname' => 'Müller', 'email' => 'eva@mueller.test', 'firma_id' => $firma]);
$p2 = $kontakteA->speichern(null, ['typ' => 'person', 'vorname' => 'Ohne', 'nachname' => 'Mail']);
$fremd = (new Kontakte($pdo, $ob))->speichern(null, ['typ' => 'person', 'nachname' => 'Fremd', 'email' => 'fremd@b.test']);
[$neu, $weg] = $mA->kontakteHinzufuegen($kid, [$p1, $p2, $fremd, $p1]);
pruefe($neu === 1 && $weg === 2, 'Nur eigene Kontakte mit E-Mail, keine Doppelten');

// CSV-Import
$csv = "\xEF\xBB\xBFE-Mail;Vorname;Nachname;Firma;Position\njan@schmidt.test;Jan;Schmidt;Schmidt GmbH;Einkauf\neva@mueller.test;Eva;Müller;;\nkaputt;X;Y;;\n";
$zeilen = MarketingCsv::lesen($csv);
pruefe(count($zeilen) === 3 && $zeilen[0]['firma'] === 'Schmidt GmbH' && $zeilen[1]['nachname'] === 'Müller', 'CSV mit BOM und Semikolon gelesen');
pruefe(MarketingCsv::lesen(mb_convert_encoding("Mail,Name\nx@y.test,Größe\n", 'Windows-1252', 'UTF-8'))[0]['nachname'] === 'Größe', 'CSV in Windows-1252 mit Komma');
erwarteFehler(fn() => MarketingCsv::lesen("Name;Firma\nA;B\n"), 'E-Mail', 'CSV ohne E-Mail-Spalte wird abgelehnt');
$imp = $mA->csvImportieren($kid, $zeilen);
pruefe($imp['angelegt'] === 1 && $imp['vorhanden'] === 1 && $imp['empfaenger'] === 1 && count($imp['fehler']) === 1, 'CSV: neuer Kontakt angelegt, vorhandener genutzt, Fehler gemeldet');
$jan = array_values(array_filter($kontakteA->liste('Schmidt', 'person'), fn($x) => $x['email'] === 'jan@schmidt.test'))[0] ?? null;
pruefe($jan !== null && $jan['firma_id'] !== null && $jan['position'] === 'Einkauf', 'Kontakt aus CSV mit Firma und Position');

// Platzhalter und Entwurf aus Vorlage (lokaler Modus)
$liste = $mA->empfaenger($kid);
$eva = array_values(array_filter($liste, fn($e) => $e['email'] === 'eva@mueller.test'))[0];
$janE = array_values(array_filter($liste, fn($e) => $e['email'] === 'jan@schmidt.test'))[0];
$orgA = (new Organisationen($pdo))->nachId($oa);
pruefe(!MarketingAgent::verfuegbar($orgA), 'Lokaler Modus: KI-Agent nicht verfügbar');
$v = $mA->entwurfAusVorlage($k, $eva);
pruefe($v['betreff'] === 'Wartung für Müller Haustechnik' && str_starts_with($v['text'], 'Sehr geehrte Frau Müller,'), 'Entwurf aus Vorlage mit Platzhaltern');
pruefe(str_starts_with($mA->einsetzen('{anrede}', $janE), 'Guten Tag Jan Schmidt'), 'Anrede ohne Geschlecht: Guten Tag Vorname Nachname');

// KI-Entwurf über den KI-Assistenten (Attrappe)
$antworten = [];
$anfragen = [];
$attrappe = new class ($antworten, $anfragen) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
Agent::schluesselSpeichern($pdo, $oa, 'mistral', 'test-schluessel-123', 'mistral-large-latest');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$oa]);
pruefe(MarketingAgent::verfuegbar((new Organisationen($pdo))->nachId($oa)), 'Mit KI-Modell ist der Marketing-Agent verfügbar');
$antworten = [
    ['content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'kontakte_suchen', 'input' => ['suche' => 'Müller']]], 'stop_reason' => 'tool_use'],
    ['content' => [['type' => 'tool_use', 'id' => 't2', 'name' => 'notiz_anlegen', 'input' => ['kontakt_id' => $p1, 'text' => 'x']]], 'stop_reason' => 'tool_use'],
    ['content' => [['type' => 'tool_use', 'id' => 't3', 'name' => 'entwurf_speichern', 'input' => ['betreff' => 'Wartung bei Müller', 'text' => "Sehr geehrte Frau Müller,\n\nkurz zu unserem Angebot."]]], 'stop_reason' => 'tool_use'],
];
$ma = new MarketingAgent($pdo, $oa, $ua, $attrappe);
$entwurf = $ma->entwurf($k, $eva, $mA->platzhalterWerte($eva));
pruefe($entwurf['betreff'] === 'Wartung bei Müller' && str_contains($entwurf['text'], 'Angebot'), 'KI-Agent liefert den Entwurf über entwurf_speichern');
$namen = array_column($anfragen[0]['tools'], 'name');
pruefe(in_array('kontakte_suchen', $namen, true) && in_array('entwurf_speichern', $namen, true) && !in_array('notiz_anlegen', $namen, true) && !in_array('aufgabe_anlegen', $namen, true),
    'Marketing-Agent nutzt die lesenden Werkzeuge des KI-Assistenten, keine schreibenden');
$ergebnisT1 = $anfragen[1]['messages'][2]['content'][0];
pruefe($ergebnisT1['type'] === 'tool_result' && str_contains($ergebnisT1['content'], 'eva@mueller.test'), 'Werkzeug des KI-Assistenten liefert Kontaktdaten');
$ergebnisT2 = $anfragen[2]['messages'][4]['content'][0];
pruefe(!empty($ergebnisT2['is_error']) && count((new Crm($pdo, $oa))->aktivitaeten(null, $p1)) === 0, 'Schreibendes Werkzeug wird im Marketing abgelehnt');
pruefe(str_contains($anfragen[0]['system'], 'Marketing') && str_contains($anfragen[0]['messages'][0]['content'][0]['text'], 'Neue Wartungsverträge'), 'Marketing-Rolle und Briefing im Auftrag');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'v1', 'name' => 'entwurf_speichern', 'input' => ['betreff' => 'Nachfrage', 'text' => "{anrede},\n\nnur kurz nachgefragt."]]], 'stop_reason' => 'tool_use']];
$vorl = $ma->vorlage($k, true);
pruefe($vorl['text'] === "{anrede},\n\nnur kurz nachgefragt." && str_contains(end($anfragen)['messages'][0]['content'][0]['text'], 'Follow-up'), 'KI-Vorlage für das Follow-up mit Platzhaltern');

// Entwürfe speichern, Versand starten
$mA->entwurfSpeichern((int)$eva['id'], $entwurf['betreff'], $entwurf['text']);
erwarteFehler(fn() => $mA->versandStarten($kid, true), 'fehlt noch ein Entwurf', 'Versand erst, wenn alle Empfänger einen Entwurf haben');
$mA->entwurfSpeichern((int)$janE['id'], 'Hallo', 'Text', true);
erwarteFehler(fn() => $mA->versandStarten($kid, false), 'Einwilligung', 'Versand nur mit Bestätigung der Einwilligung');
erwarteFehler(fn() => $mB->versandStarten($kid, true), 'nicht gefunden', 'Andere Organisation kann nicht senden');
$mA->versandStarten($kid, true);
erwarteFehler(fn() => $mA->kampagneSpeichern($kid, ['name' => 'Neu'], $ua), 'schon gesendet', 'Nach dem Start nicht mehr änderbar');
$schritt = $mA->sendenSchritt($kid, strtotime('2026-12-01 10:00:00'));
pruefe($schritt === ['gesendet' => 1, 'fehler' => 0, 'offen' => 0] && $mA->kampagne($kid)['status'] === 'versendet', 'Versand: ausgelassene bleiben ungesendet, Kampagne versendet');
$mail = $gesendet[0];
pruefe($mail['an'] === 'eva@mueller.test' && $mail['betreff'] === 'Wartung bei Müller', 'Mail an den Empfänger mit dem Entwurf');
pruefe(str_contains($mail['kopf']['List-Unsubscribe'], 'mkt-abmelden.php?t=' . $eva['token']) && $mail['kopf']['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click', 'Abmeldelink als List-Unsubscribe mit One-Click');
pruefe(str_contains($mail['html'], 'mkt-pixel.php?t=' . $eva['token']) && str_contains($mail['text'], 'Mit freundlichen Grüßen') && str_contains($mail['text'], 'Test mkt-a GmbH'), 'Zählpixel bei Tracking, Gruß und Signatur der Organisation');
$akt = (new Crm($pdo, $oa))->aktivitaeten(null, $p1);
pruefe(count($akt) === 1 && $akt[0]['art'] === 'mail' && str_contains($akt[0]['text'], 'Frühjahrsaktion'), 'Versand steht im CRM-Verlauf des Kontakts');

// Öffnung und Abmeldung (öffentlich über das Token)
Marketing::oeffnungMerken($pdo, $eva['token']);
pruefe($mA->empfaengerNachId((int)$eva['id'])['geoeffnet_am'] !== null, 'Öffnung gezählt');
Marketing::oeffnungMerken($pdo, 'kein-token');
$ab = Marketing::abmelden($pdo, $eva['token']);
pruefe($ab !== null && $mA->gesperrt('EVA@mueller.test') && !$mB->gesperrt('eva@mueller.test'), 'Abmeldung sperrt die Adresse nur für die eigene Organisation');
pruefe(Marketing::abmelden($pdo, str_repeat('a', 32)) === null, 'Unbekanntes Token wird ignoriert');

// Neue Kampagne: gesperrte Adresse wird nicht angeschrieben
$kid2 = $mA->kampagneSpeichern(null, ['name' => 'Herbst', 'betreff_vorlage' => 'B', 'text_vorlage' => 'T'], $ua);
$mA->kontakteHinzufuegen($kid2, [$p1]);
pruefe($mA->empfaenger($kid2)[0]['status'] === 'gesperrt', 'Abgemeldete Adresse kommt gesperrt in neue Kampagnen');
erwarteFehler(fn() => $mA->entwurfSpeichern((int)$mA->empfaenger($kid2)[0]['id'], 'B', 'T'), 'abgemeldet', 'Für gesperrte Adressen kein Entwurf');

// Follow-up: nur nach Ablauf, nicht nach Antwort, nicht nach Abmeldung
$mA->entsperren((int)$mA->sperrliste()[0]['id']);
pruefe(!$mA->gesperrt('eva@mueller.test'), 'Adresse wieder entsperrt');
$gesendet = [];
[$anzahlFu] = Marketing::followupsSenden($pdo, strtotime('2026-12-05 10:00:00'));
pruefe($anzahlFu === 0 && $gesendet === [], 'Vor Ablauf kein Follow-up');
[$anzahlFu] = Marketing::followupsSenden($pdo, strtotime('2026-12-08 10:01:00'));
pruefe($anzahlFu === 1 && $gesendet[0]['betreff'] === 'Re: Wartung bei Müller' && str_contains($gesendet[0]['text'], 'Sehr geehrte Frau Müller,'), 'Follow-up nach 7 Tagen mit Platzhaltern');
$gesendet = [];
Marketing::followupsSenden($pdo, strtotime('2026-12-20 10:00:00'));
pruefe($gesendet === [], 'Follow-up nur einmal');

// Antwort erhalten und Verkaufschance
$mA->antwortErhalten((int)$eva['id'], $ua);
pruefe($mA->empfaengerNachId((int)$eva['id'])['geantwortet_am'] !== null, 'Antwort vermerkt');
$cid = $mA->chanceAnlegen((int)$eva['id'], $ua);
$chance = (new Crm($pdo, $oa))->nachId($cid);
pruefe($chance !== null && (int)$chance['kontakt_id'] === $p1 && str_contains($chance['titel'], 'Frühjahrsaktion'), 'Verkaufschance aus der Kampagne angelegt');

// Postfach: Prüfung und Verschlüsselung
erwarteFehler(fn() => MarketingMail::postfachSpeichern($pdo, $oa, ['host' => '127.0.0.1', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'u', 'pass' => 'p', 'absender' => 'a@b.test']), 'Interne', 'Interne SMTP-Adresse abgelehnt');
erwarteFehler(fn() => MarketingMail::postfachSpeichern($pdo, $oa, ['host' => '1.1.1.1', 'port' => 3306, 'sicherheit' => 'tls', 'user' => 'u', 'pass' => 'p', 'absender' => 'a@b.test']), 'Ports', 'Ungewöhnlicher Port abgelehnt');
MarketingMail::postfachSpeichern($pdo, $oa, ['host' => '1.1.1.1', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'u@b.test', 'pass' => 'geheim-pw', 'absender' => 'info@b.test', 'absender_name' => 'Test']);
$org = (new Organisationen($pdo))->nachId($oa);
pruefe(!str_contains((string)$org['mkt_smtp'], 'geheim-pw') && MarketingMail::postfach($org)['pass'] === 'geheim-pw', 'Postfach-Passwort verschlüsselt gespeichert');
MarketingMail::postfachSpeichern($pdo, $oa, ['host' => '1.1.1.1', 'port' => 465, 'sicherheit' => 'ssl', 'user' => 'u@b.test', 'pass' => '', 'absender' => 'info@b.test']);
pruefe(MarketingMail::postfach((new Organisationen($pdo))->nachId($oa))['pass'] === 'geheim-pw', 'Leeres Passwort behält das bisherige');

// Export kennt die neuen Tabellen
$tab = (new OrgExport($pdo, $oa))->tabellen();
pruefe(in_array('kbs_mkt_kampagnen', $tab, true) && in_array('kbs_mkt_sperrliste', $tab, true), 'Export enthält die Marketing-Tabellen');
$sqlE = implode("
", (new OrgExport($pdo, $oa))->sql('kbs_mkt_empfaenger'));
pruefe(str_contains($sqlE, 'eva@mueller.test') && str_contains($sqlE, 'jan@schmidt.test'), 'Empfänger entschlüsselt im Export');
$sqlO = implode("
", (new OrgExport($pdo, $oa))->sql('kbs_organisationen'));
$smtpRoh = (string)$rohDb->query("SELECT mkt_smtp FROM kbs_organisationen WHERE id = $oa")->fetchColumn();
pruefe($smtpRoh !== '' && !str_contains($sqlO, $smtpRoh), 'Postfach-Zugang nicht im Export');

MarketingMail::$abfangen = null;
