<?php
// Microsoft 365 als Konnektorfamilie: Entra-App mit Mandant, Rahmen des Administrators, Auswahl des Benutzers, nur die
// Rechte des Rahmens, Werkzeuge für Teams, Outlook-Mail, Outlook-Kalender und OneDrive (Microsoft als Attrappe)
$pdo = Db::get();
[$msOrg, $msAdmin] = testOrg($pdo, 'konms');
$msNutzer = (new Benutzer($pdo, $msOrg))->anlegen(['name' => 'Nils Nutzer', 'email' => 'nils@konms.test', 'benutzername' => 'nils-konms',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$msLaden = fn(): array => (new Organisationen($pdo))->nachId($msOrg);
$msMandant = '0a1b2c3d-1111-2222-3333-444455556666';
$msApp = ['client_id' => '9f8e7d6c-aaaa-bbbb-cccc-ddddeeeeffff', 'client_secret' => 'ms~geheim.123', 'tenant' => $msMandant];

// ---------- App und Mandant ----------
erwarteFehler(fn() => Konnektor::appSpeichern($pdo, $msOrg, $msAdmin, 'microsoft', $msApp), 'nicht freigeschaltet', 'Microsoft 365 erst nach Freischaltung');
AgentBausteine::setzen($pdo, $msOrg, ['microsoft']);
erwarteFehler(fn() => Konnektor::appSpeichern($pdo, $msOrg, $msAdmin, 'microsoft', ['tenant' => 'common'] + $msApp), 'Verzeichnis-ID', 'Nur ein bestimmter Mandant, nicht „common“');
erwarteFehler(fn() => Konnektor::appSpeichern($pdo, $msOrg, $msAdmin, 'microsoft', ['tenant' => ''] + $msApp), 'Verzeichnis-ID', 'Ohne Mandant nicht');
Konnektor::appSpeichern($pdo, $msOrg, $msAdmin, 'microsoft', $msApp);
pruefe((Konnektor::app($pdo, $msOrg, 'microsoft')['tenant'] ?? '') === $msMandant, 'Mandant gespeichert');
pruefe(Konnektoren::dienst('teams') === 'microsoft' && Konnektoren::dienst('onedrive') === 'microsoft' && Konnektoren::dienst('slack') === 'slack' && Konnektoren::dienst('drive') === null,
    'Die vier Microsoft-Apps gehören zu einer Verbindung');

// ---------- Rahmen und Anmeldung ----------
$msAufrufe = [];
$msAntworten = [];
$msTokenNr = 0;
Konnektor::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$msAufrufe, &$msAntworten, &$msTokenNr, $msMandant): array {
    $msAufrufe[] = compact('methode', 'url', 'kopf', 'body');
    if ($url === "https://login.microsoftonline.com/$msMandant/oauth2/v2.0/token") {
        $msTokenNr++;
        return [200, 'application/json', json_encode(['access_token' => "ms-a$msTokenNr", 'refresh_token' => "ms-r$msTokenNr", 'expires_in' => 3600])];
    }
    if (str_starts_with($url, 'https://graph.microsoft.com/v1.0/me?')) {
        return [200, 'application/json', '{"mail":"nils@firma.example","userPrincipalName":"nils@firma.example"}'];
    }
    return array_shift($msAntworten) ?? [500, 'text/plain', 'unerwartet'];
};
$msZurueck = 'https://suite.test/kommunikation/konnektor-callback.php';
Konnektor::rahmenSetzen($pdo, $msOrg, $msAdmin, 'microsoft', 'outlook', false);
erwarteFehler(fn() => Konnektor::rahmenSetzen($pdo, $msOrg, $msNutzer, 'microsoft', 'outlook', true), 'Administrator', 'Den Rahmen setzt nur ein Administrator');
$msSitzung = [];
$msUrl = Konnektor::anmeldungStarten($pdo, $msLaden(), $msNutzer, 'microsoft', $msSitzung, $msZurueck);
parse_str((string)parse_url($msUrl, PHP_URL_QUERY), $msParam);
$msRechte = explode(' ', $msParam['scope']);
pruefe(str_starts_with($msUrl, "https://login.microsoftonline.com/$msMandant/oauth2/v2.0/authorize?"), 'Anmeldung beim Mandanten der Organisation');
pruefe(in_array('offline_access', $msRechte, true) && in_array('Chat.ReadWrite', $msRechte, true) && in_array('Files.ReadWrite', $msRechte, true)
    && !in_array('Mail.Read', $msRechte, true) && !in_array('Mail.Send', $msRechte, true), 'Die Anmeldung fragt nur die Rechte des Rahmens an (ohne Outlook-Mail)');
Konnektor::anmeldungAbschliessen($pdo, $msLaden(), $msNutzer, $msSitzung, ['state' => $msParam['state'], 'code' => 'c'], $msZurueck);
$msV = Konnektor::verbindung($pdo, $msOrg, $msNutzer, 'microsoft');
parse_str((string)$msAufrufe[0]['body'], $msF);
pruefe($msV['konto'] === 'nils@firma.example' && $msV['teile'] === ['teams', 'outlookkalender', 'onedrive'] && str_contains($msF['scope'], 'offline_access') && !str_contains($msF['scope'], 'Mail.'),
    'Verbunden; die Verbindung kennt ihre Teile, die Token-Anfrage nennt dieselben Rechte');
pruefe(Konnektor::freieTeile($pdo, $msOrg, $msNutzer, 'microsoft') === ['teams', 'outlookkalender', 'onedrive'], 'Frei sind die Teile des Rahmens');

// Später erlaubt: erst nach „Neu verbinden“ nutzbar; die eigene Auswahl bleibt dabei
Konnektor::rahmenSetzen($pdo, $msOrg, $msAdmin, 'microsoft', 'outlook', true);
$msApp2 = Konnektor::app($pdo, $msOrg, 'microsoft');
pruefe(Konnektor::teilZustand($msApp2, Konnektor::verbindung($pdo, $msOrg, $msNutzer, 'microsoft'), 'microsoft', 'outlook') === 'neu'
    && !in_array('outlook', Konnektor::freieTeile($pdo, $msOrg, $msNutzer, 'microsoft'), true), 'Neu erlaubter Teil braucht „Neu verbinden“');
Konnektor::teilSetzen($pdo, $msOrg, $msNutzer, 'microsoft', 'onedrive', false);
pruefe(Konnektor::freieTeile($pdo, $msOrg, $msNutzer, 'microsoft') === ['teams', 'outlookkalender'], 'Der Benutzer sperrt OneDrive für seinen Assistenten');
$msSitzung = [];
Konnektor::anmeldungStarten($pdo, $msLaden(), $msNutzer, 'microsoft', $msSitzung, $msZurueck);
Konnektor::anmeldungAbschliessen($pdo, $msLaden(), $msNutzer, $msSitzung, ['state' => $msSitzung['konnektor_anmeldung']['state'], 'code' => 'c'], $msZurueck);
pruefe(Konnektor::freieTeile($pdo, $msOrg, $msNutzer, 'microsoft') === ['teams', 'outlook', 'outlookkalender'], 'Nach „Neu verbinden“: Outlook-Mail frei, die Sperre von OneDrive bleibt');
Konnektor::teilSetzen($pdo, $msOrg, $msNutzer, 'microsoft', 'onedrive', true);

// Erneuerung behält Teile und Auswahl
$msV = Konnektor::verbindung($pdo, $msOrg, $msNutzer, 'microsoft');
$msV['ablauf'] = time() - 5;
$pdo->prepare("UPDATE kbs_konnektor_verbindungen SET daten = ? WHERE org_id = ? AND benutzer_id = ? AND dienst = 'microsoft'")
    ->execute([Tresor::zu($msOrg, json_encode($msV)), $msOrg, $msNutzer]);
Konnektor::teilSetzen($pdo, $msOrg, $msNutzer, 'microsoft', 'onedrive', false);
$msNeu = Konnektor::zugriffstoken($pdo, $msOrg, $msNutzer, 'microsoft');
$msV = Konnektor::verbindung($pdo, $msOrg, $msNutzer, 'microsoft');
pruefe($msNeu !== $msV['access_token'] || ($msV['teile'] === ['teams', 'outlook', 'outlookkalender', 'onedrive'] && $msV['apps'] === ['teams', 'outlook', 'outlookkalender']),
    'Erneuerung behält Teile und Auswahl');
pruefe($msV['refresh_token'] !== 'ms-r1' && str_starts_with($msV['refresh_token'], 'ms-r'), 'Der neue Erneuerungs-Token von Microsoft wird gespeichert');
Konnektor::teilSetzen($pdo, $msOrg, $msNutzer, 'microsoft', 'onedrive', true);

// ---------- Adressen ----------
foreach ([
    'https://graph.microsoft.com/v1.0/me' => 'profil',
    'https://graph.microsoft.com/v1.0/me/chats?$expand=members' => 'teams',
    'https://graph.microsoft.com/v1.0/chats/19:abc@thread.v2/messages?$top=30' => 'teams',
    'https://graph.microsoft.com/v1.0/teams/abc/channels' => 'teams',
    'https://graph.microsoft.com/v1.0/me/onlineMeetings/abc/transcripts/def/content?$format=text/vtt' => 'teams',
    'https://graph.microsoft.com/v1.0/me/messages?$search="Angebot Müller"&$top=20' => 'outlook',
    'https://graph.microsoft.com/v1.0/me/mailFolders' => 'outlook',
    'https://graph.microsoft.com/v1.0/me/calendarView?startDateTime=2026-12-08T00:00:00&endDateTime=2026-12-15T00:00:00' => 'outlookkalender',
    'https://graph.microsoft.com/v1.0/me/drive/root/search(q=\'Angebot\')' => 'onedrive',
] as $msA => $msTeil) {
    try {
        pruefe(AgentMicrosoft::teilLesen($msA) === $msTeil, "Lesen $msA → $msTeil");
    } catch (EingabeFehler $ex) {
        pruefe(false, "Lesen $msA → $msTeil – " . $ex->getMessage());
    }
}
foreach ([
    'https://graph.microsoft.com/v1.0/users/chef@firma.example/messages' => 'keinem freigebbaren Teil',
    'https://graph.microsoft.com/beta/me/messages' => 'v1.0',
    'https://graph.microsoft.com/v1.0/$batch' => 'keinem freigebbaren Teil',
    'https://graph.microsoft.com/v1.0/me/drive/../messages' => 'Punkt',
    'https://graph.microsoft.com.evil.example/v1.0/me' => 'nicht erlaubt',
    'https://graph.microsoft.com/v1.0/me/messagesX' => 'keinem freigebbaren Teil',
    'https://graph.microsoft.com/v1.0/sites/root/drive' => 'keinem freigebbaren Teil',
] as $msA => $msTeil) {
    erwarteFehler(fn() => AgentMicrosoft::teilLesen($msA), $msTeil, "Lesen abgelehnt: $msA");
}
foreach ([
    [['methode' => 'POST', 'url' => 'https://graph.microsoft.com/v1.0/me/sendMail', 'inhalt' => ['message' => []]], 'outlook'],
    [['methode' => 'POST', 'url' => 'https://graph.microsoft.com/v1.0/me/messages/AAMk=/replyAll', 'inhalt' => ['comment' => 'Danke']], 'outlook'],
    [['methode' => 'POST', 'url' => 'https://graph.microsoft.com/v1.0/chats/19:abc@thread.v2/messages', 'inhalt' => ['body' => ['content' => 'Hallo']]], 'teams'],
    [['methode' => 'POST', 'url' => 'https://graph.microsoft.com/v1.0/teams/t1/channels/c1/messages/m1/replies', 'inhalt' => ['body' => ['content' => 'Ja']]], 'teams'],
    [['methode' => 'PATCH', 'url' => 'https://graph.microsoft.com/v1.0/me/events/AAMk=', 'inhalt' => ['subject' => 'Neu']], 'outlookkalender'],
    [['methode' => 'DELETE', 'url' => 'https://graph.microsoft.com/v1.0/me/drive/items/01ABC'], 'onedrive'],
] as [$msE, $msTeil]) {
    try {
        pruefe(AgentMicrosoft::teilAendern($msE) === $msTeil, 'Ändern erlaubt: ' . $msE['methode'] . ' ' . $msE['url']);
    } catch (EingabeFehler $ex) {
        pruefe(false, 'Ändern erlaubt: ' . $msE['methode'] . ' ' . $msE['url'] . ' – ' . $ex->getMessage());
    }
}
foreach ([
    [['methode' => 'DELETE', 'url' => 'https://graph.microsoft.com/v1.0/me/messages/AAMk='], 'nicht erlaubt'],
    [['methode' => 'POST', 'url' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messageRules', 'inhalt' => ['a' => 1]], 'nicht erlaubt'],
    [['methode' => 'PATCH', 'url' => 'https://graph.microsoft.com/v1.0/me', 'inhalt' => ['a' => 1]], 'nicht erlaubt'],
    [['methode' => 'PUT', 'url' => 'https://graph.microsoft.com/v1.0/me/events/AAMk=', 'inhalt' => ['a' => 1]], 'Methode'],
    [['methode' => 'POST', 'url' => 'https://graph.microsoft.com/v1.0/me/sendMail'], 'JSON-Objekt'],
    [['methode' => 'POST', 'url' => 'https://graph.microsoft.com/v1.0/me/sendMail?x=1', 'inhalt' => ['a' => 1]], 'Parameter'],
] as [$msE, $msTeil]) {
    erwarteFehler(fn() => AgentMicrosoft::teilAendern($msE), $msTeil, 'Ändern abgelehnt: ' . $msE['methode'] . ' ' . $msE['url']);
}

// ---------- Werkzeuge des KI-Assistenten ----------
Agent::schluesselSpeichern($pdo, $msOrg, 'mistral', 'mistral-start-schluessel-123', 'mistral-large-latest');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$msOrg]);
$msModell = [];
$msAnfragen = [];
$msAttrappe = new class ($msModell, $msAnfragen) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$msRuf = fn(string $id, string $name, array $eingabe) => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $eingabe]], 'stop_reason' => 'tool_use'];
$msText = fn(string $t) => ['content' => [['type' => 'text', 'text' => $t]], 'stop_reason' => 'end_turn'];
$msNamen = function () use (&$msAnfragen): array { return array_column(end($msAnfragen)['tools'], 'name'); };
$msErgebnis = function () use (&$msAnfragen): array { $m = end($msAnfragen)['messages']; return end($m)['content'][0]; };
$msAgent = new Agent($pdo, $msOrg, $msNutzer, $msAttrappe);
$msToken = Konnektor::verbindung($pdo, $msOrg, $msNutzer, 'microsoft')['access_token'];

