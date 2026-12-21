<?php
// KI-Assistent mit Attrappe statt echtem KI-Anbieter: Werkzeuge, Freigabe, Mandantentrennung, Anfrageformat, Anbieter
$pdo = Db::get();
[$oa, $ua] = testOrg($pdo, 'agent-a', 'euer');
[$ob, $ub] = testOrg($pdo, 'agent-b', 'euer');
$projA = (new Projekte($pdo, $oa))->speichern(null, ['name' => 'Agentenprojekt', 'status' => 'aktiv']);
(new Kontakte($pdo, $ob))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Geheimkunde B']);

// Attrappe: spielt vorbereitete Antworten ab und merkt sich die Anfragen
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
Agent::schluesselSpeichern($pdo, $oa, 'anthropic', 'claude-start-schluessel-123', 'claude-opus-5-5');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$oa]);
$agentA = new Agent($pdo, $oa, $ua, $attrappe);

// 1) Lesendes Werkzeug, dann Antwort
$antworten = [
    ['content' => [['type' => 'text', 'text' => 'Ich sehe nach.'], ['type' => 'tool_use', 'id' => 'tu1', 'name' => 'kontakte_suchen', 'input' => ['suche' => 'Geheim']]], 'stop_reason' => 'tool_use'],
    ['content' => [['type' => 'text', 'text' => 'Keine Treffer.']], 'stop_reason' => 'end_turn'],
];
$r = $agentA->frage('Finde Geheimkunde');
pruefe($r['antwort'] === 'Keine Treffer.' && $r['freigabe'] === null, 'Agent beantwortet Frage nach Werkzeugaufruf');
$letzte = end($anfragen)['messages'];
$ergebnis = $letzte[count($letzte) - 1]['content'][0];
pruefe($ergebnis['type'] === 'tool_result' && $ergebnis['content'] === '[]', 'Werkzeug sieht keine Kontakte einer anderen Organisation');
$erste = $anfragen[0];
pruefe($erste['model'] === 'claude-opus-5-5', 'Standardmodell der Organisation, ohne Anbieter-Präfix an den Anbieter');
pruefe(!isset($erste['tool_choice']) && $erste['max_tokens'] === KiClient::MAX_TOKENS, 'Kein erzwungenes Werkzeug, begrenzte Antwortlänge');
pruefe(array_reduce($erste['tools'], fn($ok, $t) => $ok && $t['input_schema']['additionalProperties'] === false, true), 'Alle Werkzeuge mit additionalProperties false');
pruefe(count($agentA->verlauf()) === 4, 'Verlauf: Frage, Werkzeugaufruf, Ergebnis, Antwort');

// 2) Schreibendes Werkzeug: Freigabe nötig
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'tu2', 'name' => 'aufgabe_anlegen', 'input' => ['projekt_id' => $projA, 'titel' => 'Angebot schreiben', 'faellig_am' => '', 'prioritaet' => 'hoch']]], 'stop_reason' => 'tool_use']];
$r = $agentA->frage('Leg eine Aufgabe an');
pruefe($r['freigabe'] !== null && str_contains($r['freigabe']['beschreibung'], 'Angebot schreiben'), 'Schreibende Aktion wartet auf Freigabe');
pruefe((new Projekte($pdo, $oa))->aufgaben($projA) === [], 'Vor der Freigabe ist nichts angelegt');
erwarteFehler(fn() => $agentA->frage('Noch was'), 'offene Aktion', 'Neue Frage erst nach Entscheidung');
$agentB = new Agent($pdo, $ob, $ub, $attrappe);
erwarteFehler(fn() => $agentB->entscheiden($r['freigabe']['token'], true), 'gibt es nicht', 'Andere Organisation kann die Freigabe nicht nutzen');
$antworten = [['content' => [['type' => 'text', 'text' => 'Erledigt.']], 'stop_reason' => 'end_turn']];
$r2 = $agentA->entscheiden($r['freigabe']['token'], true);
$aufg = (new Projekte($pdo, $oa))->aufgaben($projA);
pruefe($r2['antwort'] === 'Erledigt.' && count($aufg) === 1 && $aufg[0]['prioritaet'] === 'hoch', 'Nach Freigabe ist die Aufgabe angelegt');
erwarteFehler(fn() => $agentA->entscheiden($r['freigabe']['token'], true), 'gibt es nicht', 'Freigabe gilt nur einmal');

