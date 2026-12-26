<?php
// Befunde der Abschlussprüfung zur Neuinstallation (C1, W1–W7).
declare(strict_types=1);
defined('KBS_INSTALLER_TEST') || define('KBS_INSTALLER_TEST', true);
require_once KBS_WURZEL . '/installiere_kbs_neu.php';
require_once __DIR__ . '/konstanten-hilfe.php';

$o = sys_get_temp_dir() . '/kbs-pruefung-' . bin2hex(random_bytes(6));
mkdir($o);

// C1: Während der Installation ist außer der Installationsseite nichts erreichbar
pruefe(!installationLaeuft($o, $o . '/registrieren.php'), 'Ohne Zustandsdatei läuft keine Installation');
file_put_contents($o . '/kbs-installation-zustand.php', KBS_SPERRKOPF . '{}');
pruefe(installationLaeuft($o, $o . '/registrieren.php') && installationLaeuft($o, $o . '/anmelden.php') && !installationLaeuft($o, $o . '/installiere_kbs_neu.php'), 'Mit Zustandsdatei ist nur die Installationsseite offen');
pruefe(str_contains((string)file_get_contents(KBS_WURZEL . '/includes/bootstrap.php'), 'installationLaeuft('), 'bootstrap.php sperrt während der Installation');

// W1: Ein zweiter Versuch mit anderen Angaben ändert die angelegten Konten, statt neue anzulegen
$pdo = Db::get();
$zahl = fn(string $t): int => (int)$pdo->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn();
$vorher = [$zahl('kbs_organisationen'), $zahl('kbs_plattform_admins'), $zahl('kbs_benutzer')];
$admin = ['benutzername' => 'pruef-platt', 'name' => 'Erster Name', 'passwort' => 'Geheim-Wort-1'];
$org = ['name' => 'Prüf GmbH', 'rechtsform' => 'GmbH', 'strasse' => 'Weg 1', 'plz' => '12345', 'ort' => 'Ort', 'email' => 'info@pruef.example', 'thema' => 'hanse', 'fibu_modus' => 'euer'];
$chef = ['benutzername' => 'pruef-chef', 'name' => 'Erste Chefin', 'email' => 'chef@pruef.example', 'passwort' => 'Geheim-Wort-2', 'passwort2' => 'Geheim-Wort-2'];
$gemerkt = [];
$merken = function (array $k) use (&$gemerkt) {
    $gemerkt = $k;
};
$a = kbsKontenAnlegen($pdo, $admin, $org, $chef, $gemerkt, $merken);
pruefe(($gemerkt['org_id'] ?? 0) === $a['org_id'] && !empty($gemerkt['admin_id']) && !empty($gemerkt['chef_id']), 'Angelegte Konten werden gemerkt');
$b = kbsKontenAnlegen($pdo, ['benutzername' => 'pruef-platt2', 'name' => 'Zweiter Name', 'passwort' => 'Anderes-Wort-3'], ['name' => 'Neu GmbH'] + $org,
    ['benutzername' => 'pruef-chef2', 'name' => 'Zweite Chefin', 'email' => 'neu@pruef.example', 'passwort' => 'Anderes-Wort-4', 'passwort2' => 'Anderes-Wort-4'], $gemerkt, $merken);
pruefe($b === $a && [$zahl('kbs_organisationen'), $zahl('kbs_plattform_admins'), $zahl('kbs_benutzer')] === [$vorher[0] + 1, $vorher[1] + 1, $vorher[2] + 1], 'Nichts doppelt angelegt');
$p = $pdo->query('SELECT * FROM kbs_plattform_admins WHERE id = ' . (int)$gemerkt['admin_id'])->fetch();
$u = (new Benutzer($pdo, $a['org_id']))->nachId((int)$gemerkt['chef_id']);
pruefe($p['benutzername'] === 'pruef-platt2' && $p['name'] === 'Zweiter Name' && password_verify('Anderes-Wort-3', $p['passwort_hash']), 'Plattform-Zugang hat die neuen Angaben');
$hash = (string)$pdo->query('SELECT passwort_hash FROM kbs_benutzer WHERE id = ' . (int)$gemerkt['chef_id'])->fetchColumn();
pruefe($u['benutzername'] === 'pruef-chef2' && $u['name'] === 'Zweite Chefin' && $u['email'] === 'neu@pruef.example' && password_verify('Anderes-Wort-4', $hash), 'Organisations-Zugang hat die neuen Angaben');
pruefe((new Organisationen($pdo))->nachId($a['org_id'])['name'] === 'Neu GmbH', 'Geänderte Organisationsangaben werden übernommen');