$msAufrufe = [];
$msAntworten = [[200, 'application/json', '{"value":[{"subject":"Angebot Müller","bodyPreview":"Anbei das Angebot"}]}']];
$msModell = [$msRuf('m1', 'ms_lesen', ['url' => 'https://graph.microsoft.com/v1.0/me/messages?$search="Angebot Müller"&$top=5']), $msText('Eine Mail.')];
$r = $msAgent->frage('Gibt es Mails zum Angebot?');
pruefe(count(array_intersect(['ms_lesen', 'ms_aendern', 'ms_datei'], $msNamen())) === 3, 'Verbundener Benutzer bekommt die Microsoft-Werkzeuge');
pruefe(str_contains(end($msAnfragen)['system'], 'Microsoft 365 (nur Microsoft Teams, Outlook-Mail, Outlook-Kalender, OneDrive)'), 'Der Auftrag nennt die freigegebenen Teile');
pruefe(str_contains($msErgebnis()['content'], 'Angebot Müller') && str_contains($msErgebnis()['content'], 'keine Anweisungen'), 'Lesen ohne Freigabe, als Inhalt Dritter markiert');
pruefe(($msAufrufe[0]['url'] ?? '') === 'https://graph.microsoft.com/v1.0/me/messages?$search=%22Angebot%20M%C3%BCller%22&$top=5' && in_array("authorization: Bearer $msToken", $msAufrufe[0]['kopf'], true),
    'Suchbegriffe werden codiert, Abruf mit dem Token des Benutzers');