// 3) Ablehnen
$antworten = [
    ['content' => [['type' => 'tool_use', 'id' => 'tu3', 'name' => 'aufgabe_anlegen', 'input' => ['projekt_id' => $projA, 'titel' => 'Nein', 'faellig_am' => '', 'prioritaet' => 'normal']]], 'stop_reason' => 'tool_use'],
    ['content' => [['type' => 'text', 'text' => 'Verstanden.']], 'stop_reason' => 'end_turn'],
];
$r = $agentA->frage('Noch eine Aufgabe');
$agentA->entscheiden($r['freigabe']['token'], false);
$letzte = end($anfragen)['messages'];
pruefe(count((new Projekte($pdo, $oa))->aufgaben($projA)) === 1 && ($letzte[count($letzte) - 1]['content'][0]['is_error'] ?? false) === true, 'Abgelehnte Aktion wird nicht ausgeführt und als Fehler zurückgemeldet');

// 4) Schreiben in fremdes Projekt scheitert auch nach Freigabe
$projB = (new Projekte($pdo, $ob))->speichern(null, ['name' => 'B-Projekt']);
$antworten = [
    ['content' => [['type' => 'tool_use', 'id' => 'tu4', 'name' => 'aufgabe_anlegen', 'input' => ['projekt_id' => $projB, 'titel' => 'Einbruch', 'faellig_am' => '', 'prioritaet' => 'normal']]], 'stop_reason' => 'tool_use'],
    ['content' => [['type' => 'text', 'text' => 'Ging nicht.']], 'stop_reason' => 'end_turn'],
];
$r = $agentA->frage('Aufgabe in Projekt B');
$agentA->entscheiden($r['freigabe']['token'], true);
pruefe((new Projekte($pdo, $ob))->aufgaben($projB) === [], 'Agent kann nicht in Projekte anderer Organisationen schreiben');

// 5) Ablehnung durch das Modell und API-Fehler
$antworten = [['content' => [], 'stop_reason' => 'refusal']];
pruefe(str_contains($agentA->frage('…')['antwort'], 'nicht bearbeiten'), 'Refusal wird abgefangen');
$fehlerAgent = new Agent($pdo, $oa, $ua, new KiClient('bedrock', KiAnbieter::bedrockOffenUrl('eu-central-1'), 'test', fn() => ['status' => 401, 'body' => '{"message":"Unauthorized"}']));
erwarteFehler(fn() => $fehlerAgent->frage('Hallo'), 'abgelehnt', 'Ungültiger Schlüssel ergibt verständliche Meldung');

// 6) Anbieter und Schlüssel: nur Open-Weight bzw. EU, Schlüssel verschlüsselt
Agent::schluesselSpeichern($pdo, $oa, 'anthropic', 'claude-geheim-' . str_repeat('x', 20), 'claude-opus-5-5');
$org = (new Organisationen($pdo))->nachId($oa);
$roh = $pdo->query("SELECT schluessel FROM kbs_agent_zugaenge WHERE org_id = $oa AND anbieter = 'anthropic'")->fetchColumn();
pruefe(!str_contains((string)$roh, 'claude-geheim') && Agent::schluesselVorhanden($org) && KiModelle::zugaenge($oa)['anthropic']['schluessel'] === 'claude-geheim-' . str_repeat('x', 20),
    'API-Schlüssel liegt nur verschlüsselt in der Datenbank');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'claude', 'sk-ant-1234567890', 'claude-opus-5-5'), 'Anbieter', 'Claude ist kein zugelassener Anbieter');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'bedrock', '', 'anthropic.claude-opus-5-5', 'eu-west-1'), 'Schlüssel', 'Neuer Anbieter verlangt einen Schlüssel');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'anthropic', 'mit leerzeichen drin', 'claude-opus-5-5'), 'ungültig', 'Unpassender Schlüssel abgelehnt');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'eigen', 'schluessel-123', 'llama3', 'http://ki.beispiel.de/v1'), 'https', 'Eigener Server nur mit https');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'eigen', 'schluessel-123', 'llama3', 'https://127.0.0.1/v1'), 'Interne', 'Eigener Server: keine Loopback-Adresse');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'eigen', 'schluessel-123', 'llama3', 'https://192.168.1.20/v1'), 'Interne', 'Eigener Server: keine private Adresse');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'eigen', 'schluessel-123', 'llama3', 'https://localhost/v1'), 'Interne', 'Eigener Server: kein localhost');
