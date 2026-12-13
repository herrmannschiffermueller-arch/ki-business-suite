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
pruefe(KiModelle::zerlegen('claude:claude-opus-5-5') === null && KiModelle::zerlegen('mistral:') === null, 'Unbekannter Anbieter oder leerer Name ergibt keine ID');

// Ohne Zugang: alle zugelassenen Anbieter sichtbar, aber gesperrt (wie in hsc-fbd)
$liste = KiModelle::liste($o);
pruefe(count($liste) === count(KiAnbieter::LISTE) && array_filter($liste, fn($g) => $g['verfuegbar']) === [], 'Ohne Zugang sind alle Anbieter gesperrt');
pruefe(!KiModelle::bereit($o) && KiModelle::standard($orgs->nachId($o)) === '', 'Ohne Zugang kein Standardmodell');
pruefe(array_column($liste[array_search('bedrock', array_column($liste, 'anbieter'))]['modelle'], 'id')[0] === 'bedrock:anthropic.claude-opus-5-5', 'Gesperrte Gruppe zeigt den Bedrock-Katalog');

// Zwei Anbieter gleichzeitig
KiModelle::zugangSpeichern($pdo, $o, 'mistral', 'mistral-schluessel-123', ['mistral-small-latest', 'mistral-large-latest']);
pruefe($orgs->nachId($o)['agent_modell'] === 'mistral:mistral-small-latest', 'Erstes Modell des ersten Zugangs wird Standard');
KiModelle::zugangSpeichern($pdo, $o, 'bedrock', 'ABSKbedrock-schluessel-1', ['anthropic.claude-opus-5-5', 'anthropic.claude-haiku-5-5'], 'eu-west-1');
$ids = KiModelle::verfuegbareIds($o);
pruefe($ids === ['mistral:mistral-small-latest', 'mistral:mistral-large-latest', 'bedrock:anthropic.claude-opus-5-5', 'bedrock:anthropic.claude-haiku-5-5'],
    'Modelle beider Anbieter in der Reihenfolge der Anbieterliste');
pruefe(KiModelle::client($o, 'bedrock:anthropic.claude-opus-5-5') instanceof BedrockClaude && KiModelle::client($o, 'mistral:mistral-large-latest') instanceof KiClient,
    'Je Modell-ID der passende Client');
erwarteFehler(fn() => KiModelle::client($o, 'ionos:llama'), 'kein Schlüssel', 'Nicht eingerichteter Anbieter liefert keinen Client');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $o, 'bedrock', '', ['anthropic.claude-opus-5-5'], 'us-east-1'), 'EU-Regionen', 'Bedrock nur in EU-Regionen');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $o, 'mistral', '', ['ungültig name']), 'ungültig', 'Modellname mit Leerzeichen abgelehnt');
pruefe(KiModelle::name('bedrock', 'anthropic.claude-haiku-5-5') === KiAnbieter::BEDROCK_MODELLE['anthropic.claude-haiku-5-5'] && KiModelle::name('ionos', 'x/y') === 'x/y', 'Anzeigenamen aus dem Katalog');

// Standard und Wahl der Benutzer
KiModelle::standardSetzen($pdo, $o, 'bedrock:anthropic.claude-opus-5-5');
erwarteFehler(fn() => KiModelle::standardSetzen($pdo, $o, 'ionos:llama'), 'eingerichteten', 'Standard nur aus verfügbaren Modellen');
$org = $orgs->nachId($o);
pruefe(KiModelle::wahlFuer($org, $u) === 'bedrock:anthropic.claude-opus-5-5', 'Ohne eigene Wahl gilt das Standardmodell');
KiModelle::wahlSetzen($pdo, $o, $u, 'mistral:mistral-large-latest');
pruefe(KiModelle::wahlFuer($org, $u) === 'mistral:mistral-large-latest', 'Wahl des Benutzers wird gemerkt');
erwarteFehler(fn() => KiModelle::wahlSetzen($pdo, $o, $u, 'mistral:codestral-latest'), 'nicht verfügbar', 'Nicht freigegebenes Modell kann nicht gewählt werden');
erwarteFehler(fn() => KiModelle::wahlSetzen($pdo, $o2, $u3, 'mistral:mistral-large-latest'), 'nicht verfügbar', 'Andere Organisation kann die Modelle nicht nutzen');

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
pruefe($anfragen[0]['model'] === 'mistral-large-latest', 'Agent fragt mit der gemerkten Wahl');
$agent->frage('Und jetzt?', 'bedrock:anthropic.claude-haiku-5-5');
pruefe($anfragen[1]['model'] === 'anthropic.claude-haiku-5-5' && $agent->modellId() === 'bedrock:anthropic.claude-haiku-5-5', 'Modellwechsel im Chat gilt sofort und wird gemerkt');
erwarteFehler(fn() => $agent->frage('Test', 'eigen:llama3'), 'nicht verfügbar', 'Unbekanntes Modell im Chat abgelehnt');

