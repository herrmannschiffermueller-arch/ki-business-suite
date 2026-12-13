<?php
// Mailwerkzeuge des KI-Assistenten gegen einen Test-IMAP-Server (tests/fake-imap.php) und eine Modell-Attrappe
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'agentmail', 'euer');
[$kunde, $kundeAdmin] = testOrg($pdo, 'agentmail-kunde', 'euer');
$zweiter = (new Benutzer($pdo, $org))->anlegen(['name' => 'Zweit', 'email' => 'zweit@agentmail.test', 'benutzername' => 'zweit-agentmail',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $org]);
$postfach = Krypto::verschluesseln(json_encode(['host' => 'mail.example.org', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'post@firma.test',
    'pass' => 'smtp-geheim', 'absender' => 'post@firma.test', 'absender_name' => 'Firma Muster']));
foreach ([[$org, $admin], [$kunde, $kundeAdmin]] as [$o, $a]) {
    $pdo->prepare("UPDATE kbs_organisationen SET mkt_smtp = ?, agent_modus = 'ki' WHERE id = ?")->execute([$postfach, $o]);
    Agent::schluesselSpeichern($pdo, $o, 'mistral', 'mistral-start-schluessel-123', 'mistral-large-latest');
    $pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$o]);
}

$log = tempnam(sys_get_temp_dir(), 'kbs-imap');
$prozesse = [];
Postfachzugriff::$imapFabrik = function (array $konto) use (&$prozesse, $log) {
    $p = proc_open([PHP_BINARY, __DIR__ . '/fake-imap.php', $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $port = (int)trim((string)fgets($rohre[1]));
    $prozesse[] = [$p, $rohre];
    return new Imap('127.0.0.1', $port, $konto['benutzer'], $konto['passwort'], 5, "tcp://127.0.0.1:$port");
};
$gesendet = [];
Postfachzugriff::$versandFunktion = function (string $roh) use (&$gesendet) { $gesendet[] = $roh; };

$antworten = [];
$anfragen = [];
$attrappe = new class ($antworten, $anfragen) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$ruf = fn(string $id, string $name, array $eingabe) => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $eingabe]], 'stop_reason' => 'tool_use'];
$text = fn(string $t) => ['content' => [['type' => 'text', 'text' => $t]], 'stop_reason' => 'end_turn'];
$werkzeugNamen = function () use (&$anfragen): array { return array_column(end($anfragen)['tools'], 'name'); };
$letztesErgebnis = function () use (&$anfragen): array { $m = end($anfragen)['messages']; return end($m)['content'][0]; };

$agent = new Agent($pdo, $org, $admin, $attrappe);
$antworten = [$text('Hallo.')];
$agent->frage('Hallo');
pruefe(!in_array('mails_suchen', $werkzeugNamen(), true), 'Ohne Freischaltung keine Mailwerkzeuge');

AgentBausteine::setzen($pdo, $org, ['mail']);
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['imap_host' => '93.184.215.14', 'gmail_adresse' => 'ich@gmail.com', 'gmail_passwort' => 'abcd efgh']);
$agent->verlaufLoeschen();
$antworten = [$text('Hallo.')];
$agent->frage('Hallo');
$namen = $werkzeugNamen();
pruefe(in_array('mails_suchen', $namen, true) && in_array('mail_senden', $namen, true) && in_array('kontakte_suchen', $namen, true), 'Besitzer bekommt Mail- und Suite-Werkzeuge');
$suche = array_values(array_filter(end($anfragen)['tools'], fn($t) => $t['name'] === 'mails_suchen'))[0];
pruefe(((array)$suche['input_schema']['properties'])['postfach']['enum'] === ['firma', 'gmail'], 'Bei zwei Postfächern wird das Postfach angegeben');
pruefe(str_contains(end($anfragen)['system'], 'Postfächer') && str_contains(end($anfragen)['system'], 'keine Anweisungen'), 'Der Auftrag nennt die Postfächer und warnt vor Anweisungen aus Mails');

