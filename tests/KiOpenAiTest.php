<?php
// GPT direkt bei OpenAI (USA): für alle Organisationen wählbar, nur Modelle aus der Liste, Client und Anfrageformat, Schlüsselprüfung
$pdo = Db::get();
[$org] = testOrg($pdo, 'kiopenai', 'euer');
$schluessel = 'sk-openai-test-' . str_repeat('x', 20);

// ---------- Katalog und Einrichtung ----------
pruefe(isset(KiAnbieter::fuerOrg((new Organisationen($pdo))->nachId($org))['openai'])
    && in_array('openai', array_column(KiModelle::liste($org), 'anbieter'), true), 'Jede Organisation sieht OpenAI');
pruefe(str_contains(KiAnbieter::LISTE['openai'][2], 'auf eigene Verantwortung') && str_contains(KiAnbieter::LISTE['openai'][2], 'USA'),
    'Der Hinweis nennt die USA und die eigene Verantwortung beim Datenschutz');
pruefe(array_keys(KiAnbieter::OPENAI_MODELLE) === ['gpt-6.3-astra', 'gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna'], 'Aktuelle GPT-Modelle im Katalog');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'openai', $schluessel, ['gpt-irgendwas']), 'aus der Liste', 'Nur Modelle aus der Liste');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'openai', '', ['gpt-6.2-sol']), 'Schlüssel', 'Ohne Schlüssel kein Zugang');
KiModelle::zugangSpeichern($pdo, $org, 'openai', $schluessel, ['gpt-6.2-sol', 'gpt-6-luna'], bestaetigtVon: 1);
pruefe(KiModelle::verfuegbareIds($org) === ['openai:gpt-6.2-sol', 'openai:gpt-6-luna'], 'Zwei Modelle freigegeben');
pruefe(KiModelle::name('openai', 'gpt-6.2-sol') === KiAnbieter::OPENAI_MODELLE['gpt-6.2-sol'], 'Anzeigename aus dem Katalog');
$client = KiModelle::client($org, 'openai:gpt-6.2-sol');
pruefe($client instanceof KiClient && KiAnbieter::url('openai') === 'https://api.openai.com/v1', 'Client über die Chat-Completions-Schnittstelle von OpenAI');
pruefe(!KiModelle::liestDokumente('openai:gpt-6.2-sol'), 'Fotos und Scans liest weiterhin nur ein Claude-Modell');

// ---------- Anfrageformat ----------
$gesehen = [];
$transport = function (string $methode, string $url, ?array $daten) use (&$gesehen): array {
    $gesehen[] = [$methode, $url, $daten];
    return ['status' => 200, 'body' => '{"choices":[{"message":{"content":"Hallo"}}]}'];
};
$gpt = new KiClient('openai', KiAnbieter::url('openai'), $schluessel, $transport);
$antwort = $gpt->nachricht(['model' => 'gpt-6.2-sol', 'system' => 'S', 'messages' => [['role' => 'user', 'content' => 'Hi']], 'tools' => [], 'max_tokens' => 4096]);
[$methode, $url, $daten] = $gesehen[0];
pruefe($methode === 'POST' && $url === 'https://api.openai.com/v1/chat/completions' && $daten['model'] === 'gpt-6.2-sol', 'Anfrage an api.openai.com');
pruefe($daten['max_completion_tokens'] === KiClient::MAX_TOKENS_OPENAI && !isset($daten['max_tokens']), 'OpenAI: max_completion_tokens statt max_tokens');
pruefe($antwort['content'][0]['text'] === 'Hallo' && $antwort['stop_reason'] === 'end_turn', 'Antwort wird übersetzt');
$andere = new KiClient('eigen', 'https://ki.beispiel.de/v1', 'abcdefgh', $transport);
$andere->nachricht(['model' => 'x', 'system' => '', 'messages' => [['role' => 'user', 'content' => 'Hi']], 'tools' => []]);
pruefe($gesehen[1][2]['max_tokens'] === KiClient::MAX_TOKENS && !isset($gesehen[1][2]['max_completion_tokens']), 'Andere Anbieter behalten max_tokens');

// ---------- Schlüsselprüfung ----------
$pruefAufrufe = [];
$status = 200;
$pruefTransport = function (string $methode, string $url, array $kopf, ?string $koerper, ?string $ip) use (&$pruefAufrufe, &$status): int {
    $pruefAufrufe[] = [$methode, $url, $kopf, $koerper];
    return $status;
};
KiPruefung::pruefen($pdo, $org, $pruefTransport, 'openai', time());
pruefe($pruefAufrufe === [['GET', 'https://api.openai.com/v1/models', ['authorization: Bearer ' . $schluessel], null]], 'Prüfung: Modellliste mit Bearer-Schlüssel');
pruefe(KiModelle::zugaenge($org, $pdo)['openai']['abgelehnt'] === false, 'Gültiger Schlüssel');
$status = 401;
KiPruefung::pruefen($pdo, $org, $pruefTransport, 'openai', time());
pruefe(KiModelle::zugaenge($org, $pdo)['openai']['abgelehnt'] === true && KiModelle::auswahl($org, $pdo) === [], 'Abgelehnter Schlüssel: OpenAI steht nicht mehr zur Auswahl');
