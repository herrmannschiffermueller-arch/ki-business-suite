<?php
// Bilder über Stability AI (Amazon Bedrock): Zugriff, verschlüsselte Ablage, Gespräch (Bedrock als Attrappe)
$gesehen = [];
$antworten = [];
$transport = function (string $url, array $daten) use (&$gesehen, &$antworten): array {
    $gesehen[] = [$url, $daten];
    return array_shift($antworten) ?? ['status' => 0, 'body' => ''];
};
$json = fn(array $d, int $status = 200) => ['status' => $status, 'body' => json_encode($d)];
$bedrock = new BedrockBild('bedrock-bild-' . str_repeat('x', 20), KiAnbieter::STABILITY_MODELL_STANDARD, $transport);
$png = "\x89PNG\r\n\x1a\nBILD";
$bildAntwort = fn(string $bytes = null) => $json(['seeds' => [1], 'finish_reasons' => [null], 'images' => [base64_encode($bytes ?? $png)]]);

// ---------- Modelle ----------
pruefe(KiAnbieter::medienArt('stability.stable-image-ultra-v1:1') === 'bild' && KiAnbieter::medienArt('anthropic.claude-opus-5-5') === null, 'Nur Stability-Modelle sind Bildmodelle');
pruefe(KiAnbieter::nurChat('bedrock', 'stability.stable-image-core-v1:1') && !KiAnbieter::nurChat('bedrock', 'anthropic.claude-opus-5-5') && !KiAnbieter::nurChat('anthropic') && !KiAnbieter::gibt('stability') && !KiAnbieter::gibt('venice') && !KiAnbieter::gibt('openrouter') && !KiAnbieter::gibt('ionos'), 'Bildmodelle sind reine Chat-Modelle bei Bedrock; Venice und die übrigen Anbieter gibt es nicht mehr');
erwarteFehler(fn() => new BedrockBild('x', 'dall-e-3'), 'Unbekanntes Bildmodell', 'Nur zugelassene Bildmodelle');

// ---------- Bild ----------
$antworten = [$bildAntwort()];
pruefe($bedrock->bild('Ein Haus') === $png, 'Bild kommt als PNG zurück');
pruefe($gesehen[0] === ['https://bedrock-runtime.us-west-2.amazonaws.com/model/stability.stable-image-core-v1%3A1/invoke', ['prompt' => 'Ein Haus', 'aspect_ratio' => '1:1', 'output_format' => 'png']], 'Anfrage an Bedrock in us-west-2');
$gesehen = [];
$sd = new BedrockBild('k', 'stability.sd3-5-large-v1:0', $transport);
$antworten = [$bildAntwort()];
$sd->bild('Wald');
pruefe(($gesehen[0][1]['mode'] ?? '') === 'text-to-image', 'Stable Diffusion 3.5 verlangt den Modus text-to-image');
$antworten = [$json(['finish_reasons' => ['Filter reason: prompt'], 'images' => [null]])];
$abgelehnt = null;
try {
    $bedrock->bild('x');
} catch (BildAbgelehnt $e) {
    $abgelehnt = $e->getMessage();
}
pruefe($abgelehnt !== null && str_contains($abgelehnt, 'Inhaltsgründen'), 'Ablehnung aus Inhaltsgründen ist endgültig');
$antworten = [$json(['message' => 'denied'], 403)];
erwarteFehler(fn() => $bedrock->bild('x'), 'Schlüssel', 'Abgelehnter Schlüssel verständlich gemeldet');
$antworten = [$json([], 429)];
erwarteFehler(fn() => $bedrock->bild('x'), 'ausgelastet', 'Ratenbegrenzung');
$antworten = [$json(['images' => []])];
erwarteFehler(fn() => $bedrock->bild('x'), 'kein Bild', 'Antwort ohne Bild');
$antworten = [$bildAntwort('<html>')];
erwarteFehler(fn() => $bedrock->bild('x'), 'kein Bild', 'Antwort, die kein PNG ist');
$antworten = [['status' => 200, 'body' => '<html>Wartung</html>']];
erwarteFehler(fn() => $bedrock->bild('x'), 'kein Bild', 'HTML statt JSON');
$antworten = [];
erwarteFehler(fn() => $bedrock->bild('x'), 'nicht erreichbar', 'Netzfehler');

