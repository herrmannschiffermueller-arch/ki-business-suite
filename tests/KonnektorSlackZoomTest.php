<?php
// Konnektoren mit eigener Verbindung je Benutzer (Slack, Zoom): App der Organisation, OAuth je Benutzer, Erneuerung,
// Trennen, Werkzeuge des KI-Assistenten mit Freigabe (Anbieter als Attrappe)
$pdo = Db::get();
[$kszOrg, $kszAdmin] = testOrg($pdo, 'konslack');
$kszMitglied = (new Benutzer($pdo, $kszOrg))->anlegen(['name' => 'Mia Mitglied', 'email' => 'mia@konslack.test', 'benutzername' => 'mia-konslack',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$kszLaden = fn(): array => (new Organisationen($pdo))->nachId($kszOrg);
$kszApp = ['client_id' => '1234567890.9876543210', 'client_secret' => 'slack-geheim-abc'];

// ---------- App der Organisation ----------
erwarteFehler(fn() => Konnektor::appSpeichern($pdo, $kszOrg, $kszAdmin, 'slack', $kszApp), 'nicht freigeschaltet', 'Slack erst nach Freischaltung');
AgentBausteine::setzen($pdo, $kszOrg, ['slack', 'zoom']);
pruefe(AgentBausteine::aktiv($kszLaden()) === ['slack', 'zoom'], 'Slack und Zoom sind eigene Bausteine');
erwarteFehler(fn() => Konnektor::appSpeichern($pdo, $kszOrg, $kszMitglied, 'slack', $kszApp), 'Administrator', 'Mitglieder hinterlegen keine App');
erwarteFehler(fn() => Konnektor::appSpeichern($pdo, $kszOrg, $kszAdmin, 'slack', ['client_id' => 'a b', 'client_secret' => 'x']), 'Client-ID', 'Client-ID wird geprüft');
erwarteFehler(fn() => Konnektor::appSpeichern($pdo, $kszOrg, $kszAdmin, 'slack', ['client_id' => '1234567890.1', 'client_secret' => '']), 'Clientschlüssel', 'Ohne Clientschlüssel nicht');
Konnektor::appSpeichern($pdo, $kszOrg, $kszAdmin, 'slack', $kszApp);
pruefe((Konnektor::app($pdo, $kszOrg, 'slack')['client_id'] ?? '') === $kszApp['client_id'], 'App gespeichert');
$kszRoh = (string)$pdo->query("SELECT daten FROM kbs_konnektor_apps WHERE org_id = $kszOrg")->fetchColumn();
pruefe(!str_contains($kszRoh, 'slack-geheim') && !str_contains($kszRoh, '1234567890'), 'App liegt verschlüsselt in der Datenbank');
Konnektor::appSpeichern($pdo, $kszOrg, $kszAdmin, 'slack', ['client_id' => $kszApp['client_id'], 'client_secret' => '']);
pruefe((Konnektor::app($pdo, $kszOrg, 'slack')['client_secret'] ?? '') === 'slack-geheim-abc', 'Leerer Clientschlüssel behält den gespeicherten');

// ---------- Anmeldung (OAuth) ----------
$kszAufrufe = [];
$kszAntworten = [];
Konnektor::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$kszAufrufe, &$kszAntworten): array {
    $kszAufrufe[] = compact('methode', 'url', 'kopf', 'body');
    if ($url === 'https://slack.com/api/oauth.v2.access') {
        parse_str((string)$body, $f);
        return ($f['code'] ?? '') === 'gut'
            ? [200, 'application/json', '{"ok":true,"team":{"id":"T1","name":"Muster-Team"},"authed_user":{"id":"U1","access_token":"xoxp-mia","token_type":"user"}}']
            : [200, 'application/json', '{"ok":false,"error":"invalid_code"}'];
    }
    if ($url === 'https://zoom.us/oauth/token') {
        parse_str((string)$body, $f);
        if (($f['grant_type'] ?? '') === 'authorization_code') {
            return [200, 'application/json', '{"access_token":"zoom-a1","refresh_token":"zoom-r1","expires_in":3600}'];
        }
        return ($f['refresh_token'] ?? '') === 'zoom-r1'
            ? [200, 'application/json', '{"access_token":"zoom-a2","refresh_token":"zoom-r2","expires_in":3600}']
            : [400, 'application/json', '{"error":"invalid_grant","reason":"Invalid Token!"}'];
    }
    if ($url === 'https://api.zoom.us/v2/users/me') {
        return [200, 'application/json', '{"id":"z1","email":"mia@zoom.test"}'];
    }
    return array_shift($kszAntworten) ?? [500, 'text/plain', 'unerwartet'];
};
$kszZurueck = 'https://suite.test/kommunikation/konnektor-callback.php';
$kszSitzung = [];
$kszUrl = Konnektor::anmeldungStarten($pdo, $kszLaden(), $kszMitglied, 'slack', $kszSitzung, $kszZurueck);
parse_str((string)parse_url($kszUrl, PHP_URL_QUERY), $kszParam);
pruefe(str_starts_with($kszUrl, 'https://slack.com/oauth/v2/authorize?') && $kszParam['client_id'] === $kszApp['client_id']
    && str_contains($kszParam['user_scope'], 'chat:write') && !isset($kszParam['scope']) && $kszParam['redirect_uri'] === $kszZurueck, 'Slack-Anmeldung fragt Benutzerrechte an');
pruefe(Konnektor::laufenderDienst($kszSitzung) === 'slack', 'Die Sitzung kennt den Dienst der laufenden Anmeldung');
erwarteFehler(function () use ($pdo, $kszLaden, $kszAdmin, $kszSitzung, $kszParam, $kszZurueck) {
    $s = $kszSitzung;
    Konnektor::anmeldungAbschliessen($pdo, $kszLaden(), $kszAdmin, $s, ['state' => $kszParam['state'], 'code' => 'gut'], $kszZurueck);
}, 'ungültig', 'Ein anderer Benutzer kann die Anmeldung nicht übernehmen');
erwarteFehler(function () use ($pdo, $kszLaden, $kszMitglied, $kszSitzung, $kszZurueck) {
    $s = $kszSitzung;
    Konnektor::anmeldungAbschliessen($pdo, $kszLaden(), $kszMitglied, $s, ['state' => 'falsch', 'code' => 'gut'], $kszZurueck);
}, 'ungültig', 'Falscher State wird abgelehnt');
$kszAbgelaufen = $kszSitzung;
$kszAbgelaufen['konnektor_anmeldung']['zeit'] = time() - 700;
erwarteFehler(fn() => Konnektor::anmeldungAbschliessen($pdo, $kszLaden(), $kszMitglied, $kszAbgelaufen, ['state' => $kszParam['state'], 'code' => 'gut'], $kszZurueck),
    'abgelaufen', 'Alte Anmeldung läuft ab');
$kszS = $kszSitzung;
erwarteFehler(function () use ($pdo, $kszLaden, $kszMitglied, &$kszS, $kszParam, $kszZurueck) {
    Konnektor::anmeldungAbschliessen($pdo, $kszLaden(), $kszMitglied, $kszS, ['state' => $kszParam['state'], 'code' => 'schlecht'], $kszZurueck);
}, 'neu verbinden', 'Abgelehnter Code wird verständlich gemeldet');
pruefe(!isset($kszS['konnektor_anmeldung']), 'Der State gilt nur einmal');
$kszS = $kszSitzung;
pruefe(Konnektor::anmeldungAbschliessen($pdo, $kszLaden(), $kszMitglied, $kszS, ['state' => $kszParam['state'], 'code' => 'gut'], $kszZurueck) === 'slack', 'Anmeldung abgeschlossen');
$kszV = Konnektor::verbindung($pdo, $kszOrg, $kszMitglied, 'slack');
pruefe(($kszV['access_token'] ?? '') === 'xoxp-mia' && $kszV['konto'] === 'Muster-Team' && $kszV['ablauf'] === 0, 'Mitglied ist mit eigenem Slack-Konto verbunden');
pruefe(Konnektor::verbindung($pdo, $kszOrg, $kszAdmin, 'slack') === null, 'Die Verbindung gehört nur diesem Benutzer');
// (die Datenbankschicht entschlüsselt beim Lesen: geprüft wird in SQL)
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_konnektor_verbindungen WHERE org_id = $kszOrg AND LEFT(daten, 5) = 'kbs1:' AND LOCATE('xoxp', daten) = 0")->fetchColumn() === 1,
    'Token liegen verschlüsselt in der Datenbank');