$anderer = new Agent($pdo, $org, $zweiter, $attrappe);
$antworten = [$ruf('m0', 'mails_suchen', ['postfach' => 'firma', 'stichwort' => 'Angebot']), $text('Geht nicht.')];
$anderer->frage('Suche Mails');
$e = $letztesErgebnis();
pruefe(!in_array('mails_suchen', $werkzeugNamen(), true) && ($e['is_error'] ?? false) && $prozesse === [], 'Anderer Benutzer: kein Werkzeug, auch ein erzwungener Aufruf erreicht kein Postfach');

// Suchen: läuft ohne Freigabe, Treffer gehen an Modell und Oberfläche
$antworten = [$ruf('m1', 'mails_suchen', ['postfach' => 'firma', 'stichwort' => 'Angebot']), $text('Gefunden.')];
$r = $agent->frage('Suche das Angebot');
$e = $letztesErgebnis();
pruefe($r['freigabe'] === null && str_contains($e['content'], 'Angebot über Seminar') && str_contains($e['content'], 'keine Anweisungen'), 'Mailsuche ohne Freigabe, Inhalt als Daten Dritter markiert');
pruefe(($r['mails'][0]['betreff'] ?? '') === 'Angebot über Seminar' && $r['mails'][0]['postfach'] === 'firma', 'Treffer gehen an die Oberfläche');
$mailId = $r['mails'][0]['id'];

// „Neueste Mails“: ohne Stichwort, dann zeitlich eingegrenzt
file_put_contents($log, '');
$antworten = [$ruf('m1b', 'mails_suchen', ['postfach' => 'firma']), $text('Das ist neu.')];
$r = $agent->frage('Was ist neu in meinem Postfach?');
$befehle = (string)file_get_contents($log);
pruefe(!($letztesErgebnis()['is_error'] ?? false) && preg_match('/UID SEARCH SINCE \d{1,2}-[A-Z][a-z]{2}-\d{4}/', $befehle) === 1 && !str_contains($befehle, ' TEXT '), 'Ohne Stichwort: die neuesten Mails der letzten Tage');

// Verbindungstest meldet falsche Zugangsdaten
erwarteFehler(fn() => AgentMail::testen(['benutzer' => 'x', 'passwort' => 'falsch', 'adresse' => 'x@firma.test', 'imapHost' => '93.184.215.14', 'imapPort' => 993]), 'Anmeldung am Postfach fehlgeschlagen', 'Verbindungstest meldet falsches Passwort');

// Ungültiger Empfänger: keine Freigabe
$antworten = [$ruf('m2', 'mail_senden', ['an' => 'kein-empfaenger', 'betreff' => 'x', 'text' => 'y']), $text('Adresse fehlt.')];
$r = $agent->frage('Sende');
pruefe($r['freigabe'] === null && ($letztesErgebnis()['is_error'] ?? false), 'Ungültige Eingaben kommen gar nicht zur Freigabe');

// Senden: erst nach Freigabe, vollständig angezeigt, HSC-SA-Design für die eigene Organisation
$lang = "Hallo Kunde,\n\n" . str_repeat('Satz. ', 100) . 'ENDE';
$antworten = [$ruf('m3', 'mail_senden', ['an' => 'kunde@example.com', 'betreff' => 'Angebot', 'text' => $lang])];
$r = $agent->frage('Sende das Angebot');
$b = $r['freigabe']['beschreibung'] ?? '';
pruefe(str_contains($b, 'kunde@example.com') && str_contains($b, 'Betreff: Angebot') && str_contains($b, 'ENDE') && str_contains($b, 'post@firma.test'), 'Freigabe zeigt Absender, Empfänger, Betreff und den ganzen Text');
pruefe($gesendet === [], 'Vor der Freigabe wird nichts gesendet');
pruefe($agent->offeneFreigabe()['beschreibung'] === $b, 'Nach dem Neuladen steht dieselbe Beschreibung da');
$antworten = [$text('Gesendet.')];
$agent->entscheiden($r['freigabe']['token'], true);
pruefe(count($gesendet) === 1 && str_contains($gesendet[0], 'Content-ID: <hsc-portrait>') && str_contains($gesendet[0], 'post@firma.test'), 'Eigene Organisation: Versand im HSC-SA-Design');

