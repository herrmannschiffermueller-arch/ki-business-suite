<?php
// Venice-Chat: nur für die eigene Organisation, nur Websuche und Chat, eigener Gesprächskreis, nie Standardmodell (Venice als Attrappe)
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'agentvenice', 'euer');
[$kunde] = testOrg($pdo, 'agentvenice-kunde', 'euer');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $org]);
(new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Vertraulich AG']);
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$glm = 'glm-5-3-flash-uncensored';
$schluessel = 'venice-test-' . str_repeat('x', 20);

erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $kunde, 'venice', $schluessel, [$glm]), 'aus der Liste', 'Kundenorganisation: kein Venice-Chat');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'venice', $schluessel, ['anderes-modell']), 'aus der Liste', 'Nur die angebotenen Venice-Modelle');
pruefe(array_keys(KiAnbieter::VENICE_MODELLE) === ['glm-5-3-flash-uncensored', 'kimi-k3-1-pro', 'gpt-image-2-6-flare', 'seedance-2-5-flash-image-to-video-basic', 'happywan-image-to-video', 'kling-v4-flash-image-to-video'], 'GLM, Kimi, Bild und zwei Videomodelle');

// Nur Venice eingerichtet: wählbar, aber nie Standardmodell (Marketing- und Einkaufsagent senden damit Daten)
Agent::schluesselSpeichern($pdo, $org, 'venice', $schluessel, $glm);
Agent::modusSetzen($pdo, $org, 'ki');
pruefe(KiModelle::standard($laden()) === '' && $laden()['agent_modell'] === '' && KiModelle::wahlFuer($laden(), $admin) === 'venice:' . $glm, 'Venice ist nie Standardmodell, im Chat aber nutzbar');
erwarteFehler(fn() => KiModelle::standardSetzen($pdo, $org, 'venice:' . $glm), 'Standardmodell', 'Venice lässt sich nicht als Standard setzen');
Agent::schluesselSpeichern($pdo, $org, 'mistral', 'mistral-neben-venice', 'mistral-large-latest');
pruefe(KiModelle::standard($laden()) === 'mistral:mistral-large-latest', 'Standard ist ein Anbieter, der Daten sehen darf');

// ---------- Anfrageformat ----------
$gesehen = [];
$antworten = [];
$transport = function (string $methode, string $url, ?array $daten) use (&$gesehen, &$antworten): array {
    $gesehen[] = [$url, $daten];
    return array_shift($antworten) ?? ['status' => 200, 'body' => '{"choices":[{"message":{"content":"Hallo"}}]}'];
};
$venice = new KiClient('venice', KiAnbieter::url('venice'), $schluessel, $transport);
$venice->nachricht(['model' => $glm, 'system' => 'S', 'messages' => [['role' => 'user', 'content' => 'x']], 'tools' => [], 'max_tokens' => 4096]);
[$url, $daten] = $gesehen[0];
pruefe($url === 'https://api.venice.ai/api/v1/chat/completions' && $daten['max_completion_tokens'] === 16000 && !isset($daten['max_tokens']) && $daten['reasoning_effort'] === 'high'
    && $daten['venice_parameters'] === ['include_venice_system_prompt' => false] && !isset($daten['tools'], $daten['tool_choice']), 'Anfrage an Venice ohne deren Systemtext');
$a = KiClient::antwort(['content' => '', 'reasoning_content' => 'Ich überlege', 'tool_calls' => [['id' => 'c1', 'function' => ['name' => 'websuche', 'arguments' => '{"suchbegriff":"x"}']]]]);
$n = KiClient::nachrichten('', [['role' => 'assistant', 'content' => $a['content']]]);
pruefe($n[0]['reasoning_content'] === 'Ich überlege', 'Denktext geht mit dem Werkzeugaufruf zurück');
$antworten = [['status' => 402, 'body' => '{"error":"Insufficient balance"}']];
erwarteFehler(fn() => $venice->nachricht(['model' => $glm, 'messages' => [], 'tools' => []]), 'Guthaben', 'Fehlendes Guthaben verständlich gemeldet');

// ---------- Agent: nur Websuche und Chat ----------
$anfragen = [];
$antworten = [];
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
$text = fn(string $t) => ['content' => [['type' => 'text', 'text' => $t]], 'stop_reason' => 'end_turn'];
$auf = fn(string $name, array $input, string $id) => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input]], 'stop_reason' => 'tool_use'];
$agent = new Agent($pdo, $org, $admin, $attrappe);
testSchalter($pdo, $org, ['mail', 'google', 'websuche']);
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'anna@gmail.com', 'gmail_passwort' => 'abcd']);

