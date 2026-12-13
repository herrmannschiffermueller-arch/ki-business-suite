<?php
// ElevenLabs-Stimmen des KI-Assistenten: persönlicher Zugang des Besitzers, Stimmenliste und Sprachausgabe (ElevenLabs als Attrappe)
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'agentstimme', 'euer');
$zweiter = (new Benutzer($pdo, $org))->anlegen(['name' => 'Zweit', 'email' => 'zweit@agentstimme.test', 'benutzername' => 'zweit-agentstimme',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
$user = (new Benutzer($pdo, $org))->anlegen(['name' => 'Nutzer', 'email' => 'nutzer@agentstimme.test', 'benutzername' => 'nutzer-agentstimme',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$schluessel = 'sk_test_' . str_repeat('e', 32);
$stimmeId = 'AbCdEf1234567890XyZ0';

pruefe(isset(AgentBausteine::LISTE['elevenlabs']) && in_array('elevenlabs', AgentBausteine::PERSOENLICH, true), 'ElevenLabs ist ein Baustein mit persönlichem Zugang');
erwarteFehler(fn() => AgentBausteine::stimmeSpeichern($pdo, $org, $admin, ['elevenlabs_schluessel' => $schluessel]), 'nicht freigeschaltet', 'Ohne Freischaltung kein Schlüssel');
AgentBausteine::setzen($pdo, $org, ['elevenlabs']);
erwarteFehler(fn() => AgentBausteine::stimmeSpeichern($pdo, $org, $user, ['elevenlabs_schluessel' => $schluessel]), 'Administrator', 'Nur ein Administrator richtet ElevenLabs ein');
erwarteFehler(fn() => AgentBausteine::stimmeSpeichern($pdo, $org, $admin, ['elevenlabs_schluessel' => '']), 'API-Schlüssel', 'Ohne Schlüssel keine Speicherung');
erwarteFehler(fn() => AgentBausteine::stimmeSpeichern($pdo, $org, $admin, ['elevenlabs_schluessel' => "sk_abc\r\nx-foo: 1" . str_repeat('a', 20)]), 'API-Schlüssel', 'Zeilenumbrüche im Schlüssel werden abgelehnt');
pruefe(AgentStimme::fuer($laden(), $admin, $pdo) === null, 'Ohne Schlüssel keine ElevenLabs-Stimmen');
AgentBausteine::stimmeSpeichern($pdo, $org, $admin, ['elevenlabs_schluessel' => " $schluessel "]);
AgentBausteine::stimmeSpeichern($pdo, $org, $admin, ['elevenlabs_schluessel' => '']);
$roh = (string)$pdo->query('SELECT daten FROM kbs_agent_persoenlich WHERE org_id = ' . (int)$org)->fetchColumn();
pruefe(AgentBausteine::stimmeSchluessel($laden(), $pdo) === $schluessel && !str_contains($roh, 'sk_test_'), 'Schlüssel verschlüsselt gespeichert, leeres Feld behält ihn');
pruefe(AgentStimme::fuer($laden(), $admin, $pdo) !== null, 'Der Besitzer nutzt ElevenLabs');
pruefe(AgentStimme::fuer($laden(), $zweiter, $pdo) === null && AgentStimme::fuer($laden(), $user, $pdo) === null, 'Andere Benutzer und Administratoren nicht');
erwarteFehler(fn() => AgentBausteine::stimmeSpeichern($pdo, $org, $zweiter, ['elevenlabs_schluessel' => $schluessel]), 'gehören einem anderen', 'Ein zweiter Administrator überschreibt nichts');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'lokal' WHERE id = ?")->execute([$org]);
pruefe(AgentStimme::fuer($laden(), $admin, $pdo) === null, 'Lokaler Modus: nichts verlässt den Server');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);

// ---------- Stimmenliste und Sprachausgabe ----------
$anfragen = [];
$antworten = [];
AgentStimme::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$anfragen, &$antworten): array {
    $anfragen[] = [$methode, $url, $kopf, $body];
    return array_shift($antworten);
};
$stimme = AgentStimme::fuer($laden(), $admin, $pdo);
$antworten = [[200, 'application/json', json_encode(['voices' => [
    ['voice_id' => $stimmeId, 'name' => 'Zora'], ['voice_id' => '../../v1/user', 'name' => 'Böse'], ['voice_id' => 'QrStUv1234567890', 'name' => 'Anna'],
]])]];
$liste = $stimme->stimmen();
pruefe($liste === [['id' => 'el:QrStUv1234567890', 'name' => 'Anna'], ['id' => 'el:' . $stimmeId, 'name' => 'Zora']], 'Stimmenliste sortiert, ungültige Kennungen fallen weg');
pruefe($anfragen[0][0] === 'GET' && $anfragen[0][1] === 'https://api.elevenlabs.io/v2/voices?page_size=100' && in_array('xi-api-key: ' . $schluessel, $anfragen[0][2], true), 'Abruf mit dem Schlüssel im Kopf');

$anfragen = [];
$antworten = [[200, 'audio/mpeg', "ID3\x00mp3-daten"]];
pruefe($stimme->sprich('Guten Tag, hier ist dein KI-Assistent.', 'el:' . $stimmeId) === "ID3\x00mp3-daten", 'Sprachausgabe liefert die MP3-Daten');
$daten = json_decode((string)$anfragen[0][3], true);
pruefe($anfragen[0][1] === "https://api.elevenlabs.io/v1/text-to-speech/$stimmeId?output_format=mp3_44100_128" && $daten['model_id'] === 'eleven_multilingual_v2'
    && $daten['text'] === 'Guten Tag, hier ist dein KI-Assistent.', 'Anfrage an die gewählte Stimme');
$anfragen = [];
erwarteFehler(fn() => $stimme->sprich('x', 'el:../../v1/user'), 'Stimme', 'Pfadangaben als Stimme werden abgelehnt');
erwarteFehler(fn() => $stimme->sprich('   ', 'el:' . $stimmeId), 'Text', 'Leerer Text wird abgelehnt');
erwarteFehler(fn() => $stimme->sprich(str_repeat('ä', AgentStimme::MAX_ZEICHEN + 1), 'el:' . $stimmeId), 'zu lang', 'Zu lange Abschnitte werden abgelehnt');
pruefe($anfragen === [], 'Abgelehnte Eingaben erreichen ElevenLabs nicht');

foreach ([
    [401, '{"detail":{"status":"quota_exceeded","message":"x"}}', 'Guthaben'],
    [401, '{"detail":{"status":"missing_permissions","message":"x"}}', 'Voices'],
    [401, '{"detail":{"status":"invalid_api_key"}}', 'Schlüssel'],
    [429, '{}', 'Zu viele'],
    [500, 'kaputt', '500'],
] as [$status, $body, $teil]) {
    $antworten = [[$status, 'application/json', $body]];
    erwarteFehler(fn() => $stimme->sprich('Hallo', 'el:' . $stimmeId), $teil, "Fehler $status verständlich ($teil)");
}
$antworten = [[200, 'text/html', '<html>']];
erwarteFehler(fn() => $stimme->sprich('Hallo', 'el:' . $stimmeId), 'keine Audiodaten', 'Nur Audio wird weitergereicht');
AgentStimme::$http = null;

// ---------- Entfernen und Übernehmen ----------
AgentBausteine::setzen($pdo, $org, ['elevenlabs', 'mail']);
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'anna@gmail.com', 'gmail_passwort' => 'abcd']);
AgentBausteine::stimmeEntfernen($pdo, $org, $zweiter);
pruefe(AgentBausteine::stimmeSchluessel($laden(), $pdo) === $schluessel, 'Nur der Besitzer entfernt den Schlüssel');
AgentBausteine::stimmeEntfernen($pdo, $org, $admin);
pruefe(AgentBausteine::stimmeSchluessel($laden(), $pdo) === null && isset(AgentBausteine::zugaenge($laden(), $pdo)['gmail']), 'Entfernen lässt die Postfächer stehen');
AgentBausteine::stimmeSpeichern($pdo, $org, $admin, ['elevenlabs_schluessel' => $schluessel]);
AgentBausteine::uebernehmen($pdo, $org, $zweiter);
pruefe(AgentBausteine::stimmeSchluessel($laden(), $pdo) === null && AgentStimme::fuer($laden(), $zweiter, $pdo) === null, 'Übernahme löscht den Schlüssel des Vorgängers');