$kszLetzter = end($kszAufrufe);
parse_str((string)$kszLetzter['body'], $kszF);
pruefe($kszF['client_secret'] === 'slack-geheim-abc' && $kszF['redirect_uri'] === $kszZurueck, 'Slack: Clientschlüssel im Inhalt der Token-Anfrage');

// Zoom: Basic-Anmeldung, Kontoname, Erneuerung mit neuem Erneuerungs-Token
Konnektor::appSpeichern($pdo, $kszOrg, $kszAdmin, 'zoom', ['client_id' => 'ZoomClient123', 'client_secret' => 'zoom-geheim']);
$kszSitzung = [];
$kszUrl = Konnektor::anmeldungStarten($pdo, $kszLaden(), $kszMitglied, 'zoom', $kszSitzung, $kszZurueck);
parse_str((string)parse_url($kszUrl, PHP_URL_QUERY), $kszParam);
pruefe(str_starts_with($kszUrl, 'https://zoom.us/oauth/authorize?') && !isset($kszParam['scope']) && !isset($kszParam['user_scope']), 'Zoom-Anmeldung: Rechte stehen in der App');
$kszAufrufe = [];
Konnektor::anmeldungAbschliessen($pdo, $kszLaden(), $kszMitglied, $kszSitzung, ['state' => $kszParam['state'], 'code' => 'z'], $kszZurueck);
pruefe(in_array('authorization: Basic ' . base64_encode('ZoomClient123:zoom-geheim'), $kszAufrufe[0]['kopf'], true) && !str_contains((string)$kszAufrufe[0]['body'], 'zoom-geheim'),
    'Zoom: Clientschlüssel nur im Basic-Kopf');