$antworten = [$text('Der Umsatz ist GEHEIMZAHL.')];
$agent->frage('Wie ist der Umsatz? VERTRAULICHFRAGE', 'mistral:mistral-large-latest');
$antworten = [$auf('kontakte_suchen', ['suche' => ''], 'v1'), $text('Das darf ich nicht.')];
$anfragen = [];
$r = $agent->frage('Zeig die Kontakte', 'venice:' . $glm);
$erste = $anfragen[0];
pruefe(array_column($erste['tools'], 'name') === ['websuche', 'seite_lesen'], 'Venice bekommt nur die Websuche – keine Daten, Mails oder Google');
$alles = json_encode($anfragen, JSON_UNESCAPED_UNICODE);
pruefe(!str_contains($alles, 'VERTRAULICHFRAGE') && !str_contains($alles, 'GEHEIMZAHL') && !str_contains($alles, 'Vertraulich AG'), 'Venice sieht weder das übrige Gespräch noch Daten');
pruefe(!str_contains($erste['system'], 'Test agentvenice') && !str_contains($erste['system'], 'Weg 1') && !str_contains($erste['system'], 'anna@gmail.com') && str_contains($erste['system'], 'websuche'),
    'Systemtext ohne Stammdaten und Postfächer');
$m = end($anfragen)['messages'];
$erg = $m[count($m) - 1]['content'][0];
pruefe(($erg['is_error'] ?? false) === true && str_contains($erg['content'], 'nur Websuche') && $r['mails'] === [], 'Erzwungener Datenzugriff wird abgelehnt');

$antworten = [$text('Wieder hier.')];
$anfragen = [];
$agent->frage('Und der Umsatz?', 'mistral:mistral-large-latest');
$alles = json_encode($anfragen, JSON_UNESCAPED_UNICODE);
pruefe(str_contains($alles, 'VERTRAULICHFRAGE') && !str_contains($alles, 'Zeig die Kontakte'), 'Die übrigen Modelle sehen das Venice-Gespräch nicht');
pruefe(count($agent->verlauf()) === 8, 'Der Benutzer sieht beide Gesprächskreise im Verlauf');

// Freigabe unter Venice: Wechsel des Modells ändert den Gesprächskreis der laufenden Runde nicht
$antworten = [$auf('seite_lesen', ['adresse' => 'https://unbekannt.example/'], 'v2')];
$f = $agent->frage('Lies etwas', 'venice:' . $glm);
pruefe($f['freigabe'] !== null, 'Unbekannte Adresse braucht auch bei Venice eine Freigabe');
$antworten = [$text('Gut.')];
$anfragen = [];
$agent->entscheiden($f['freigabe']['token'], false, 'mistral:mistral-large-latest');
pruefe($anfragen[0]['model'] === $glm && !str_contains(json_encode($anfragen, JSON_UNESCAPED_UNICODE), 'VERTRAULICHFRAGE'), 'Entscheidung läuft im Venice-Kreis weiter');
pruefe(Agent::kreis('venice:' . $glm) === 'venice' && Agent::kreis('mistral:mistral-large-latest') === '', 'Gesprächskreis je Anbieter');

// Ohne Baustein Websuche: reiner Chat
testSchalter($pdo, $org, []);
$antworten = [$text('Nur Chat.')];
$anfragen = [];
$agent->frage('Hallo', 'venice:' . $glm);
pruefe($anfragen[0]['tools'] === [], 'Ohne Websuche bleibt reiner Chat');

// Zugang während einer offenen Freigabe entfernt: das Ergebnis bleibt im Venice-Kreis, kein anderes Modell wird gefragt
testSchalter($pdo, $org, ['websuche']);
$antworten = [$auf('seite_lesen', ['adresse' => 'https://noch-unbekannt.example/'], 'v3')];
$f = $agent->frage('Lies noch etwas', 'venice:' . $glm);
KiModelle::zugangEntfernen($pdo, $org, 'venice');
$anfragen = [];
$r = $agent->entscheiden($f['freigabe']['token'], false);
pruefe($anfragen === [] && str_contains($r['antwort'], 'nicht mehr eingerichtet') && $agent->offeneFreigabe() === null, 'Entfernter Venice-Zugang: Runde endet ohne Anfrage an ein anderes Modell');

// Nur Venice eingerichtet: Einkaufs- und Marketing-Agent bleiben ohne KI
Agent::schluesselEntfernen($pdo, $org);
Agent::schluesselSpeichern($pdo, $org, 'venice', $schluessel, $glm);
pruefe(Agent::bereit($laden()) && !EinkaufAgent::verfuegbar($laden()) && !MarketingAgent::verfuegbar($laden()), 'Venice allein aktiviert nur den KI-Assistenten');

// Nachrüsten: Spalte für den Gesprächskreis
$pdo->exec('ALTER TABLE kbs_agent_nachrichten DROP COLUMN kreis');
Db::nachruesten($pdo);
pruefe((bool)$pdo->query("SHOW COLUMNS FROM kbs_agent_nachrichten LIKE 'kreis'")->fetch(), 'Nachrüsten ergänzt die Spalte für den Gesprächskreis');

$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute(['ALT-' . $org, $org]);
