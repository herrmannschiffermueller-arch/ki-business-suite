<?php
// Installationsseite der KI Business Suite: richtet aus dem GitHub-ZIP auf einem neuen Webspace eine leere Umgebung ein.
// Zusammen mit dem ZIP hochladen und im Browser aufrufen. Nach der Installation löscht sie sich selbst.
// Bis zum Entpacken kommt sie ohne die Suite aus. Keine Syntax neuer als PHP 7.1, damit die Versionsprüfung auch auf
// alten Servern eine Meldung zeigen kann.
declare(strict_types=1);

const KBS_CODEDATEI = 'kbs-installationscode.php';
const KBS_ZUSTANDSDATEI = 'kbs-installation-zustand.php';
const KBS_SPERRKOPF = "<?php exit; ?>\n";
const KBS_PHP_MINDESTENS = '8.1.0';

// ---------------------------------------------------------------------------------------------------------------------
// Schutz und Zustand
// ---------------------------------------------------------------------------------------------------------------------

/** Schreibt $inhalt über eine Zwischendatei, damit nie eine halbe Datei stehen bleibt. */
function kbsDateiSchreiben(string $datei, string $inhalt)
{
    $neu = kbsZwischenname($datei);
    if (file_put_contents($neu, $inhalt) === false || !rename($neu, $datei)) {
        @unlink($neu);
        throw new RuntimeException('Die Datei ' . basename($datei) . ' lässt sich nicht schreiben. Bitte die Schreibrechte prüfen.');
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($datei, true);
    }
}

/** Endung .php und Zufallsteil: Die Zwischendatei mit den Zugangsdaten ist nicht erratbar und wird nie als Text ausgeliefert. */
function kbsZwischenname(string $datei): string
{
    return $datei . '.' . bin2hex(random_bytes(8)) . '.php';
}

/** Manche Anbieter sperren set_time_limit; dann bleibt es bei deren Grenze. */
function kbsZeit(int $sekunden)
{
    if (function_exists('set_time_limit')) {
        @set_time_limit($sekunden);
    }
}

/** Code, den nur sieht, wer die Datei per FTP lesen kann. */
function kbsCodeLesenOderAnlegen(string $ordner): string
{
    $datei = $ordner . '/' . KBS_CODEDATEI;
    if (is_file($datei) && preg_match('/^[0-9a-f]{16}$/m', (string)file_get_contents($datei), $t)) {
        return $t[0];
    }
    $code = bin2hex(random_bytes(8));
    kbsDateiSchreiben($datei, KBS_SPERRKOPF . $code . "\n");
    return $code;
}

/** Fortschritt des eigenen Laufs; enthält keine Passwörter. */
function kbsZustandLesen(string $ordner): array
{
    $datei = $ordner . '/' . KBS_ZUSTANDSDATEI;
    if (!is_file($datei)) {
        return [];
    }
    $daten = json_decode((string)substr((string)file_get_contents($datei), strlen(KBS_SPERRKOPF)), true);
    return is_array($daten) ? $daten : [];
}

function kbsZustandSchreiben(string $ordner, array $zustand)
{
    kbsDateiSchreiben($ordner . '/' . KBS_ZUSTANDSDATEI, KBS_SPERRKOPF . json_encode($zustand));
}

/** Gesperrt, sobald eine Konfiguration da ist, die nicht zum eigenen unfertigen Lauf gehört. */
function kbsGesperrt(string $ordner): bool
{
    if (is_file($ordner . '/config.php')) {
        return true;
    }
    if (!is_file($ordner . '/config.server.php')) {
        return false;
    }
    $konfig = kbsKonfigLesen($ordner . '/config.server.php');
    $zustand = kbsZustandLesen($ordner);
    return !isset($konfig['DB_HOST'], $konfig['DB_NAME'], $zustand['db_host'], $zustand['db_name'])
        || $konfig['DB_HOST'] !== $zustand['db_host'] || $konfig['DB_NAME'] !== $zustand['db_name'];
}

function kbsHttpsOk(array $server): bool
{
    $https = strtolower((string)($server['HTTPS'] ?? ''));
    if (($https !== '' && $https !== 'off') || (string)($server['SERVER_PORT'] ?? '') === '443'
        || strtolower((string)($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    // Ausnahme nur für den lokalen Probelauf
    return preg_match('/^([a-z0-9-]+\.)*[a-z0-9-]+\.localhost(:\d+)?$/', strtolower((string)($server['HTTP_HOST'] ?? ''))) === 1;
}

/** Pfad der Suite unter der Domain ohne Schrägstrich am Ende ('' im Wurzelverzeichnis). */
function kbsBasisUrl(string $scriptName): string
{
    return rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
}

/** @return array<int,array{text:string,ok:bool,pflicht:bool}> */
function kbsVoraussetzungen(string $ordner): array
{
    $liste = [['text' => 'PHP ' . KBS_PHP_MINDESTENS . ' oder neuer (hier: ' . PHP_VERSION . ')', 'ok' => version_compare(PHP_VERSION, KBS_PHP_MINDESTENS, '>='), 'pflicht' => true]];
    foreach (['pdo_mysql', 'mbstring', 'openssl', 'curl', 'dom', 'xmlwriter', 'zip', 'fileinfo', 'iconv', 'zlib'] as $e) {
        $liste[] = ['text' => 'PHP-Erweiterung ' . $e, 'ok' => extension_loaded($e), 'pflicht' => true];
    }
    $liste[] = ['text' => 'PHP-Erweiterung gd (für Bilder und Logos empfohlen)', 'ok' => extension_loaded('gd'), 'pflicht' => false];
    $liste[] = ['text' => 'Der Zielordner ist beschreibbar', 'ok' => is_writable($ordner), 'pflicht' => true];
    return $liste;
}

// ---------------------------------------------------------------------------------------------------------------------
// Konfiguration
// ---------------------------------------------------------------------------------------------------------------------

/** Schreibt config.server.php; die Werte stehen zusätzlich kodiert darin, damit sie ohne Ausführen lesbar sind. */
function kbsKonfigSchreiben(string $datei, array $konstanten)
{
    $text = "<?php\n// Von installiere_kbs_neu.php erzeugt. Zugangsdaten und Schlüssel: nie weitergeben.\n"
        . "// DATEN_SCHLUESSEL nie ändern: Ohne ihn sind alle Daten verloren.\ndeclare(strict_types=1);\n\n";
    foreach ($konstanten as $name => $wert) {
        $text .= 'const ' . $name . ' = ' . var_export($wert, true) . ";\n";
    }
    $text .= "\n// kbs-werte:" . base64_encode((string)json_encode($konstanten)) . "\n";
    kbsDateiSchreiben($datei, $text);
}

/** Die Werte einer selbst geschriebenen Konfiguration; [] bei fremden oder fehlenden Dateien. */
function kbsKonfigLesen(string $datei): array
{
    if (!is_file($datei) || !preg_match('/^\/\/ kbs-werte:([A-Za-z0-9+\/=]+)$/m', (string)file_get_contents($datei), $t)) {
        return [];
    }
    $werte = json_decode((string)base64_decode($t[1]), true);
    return is_array($werte) ? $werte : [];
}

// ---------------------------------------------------------------------------------------------------------------------
// ZIP entpacken
// ---------------------------------------------------------------------------------------------------------------------

/** Das eine ZIP im Ordner, das die Suite enthält (ein Oberordner mit schema.sql und lib/Db.php). */
function kbsZipFinden(string $ordner): string
{
    $treffer = [];
    foreach (scandir($ordner) ?: [] as $name) {
        if (strtolower(substr($name, -4)) !== '.zip') {
            continue;
        }
        $zip = new ZipArchive();
        if ($zip->open($ordner . '/' . $name) !== true) {
            continue;
        }
        $oben = kbsZipOberordner($zip);
        if ($zip->locateName($oben . 'schema.sql') !== false && $zip->locateName($oben . 'lib/Db.php') !== false) {
            $treffer[] = $ordner . '/' . $name;
        }
        $zip->close();
    }
    if ($treffer === []) {
        throw new RuntimeException('Kein ZIP der KI Business Suite gefunden. Bitte das ZIP von GitHub in denselben Ordner hochladen.');
    }
    if (count($treffer) > 1) {
        throw new RuntimeException('Im Ordner liegt mehr als ein ZIP der Suite. Bitte nur eines liegen lassen.');
    }
    return $treffer[0];
}

/** 'ki-business-suite-main/' bei GitHub-ZIPs, '' ohne Oberordner. */
function kbsZipOberordner(ZipArchive $zip): string
{
    $erster = (string)$zip->getNameIndex(0);
    $teil = strpos($erster, '/') === false ? '' : substr($erster, 0, strpos($erster, '/') + 1);
    return $teil !== '' && $zip->locateName($teil . 'schema.sql') !== false ? $teil : '';
}

/** Dateien, die eine Installation nicht braucht oder nicht übernehmen darf. */
function kbsAusgelassen(string $pfad): bool
{
    if ($pfad === 'db-sql-exports/.htaccess') {
        return false;
    }
    if (preg_match('#^(tests|docs|werbevideo|video|src|node_modules|db-sql-exports|\.playwright-mcp|\.git|\.claude)/#', $pfad)
        || strpos($pfad, 'upload-liste') === 0) {
        return true;
    }
    return in_array($pfad, ['.gitignore', '.gitattributes', 'package.json', 'package-lock.json', 'CLAUDE.md', 'config.php', 'config.server.php',
        'AGB-KBS-2026.pdf', 'AVV-KBS-2026.pdf', 'lib/signatur/herrmann-schiffermueller.png', 'installiere_kbs_neu.php',
        KBS_CODEDATEI, KBS_ZUSTANDSDATEI], true);
}

/** @return array<string,int> Zielpfad => Nummer des Eintrags im ZIP */
function kbsZipPlan(string $datei): array
{
    $zip = new ZipArchive();
    if ($zip->open($datei) !== true) {
        throw new RuntimeException('Das ZIP lässt sich nicht öffnen. Bitte noch einmal im Binärmodus hochladen.');
    }
    $oben = kbsZipOberordner($zip);
    $plan = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        $pfad = substr($name, strlen($oben));
        if ($pfad === '' || $pfad === false || substr($pfad, -1) === '/') {
            continue;
        }
        if (strpos($pfad, '\\') !== false || strpos($pfad, "\0") !== false || preg_match('#^/|^[A-Za-z]:|(^|/)\.\.(/|$)#', $pfad)) {
            $zip->close();
            throw new RuntimeException('Das ZIP enthält einen unsicheren Pfad und wird nicht entpackt.');
        }
        if (!kbsAusgelassen($pfad)) {
            $plan[$pfad] = $i;
        }
    }
    $zip->close();
    return $plan;
}

/** Zieldateien, die es schon gibt: Sie gehören nicht zu diesem Lauf und werden nie überschrieben. */
function kbsKonflikte(string $ordner, array $plan): array
{
    $liste = [];
    foreach (array_keys($plan) as $pfad) {
        if (file_exists($ordner . '/' . $pfad)) {
            $liste[] = (string)$pfad;
        }
    }
    return $liste;
}

/** Entpackt ab Position $ab, mindestens eine Datei und höchstens $sekunden lang. @return int nächste Position, -1 = fertig */
function kbsEntpacken(string $datei, string $ordner, array $plan, int $ab, int $sekunden): int
{
    $zip = new ZipArchive();
    if ($zip->open($datei) !== true) {
        throw new RuntimeException('Das ZIP lässt sich nicht öffnen.');
    }
    $pfade = array_keys($plan);
    $anzahl = count($pfade);
    $ende = microtime(true) + $sekunden;
    for ($i = $ab; $i < $anzahl; $i++) {
        $ziel = $ordner . '/' . $pfade[$i];
        if (!is_dir(dirname($ziel)) && !mkdir(dirname($ziel), 0775, true) && !is_dir(dirname($ziel))) {
            throw new RuntimeException('Der Ordner für ' . $pfade[$i] . ' lässt sich nicht anlegen.');
        }
        $quelle = $zip->getStream((string)$zip->getNameIndex($plan[$pfade[$i]]));
        if ($quelle === false || file_put_contents($ziel, $quelle) === false) {
            throw new RuntimeException($pfade[$i] . ' lässt sich nicht entpacken.');
        }
        fclose($quelle);
        if (microtime(true) >= $ende && $i + 1 < $anzahl) {
            $zip->close();
            return $i + 1;
        }
    }
    $zip->close();
    return -1;
}

// ---------------------------------------------------------------------------------------------------------------------
// Datenbank, Konfigurationswerte und Konten
// ---------------------------------------------------------------------------------------------------------------------

/** Eigene Verbindung ohne die Suite: deren Db::get() würde schon beim Verbinden Tabellen anlegen. $db: host, name, user, pass, ssl */
function kbsDbVerbinden(array $db): PDO
{
    $optionen = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15];
    if (!empty($db['ssl'])) {
        // Verschlüsselt, ohne das Serverzertifikat zu prüfen (wie die Suite ohne DB_SSL_CA)
        $optionen[constant(defined('Pdo\Mysql::ATTR_SSL_CA') ? 'Pdo\Mysql::ATTR_SSL_CA' : 'PDO::MYSQL_ATTR_SSL_CA')] = '';
        $optionen[constant(defined('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') ? 'Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT' : 'PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')] = false;
    }
    return new PDO('mysql:host=' . $db['host'] . ';dbname=' . $db['name'] . ';charset=utf8mb4', $db['user'], $db['pass'], $optionen);
}

/** @return string[] Tabellen mit dem Präfix der Suite */
function kbsVorhandeneTabellen(PDO $pdo): array
{
    $liste = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
        if (stripos((string)$name, 'kbs_') === 0) {
            $liste[] = (string)$name;
        }
    }
    return $liste;
}

