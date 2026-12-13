<?php
// Schlüsselprüfung: Im KI-Assistenten stehen nur Modelle zur Wahl, deren API-Schlüssel hinterlegt ist und nicht abgelehnt wird
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'kipruefung', 'euer');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $org]);

$gesehen = [];
$status = [];
$transport = function (string $methode, string $url, array $kopf, ?string $koerper) use (&$gesehen, &$status): int {
    $gesehen[] = [$methode, $url, $kopf, $koerper];
    foreach ($status as $teil => $s) {
        if (str_contains($url, $teil)) {
            return $s;
        }
    }
    return 200;
};
$anbieterDa = fn() => array_column(KiModelle::auswahl($org, $pdo), 'anbieter');
$pruefen = fn(int $spaeter = 0, ?string $nur = null) => KiPruefung::pruefen($pdo, $org, $transport, $nur, time() + $spaeter);

pruefe(KiModelle::auswahl($org, $pdo) === [], 'Ohne Schlüssel gibt es nichts zur Auswahl');
KiModelle::zugangSpeichern($pdo, $org, 'mistral', 'mistral-pruefung-123', ['mistral-large-latest']);
KiModelle::zugangSpeichern($pdo, $org, 'anthropic', 'anthropic-pruefung-123', ['claude-sonnet-5-5']);
KiModelle::zugangSpeichern($pdo, $org, 'venice', 'venice-pruefung-123', ['kimi-k3-1-pro']);
pruefe($anbieterDa() === ['mistral', 'anthropic', 'venice'], 'Nur eingerichtete Anbieter stehen zur Auswahl, keine gesperrten Vorschläge');
pruefe(array_column(KiModelle::auswahl($org, $pdo)[1]['modelle'], 'id') === ['anthropic:claude-sonnet-5-5'], 'Nur die freigegebenen Modelle');

// ---------- Anfragen ----------
$status = ['mistral' => 401];
$pruefen();
$nach = [];
foreach ($gesehen as $a) {
    $nach[$a[1]] = $a;
}
pruefe(($nach['https://api.eu.mistral.ai/v1/models'] ?? null) === ['GET', 'https://api.eu.mistral.ai/v1/models', ['authorization: Bearer mistral-pruefung-123'], null], 'Mistral: Modellliste mit dem Schlüssel');
pruefe(($nach['https://api.anthropic.com/v1/models'] ?? null) === ['GET', 'https://api.anthropic.com/v1/models', ['x-api-key: anthropic-pruefung-123', 'anthropic-version: 2023-06-01'], null], 'Anthropic: Modellliste mit x-api-key');
pruefe(($nach['https://api.venice.ai/api/v1/chat/completions'] ?? null) === ['POST', 'https://api.venice.ai/api/v1/chat/completions', ['authorization: Bearer venice-pruefung-123', 'content-type: application/json'], '{}'], 'Venice: leere Anfrage ohne Kosten (die Modellliste ist dort öffentlich)');
pruefe(count($gesehen) === 3, 'Je Anbieter eine Anfrage');

// ---------- Abgelehnt ----------
pruefe($anbieterDa() === ['anthropic', 'venice'], 'Abgelehnter Schlüssel: Anbieter verschwindet aus der Auswahl');
pruefe(!KiModelle::erlaubt($org, 'mistral:mistral-large-latest', $pdo) && KiModelle::zugaenge($org, $pdo)['mistral']['abgelehnt'] === true, 'Das Modell ist auch nicht mehr wählbar');
pruefe(KiModelle::standard((new Organisationen($pdo))->nachId($org), $pdo) === 'anthropic:claude-sonnet-5-5', 'Statt des Standardmodells gilt ein gültiges');
$gesehen = [];
$pruefen(60);
pruefe($gesehen === [], 'Kurz danach wird nicht erneut gefragt');
$status = [];
$pruefen(6 * 60);
pruefe(count($gesehen) === 1 && str_contains($gesehen[0][1], 'mistral') && $anbieterDa() === ['mistral', 'anthropic', 'venice'], 'Abgelehnte werden nach 5 Minuten erneut geprüft, gültige nicht');
pruefe(KiModelle::standard((new Organisationen($pdo))->nachId($org), $pdo) === 'mistral:mistral-large-latest', 'Das gewählte Standardmodell bleibt erhalten');
$gesehen = [];
$pruefen(13 * 3600);
pruefe(count($gesehen) === 3, 'Gültige Schlüssel werden nach 12 Stunden erneut geprüft');

// ---------- Aussetzer ----------
$status = ['anthropic' => 403];
$pruefen(0, 'anthropic');
pruefe($anbieterDa() === ['mistral', 'venice'], '403 gilt als abgelehnt; gezielte Prüfung wirkt sofort');
$status = ['anthropic' => 0, 'mistral' => 500, 'venice' => 400];
$pruefen(26 * 3600);
pruefe($anbieterDa() === ['mistral', 'venice'], 'Netzfehler und Serverfehler ändern nichts am letzten Ergebnis');
$gesehen = [];
$pruefen(26 * 3600 + 6 * 60);
pruefe(count($gesehen) === 2 && !str_contains(json_encode($gesehen), 'venice'), 'Unklare Ergebnisse werden nach 5 Minuten wiederholt');

// ---------- Neuer Schlüssel ----------
$status = [];
KiModelle::zugangSpeichern($pdo, $org, 'anthropic', 'anthropic-neu-1234567', ['claude-sonnet-5-5']);
pruefe($anbieterDa() === ['mistral', 'anthropic', 'venice'], 'Ein neu gespeicherter Schlüssel gilt wieder');
$gesehen = [];
$pruefen(0);
pruefe(count($gesehen) === 1 && str_contains($gesehen[0][1], 'anthropic'), 'und wird beim nächsten Mal geprüft');

// ---------- Weitere Anbieter ----------
$status = [];
KiModelle::zugangSpeichern($pdo, $org, 'bedrock', 'ABSKpruefung-123456', ['anthropic.claude-opus-5-5'], 'eu-north-1');
KiModelle::zugangSpeichern($pdo, $org, 'openrouter', 'openrouter-pruefung-1', [], '');
$gesehen = [];
$pruefen(0, 'bedrock');
$pruefen(0, 'openrouter');
pruefe($gesehen[0][0] === 'POST' && $gesehen[0][1] === 'https://bedrock-mantle.eu-north-1.api.aws/anthropic/v1/messages' && $gesehen[0][3] === '{}', 'Bedrock: leere Anfrage in der gewählten Region');
pruefe($gesehen[1][1] === 'https://openrouter.ai/api/v1/key', 'OpenRouter: Schlüsselabfrage (die Modellliste ist öffentlich)');

// ---------- Nachrüsten ----------
$pdo->exec('ALTER TABLE kbs_agent_zugaenge DROP COLUMN abgelehnt, DROP COLUMN pruefen_ab');
Db::nachruesten($pdo);
pruefe((bool)$pdo->query("SHOW COLUMNS FROM kbs_agent_zugaenge LIKE 'abgelehnt'")->fetch() && (bool)$pdo->query("SHOW COLUMNS FROM kbs_agent_zugaenge LIKE 'pruefen_ab'")->fetch(), 'Nachrüsten legt die Spalten an');

$pdo->prepare('DELETE FROM kbs_agent_zugaenge WHERE org_id = ?')->execute([$org]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute(['ALT-' . $org, $org]);
