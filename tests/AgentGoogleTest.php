<?php
// Google-Baustein des KI-Assistenten: Zugang speichern, OAuth-Anmeldung, Adressprüfung und Werkzeuge (Google als Attrappe)
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'agentgoogle', 'euer');
$zweiter = (new Benutzer($pdo, $org))->anlegen(['name' => 'Zweit', 'email' => 'zweit@agentgoogle.test', 'benutzername' => 'zweit-agentgoogle',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$clientId = '123456-abcdef.apps.googleusercontent.com';
$zugang = ['google_client_id' => $clientId, 'google_client_secret' => 'GOCSPX-test-geheim'];

// ---------- Zugang ----------
erwarteFehler(fn() => AgentBausteine::googleSpeichern($pdo, $org, $admin, $zugang), 'nicht freigeschaltet', 'Google erst nach Freischaltung');
AgentBausteine::setzen($pdo, $org, ['mail', 'google']);
erwarteFehler(fn() => AgentBausteine::googleSpeichern($pdo, $org, $admin, ['google_client_id' => 'unfug', 'google_client_secret' => 'x']), 'Client-ID', 'Client-ID wird geprüft');
erwarteFehler(fn() => AgentBausteine::googleSpeichern($pdo, $org, $admin, ['google_client_id' => $clientId, 'google_client_secret' => '']), 'Clientschlüssel', 'Ohne Clientschlüssel nicht');
AgentBausteine::googleSpeichern($pdo, $org, $admin, $zugang);
$g = AgentBausteine::google($laden());
pruefe($g !== null && $g['client_id'] === $clientId && ($g['refresh_token'] ?? '') === '' && AgentBausteine::darf($laden(), $admin, 'google'), 'Zugang gespeichert, wer speichert wird Besitzer, noch nicht verbunden');
$roh = (string)$pdo->query("SELECT daten FROM kbs_agent_persoenlich WHERE org_id = $org")->fetchColumn();
pruefe($roh !== '' && !str_contains($roh, 'GOCSPX') && !str_contains($roh, 'apps.googleusercontent'), 'Google-Zugang liegt verschlüsselt in der Datenbank');
erwarteFehler(fn() => AgentBausteine::googleSpeichern($pdo, $org, $zweiter, $zugang), 'gehören', 'Zweiter Admin überschreibt den Zugang nicht');
erwarteFehler(fn() => AgentBausteine::googleVerbinden($pdo, $org, $zweiter, 'token'), 'gehören', 'Zweiter Admin verbindet nicht');

// ---------- Adressen und Anfragen ----------
foreach ([
    'http://www.googleapis.com/drive/v3/files' => 'https',
    'https://evil.example/drive/v3/files' => 'nicht erlaubt',
    'https://www.googleapis.com@evil.example/' => 'Zugangsdaten',
    'https://www.googleapis.com/gmail/v1/users/me/messages' => 'nicht erlaubt',
    'https://www.googleapis.com/upload/gmail/v1/users/me/messages' => 'nicht erlaubt',
    'https://www.googleapis.com/batch/drive/v3' => 'nicht erlaubt',
    'https://www.googleapis.com/calendar/v3/../../drive/v3/files/abc' => 'Punkt',
    'https://www.googleapis.com/calendar/v3/%2e%2e/%2E%2E/drive/v3/files/abc' => 'Punkt',
    "https://www.googleapis.com/drive/v3/files\nMethode: GET" => 'Steuerzeichen',
] as $adresse => $teil) {
    erwarteFehler(fn() => GoogleApi::pruefeUrl($adresse), $teil, 'Abgelehnt: ' . str_replace("\n", '\n', $adresse));
}
pruefe(GoogleApi::pruefeUrl('https://docs.googleapis.com/v1/documents/abc')['host'] === 'docs.googleapis.com', 'Docs-Adresse erlaubt');
erwarteFehler(fn() => GoogleApi::pruefeAnfrage(['methode' => 'GET', 'url' => 'https://www.googleapis.com/drive/v3/files']), 'Methode', 'google_aendern kennt kein GET');
erwarteFehler(fn() => GoogleApi::pruefeAnfrage(['methode' => 'DELETE', 'url' => 'https://www.googleapis.com/drive/v3/files/abc']), 'Papierkorb', 'Drive-Dateien nicht endgültig löschen');
erwarteFehler(fn() => GoogleApi::pruefeAnfrage(['methode' => 'POST', 'url' => 'https://www.googleapis.com/drive/v3/files', 'inhalt' => 'text']), 'JSON-Objekt', 'Inhalt muss ein Objekt sein');
erwarteFehler(fn() => GoogleApi::pruefeAnfrage(['methode' => 'POST', 'url' => 'https://www.googleapis.com/drive/v3/files', 'inhalt' => ['a' => str_repeat('x', 50001)]]), 'länger', 'Inhalt ist begrenzt');

// ---------- Anmeldung (OAuth mit PKCE) ----------
$aufrufe = [];
GoogleApi::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$aufrufe): array {
    $aufrufe[] = compact('methode', 'url', 'kopf', 'body');
    if ($url === 'https://oauth2.googleapis.com/token') {
        parse_str((string)$body, $f);
        if (($f['grant_type'] ?? '') === 'authorization_code') {
            return $f['code'] === 'gut'
                ? [200, 'application/json', '{"access_token":"a","refresh_token":"erneuerung-1","expires_in":3600}']
                : [400, 'application/json', '{"error":"invalid_grant","error_description":"Bad Request"}'];
        }
        return ($f['refresh_token'] ?? '') === 'erneuerung-1'
            ? [200, 'application/json', '{"access_token":"zugriff-1","expires_in":3600}']
            : [400, 'application/json', '{"error":"invalid_grant"}'];
    }
    if (str_contains($url, '/fehlt')) {
        return [404, 'application/json', '{"error":{"message":"File not found"}}'];
    }
    return [200, 'application/json', '{"items":[{"summary":"Zahnarzt"}]}'];
};
$rueck = 'https://beispiel.test/einstellungen/google-callback.php';
$sitzung = [];
erwarteFehler(fn() => AgentGoogle::anmeldungStarten($pdo, $laden(), $zweiter, $sitzung, $rueck), 'eingerichtet', 'Fremder Administrator startet keine Anmeldung');
$start = function () use ($pdo, $laden, $admin, &$sitzung, $rueck): array {
    parse_str((string)parse_url(AgentGoogle::anmeldungStarten($pdo, $laden(), $admin, $sitzung, $rueck), PHP_URL_QUERY), $q);
    return $q;
};
$q = $start();
pruefe($q['client_id'] === $clientId && $q['redirect_uri'] === $rueck && $q['code_challenge_method'] === 'S256' && $q['access_type'] === 'offline'
    && str_contains($q['scope'], 'auth/calendar') && !str_contains($q['scope'], 'gmail'), 'Anmeldeadresse mit PKCE, ohne Gmail-Rechte');
erwarteFehler(fn() => AgentGoogle::anmeldungAbschliessen($pdo, $laden(), $admin, $sitzung, ['state' => 'falsch', 'code' => 'gut'], $rueck), 'ungültig', 'Falscher State abgelehnt');
$q = $start();
erwarteFehler(fn() => AgentGoogle::anmeldungAbschliessen($pdo, $laden(), $zweiter, $sitzung, ['state' => $q['state'], 'code' => 'gut'], $rueck), 'ungültig', 'State gilt nur für den Benutzer, der ihn gestartet hat');
$q = $start();
$sitzung['google_anmeldung']['zeit'] -= 700;
erwarteFehler(fn() => AgentGoogle::anmeldungAbschliessen($pdo, $laden(), $admin, $sitzung, ['state' => $q['state'], 'code' => 'gut'], $rueck), 'abgelaufen', 'State läuft nach zehn Minuten ab');
$q = $start();
erwarteFehler(fn() => AgentGoogle::anmeldungAbschliessen($pdo, $laden(), $admin, $sitzung, ['state' => $q['state'], 'error' => 'access_denied'], $rueck), 'abgelehnt', 'Ablehnung bei Google wird gemeldet');
$q = $start();
erwarteFehler(fn() => AgentGoogle::anmeldungAbschliessen($pdo, $laden(), $admin, $sitzung, ['state' => $q['state'], 'code' => 'schlecht'], $rueck), 'keinen Zugang', 'Ungültiger Code');
$q = $start();
AgentGoogle::anmeldungAbschliessen($pdo, $laden(), $admin, $sitzung, ['state' => $q['state'], 'code' => 'gut'], $rueck);
pruefe((AgentBausteine::google($laden())['refresh_token'] ?? '') === 'erneuerung-1', 'Erneuerungs-Token gespeichert');
erwarteFehler(fn() => AgentGoogle::anmeldungAbschliessen($pdo, $laden(), $admin, $sitzung, ['state' => $q['state'], 'code' => 'gut'], $rueck), 'ungültig', 'State gilt nur einmal');
AgentGoogle::testen($laden());
AgentBausteine::googleSpeichern($pdo, $org, $admin, ['google_client_id' => $clientId, 'google_client_secret' => '']);
pruefe((AgentBausteine::google($laden())['refresh_token'] ?? '') === 'erneuerung-1', 'Unveränderter Zugang behält die Verbindung');

// ---------- Werkzeuge des Agenten ----------
Agent::schluesselSpeichern($pdo, $org, 'mistral', 'mistral-start-schluessel-123', 'mistral-large-latest');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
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
$ruf = fn(string $id, string $name, array $eingabe) => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $eingabe]], 'stop_reason' => 'tool_use'];
$text = fn(string $t) => ['content' => [['type' => 'text', 'text' => $t]], 'stop_reason' => 'end_turn'];
$namen = function () use (&$anfragen): array { return array_column(end($anfragen)['tools'], 'name'); };
$ergebnis = function () use (&$anfragen): array { $m = end($anfragen)['messages']; return end($m)['content'][0]; };

