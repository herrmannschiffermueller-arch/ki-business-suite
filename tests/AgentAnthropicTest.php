<?php
// Claude direkt über Anthropic: nur für die eigene Organisation; Anfrageformat, Websuche des Anbieters, pause_turn, Verlauf (Anbieter als Attrappe)
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'agentant', 'euer');
[$kunde] = testOrg($pdo, 'agentant-kunde', 'euer');
// Frühere Testläufe haben die Kennung des Betreibers womöglich schon vergeben
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $org]);
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$schluessel = 'sk-ant-test-' . str_repeat('x', 20);

// ---------- Nur die eigene Organisation ----------
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $kunde, 'anthropic', $schluessel, ['claude-opus-5-5']), 'Anbieter', 'Kundenorganisation: Anthropic direkt nicht zulässig');
pruefe(!in_array('anthropic', array_column(KiModelle::liste($kunde), 'anbieter'), true) && !isset(KiAnbieter::fuerOrg((new Organisationen($pdo))->nachId($kunde))['anthropic']),
    'Kundenorganisation sieht Anthropic nicht');
pruefe(in_array('anthropic', array_column(KiModelle::liste($org), 'anbieter'), true) && !isset(KiAnbieter::LISTE['anthropic']), 'Eigene Organisation sieht Anthropic, die allgemeine Liste bleibt');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'anthropic', $schluessel, ['claude-irgendwas']), 'aus der Liste', 'Nur Modelle aus der Liste');
Agent::schluesselSpeichern($pdo, $org, 'anthropic', $schluessel, 'claude-opus-5-5');
Agent::modusSetzen($pdo, $org, 'ki');
pruefe(KiModelle::standard($laden()) === 'anthropic:claude-opus-5-5' && KiModelle::anbieterClient($org, 'anthropic') instanceof AnthropicClaude, 'Anthropic eingerichtet, eigener Client');
// Ein in die Datenbank geschmuggelter Zugang bleibt für Kunden wirkungslos
$pdo->prepare('INSERT INTO kbs_agent_zugaenge (org_id, anbieter, url, schluessel, modelle) VALUES (?, ?, NULL, ?, ?)')->execute([$kunde, 'anthropic', Krypto::verschluesseln($schluessel), '["claude-opus-5-5"]']);
pruefe(!isset(KiModelle::zugaenge($kunde)['anthropic']) && KiModelle::verfuegbareIds($kunde) === [], 'Zugang in der Datenbank einer Kundenorganisation wird ignoriert');
erwarteFehler(fn() => KiModelle::client($kunde, 'anthropic:claude-opus-5-5'), 'Schlüssel', 'Kein Client für Kunden');

// ---------- Anfrageformat ----------
$gesehen = [];
$antworten = [];
$transport = function (array $kopf, array $daten) use (&$gesehen, &$antworten): array {
    $gesehen[] = [$kopf, $daten];
    return array_shift($antworten) ?? ['status' => 200, 'body' => '{"content":[{"type":"text","text":"Hallo"}],"stop_reason":"end_turn"}'];
};
$client = new AnthropicClaude($schluessel, $transport);
$anfrage = ['model' => 'claude-opus-5-5', 'system' => 'S', 'messages' => [['role' => 'user', 'content' => 'x']], 'tools' => Agent::werkzeuge(), 'websuche' => true];
$client->nachricht($anfrage);
[$kopf, $daten] = $gesehen[0];
pruefe(in_array('x-api-key: ' . $schluessel, $kopf, true) && in_array('anthropic-version: ' . BedrockClaude::API_VERSION, $kopf, true), 'Anmeldung und API-Version im Kopf');
pruefe($daten['thinking'] === ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']] && $daten['fallbacks'] === 'default'
    && in_array('anthropic-beta: thinking-binding-controls-2026-08-01,server-side-fallback-2026-07-01', $kopf, true), 'Denkblöcke tolerant, Ausweichmodell bei Ablehnung');
pruefe(!isset($daten['tool_choice'], $daten['temperature']) && $daten['max_tokens'] === AnthropicClaude::MAX_TOKENS && !isset($daten['websuche']), 'Keine erzwungenen Werkzeuge, keine Sampling-Werte');
$letztes = end($daten['tools']);
pruefe($letztes === ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 3], 'Websuche des Anbieters für Opus');
$client->nachricht(['model' => 'claude-haiku-5-5'] + $anfrage);
[$kopf, $daten] = $gesehen[1];
$letztes = end($daten['tools']);
pruefe($letztes['type'] === 'web_search_20250305' && !isset($daten['fallbacks']) && in_array('anthropic-beta: thinking-binding-controls-2026-08-01', $kopf, true), 'Haiku: einfache Websuche, kein Ausweichmodell');
$client->nachricht(['websuche' => false] + $anfrage);
pruefe(array_filter($gesehen[2][1]['tools'], fn($t) => isset($t['type'])) === [], 'Ohne Baustein keine Websuche des Anbieters');
$antworten = [['status' => 401, 'body' => '{"error":{"message":"invalid x-api-key"}}']];
erwarteFehler(fn() => $client->nachricht($anfrage), 'Schlüssel', 'Abgelehnter Schlüssel verständlich gemeldet');
$antworten = [['status' => 400, 'body' => '{"error":{"message":"credit balance is too low"}}']];
erwarteFehler(fn() => $client->nachricht($anfrage), 'credit balance', 'Meldung des Anbieters wird weitergegeben');
pruefe($client->modelle() === array_keys(KiAnbieter::ANTHROPIC_MODELLE), 'Modelle aus der Liste');

