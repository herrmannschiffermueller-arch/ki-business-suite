<?php
// Bild und Video über Venice: Zugriff, verschlüsselte Ablage, Gespräch, Preisfreigabe (Venice als Attrappe)
$gesehen = [];
$antworten = [];
$transport = function (string $methode, string $url, ?array $daten, bool $mitSchluessel) use (&$gesehen, &$antworten): array {
    $gesehen[] = [$methode, $url, $daten, $mitSchluessel];
    return array_shift($antworten) ?? ['status' => 0, 'body' => '', 'typ' => ''];
};
$json = fn(array $d, int $status = 200) => ['status' => $status, 'typ' => 'application/json', 'body' => json_encode($d)];
$venice = new VeniceMedien('venice-medien-' . str_repeat('x', 20), $transport);
$png = "\x89PNG\r\n\x1a\nBILD";
$mp4 = "\x00\x00\x00\x18ftypmp42VIDEO";

// ---------- Modelle ----------
pruefe(KiAnbieter::medienArt(KiAnbieter::BILD_MODELL) === 'bild' && KiAnbieter::medienArt(KiAnbieter::VIDEO_MODELL) === 'video' && KiAnbieter::medienArt(KiAnbieter::HAPPYWAN_MODELL) === 'video' && KiAnbieter::medienArt('kimi-k3-1-pro') === null, 'Art der Venice-Modelle');

// ---------- Bild ----------
$antworten = [$json(['images' => [base64_encode($png)]])];
pruefe($venice->bild('Ein Haus') === $png, 'Bild kommt als PNG zurück');
pruefe($gesehen[0] === ['POST', 'https://api.venice.ai/api/v1/image/generate', ['model' => 'gpt-image-2-6-flare', 'prompt' => 'Ein Haus', 'aspect_ratio' => '1:1', 'resolution' => '1K', 'quality' => 'medium', 'format' => 'png'], true], 'Anfrage nur mit der Beschreibung');
$antworten = [$json(['error' => 'x'], 422)];
$abgelehnt = null;
try {
    $venice->bild('x');
} catch (VeniceAbgelehnt $e) {
    $abgelehnt = $e->getMessage();
}
pruefe($abgelehnt !== null && str_contains($abgelehnt, 'Inhaltsgründen'), 'Ablehnung aus Inhaltsgründen ist endgültig');
$antworten = [$json([], 402)];
erwarteFehler(fn() => $venice->bild('x'), 'Guthaben', 'Fehlendes Guthaben verständlich gemeldet');
$antworten = [$json(['images' => []])];
erwarteFehler(fn() => $venice->bild('x'), 'kein Bild', 'Antwort ohne Bild');
$antworten = [$json(['images' => [base64_encode('<html>')]])];
erwarteFehler(fn() => $venice->bild('x'), 'kein Bild', 'Antwort, die kein PNG ist');
$antworten = [['status' => 200, 'typ' => 'text/html', 'body' => '<html>Wartung</html>']];
erwarteFehler(fn() => $venice->bild('x'), 'kein Bild', 'HTML statt JSON');
$antworten = [];
erwarteFehler(fn() => $venice->bild('x'), 'nicht erreichbar', 'Netzfehler');