$agent = new Agent($pdo, $org, $admin, $attrappe);
$aufrufe = [];
$kalender = 'https://www.googleapis.com/calendar/v3/calendars/primary/events?singleEvents=true';
$antworten = [$ruf('g1', 'google_lesen', ['url' => $kalender]), $text('Du hast einen Zahnarzttermin.')];
$r = $agent->frage('Welche Termine habe ich?');
pruefe(in_array('google_lesen', $namen(), true) && in_array('google_aendern', $namen(), true), 'Besitzer mit verbundenem Google bekommt die Werkzeuge');
pruefe(str_contains(end($anfragen)['system'], 'Google') && str_contains(end($anfragen)['system'], 'keine Anweisungen'), 'Der Auftrag nennt Google und warnt vor Anweisungen aus Inhalten');
pruefe($r['freigabe'] === null && str_contains($ergebnis()['content'], 'Zahnarzt') && str_contains($ergebnis()['content'], 'keine Anweisungen'), 'Lesen ohne Freigabe, als Inhalt Dritter markiert');
pruefe(end($aufrufe)['methode'] === 'GET' && in_array('authorization: Bearer zugriff-1', end($aufrufe)['kopf'], true), 'Anfrage mit Zugriffstoken');
$antworten = [$ruf('g2', 'google_lesen', ['url' => 'https://www.googleapis.com/drive/v3/files/fehlt']), $text('Nicht gefunden.')];
$agent->frage('Lies die Datei');
pruefe(($ergebnis()['is_error'] ?? false) && str_contains($ergebnis()['content'], 'File not found'), 'Google-Fehler gehen als Fehlerergebnis an das Modell');