// Zugang entfernen: Wahl und Standard fallen auf verfügbare Modelle zurück
KiModelle::zugangEntfernen($pdo, $o, 'bedrock');
$org = $orgs->nachId($o);
pruefe($org['agent_modell'] === 'mistral:mistral-small-latest' && KiModelle::wahlFuer($org, $u) === 'mistral:mistral-small-latest',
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
pruefe($sqlZ['zeilen'] === 1 && str_contains($sqlZ['inhalt'], 'mistral-small-latest') && !str_contains($sqlZ['inhalt'], 'mistral-schluessel-123'), 'Export enthält die Zugänge, aber keine Schlüssel');

// OpenRouter: nur Open-Weight-Modelle mit Werkzeugaufrufen, Anfragen nur an Betreiber ohne Speicherung und Training
$katalogAntwort = json_encode(['data' => [
    ['id' => 'meta-llama/llama-3.3-70b-instruct', 'hugging_face_id' => 'meta-llama/Llama-3.3-70B-Instruct', 'supported_parameters' => ['tools', 'temperature']],
    ['id' => 'qwen/qwen3-235b-a22b', 'hugging_face_id' => 'Qwen/Qwen3-235B-A22B', 'supported_parameters' => ['tools']],
    ['id' => 'meta-llama/llama-3.3-70b-instruct:free', 'hugging_face_id' => 'meta-llama/Llama-3.3-70B-Instruct', 'supported_parameters' => ['tools']],
    ['id' => 'openai/gpt-5', 'hugging_face_id' => '', 'supported_parameters' => ['tools']],
    ['id' => 'anthropic/claude-opus-5-5', 'hugging_face_id' => null, 'supported_parameters' => ['tools']],
    ['id' => 'google/gemma-3-4b-it', 'hugging_face_id' => 'google/gemma-3-4b-it', 'supported_parameters' => ['temperature']],
]]);
$gesendet = [];
$or = new KiClient('openrouter', KiAnbieter::url('openrouter'), 'or-test-schluessel', function ($methode, $url, $daten) use (&$gesendet, $katalogAntwort) {
    $gesendet[] = [$methode, $url, $daten];
    return $methode === 'GET' ? ['status' => 200, 'body' => $katalogAntwort]
        : ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hallo']]]])];
});
pruefe(KiAnbieter::gibt('openrouter') && KiAnbieter::url('openrouter') === 'https://openrouter.ai/api/v1', 'OpenRouter ist als Anbieter zugelassen');
pruefe($or->modelle() === ['meta-llama/llama-3.3-70b-instruct', 'qwen/qwen3-235b-a22b'], 'OpenRouter-Modellliste: nur Open-Weight mit Werkzeugaufrufen, ohne :free und ohne proprietäre Modelle');
$or->nachricht(['model' => 'qwen/qwen3-235b-a22b', 'system' => 'S', 'messages' => [['role' => 'user', 'content' => 'Hallo']], 'tools' => []]);
$post = end($gesendet);
pruefe($post[1] === 'https://openrouter.ai/api/v1/chat/completions' && $post[2]['provider'] === ['data_collection' => 'deny', 'zdr' => true, 'require_parameters' => true],
    'OpenRouter-Anfrage verlangt Betreiber ohne Speicherung und Training (ZDR)');
$mi = new KiClient('mistral', KiAnbieter::url('mistral'), 'k', function ($m, $url, $daten) use (&$gesendet) {
    $gesendet[] = [$m, $url, $daten];
    return ['status' => 200, 'body' => json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]]])];
});
$mi->nachricht(['model' => 'mistral-small-latest', 'messages' => [['role' => 'user', 'content' => 'x']], 'tools' => []]);
pruefe(!isset(end($gesendet)[2]['provider']), 'Andere Anbieter bekommen keine OpenRouter-Routingangaben');

[$oor] = testOrg($pdo, 'modelle-openrouter', 'euer');
$katalog = fn(string $s) => $s === 'or-test-schluessel' ? ['meta-llama/llama-3.3-70b-instruct', 'qwen/qwen3-235b-a22b'] : [];
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $oor, 'openrouter', 'or-test-schluessel', ['openai/gpt-5'], '', $katalog), 'Open-Weight', 'OpenRouter: proprietäres Modell wird abgelehnt');
KiModelle::zugangSpeichern($pdo, $oor, 'openrouter', 'or-test-schluessel', ['qwen/qwen3-235b-a22b'], '', $katalog);
pruefe(KiModelle::verfuegbareIds($oor) === ['openrouter:qwen/qwen3-235b-a22b'], 'OpenRouter: Open-Weight-Modell gespeichert und im Chat wählbar');
KiModelle::zugangSpeichern($pdo, $oor, 'openrouter', '', ['qwen/qwen3-235b-a22b', 'meta-llama/llama-3.3-70b-instruct'], '', $katalog);
pruefe(count(KiModelle::verfuegbareIds($oor)) === 2, 'OpenRouter: ohne neuen Schlüssel wird mit dem gespeicherten geprüft');
pruefe(KiModelle::client($oor, 'openrouter:qwen/qwen3-235b-a22b') instanceof KiClient, 'OpenRouter nutzt den OpenAI-kompatiblen Client');