// ---------- Video ----------
$gesehen = [];
$antworten = [$json(['quote' => 0.42])];
pruefe($venice->preis() === 0.42 && $gesehen[0] === ['POST', 'https://api.venice.ai/api/v1/video/quote', ['model' => 'seedance-2-5-flash-image-to-video-basic', 'duration' => '5s', 'resolution' => '720p', 'audio' => true], true], 'Preisabfrage');
$gesehen = [];
$antworten = [$json(['quote' => 0.3])];
pruefe($venice->preis('happywan-image-to-video') === 0.3 && $gesehen[0][2]['model'] === 'happywan-image-to-video', 'Preisabfrage für HappyWan');
$gesehen = [];
erwarteFehler(fn() => $venice->preis('wan-3-0-pro-image-to-video'), 'Unbekanntes Videomodell', 'Nur zugelassene Videomodelle');
pruefe($gesehen === [], 'Unbekanntes Modell: keine Anfrage an Venice');
$antworten = [$json([])];
erwarteFehler(fn() => $venice->preis(), 'keinen Preis', 'Preisabfrage ohne Preis');
$gesehen = [];
$antworten = [$json(['queue_id' => 'q-1', 'download_url' => 'https://speicher.example/v.mp4'])];
pruefe($venice->einreihen('Kamerafahrt', $png, 'image/png') === ['auftrag' => 'q-1', 'adresse' => 'https://speicher.example/v.mp4'], 'Auftrag eingereiht');
pruefe($gesehen[0][1] === 'https://api.venice.ai/api/v1/video/queue' && $gesehen[0][2] === ['model' => 'seedance-2-5-flash-image-to-video-basic', 'prompt' => 'Kamerafahrt', 'duration' => '5s', 'resolution' => '720p', 'audio' => true, 'image_url' => 'data:image/png;base64,' . base64_encode($png)], 'Nur Beschreibung und Startbild gehen an Venice');
$antworten = [$json([])];
erwarteFehler(fn() => $venice->einreihen('x', $png, 'image/png'), 'Auftragsnummer', 'Ohne Auftragsnummer');
$antworten = [['status' => 200, 'typ' => 'video/mp4', 'body' => $mp4]];
pruefe($venice->abholen('q-1', '') === $mp4, 'Fertiges Video direkt');
$antworten = [$json(['status' => 'PROCESSING'])];
pruefe($venice->abholen('q-1', '') === null, 'Noch in Arbeit');
$gesehen = [];
$antworten = [$json(['status' => 'COMPLETED']), ['status' => 200, 'typ' => 'application/octet-stream', 'body' => $mp4]];
pruefe($venice->abholen('q-1', 'https://speicher.example/v.mp4') === $mp4 && $gesehen[1] === ['GET', 'https://speicher.example/v.mp4', null, false], 'Download ohne den Venice-Schlüssel');
$gesehen = [];
$antworten = [$json(['status' => 'COMPLETED'])];
erwarteFehler(fn() => $venice->abholen('q-1', 'http://speicher.example/v.mp4'), 'Video', 'Unverschlüsselte Adresse wird nicht geladen');
pruefe(count($gesehen) === 1, 'Kein Abruf über http');
$antworten = [['status' => 200, 'typ' => 'text/html', 'body' => '<html>']];
erwarteFehler(fn() => $venice->abholen('q-1', ''), 'Video', 'Unbrauchbare Antwort beim Abholen');
$antworten = [$json(['status' => 'COMPLETED']), ['status' => 200, 'typ' => 'text/html', 'body' => '<html>']];
erwarteFehler(fn() => $venice->abholen('q-1', 'https://speicher.example/v.mp4'), 'Video', 'Download, der kein MP4 ist');
$antworten = [$json([], 500)];
$venice->abschliessen('q-1');
pruefe(true, 'Fehler beim Aufräumen bei Venice sind unschädlich');

// ---------- Aufbau ----------
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'agentmedien', 'euer');
[$kunde, $kundeAdmin] = testOrg($pdo, 'agentmedien-kunde', 'euer');
$zweiter = (new Benutzer($pdo, $org))->anlegen(['name' => 'Zweit', 'email' => 'zweit@agentmedien.test', 'benutzername' => 'zweit-agentmedien',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $org]);
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$medienOrdner = sys_get_temp_dir() . '/kbs-medien-' . bin2hex(random_bytes(4));
AgentMedien::setzeBasis($medienOrdner);
Agent::schluesselSpeichern($pdo, $org, 'venice', 'venice-medien-' . str_repeat('y', 20), KiAnbieter::BILD_MODELL);
Agent::schluesselSpeichern($pdo, $org, 'venice', '', KiAnbieter::VIDEO_MODELL);
// Bild- und Videomodelle allein reichen nicht für „Mit KI-Modell“: Jede Frage würde sonst ein bezahltes Bild erzeugen
pruefe(!KiModelle::bereit($org, $pdo) && KiModelle::wahlFuer($laden(), $admin) === '', 'Nur Medienmodelle: nicht bereit, keine automatische Wahl');
erwarteFehler(fn() => Agent::modusSetzen($pdo, $org, 'ki'), 'einrichten', 'Nur Medienmodelle: kein „Mit KI-Modell“');
Agent::schluesselSpeichern($pdo, $org, 'mistral', 'mistral-neben-medien', 'mistral-large-latest');
Agent::modusSetzen($pdo, $org, 'ki');
$dateien = fn() => glob("$medienOrdner/$org/*.bin") ?: [];
$zeilen = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_agent_medien WHERE org_id = $org")->fetchColumn();