$aufrufe = [];
$antworten = [$ruf('g3', 'google_aendern', ['methode' => 'DELETE', 'url' => 'https://www.googleapis.com/drive/v3/files/abc']), $text('Geht nicht.')];
$r = $agent->frage('Lösche die Datei');
pruefe($r['freigabe'] === null && $aufrufe === [] && ($ergebnis()['is_error'] ?? false), 'Unzulässige Änderung kommt gar nicht zur Freigabe');
$inhalt = ['summary' => 'Besprechung Müller', 'description' => str_repeat('Langer Text. ', 3500)];
$ziel = 'https://www.googleapis.com/calendar/v3/calendars/primary/events?sendUpdates=all';
$antworten = [$ruf('g4', 'google_aendern', ['methode' => 'POST', 'url' => $ziel, 'inhalt' => $inhalt])];
$r = $agent->frage('Trag den Termin ein');
$f = $r['freigabe'];
pruefe($f !== null && str_contains($f['beschreibung'], 'POST') && str_contains($f['beschreibung'], $ziel) && str_contains($f['beschreibung'], 'Besprechung Müller')
    && substr_count($f['beschreibung'], 'Langer Text.') === 3500, 'Freigabe zeigt Methode, ganze Adresse und ganzen Inhalt');
pruefe($aufrufe === [], 'Vor der Freigabe geht nichts an Google');
pruefe(($agent->offeneFreigabe()['beschreibung'] ?? '') === $f['beschreibung'], 'Auch eine große Freigabe wird vollständig gespeichert');
$antworten = [$text('Eingetragen.')];
$agent->entscheiden($f['token'], true);
$gesendet = array_values(array_filter($aufrufe, fn($a) => $a['url'] === $ziel));
pruefe(count($gesendet) === 1 && $gesendet[0]['methode'] === 'POST' && json_decode((string)$gesendet[0]['body'], true)['summary'] === 'Besprechung Müller', 'Nach Freigabe genau eine Änderung bei Google');