/** Leer, oder die Tabellen stammen aus dem eigenen, abgebrochenen Lauf gegen genau diese Datenbank. */
function kbsDatenbankFrei(array $tabellen, array $zustand, string $host, string $name): bool
{
    return $tabellen === [] || (($zustand['db_host'] ?? null) === $host && ($zustand['db_name'] ?? null) === $name);
}

/** Alle Konstanten für config.server.php: Vorgaben, darüber die vorhandene Konfiguration, darüber die neuen Eingaben. */
function kbsKonstanten(array $eingaben, array $vorhanden): array
{
    $vorgaben = [
        'DB_HOST' => '', 'DB_NAME' => '', 'DB_USER' => '', 'DB_PASS' => '', 'DB_SSL' => false, 'DB_SSL_CA' => '', 'TEST_DB_NAME' => 'kbs_test',
        'APP_SCHLUESSEL' => '', 'DATEN_SCHLUESSEL' => '', 'BASIS_URL' => '', 'OEFFENTLICHE_URL' => '', 'CAPTCHA_MAX' => 50000,
        'FREIGABE_AN' => '', 'AENDERUNG_AN' => '', 'SUPPORT_AN' => '', 'SUPPORT_TELEFON' => '', 'MAIL_ABSENDER_NOREPLY' => '',
        'MAIL_MODUS' => 'mail', 'SMTP_HOST' => '', 'SMTP_PORT' => 587, 'SMTP_SICHERHEIT' => 'tls', 'SMTP_USER' => '', 'SMTP_PASS' => '',
        'SMTP_ABSENDER' => '', 'SMTP_ABSENDER_NAME' => 'KI Business Suite', 'RECHNUNG_BETREIBER' => [], 'WEBSEITE_URL' => '',
        'AVV_UNTERSCHRIFT' => '', 'AVV_UNTERSCHRIEBEN_AM' => '',
    ];
    $k = array_merge($vorgaben, $vorhanden, $eingaben);
    // Die Schlüssel entstehen genau einmal: ein neuer DATEN_SCHLUESSEL machte alle Daten unlesbar.
    foreach (['APP_SCHLUESSEL', 'DATEN_SCHLUESSEL'] as $name) {
        $k[$name] = !empty($vorhanden[$name]) ? $vorhanden[$name] : bin2hex(random_bytes(32));
    }
    return $k;
}

/** Name der ersten fehlenden oder ungültigen Pflichtadresse, sonst ''. */
function kbsAdresseFehler(array $werte): string
{
    foreach (['FREIGABE_AN', 'AENDERUNG_AN', 'SUPPORT_AN', 'MAIL_ABSENDER_NOREPLY', 'SMTP_ABSENDER'] as $name) {
        if (!filter_var((string)($werte[$name] ?? ''), FILTER_VALIDATE_EMAIL)) {
            return $name;
        }
    }
    return '';
}

/**
 * Plattform-Administrator und Betreiber-Organisation anlegen. Wiederholbar: Ein abgebrochener Lauf wird zu Ende
 * geführt, ein zweiter Aufruf legt nichts doppelt an. $gemerkt nennt die Konten aus einem früheren Versuch: Sie
 * bekommen die neuen Angaben. $merken erhält die Nummern, sobald ein Konto angelegt ist. Braucht die Klassen der Suite.
 *
 * @return array{org_id:int, kennung:string}
 */