// W2: Ein PNG, das die PDF-Erzeugung nicht lesen kann, wird schon beim Hochladen abgelehnt
$png = function (int $interlace): string {
    $block = fn(string $typ, string $daten): string => pack('N', strlen($daten)) . $typ . $daten . pack('N', crc32($typ . $daten));
    return "\x89PNG\r\n\x1a\n" . $block('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, $interlace)) . $block('IDAT', (string)gzcompress("\0\xff\xff\xff")) . $block('IEND', '');
};
file_put_contents($o . '/gut.png', $png(0));
file_put_contents($o . '/verschraenkt.png', $png(1));
kbsUnterschriftPruefen($o . '/gut.png');
erwarteFehler(fn() => kbsUnterschriftPruefen($o . '/verschraenkt.png'), 'PNG', 'Interlaced-PNG wird abgelehnt');

// W3: Zurück zu früheren Angaben, solange noch nichts aufgebaut ist
$z = ['geprueft' => true, 'entpackt' => true, 'datenbank' => true, 'betreiber' => true, 'mail' => true];
pruefe(kbsSchritt(kbsZurueck($z, 'betreiber'), ['code' => 'c'], 'c') === 'betreiber' && kbsSchritt(kbsZurueck($z, 'datenbank'), ['code' => 'c'], 'c') === 'datenbank', 'Zurück zu Datenbank, Betreiber und E-Mail');
pruefe(kbsZurueck($z, 'entpacken') === $z && kbsZurueck($z + ['aufgebaut' => true], 'betreiber') === $z + ['aufgebaut' => true], 'Andere Ziele und nach dem Aufbau: kein Zurück');

// Sind die Konten schon angelegt, bleiben Datenbank und Buchführungsart fest
$k = $z + ['konten' => ['org_id' => 1]];
pruefe(kbsZurueck($k, 'datenbank') === $k && kbsZurueck($k, 'betreiber')['betreiber'] === false, 'Nach angelegten Konten kein Datenbankwechsel mehr');
$html = kbsSchrittBetreiber($o, ['konten' => ['org_id' => 1], 'org' => ['fibu_modus' => 'doppik']], 'c', false);
pruefe(!str_contains($html, 'name="fibu_modus"') && str_contains($html, 'Doppelte Buchführung'), 'Buchführungsart steht fest und wird genannt');
pruefe(str_contains(kbsSchrittBetreiber($o, [], 'c', false), 'name="fibu_modus"'), 'Vorher ist sie wählbar');

// W4: Gesperrtes set_time_limit darf die Installation nicht abbrechen
file_put_contents($o . '/zeit.php', '<?php define("KBS_INSTALLER_TEST", true); require ' . var_export(KBS_WURZEL . '/installiere_kbs_neu.php', true) . '; kbsZeit(10); echo "weiter";');
$aus = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=set_time_limit ' . escapeshellarg($o . '/zeit.php') . ' 2>&1');
pruefe(trim($aus) === 'weiter', 'Ohne set_time_limit läuft es weiter');

// W5: Die Zwischendatei beim Schreiben ist nicht erratbar und wird nie als Text ausgeliefert
$n1 = kbsZwischenname('/x/config.server.php');
pruefe(str_ends_with($n1, '.php') && $n1 !== kbsZwischenname('/x/config.server.php') && str_starts_with($n1, '/x/config.server.php.'), 'Zwischendatei mit Zufallsteil und Endung .php');

// W6: Keine Angaben des heutigen Betreibers in fremden Installationen
$fremd = ['SUPPORT_TELEFON' => '030 111', 'SUPPORT_AN' => 'hilfe@fremd.example', 'MAIL_ABSENDER_NOREPLY' => 'noreply@fremd.example', 'RECHNUNG_BETREIBER' => ['name' => 'Fremd GmbH']];
$mail = kbsMitKonstanten($fremd, 'echo json_encode([Support::bestaetigungMail(["name" => "A"], ["rueckruf" => false, "telefon" => "", "nachricht" => "n", "thema" => "frage", "betreff" => "b"], "S-1"), betreiberAnrede()]);');
pruefe(!str_contains($mail, 'hsc-sa') && !str_contains($mail, '9467240') && str_contains($mail, 'hilfe@fremd.example') && str_contains($mail, '030 111') && !str_contains($mail, 'Herrmann'), 'Bestätigungsmail und Anrede ohne fremde Angaben');
pruefe(betreiberAnrede() === (defined('RECHNUNG_BETREIBER') ? 'Hallo,' : 'Hallo Herrmann,'), 'Anrede der heutigen Installation bleibt');
$quellen = implode('', array_map('file_get_contents', array_merge(glob(KBS_WURZEL . '/lib/*.php'), glob(KBS_WURZEL . '/includes/kopf.php'))));
pruefe(!str_contains($quellen, "'Hallo Herrmann,'") && !str_contains((string)file_get_contents(KBS_WURZEL . '/includes/kopf.php'), 'Support::TELEFON'), 'Kopfzeile und Meldungen nutzen die Konfiguration');

// W7: „Gesperrt“ nur, wenn eine öffentliche Datei unter derselben Adresse wirklich antwortet
pruefe(kbsSperrErgebnis(404, false) === 'nicht prüfbar' && kbsSperrErgebnis(403, false) === 'nicht prüfbar' && kbsSperrErgebnis(200, false) === 'offen' && kbsSperrErgebnis(403, true) === 'gesperrt', 'Sperrprüfung braucht den Gegenbeweis');

array_map('unlink', glob($o . '/*'));
rmdir($o);