// ---------- Ablage ----------
$medien = new AgentMedien($pdo, $laden(), $admin, $venice);
$antworten = [$json(['images' => [base64_encode($png)]])];
$id = $medien->erzeugeBild('Ein GEHEIMES Haus');
pruefe($medien->datei($id) === ['inhalt' => $png, 'typ' => 'image/png', 'name' => "bild-$id.png"], 'Bild abrufbar');
pruefe($medien->info($id) === ['id' => $id, 'art' => 'bild', 'status' => 'fertig', 'meldung' => ''], 'Stand eines Bildes');
$roh = (string)file_get_contents($dateien()[0]);
pruefe(!str_contains($roh, 'BILD') && !str_contains((string)$pdo->query("SELECT HEX(daten) FROM kbs_agent_medien WHERE id = $id")->fetchColumn(), strtoupper(bin2hex('GEHEIMES'))), 'Datei und Beschreibung verschlüsselt');
$anderer = new AgentMedien($pdo, $laden(), $zweiter, $venice);
pruefe($anderer->info($id) === null, 'Andere Benutzer sehen es nicht');
erwarteFehler(fn() => $anderer->datei($id), 'gibt es nicht', 'Andere Benutzer laden nichts');
$antworten = [$json([], 500)];
erwarteFehler(fn() => $medien->erzeugeBild('x'), 'Serverfehler', 'Venice-Fehler wird gemeldet');
pruefe(count($dateien()) === 1 && $zeilen() === 1, 'Venice-Fehler hinterlässt weder Datei noch Zeile');
$fremd = new AgentMedien($pdo, (new Organisationen($pdo))->nachId($kunde), $kundeAdmin, $venice);
erwarteFehler(fn() => $fremd->erzeugeBild('x'), 'nicht verfügbar', 'Kundenorganisation: kein Bild');

// Ablauf nach einem Tag
$pdo->prepare('UPDATE kbs_agent_medien SET erstellt_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 25 * 3600), $id]);
pruefe($medien->info($id) === null, 'Nach einem Tag ist das Bild weg');
AgentMedien::aufraeumen($pdo);
pruefe($dateien() === [] && $zeilen() === 0, 'Aufräumen löscht Datei und Zeile');

// Neues Gespräch: Ergebnisse weg, Startbild bleibt
$antworten = [$json(['images' => [base64_encode($png)]])];
$id = $medien->erzeugeBild('weg damit');
$pdo->exec("INSERT INTO kbs_agent_medien (org_id, benutzer_id, art, status, daten, erstellt_am) VALUES ($org, $admin, 'startbild', 'fertig', '{}', NOW())");
AgentMedien::verlaufLoeschen($pdo, $org, $admin);
pruefe($dateien() === [] && $pdo->query("SELECT art FROM kbs_agent_medien WHERE org_id = $org")->fetchAll(PDO::FETCH_COLUMN) === ['startbild'], 'Neues Gespräch löscht Ergebnisse, nicht das Startbild');
$pdo->exec("DELETE FROM kbs_agent_medien WHERE org_id = $org");

// Benutzer löschen
$antworten = [$json(['images' => [base64_encode($png)]])];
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
$auf = fn(string $name, array $input, string $id) => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input]], 'stop_reason' => 'tool_use'];
Agent::schluesselSpeichern($pdo, $org, 'venice', '', 'glm-5-3-flash-uncensored');
Agent::schluesselSpeichern($pdo, $org, 'mistral', 'mistral-neben-medien', 'mistral-large-latest');
testSchalter($pdo, $org, ['websuche']);
$bildModell = 'venice:' . KiAnbieter::BILD_MODELL;
$glmModell = 'venice:glm-5-3-flash-uncensored';
$agent = new Agent($pdo, $org, $admin, $attrappe, $venice);
pruefe(Agent::kreis($bildModell) === 'medien' && Agent::kreis('venice:' . KiAnbieter::VIDEO_MODELL) === 'medien' && Agent::kreis($glmModell) === 'venice', 'Eigener Kreis für Bild und Video');
erwarteFehler(fn() => KiModelle::standardSetzen($pdo, $org, $bildModell), 'Standardmodell', 'Das Bildmodell ist nie Standard');
pruefe(!KiModelle::erlaubt($kunde, $bildModell, $pdo) && !KiModelle::erlaubt($kunde, 'venice:' . KiAnbieter::VIDEO_MODELL, $pdo), 'Kundenorganisation: weder Bild noch Video');