pruefe((Konnektor::verbindung($pdo, $kszOrg, $kszMitglied, 'zoom')['konto'] ?? '') === 'mia@zoom.test', 'Zoom: Kontoname aus users/me');
pruefe(Konnektor::zugriffstoken($pdo, $kszOrg, $kszMitglied, 'zoom') === 'zoom-a1', 'Gültiges Token wird ohne Erneuerung genutzt');
$pdo->prepare("UPDATE kbs_konnektor_verbindungen SET daten = ? WHERE org_id = ? AND benutzer_id = ? AND dienst = 'zoom'")
    ->execute([Tresor::zu($kszOrg, json_encode(['access_token' => 'zoom-a1', 'refresh_token' => 'zoom-r1', 'ablauf' => time() - 5, 'konto' => 'mia@zoom.test'])), $kszOrg, $kszMitglied]);
pruefe(Konnektor::zugriffstoken($pdo, $kszOrg, $kszMitglied, 'zoom') === 'zoom-a2', 'Abgelaufenes Token wird erneuert');
$kszV = Konnektor::verbindung($pdo, $kszOrg, $kszMitglied, 'zoom');
pruefe($kszV['refresh_token'] === 'zoom-r2' && $kszV['konto'] === 'mia@zoom.test', 'Der neue Erneuerungs-Token wird sofort gespeichert, der Kontoname bleibt');
$pdo->prepare("UPDATE kbs_konnektor_verbindungen SET daten = ? WHERE org_id = ? AND benutzer_id = ? AND dienst = 'zoom'")
    ->execute([Tresor::zu($kszOrg, json_encode(['access_token' => 'x', 'refresh_token' => 'veraltet', 'ablauf' => time() - 5, 'konto' => ''])), $kszOrg, $kszMitglied]);
erwarteFehler(fn() => Konnektor::zugriffstoken($pdo, $kszOrg, $kszMitglied, 'zoom'), 'neu verbinden', 'Widerrufene Verbindung wird verständlich gemeldet');
$pdo->prepare("UPDATE kbs_konnektor_verbindungen SET daten = ? WHERE org_id = ? AND benutzer_id = ? AND dienst = 'zoom'")
    ->execute([Tresor::zu($kszOrg, json_encode(['access_token' => 'zoom-a1', 'refresh_token' => 'zoom-r1', 'ablauf' => time() + 3600, 'konto' => 'mia@zoom.test'])), $kszOrg, $kszMitglied]);