function kbsKontenAnlegen(PDO $pdo, array $plattformAdmin, array $org, array $orgAdmin, array $gemerkt = [], $merken = null): array
{
    $admin = Benutzer::normalisiereName((string)$plattformAdmin['benutzername']);
    $chef = Benutzer::normalisiereName((string)$orgAdmin['benutzername']);
    if ($admin === $chef) {
        throw new EingabeFehler('Bitte zwei verschiedene Benutzernamen wählen: für die Plattform und für deine Organisation.');
    }
    // Erst alles prüfen, dann anlegen
    Organisationen::pruefen($org);
    Benutzer::pruefeNeu($orgAdmin);
    Benutzer::pruefePasswort((string)$plattformAdmin['passwort'], (string)$plattformAdmin['passwort']);

    if ((int)$pdo->query("SELECT GET_LOCK('kbs_installation', 30)")->fetchColumn() !== 1) {
        throw new EingabeFehler('Die Installation läuft bereits. Bitte warte einen Moment und lade die Seite neu.');
    }
    try {
        $merke = function (array $werte) use (&$gemerkt, $merken) {
            $gemerkt = array_merge($gemerkt, $werte);
            if ($merken !== null) {
                $merken($gemerkt);
            }
        };
        $plattform = new Plattform($pdo);
        if (!empty($gemerkt['admin_id'])) {
            $pdo->prepare('UPDATE kbs_plattform_admins SET benutzername = ?, name = ?, passwort_hash = ? WHERE id = ?')
                ->execute([$admin, trim((string)$plattformAdmin['name']), Benutzer::hash((string)$plattformAdmin['passwort']), (int)$gemerkt['admin_id']]);
        } else {
            if (!Plattform::nameVergeben($pdo, $admin)) {
                $plattform->adminAnlegen($admin, (string)$plattformAdmin['name'], (string)$plattformAdmin['passwort'], true);
            }
            $suche = $pdo->prepare('SELECT id FROM kbs_plattform_admins WHERE benutzername = ?');
            $suche->execute([$admin]);
            $merke(['admin_id' => (int)$suche->fetchColumn()]);
        }
        $orgId = (int)($gemerkt['org_id'] ?? 0);
        if ($orgId !== 0) {
            (new Organisationen($pdo))->aendern($orgId, $org);
            (new Benutzer($pdo, $orgId))->aendern((int)$gemerkt['chef_id'], ['name' => $orgAdmin['name'], 'email' => $orgAdmin['email'],
                'benutzername' => $chef, 'rolle' => 'admin', 'aktiv' => true], []);
            $pdo->prepare('UPDATE kbs_benutzer SET passwort_hash = ? WHERE id = ? AND org_id = ?')
                ->execute([Benutzer::hash((string)$orgAdmin['passwort']), (int)$gemerkt['chef_id'], $orgId]);
        } else {
            // Solange die Installation läuft, ist die Registrierung gesperrt: Ein Treffer stammt aus diesem Lauf.
            $suche = $pdo->prepare("SELECT org_id, id FROM kbs_benutzer WHERE benutzername = ? AND rolle = 'admin' ORDER BY id LIMIT 1");
            $suche->execute([$chef]);
            $treffer = $suche->fetch(PDO::FETCH_NUM);
            if ($treffer === false) {
                $treffer = (new Organisationen($pdo))->registrieren($org, $orgAdmin, null, true);
            }
            $orgId = (int)$treffer[0];
            $merke(['org_id' => $orgId, 'chef_id' => (int)$treffer[1]]);
        }
        // Paket, Zahlungsweise und Freigabe immer zu Ende führen (ohne Testzeitraum und ohne Mails)
        Apps::paketeSpeichern($pdo, $orgId, [Apps::paketFuer((string)($org['rechtsform'] ?? ''))]);
        Apps::zahlungsweiseSpeichern($pdo, $orgId, 'monatlich');
        $plattform->freigeben($orgId);
        $kennung = $pdo->prepare('SELECT kennung FROM kbs_organisationen WHERE id = ?');
        $kennung->execute([$orgId]);
        return ['org_id' => $orgId, 'kennung' => (string)$kennung->fetchColumn()];
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('kbs_installation')")->fetchColumn();
    }
}

// ---------------------------------------------------------------------------------------------------------------------
// Vorlese-Stimme
// ---------------------------------------------------------------------------------------------------------------------

// Die Stimme ist zu groß für das Repository und liegt als Paket in einem GitHub-Release (bin/stimme-paket.php).
const KBS_STIMME_URL = 'https://github.com/herrmannschiffermueller-arch/ki-business-suite/releases/download/stimme-1/stimme.zip';
const KBS_STIMME_SHA256 = 'b8325ff752a38ef0b211bc3b175d000705f69c290cf36da9a318f5f6660e2d4b';

/** Paket laden, Prüfsumme und Inhalt prüfen, nach assets/stimme/ entpacken. @return string '' bei Erfolg, sonst die Meldung */
function kbsStimmeInstallieren(string $url, string $sha256, string $ordner): string
{
    $paket = $ordner . '/daten/stimme.zip';
    if (!is_dir($ordner . '/daten') && !mkdir($ordner . '/daten', 0775, true)) {
        return 'Der Ordner daten/ lässt sich nicht anlegen.';
    }
    $datei = fopen($paket, 'wb');
    if ($datei === false) {
        return 'Im Ordner daten/ lässt sich nichts speichern.';
    }
    try {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_FILE => $datei, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 540]);
        $geladen = curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $fehler = curl_error($c);
        curl_close($c);
        fclose($datei);
        // Status 0 gibt es nur ohne HTTP (file://)
        if ($geladen === false || ($status !== 200 && $status !== 0)) {
            return 'Der Download ist gescheitert: ' . ($fehler !== '' ? $fehler : 'Status ' . $status);
        }
        if (!hash_equals($sha256, (string)hash_file('sha256', $paket))) {
            return 'Die Prüfsumme des Pakets stimmt nicht. Es wurde nichts entpackt.';
        }
        return kbsStimmeEntpacken($paket, $ordner);
    } finally {
        if (is_resource($datei)) {
            fclose($datei);
        }
        @unlink($paket);
    }
}

function kbsStimmeEntpacken(string $paket, string $ordner): string
{
    $zip = new ZipArchive();
    if ($zip->open($paket) !== true) {
        return 'Das Paket lässt sich nicht öffnen.';
    }
    $namen = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $namen[] = (string)$zip->getNameIndex($i);
    }
    // Erst alle Einträge prüfen, dann schreiben: nur Daten der Stimme, direkt in assets/stimme/
    foreach ($namen as $name) {
        if (!preg_match('#^assets/stimme/[A-Za-z0-9_-][A-Za-z0-9._-]*\.(onnx|json|wasm|js|data|txt)$#', $name)) {
            $zip->close();
            return 'Das Paket enthält eine unerwartete Datei und wurde nicht entpackt.';
        }
    }
    $ok = $namen !== [] && $zip->extractTo($ordner);
    $zip->close();
    return $ok ? '' : 'Das Paket ließ sich nicht entpacken.';
}

// ---------------------------------------------------------------------------------------------------------------------
// Ablauf
// ---------------------------------------------------------------------------------------------------------------------

/** Schritt => [Merker im Zustand, Bezeichnung] in der festen Reihenfolge. */
const KBS_SCHRITTE = [
    'pruefen' => ['geprueft', 'Server prüfen'],
    'entpacken' => ['entpackt', 'Dateien entpacken'],
    'datenbank' => ['datenbank', 'Datenbank'],
    'betreiber' => ['betreiber', 'Betreiber'],
    'mail' => ['mail', 'E-Mail'],
    'schluessel' => ['schluessel', 'Datenschlüssel sichern'],
    'aufbauen' => ['aufgebaut', 'Umgebung aufbauen'],
    'stimme' => ['stimme', 'Vorlese-Stimme'],
    'abschluss' => ['', 'Abschluss'],
];

const KBS_AENDERBAR = ['datenbank' => 'Datenbank und Adresse', 'betreiber' => 'Betreiber', 'mail' => 'E-Mail'];

/** Ohne richtigen Code die Code-Eingabe, sonst immer der erste offene Schritt: nichts lässt sich überspringen. */
function kbsSchritt(array $zustand, array $post, string $code): string
{
    if (!hash_equals($code, is_string($post['code'] ?? null) ? $post['code'] : '')) {
        return 'code';
    }
    foreach (KBS_SCHRITTE as $schritt => $angaben) {
        if ($angaben[0] === '' || empty($zustand[$angaben[0]])) {
            return $schritt;
        }
    }
    return 'abschluss';
}

/** Zurück zu früheren Angaben, solange noch nichts aufgebaut ist. */
function kbsZurueck(array $zustand, string $ziel): array
{
    // Liegen schon Konten in der Datenbank, führt ein Wechsel der Datenbank ins Leere.
    if ($ziel === 'datenbank' && !empty($zustand['konten'])) {
        return $zustand;
    }
    if (empty($zustand['aufgebaut']) && isset(KBS_AENDERBAR[$ziel]) && !empty($zustand[$ziel])) {
        $zustand[$ziel] = false;
    }
    return $zustand;
}

/** Ergebnis der Sperrprüfung: nur 403 und 404 belegen, dass eine Datei nicht abrufbar ist. */
function kbsSperrErgebnis(int $status, bool $erreichbar): string
{
    // Ohne Antwort einer öffentlichen Datei unter derselben Adresse belegt 404 nichts (falsche Adresse).
    if ($erreichbar && ($status === 403 || $status === 404)) {
        return 'gesperrt';
    }
    return $status === 200 ? 'offen' : 'nicht prüfbar';
}

/** @return string[] die vier Sammelaufrufe (lib/Cronlauf.php) */
function kbsCronZeilen(string $ordner): array
{
    $zeilen = [];
    foreach (['laufend' => '*/5 * * * *', 'export' => '0 5 * * *', 'buchhaltung' => '30 5 * * *', 'mails' => '0 9 * * *'] as $gruppe => $plan) {
        $zeilen[] = $plan . '  /usr/bin/php ' . $ordner . '/bin/cron.php ' . $gruppe . ' --server';
    }
    return $zeilen;
}

