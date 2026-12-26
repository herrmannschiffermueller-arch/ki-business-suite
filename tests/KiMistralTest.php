<?php
// Mistral direkt (EU-Endpunkt), Anfragen ohne Werkzeuge, Frist der Clients und die bestätigte eigene Verantwortung (Claude, GPT)
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'kimistral', 'euer');
$schluessel = 'mistral-test-schluessel-1';

// ---------- Mistral ----------
pruefe(in_array('mistral', array_column(KiModelle::liste($org), 'anbieter'), true) && KiAnbieter::url('mistral') === 'https://api.eu.mistral.ai/v1', 'Jede Organisation sieht Mistral über den EU-Endpunkt');
pruefe(isset(KiAnbieter::MISTRAL_MODELLE[KiAnbieter::LISTE['mistral'][3]]), 'Der Modellvorschlag steht in der Liste');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'mistral', $schluessel, ['labs-mistral-small-creative']), 'Labs-Modelle', 'Labs-Modelle abgelehnt');
KiModelle::zugangSpeichern($pdo, $org, 'mistral', $schluessel, ['mistral-large-latest', 'ministral-8b-latest']);
pruefe(KiModelle::verfuegbareIds($org) === ['mistral:mistral-large-latest', 'mistral:ministral-8b-latest'], 'Vorschlag und weiteres Modell freigegeben, ohne Bestätigung');
pruefe(KiModelle::client($org, 'mistral:mistral-large-latest') instanceof KiClient && !KiModelle::liestDokumente('mistral:mistral-large-latest'), 'Client über Chat Completions; Fotos und Scans liest nur Claude');

$gesehen = [];
$koerper = '{"choices":[{"message":{"content":"Hallo"}}]}';
$status = 200;
$transport = function (string $methode, string $url, ?array $daten) use (&$gesehen, &$koerper, &$status): array {
    $gesehen[] = [$methode, $url, $daten];
    return ['status' => $status, 'body' => $koerper];
};
unset($mistral); // AgentAnthropicTest hinterlässt unter diesem Namen eine typgebundene Referenz
$mistral = new KiClient('mistral', KiAnbieter::url('mistral'), $schluessel, $transport);
$frage = ['model' => 'mistral-large-latest', 'system' => 'S', 'messages' => [['role' => 'user', 'content' => 'Hi']], 'tools' => []];
$mistral->nachricht($frage);
pruefe($gesehen[0][1] === 'https://api.eu.mistral.ai/v1/chat/completions' && $gesehen[0][2]['max_tokens'] === KiClient::MAX_TOKENS, 'Anfrage an den EU-Endpunkt mit max_tokens');
pruefe(!isset($gesehen[0][2]['tools']) && !isset($gesehen[0][2]['tool_choice']), 'Ohne Werkzeuge fehlen tools und tool_choice');
$mistral->nachricht(['tools' => [['name' => 'suche', 'description' => 'D', 'input_schema' => ['type' => 'object']]]] + $frage);
pruefe($gesehen[1][2]['tools'][0]['function']['name'] === 'suche' && $gesehen[1][2]['tool_choice'] === 'auto', 'Mit Werkzeugen stehen beide in der Anfrage');
$koerper = json_encode(['data' => [
    ['id' => 'mistral-large-latest', 'capabilities' => ['completion_chat' => true, 'function_calling' => true]],
    ['id' => 'mistral-embed', 'capabilities' => ['completion_chat' => false, 'function_calling' => false]],
    ['id' => 'nur-chat', 'capabilities' => ['completion_chat' => true, 'function_calling' => false]],
    ['id' => 'labs-neu', 'capabilities' => ['completion_chat' => true, 'function_calling' => true]],
    ['id' => 'ohne-angaben'],
]]);
pruefe($mistral->modelle() === ['mistral-large-latest', 'ohne-angaben'], 'Modellliste: nur Chat mit Werkzeugaufrufen, keine Labs-Modelle');
$status = 422;
$koerper = '{"detail":[{"msg":"Feld fehlt"}]}';
erwarteFehler(fn() => $mistral->nachricht($frage), 'Feld fehlt', 'Eingabefehler als Liste wird lesbar gemeldet');

$geprueft = [];
KiPruefung::pruefen($pdo, $org, function (string $m, string $url, array $kopf) use (&$geprueft): int { $geprueft = [$m, $url, $kopf]; return 401; }, 'mistral');
pruefe($geprueft === ['GET', 'https://api.eu.mistral.ai/v1/models', ['authorization: Bearer ' . $schluessel]] && !KiModelle::bereit($org), 'Schlüsselprüfung über die Modellliste; abgelehnt steht Mistral nicht zur Wahl');

