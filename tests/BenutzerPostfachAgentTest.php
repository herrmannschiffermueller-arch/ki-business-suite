<?php
// KI-Assistent mit dem Firmenpostfach je Benutzer: Fake-IMAP, Modell-Attrappe, abgefangener Versand
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'bpa');
$benutzer = new Benutzer($pdo, $org);
$neu = fn(string $name, string $bn): int => $benutzer->anlegen(['name' => $name, 'email' => "$bn@privat.test", 'benutzername' => $bn,
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$a = $neu('Anna Adler', 'bpa-anna');
$b = $neu('Bruno Bauer', 'bpa-bruno');
$ohne = $neu('Olga Ohne', 'bpa-olga');
AgentBausteine::setzen($pdo, $org, ['mail']);
Agent::schluesselSpeichern($pdo, $org, 'mistral', 'mistral-start-schluessel-123', 'mistral-large-latest');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki', mkt_smtp = ? WHERE id = ?")->execute([Krypto::verschluesseln(json_encode(
    ['host' => 'mail.example.org', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'post@bpa.test', 'pass' => 'smtp-geheim', 'absender' => 'post@bpa.test', 'absender_name' => 'Firma'])), $org]);

$log = tempnam(sys_get_temp_dir(), 'kbs-imap');
$prozesse = [];
$angemeldet = [];
Postfachzugriff::$imapFabrik = function (array $konto) use (&$prozesse, &$angemeldet, $log) {
    $angemeldet[] = $konto['benutzer'];
    $p = proc_open([PHP_BINARY, __DIR__ . '/fake-imap.php', $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $port = (int)trim((string)fgets($rohre[1]));
    $prozesse[] = [$p, $rohre];
    return new Imap('127.0.0.1', $port, $konto['benutzer'], $konto['passwort'], 5, "tcp://127.0.0.1:$port");
};
Postfachzugriff::$smtpPruefung = static fn(): bool => true;
$gesendet = [];
Postfachzugriff::$versandFunktion = function (string $roh) use (&$gesendet) { $gesendet[] = $roh; };

$p = new BenutzerPostfach($pdo, $org);
$p->serverSpeichern(['domain' => 'bpa.test', 'imap_host' => '93.184.215.14', 'smtp_host' => '93.184.215.14', 'smtp_port' => 587, 'sicherheit' => 'tls']);
$p->stilSpeichern('Immer per Sie und sehr knapp.', '');
$p->speichern($a, ['passwort' => 'Anna-Geheim-1']);
$p->speichern($b, ['passwort' => 'Bruno-Geheim-1']);
$angemeldet = [];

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
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$namen = function () use (&$anfragen): array { return array_column(end($anfragen)['tools'], 'name'); };
$auftrag = function () use (&$anfragen): string { return json_encode(end($anfragen), JSON_UNESCAPED_UNICODE); };

$antworten = [$text('Hallo.')];
(new Agent($pdo, $org, $a, $attrappe))->frage('Hallo');
pruefe(in_array('mails_suchen', $namen(), true) && in_array('mail_senden', $namen(), true), 'Mitglied mit Postfach hat die Mailwerkzeuge');
pruefe(array_keys(AgentBausteine::postfaecher($laden(), $a, $pdo)) === ['eigen'], 'Nur das eigene Postfach');
pruefe(str_contains($auftrag(), 'anna.adler@bpa.test') && !str_contains($auftrag(), 'bruno.bauer') && !str_contains($auftrag(), 'post@bpa.test'), 'Auftrag nennt nur die eigene Adresse');
pruefe(str_contains($auftrag(), 'Immer per Sie und sehr knapp.'), 'Schreibstil im Auftrag');
pruefe(!str_contains($auftrag(), 'Anna-Geheim-1'), 'Nie das Passwort an das Modell');

$antworten = [$text('Hallo.')];
(new Agent($pdo, $org, $ohne, $attrappe))->frage('Hallo');
pruefe(!in_array('mails_suchen', $namen(), true) && !str_contains($auftrag(), 'Immer per Sie'), 'Ohne Postfach keine Mailwerkzeuge und kein Schreibstil');
erwarteFehler(fn() => AgentUpload::speichern($pdo, $laden(), $ohne, 'x', 'x.txt'), 'Postfächer', 'Ohne Postfach kein Datei-Upload');

erwarteFehler(fn() => AgentAnhaenge::ausMail($laden(), $a, $pdo, 'gmail', 1, 1), 'gibt es nicht', 'Fremder Postfachname beim Anhang');
erwarteFehler(fn() => AgentAnhaenge::ausMail($laden(), $a, $pdo, 'firma', 1, 1), 'gibt es nicht', 'Postfach der Organisation nicht für Mitglieder');
$antworten = [$ruf('t1', 'mails_suchen', ['stichwort' => 'x']), $text('Fertig.')];
(new Agent($pdo, $org, $a, $attrappe))->frage('Suche x');
pruefe($angemeldet !== [] && array_unique($angemeldet) === ['anna.adler@bpa.test'], 'IMAP-Anmeldung nur mit der eigenen Adresse');

// Der Besitzer der persönlichen Zugänge behält Gmail und das Postfach der Organisation und sendet vom eigenen
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'chef@gmail.com', 'gmail_passwort' => 'abcd efgh', 'imap_host' => '93.184.215.14']);
$p->speichern($admin, ['passwort' => 'Admin-Geheim-1']);
pruefe(array_keys(AgentBausteine::postfaecher($laden(), $admin, $pdo)) === ['eigen', 'firma', 'gmail'], 'Besitzer: eigenes, Organisation, Gmail');
pruefe(array_keys(AgentBausteine::postfaecher($laden(), $b, $pdo)) === ['eigen'], 'Andere sehen davon nichts');
$antworten = [$ruf('t2', 'mail_senden', ['an' => 'ziel@example.org', 'betreff' => 'Hallo', 'text' => 'Guten Tag'])];
$r = (new Agent($pdo, $org, $admin, $attrappe))->frage('Sende');
pruefe(str_contains($r['freigabe']['beschreibung'] ?? '', 'Von: admin.bpa@bpa.test'), 'Standardabsender ist das eigene Postfach');
$offen = $r['freigabe']['token'];