function kbsH($text): string
{
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function kbsPost(string $name, string $sonst = ''): string
{
    return is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : $sonst;
}

/** Ein beschriftetes Eingabefeld. */
function kbsFeld(string $name, string $label, $wert = '', string $typ = 'text', string $extra = '', string $hilfe = ''): string
{
    return '<p class="feld"><label for="f-' . $name . '">' . kbsH($label) . '</label>'
        . '<input id="f-' . $name . '" name="' . $name . '" type="' . $typ . '" value="' . ($typ === 'password' ? '' : kbsH($wert)) . '" ' . $extra . '>'
        . ($hilfe !== '' ? '<span class="hilfe">' . kbsH($hilfe) . '</span>' : '') . '</p>';
}

/** @param array<string,string> $optionen */
function kbsAuswahl(string $name, string $label, array $optionen, $gewaehlt): string
{
    $html = '<p class="feld"><label for="f-' . $name . '">' . kbsH($label) . '</label><select id="f-' . $name . '" name="' . $name . '">';
    foreach ($optionen as $wert => $text) {
        $html .= '<option value="' . kbsH($wert) . '"' . ((string)$wert === (string)$gewaehlt ? ' selected' : '') . '>' . kbsH($text) . '</option>';
    }
    return $html . '</select></p>';
}

function kbsHaken(string $name, string $label, bool $an = false): string
{
    return '<p class="haken"><input id="f-' . $name . '" type="checkbox" name="' . $name . '" value="1"' . ($an ? ' checked' : '') . '><label for="f-' . $name . '">' . kbsH($label) . '</label></p>';
}

/** Formular mit dem Code als verstecktem Feld (er schützt zugleich gegen fremde Anfragen). */
function kbsFormular(string $code, string $felder, string $knopf, string $aktion = '', bool $datei = false): string
{
    return '<form method="post"' . ($datei ? ' enctype="multipart/form-data"' : '') . '><input type="hidden" name="code" value="' . kbsH($code) . '">'
        . $felder . '<p><button name="aktion" value="' . kbsH($aktion) . '">' . kbsH($knopf) . '</button></p></form>';
}

function kbsSeite(string $titel, string $inhalt, string $schritt = '', array $zustand = [], string $meldung = '')
{
    $liste = '';
    $nummer = 0;
    $aktuell = 0;
    foreach (KBS_SCHRITTE as $k => $a) {
        $nummer++;
        $fertig = $a[0] !== '' && !empty($zustand[$a[0]]);
        if ($k === $schritt) {
            $aktuell = $nummer;
        }
        $liste .= '<li class="' . ($k === $schritt ? 'jetzt' : ($fertig ? 'fertig' : '')) . '"' . ($k === $schritt ? ' aria-current="step"' : '') . '>'
            . '<span class="zahl">' . $nummer . '</span><span>' . kbsH($a[1]) . ($fertig ? '<span class="nur-vorlesen"> (erledigt)</span>' : '') . '</span></li>';
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
    }
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . kbsH($titel) . ' – KI Business Suite installieren</title><style>' . KBS_CSS . '</style></head><body>'
        . '<header><p>KI Business Suite</p><p>Installation</p></header><div class="rahmen' . ($schritt === '' ? ' schmal' : '') . '">'
        . ($schritt === '' ? '' : '<nav aria-label="Schritte der Installation"><p class="stand">Schritt ' . $aktuell . ' von ' . $nummer . '</p><ol>' . $liste . '</ol></nav>')
        . '<main><h1>' . kbsH($titel) . '</h1>' . ($meldung !== '' ? '<div class="fehler" role="alert">' . nl2br(kbsH($meldung)) . '</div>' : '') . $inhalt . '</main></div></body></html>';
}

/** Die Anfrage bearbeiten und die Seite ausgeben. */
function kbsAblauf(string $ordner = __DIR__)
{
    if (!kbsHttpsOk($_SERVER)) {
        kbsSeite('Nur über HTTPS', '<p>Die Installation überträgt Passwörter und Schlüssel. Rufe die Seite mit <strong>https://</strong> auf. Fehlt dem Webspace ein Zertifikat, richte es zuerst beim Anbieter ein.</p>');
        return;
    }
    if (kbsGesperrt($ordner)) {
        kbsSeite('Installation gesperrt', '<p>In diesem Ordner ist schon eine Suite eingerichtet. Die Installationsseite tut hier nichts mehr. Bitte lösche <code>installiere_kbs_neu.php</code> und das ZIP vom Webspace.</p>');
        return;
    }
    try {
        $code = kbsCodeLesenOderAnlegen($ordner);
    } catch (RuntimeException $e) {
        kbsSeite('Keine Schreibrechte', '<p>' . kbsH($e->getMessage()) . '</p>');
        return;
    }
    $zustand = kbsZustandLesen($ordner);
    if (kbsPost('aktion') === 'zurueck' && hash_equals($code, kbsPost('code'))) {
        $zustand = kbsZurueck($zustand, kbsPost('ziel'));
        kbsZustandSchreiben($ordner, $zustand);
    }
    $schritt = kbsSchritt($zustand, $_POST, $code);
    if ($schritt === 'code') {
        kbsSeite('Installationscode eingeben', '<p>Im Ordner dieser Seite liegt jetzt die Datei <code>' . KBS_CODEDATEI . '</code>. Öffne sie über FTP und trage die Zeichenfolge aus der zweiten Zeile hier ein. So kann niemand die Installation übernehmen, der die Adresse nur errät.</p>'
            . '<form method="post">' . kbsFeld('code', 'Installationscode', '', 'text', 'required autocomplete="off" spellcheck="false"') . '<p><button>Weiter</button></p></form>',
            '', [], isset($_POST['code']) ? 'Der Code stimmt nicht.' : '');
        return;
    }

    // Ab der geschriebenen Konfiguration arbeitet die Seite mit der Suite – vor jeder Ausgabe laden.
    $suite = !empty($zustand['entpackt']) && !empty($zustand['datenbank']);
    $meldung = '';
    try {
        if ($suite && is_file($ordner . '/includes/bootstrap.php') && !defined('KBS_WURZEL')) {
            require_once $ordner . '/includes/bootstrap.php';
        }
        $aktion = 'kbsSchritt' . ucfirst($schritt);
        $inhalt = $aktion($ordner, $zustand, $code, kbsPost('schritt_von') === $schritt);
    } catch (Throwable $e) {
        $meldung = $e->getMessage();
        $inhalt = kbsFormular($code, '', 'Noch einmal versuchen');
    }
    // Ist der Schritt damit erledigt, folgt eine Zwischenseite: Der nächste Schritt lädt die neue Konfiguration.
    if ($inhalt === null) {
        $inhalt = '<p>„' . kbsH(KBS_SCHRITTE[$schritt][1]) . '“ ist erledigt.</p>' . kbsFormular($code, '', 'Weiter');
    }
    $spaeter = kbsZustandLesen($ordner) ?: $zustand;
    if (empty($spaeter['aufgebaut'])) {
        $zurueck = '';
        foreach (KBS_AENDERBAR as $ziel => $label) {
            if ($ziel !== $schritt && kbsZurueck($spaeter, $ziel) !== $spaeter) {
                $zurueck .= '<form method="post"><input type="hidden" name="code" value="' . kbsH($code) . '"><input type="hidden" name="ziel" value="' . $ziel . '">'
                    . '<button class="zweit" name="aktion" value="zurueck">' . kbsH($label) . ' ändern</button></form>';
            }
        }
        $inhalt .= $zurueck === '' ? '' : '<div class="zurueck">' . $zurueck . '</div>';
    }
    kbsSeite(KBS_SCHRITTE[$schritt][1], $inhalt, $schritt, kbsZustandLesen($ordner) ?: $zustand, $meldung);
}

/** Jedes Formular eines Schritts nennt seinen Schritt, damit „Weiter“ der Vorseite nichts abschickt. */
function kbsSchrittFormular(string $schritt, string $code, string $felder, string $knopf, string $aktion = '', bool $datei = false): string
{
    return kbsFormular($code, '<input type="hidden" name="schritt_von" value="' . $schritt . '">' . $felder, $knopf, $aktion, $datei);
}

function kbsMerken(string $ordner, array $neu)
{
    kbsZustandSchreiben($ordner, array_merge(kbsZustandLesen($ordner), $neu));
}

function kbsKonfigErgaenzen(string $ordner, array $neu)
{
    $datei = $ordner . '/config.server.php';
    kbsKonfigSchreiben($datei, kbsKonstanten($neu, kbsKonfigLesen($datei)));
}

// Jede Schritt-Funktion: ($ordner, $zustand, $code, $abgeschickt) → HTML, oder null, wenn der Schritt erledigt ist.

function kbsSchrittPruefen(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $liste = kbsVoraussetzungen($ordner);
    $fehlt = false;
    $html = '<ul class="pruefliste">';
    foreach ($liste as $v) {
        $fehlt = $fehlt || ($v['pflicht'] && !$v['ok']);
        $html .= '<li class="' . ($v['ok'] ? 'ok' : ($v['pflicht'] ? 'nein' : 'hinweis')) . '"><strong>' . ($v['ok'] ? 'Vorhanden' : ($v['pflicht'] ? 'Fehlt' : 'Empfohlen')) . '</strong> ' . kbsH($v['text']) . '</li>';
    }
    $html .= '</ul>';
    if ($fehlt) {
        return $html . '<p>Bitte stelle das Fehlende in der Verwaltung deines Webspace ein.</p>' . kbsSchrittFormular('pruefen', $code, '', 'Erneut prüfen');
    }
    if ($abgeschickt) {
        kbsMerken($ordner, ['geprueft' => true]);
        return null;
    }
    return $html . kbsSchrittFormular('pruefen', $code, '', 'Weiter zum Entpacken');
}

function kbsSchrittEntpacken(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $zip = kbsZipFinden($ordner);
    if (!$abgeschickt) {
        return '<p>Gefunden: <code>' . kbsH(basename($zip)) . '</code>. Es wird in diesen Ordner entpackt. Vorhandene Dateien werden nicht überschrieben.</p>'
            . kbsSchrittFormular('entpacken', $code, '', 'Jetzt entpacken');
    }
    $plan = kbsZipPlan($zip);
    if (!isset($zustand['entpackt_ab'])) {
        $da = kbsKonflikte($ordner, $plan);
        if ($da !== []) {
            throw new RuntimeException("Diese Dateien gibt es im Ordner schon. Es wurde nichts entpackt:\n" . implode("\n", array_slice($da, 0, 30))
                . (count($da) > 30 ? "\n… und " . (count($da) - 30) . ' weitere' : ''));
        }
        // Den Namen merken: Beim Abschluss wird genau dieses ZIP gelöscht, kein anderes.
        kbsMerken($ordner, ['entpackt_ab' => 0, 'zip' => basename($zip)]);
    }
    kbsZeit(120);
    $naechster = kbsEntpacken($zip, $ordner, $plan, (int)($zustand['entpackt_ab'] ?? 0), 15);
    if ($naechster !== -1) {
        kbsMerken($ordner, ['entpackt_ab' => $naechster]);
        return '<p>' . $naechster . ' von ' . count($plan) . ' Dateien sind entpackt.</p>' . kbsSchrittFormular('entpacken', $code, '', 'Weiter entpacken');
    }
    kbsMerken($ordner, ['entpackt' => true]);
    return null;
}

function kbsSchrittDatenbank(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $sicher = strtolower(substr((string)($_SERVER['HTTP_HOST'] ?? ''), -10)) !== '.localhost' && strpos((string)($_SERVER['HTTP_HOST'] ?? ''), '.localhost:') === false;
    $basis = kbsBasisUrl((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $adresse = ($sicher || !empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . (string)($_SERVER['HTTP_HOST'] ?? '') . $basis;
    $db = ['host' => kbsPost('db_host', 'localhost'), 'name' => kbsPost('db_name'), 'user' => kbsPost('db_user'),
        'pass' => is_string($_POST['db_pass'] ?? null) ? $_POST['db_pass'] : '', 'ssl' => !empty($_POST['db_ssl'])];
    $k = kbsKonfigLesen($ordner . '/config.server.php');
    if (!$abgeschickt && isset($k['DB_HOST'])) {
        $db = ['host' => (string)$k['DB_HOST'], 'name' => (string)$k['DB_NAME'], 'user' => (string)$k['DB_USER'], 'pass' => '', 'ssl' => !empty($k['DB_SSL'])];
    }
    // Gespeichertes Passwort behalten, wenn das Feld leer bleibt und Server und Benutzer gleich sind
    if ($db['pass'] === '' && isset($k['DB_PASS']) && $db['host'] === ($k['DB_HOST'] ?? null) && $db['user'] === ($k['DB_USER'] ?? null)) {
        $db['pass'] = (string)$k['DB_PASS'];
    }
    $meldung = '';
    if ($abgeschickt) {
        try {
            $url = rtrim(kbsPost('adresse'), '/');
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                throw new RuntimeException('Bitte die vollständige Adresse der Suite angeben, zum Beispiel ' . $adresse);
            }
            $tabellen = kbsVorhandeneTabellen(kbsDbVerbinden($db));
            if (!kbsDatenbankFrei($tabellen, $zustand, $db['host'], $db['name'])) {
                throw new RuntimeException("In dieser Datenbank liegen schon Tabellen der Suite. Die Installation richtet nur leere Umgebungen ein und löscht nichts.\nGefunden: "
                    . implode(', ', array_slice($tabellen, 0, 8)) . (count($tabellen) > 8 ? ' …' : ''));
            }
            // Erst nach bestandener Prüfung merken: sonst gälte ein zweiter Versuch als „eigener Lauf“.
            kbsMerken($ordner, ['db_host' => $db['host'], 'db_name' => $db['name'], 'adresse' => $url]);
            kbsKonfigErgaenzen($ordner, ['DB_HOST' => $db['host'], 'DB_NAME' => $db['name'], 'DB_USER' => $db['user'], 'DB_PASS' => $db['pass'],
                'DB_SSL' => $db['ssl'], 'BASIS_URL' => $basis, 'OEFFENTLICHE_URL' => $url]);
            kbsMerken($ordner, ['datenbank' => true]);
            return null;
        } catch (PDOException $e) {
            $meldung = 'Keine Verbindung zur Datenbank: ' . $e->getMessage();
        } catch (RuntimeException $e) {
            $meldung = $e->getMessage();
        }
    }
    return ($meldung !== '' ? '<div class="fehler" role="alert">' . nl2br(kbsH($meldung)) . '</div>' : '')
        . '<p>Lege die Datenbank vorher beim Anbieter an. Sie muss noch keine Tabellen der Suite enthalten; fremde Tabellen bleiben unberührt.</p>'
        . kbsSchrittFormular('datenbank', $code,
            kbsFeld('db_host', 'Datenbankserver', $db['host'], 'text', 'required') . kbsFeld('db_name', 'Name der Datenbank', $db['name'], 'text', 'required')
            . kbsFeld('db_user', 'Benutzer', $db['user'], 'text', 'required autocomplete="off"') . kbsFeld('db_pass', 'Passwort', '', 'password', 'autocomplete="new-password"')
            . kbsHaken('db_ssl', 'Verbindung mit TLS verschlüsseln', $db['ssl'])
            . kbsFeld('adresse', 'Adresse der Suite', kbsPost('adresse', $adresse), 'url', 'required', 'Aus dieser Adresse entstehen die Links in den E-Mails.'),
            'Verbindung prüfen und speichern');
}

function kbsSchrittBetreiber(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $org = [];
    foreach (['name', 'rechtsform', 'strasse', 'plz', 'ort', 'email', 'telefon', 'ust_id', 'steuernummer', 'iban', 'bic', 'bank', 'fibu_modus'] as $feld) {
        $org[$feld] = kbsPost($feld, $feld === 'fibu_modus' ? 'euer' : '');
    }
    $org['thema'] = 'hanse';
    $frueher = (array)($zustand['org'] ?? []);
    $konfig = kbsKonfigLesen($ordner . '/config.server.php');
    if (!$abgeschickt && $frueher !== []) {
        $org = array_merge($org, array_intersect_key($frueher, $org));
    }
    $vorbelegt = function (string $feld, string $name) use ($konfig, $abgeschickt) {
        return $abgeschickt ? kbsPost($feld) : (string)($konfig[$name] ?? '');
    };
    // Die Konten der Buchführung sind nach dem Anlegen eingerichtet; ein Wechsel geschieht dann in der Suite.
    $fest = empty($zustand['konten']['org_id']) ? '' : (string)($frueher['fibu_modus'] ?? 'euer');
    $meldung = '';
    if ($abgeschickt) {
        try {
            $werte = Organisationen::pruefen($org);
            $werte['fibu_modus'] = ($fest !== '' ? $fest : $org['fibu_modus']) === 'doppik' ? 'doppik' : 'euer';
            $website = kbsPost('webseite');
            if ($website !== '' && !filter_var($website, FILTER_VALIDATE_URL)) {
                throw new EingabeFehler('Die Adresse der Webseite ist ungültig (mit https:// angeben).');
            }
            $unterschrift = kbsUnterschriftSpeichern($ordner);
            kbsKonfigErgaenzen($ordner, [
                'RECHNUNG_BETREIBER' => ['name' => $werte['name'], 'strasse' => $werte['strasse'], 'plz_ort' => trim($werte['plz'] . ' ' . $werte['ort']),
                    'email' => $werte['email'], 'steuernummer' => $werte['steuernummer'], 'ust_id' => $werte['ust_id'],
                    'kontoinhaber' => $werte['iban'] !== '' ? $werte['name'] : '', 'iban' => $werte['iban'], 'bic' => $werte['bic'], 'bank' => $werte['bank']],
                'SUPPORT_TELEFON' => kbsPost('support_telefon'), 'WEBSEITE_URL' => $website,
                'AVV_UNTERSCHRIFT' => $unterschrift, 'AVV_UNTERSCHRIEBEN_AM' => $unterschrift !== '' ? date('d.m.Y') : '',
            ]);
            kbsMerken($ordner, ['betreiber' => true, 'org' => $werte]);
            return null;
        } catch (EingabeFehler $e) {
            $meldung = $e->getMessage();
        }
    }
    $felder = '<fieldset><legend>Deine Organisation</legend>';
    foreach (Organisationen::FELDER as $feld => $angaben) {
        if (!array_key_exists($feld, $org)) {
            continue;
        }
        if ($feld === 'rechtsform') {
            $felder .= kbsAuswahl('rechtsform', 'Rechtsform', array_merge(['' => 'Bitte wählen'], array_combine(Organisationen::RECHTSFORMEN, Organisationen::RECHTSFORMEN)), $org['rechtsform']);
        } else {
            $felder .= kbsFeld($feld, $angaben[0] . ($angaben[2] ? '' : ' (freiwillig)'), $org[$feld], $feld === 'email' ? 'email' : 'text', 'maxlength="' . $angaben[1] . '"' . ($angaben[2] ? ' required' : ''));
        }
    }
    $arten = ['euer' => 'Einnahmen-Überschuss-Rechnung', 'doppik' => 'Doppelte Buchführung'];
    $felder .= ($fest === '' ? kbsAuswahl('fibu_modus', 'Buchführung', $arten, $org['fibu_modus'])
            : '<p>Buchführung: ' . kbsH($arten[$fest] ?? $fest) . '. Die Konten sind schon eingerichtet; ändern lässt sich das in der Suite.</p>') . '</fieldset>'
        . '<fieldset><legend>Für deine Kunden sichtbar</legend>'
        . kbsFeld('support_telefon', 'Support-Telefon (freiwillig)', $vorbelegt('support_telefon', 'SUPPORT_TELEFON'), 'tel')
        . kbsFeld('webseite', 'Webseite zur Suite (freiwillig)', $vorbelegt('webseite', 'WEBSEITE_URL'), 'url', '', 'Ziel des Logos auf der Anmeldeseite.')
        . kbsFeld('unterschrift', 'Unterschrift für die AVV als PNG (freiwillig)', '', 'file', 'accept="image/png"', 'Ohne Bild bleibt die Unterschriftszeile leer.')
        . '</fieldset>';
    return ($meldung !== '' ? '<div class="fehler" role="alert">' . kbsH($meldung) . '</div>' : '')
        . '<p>Diese Angaben erscheinen in AGB, AVV und auf deinen Rechnungen an Kunden.</p>'
        . kbsSchrittFormular('betreiber', $code, $felder, 'Angaben speichern', '', true);
}

/** Schon beim Hochladen so einlesen wie später für die AVV: sonst scheitert erst der Aufbau. */
function kbsUnterschriftPruefen(string $pfad)
{
    try {
        (new MinimalPdf())->bild($pfad, 0, 0, 10, 10);
    } catch (Throwable $e) {
        throw new EingabeFehler('Dieses PNG lässt sich nicht in die PDF übernehmen. Bitte ein PNG mit 8 Bit ohne Interlacing speichern.');
    }
}

/** @return string Pfad des gespeicherten Unterschriftsbilds relativ zum Ordner, '' ohne Upload */
function kbsUnterschriftSpeichern(string $ordner): string
{
    $f = $_FILES['unterschrift'] ?? null;
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return is_file($ordner . '/lib/signatur/betreiber.png') ? 'lib/signatur/betreiber.png' : '';
    }
    $info = ($f['error'] === UPLOAD_ERR_OK && $f['size'] <= 1048576) ? @getimagesize($f['tmp_name']) : false;
    if ($info === false || $info[2] !== IMAGETYPE_PNG) {
        throw new EingabeFehler('Die Unterschrift muss ein PNG-Bild bis 1 MB sein.');
    }
    kbsUnterschriftPruefen($f['tmp_name']);
    if (!is_dir($ordner . '/lib/signatur') && !mkdir($ordner . '/lib/signatur', 0775, true)) {
        throw new RuntimeException('Der Ordner für die Unterschrift lässt sich nicht anlegen.');
    }
    if (!move_uploaded_file($f['tmp_name'], $ordner . '/lib/signatur/betreiber.png')) {
        throw new RuntimeException('Die Unterschrift lässt sich nicht speichern.');
    }
    return 'lib/signatur/betreiber.png';
}

function kbsSchrittMail(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $k = kbsKonfigLesen($ordner . '/config.server.php');
    $email = (string)($k['RECHNUNG_BETREIBER']['email'] ?? '');
    $meldung = '';
    $ok = '';
    $aktion = $abgeschickt ? kbsPost('aktion') : '';
    if ($aktion === 'speichern') {
        $neu = ['MAIL_MODUS' => kbsPost('modus') === 'smtp' ? 'smtp' : 'mail', 'SMTP_HOST' => kbsPost('smtp_host'), 'SMTP_PORT' => (int)kbsPost('smtp_port', '587'),
            'SMTP_SICHERHEIT' => kbsPost('sicherheit') === 'ssl' ? 'ssl' : 'tls', 'SMTP_USER' => kbsPost('smtp_user'), 'SMTP_ABSENDER_NAME' => kbsPost('absender_name', 'KI Business Suite')];
        $pass = is_string($_POST['smtp_pass'] ?? null) ? $_POST['smtp_pass'] : '';
        if ($pass !== '') {
            $neu['SMTP_PASS'] = $pass;
        }
        foreach (['SMTP_ABSENDER', 'MAIL_ABSENDER_NOREPLY', 'SUPPORT_AN', 'FREIGABE_AN', 'AENDERUNG_AN'] as $name) {
            $neu[$name] = kbsPost(strtolower($name));
        }
        $falsch = kbsAdresseFehler($neu);
        if ($falsch !== '') {
            $meldung = 'Bitte eine gültige E-Mail-Adresse angeben bei: ' . KBS_ADRESSEN[$falsch];
        } elseif ($neu['MAIL_MODUS'] === 'smtp' && $neu['SMTP_HOST'] === '') {
            $meldung = 'Für SMTP bitte den Server angeben.';
        } else {
            kbsKonfigErgaenzen($ordner, $neu);
            kbsMerken($ordner, ['mail_gespeichert' => true]);
            return '<p>Die Angaben sind gespeichert.</p>' . kbsSchrittFormular('mail', $code, '', 'Testmail an ' . $email . ' senden', 'testen');
        }
    } elseif ($aktion === 'testen') {
        try {
            Mail::senden($email, '', ['betreff' => 'Testmail der KI Business Suite', 'anrede' => 'Hallo,',
                'text' => 'Diese Testmail kommt aus der Installation. Der Mailversand funktioniert.', 'gruss' => 'Viele Grüße', 'absender' => 'KI Business Suite']);
            $ok = 'Die Testmail ist unterwegs an ' . $email . '. Schau auch in den Spam-Ordner.';
        } catch (Throwable $e) {
            $meldung = 'Die Testmail ließ sich nicht senden: ' . $e->getMessage();
        }
    } elseif ($aktion === 'fertig') {
        if (!empty($_POST['bestaetigt'])) {
            kbsMerken($ordner, ['mail' => true]);
            return null;
        }
        $meldung = 'Bitte setze das Häkchen: Entweder ist die Testmail angekommen, oder du richtest den Versand später ein.';
    }
    $gespeichert = !empty($zustand['mail_gespeichert']) || $ok !== '';
    $w = function (string $name, string $sonst = '') use ($k) {
        $post = kbsPost(strtolower($name), "\0");
        if ($post !== "\0") {
            return $post;
        }
        return (string)($k[$name] ?? '') !== '' ? (string)$k[$name] : $sonst;
    };
    $felder = '<fieldset><legend>Versand</legend>'
        . kbsAuswahl('modus', 'Wie wird gesendet?', ['mail' => 'Über den Webspace (PHP mail)', 'smtp' => 'Über einen SMTP-Server'], kbsPost('modus', (string)($k['MAIL_MODUS'] ?? 'mail')))
        . kbsFeld('smtp_host', 'SMTP-Server (nur bei SMTP)', $w('SMTP_HOST'))
        . kbsFeld('smtp_port', 'Port', $w('SMTP_PORT', '587'), 'number', 'min="1" max="65535"')
        . kbsAuswahl('sicherheit', 'Verschlüsselung', ['tls' => 'STARTTLS (meist Port 587)', 'ssl' => 'SSL/TLS (meist Port 465)'], kbsPost('sicherheit', (string)($k['SMTP_SICHERHEIT'] ?? 'tls')))
        . kbsFeld('smtp_user', 'SMTP-Benutzer', $w('SMTP_USER'), 'text', 'autocomplete="off"')
        . kbsFeld('smtp_pass', 'SMTP-Passwort', '', 'password', 'autocomplete="new-password"', !empty($k['SMTP_PASS']) ? 'Gespeichert. Leer lassen, um es zu behalten.' : '')
        . kbsFeld('absender_name', 'Absendername', $w('SMTP_ABSENDER_NAME', 'KI Business Suite'))
        . '</fieldset><fieldset><legend>Adressen</legend>';
    foreach (KBS_ADRESSEN as $name => $label) {
        $felder .= kbsFeld(strtolower($name), $label, $w($name, $email), 'email', 'required');
    }
    $html = ($meldung !== '' ? '<div class="fehler" role="alert">' . kbsH($meldung) . '</div>' : '') . ($ok !== '' ? '<div class="erfolg" role="status">' . kbsH($ok) . '</div>' : '');
    if ($gespeichert) {
        $html .= kbsSchrittFormular('mail', $code, '', ($ok !== '' ? 'Testmail noch einmal senden' : 'Testmail an ' . $email . ' senden'), 'testen')
            . kbsSchrittFormular('mail', $code, kbsHaken('bestaetigt', 'Die Testmail ist angekommen, oder ich richte den Versand später in config.server.php ein. Ohne Versand kommen keine Freigabe- und Passwort-Mails an.'), 'Weiter', 'fertig')
            . '<h2>Angaben ändern</h2>';
    }
    return $html . kbsSchrittFormular('mail', $code, $felder . '</fieldset>', 'Angaben speichern', 'speichern');
}

function kbsSchrittSchluessel(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $k = kbsKonfigLesen($ordner . '/config.server.php');
    $schluessel = (string)($k['DATEN_SCHLUESSEL'] ?? '');
    if (strlen($schluessel) !== 64) {
        throw new RuntimeException('Die Konfiguration enthält keinen Datenschlüssel.');
    }
    $meldung = '';
    if ($abgeschickt) {
        if (!empty($_POST['gesichert'])) {
            kbsMerken($ordner, ['schluessel' => true]);
            return null;
        }
        $meldung = 'Bitte sichere den Schlüssel und bestätige das mit dem Häkchen.';
    }
    // Als data:-Verweis: Herunterladen ohne weitere Anfrage und ohne JavaScript
    $datei = "DATEN_SCHLUESSEL der KI Business Suite\nAdresse: " . (string)($k['OEFFENTLICHE_URL'] ?? '') . "\n\n" . $schluessel . "\n";
    return ($meldung !== '' ? '<div class="fehler" role="alert">' . kbsH($meldung) . '</div>' : '')
        . '<p>Alle Daten der Organisationen werden mit diesem Schlüssel verschlüsselt. <strong>Geht er verloren, sind die Daten verloren.</strong> Bewahre ihn getrennt von der Datenbank auf, zum Beispiel in einem Passwortmanager.</p>'
        . '<p><code class="schluessel">' . kbsH($schluessel) . '</code></p>'
        . '<p><a class="zweit" download="kbs-datenschluessel.txt" href="data:text/plain;base64,' . base64_encode($datei) . '">Als Textdatei herunterladen</a></p>'
        . kbsSchrittFormular('schluessel', $code, kbsHaken('gesichert', 'Ich habe den Schlüssel sicher aufbewahrt.'), 'Weiter');
}

function kbsSchrittAufbauen(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $org = (array)($zustand['org'] ?? []);
    $meldung = '';
    if ($abgeschickt) {
        $pw = function (string $name): string {
            return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
        };
        try {
            if ($pw('admin_passwort') !== $pw('admin_passwort2')) {
                throw new EingabeFehler('Die beiden Passwörter des Plattform-Administrators stimmen nicht überein.');
            }
            kbsZeit(300);
            $konten = kbsKontenAnlegen(Db::get(),
                ['benutzername' => kbsPost('admin_benutzer'), 'name' => kbsPost('admin_name'), 'passwort' => $pw('admin_passwort')],
                $org,
                ['benutzername' => kbsPost('chef_benutzer'), 'name' => kbsPost('chef_name'), 'email' => kbsPost('chef_email'), 'passwort' => $pw('chef_passwort'), 'passwort2' => $pw('chef_passwort2')],
                (array)($zustand['konten'] ?? []),
                function (array $konten) use ($ordner) {
                    kbsMerken($ordner, ['konten' => $konten]);
                });
            kbsKonfigErgaenzen($ordner, ['KBS_EIGENE_ORG' => $konten['kennung']]);
            foreach ([Agb::DATEI => Agb::pdf(), Avv::DATEI => Avv::pdf()] as $datei => $inhalt) {
                kbsDateiSchreiben($ordner . '/' . $datei, $inhalt);
            }
            kbsMerken($ordner, ['aufgebaut' => true, 'kennung' => $konten['kennung']]);
            return null;
        } catch (EingabeFehler $e) {
            $meldung = $e->getMessage();
        }
    }
    $felder = '<fieldset><legend>Plattform-Administrator</legend><p>Verwaltet die ganze Umgebung: Organisationen freigeben, Preise, Abrechnung.</p>'
        . kbsFeld('admin_name', 'Name', kbsPost('admin_name'), 'text', 'required maxlength="120"')
        . kbsFeld('admin_benutzer', 'Benutzername', kbsPost('admin_benutzer', 'plattform'), 'text', 'required autocomplete="off"')
        . kbsFeld('admin_passwort', 'Passwort', '', 'password', 'required autocomplete="new-password"', 'Mindestens 10 Zeichen, mit Buchstaben und einer Ziffer oder einem Sonderzeichen.')
        . kbsFeld('admin_passwort2', 'Passwort wiederholen', '', 'password', 'required autocomplete="new-password"')
        . '</fieldset><fieldset><legend>Dein Zugang in ' . kbsH($org['name'] ?? '') . '</legend>'
        . kbsFeld('chef_name', 'Name', kbsPost('chef_name'), 'text', 'required maxlength="120"')
        . kbsFeld('chef_email', 'Persönliche E-Mail', kbsPost('chef_email', (string)($org['email'] ?? '')), 'email', 'required')
        . kbsFeld('chef_benutzer', 'Benutzername (ein anderer als oben)', kbsPost('chef_benutzer'), 'text', 'required autocomplete="off"')
        . kbsFeld('chef_passwort', 'Passwort', '', 'password', 'required autocomplete="new-password"')
        . kbsFeld('chef_passwort2', 'Passwort wiederholen', '', 'password', 'required autocomplete="new-password"') . '</fieldset>';
    return ($meldung !== '' ? '<div class="fehler" role="alert">' . kbsH($meldung) . '</div>' : '')
        . '<p>Jetzt entstehen die Tabellen, beide Zugänge und die PDF-Dateien von AGB und AVV.</p>'
        . kbsSchrittFormular('aufbauen', $code, $felder, 'Umgebung aufbauen');
}

function kbsSchrittStimme(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $meldung = '';
    if ($abgeschickt) {
        if (kbsPost('aktion') === 'laden' && !empty($_POST['stimme'])) {
            kbsZeit(600);
            $meldung = kbsStimmeInstallieren(KBS_STIMME_URL, KBS_STIMME_SHA256, $ordner);
        }
        if ($meldung === '') {
            kbsMerken($ordner, ['stimme' => true]);
            return null;
        }
    }
    return ($meldung !== '' ? '<div class="fehler" role="alert">' . kbsH($meldung) . '</div>' : '')
        . '<p>Der KI-Assistent kann Antworten vorlesen. Die Stimme läuft im Browser der Benutzer und wird einmalig von GitHub geladen (rund 70 MB). Ohne sie nutzt der Browser seine eigene Stimme.</p>'
        . kbsSchrittFormular('stimme', $code, kbsHaken('stimme', 'Vorlese-Stimme installieren', true), 'Weiter', 'laden')
        . ($meldung !== '' ? kbsSchrittFormular('stimme', $code, '', 'Ohne Stimme weiter', 'ohne') : '');
}

/** HTTP-Status einer Adresse, 0 wenn sich der Server nicht selbst erreicht. */
function kbsStatus(string $url): int
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false]);
    curl_exec($c);
    $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return $status;
}