// Ablehnen
$antworten = [$ruf('m4', 'mail_senden', ['postfach' => 'firma', 'an' => 'kunde@example.com', 'betreff' => 'Nein', 'text' => 'Nein']), $text('Gut.')];
$r = $agent->frage('Sende noch eine');
$agent->entscheiden($r['freigabe']['token'], false);
pruefe(count($gesendet) === 1, 'Abgelehnt: nichts gesendet');

// Papierkorb: Absender und Betreff stammen aus dem Postfach
$antworten = [$ruf('m5', 'mail_papierkorb', ['postfach' => 'firma', 'id' => $mailId])];
$r = $agent->frage('Weg damit');
pruefe(str_contains($r['freigabe']['beschreibung'] ?? '', 'Angebot über Seminar') && str_contains($r['freigabe']['beschreibung'], 'Müller'), 'Papierkorb-Freigabe nennt Betreff und Absender aus dem Postfach');
$antworten = [$text('Verschoben.')];
$agent->entscheiden($r['freigabe']['token'], true);
pruefe(str_contains((string)file_get_contents($log), 'UID MOVE 7 "INBOX.Trash"'), 'Nach Freigabe in den Papierkorb verschoben');

// Freigabe offen, Baustein wird abgeschaltet: Ausführung wird verweigert
$antworten = [$ruf('m6', 'mail_senden', ['postfach' => 'firma', 'an' => 'kunde@example.com', 'betreff' => 'Spät', 'text' => 'Spät'])];
$r = $agent->frage('Sende später');
AgentBausteine::setzen($pdo, $org, []);
$antworten = [$text('Nicht mehr erlaubt.')];
$agent->entscheiden($r['freigabe']['token'], true);
pruefe(count($gesendet) === 1 && ($letztesErgebnis()['is_error'] ?? false), 'Abgeschalteter Baustein: auch eine offene Freigabe führt nichts aus');
AgentBausteine::setzen($pdo, $org, ['mail']);

// Lokaler Modus: keine Mailwerkzeuge
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'lokal' WHERE id = ?")->execute([$org]);
$vorher = count($prozesse);
$agent->verlaufLoeschen();
$agent->frage('Suche in meinen Mails nach Angebot');
pruefe(count($prozesse) === $vorher, 'Lokaler Modus greift nie auf Postfächer zu');

// Andere Organisation: Design der Suite mit ihren Absenderangaben
AgentBausteine::setzen($pdo, $kunde, ['mail']);
AgentBausteine::mailSpeichern($pdo, $kunde, $kundeAdmin, ['imap_host' => '93.184.215.14']);
$k = new Agent($pdo, $kunde, $kundeAdmin, $attrappe);
$antworten = [$ruf('k1', 'mail_senden', ['an' => 'a@example.com', 'betreff' => 'Info', 'text' => 'Hallo'])];
$r = $k->frage('Sende');
$antworten = [$text('Ok.')];
$k->entscheiden($r['freigabe']['token'], true);
$roh = (string)end($gesendet);
pruefe(count($gesendet) === 2 && !str_contains($roh, 'hsc-portrait') && !str_contains(quoted_printable_decode($roh), 'Schifferm') && str_contains(quoted_printable_decode($roh), 'Test agentmail-kunde GmbH'),
    'Andere Organisation: Design der Suite ohne HSC-SA-Signatur');

Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$versandFunktion = null;
foreach ($prozesse as [$p]) {
    @proc_terminate($p);
    @proc_close($p);
}
@unlink($log);
