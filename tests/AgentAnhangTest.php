<?php
// Mail-Anhänge im KI-Assistenten: empfangene anzeigen und laden, beim Senden aus Upload, Archiv, Mail und Google Drive anhängen
$pdo = Db::get();

// ---------- Anhänge aus einer Rohmail lesen ----------
$pdf = "%PDF-1.4\nGEHEIMINHALT-ANHANG\n%%EOF\n";
$csv = "a;b\n1;2\n";
$roh = "From: a@example.com\r\nSubject: Mit Anhang\r\nContent-Type: multipart/mixed; boundary=\"g1\"\r\n\r\n"
    . "--g1\r\nContent-Type: multipart/related; boundary=g2\r\n\r\n--g2\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nHallo\r\n"
    . "--g2\r\nContent-Type: image/png; name=\"logo.png\"\r\nContent-ID: <logo>\r\nContent-Disposition: inline; filename=\"logo.png\"\r\nContent-Transfer-Encoding: base64\r\n\r\niVBORw0KGgo=\r\n--g2--\r\n"
    . "--g1\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment;\r\n filename*0*=UTF-8''Angebot%20%C3%9C;\r\n filename*1*=bersicht.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($pdf)) . ""
    . "--g1\r\nContent-Type: text/csv; name=\"=?UTF-8?B?" . base64_encode('Liste ö.csv') . "?=\"\r\nContent-Disposition: attachment\r\n\r\n" . str_replace("\n", "\r\n", $csv) . "\r\n"
    . "--g1\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=\"../../etc/pass\twd\"\r\n\r\nx\r\n--g1--\r\n";
$a = Mime::anhaenge($roh);
pruefe(array_column($a, 'name') === ['Angebot Übersicht.pdf', 'Liste ö.csv', 'passwd'], 'Anhänge mit decodierten, sicheren Namen; eingebettetes Bild zählt nicht – ' . implode('|', array_column($a, 'name')));
pruefe(($a[0]['inhalt'] ?? '') === $pdf && ($a[1]['inhalt'] ?? '') === str_replace("\n", "\r\n", $csv) && ($a[0]['typ'] ?? '') === 'application/pdf', 'Inhalt unverändert');
pruefe(Mime::lesbarerText(Mime::parse($roh)) === 'Hallo', 'Der Text bleibt ohne Anhänge');

// ---------- Aufbau ----------
[$org, $admin] = testOrg($pdo, 'agentanhang', 'euer');
[$fremd, $fremdAdmin] = testOrg($pdo, 'agentanhang-fremd', 'euer');
$zweiter = (new Benutzer($pdo, $org))->anlegen(['name' => 'Zweit', 'email' => 'zweit@agentanhang.test', 'benutzername' => 'zweit-agentanhang',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
foreach ([[$org, $admin], [$fremd, $fremdAdmin]] as [$o, $b]) {
    $pdo->prepare("UPDATE kbs_organisationen SET apps_aus = '' WHERE id = ?")->execute([$o]);
    Agent::schluesselSpeichern($pdo, $o, 'mistral', 'mistral-start-schluessel-123', 'mistral-large-latest');
    $pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$o]);
    AgentBausteine::setzen($pdo, $o, ['mail', 'google']);
    AgentBausteine::mailSpeichern($pdo, $o, $b, ['gmail_adresse' => 'anna@gmail.com', 'gmail_passwort' => 'abcd']);
}
$laden = fn() => (new Organisationen($pdo))->nachId($org);

