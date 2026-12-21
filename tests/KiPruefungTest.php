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
KiModelle::zugangSpeichern($pdo, $org, 'bedrock', 'bedrock-pruefung-123', ['anthropic.claude-opus-5-5'], 'eu-west-1');
KiModelle::zugangSpeichern($pdo, $org, 'anthropic', 'anthropic-pruefung-123', ['claude-sonnet-5-5']);
pruefe($anbieterDa() === ['bedrock', 'anthropic'], 'Nur eingerichtete Anbieter stehen zur Auswahl, keine gesperrten Vorschläge');
pruefe(array_column(KiModelle::auswahl($org, $pdo)[1]['modelle'], 'id') === ['anthropic:claude-sonnet-5-5'], 'Nur die freigegebenen Modelle');

// ---------- Anfragen ----------
$status = ['bedrock-mantle' => 401];
$pruefen();
$nach = [];
foreach ($gesehen as $a) {
    $nach[$a[1]] = $a;
}
pruefe(($nach['https://api.anthropic.com/v1/models'] ?? null) === ['GET', 'https://api.anthropic.com/v1/models', ['x-api-key: anthropic-pruefung-123', 'anthropic-version: 2023-06-01'], null], 'Anthropic: Modellliste mit x-api-key');
pruefe(($nach['https://bedrock-mantle.eu-west-1.api.aws/v1/chat/completions'] ?? null) === ['POST', 'https://bedrock-mantle.eu-west-1.api.aws/v1/chat/completions', ['authorization: Bearer bedrock-pruefung-123', 'content-type: application/json'], '{}'], 'Bedrock: leere Anfrage ohne Kosten (nach dem Zugriff scheitert sie erst am Inhalt)');
pruefe(count($gesehen) === 2, 'Je Anbieter eine Anfrage');

// ---------- Abgelehnt ----------
pruefe($anbieterDa() === ['anthropic'], 'Abgelehnter Schlüssel: Anbieter verschwindet aus der Auswahl');
pruefe(!KiModelle::erlaubt($org, 'bedrock:anthropic.claude-opus-5-5', $pdo) && KiModelle::zugaenge($org, $pdo)['bedrock']['abgelehnt'] === true, 'Das Modell ist auch nicht mehr wählbar');
pruefe(KiModelle::standard((new Organisationen($pdo))->nachId($org), $pdo) === 'anthropic:claude-sonnet-5-5', 'Statt des Standardmodells gilt ein gültiges');
$gesehen = [];
$pruefen(60);
pruefe($gesehen === [], 'Kurz danach wird nicht erneut gefragt');
$status = [];
$pruefen(6 * 60);
pruefe(count($gesehen) === 1 && str_contains($gesehen[0][1], 'bedrock-mantle') && $anbieterDa() === ['bedrock', 'anthropic'], 'Abgelehnte werden nach 5 Minuten erneut geprüft, gültige nicht');
pruefe(KiModelle::standard((new Organisationen($pdo))->nachId($org), $pdo) === 'bedrock:anthropic.claude-opus-5-5', 'Das gewählte Standardmodell bleibt erhalten');
$gesehen = [];
$pruefen(13 * 3600);
pruefe(count($gesehen) === 2, 'Gültige Schlüssel werden nach 12 Stunden erneut geprüft');

// ---------- Aussetzer ----------
$status = ['api.anthropic.com' => 403];
$pruefen(0, 'anthropic');
pruefe($anbieterDa() === ['bedrock'], '403 gilt als abgelehnt; gezielte Prüfung wirkt sofort');
$status = ['api.anthropic.com' => 0, 'bedrock-mantle' => 400];
$pruefen(26 * 3600);
pruefe($anbieterDa() === ['bedrock'], 'Netzfehler und Serverfehler ändern nichts am letzten Ergebnis');
$gesehen = [];
$pruefen(26 * 3600 + 6 * 60);
pruefe(count($gesehen) === 1 && !str_contains(json_encode($gesehen), 'bedrock'), 'Unklare Ergebnisse werden nach 5 Minuten wiederholt');

// ---------- Neuer Schlüssel ----------
$status = [];
KiModelle::zugangSpeichern($pdo, $org, 'anthropic', 'anthropic-neu-1234567', ['claude-sonnet-5-5']);
pruefe($anbieterDa() === ['bedrock', 'anthropic'], 'Ein neu gespeicherter Schlüssel gilt wieder');
$gesehen = [];
$pruefen(0);
pruefe(count($gesehen) === 1 && str_contains($gesehen[0][1], 'anthropic'), 'und wird beim nächsten Mal geprüft');

// ---------- Weitere Anbieter ----------
$status = [];
KiModelle::zugangSpeichern($pdo, $org, 'bedrock', 'ABSKpruefung-123456', ['anthropic.claude-opus-5-5'], 'eu-north-1');
$gesehen = [];
$pruefen(0, 'bedrock');
pruefe($gesehen[0][0] === 'POST' && $gesehen[0][1] === 'https://bedrock-mantle.eu-north-1.api.aws/v1/chat/completions' && $gesehen[0][3] === '{}', 'Bedrock: leere Anfrage an bedrock-mantle in der gewählten Region');

// ---------- Nachrüsten ----------
$pdo->exec('ALTER TABLE kbs_agent_zugaenge DROP COLUMN abgelehnt, DROP COLUMN pruefen_ab');
Db::nachruesten($pdo);
pruefe((bool)$pdo->query("SHOW COLUMNS FROM kbs_agent_zugaenge LIKE 'abgelehnt'")->fetch() && (bool)$pdo->query("SHOW COLUMNS FROM kbs_agent_zugaenge LIKE 'pruefen_ab'")->fetch(), 'Nachrüsten legt die Spalten an');

$pdo->prepare('DELETE FROM kbs_agent_zugaenge WHERE org_id = ?')->execute([$org]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute(['ALT-' . $org, $org]);