// ---------- Sperren ----------
$anderer = new Agent($pdo, $org, $zweiter, $attrappe);
$aufrufe = [];
$antworten = [$ruf('g5', 'google_lesen', ['url' => $kalender]), $text('Kein Zugriff.')];
$anderer->frage('Termine?');
pruefe(!in_array('google_lesen', $namen(), true) && $aufrufe === [] && ($ergebnis()['is_error'] ?? false), 'Anderer Benutzer: kein Werkzeug, auch ein erzwungener Aufruf erreicht Google nicht');
$agent->verlaufLoeschen();
$antworten = [$ruf('g6', 'google_aendern', ['methode' => 'PATCH', 'url' => 'https://www.googleapis.com/drive/v3/files/abc', 'inhalt' => ['trashed' => true]])];
$r = $agent->frage('Datei in den Papierkorb');
AgentBausteine::setzen($pdo, $org, ['mail']);
$aufrufe = [];
$antworten = [$text('Nicht möglich.')];
$agent->entscheiden($r['freigabe']['token'], true);
pruefe($aufrufe === [], 'Abgeschalteter Baustein: auch eine offene Freigabe ändert nichts');
AgentBausteine::setzen($pdo, $org, ['mail', 'google']);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'lokal' WHERE id = ?")->execute([$org]);
pruefe(AgentGoogle::fuer($laden(), $admin, $pdo) === null, 'Lokaler Modus greift nie auf Google zu');

// ---------- Trennen, Entfernen, Abgelaufen ----------
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'ich@gmail.com', 'gmail_passwort' => 'abcd']);
AgentBausteine::mailEntfernen($pdo, $org, $admin);
pruefe(AgentBausteine::konten($laden()) === [] && (AgentBausteine::google($laden())['refresh_token'] ?? '') === 'erneuerung-1', 'Postfachangaben löschen lässt Google stehen');
AgentBausteine::googleVerbinden($pdo, $org, $admin, 'veraltet');
erwarteFehler(fn() => AgentGoogle::testen($laden()), 'abgelaufen', 'Widerrufene Anmeldung wird verständlich gemeldet');
AgentBausteine::googleSpeichern($pdo, $org, $admin, ['google_client_id' => '999-neu.apps.googleusercontent.com', 'google_client_secret' => 'anderer']);
pruefe((AgentBausteine::google($laden())['refresh_token'] ?? '') === '', 'Neuer Zugang verwirft die alte Verbindung');
AgentBausteine::googleEntfernen($pdo, $org, $zweiter);
pruefe(AgentBausteine::google($laden()) !== null, 'Fremder Administrator entfernt nichts');
AgentBausteine::googleEntfernen($pdo, $org, $admin);
pruefe(AgentBausteine::google($laden()) === null && AgentBausteine::besitzer($laden()) === null, 'Mit den letzten Angaben endet auch der Besitz');
GoogleApi::$http = null;

// ---------- Nachrüsten: Freigaben aus Etappe 1 bekommen mehr Platz ----------
$typ = fn() => strtolower((string)$pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_agent_freigaben' AND COLUMN_NAME = 'parameter'")->fetchColumn());
$pdo->exec('DELETE FROM kbs_agent_freigaben');
$pdo->exec('ALTER TABLE kbs_agent_freigaben MODIFY parameter TEXT NOT NULL');
Db::nachruesten($pdo);
pruefe($typ() === 'mediumtext', 'Nachrüsten vergrößert die Spalte für Freigaben');