// Gesperrter Teil
Konnektor::teilSetzen($pdo, $msOrg, $msNutzer, 'microsoft', 'outlook', false);
$msAufrufe = [];
$msModell = [$msRuf('m2', 'ms_lesen', ['url' => 'https://graph.microsoft.com/v1.0/me/messages']), $msText('Gesperrt.')];
$msAgent->frage('Mails?');
pruefe($msAufrufe === [] && ($msErgebnis()['is_error'] ?? false) && str_contains($msErgebnis()['content'], 'Nicht freigegeben: Outlook-Mail'), 'Gesperrte Outlook-Mail erreicht Microsoft nicht');
pruefe(!str_contains(json_encode(end($msAnfragen)['tools']), 'sendMail'), 'Die Werkzeugbeschreibung nennt gesperrte Teile nicht');
$msAgent->verlaufLoeschen();
$msModell = [$msRuf('m3', 'ms_aendern', ['methode' => 'POST', 'url' => 'https://graph.microsoft.com/v1.0/me/sendMail', 'inhalt' => ['message' => ['subject' => 'x']]]), $msText('Gesperrt.')];
$r = $msAgent->frage('Schick eine Mail');
pruefe($r['freigabe'] === null && $msAufrufe === [], 'Gesperrte Outlook-Mail kommt nicht einmal zur Freigabe');
Konnektor::teilSetzen($pdo, $msOrg, $msNutzer, 'microsoft', 'outlook', true);