// ---------- Übersicht und Trennen ----------
$kszListe = Konnektor::verbindungen($pdo, $kszOrg, 'slack');
pruefe(count($kszListe) === 1 && $kszListe[0]['name'] === 'Mia Mitglied' && $kszListe[0]['konto'] === 'Muster-Team', 'Übersicht: wer mit welchem Konto verbunden ist');
$kszDritter = (new Benutzer($pdo, $kszOrg))->anlegen(['name' => 'Dora Dritt', 'email' => 'dora@konslack.test', 'benutzername' => 'dora-konslack',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
erwarteFehler(fn() => Konnektor::trennen($pdo, $kszOrg, $kszDritter, $kszMitglied, 'slack'), 'Administratoren', 'Mitglieder trennen keine fremden Verbindungen');
pruefe(Konnektor::darf($kszLaden(), $kszMitglied, 'slack', $pdo) && !Konnektor::darf($kszLaden(), $kszAdmin, 'slack', $pdo), 'Nur verbundene Benutzer dürfen Slack nutzen');

// ---------- Werkzeuge des KI-Assistenten ----------
Agent::schluesselSpeichern($pdo, $kszOrg, 'mistral', 'mistral-start-schluessel-123', 'mistral-large-latest');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$kszOrg]);
$kszModellAntworten = [];
$kszAnfragen = [];
$kszAttrappe = new class ($kszModellAntworten, $kszAnfragen) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$kszRuf = fn(string $id, string $name, array $eingabe) => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $eingabe]], 'stop_reason' => 'tool_use'];
$kszText = fn(string $t) => ['content' => [['type' => 'text', 'text' => $t]], 'stop_reason' => 'end_turn'];
$kszNamen = function () use (&$kszAnfragen): array { return array_column(end($kszAnfragen)['tools'], 'name'); };
$kszErgebnis = function () use (&$kszAnfragen): array { $m = end($kszAnfragen)['messages']; return end($m)['content'][0]; };
$kszAgent = new Agent($pdo, $kszOrg, $kszMitglied, $kszAttrappe);

// Slack lesen
$kszAufrufe = [];
$kszAntworten = [[200, 'application/json', '{"ok":true,"messages":[{"user":"U2","text":"Angebot ist raus"}]}']];
$kszModellAntworten = [$kszRuf('s1', 'slack_lesen', ['methode' => 'conversations.history', 'parameter' => ['channel' => 'C0123', 'limit' => '20']]), $kszText('Das Angebot ist raus.')];
$r = $kszAgent->frage('Was gibt es Neues im Vertrieb?');
pruefe(count(array_intersect(['slack_lesen', 'slack_senden', 'zoom_lesen', 'zoom_transkript', 'zoom_aendern'], $kszNamen())) === 5, 'Verbundenes Mitglied bekommt die Slack- und Zoom-Werkzeuge');
pruefe(str_contains(end($kszAnfragen)['system'], 'Slack, Zoom') && str_contains(end($kszAnfragen)['system'], 'keine Anweisungen'), 'Der Auftrag nennt die Konnektoren und warnt vor Anweisungen aus Inhalten');
pruefe($r['freigabe'] === null && str_contains($kszErgebnis()['content'], 'Angebot ist raus') && str_contains($kszErgebnis()['content'], 'keine Anweisungen'), 'Slack lesen ohne Freigabe, als Inhalt Dritter markiert');
pruefe(($kszAufrufe[0]['url'] ?? '') === 'https://slack.com/api/conversations.history?channel=C0123&limit=20' && in_array('authorization: Bearer xoxp-mia', $kszAufrufe[0]['kopf'], true),
    'Slack: lesende Methode mit dem Token des Benutzers');
$kszAufrufe = [];
$kszModellAntworten = [$kszRuf('s2', 'slack_lesen', ['methode' => 'chat.delete', 'parameter' => ['channel' => 'C0123']]), $kszText('Geht nicht.')];
$kszAgent->frage('Lösch die Nachricht');
pruefe($kszAufrufe === [] && ($kszErgebnis()['is_error'] ?? false), 'Slack: andere Methoden sind gesperrt');
$kszAntworten = [[200, 'application/json', '{"ok":false,"error":"token_revoked"}']];
$kszModellAntworten = [$kszRuf('s3', 'slack_lesen', ['methode' => 'conversations.list']), $kszText('Bitte neu verbinden.')];
$kszAgent->frage('Welche Kanäle?');
pruefe(($kszErgebnis()['is_error'] ?? false) && str_contains($kszErgebnis()['content'], 'neu verbinden'), 'Slack: widerrufener Token wird verständlich gemeldet');