$kiAntworten = [$text('Alles klar.')];
$agent->frage('VERTRAULICHFRAGE', 'mistral:mistral-large-latest');
$gesehen = [];
$anfragen = [];
$antworten = [$json(['images' => [base64_encode($png)]])];
$r = $agent->frage('Ein BILDWUNSCH', $bildModell);
$bildId = (int)($r['medien'][0]['id'] ?? 0);
pruefe(($r['medien'][0]['art'] ?? '') === 'bild' && $r['freigabe'] === null && $anfragen === [], 'Das Bild entsteht ohne Sprachmodell');
pruefe(count($gesehen) === 1 && $gesehen[0][2]['prompt'] === 'Ein BILDWUNSCH' && !str_contains(json_encode($gesehen), 'VERTRAULICHFRAGE'), 'Venice bekommt nur die Beschreibung');
$v = $agent->verlauf();
pruefe(($v[count($v) - 2]['content'][0]['text'] ?? '') === 'Ein BILDWUNSCH' && in_array(['type' => 'medium', 'medium_id' => $bildId], end($v)['content'], true), 'Verlauf zeigt Wunsch und Bild');
$kiAntworten = [$text('M.'), $text('G.')];
$anfragen = [];
$agent->frage('Weiter', 'mistral:mistral-large-latest');
$agent->frage('Weiter', $glmModell);
$alles = json_encode($anfragen, JSON_UNESCAPED_UNICODE);
pruefe(!str_contains($alles, 'BILDWUNSCH') && !str_contains($alles, 'medium'), 'Kein Sprachmodell sieht den Bildverlauf');

$vorher = count($agent->verlauf());
$antworten = [$json([], 402)];
erwarteFehler(fn() => $agent->frage('Noch eins', $bildModell), 'Guthaben', 'Venice-Fehler beim Bild');
pruefe(count($agent->verlauf()) === $vorher, 'Bei einem Fehler bleibt der Verlauf unverändert');

// Freigabe eines Chat-Modells, danach auf das Bildmodell gewechselt
$kiAntworten = [$auf('seite_lesen', ['adresse' => 'https://unbekannt.example/'], 'm1')];
$f = $agent->frage('Lies etwas', $glmModell);
$kiAntworten = [$text('Gut.')];
$anfragen = [];
$gesehen = [];
$agent->entscheiden($f['freigabe']['token'], false, $bildModell);
pruefe(($anfragen[0]['model'] ?? '') === 'glm-5-3-flash-uncensored' && $gesehen === [], 'Die Entscheidung läuft nie mit einem Medienmodell weiter');

$agent->verlaufLoeschen();
pruefe($agent->verlauf() === [] && $dateien() === [], 'Neues Gespräch löscht auch die Bilder');