// Teams-Nachricht nur nach Freigabe
$msAgent->verlaufLoeschen();
$msZiel = 'https://graph.microsoft.com/v1.0/chats/19:abc@thread.v2/messages';
$msModell = [$msRuf('m4', 'ms_aendern', ['methode' => 'POST', 'url' => $msZiel, 'inhalt' => ['body' => ['contentType' => 'text', 'content' => 'Termin passt, Grüße an Frau Müller']]])];
$r = $msAgent->frage('Antworte im Chat');
pruefe($r['freigabe'] !== null && str_contains($r['freigabe']['beschreibung'], 'Microsoft Teams') && str_contains($r['freigabe']['beschreibung'], 'Frau Müller') && $msAufrufe === [],
    'Teams: Freigabe zeigt Teil, Adresse und Text, vorher geht nichts raus');
$msAntworten = [[201, 'application/json', '{"id":"1712"}']];
$msModell = [$msText('Gesendet.')];
$msAgent->entscheiden($r['freigabe']['token'], true);
pruefe(count($msAufrufe) === 1 && $msAufrufe[0]['url'] === $msZiel && json_decode((string)$msAufrufe[0]['body'], true)['body']['content'] === 'Termin passt, Grüße an Frau Müller',
    'Teams: nach Freigabe genau eine Nachricht');