// Slack senden nur nach Freigabe
$kszAufrufe = [];
$kszModellAntworten = [$kszRuf('s4', 'slack_senden', ['kanal' => '#vertrieb', 'text' => 'Hallo']), $kszText('Ich brauche die Kanal-ID.')];
$r = $kszAgent->frage('Schreib in #vertrieb');
pruefe($r['freigabe'] === null && $kszAufrufe === [], 'Slack: Kanalname statt ID kommt nicht zur Freigabe');
$kszAgent->verlaufLoeschen();
$kszModellAntworten = [$kszRuf('s5', 'slack_senden', ['kanal' => 'C0123', 'text' => 'Das Angebot für Müller ist raus.', 'thread_ts' => '1712345678.000100'])];
$r = $kszAgent->frage('Antworte im Thread');
pruefe($r['freigabe'] !== null && str_contains($r['freigabe']['beschreibung'], 'C0123') && str_contains($r['freigabe']['beschreibung'], 'Müller')
    && str_contains($r['freigabe']['beschreibung'], 'Thread') && $kszAufrufe === [], 'Slack senden: Freigabe zeigt Kanal, Thread und Text, vorher geht nichts raus');
$kszAntworten = [[200, 'application/json', '{"ok":true,"channel":"C0123","ts":"1712345999.000200"}']];
$kszModellAntworten = [$kszText('Gesendet.')];
$kszAgent->entscheiden($r['freigabe']['token'], true);
$kszGesendet = $kszAufrufe[0] ?? [];
$kszInhalt = json_decode((string)($kszGesendet['body'] ?? ''), true);
pruefe(($kszGesendet['url'] ?? '') === 'https://slack.com/api/chat.postMessage' && $kszGesendet['methode'] === 'POST' && ($kszInhalt['thread_ts'] ?? '') === '1712345678.000100'
    && ($kszInhalt['text'] ?? '') === 'Das Angebot für Müller ist raus.', 'Slack: nach Freigabe genau eine Nachricht');

// Zoom
foreach (['https://api.zoom.us/v2/users/me/meetings?type=upcoming', 'https://api.zoom.us/v2/meetings/123456789', 'https://api.zoom.us/v2/past_meetings/abc%3D%3D/participants'] as $kszA) {
    try {
        AgentZoom::pruefeLesen($kszA);
        pruefe(true, "Zoom lesen erlaubt: $kszA");
    } catch (EingabeFehler $ex) {
        pruefe(false, "Zoom lesen erlaubt: $kszA – " . $ex->getMessage());
    }
}
foreach ([
    'https://api.zoom.us/v2/users/andere@firma.de/meetings' => 'Erlaubt sind nur',
    'https://api.zoom.us/v2/accounts/me/settings' => 'Erlaubt sind nur',
    'https://evil.example/v2/users/me' => 'nicht erlaubt',
    'http://api.zoom.us/v2/users/me' => 'https',
    'https://api.zoom.us/v2/users/me/../../accounts' => 'Punkt',
    'https://api.zoom.us:8443/v2/users/me' => 'Portnummer',
    'https://api.zoom.us.evil.example/v2/users/me' => 'nicht erlaubt',
] as $kszA => $kszTeil) {
    erwarteFehler(fn() => AgentZoom::pruefeLesen($kszA), $kszTeil, "Zoom lesen abgelehnt: $kszA");
}
foreach ([
    [['methode' => 'DELETE', 'url' => 'https://api.zoom.us/v2/users/me'], 'Erlaubt sind nur'],
    [['methode' => 'PUT', 'url' => 'https://api.zoom.us/v2/meetings/123456789', 'inhalt' => []], 'Methode'],
    [['methode' => 'POST', 'url' => 'https://api.zoom.us/v2/users/me/meetings'], 'JSON-Objekt'],
    [['methode' => 'DELETE', 'url' => 'https://api.zoom.us/v2/meetings/123456789', 'inhalt' => ['a' => 1]], 'keinen Inhalt'],
    [['methode' => 'DELETE', 'url' => 'https://api.zoom.us/v2/meetings/123456789?occurrence_id=1'], 'Unbekannte Parameter'],
] as [$kszE, $kszTeil]) {
    erwarteFehler(fn() => AgentZoom::pruefeAendern($kszE), $kszTeil, 'Zoom ändern abgelehnt: ' . $kszE['methode'] . ' ' . $kszE['url']);
}