// ---------- Startbild ----------
$echtesPng = fn(int $b, int $h) => "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', $b, $h, 8, 2, 0, 0, 0) . pack('N', 0) . 'PIXEL';
$medien = new AgentMedien($pdo, $laden(), $admin, $venice);
$videoModell = 'venice:' . KiAnbieter::VIDEO_MODELL;
$gesehen = [];
erwarteFehler(fn() => $agent->frage('Kamerafahrt', $videoModell), 'Startbild', 'Ohne Startbild kein Video');
pruefe($gesehen === [] && $agent->verlauf() === [], 'Dabei wird weder Venice gefragt noch etwas gespeichert');
erwarteFehler(fn() => $medien->startbildSpeichern('nur Text', 'bild.png'), 'PNG, JPEG', 'Kein Bild');
erwarteFehler(fn() => $medien->startbildSpeichern($echtesPng(200, 800), 'schmal.png'), '300', 'Zu kleines Startbild');
erwarteFehler(fn() => $medien->startbildSpeichern($echtesPng(400, 400) . str_repeat('x', 10 * 1024 * 1024), 'gross.png'), '10 MB', 'Zu großes Startbild');
$medien->startbildSpeichern($echtesPng(400, 400), 'erstes.png');
$s = $medien->startbildSpeichern($echtesPng(300, 300), '../Mein Start.png');
pruefe($s['quelle'] === 'upload' && $s['name'] === 'Mein Start.png' && $medien->startbild() === $s && $zeilen() === 1, 'Ein hochgeladenes Startbild ersetzt das vorige');
$medien->startbildEntfernen();
pruefe($medien->startbild() === null && $dateien() === [], 'Startbild entfernen');
$antworten = [$json(['images' => [base64_encode($echtesPng(1024, 1024))]])];
$agent->frage('Ein Turm', $bildModell);
pruefe(($medien->startbild()['quelle'] ?? '') === 'bild', 'Ohne Upload gilt das zuletzt erzeugte Bild');
$medien->startbildSpeichern($echtesPng(300, 300), 'start.png');

// ---------- Preisfreigabe ----------
$gesehen = [];
$antworten = [$json(['quote' => 0.42])];
$f = $agent->frage('Kamerafahrt um den TURM', $videoModell);
pruefe(array_column($gesehen, 1) === ['https://api.venice.ai/api/v1/video/quote'], 'Vor der Freigabe nur die kostenlose Preisabfrage');
$besch = (string)($f['freigabe']['beschreibung'] ?? '');
pruefe(($f['freigabe']['aktion'] ?? '') === 'video_erzeugen' && str_contains($besch, '0,42 $') && str_contains($besch, '5 s, 720p, mit Ton') && str_contains($besch, 'Kamerafahrt um den TURM') && str_contains($besch, 'start.png'), 'Die Freigabe nennt Preis, Länge, Startbild und Wunsch');
$gesehen = [];
$r = $agent->entscheiden($f['freigabe']['token'], false);
pruefe($gesehen === [] && str_contains($r['antwort'], 'kein Video'), 'Abgelehnt: kein Auftrag');
$antworten = [$json(['quote' => 0.42])];
$f = $agent->frage('Noch einmal', $videoModell);
$pdo->prepare('UPDATE kbs_agent_freigaben SET ablauf = ? WHERE token = ?')->execute([date('Y-m-d H:i:s', time() - 5), $f['freigabe']['token']]);
$gesehen = [];
$r = $agent->entscheiden($f['freigabe']['token'], true);
pruefe($gesehen === [] && str_contains($r['antwort'], 'abgelaufen'), 'Abgelaufen: kein Auftrag');

$antworten = [$json(['quote' => 0.42])];
$f = $agent->frage('Jetzt wirklich', $videoModell);
$gesehen = [];
$anfragen = [];
$antworten = [$json(['queue_id' => 'q-77', 'download_url' => 'https://speicher.example/v.mp4'])];
$r = $agent->entscheiden($f['freigabe']['token'], true);
$videoId = (int)($r['medien'][0]['id'] ?? 0);
pruefe(array_column($gesehen, 1) === ['https://api.venice.ai/api/v1/video/queue'] && $gesehen[0][2]['image_url'] === 'data:image/png;base64,' . base64_encode($echtesPng(300, 300)) && $anfragen === [], 'Genau ein Auftrag mit dem Startbild, ohne Sprachmodell');
pruefe(($r['medien'][0]['status'] ?? '') === 'laeuft', 'Das Video läuft');
erwarteFehler(fn() => $agent->entscheiden($f['freigabe']['token'], true), 'entschieden', 'Zweiter Klick bestellt nichts');
pruefe(count($gesehen) === 1, 'Weiterhin nur ein Auftrag');
erwarteFehler(fn() => $agent->frage('Noch eins', $videoModell), 'wird noch', 'Nur ein Video gleichzeitig');
$vorher = count($agent->verlauf());
erwarteFehler(fn() => $agent->verlaufLoeschen(), 'wird noch', 'Neues Gespräch erst nach dem Video');
pruefe(count($agent->verlauf()) === $vorher, 'Der Verlauf bleibt');