// ---------- Agent: pause_turn, Serverblöcke, Verlauf ----------
AgentBausteine::setzen($pdo, $org, ['websuche']);
$agent = new Agent($pdo, $org, $admin, new AnthropicClaude($schluessel, $transport));
$block = fn(array $content, string $grund) => ['status' => 200, 'body' => json_encode(['content' => $content, 'stop_reason' => $grund])];
$denken = ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig1'];
$suche = ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => new stdClass()];
$funde = ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [['type' => 'web_search_result', 'url' => 'https://www.beispiel.de/fund', 'title' => 'Fund', 'encrypted_content' => 'abc']]];
$gesehen = [];
$antworten = [
    $block([$denken, $suche], 'pause_turn'),
    $block([$funde, ['type' => 'text', 'text' => 'Laut Quelle ', 'citations' => [['type' => 'web_search_result_location', 'url' => 'https://www.beispiel.de/fund']]], ['type' => 'text', 'text' => 'regnet es.']], 'end_turn'),
];
$r = $agent->frage('Regnet es?');
pruefe($r['antwort'] === 'Laut Quelle regnet es.' && count($gesehen) === 2, 'pause_turn wird fortgesetzt, belegte Textstücke bilden einen Satz');
$m = $gesehen[1][1]['messages'];
$ende = end($m);
pruefe($ende['role'] === 'assistant' && $ende['content'][0]['type'] === 'thinking' && $ende['content'][1]['type'] === 'server_tool_use', 'Fortsetzung ohne zusätzliche Nutzernachricht, Blöcke unverändert');
pruefe(str_contains(json_encode($ende['content'][1]), '"input":{}'), 'Leere Eingabe bleibt ein Objekt');
pruefe(in_array('websuche', array_column($gesehen[0][1]['tools'], 'name'), true) === false && in_array('seite_lesen', array_column($gesehen[0][1]['tools'], 'name'), true)
    && in_array('web_search', array_column($gesehen[0][1]['tools'], 'name'), true), 'Claude sucht mit der Websuche des Anbieters, Seiten liest das eigene Werkzeug');
pruefe(in_array('Websuche', $r['werkzeuge'], true), 'Websuche wird unter „Nachgesehen“ genannt');
$gesehen = [];
$antworten = [$block([['type' => 'tool_use', 'id' => 'toolu_s', 'name' => 'seite_lesen', 'input' => ['adresse' => 'https://www.beispiel.de/anders']]], 'tool_use')];
$f = $agent->frage('Lies die Seite');
$m = $gesehen[0][1]['messages'];
$typen = [];
foreach ($m as $n) {
    foreach ($n['content'] as $b) {
        $typen[] = $b['type'] . (isset($b['citations']) ? '+beleg' : '');
    }
}
pruefe(array_intersect($typen, ['thinking', 'server_tool_use', 'web_search_tool_result', 'text+beleg']) === [], 'Frühere Runden gehen ohne Denk-, Server- und Belegblöcke mit');
pruefe($f['freigabe'] !== null, 'Fremde Adresse braucht auch mit Claude eine Freigabe');
$gesehen = [];
$antworten = [$block([['type' => 'text', 'text' => 'Gut.']], 'end_turn')];
$agent->entscheiden($f['freigabe']['token'], false);
$agent->verlaufLoeschen();

// Treffer der Anbieter-Websuche darf Claude ohne Nachfrage öffnen
pruefe(AgentWeb::bekannteAdressen([['role' => 'assistant', 'content' => [$funde]]]) === ['https://www.beispiel.de/fund'], 'Treffer der Anbieter-Websuche gelten als bekannt');

// Anbieterwechsel während einer offenen Freigabe: die laufende Runde bleibt beim bisherigen Modell
$antworten = [$block([$denken, $suche], 'pause_turn'), $block([$funde, ['type' => 'tool_use', 'id' => 'toolu_w', 'name' => 'seite_lesen', 'input' => ['adresse' => 'https://nirgends.example/']]], 'tool_use')];
$f = $agent->frage('Noch einmal suchen');
Agent::schluesselSpeichern($pdo, $org, 'mistral', 'mistral-nach-claude-1', 'mistral-large-latest');
$mistral = [];
$ersatz = new class ($mistral) implements KiModell {
    public function __construct(private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return ['content' => [['type' => 'text', 'text' => 'Ok.']], 'stop_reason' => 'end_turn'];
    }
};
$wechsel = new Agent($pdo, $org, $admin, $ersatz);
$wechsel->entscheiden($f['freigabe']['token'], false, 'mistral:mistral-large-latest');
pruefe($mistral[0]['model'] === 'claude-opus-5-5' && !empty($mistral[0]['websuche']), 'Laufende Runde bleibt beim bisherigen Modell, die neue Wahl gilt ab der nächsten Frage');
$wechsel->frage('Und jetzt?');
$roh = json_encode($mistral[1]['messages']);
pruefe(!str_contains($roh, 'server_tool_use') && !str_contains($roh, 'web_search_tool_result') && !str_contains($roh, 'sig1') && $mistral[1]['model'] === 'mistral-large-latest' && in_array('websuche', array_column($mistral[1]['tools'], 'name'), true),
    'Andere Anbieter bekommen keine Anthropic-Blöcke und die eigene Websuche');
$agent->verlaufLoeschen();
// Kennung des Betreibers für die folgenden Testdateien wieder freigeben
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute(['ALT-' . $org, $org]);