// Offene Freigabe, dann Postfach gelöscht: Bestätigen sendet nichts
$antworten = [$ruf('t3', 'mail_senden', ['an' => 'ziel@example.org', 'betreff' => 'Hallo', 'text' => 'Guten Tag'])];
$agentB = new Agent($pdo, $org, $b, $attrappe);
$r = $agentB->frage('Sende');
$p->entfernen($b);
$antworten = [$text('Nicht möglich.')];
$gesendet = [];
try {
    $agentB->entscheiden($r['freigabe']['token'], true);
} catch (EingabeFehler) {
}
pruefe($gesendet === [], 'Ohne Postfach wird auch eine offene Freigabe nicht ausgeführt');

// Freigabe gilt nur für das angezeigte Postfach: eigenes Passwort weg, der Besitzer hätte noch das der Organisation
$senden = ['an' => 'ziel@example.org', 'betreff' => 'Hallo', 'text' => 'Guten Tag'];
$antworten = [$text('Verworfen.')];
(new Agent($pdo, $org, $admin, $attrappe))->entscheiden($offen, false);
$antworten = [$ruf('t4', 'mail_senden', $senden)];
$agentAdmin = new Agent($pdo, $org, $admin, $attrappe);
$r = $agentAdmin->frage('Sende');
$p->entfernen($admin);
$antworten = [$text('Nicht möglich.')];
$gesendet = [];
(new Agent($pdo, $org, $admin, $attrappe))->entscheiden($r['freigabe']['token'], true);
pruefe($gesendet === [], 'Nie von einem anderen Postfach als in der Freigabe genannt');
pruefe(str_contains($auftrag(), 'Es wurde nichts'), 'Das Modell erfährt, warum');
$p->speichern($admin, ['passwort' => 'Admin-Geheim-1']);
erwarteFehler(fn() => AgentMail::fuer($laden(), $a, $pdo)->ausfuehren('mail_papierkorb', ['postfach' => 'firma', 'id' => 1]), 'unbekannt', 'Genanntes, fehlendes Postfach wird nicht durch das einzige ersetzt');

// Webspace-Versand ohne SMTP: nie nach abgelehnter Anmeldung, beim eigenen Postfach nur mit gültigem Passwort
$abgelehnt = 'SMTP Error: Could not authenticate. SMTP server error: Called QUIT without being connected';
pruefe(!Postfachzugriff::webspaceErlaubt($abgelehnt, null, 'auto'), 'Abgelehnte Anmeldung: kein Ausweichen');
pruefe(Postfachzugriff::webspaceErlaubt('SMTP connect() failed', null, 'auto') && !Postfachzugriff::webspaceErlaubt('SMTP connect() failed', null, 'smtp'), 'Gesperrtes SMTP: nur mit MAIL_MODUS mail oder auto');
$eigenes = $p->konto($a);
pruefe(($eigenes['eigen'] ?? false) === true, 'Das eigene Postfach ist als solches erkennbar');
pruefe(Postfachzugriff::webspaceErlaubt('SMTP connect() failed', $eigenes, 'auto'), 'Gültiges Passwort: der Webspace sendet');
$fabrik = Postfachzugriff::$imapFabrik;
Postfachzugriff::$imapFabrik = static fn() => throw new RuntimeException('Anmeldung fehlgeschlagen: geheim');
erwarteFehler(fn() => Postfachzugriff::webspaceErlaubt('SMTP connect() failed', $eigenes, 'auto'), 'Mein Profil', 'Beim Anbieter geändertes Passwort: Fehlermeldung statt Versand');
Postfachzugriff::$imapFabrik = $fabrik;

// Der Besitzer entfernt seine persönlichen Angaben: Dateien anderer bleiben
$datei = AgentUpload::speichern($pdo, $laden(), $a, 'Inhalt', 'anna.txt');
AgentBausteine::mailEntfernen($pdo, $org, $admin);
pruefe(count(AgentUpload::liste($pdo, $org, $a)) === 1, 'Uploads eines Mitglieds bleiben');
AgentUpload::benutzerLoeschen($pdo, $org, $a);

Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$smtpPruefung = null;
Postfachzugriff::$versandFunktion = null;
foreach ($prozesse as [$proz, $rohre]) {
    array_map('fclose', $rohre);
    proc_terminate($proz);
    proc_close($proz);
}
@unlink($log);
(new Plattform($pdo))->loeschen($org);