$uploadOrdner = sys_get_temp_dir() . '/kbs-uploads-' . bin2hex(random_bytes(4));
AgentUpload::setzeBasis($uploadOrdner);
$log = tempnam(sys_get_temp_dir(), 'kbs-imap');
$prozesse = [];
Postfachzugriff::$imapFabrik = function (array $konto) use (&$prozesse, $log) {
    $p = proc_open([PHP_BINARY, __DIR__ . '/fake-imap.php', $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $port = (int)trim((string)fgets($rohre[1]));
    $prozesse[] = [$p, $rohre];
    return new Imap('127.0.0.1', $port, $konto['benutzer'], $konto['passwort'], 5, "tcp://127.0.0.1:$port");
};
$gesendet = [];
Postfachzugriff::$versandFunktion = function (string $r) use (&$gesendet) { $gesendet[] = $r; };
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
$letztesErgebnis = function () use (&$anfragen): array { $m = end($anfragen)['messages']; return end($m)['content'][0]; };
$agent = new Agent($pdo, $org, $admin, $attrappe);
$mail = fn(array $anhaenge) => ['an' => 'kunde@example.com', 'betreff' => 'Unterlagen', 'text' => 'Hallo, anbei die Unterlagen.', 'anhaenge' => $anhaenge];

// ---------- Empfangene Anhänge ----------
$antworten = [$ruf('l1', 'mail_lesen', ['id' => 9]), $text('Mit Anhang.')];
$r = $agent->frage('Lies Mail 9');
$e = $letztesErgebnis();
pruefe(str_contains($e['content'], 'mail:gmail:9:1') && str_contains($e['content'], 'Vertrag.pdf'), 'Mail lesen nennt die Anhänge mit Referenz');
pruefe(!str_contains(json_encode($anfragen, JSON_UNESCAPED_UNICODE), 'GEHEIMINHALT') && !str_contains(json_encode($anfragen), base64_encode('GEHEIMINHALT')), 'Der Inhalt geht nicht an das KI-Modell');
pruefe(($r['anhaenge'][0] ?? []) === ['postfach' => 'gmail', 'id' => 9, 'nr' => 1, 'name' => 'Vertrag.pdf', 'groesse' => Archiv::groesseText(strlen("%PDF-1.4 GEHEIMINHALT-MAIL"))], 'Anhänge gehen an die Oberfläche');
$datei = AgentAnhaenge::ausMail($laden(), $admin, $pdo, 'gmail', 9, 1);
pruefe($datei['name'] === 'Vertrag.pdf' && $datei['inhalt'] === '%PDF-1.4 GEHEIMINHALT-MAIL', 'Der Besitzer lädt den Anhang herunter');
erwarteFehler(fn() => AgentAnhaenge::ausMail($laden(), $zweiter, $pdo, 'gmail', 9, 1), 'Postfächer', 'Andere Benutzer laden nichts');
erwarteFehler(fn() => AgentAnhaenge::ausMail($laden(), $admin, $pdo, 'gmail', 9, 7), 'Anhang', 'Unbekannte Nummer');

// ---------- Hochladen ----------
$u = AgentUpload::speichern($pdo, $laden(), $admin, 'HOCHGELADEN-INHALT', '../Mein Plan.txt');
$liste = AgentUpload::liste($pdo, $org, $admin);
pruefe(count($liste) === 1 && $liste[0]['id'] === $u && $liste[0]['name'] === 'Mein Plan.txt' && $liste[0]['groesse'] === 18, 'Upload vorgemerkt');
$dateien = glob("$uploadOrdner/$org/*.bin");
pruefe(count($dateien) === 1 && !str_contains((string)file_get_contents($dateien[0]), 'HOCHGELADEN') && !str_contains((string)$pdo->query("SELECT HEX(name) FROM kbs_agent_uploads WHERE id = $u")->fetchColumn(), strtoupper(bin2hex('Mein Plan'))), 'Datei und Name verschlüsselt gespeichert');
pruefe(AgentUpload::liste($pdo, $org, $zweiter) === [] && AgentUpload::liste($pdo, $fremd, $fremdAdmin) === [], 'Andere sehen den Upload nicht');
erwarteFehler(fn() => AgentUpload::speichern($pdo, $laden(), $zweiter, 'x', 'x.txt'), 'Postfächer', 'Nur der Besitzer der Postfächer lädt hoch');
erwarteFehler(fn() => AgentUpload::speichern($pdo, $laden(), $admin, '', 'leer.txt'), 'leer', 'Leere Datei abgelehnt');
erwarteFehler(fn() => AgentUpload::speichern($pdo, $laden(), $admin, str_repeat('x', AgentUpload::MAX_BYTES), 'gross.bin'), 'zusammen', 'Zusammen höchstens 20 MB');
$kurz = [];
for ($i = 0; $i < 4; $i++) {
    $kurz[] = AgentUpload::speichern($pdo, $laden(), $admin, 'x', "k$i.txt");
}
erwarteFehler(fn() => AgentUpload::speichern($pdo, $laden(), $admin, 'x', 'sechs.txt'), 'höchstens 5', 'Höchstens fünf vorgemerkte Dateien');
AgentUpload::loeschen($pdo, $org, $zweiter, $kurz[0]);
pruefe(count(AgentUpload::liste($pdo, $org, $admin)) === 5, 'Fremde Uploads lassen sich nicht entfernen');
foreach ($kurz as $k) {
    AgentUpload::loeschen($pdo, $org, $admin, $k);
}
pruefe(count(glob("$uploadOrdner/$org/*.bin")) === 1, 'Entfernen löscht auch die Datei');

// ---------- Senden mit Upload und Anhang aus einer Mail ----------
$antworten = [$ruf('s1', 'mail_senden', $mail(["upload:$u", 'mail:gmail:9:1']))];
$anfragen = [];
$r = $agent->frage('Sende die Unterlagen');
$f = $r['freigabe']['beschreibung'] ?? '';
pruefe(str_contains($anfragen[0]['system'], "upload:$u") && str_contains($anfragen[0]['system'], 'Mein Plan.txt'), 'Das Modell kennt die hochgeladenen Dateien');
pruefe(str_contains($f, 'Anhänge (2') && str_contains($f, 'Mein Plan.txt') && str_contains($f, 'Vertrag.pdf') && str_contains($f, 'hochgeladen') && str_contains($f, 'aus einer Mail'), 'Freigabe listet die Anhänge mit Herkunft');
pruefe($gesendet === [], 'Vor der Freigabe wird nichts gesendet');
$antworten = [$text('Ok.')];
$agent->entscheiden($r['freigabe']['token'], false);
pruefe($gesendet === [] && count(AgentUpload::liste($pdo, $org, $admin)) === 1, 'Abgelehnt: der Upload bleibt');
$antworten = [$ruf('s2', 'mail_senden', $mail(["upload:$u", 'mail:gmail:9:1']))];
$r = $agent->frage('Doch senden');
$antworten = [$text('Gesendet.')];
$agent->entscheiden($r['freigabe']['token'], true);
$m = (string)end($gesendet);
pruefe(count($gesendet) === 1 && str_contains($m, 'Mein Plan.txt') && str_contains($m, base64_encode('HOCHGELADEN-INHALT')) && str_contains($m, base64_encode('%PDF-1.4 GEHEIMINHALT-MAIL')), 'Beide Dateien hängen an der Mail');
pruefe(AgentUpload::liste($pdo, $org, $admin) === [] && glob("$uploadOrdner/$org/*.bin") === [], 'Nach dem Senden ist der Upload gelöscht');

// Ungültige Angaben führen zu keiner Freigabe
$fremdUpload = AgentUpload::speichern($pdo, (new Organisationen($pdo))->nachId($fremd), $fremdAdmin, 'fremd', 'fremd.txt');
foreach (['datei:/etc/passwd' => 'unbekannt', 'upload:999999' => 'nicht mehr', "upload:$fremdUpload" => 'nicht mehr', 'mail:firma:9:1' => 'Postfach', 'archiv:999999' => 'Archiv'] as $ref => $teil) {
    $antworten = [$ruf('x', 'mail_senden', $mail([$ref])), $text('Geht nicht.')];
    $r = $agent->frage('Sende ' . $ref);
    $e = $letztesErgebnis();
    pruefe($r['freigabe'] === null && ($e['is_error'] ?? false) && str_contains($e['content'], $teil), "Abgelehnt: $ref – " . $e['content']);
}
$antworten = [$ruf('x6', 'mail_senden', $mail(array_fill(0, 6, 'mail:gmail:9:1'))), $text('Zu viele.')];
$r = $agent->frage('Sechs Anhänge');
pruefe($r['freigabe'] === null && str_contains($letztesErgebnis()['content'], 'Höchstens 5'), 'Höchstens fünf Anhänge');

// ---------- Archiv ----------
$archiv = new Archiv($pdo, $org, $admin);
$aid = $archiv->ablegen("%PDF-1.4\nARCHIVRECHNUNG\n%%EOF\n", 'Rechnung Muster.pdf', 'manuell', 'buchungsbeleg');
$geheim = $archiv->ablegen("%PDF-1.4\nGEHALT\n%%EOF\n", 'Gehalt Muster.pdf', 'personal', 'personalunterlage');
$antworten = [$ruf('a1', 'anhaenge_auflisten', ['suche' => 'Muster']), $text('Gefunden.')];
$agent->frage('Welche Rechnung Muster liegt im Archiv?');
$e = $letztesErgebnis();
pruefe(str_contains($e['content'], "archiv:$aid") && str_contains($e['content'], 'Rechnung Muster.pdf') && !str_contains($e['content'], 'Gehalt'), 'Archivsuche ohne Personalunterlagen');
$antworten = [$ruf('a2', 'mail_senden', $mail(["archiv:$geheim"])), $text('Nein.')];
$r = $agent->frage('Sende das Gehalt');
pruefe($r['freigabe'] === null && ($letztesErgebnis()['is_error'] ?? false), 'Personalunterlagen lassen sich nicht anhängen');
$antworten = [$ruf('a3', 'mail_senden', $mail(["archiv:$aid"]))];
$r = $agent->frage('Sende die Rechnung');
pruefe(str_contains($r['freigabe']['beschreibung'] ?? '', 'Rechnung Muster.pdf') && str_contains($r['freigabe']['beschreibung'], 'Archiv'), 'Freigabe nennt die Archivdatei');
$vorher = count($archiv->protokollZu($aid));
$antworten = [$text('Gesendet.')];
$agent->entscheiden($r['freigabe']['token'], true);
pruefe(count($gesendet) === 2 && str_contains((string)end($gesendet), 'Rechnung Muster.pdf') && count($archiv->protokollZu($aid)) === $vorher + 1, 'Versand aus dem Archiv wird protokolliert');
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = 'archiv' WHERE id = ?")->execute([$org]);
$antworten = [$ruf('a4', 'mail_senden', $mail(["archiv:$aid"])), $text('Nein.')];
$r = $agent->frage('Noch einmal');
pruefe($r['freigabe'] === null && str_contains($letztesErgebnis()['content'], 'Archiv'), 'Ohne App Archiv kein Anhang aus dem Archiv');
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = '' WHERE id = ?")->execute([$org]);

// ---------- Google Drive ----------
$antworten = [$ruf('d0', 'mail_senden', $mail(['drive:abcdefghij12345'])), $text('Nein.')];
$r = $agent->frage('Aus Drive');
pruefe($r['freigabe'] === null && str_contains($letztesErgebnis()['content'], 'Google'), 'Ohne verbundenes Google kein Drive-Anhang');
AgentBausteine::googleSpeichern($pdo, $org, $admin, ['google_client_id' => '123-abc.apps.googleusercontent.com', 'google_client_secret' => 'GOCSPX-test']);
AgentBausteine::googleVerbinden($pdo, $org, $admin, 'refresh-1');
$abrufe = [];
$meta = ['name' => 'Angebot Drive', 'mimeType' => 'application/vnd.google-apps.document'];
GoogleApi::$http = function (string $methode, string $url) use (&$abrufe, &$meta): array {
    if (str_contains($url, 'oauth2.googleapis.com')) {
        return [200, 'application/json', '{"access_token":"t"}'];
    }
    $abrufe[] = [$methode, $url];
    if (str_contains($url, '/export?') || str_contains($url, 'alt=media')) {
        return [200, 'application/pdf', '%PDF-1.4 DRIVEINHALT'];
    }
    return [200, 'application/json', json_encode($meta)];
};
$d = AgentAnhaenge::fuer($laden(), $admin, $pdo)->aufloesen(['drive:abcdefghij12345']);
pruefe($d[0]['name'] === 'Angebot Drive.pdf' && $d[0]['inhalt'] === '%PDF-1.4 DRIVEINHALT' && str_contains($abrufe[1][1], '/drive/v3/files/abcdefghij12345/export?mimeType=application%2Fpdf'), 'Google-Dokument kommt als PDF');
$meta = ['name' => 'Foto.jpg', 'mimeType' => 'image/jpeg', 'size' => '20'];
$abrufe = [];
$antworten = [$ruf('d1', 'mail_senden', $mail(['drive:abcdefghij12345']))];
$r = $agent->frage('Foto aus Drive');
pruefe(str_contains($r['freigabe']['beschreibung'] ?? '', 'Foto.jpg') && str_contains($r['freigabe']['beschreibung'], 'Google Drive') && str_contains($abrufe[1][1], 'alt=media'), 'Freigabe nennt die Drive-Datei');
$antworten = [$text('Gesendet.')];
$agent->entscheiden($r['freigabe']['token'], true);
pruefe(count($gesendet) === 3 && str_contains((string)end($gesendet), base64_encode('%PDF-1.4 DRIVEINHALT')), 'Drive-Datei hängt an der Mail');
$meta = ['name' => 'Riesig.zip', 'mimeType' => 'application/zip', 'size' => (string)(21 * 1024 * 1024)];
$abrufe = [];
erwarteFehler(fn() => AgentAnhaenge::fuer($laden(), $admin, $pdo)->aufloesen(['drive:abcdefghij12345']), 'zu groß', 'Große Drive-Datei wird nicht geladen');
pruefe(count($abrufe) === 1, 'Nur die Angaben wurden abgefragt');
$meta = ['name' => 'Ordner', 'mimeType' => 'application/vnd.google-apps.folder'];
erwarteFehler(fn() => AgentAnhaenge::fuer($laden(), $admin, $pdo)->aufloesen(['drive:abcdefghij12345']), 'nicht anhängen', 'Ordner lassen sich nicht anhängen');
erwarteFehler(fn() => AgentAnhaenge::fuer($laden(), $admin, $pdo)->aufloesen(['drive:../../oauth2']), 'unbekannt', 'Pfadangaben als Drive-ID abgelehnt');
GoogleApi::$http = null;

// ---------- Aufräumen ----------
$neu = fn() => AgentUpload::speichern($pdo, $laden(), $admin, 'rest', 'rest.txt');
$alt = $neu();
$pdo->prepare('UPDATE kbs_agent_uploads SET erstellt_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 25 * 3600), $alt]);
pruefe(AgentUpload::liste($pdo, $org, $admin) === [], 'Nach einem Tag ist der Upload weg');
AgentUpload::aufraeumen($pdo);
pruefe(glob("$uploadOrdner/$org/*.bin") === [], 'Abgelaufene Dateien werden gelöscht');
$neu();
AgentBausteine::mailEntfernen($pdo, $org, $admin);
pruefe(glob("$uploadOrdner/$org/*.bin") === [], 'Postfachangaben löschen entfernt die Uploads');
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'anna@gmail.com', 'gmail_passwort' => 'abcd']);
$neu();
AgentBausteine::uebernehmen($pdo, $org, $zweiter);
pruefe(glob("$uploadOrdner/$org/*.bin") === [] && (int)$pdo->query("SELECT COUNT(*) FROM kbs_agent_uploads WHERE org_id = $org")->fetchColumn() === 0, 'Übernahme löscht die Uploads des Vorgängers');
AgentBausteine::mailSpeichern($pdo, $org, $zweiter, ['gmail_adresse' => 'zweit@gmail.com', 'gmail_passwort' => 'abcd']);
AgentUpload::speichern($pdo, $laden(), $zweiter, 'rest', 'rest.txt');
(new Benutzer($pdo, $org))->loeschen($zweiter, $admin, $laden(), static fn() => null);
pruefe(glob("$uploadOrdner/$org/*.bin") === [], 'Benutzer löschen entfernt seine Uploads');
(new Plattform($pdo))->loeschen($fremd);
pruefe(!is_dir("$uploadOrdner/$fremd"), 'Organisation löschen entfernt ihre Uploads');

// Nachrüsten legt die Tabelle an
$pdo->exec('DROP TABLE kbs_agent_uploads');
Db::nachruesten($pdo);
pruefe((bool)$pdo->query("SHOW TABLES LIKE 'kbs_agent_uploads'")->fetch(), 'Nachrüsten legt die Upload-Tabelle an');

Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$versandFunktion = null;
foreach ($prozesse as [$p]) {
    @proc_terminate($p);
    @proc_close($p);
}
@unlink($log);
@rmdir("$uploadOrdner/$org");
@rmdir($uploadOrdner);
AgentUpload::setzeBasis(null);

// ---------- Aus der Sicherheitsprüfung ----------
$boese = "Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename*=UTF-8''Rechnung%E2%80%AEfdp.exe%E2%80%A8An%3A%20x\r\n\r\nx\r\n--b--\r\n";
pruefe((Mime::anhaenge($boese)[0]['name'] ?? '') === 'Rechnungfdp.exeAn x', 'Richtungs- und Zeilenzeichen verschwinden aus Dateinamen – ' . bin2hex(Mime::anhaenge($boese)[0]['name'] ?? ''));
$tief = "Content-Type: text/plain\r\n\r\nganz tief";
for ($i = 0; $i < 40; $i++) {
    $tief = "Content-Type: multipart/mixed; boundary=t$i\r\n\r\n--t$i\r\n$tief\r\n--t$i--";
}
pruefe(Mime::parse($tief)['text'] === '', 'Beliebig tief verschachtelte Mails werden nicht verfolgt');

// Wird der Besitzer Mitglied, liest er das Postfach der Organisation nicht mehr (sein eigenes Gmail bleibt)
[$rolle, $chef] = testOrg($pdo, 'agentanhang-rolle', 'euer');
(new Benutzer($pdo, $rolle))->anlegen(['name' => 'Neu', 'email' => 'neu@agentanhang.test', 'benutzername' => 'neu-agentanhang',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
$pdo->prepare('UPDATE kbs_organisationen SET mkt_smtp = ? WHERE id = ?')->execute([Krypto::verschluesseln(json_encode(['host' => 'mail.example.org', 'port' => 587, 'sicherheit' => 'tls',
    'user' => 'post@firma.test', 'pass' => 'smtp-geheim', 'absender' => 'post@firma.test', 'absender_name' => 'Firma'])), $rolle]);
AgentBausteine::setzen($pdo, $rolle, ['mail']);
AgentBausteine::mailSpeichern($pdo, $rolle, $chef, ['imap_host' => '93.184.215.14', 'gmail_adresse' => 'chef@gmail.com', 'gmail_passwort' => 'abcd']);
$konten = fn() => array_keys(AgentBausteine::konten((new Organisationen($pdo))->nachId($rolle), $pdo));
pruefe($konten() === ['firma', 'gmail'], 'Besitzer als Administrator: beide Postfächer');
(new Benutzer($pdo, $rolle))->setzeRolleUndStatus($chef, 'mitglied', true);
pruefe($konten() === ['gmail'], 'Als Mitglied kein Zugriff mehr auf das Postfach der Organisation');

// ---------- Mailkopf in altem Zeichensatz (ohne Kodierung nach RFC 2047) ----------
pruefe(Mime::dekodiereKopf("Z\xFCge nach W\xFCrzburg") === 'Züge nach Würzburg', 'Roher Latin-1-Betreff wird nach UTF-8 gewandelt');
pruefe(Mime::absenderName("J\xFCrgen M\xFCller <j@beispiel.de>") === 'Jürgen Müller', 'Roher Latin-1-Absender wird lesbar');
pruefe(mb_check_encoding(Mime::dekodiereKopf("=?UTF-8?Q?Gr=C3=BC=C3=9Fe?= aus K\xF6ln"), 'UTF-8'), 'Gemischter Kopf ergibt gültiges UTF-8');
pruefe(Mime::dekodiereKopf('Grüße') === 'Grüße' && Mime::dekodiereKopf('=?UTF-8?Q?Gr=C3=BC=C3=9Fe?=') === 'Grüße', 'Gültige Köpfe bleiben unverändert');