pruefe(array_filter(KiAnbieter::LISTE, fn($a) => $a[1] !== '' && !str_starts_with($a[1], 'https://')) === [], 'Alle Anbieter-Adressen mit https');
Agent::schluesselSpeichern($pdo, $oa, 'anthropic', '', 'claude-sonnet-5-5');
pruefe((new Organisationen($pdo))->nachId($oa)['agent_modell'] === 'anthropic:claude-sonnet-5-5', 'Modell wechseln ohne neuen Schlüssel');

// 6b) Übersetzung ins OpenAI-kompatible Format und zurück
$verlaufT = [
    ['role' => 'user', 'content' => 'Wer ist offen?'],
    ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Moment.'], ['type' => 'tool_use', 'id' => 'toolu_abc', 'name' => 'rechnungen_liste', 'input' => []]]],
    ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_abc', 'content' => '[]']]],
];
$n = KiClient::nachrichten('System', $verlaufT);
pruefe($n[0] === ['role' => 'system', 'content' => 'System'] && $n[1]['role'] === 'user', 'Systemprompt und Frage als Nachrichten');
pruefe($n[2]['tool_calls'][0]['function']['arguments'] === '{}' && $n[3]['role'] === 'tool' && $n[3]['tool_call_id'] === $n[2]['tool_calls'][0]['id']
    && preg_match('/^[a-z0-9]{9}$/', $n[3]['tool_call_id']) === 1, 'Werkzeugaufruf und Ergebnis passen zusammen (IDs mit 9 Zeichen)');
$w = KiClient::werkzeuge(Agent::werkzeuge());
pruefe($w[0]['type'] === 'function' && isset($w[0]['function']['parameters']['properties']), 'Werkzeuge als Funktionen');
$a = KiClient::antwort(['content' => '<think>überlege</think>Hallo', 'tool_calls' => [['id' => 'x1', 'function' => ['name' => 'suite_hilfe', 'arguments' => '{"frage":"Rechnung"}']]]]);
pruefe($a['stop_reason'] === 'tool_use' && $a['content'][0] === ['type' => 'text', 'text' => 'Hallo'] && $a['content'][1]['input'] === ['frage' => 'Rechnung'],
    'Antwort mit Werkzeugaufruf zurückübersetzt, Denkschritte entfernt');
pruefe(KiClient::antwort(['content' => 'Fertig.'])['stop_reason'] === 'end_turn', 'Antwort ohne Werkzeug beendet die Runde');
$gesehen = [];
$client = new KiClient('bedrock', KiAnbieter::bedrockOffenUrl('eu-central-1'), 'k', function ($m, $url, $daten) use (&$gesehen) {
    $gesehen[] = [$m, $url, $daten];
    return $m === 'GET' ? ['status' => 200, 'body' => '{"data":[{"id":"openai.gpt-oss-20b"},{"id":"deepseek.v3.2"}]}']
        : ['status' => 200, 'body' => '{"choices":[{"message":{"content":"Hallo"}}]}'];
});
pruefe($client->modelle() === ['deepseek.v3.2', 'openai.gpt-oss-20b'] && $gesehen[0][1] === 'https://bedrock-mantle.eu-central-1.api.aws/v1/models', 'Modellliste vom Endpunkt, sortiert');
$client->nachricht(['model' => 'm', 'system' => 's', 'messages' => [['role' => 'user', 'content' => 'x']], 'tools' => Agent::werkzeuge()]);
pruefe($gesehen[1][1] === 'https://bedrock-mantle.eu-central-1.api.aws/v1/chat/completions' && $gesehen[1][2]['tool_choice'] === 'auto', 'Chat-Anfrage an den Endpunkt');
$agentA->verlaufLoeschen();
pruefe($agentA->verlauf() === [], 'Neues Gespräch löscht den Verlauf');

