<?php
// Mehrere KI-Anbieter je Organisation und Modellauswahl im Chat (KiModelle), Übernahme des bisherigen Einzelzugangs
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'modelle-a', 'euer');
[$o2, $u2] = testOrg($pdo, 'modelle-b', 'euer');
$orgs = new Organisationen($pdo);
$u3 = (int)$pdo->query("SELECT id FROM kbs_benutzer WHERE org_id = $o2 LIMIT 1")->fetchColumn();

// Modell-IDs
pruefe(KiModelle::zerlegen('bedrock:anthropic.claude-opus-5-5') === ['bedrock', 'anthropic.claude-opus-5-5'], 'Modell-ID mit Anbieter-Präfix wird zerlegt');
pruefe(KiModelle::zerlegen('eigen:llama3:8b') === ['eigen', 'llama3:8b'] && KiModelle::modellName('eigen:llama3:8b') === 'llama3:8b', 'Doppelpunkt im Modellnamen bleibt erhalten');
pruefe(KiModelle::zerlegen('claude:claude-opus-5-5') === null && KiModelle::zerlegen('bedrock:') === null, 'Unbekannter Anbieter oder leerer Name ergibt keine ID');

// Ohne Zugang: alle zugelassenen Anbieter sichtbar, aber gesperrt (wie in hsc-fbd)
$liste = KiModelle::liste($o);
pruefe(count($liste) === count(KiAnbieter::LISTE) && array_filter($liste, fn($g) => $g['verfuegbar']) === [], 'Ohne Zugang sind alle Anbieter gesperrt');
pruefe(!KiModelle::bereit($o) && KiModelle::standard($orgs->nachId($o)) === '', 'Ohne Zugang kein Standardmodell');
pruefe(array_column($liste[array_search('bedrock', array_column($liste, 'anbieter'))]['modelle'], 'id')[0] === 'bedrock:anthropic.claude-opus-5-5', 'Gesperrte Gruppe zeigt den Bedrock-Katalog');

// Zwei Anbieter gleichzeitig
KiModelle::zugangSpeichern($pdo, $o, 'anthropic', 'anthropic-schluessel-123', ['claude-sonnet-5-5', 'claude-haiku-5-5']);
pruefe($orgs->nachId($o)['agent_modell'] === 'anthropic:claude-sonnet-5-5', 'Erstes Modell des ersten Zugangs wird Standard');
KiModelle::zugangSpeichern($pdo, $o, 'bedrock', 'ABSKbedrock-schluessel-1', ['anthropic.claude-opus-5-5', 'anthropic.claude-haiku-5-5'], 'eu-west-1');
$ids = KiModelle::verfuegbareIds($o);
pruefe($ids === ['bedrock:anthropic.claude-opus-5-5', 'bedrock:anthropic.claude-haiku-5-5', 'anthropic:claude-sonnet-5-5', 'anthropic:claude-haiku-5-5'],
    'Modelle beider Anbieter in der Reihenfolge der Anbieterliste');
pruefe(KiModelle::client($o, 'bedrock:anthropic.claude-opus-5-5') instanceof BedrockWahl && KiModelle::client($o, 'anthropic:claude-haiku-5-5') instanceof AnthropicClaude,
    'Je Modell-ID der passende Client');
erwarteFehler(fn() => KiModelle::client($o, 'eigen:llama3'), 'kein Schlüssel', 'Nicht eingerichteter Anbieter liefert keinen Client');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['anthropic.claude-opus-5-5'], 'us-east-1'), 'EU-Regionen', 'Bedrock nur in EU-Regionen');

// Bedrock: Frankfurt und offene Modelle (OpenAI-kompatibler Endpunkt je Region)
pruefe(KiAnbieter::BEDROCK_OFFEN['mistral.pixtral-large-2502-v1:0'][1] === ['eu-central-1', 'eu-west-1', 'eu-north-1'] && !isset(KiAnbieter::BEDROCK_OFFEN['mistral.devstral-2-123b']) && !KiAnbieter::gibt('mistral')
    && KiModelle::zerlegen('bedrock:mistral.pixtral-large-2502-v1:0') === ['bedrock', 'mistral.pixtral-large-2502-v1:0'], 'Pixtral Large ist bei Bedrock wählbar, Devstral 2 entfernt, Mistral als eigener Anbieter gibt es nicht');