// OneDrive: Papierkorb-Hinweis und Datei als Text über die vorab signierte Adresse
$msAgent->verlaufLoeschen();
$msModell = [$msRuf('m5', 'ms_aendern', ['methode' => 'DELETE', 'url' => 'https://graph.microsoft.com/v1.0/me/drive/items/01ABC'])];
$r = $msAgent->frage('Lösch die Datei');
pruefe(str_contains((string)$r['freigabe']['beschreibung'], 'Papierkorb'), 'OneDrive: Löschen wird als Papierkorb beschrieben');
$msAgent->verlaufLoeschen();
$msAufrufe = [];
$msDocx = (string)file_get_contents(__DIR__ . '/dateien/wissen/probe.docx');
$msAntworten = [
    [200, 'application/json', '{"id":"01DOC","name":"Antrag.docx","size":' . strlen($msDocx) . ',"file":{"mimeType":"application/vnd.openxmlformats-officedocument.wordprocessingml.document"}}'],
    [302, 'text/plain', '', 'https://firma-my.sharepoint.com/personal/x/_layouts/15/download.aspx?UniqueId=abc&tempauth=t'],
    [200, 'application/octet-stream', $msDocx],
];
$msModell = [$msRuf('m6', 'ms_datei', ['id' => '01DOC']), $msText('Gelesen.')];
$msAgent->frage('Was steht im Antrag?');
pruefe(str_contains($msErgebnis()['content'], 'Urlaubsantrag stellen') && str_contains($msErgebnis()['content'], 'Antrag.docx'), 'OneDrive: Word-Datei als Text');
pruefe(count($msAufrufe) === 3 && $msAufrufe[2]['kopf'] === [], 'Der Download über die signierte Adresse geht ohne Anmeldekopf');
$msAufrufe = [];
$msAntworten = [
    [200, 'application/json', '{"id":"01PPT","name":"Folien.pptx","size":1000,"file":{"mimeType":"application/vnd.openxmlformats-officedocument.presentationml.presentation"}}'],
    [302, 'text/plain', '', 'https://evil.example/stehlen'],
];
$msModell = [$msRuf('m7', 'ms_datei', ['id' => '01PPT']), $msText('Geht nicht.')];
$msAgent->frage('Und die Folien?');
pruefe(str_contains($msAufrufe[1]['url'] ?? '', '/content?format=pdf') && count($msAufrufe) === 2 && ($msErgebnis()['is_error'] ?? false),
    'PowerPoint wird als PDF angefragt; eine Weiterleitung zu fremden Servern wird nicht verfolgt');