// 7) Nur lokales Umfeld: eigene Werkzeuge, keine Websuche, Volltextsuche nur in der eigenen Organisation
$namen = array_column(Agent::werkzeuge(), 'name');
pruefe(in_array('organisation_durchsuchen', $namen, true) && in_array('suite_hilfe', $namen, true), 'Werkzeuge für Volltextsuche und Hilfe zur Suite vorhanden');
$antworten = [['content' => [['type' => 'text', 'text' => 'Dabei helfe ich nur in der Suite.']], 'stop_reason' => 'end_turn']];
$agentA->frage('Wie wird das Wetter morgen?');
$letzte = end($anfragen);
pruefe(array_filter($letzte['tools'], fn($t) => isset($t['type'])) === [], 'Keine Server-Werkzeuge (Websuche) in der Anfrage');
pruefe(str_contains($letzte['system'], 'keinen Zugang zum Internet') && str_contains($letzte['system'], 'Fragen ohne Bezug'), 'Systemprompt begrenzt auf Suite und Organisation');
$gefiltert = Agent::nurEigeneWerkzeuge([...Agent::werkzeuge(), ['type' => 'web_search_20250305', 'name' => 'web_search'], ['name' => 'fremdes_werkzeug', 'input_schema' => []]]);
pruefe(count($gefiltert) === count(Agent::werkzeuge()), 'Websuche und fremde Werkzeuge werden herausgefiltert');

$kA = (new Kontakte($pdo, $oa))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Zitronenfalter KG']);
(new Rechnungen($pdo, $oa))->entwurfSpeichern(null, ['kontakt_id' => $kA, 'datum' => '2026-11-10'], [['text' => 'Workshop Quittenbaum', 'einzelpreis' => '100', 'ust_satz' => 19]]);
$s = json_decode($agentA->ausfuehren('organisation_durchsuchen', ['begriff' => 'Zitronenfalter']), true);
pruefe(isset($s['kontakte']) && $s['kontakte'][0]['firmenname'] === 'Zitronenfalter KG' && isset($s['rechnungen']), 'Volltextsuche findet Kontakt und Rechnung');
$s = json_decode($agentA->ausfuehren('organisation_durchsuchen', ['begriff' => 'Quittenbaum']), true);
pruefe(isset($s['rechnungen']) && count($s['rechnungen']) === 1, 'Volltextsuche findet Rechnungspositionen');
$s = json_decode($agentA->ausfuehren('organisation_durchsuchen', ['begriff' => 'Geheimkunde']), true);
pruefe(isset($s['hinweis']), 'Volltextsuche sieht keine Daten einer anderen Organisation');
$s = json_decode($agentA->ausfuehren('organisation_durchsuchen', ['begriff' => '%%']), true);
pruefe(isset($s['hinweis']), 'Platzhalter % im Suchbegriff wird wörtlich gesucht');
erwarteFehler(fn() => $agentA->ausfuehren('organisation_durchsuchen', ['begriff' => 'x']), 'zwei Zeichen', 'Zu kurzer Suchbegriff abgelehnt');
$h = json_decode($agentA->ausfuehren('suite_hilfe', ['frage' => 'Wie stelle ich eine Rechnung?']), true);
pruefe($h[0]['thema'] === 'Rechnungen', 'Hilfe zur Suite findet das passende Thema');
pruefe(count(json_decode($agentA->ausfuehren('suite_hilfe', ['frage' => '']), true)) === count(SuiteHilfe::THEMEN) - 1, 'Leere Hilfefrage liefert alle Themen (ohne Mitglieder – nur im Paket Vereinsverwaltung)');