// ---------- Aufbau ----------
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'agentmedien', 'euer');
[$kunde, $kundeAdmin] = testOrg($pdo, 'agentmedien-kunde', 'euer');
$zweiter = (new Benutzer($pdo, $org))->anlegen(['name' => 'Zweit', 'email' => 'zweit@agentmedien.test', 'benutzername' => 'zweit-agentmedien',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$medienOrdner = sys_get_temp_dir() . '/kbs-medien-' . bin2hex(random_bytes(4));
AgentMedien::setzeBasis($medienOrdner);
Agent::schluesselSpeichern($pdo, $org, 'bedrock', 'bedrock-medien-' . str_repeat('y', 20), KiAnbieter::STABILITY_MODELL_STANDARD, 'eu-west-1');
erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $org, 'bedrock', '', ['stability.unbekannt-v1:0'], 'eu-west-1'), 'aus der Liste', 'Nur Modelle aus der Liste');
// Bildmodelle allein reichen nicht für „Mit KI-Modell“: Jede Frage würde sonst ein bezahltes Bild erzeugen
pruefe(!KiModelle::bereit($org, $pdo) && KiModelle::wahlFuer($laden(), $admin) === '', 'Nur Bildmodelle: nicht bereit, keine automatische Wahl');
erwarteFehler(fn() => Agent::modusSetzen($pdo, $org, 'ki'), 'einrichten', 'Nur Bildmodelle: kein „Mit KI-Modell“');
Agent::schluesselSpeichern($pdo, $org, 'anthropic', 'claude-neben-medien-1', 'claude-opus-5-5', bestaetigtVon: 1);
Agent::modusSetzen($pdo, $org, 'ki');
$dateien = fn() => glob("$medienOrdner/$org/*.bin") ?: [];
$zeilen = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_agent_medien WHERE org_id = $org")->fetchColumn();

// ---------- Ablage ----------
$medien = new AgentMedien($pdo, $laden(), $admin, $bedrock);
$antworten = [$bildAntwort()];
$id = $medien->erzeugeBild('Ein GEHEIMES Haus');
pruefe($medien->datei($id) === ['inhalt' => $png, 'typ' => 'image/png', 'name' => "bild-$id.png"], 'Bild abrufbar');
pruefe($medien->info($id) === ['id' => $id, 'art' => 'bild', 'status' => 'fertig', 'meldung' => ''], 'Stand eines Bildes');
$roh = (string)file_get_contents($dateien()[0]);
pruefe(!str_contains($roh, 'BILD') && !str_contains((string)$pdo->query("SELECT HEX(daten) FROM kbs_agent_medien WHERE id = $id")->fetchColumn(), strtoupper(bin2hex('GEHEIMES'))), 'Datei und Beschreibung verschlüsselt abgelegt');
$anderer = new AgentMedien($pdo, $laden(), $zweiter, $bedrock);
pruefe($anderer->info($id) === null, 'Andere Benutzer sehen es nicht');
erwarteFehler(fn() => $anderer->datei($id), 'gibt es nicht', 'Andere Benutzer laden nichts');
$antworten = [$json([], 500)];
erwarteFehler(fn() => $medien->erzeugeBild('x'), 'Serverfehler', 'Bedrock-Fehler wird gemeldet');
pruefe(count($dateien()) === 1 && $zeilen() === 1, 'Bedrock-Fehler hinterlässt weder Datei noch Zeile');
$fremd = new AgentMedien($pdo, (new Organisationen($pdo))->nachId($kunde), $kundeAdmin, $bedrock);
erwarteFehler(fn() => $fremd->erzeugeBild('x'), 'nicht verfügbar', 'Organisation ohne Bildmodell: kein Bild');