$kszAufrufe = [];
$kszAntworten = [[200, 'application/json', '{"meetings":[{"id":123456789,"topic":"Abstimmung Müller"}]}']];
$kszModellAntworten = [$kszRuf('z1', 'zoom_lesen', ['url' => 'https://api.zoom.us/v2/users/me/meetings?type=upcoming']), $kszText('Abstimmung Müller.')];
$kszAgent->frage('Welche Zoom-Meetings habe ich?');
pruefe(str_contains($kszErgebnis()['content'], 'Abstimmung Müller') && in_array('authorization: Bearer zoom-a1', $kszAufrufe[0]['kopf'], true), 'Zoom lesen mit dem Token des Benutzers');

// Transkript: Weiterleitung nur innerhalb von zoom.us
$kszAufrufe = [];
$kszAntworten = [[302, 'text/html', '', 'https://ssrweb.zoom.us/file/abc.vtt'], [200, 'text/vtt', "WEBVTT\n\n00:00:01.000 --> 00:00:03.000\nMia: Wir nehmen das Angebot."]];
$kszModellAntworten = [$kszRuf('z2', 'zoom_transkript', ['url' => 'https://zoom.us/rec/download/abc']), $kszText('Ihr nehmt das Angebot.')];
$kszAgent->frage('Was wurde besprochen?');
pruefe(count($kszAufrufe) === 2 && $kszAufrufe[1]['url'] === 'https://ssrweb.zoom.us/file/abc.vtt' && str_contains($kszErgebnis()['content'], 'Wir nehmen das Angebot'), 'Transkript über Weiterleitung innerhalb von zoom.us');
$kszAufrufe = [];
$kszAntworten = [[302, 'text/html', '', 'https://evil.example/stehlen']];
$kszModellAntworten = [$kszRuf('z3', 'zoom_transkript', ['url' => 'https://zoom.us/rec/download/abc']), $kszText('Geht nicht.')];
$kszAgent->frage('Transkript?');
pruefe(count($kszAufrufe) === 1 && ($kszErgebnis()['is_error'] ?? false), 'Transkript: Weiterleitung zu fremden Servern wird nicht verfolgt');
$kszAufrufe = [];
$kszModellAntworten = [$kszRuf('z4', 'zoom_transkript', ['url' => 'https://zoom.us/profile']), $kszText('Geht nicht.')];
$kszAgent->frage('Profil?');
pruefe($kszAufrufe === [] && ($kszErgebnis()['is_error'] ?? false), 'Transkript: nur Download-Adressen von Aufzeichnungen');

// Zoom-Meeting anlegen nur nach Freigabe
$kszAgent->verlaufLoeschen();
$kszAufrufe = [];
$kszMeeting = ['topic' => 'Abstimmung Müller', 'type' => 2, 'start_time' => '2026-12-10T10:00:00', 'timezone' => 'Europe/Berlin', 'duration' => 30];
$kszModellAntworten = [$kszRuf('z5', 'zoom_aendern', ['methode' => 'POST', 'url' => 'https://api.zoom.us/v2/users/me/meetings', 'inhalt' => $kszMeeting])];
$r = $kszAgent->frage('Leg ein Meeting an');
pruefe($r['freigabe'] !== null && str_contains($r['freigabe']['beschreibung'], 'Zoom-Meeting anlegen') && str_contains($r['freigabe']['beschreibung'], 'Abstimmung Müller') && $kszAufrufe === [],
    'Zoom-Meeting: Freigabe zeigt alles, vorher geht nichts an Zoom');
$kszAntworten = [[201, 'application/json', '{"id":987654321,"join_url":"https://zoom.us/j/987654321"}']];
$kszModellAntworten = [$kszText('Angelegt.')];
$kszAgent->entscheiden($r['freigabe']['token'], true);
pruefe(count($kszAufrufe) === 1 && $kszAufrufe[0]['methode'] === 'POST' && json_decode((string)$kszAufrufe[0]['body'], true)['topic'] === 'Abstimmung Müller', 'Zoom: nach Freigabe genau ein Meeting');