// ---------- Stand abfragen ----------
$gesehen = [];
$antworten = [$json(['status' => 'PROCESSING'])];
pruefe($medien->stand($videoId)['status'] === 'laeuft', 'Noch in Arbeit');
$antworten = [];
pruefe($medien->stand($videoId)['status'] === 'laeuft', 'Ein Netzaussetzer verwirft das Video nicht');
$zweiteVerbindung = Db::verbinden(TEST_DB_NAME);
$zweiteVerbindung->query("SELECT GET_LOCK('kbs_medium_$videoId', 0)")->fetchColumn();
$gesehen = [];
pruefe($medien->stand($videoId)['status'] === 'laeuft' && $gesehen === [], 'Zweite gleichzeitige Abfrage fragt Venice nicht');
$zweiteVerbindung->query("SELECT RELEASE_LOCK('kbs_medium_$videoId')")->fetchColumn();
$antworten = [['status' => 200, 'typ' => 'video/mp4', 'body' => $mp4], $json(['success' => true])];
pruefe($medien->stand($videoId, time() + 1200)['status'] === 'fertig', 'Spät abgeholt: das fertige Video wird nicht verworfen');
pruefe($medien->datei($videoId)['typ'] === 'video/mp4' && $medien->datei($videoId)['inhalt'] === $mp4 && array_column($gesehen, 1) === ['https://api.venice.ai/api/v1/video/retrieve', 'https://api.venice.ai/api/v1/video/complete'], 'Gespeichert, dann bei Venice aufgeräumt');
$gesehen = [];
pruefe($medien->stand($videoId)['status'] === 'fertig' && $gesehen === [], 'Fertig: keine weitere Abfrage');

// ---------- Zweites Videomodell: HappyWan ----------
$happyWan = 'venice:' . KiAnbieter::HAPPYWAN_MODELL;
pruefe(!KiModelle::erlaubt($org, $happyWan, $pdo) && KiAnbieter::videoErlaubt($org, $pdo) && !KiAnbieter::videoErlaubt($kunde, $pdo), 'HappyWan erst nach dem Einrichten; Startbild schon mit Seedance');
erwarteFehler(fn() => $agent->frage('Mit HappyWan', $happyWan), 'Modell', 'Nicht eingerichtetes HappyWan wird abgewiesen');
Agent::schluesselSpeichern($pdo, $org, 'venice', '', KiAnbieter::HAPPYWAN_MODELL);
$gesehen = [];
$antworten = [$json(['quote' => 0.3])];
$f = $agent->frage('Wellen am Strand', $happyWan);
pruefe(str_contains((string)($f['freigabe']['beschreibung'] ?? ''), 'Video mit HappyWan erzeugen') && str_contains((string)$f['freigabe']['beschreibung'], '0,30 $')
    && $gesehen[0][2]['model'] === 'happywan-image-to-video', 'Freigabe nennt HappyWan und dessen Preis');
$gesehen = [];
$antworten = [$json(['queue_id' => 'q-hw'])];
$hw = (int)($agent->entscheiden($f['freigabe']['token'], true)['medien'][0]['id'] ?? 0);
pruefe(($gesehen[0][2]['model'] ?? '') === 'happywan-image-to-video' && isset($gesehen[0][2]['image_url']), 'Auftrag geht an HappyWan mit Startbild');
$gesehen = [];
$antworten = [['status' => 200, 'typ' => 'video/mp4', 'body' => $mp4], $json(['success' => true])];
pruefe($medien->stand($hw)['status'] === 'fertig' && array_column(array_column($gesehen, 2), 'model') === ['happywan-image-to-video', 'happywan-image-to-video'], 'Abholen und Aufräumen mit HappyWan');