pruefe(isset(KiAnbieter::BEDROCK_REGIONEN['eu-central-1']), 'Frankfurt ist als Bedrock-Region wählbar');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['deepseek.v3.2'], 'eu-central-1'), 'Frankfurt (eu-central-1) nicht', 'DeepSeek V3.2 gibt es nur in Stockholm');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['qwen.qwen3-235b-a22b-2507'], 'eu-west-1'), 'Irland', 'Qwen3 gibt es nicht in Irland');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['moonshotai.kimi-k3'], 'eu-central-1'), 'aus der Liste', 'Kimi K3 (nur globale Inferenz) ist nicht wählbar');
pruefe(KiModelle::name('bedrock', 'qwen.qwen3-235b-a22b-2507') === 'Qwen3 235B A22B 2507 – Frankfurt, Stockholm', 'Anzeigename nennt die Regionen');
// Nova Lite über Converse
$nova = [];
$konv = new BedrockWahl('eu-central-1', 'k', function ($m, $url, $daten) use (&$nova) {
    $nova = [$url, $daten];
    return ['status' => 200, 'body' => json_encode(['output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'Hallo'], ['toolUse' => ['toolUseId' => 't1', 'name' => 'suche', 'input' => ['q' => 'x']]]]]], 'stopReason' => 'tool_use'])];
});
$r = $konv->nachricht(['model' => 'amazon.nova-lite-v1:0', 'system' => 'S', 'tools' => [['name' => 'suche', 'description' => 'D', 'input_schema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]]]],
    'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hi'], ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'QUJD']]]],
        ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'a1', 'name' => 'suche', 'input' => []]]],
        ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'a1', 'content' => 'Ergebnis']]]]]);
pruefe($nova[0] === 'https://bedrock-runtime.eu-central-1.amazonaws.com/model/eu.amazon.nova-lite-v1%3A0/converse' && $nova[1]['system'][0]['text'] === 'S'
    && $nova[1]['messages'][0]['content'][1]['image']['format'] === 'jpeg' && $nova[1]['messages'][2]['content'][0]['toolResult']['content'][0]['text'] === 'Ergebnis'
    && $nova[1]['toolConfig']['tools'][0]['toolSpec']['inputSchema']['json']['type'] === 'object', 'Nova Lite: Anfrage im Converse-Format über das EU-Profil');
pruefe($r['stop_reason'] === 'tool_use' && $r['content'][0]['text'] === 'Hallo' && $r['content'][1]['type'] === 'tool_use' && $r['content'][1]['id'] === 't1' && $r['content'][1]['input'] === ['q' => 'x'], 'Nova Lite: Antwort mit Werkzeugaufruf zurückübersetzt');
pruefe(in_array('amazon.nova-lite-v1:0', KiModelle::katalog('bedrock'), true) && str_contains(KiModelle::name('bedrock', 'amazon.nova-lite-v1:0'), 'Nova Lite'), 'Nova Lite steht im Katalog');
pruefe(array_diff(['openai.gpt-oss-20b', 'qwen.qwen3-235b-a22b-2507', 'nvidia.nemotron-super-3-120b', 'nvidia.nemotron-nano-3-30b', 'deepseek.v3.2'], KiModelle::katalog('bedrock')) === [], 'Katalog enthält die offenen Modelle');
$gesendet = [];
$wahl = new BedrockWahl('eu-central-1', 'bedrock-offen-123', function ($m, $url, $daten) use (&$gesendet) {
    $gesendet[] = [$m, $url, $daten];
    return ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hallo']]]])];
});
$r = $wahl->nachricht(['model' => 'openai.gpt-oss-20b', 'system' => 'S', 'messages' => [['role' => 'user', 'content' => 'Hi']], 'tools' => []]);
pruefe($gesendet[0][1] === 'https://bedrock-mantle.eu-central-1.api.aws/v1/chat/completions' && $gesendet[0][2]['model'] === 'openai.gpt-oss-20b' && ($r['content'][0]['text'] ?? '') === 'Hallo', 'Offenes Modell über Chat Completions in Frankfurt');
erwarteFehler(fn() => $wahl->nachricht(['model' => 'deepseek.v3.2', 'system' => 'S', 'messages' => [], 'tools' => []]), 'nicht verfügbar', 'Modell in falscher Region abgewiesen');
$gesendet = [];
(new BedrockWahl('eu-west-1', 'k', function ($m, $url) use (&$gesendet) {
    $gesendet[] = $url;
    return ['status' => 200, 'body' => json_encode(['content' => [['type' => 'text', 'text' => 'x']], 'stop_reason' => 'end_turn'])];
}))->nachricht(['model' => 'anthropic.claude-sonnet-5-5', 'system' => 'S', 'messages' => [['role' => 'user', 'content' => 'Hi']], 'tools' => []]);
pruefe($gesendet === ['https://bedrock-runtime.eu-west-1.amazonaws.com/anthropic/v1/messages'], 'Claude geht über bedrock-runtime (EU-Inferenzprofil)');
// IAM-Zugang (SigV4) für Claude über InvokeModel
$gesendet = [];
$mitAws = new BedrockWahl('eu-west-1', 'k', function ($m, $url, $daten) use (&$gesendet) {
    $gesendet[] = [$url, $daten];
    return ['status' => 200, 'body' => json_encode(['content' => [['type' => 'text', 'text' => 'x']], 'stop_reason' => 'end_turn'])];
}, ['kennung' => 'AKIAEXAMPLE1234567890', 'geheim' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY']);
$mitAws->nachricht(['model' => 'anthropic.claude-haiku-5-5', 'system' => '', 'messages' => [['role' => 'user', 'content' => 'Hi']], 'tools' => []]);
pruefe($gesendet[0][0] === 'https://bedrock-runtime.eu-west-1.amazonaws.com/model/eu.anthropic.claude-haiku-5-5/invoke', 'IAM-Zugang: InvokeModel mit EU-Profil im Pfad');
pruefe(!isset($gesendet[0][1]['model']) && !isset($gesendet[0][1]['tools']) && !isset($gesendet[0][1]['system']) && $gesendet[0][1]['anthropic_version'] === 'bedrock-2023-05-31' && $gesendet[0][1]['messages'][0]['content'] === 'Hi',
    'IAM-Zugang: Körper ohne Modell, mit anthropic_version, leere Felder weggelassen');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['anthropic.claude-opus-5-5', 'anthropic.claude-haiku-5-5'], 'eu-west-1', null, ['kennung' => 'zu kurz', 'geheim' => 'x']), 'ungültig', 'AWS-Zugang wird geprüft');
KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['anthropic.claude-opus-5-5', 'anthropic.claude-haiku-5-5'], 'eu-west-1', null, ['kennung' => 'AKIAEXAMPLE1234567890', 'geheim' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY']);
$z = KiModelle::zugaenge($o, $pdo)['bedrock'];
pruefe($z['aws']['kennung'] === 'AKIAEXAMPLE1234567890' && $z['aws']['geheim'] === 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'AWS-Zugang wird gespeichert und gelesen');
$roh = (string)$pdo->query("SELECT aws_zugang FROM kbs_agent_zugaenge WHERE org_id = $o AND anbieter = 'bedrock'")->fetchColumn();
pruefe($roh !== '' && !str_contains($roh, 'wJalrXUtnFEMI') && !str_contains($roh, 'AKIAEXAMPLE'), 'AWS-Zugang liegt verschlüsselt in der Datenbank');
KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['anthropic.claude-opus-5-5', 'anthropic.claude-haiku-5-5'], 'eu-west-1');
pruefe(KiModelle::zugaenge($o, $pdo)['bedrock']['aws'] !== null, 'Ohne Angabe bleibt der AWS-Zugang erhalten');
KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['anthropic.claude-opus-5-5', 'anthropic.claude-haiku-5-5'], 'eu-west-1', null, []);
pruefe(KiModelle::zugaenge($o, $pdo)['bedrock']['aws'] === null, 'AWS-Zugang lässt sich entfernen');
pruefe(!KiModelle::liestDokumente('bedrock:openai.gpt-oss-20b') && KiModelle::liestDokumente('bedrock:anthropic.claude-opus-5-5'), 'Offene Bedrock-Modelle lesen keine Dokumente');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $o, 'anthropic', '', ['ungültig name']), 'ungültig', 'Modellname mit Leerzeichen abgelehnt');
pruefe(KiModelle::name('bedrock', 'anthropic.claude-haiku-5-5') === KiAnbieter::BEDROCK_MODELLE['anthropic.claude-haiku-5-5'] && KiModelle::name('eigen', 'x/y') === 'x/y', 'Anzeigenamen aus dem Katalog');

// Standard und Wahl der Benutzer
KiModelle::standardSetzen($pdo, $o, 'bedrock:anthropic.claude-opus-5-5');
erwarteFehler(fn() => KiModelle::standardSetzen($pdo, $o, 'anthropic:claude-opus-5-5'), 'eingerichteten', 'Standard nur aus verfügbaren Modellen');
$org = $orgs->nachId($o);
pruefe(KiModelle::wahlFuer($org, $u) === 'bedrock:anthropic.claude-opus-5-5', 'Ohne eigene Wahl gilt das Standardmodell');
KiModelle::wahlSetzen($pdo, $o, $u, 'anthropic:claude-haiku-5-5');
pruefe(KiModelle::wahlFuer($org, $u) === 'anthropic:claude-haiku-5-5', 'Wahl des Benutzers wird gemerkt');
erwarteFehler(fn() => KiModelle::wahlSetzen($pdo, $o, $u, 'anthropic:claude-fable-5-2'), 'nicht verfügbar', 'Nicht freigegebenes Modell kann nicht gewählt werden');
erwarteFehler(fn() => KiModelle::wahlSetzen($pdo, $o2, $u3, 'anthropic:claude-haiku-5-5'), 'nicht verfügbar', 'Andere Organisation kann die Modelle nicht nutzen');