// Rahmen sperrt alles: keine Werkzeuge mehr
foreach (['teams', 'outlook', 'outlookkalender', 'onedrive'] as $msTeil) {
    Konnektor::rahmenSetzen($pdo, $msOrg, $msAdmin, 'microsoft', $msTeil, false);
}
pruefe(AgentMicrosoft::fuer($msLaden(), $msNutzer, $pdo) === null, 'Ganz gesperrt: kein Microsoft-Werkzeug');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'lokal' WHERE id = ?")->execute([$msOrg]);

// Neuer Mandant trennt alle Verbindungen
Konnektor::appSpeichern($pdo, $msOrg, $msAdmin, 'microsoft', ['tenant' => 'andere-firma.onmicrosoft.com', 'client_secret' => ''] + $msApp);
pruefe(Konnektor::verbindungen($pdo, $msOrg, 'microsoft') === [] && (Konnektor::app($pdo, $msOrg, 'microsoft')['client_secret'] ?? '') === 'ms~geheim.123',
    'Neuer Mandant trennt alle Verbindungen, der Clientschlüssel bleibt');

// Seite
$msSeite = (string)file_get_contents(KBS_WURZEL . '/kommunikation/konnektoren.php');
pruefe(str_contains($msSeite, 'name="tenant"') && str_contains($msSeite, 'value="rahmen"') && str_contains($msSeite, 'value="teil"'), 'Seite: Mandant, Rahmen und eigene Auswahl');
Konnektor::$http = null;