$bestellen = function (string $nr) use ($agent, $videoModell, $json, &$antworten): int {
    $antworten = [$json(['quote' => 0.42])];
    $f = $agent->frage('Video ' . $nr, $videoModell);
    $antworten = [$json(['queue_id' => $nr])];
    return (int)$agent->entscheiden($f['freigabe']['token'], true)['medien'][0]['id'];
};
$v2 = $bestellen('q-spaet');
$antworten = [$json(['status' => 'PROCESSING'])];
$st = $medien->stand($v2, time() + 901);
pruefe($st['status'] === 'fehler' && str_contains($st['meldung'], '15 Minuten') && str_contains($st['meldung'], 'q-spaet'), 'Nach 15 Minuten Abbruch mit Auftragsnummer');
$v3 = $bestellen('q-nein');
$antworten = [$json([], 422)];
$st = $medien->stand($v3);
pruefe($st['status'] === 'fehler' && str_contains($st['meldung'], 'Inhaltsgründen'), 'Ablehnung beendet das Warten sofort');
$antworten = [$json(['quote' => 0.42])];
$f = $agent->frage('Ohne Antwort', $videoModell);
$antworten = [];
$r = $agent->entscheiden($f['freigabe']['token'], true);
pruefe($r['medien'] === [] && str_contains($r['antwort'], 'Guthaben bei Venice prüfen') && !AgentMedien::laeuftVideo($pdo, $org, $admin), 'Einreihen gescheitert: klare Meldung, nichts läuft');
$agent->verlaufLoeschen();
$medien->startbildEntfernen();

// ---------- Teilabruf (Safari spielt Videos nur so ab) ----------
pruefe(AgentMedien::bereich(null, 100) === null && AgentMedien::bereich('bytes=0-1', 100) === [0, 1] && AgentMedien::bereich('bytes=90-', 100) === [90, 99]
    && AgentMedien::bereich('bytes=-10', 100) === [90, 99] && AgentMedien::bereich('bytes=0-500', 100) === [0, 99] && AgentMedien::bereich('bytes=100-', 100) === false
    && AgentMedien::bereich('bytes=0-1,5-6', 100) === null, 'Teilabruf für Videos');

// ---------- Ablage nicht beschreibbar, Schlüssel entfernt ----------
$sperrdatei = (string)tempnam(sys_get_temp_dir(), 'kbs'); // eine Datei als Basis: darunter lässt sich nichts anlegen
$ordnerWeg = function () use ($sperrdatei): void {
    AgentMedien::setzeBasis($sperrdatei);
};
AgentMedien::setzeBasis($medienOrdner);
$ordnerWeg();
$gesehen = [];
$antworten = [$json(['images' => [base64_encode($png)]])];
erwarteFehler(fn() => $medien->erzeugeBild('x'), 'nicht beschreibbar', 'Ordner nicht beschreibbar: kein bezahltes Bild');
erwarteFehler(fn() => $medien->videoStarten('x', 0), 'nicht beschreibbar', 'Ordner nicht beschreibbar: kein bezahltes Video');
pruefe($gesehen === [], 'Dabei wird Venice nicht gefragt');
AgentMedien::setzeBasis($medienOrdner);
$antworten = [];
erwarteFehler(fn() => $medien->erzeugeBild('x'), 'Guthaben bei Venice prüfen', 'Bild ohne Antwort: Hinweis auf mögliche Kosten');
$kippt = function (array $antwort) use ($pdo, $laden, $admin, $ordnerWeg, &$gesehen): AgentMedien {
    return new AgentMedien($pdo, $laden(), $admin, new VeniceMedien('x', function (string $methode, string $url) use ($antwort, $ordnerWeg, &$gesehen): array {
        $gesehen[] = [$methode, $url];
        $ordnerWeg(); // erst nach der Prüfung fällt die Ablage aus
        return $antwort;
    }));
};
erwarteFehler(fn() => $kippt($json(['images' => [base64_encode($png)]]))->erzeugeBild('x'), 'hat Guthaben gekostet', 'Bezahltes Bild nicht speicherbar: verständliche Meldung statt Absturz');