// Agent: Modell aus dem Chat geht ohne Präfix an den Anbieter und wird gemerkt
$anfragen = [];
$attrappe = new class ($anfragen) implements KiModell {
    public function __construct(private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return ['content' => [['type' => 'text', 'text' => 'Hallo']], 'stop_reason' => 'end_turn'];
    }
};
Agent::modusSetzen($pdo, $o, 'ki');
$agent = new Agent($pdo, $o, $u, $attrappe);
$agent->frage('Hallo');
pruefe($anfragen[0]['model'] === 'claude-haiku-5-5', 'Agent fragt mit der gemerkten Wahl');
$agent->frage('Und jetzt?', 'bedrock:anthropic.claude-haiku-5-5');
pruefe($anfragen[1]['model'] === 'anthropic.claude-haiku-5-5' && $agent->modellId() === 'bedrock:anthropic.claude-haiku-5-5', 'Modellwechsel im Chat gilt sofort und wird gemerkt');
erwarteFehler(fn() => $agent->frage('Test', 'eigen:llama3'), 'nicht verfügbar', 'Unbekanntes Modell im Chat abgelehnt');

// Zugang entfernen: Wahl und Standard fallen auf verfügbare Modelle zurück
KiModelle::zugangEntfernen($pdo, $o, 'bedrock');
$org = $orgs->nachId($o);
pruefe($org['agent_modell'] === 'anthropic:claude-sonnet-5-5' && KiModelle::wahlFuer($org, $u) === 'anthropic:claude-sonnet-5-5',
    'Nach Entfernen von Bedrock gelten Standard und Wahl nur noch für Mistral');
pruefe(count(array_filter(KiModelle::liste($o), fn($g) => $g['verfuegbar'])) === 1, 'Bedrock erscheint wieder gesperrt');

// Übernahme des bisherigen Einzelzugangs (Spalten in kbs_organisationen)
[$oalt] = testOrg($pdo, 'modelle-alt', 'euer');
$pdo->prepare("UPDATE kbs_organisationen SET agent_anbieter = 'bedrock', agent_url = 'eu-north-1', agent_schluessel = ?, agent_modell = 'anthropic.claude-sonnet-5-5' WHERE id = ?")
    ->execute([Krypto::verschluesseln('ABSKalt-schluessel-123'), $oalt]);
[$oclaude] = testOrg($pdo, 'modelle-claude', 'euer');
$pdo->prepare("UPDATE kbs_organisationen SET agent_schluessel = ?, agent_modell = '' WHERE id = ?")->execute([Krypto::verschluesseln('sk-ant-alt'), $oclaude]);
Db::nachruesten($pdo);
$alt = $orgs->nachId($oalt);
pruefe(KiModelle::zugaenge($oalt)['bedrock']['schluessel'] === 'ABSKalt-schluessel-123' && KiModelle::zugaenge($oalt)['bedrock']['url'] === 'eu-north-1'
    && $alt['agent_modell'] === 'bedrock:anthropic.claude-sonnet-5-5' && $alt['agent_anbieter'] === null && $alt['agent_schluessel'] === null,
    'Nachrüsten übernimmt den alten Zugang samt Standardmodell und leert die alten Felder');
KiModelle::zugangEntfernen($pdo, $oalt);
Db::nachruesten($pdo);
pruefe(KiModelle::zugaenge($oalt) === [], 'Ein entfernter Zugang taucht beim erneuten Nachrüsten nicht wieder auf');
pruefe(KiModelle::zugaenge($oclaude) === [] && $orgs->nachId($oclaude)['agent_schluessel'] !== null, 'Alter direkter Claude-Zugang wird nicht übernommen (Hinweis in den Einstellungen)');

// Export der Organisation: Zugänge ohne Schlüssel
$sqlZ = (new OrgExport($pdo, $o))->sql('kbs_agent_zugaenge');
pruefe($sqlZ['zeilen'] === 1 && str_contains($sqlZ['inhalt'], 'claude-sonnet-5-5') && !str_contains($sqlZ['inhalt'], 'anthropic-schluessel-123'), 'Export enthält die Zugänge, aber keine Schlüssel');