// Zugang aus der Zeit vor der Labs-Sperre (steht so in der Datenbank)
$pdo->prepare("UPDATE kbs_agent_zugaenge SET abgelehnt = 0, modelle = ? WHERE org_id = ? AND anbieter = 'mistral'")
    ->execute(['["labs-mistral-small-creative","mistral-medium-latest"]', $org]);
pruefe(KiModelle::verfuegbareIds($org) === ['mistral:mistral-medium-latest'] && !KiModelle::erlaubt($org, 'mistral:labs-mistral-small-creative', $pdo), 'Früher gespeicherte Labs-Modelle stehen nicht zur Wahl, andere bleiben');

// ---------- Eigene Verantwortung ----------
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'openai', 'openai-schluessel-1', ['gpt-6.2-sol']), 'eigene Verantwortung', 'GPT ohne Bestätigung abgelehnt');
pruefe(!isset(KiModelle::zugaenge($org, $pdo)['openai']), 'Dabei wird nichts gespeichert');
KiModelle::zugangSpeichern($pdo, $org, 'openai', 'openai-schluessel-1', ['gpt-6.2-sol'], bestaetigtVon: $admin);
$z = KiModelle::zugaenge($org, $pdo)['openai'];
pruefe($z['bestaetigt_von'] === $admin && $z['bestaetigt_am'] !== null, 'Person und Zeitpunkt gespeichert');
pruefe(KiModelle::bestaetigung($pdo, $org, $z) === 'bestätigt am ' . date('d.m.Y') . ' von Admin kimistral', 'Anzeige nennt Datum und Name');
$pdo->prepare("UPDATE kbs_agent_zugaenge SET bestaetigt_am = '2026-12-01 10:00:00' WHERE org_id = ? AND anbieter = 'openai'")->execute([$org]);
KiModelle::zugangSpeichern($pdo, $org, 'openai', '', ['gpt-6-luna']);
KiModelle::zugangSpeichern($pdo, $org, 'openai', 'openai-schluessel-2', ['gpt-6-luna'], bestaetigtVon: $admin + 1000);
$z = KiModelle::zugaenge($org, $pdo)['openai'];
pruefe($z['bestaetigt_am'] === '2026-12-01 10:00:00' && $z['bestaetigt_von'] === $admin && $z['schluessel'] === 'openai-schluessel-2', 'Spätere Änderungen lassen die Bestätigung unverändert');

// Zugang aus der Zeit vor der Bestätigung: läuft weiter, verlangt sie aber beim nächsten Speichern
$pdo->prepare("UPDATE kbs_agent_zugaenge SET bestaetigt_am = NULL, bestaetigt_von = NULL WHERE org_id = ? AND anbieter = 'openai'")->execute([$org]);
pruefe(KiModelle::erlaubt($org, 'openai:gpt-6-luna', $pdo) && KiModelle::bestaetigung($pdo, $org, KiModelle::zugaenge($org, $pdo)['openai']) === '', 'Bestehender Zugang läuft ohne Bestätigung weiter');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'openai', '', ['gpt-6.2-sol']), 'eigene Verantwortung', 'Beim nächsten Speichern ist sie Pflicht');
KiModelle::zugangSpeichern($pdo, $org, 'openai', '', ['gpt-6.2-sol'], bestaetigtVon: $admin + 1000);
pruefe(str_contains(KiModelle::bestaetigung($pdo, $org, KiModelle::zugaenge($org, $pdo)['openai']), 'gelöschten Person'), 'Der Nachweis bleibt, wenn es die Person nicht mehr gibt');
KiModelle::zugangEntfernen($pdo, $org, 'openai');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'openai', 'openai-schluessel-3', ['gpt-6.2-sol']), 'eigene Verantwortung', 'Nach dem Entfernen ist neu zu bestätigen');

// ---------- Frist ----------
KiModelle::zugangSpeichern($pdo, $org, 'openai', 'openai-schluessel-3', ['gpt-6.2-sol'], bestaetigtVon: $admin);
KiModelle::zugangSpeichern($pdo, $org, 'anthropic', 'claude-schluessel-3', ['claude-opus-5-5'], bestaetigtVon: $admin);
foreach (['mistral', 'openai', 'anthropic'] as $a) {
    $c = KiModelle::anbieterClient($org, $a, $pdo, 20);
    pruefe((new ReflectionProperty($c, 'frist'))->getValue($c) === 20, "Die kurze Frist des Tests kommt beim Client an ($a)");
}