function kbsSchrittAbschluss(string $ordner, array $zustand, string $code, bool $abgeschickt)
{
    $k = kbsKonfigLesen($ordner . '/config.server.php');
    $adresse = rtrim((string)($k['OEFFENTLICHE_URL'] ?? ''), '/');
    $anmelden = '<p><a class="zweit" href="' . kbsH($adresse . '/anmelden.php') . '">Zur Anmeldung</a></p>'
        . '<p>Organisations-ID: <strong>' . kbsH($zustand['kennung'] ?? '') . '</strong></p>';
    if ($abgeschickt) {
        // Zuerst der Zustand: Danach ist die Seite gesperrt, auch wenn das Löschen der Dateien scheitert.
        $rest = [];
        $weg = array_merge([$ordner . '/' . KBS_ZUSTANDSDATEI], isset($zustand['zip']) ? [$ordner . '/' . basename((string)$zustand['zip'])] : [],
            glob($ordner . '/daten/pruefung-*.txt') ?: [], [$ordner . '/' . KBS_CODEDATEI, $ordner . '/installiere_kbs_neu.php']);
        foreach ($weg as $datei) {
            if (is_file($datei) && !@unlink($datei)) {
                $rest[] = basename($datei);
            }
        }
        return '<div class="erfolg" role="status">Die Installation ist abgeschlossen.</div>'
            . ($rest === [] ? '<p>Installationsseite, Code und ZIP sind gelöscht.</p>'
                : '<div class="fehler" role="alert">Bitte lösche diese Dateien selbst per FTP: ' . kbsH(implode(', ', $rest)) . '</div>')
            . $anmelden;
    }
    $vorhanden = glob($ordner . '/daten/pruefung-*.txt') ?: [];
    $probe = 'daten/' . ($vorhanden ? basename($vorhanden[0]) : 'pruefung-' . bin2hex(random_bytes(4)) . '.txt');
    if (!is_dir($ordner . '/daten')) {
        mkdir($ordner . '/daten', 0775, true);
    }
    file_put_contents($ordner . '/' . $probe, 'x');
    $pruefung = '<h2>Von außen gesperrt?</h2><ul class="pruefliste">';
    $erreichbar = kbsStatus($adresse . '/assets/css/app.css') === 200;
    foreach (['config.server.php', 'lib/Db.php', $probe] as $pfad) {
        $ergebnis = kbsSperrErgebnis(kbsStatus($adresse . '/' . $pfad), $erreichbar);
        $klasse = $ergebnis === 'gesperrt' ? 'ok' : ($ergebnis === 'offen' ? 'nein' : 'hinweis');
        $pruefung .= '<li class="' . $klasse . '"><strong>' . kbsH(ucfirst($ergebnis)) . '</strong> <a href="' . kbsH($adresse . '/' . $pfad) . '" target="_blank" rel="noopener">' . kbsH($pfad === $probe ? 'Datei in daten/' : $pfad) . '</a></li>';
    }
    $pruefung .= '</ul><p>„Offen“ heißt: Der Webserver wertet die <code>.htaccess</code> nicht aus. Nimm die Suite dann nicht in Betrieb. Bei „Nicht prüfbar“ klicke die Links an: Es muss eine Fehlerseite erscheinen.</p>';
    return $pruefung
        . '<h2>Cronjobs eintragen</h2><p>Lege beim Anbieter diese vier Cronjobs an (PHP ' . KBS_PHP_MINDESTENS . ' oder neuer). Ob das PHP-Programm dort <code>/usr/bin/php</code> heißt, bitte prüfen.</p>'
        . '<pre tabindex="0">' . kbsH(implode("\n", kbsCronZeilen($ordner))) . '</pre>'
        . '<h2>Vor dem ersten Kunden</h2><p>Prüfe AGB und AVV. Die Texte nennen Dienstleister und Bedingungen der ursprünglichen Installation; für deine bist du verantwortlich. Die Plattform-Abrechnung ist ausgeschaltet.</p>'
        . '<p>Organisations-ID für die Anmeldung: <strong>' . kbsH($zustand['kennung'] ?? '') . '</strong>. Notiere sie.</p>'
        . kbsSchrittFormular('abschluss', $code, '', 'Abschließen und Installationsseite löschen');
}