AgentMedien::setzeBasis($medienOrdner);
$medien->startbildSpeichern($echtesPng(300, 300), 'start.png');
$fertigesVideo = ['status' => 200, 'typ' => 'video/mp4', 'body' => $mp4];
$v4 = $bestellen('q-voll');
$gesehen = [];
$st = $kippt($fertigesVideo)->stand($v4);
pruefe($st['status'] === 'laeuft' && str_contains($st['meldung'], 'nicht gespeichert') && count($gesehen) === 1, 'Video nicht speicherbar: Meldung, bei Venice wird nicht aufgeräumt');
AgentMedien::setzeBasis($medienOrdner);
$antworten = [$fertigesVideo, $json(['success' => true])];
$st = $medien->stand($v4);
pruefe($st['status'] === 'fertig' && $st['meldung'] === '', 'Nach behobenem Fehler wird das Video doch geholt');
$v5 = $bestellen('q-immer-voll');
$st = $kippt($fertigesVideo)->stand($v5, time() + 901);
AgentMedien::setzeBasis($medienOrdner);
pruefe($st['status'] === 'fehler' && str_contains($st['meldung'], 'q-immer-voll') && str_contains($st['meldung'], 'nicht gespeichert') && !AgentMedien::laeuftVideo($pdo, $org, $admin), 'Dauerhaft nicht speicherbar: Abbruch nach der Frist, nichts bleibt gesperrt');
$v6 = $bestellen('q-ohne-schluessel');
$ohne = new AgentMedien($pdo, $laden(), $admin, AgentMedien::veniceZumAbfragen($kunde, $pdo)); // diese Organisation hat keinen Schlüssel
$st = $ohne->stand($v6);
pruefe($st['status'] === 'laeuft' && str_contains($st['meldung'], 'kein Schlüssel'), 'Schlüssel entfernt: Meldung statt stillem Warten');
$st = $ohne->stand($v6, time() + 901);
pruefe($st['status'] === 'fehler' && !AgentMedien::laeuftVideo($pdo, $org, $admin), 'Schlüssel entfernt: Abbruch nach der Frist');
$agent->verlaufLoeschen();
$medien->startbildEntfernen();
@unlink($sperrdatei);

// ---------- Ende ----------
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute(['ALT-' . $org, $org]);
@rmdir("$medienOrdner/$org");
@rmdir($medienOrdner);
AgentMedien::setzeBasis(null);

// ---------- Kundenorganisation: GPT Image und Kling ----------
$kundeLaden = fn() => (new Organisationen($pdo))->nachId($kunde);
$kv = 'venice-kunde-' . str_repeat('k', 20);
foreach (['glm-5-3-flash-uncensored', 'kimi-k3-1-pro', KiAnbieter::VIDEO_MODELL, KiAnbieter::HAPPYWAN_MODELL] as $gesperrt) {
    erwarteFehler(fn() => KiModelle::zugangSpeichern($pdo, $kunde, 'venice', $kv, [$gesperrt]), 'aus der Liste', "Kunde: $gesperrt nicht wählbar");
}
KiModelle::zugangSpeichern($pdo, $kunde, 'venice', $kv, [KiAnbieter::BILD_MODELL, KiAnbieter::KLING_MODELL]);
pruefe(KiModelle::verfuegbareIds($kunde, $pdo) === ['venice:' . KiAnbieter::BILD_MODELL, 'venice:' . KiAnbieter::KLING_MODELL] && KiAnbieter::videoErlaubt($kunde, $pdo), 'Kunde: GPT Image und Kling eingerichtet');
pruefe(!KiModelle::bereit($kunde, $pdo), 'Kunde: allein mit Venice nicht „Mit KI-Modell“');
$pdo->prepare('UPDATE kbs_agent_zugaenge SET modelle = ? WHERE org_id = ? AND anbieter = ?')->execute([json_encode(['glm-5-3-flash-uncensored', KiAnbieter::VIDEO_MODELL, KiAnbieter::KLING_MODELL]), $kunde, 'venice']);
pruefe(KiModelle::verfuegbareIds($kunde, $pdo) === ['venice:' . KiAnbieter::KLING_MODELL], 'Kunde: eingeschmuggelte Modelle werden ignoriert');

$gesendet = [];
$kling = new VeniceMedien($kv, function (string $m, string $url, ?array $daten) use (&$gesendet): array {
    $gesendet[] = $daten;
    return ['status' => 200, 'typ' => 'application/json', 'body' => '{"quote":0.5,"queue_id":"k-1"}'];
});
$kling->preis(KiAnbieter::KLING_MODELL);
$kling->einreihen('Kamerafahrt', 'bild', 'image/png', KiAnbieter::KLING_MODELL);
pruefe($gesendet[0]['model'] === 'kling-v4-flash-image-to-video' && !isset($gesendet[0]['audio']) && !isset($gesendet[1]['audio']) && $gesendet[1]['duration'] === '5s' && $gesendet[1]['resolution'] === '720p', 'Kling: ohne Ton-Schalter, 5 s in 720p');