// Ablauf nach einem Tag
$pdo->prepare('UPDATE kbs_agent_medien SET erstellt_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 25 * 3600), $id]);
pruefe($medien->info($id) === null, 'Nach einem Tag ist das Bild weg');
AgentMedien::aufraeumen($pdo);
pruefe($dateien() === [] && $zeilen() === 0, 'Aufräumen löscht Datei und Zeile');

// Neues Gespräch: Ergebnisse weg, hochgeladenes Bild bleibt
$antworten = [$bildAntwort()];
$id = $medien->erzeugeBild('weg damit');
$pdo->exec("INSERT INTO kbs_agent_medien (org_id, benutzer_id, art, status, daten, erstellt_am) VALUES ($org, $admin, 'startbild', 'fertig', '{}', NOW())");
AgentMedien::verlaufLoeschen($pdo, $org, $admin);
pruefe($dateien() === [] && $pdo->query("SELECT art FROM kbs_agent_medien WHERE org_id = $org")->fetchAll(PDO::FETCH_COLUMN) === ['startbild'], 'Neues Gespräch löscht Ergebnisse, nicht das hochgeladene Bild');
$pdo->exec("DELETE FROM kbs_agent_medien WHERE org_id = $org");

// Benutzer löschen
$antworten = [$bildAntwort()];
$anderer->erzeugeBild('vom Zweiten');
(new Benutzer($pdo, $org))->loeschen($zweiter, $admin, $laden(), fn() => null);
pruefe($dateien() === [] && $zeilen() === 0, 'Benutzer löschen entfernt Datei und Zeile');

// Nachrüsten
$pdo->exec('DROP TABLE kbs_agent_medien');
Db::nachruesten($pdo);
pruefe((bool)$pdo->query("SHOW TABLES LIKE 'kbs_agent_medien'")->fetch(), 'Nachrüsten legt die Medientabelle an');

// ---------- Bild im Gespräch ----------
$anfragen = [];
$kiAntworten = [];
$attrappe = new class ($kiAntworten, $anfragen) implements KiModell {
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
$bildModell = 'bedrock:' . KiAnbieter::STABILITY_MODELL_STANDARD;
$agent = new Agent($pdo, $org, $admin, $attrappe, $bedrock);
pruefe(Agent::kreis($bildModell) === 'medien', 'Eigener Kreis für Bilder');
erwarteFehler(fn() => KiModelle::standardSetzen($pdo, $org, $bildModell), 'Standardmodell', 'Das Bildmodell ist nie Standard');
pruefe(!KiModelle::erlaubt($kunde, $bildModell, $pdo), 'Organisation ohne Zugang: kein Bildmodell');

$kiAntworten = [$text('Alles klar.')];
$agent->frage('VERTRAULICHFRAGE', 'anthropic:claude-opus-5-5');
$gesehen = [];
$anfragen = [];
$antworten = [$bildAntwort()];
$r = $agent->frage('Ein BILDWUNSCH', $bildModell);
$bildId = (int)($r['medien'][0]['id'] ?? 0);
pruefe(($r['medien'][0]['art'] ?? '') === 'bild' && $r['freigabe'] === null && $anfragen === [], 'Das Bild entsteht ohne Sprachmodell');
pruefe(count($gesehen) === 1 && $gesehen[0][1]['prompt'] === 'Ein BILDWUNSCH' && !str_contains(json_encode($gesehen), 'VERTRAULICHFRAGE'), 'Bedrock bekommt nur die Beschreibung');
$v = $agent->verlauf();
pruefe(($v[count($v) - 2]['content'][0]['text'] ?? '') === 'Ein BILDWUNSCH' && in_array(['type' => 'medium', 'medium_id' => $bildId], end($v)['content'], true), 'Verlauf zeigt Wunsch und Bild');
$kiAntworten = [$text('M.')];
$anfragen = [];
$agent->frage('Weiter', 'anthropic:claude-opus-5-5');
$alles = json_encode($anfragen, JSON_UNESCAPED_UNICODE);
pruefe(!str_contains($alles, 'BILDWUNSCH') && !str_contains($alles, 'medium'), 'Kein Sprachmodell sieht den Bildverlauf');

$vorher = count($agent->verlauf());
$antworten = [$json([], 403)];
erwarteFehler(fn() => $agent->frage('Noch eins', $bildModell), 'Schlüssel', 'Bedrock-Fehler beim Bild');
pruefe(count($agent->verlauf()) === $vorher, 'Bei einem Fehler bleibt der Verlauf unverändert');
$agent->verlaufLoeschen();
pruefe($agent->verlauf() === [] && $dateien() === [], 'Neues Gespräch löscht auch die Bilder');

// ---------- Eigenes Bild (Upload für Beiträge) ----------
$echtesPng = fn(int $b, int $h) => "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', $b, $h, 8, 2, 0, 0, 0) . pack('N', 0) . 'PIXEL';
$medien = new AgentMedien($pdo, $laden(), $admin, $bedrock);
erwarteFehler(fn() => $medien->startbildSpeichern('nur Text', 'bild.png'), 'PNG, JPEG', 'Kein Bild');
erwarteFehler(fn() => $medien->startbildSpeichern($echtesPng(200, 800), 'schmal.png'), '300', 'Zu kleines Bild');
$s = $medien->startbildSpeichern($echtesPng(300, 300), '../Mein Start.png');
pruefe($s['quelle'] === 'upload' && $s['name'] === 'Mein Start.png' && $medien->startbild() === $s, 'Ein hochgeladenes Bild gilt für Beiträge');
$medien->startbildEntfernen();
pruefe($medien->startbild() === null && $dateien() === [], 'Bild entfernen');
$antworten = [$bildAntwort($echtesPng(1024, 1024))];
$agent->frage('Ein Turm', $bildModell);
pruefe(($medien->startbild()['quelle'] ?? '') === 'bild', 'Ohne Upload gilt das zuletzt erzeugte Bild');
$agent->verlaufLoeschen();

// ---------- Ablage nicht beschreibbar ----------
$sperrdatei = (string)tempnam(sys_get_temp_dir(), 'kbs'); // eine Datei als Basis: darunter lässt sich nichts anlegen
AgentMedien::setzeBasis($sperrdatei);
$gesehen = [];
$antworten = [$bildAntwort()];
erwarteFehler(fn() => $medien->erzeugeBild('x'), 'nicht beschreibbar', 'Ordner nicht beschreibbar: kein bezahltes Bild');
pruefe($gesehen === [], 'Dabei wird Bedrock nicht gefragt');
AgentMedien::setzeBasis($medienOrdner);
$antworten = [];
erwarteFehler(fn() => $medien->erzeugeBild('x'), 'AWS-Rechnung', 'Bild ohne Antwort: Hinweis auf mögliche Kosten');
@unlink($sperrdatei);

// ---------- Ende ----------
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute(['ALT-' . $org, $org]);
@rmdir("$medienOrdner/$org");
@rmdir($medienOrdner);
AgentMedien::setzeBasis(null);