const KBS_ADRESSEN = [
    'SMTP_ABSENDER' => 'Absender der E-Mails', 'MAIL_ABSENDER_NOREPLY' => 'Absender ohne Antwort (No-Reply)', 'SUPPORT_AN' => 'Empfänger für Support-Anfragen',
    'FREIGABE_AN' => 'Empfänger für neue Registrierungen', 'AENDERUNG_AN' => 'Empfänger für Vertragsänderungen',
];

const KBS_CSS = '
@font-face{font-family:"KBS Text";font-weight:100 900;font-display:swap;src:url("assets/fonts/inter-latin-wght-normal.woff2") format("woff2")}
@font-face{font-family:"KBS Kopf";font-weight:100 900;font-display:swap;src:url("assets/fonts/fraunces-latin-wght-normal.woff2") format("woff2")}
:root{color-scheme:light;--navy:#0c184b;--blau:#085ec6;--tinte:#1f2937;--leise:#566170;--grund:#f3f6fb;--linie:#c9d3e3;--gut:#0f6b3f;--schlecht:#a4161a;--warn:#7a4d00}
*{box-sizing:border-box}
body{margin:0;background:var(--grund);color:var(--tinte);font:400 1rem/1.6 "KBS Text",system-ui,sans-serif;accent-color:var(--blau);caret-color:var(--blau)}
::selection{background:var(--blau);color:#fff}
header{background:var(--navy);color:#fff;padding:1rem 1.25rem;display:flex;gap:1rem;flex-wrap:wrap;justify-content:space-between}
header p{margin:0;font-weight:600}
header p+p{font-weight:400;color:#c5cee0}
.rahmen{max-width:66rem;margin:0 auto;padding:2rem 1.25rem 4rem;display:grid;gap:2.5rem;grid-template-columns:15rem minmax(0,1fr)}
.rahmen.schmal{grid-template-columns:minmax(0,40rem);justify-content:center}
nav ol{list-style:none;margin:0;padding:0;position:sticky;top:1.5rem}
nav li{display:flex;gap:.75rem;align-items:center;padding:.4rem 0;color:var(--leise)}
.zahl{flex:none;width:1.75rem;height:1.75rem;border-radius:50%;border:1px solid var(--linie);display:grid;place-items:center;font-size:.875rem;font-variant-numeric:tabular-nums;background:#fff}
li.fertig .zahl{background:#dbe7f8;border-color:#dbe7f8;color:var(--navy)}
li.jetzt{color:var(--navy);font-weight:600}
li.jetzt .zahl{background:var(--navy);border-color:var(--navy);color:#fff}
.stand{display:none;margin:0;color:var(--leise)}
.nur-vorlesen{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
main{background:#fff;border:1px solid var(--linie);border-radius:14px;padding:2rem;min-width:0;overflow-wrap:break-word}
h1,h2,legend{font-family:"KBS Kopf",Georgia,serif;color:var(--navy);text-wrap:balance;line-height:1.25}
h1{font-size:1.875rem;margin:0 0 1rem}
h2{font-size:1.25rem;margin:2.5rem 0 .5rem}
p,li{max-width:62ch;text-wrap:pretty}
fieldset{border:0;border-top:1px solid var(--linie);margin:2rem 0 0;padding:0;min-width:0}
legend{font-size:1.2rem;padding:1.25rem .5rem 0 0;margin-bottom:.25rem;float:left;width:100%}
legend+*{clear:both}
.feld{margin:1rem 0;display:grid;gap:.25rem;max-width:30rem}
label{font-weight:600}
.hilfe{font-size:.9375rem;color:var(--leise)}
input:not([type=checkbox]),select{font:inherit;color:inherit;width:100%;min-height:2.75rem;padding:.5rem .75rem;border:1px solid #8493ab;border-radius:8px;background:#fff}
input[type=file]{padding:.35rem}
.haken{display:flex;gap:.75rem;align-items:flex-start;max-width:40rem}
.haken input{width:1.25rem;height:1.25rem;margin:.2rem 0 0;flex:none}
.haken label{font-weight:400}
button,.zweit{font:inherit;font-weight:600;display:inline-block;min-height:2.75rem;padding:.6rem 1.25rem;border-radius:8px;cursor:pointer;text-decoration:none}
button{background:var(--blau);color:#fff;border:1px solid var(--blau)}
button:hover{background:var(--navy);border-color:var(--navy)}
button:active{transform:translateY(1px)}
.zweit{background:#fff;color:var(--blau);border:1px solid var(--blau)}
.zweit:hover{background:#e8f0fc;color:var(--blau)}
button.zweit:hover{border-color:var(--blau)}
.zurueck{display:flex;flex-wrap:wrap;gap:.75rem;margin-top:2.5rem;padding-top:1.5rem;border-top:1px solid var(--linie)}
.zurueck form{margin:0}
a{color:var(--blau);text-underline-offset:.18em}
:focus-visible{outline:3px solid var(--blau);outline-offset:2px}
code,pre{font-family:ui-monospace,Consolas,monospace;font-size:.9375rem}
pre{background:var(--navy);color:#fff;padding:1rem;border-radius:8px;overflow-x:auto;line-height:1.8}
.schluessel{display:block;padding:.75rem 1rem;background:var(--grund);border:1px solid var(--linie);border-radius:8px;overflow-wrap:anywhere}
.fehler,.erfolg{padding:.75rem 1rem;border-radius:8px;border:1px solid;margin:0 0 1.25rem}
.fehler{color:var(--schlecht);border-color:#e3a6a8;background:#fdf1f1}
.erfolg{color:var(--gut);border-color:#9fd1b7;background:#eef8f2}
.pruefliste{list-style:none;padding:0}
.pruefliste li{padding:.4rem 0;border-bottom:1px solid #e5eaf3;display:grid;grid-template-columns:6.5rem minmax(0,1fr);gap:.75rem;overflow-wrap:anywhere}
.ok strong{color:var(--gut)}
.nein strong{color:var(--schlecht)}
.hinweis strong{color:var(--warn)}
@media (max-width:760px){.rahmen{grid-template-columns:minmax(0,1fr);gap:1rem;padding:1rem .75rem 3rem}nav ol li{display:none}nav ol li.jetzt{display:flex}nav ol{position:static}.stand{display:block}main{padding:1.25rem}h1{font-size:1.5rem}}
';

if (!defined('KBS_INSTALLER_TEST')) {
    kbsAblauf();
}