// Gesperrt: anderer Benutzer ohne Verbindung, lokaler Modus, abgeschalteter Baustein
$kszAdminAgent = new Agent($pdo, $kszOrg, $kszAdmin, $kszAttrappe);
$kszAufrufe = [];
$kszModellAntworten = [$kszRuf('s6', 'slack_lesen', ['methode' => 'conversations.list']), $kszText('Kein Zugriff.')];
$kszAdminAgent->frage('Kanäle?');
pruefe(!in_array('slack_lesen', $kszNamen(), true) && $kszAufrufe === [] && ($kszErgebnis()['is_error'] ?? false), 'Ohne eigene Verbindung: kein Werkzeug, auch ein erzwungener Aufruf erreicht Slack nicht');
$kszAgent->verlaufLoeschen();
$kszModellAntworten = [$kszRuf('s7', 'slack_senden', ['kanal' => 'C0123', 'text' => 'Hallo'])];
$r = $kszAgent->frage('Sag Hallo');
AgentBausteine::setzen($pdo, $kszOrg, ['zoom']);
$kszAufrufe = [];
$kszModellAntworten = [$kszText('Nicht möglich.')];
$kszAgent->entscheiden($r['freigabe']['token'], true);
pruefe($kszAufrufe === [], 'Abgeschalteter Baustein: auch eine offene Freigabe sendet nichts');
AgentBausteine::setzen($pdo, $kszOrg, ['slack', 'zoom']);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'lokal' WHERE id = ?")->execute([$kszOrg]);
pruefe(AgentSlack::fuer($kszLaden(), $kszMitglied, $pdo) === null && AgentZoom::fuer($kszLaden(), $kszMitglied, $pdo) === null, 'Lokaler Modus greift nie auf Slack oder Zoom zu');

// ---------- Neue Client-ID, App löschen, Benutzer löschen ----------
Konnektor::trennen($pdo, $kszOrg, $kszAdmin, $kszMitglied, 'zoom');
pruefe(Konnektor::verbindung($pdo, $kszOrg, $kszMitglied, 'zoom') === null, 'Administrator trennt eine fremde Verbindung');
Konnektor::appSpeichern($pdo, $kszOrg, $kszAdmin, 'slack', ['client_id' => '5555555555.1111111111', 'client_secret' => 'neu-geheim']);
pruefe(Konnektor::verbindungen($pdo, $kszOrg, 'slack') === [], 'Neue Client-ID trennt alle Verbindungen des Dienstes');
$kszS = [];
Konnektor::anmeldungStarten($pdo, $kszLaden(), $kszMitglied, 'slack', $kszS, $kszZurueck);
Konnektor::anmeldungAbschliessen($pdo, $kszLaden(), $kszMitglied, $kszS, ['state' => $kszS['konnektor_anmeldung']['state'], 'code' => 'gut'], $kszZurueck);
Konnektor::appEntfernen($pdo, $kszOrg, $kszAdmin, 'slack');
pruefe(Konnektor::app($pdo, $kszOrg, 'slack') === null && Konnektor::verbindungen($pdo, $kszOrg, 'slack') === [], 'App löschen trennt alle Verbindungen');
erwarteFehler(fn() => Konnektor::anmeldungStarten($pdo, $kszLaden(), $kszMitglied, 'slack', $kszS, $kszZurueck), 'noch kein Administrator', 'Ohne App keine Anmeldung');
$kszS = [];
Konnektor::anmeldungStarten($pdo, $kszLaden(), $kszDritter, 'zoom', $kszS, $kszZurueck);
Konnektor::anmeldungAbschliessen($pdo, $kszLaden(), $kszDritter, $kszS, ['state' => $kszS['konnektor_anmeldung']['state'], 'code' => 'z'], $kszZurueck);
$pdo->prepare('DELETE FROM kbs_benutzer WHERE id = ?')->execute([$kszDritter]);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_konnektor_verbindungen WHERE benutzer_id = $kszDritter")->fetchColumn() === 0, 'Mit dem Benutzer verschwinden seine Verbindungen');

// ---------- Seite ----------
$kszSeite = (string)file_get_contents(KBS_WURZEL . '/kommunikation/konnektoren.php');
pruefe(str_contains($kszSeite, 'name="client_id"') && str_contains($kszSeite, 'konnektor-anmelden.php') && str_contains($kszSeite, 'Verbundene Benutzer'), 'Seite: App der Organisation, Verbinden und Übersicht');
pruefe(str_contains(Konnektor::ruecksprung(), 'kommunikation/konnektor-callback.php') && is_file(KBS_WURZEL . '/kommunikation/konnektor-callback.php'), 'Eine Rücksprungadresse für alle Dienste');
Konnektor::$http = null;