// 8) Claude über Amazon Bedrock (EU-Region, Messages-API)
$gesehen = [];
$bedrock = new BedrockClaude('eu-west-1', 'bedrock-schluessel', function ($m, $url, $daten) use (&$gesehen) {
    $gesehen[] = [$m, $url, $daten];
    return ['status' => 200, 'body' => json_encode(['content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'suite_hilfe', 'input' => ['frage' => 'x']]], 'stop_reason' => 'tool_use'])];
});
$r = $bedrock->nachricht(['model' => 'anthropic.claude-opus-5-5', 'system' => 'S', 'tools' => Agent::werkzeuge(), 'messages' => [['role' => 'user', 'content' => 'Hallo']], 'max_tokens' => 4096]);
pruefe($gesehen[0][1] === 'https://bedrock-runtime.eu-west-1.amazonaws.com/anthropic/v1/messages', 'Bedrock: Messages-API auf bedrock-runtime in der EU-Region Irland');
pruefe($gesehen[0][2]['model'] === 'eu.anthropic.claude-opus-5-5' && $gesehen[0][2]['max_tokens'] === BedrockClaude::MAX_TOKENS && $gesehen[0][2]['messages'][0]['content'] === 'Hallo',
    'Bedrock: Anfrage im Messages-Format, genug Raum für Antworten');
pruefe($r['stop_reason'] === 'tool_use' && $r['content'][0]['name'] === 'suite_hilfe', 'Bedrock: Werkzeugaufruf kommt im internen Format zurück');
erwarteFehler(fn() => new BedrockClaude('us-east-1', 'x'), 'EU-Regionen', 'Bedrock nur in EU-Regionen');
$fehler = new BedrockClaude('eu-north-1', 'x', fn() => ['status' => 403, 'body' => '{"message":"denied"}']);
$ohneRecht = new BedrockClaude('eu-west-1', 'x', fn() => ['status' => 403, 'body' => '{"Message":"User: arn:aws:iam::1:user/K is not authorized to perform: bedrock:InvokeModel because no identity-based policy allows the bedrock:InvokeModel action"}'], ['kennung' => 'AKIAEXAMPLE1234567890', 'geheim' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY']);
erwarteFehler(fn() => $ohneRecht->nachricht(['model' => 'anthropic.claude-haiku-5-5', 'system' => 's', 'messages' => []]), 'IAM → Benutzer → Berechtigungen', 'Bedrock: fehlende IAM-Berechtigung mit konkretem Hinweis');
erwarteFehler(fn() => $fehler->nachricht(['model' => 'anthropic.claude-sonnet-5-5', 'system' => 's', 'messages' => []]), 'Modellzugriff', 'Bedrock: abgelehnter Zugriff mit verständlicher Meldung');
Agent::schluesselSpeichern($pdo, $oa, 'bedrock', 'ABSKbedrock-geheim-123', 'anthropic.claude-sonnet-5-5', 'eu-north-1');
$roh = $pdo->query("SELECT schluessel FROM kbs_agent_zugaenge WHERE org_id = $oa AND anbieter = 'bedrock'")->fetchColumn();
pruefe(KiModelle::zugaenge($oa)['bedrock']['url'] === 'eu-north-1' && !str_contains((string)$roh, 'bedrock-geheim')
    && KiModelle::client($oa, 'bedrock:anthropic.claude-sonnet-5-5') instanceof BedrockWahl, 'Bedrock-Zugang gespeichert (Region, Schlüssel verschlüsselt), Agent nutzt den Bedrock-Client');
pruefe(KiModelle::client($oa, 'anthropic:claude-sonnet-5-5') instanceof AnthropicClaude && isset(KiModelle::zugaenge($oa)['anthropic']), 'Anthropic bleibt neben Bedrock eingerichtet');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'bedrock', '', 'anthropic.claude-sonnet-5-5', 'us-east-1'), 'EU-Regionen', 'Bedrock: Region außerhalb der EU abgelehnt');
erwarteFehler(fn() => Agent::schluesselSpeichern($pdo, $oa, 'bedrock', '', 'claude-opus-5-5', 'eu-west-1'), 'aus der Liste', 'Bedrock: nur Modelle aus der Liste');
