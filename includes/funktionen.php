<?php
declare(strict_types=1);

function e(?string $text): string
{
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Basis-URL der App ohne Schrägstrich am Ende ('' oder '/ki-business-suite'). */
function basisUrl(): string
{
    static $basis = null;
    if ($basis !== null) {
        return $basis;
    }
    if (BASIS_URL !== null) {
        return $basis = rtrim((string)BASIS_URL, '/');
    }
    $wurzel = str_replace('\\', '/', (string)realpath(KBS_WURZEL));
    $doc = str_replace('\\', '/', (string)realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $basis = ($doc !== '' && str_starts_with($wurzel, $doc)) ? rtrim(substr($wurzel, strlen($doc)), '/') : '';
    return $basis;
}

function url(string $pfad = '/', array $parameter = []): string
{
    $u = basisUrl() . '/' . ltrim($pfad, '/');
    return $parameter === [] ? $u : $u . '?' . http_build_query($parameter);
}

/**
 * Vollständige Adresse für Links in E-Mails. Nimmt OEFFENTLICHE_URL aus der Konfiguration; den Host-Kopf der
 * Anfrage nur lokal (sonst könnte ein gefälschter Host-Kopf Links mit dem Freigabe-Schlüssel umleiten).
 */
function absoluteUrl(string $pfad = '/', array $parameter = []): string
{
    if (defined('OEFFENTLICHE_URL') && (string)OEFFENTLICHE_URL !== '') {
        $u = rtrim((string)OEFFENTLICHE_URL, '/') . '/' . ltrim($pfad, '/');
        return $parameter === [] ? $u : $u . '?' . http_build_query($parameter);
    }
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $herkunft = preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host) === 1 ? 'http://' . $host : 'https://hsc-sa.de';
    return $herkunft . url($pfad, $parameter);
}

/**
 * Läuft gerade eine Neuinstallation (installiere_kbs_neu.php)? Dann ist außer der Installationsseite nichts erreichbar:
 * Sonst könnte sich ein Fremder registrieren, bevor die Organisation des Betreibers angelegt ist.
 */
function installationLaeuft(string $wurzel, string $skript): bool
{
    return is_file($wurzel . '/kbs-installation-zustand.php') && basename($skript) !== 'installiere_kbs_neu.php';
}

/** Anrede in Meldungen an den Betreiber; der Vorname nur in der ursprünglichen Installation (ohne RECHNUNG_BETREIBER). */
function betreiberAnrede(): string
{
    return defined('RECHNUNG_BETREIBER') ? 'Hallo,' : 'Hallo Herrmann,';
}

/** Webseite zur Suite (Link am Logo der Anmeldeseite); '' = kein Link. */
function webseiteUrl(): string
{
    return defined('WEBSEITE_URL') ? (string)WEBSEITE_URL : 'https://hsc-sa.de/kbs-webseite/';
}

function asset(string $pfad): string
{
    $datei = KBS_WURZEL . '/assets/' . ltrim($pfad, '/');
    $v = is_file($datei) ? (string)filemtime($datei) : '1';
    return url('assets/' . ltrim($pfad, '/')) . '?v=' . $v;
}

function istHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function sicherheitsKoepfe(): void
{
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self' 'wasm-unsafe-eval'; connect-src 'self'; font-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'; object-src 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), geolocation=(), microphone=(self)');
    if (istHttps()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function sitzungStarten(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('kbs_sitzung');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => (basisUrl() === '' ? '/' : basisUrl() . '/'),
        'secure' => istHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string)Auth::LEERLAUF_SEKUNDEN);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function csrfToken(): string
{
    return (string)($_SESSION['csrf'] ?? '');
}

function csrfFeld(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrfToken()) . '">';
}

function csrfPruefen(): void
{
    $token = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (csrfToken() === '' || !hash_equals(csrfToken(), $token)) {
        http_response_code(400);
        exit('Das Formular ist abgelaufen. Bitte lade die Seite neu und versuche es noch einmal.');
    }
}

function istPost(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function umleiten(string $pfad, array $parameter = [], string $anker = ''): never
{
    header('Location: ' . url($pfad, $parameter) . ($anker !== '' ? '#' . rawurlencode($anker) : ''), true, 303);
    exit;
}

function flash(string $text, string $art = 'ok'): void
{
    $_SESSION['flash'][] = ['text' => $text, 'art' => $art];
}

function flashHolen(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function db(): PDO
{
    return Db::get();
}

/** Angemeldeter Benutzer und Organisation; sonst Umleitung zur Anmeldung. */
function anmeldungPflicht(): array
{
    static $ich = null;
    if ($ich !== null) {
        return $ich;
    }
    $b = (new Auth(db()))->aktuell();
    if ($b === null) {
        umleiten(!empty($_SESSION['plattform_admin_id']) ? 'plattform/index.php' : 'anmelden.php');
    }
    $org = (new Organisationen(db()))->nachId((int)$b['org_id']);
    if ($org === null) {
        Auth::abmelden();
        umleiten('anmelden.php');
    }
    if (Datensicherung::gesperrtFuer((int)$org['id'], (int)$b['id'])) {
        http_response_code(503);
        header('Retry-After: 60');
        header('Content-Type: text/plain; charset=utf-8');
        exit('Gerade wird eine Datensicherung eurer Organisation zurückgespielt. Bitte lade die Seite in einer Minute neu.');
    }
    // Mit dem Erstpasswort aus der Willkommensmail angemeldet: erst ein eigenes Passwort festlegen.
    if ((int)($b['passwort_wechseln'] ?? 0) === 1 && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'passwort-festlegen.php') {
        umleiten('passwort-festlegen.php');
    }
    // App-Rechte des Benutzers (Mitglieder können einzelne Apps gesperrt haben) fließen in Apps::an() ein.
    return $ich = ['benutzer' => $b, 'org' => Apps::mitBenutzer($org, $b), 'org_id' => (int)$org['id'], 'benutzer_id' => (int)$b['id']];
}

/** Angemeldeter Plattform-Administrator (Betreiber der Suite); sonst Umleitung zur Anmeldung. */
function plattformAdminPflicht(): array
{
    static $admin = null;
    if ($admin !== null) {
        return $admin;
    }
    $admin = (new Auth(db()))->plattformAdmin();
    if ($admin === null) {
        umleiten('anmelden.php');
    }
    return $admin;
}

function adminPflicht(): array
{
    $ich = anmeldungPflicht();
    if ($ich['benutzer']['rolle'] !== 'admin') {
        http_response_code(403);
        exit('Diese Seite ist nur für Administratoren.');
    }
    return $ich;
}

function geld(int $cent, bool $euro = true): string
{
    return Geld::format($cent, $euro);
}

function geldDb(string|int|float|null $wert, bool $euro = true): string
{
    return Geld::format(Geld::ausDb($wert), $euro);
}

function datumDe(?string $datum): string
{
    if ($datum === null || $datum === '') {
        return '';
    }
    $t = strtotime($datum);
    return $t === false ? '' : date('d.m.Y', $t);
}

/** Prüft ein Datum aus einem Formular (JJJJ-MM-TT) und gibt es zurück, leer → null. */
function datumEingabe(?string $wert, string $bezeichnung = 'Datum', bool $pflicht = false): ?string
{
    $wert = trim((string)$wert);
    if ($wert === '') {
        if ($pflicht) {
            throw new EingabeFehler("Bitte „{$bezeichnung}“ angeben.");
        }
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $wert);
    if ($d === false || $d->format('Y-m-d') !== $wert) {
        throw new EingabeFehler("„{$bezeichnung}“ ist kein gültiges Datum.");
    }
    return $wert;
}

function klientIp(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** Gekürzter Text mit Auslassungszeichen. */
function kurz(?string $text, int $laenge = 80): string
{
    $text = (string)$text;
    return mb_strlen($text) > $laenge ? mb_substr($text, 0, $laenge - 1) . '…' : $text;
}

/** Hilfsfunktion für <option>-Listen. */
function optionen(array $werte, string|int|null $gewaehlt): string
{
    $html = '';
    foreach ($werte as $wert => $text) {
        $sel = (string)$wert === (string)$gewaehlt ? ' selected' : '';
        $html .= '<option value="' . e((string)$wert) . '"' . $sel . '>' . e((string)$text) . '</option>';
    }
    return $html;
}

/**
 * Hauptmenü der Kopfzeile: Übersicht, Kontakte, Gruppen mit Pull-Down (Finanzen, Vertrieb, Arbeit, Vereinsverwaltung) und KI-Assistent.
 * Jeder Eintrag: ['schluessel', 'Text', Pfad oder null, Einträge [[Text, Pfad, App, Seite], …]]. Nur Apps, die der Benutzer
 * nutzen darf (appAn); Gruppen ohne Einträge entfallen. Bilanz und GuV gibt es nur in der doppelten Buchführung;
 * die EÜR-Auswertung ist kein eigener Menüeintrag, sondern in der FIBU über „EÜR“ erreichbar. Mit gebuchtem Paket Vereinsverwaltung ersetzt dessen Pull-Down
 * die Gruppen Finanzen, Vertrieb und Arbeit.
 * Workflows gibt es in beiden Paketen.
 */
function menue(): array
{
    $aus = [];
    foreach (menueGruppen(anmeldungPflicht()['org']) as [$schluessel, $text, $pfad, $eintraege]) {
        if ($pfad !== null) {
            // Workflows (eigener Menüpunkt neben dem KI-Assistenten): mit CRM und Rechnungen (fester Workflow), für Administratoren (Definitionen)
            // und für Benutzer mit einer App, zu der eigene Workflows gehören können
            if ($schluessel === 'workflows' ? workflowsMenueSichtbar() : appAn($schluessel)) {
                $aus[] = [$schluessel, $text, $pfad, []];
            }
            continue;
        }
        $eintraege = array_values(array_filter($eintraege, fn($e) => $e[1] === null || appAn($e[2])));
        // Überweisungen bearbeiten nur Administratoren
        if ((anmeldungPflicht()['benutzer']['rolle'] ?? '') !== 'admin') {
            $eintraege = array_values(array_filter($eintraege, fn($e) => $e[1] !== 'eingangsrechnungen/ueberweisungen.php'));
        }
        // Überschriften (Pfad null) nur behalten, wenn danach noch ein Eintrag folgt
        foreach ($eintraege as $i => $e) {
            if ($e[1] === null && (!isset($eintraege[$i + 1]) || $eintraege[$i + 1][1] === null)) {
                unset($eintraege[$i]);
            }
        }
        $eintraege = array_values($eintraege);
        if ($eintraege !== []) {
            $aus[] = [$schluessel, $text, null, $eintraege];
        }
    }
    return $aus;
}

/** Alle Gruppen des Hauptmenüs für die Organisation, noch ohne Prüfung der Freischaltung (siehe menue()). */
function menueGruppen(array $org): array
{
    $modus = $org['fibu_modus'] ?? null;
    $fibu = [['FIBU', 'fibu/index.php', 'fibu', 'fibu/index.php']];
    if ($modus === 'doppik') {
        $fibu[] = ['Bilanz', 'fibu/bilanz.php', 'fibu', 'fibu/bilanz.php'];
        $fibu[] = ['GuV', 'fibu/guv.php', 'fibu', 'fibu/guv.php'];
    }
    if ($modus !== null) {
        $fibu[] = ['Kassenbuch', 'fibu/kassenbuch.php', 'fibu', 'fibu/kassenbuch.php'];
    }
    $app = fn(string $schluessel, string $text) => [$text, $schluessel . '/index.php', $schluessel, null];
    $verein = Apps::hatPaket($org['paket'] ?? null, 'verein');
    if ($verein) {
        // Mit Paket Vereinsverwaltung: Pull-Down Vereinsverwaltung (FIBU mit Bilanz/GuV bei Doppik, Archiv und die
        // übrigen Vereins-Apps; Wissen und Controlling stehen in ihren eigenen Gruppen) – Finanzen, Vertrieb, Arbeit entfallen
        $vereinApps = [];
        foreach (array_diff(Apps::PAKETE['verein'][2], ['archiv', 'wissen', 'kontakte'], Apps::NUR_FREIGABE) as $a) {
            array_push($vereinApps, ...($a === 'fibu' ? [...$fibu, $app('archiv', 'Archiv')] : [$app($a, Apps::SCHALTBAR[$a][0])]));
        }
        $gruppen = [['start', 'Übersicht', 'index.php', []], ['verein', Apps::PAKETE['verein'][0], null, $vereinApps]];
    } else {
        $gruppen = [
            ['start', 'Übersicht', 'index.php', []],
            // Einkauf gehört zum Paket Finanzen und steht als Abschnitt (Überschrift ohne Link) im Pull-Down Finanzen
            ['finanzen', 'Finanzen', null, [...$fibu, $app('rechnungen', 'Rechnungen'), ['Einkauf', null, '', null], $app('lieferanten', 'Kreditoren'), $app('anfragen', 'Anfragen'), $app('ausschreibungen', 'Ausschreibungen'), $app('bestellungen', 'Bestellungen'), $app('eingangsrechnungen', 'Eingangsrechnungen'), ['Überweisungen', 'eingangsrechnungen/ueberweisungen.php', 'eingangsrechnungen', 'eingangsrechnungen/ueberweisungen.php'], $app('vertraege', 'Verträge'), $app('ausgaben', 'Ausgaben')]],
            // Gruppen nach Fachbereich: Finanzen, Vertrieb, Arbeit (agile Projekte liegen unter Projekte); Marketing ist ein eigener Eintrag
            ['vertrieb', 'Vertrieb', null, [$app('crm', 'CRM')]],
            ['marketing', 'Marketing', 'marketing/index.php', []],
            ['arbeit', 'Arbeit', null, [$app('projekte', 'Projekte'), $app('fahrtenbuch', 'Fahrtenbuch'), $app('reisekosten', 'Reisekosten'), $app('personal', 'Personal')]],
        ];
    }
    // Kontakte (Debitoren, Kreditoren, Partner) gehört zu keinem Fachbereich und steht eigenständig direkt nach der Übersicht
    $kontaktListen = [['Alle Kontakte', 'kontakte/index.php', 'kontakte', null]];
    foreach (Kontakte::LISTEN as $rolle => $name) {
        $kontaktListen[] = [$name, 'kontakte/index.php?rolle=' . $rolle, 'kontakte', null];
    }
    array_splice($gruppen, 1, 0, [['kontakte', 'Kontakte', null, $kontaktListen]]);
    // Wissen ist eine eigene Kategorie; Kategorien und Einstellungen
    // stehen als Unternavigation in der App, weil das Menü keine Rollen kennt
    $gruppen[] = ['wissen', 'Wissen', null, [$app('wissen', 'Wissensdatenbank'), ['Zu prüfen', 'wissen/pruefen.php', 'wissen', 'wissen/pruefen.php'], ...($verein ? [] : [$app('archiv', 'Archiv')])]];
    // Controlling ist eine eigene Kategorie
    $gruppen[] = ['controlling', 'Controlling', null, array_map(fn($a) => $app($a, Apps::SCHALTBAR[$a][0]), Apps::NUR_FREIGABE)];
    // Werkzeuge: kleine Hilfsmittel, die in jeder Organisation enthalten sind (Apps::IMMER)
    $gruppen[] = ['werkzeuge', 'Werkzeuge', null, [['Taschenrechner', 'werkzeuge/taschenrechner.php', 'taschenrechner', 'werkzeuge/taschenrechner.php'], ['Tabellenkalkulation', 'tabellen/index.php', 'tabellen', 'tabellen/index.php'], ['Dokumente', 'dokumente/index.php', 'dokumente', 'dokumente/index.php'], ['Notizblock', 'notizen/index.php', 'notizen', 'notizen/index.php'], ['To-Do-Liste', 'todos/index.php', 'todos', 'todos/index.php'], ['Kalender', 'kalender/index.php', 'kalender', 'kalender/index.php']]];
    $gruppen[] = ['workflows', 'Workflows', 'workflows/index.php', []];
    // Kommunikation ist immer freigeschaltet (Schlüssel „kommunikation“ für alle Einträge); Apps per MCP/API kommen unter Konnektoren dazu
    $gruppen[] = ['kommunikation', 'Kommunikation', null, [
        ['E-Mail', 'kommunikation/index.php', 'kommunikation', null],
        ['Geschäftsbrief', 'kommunikation/briefe.php', 'kommunikation', 'kommunikation/briefe.php'],
        ['Konnektoren', 'kommunikation/konnektoren.php', 'kommunikation', 'kommunikation/konnektoren.php'],
    ]];
    $gruppen[] = ['webagent', 'KI-Assistent', 'webagent/index.php', []];
    return $gruppen;
}

/** Ist ein Menüeintrag die aufgerufene Seite? Eigene Seite (Bilanz, GuV …) genau, sonst die App. */
function menueAktiv(array $eintrag, string $app): bool
{
    $seite = ltrim(substr((string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')), strlen((string)realpath(KBS_WURZEL))), '\\/');
    $seite = str_replace('\\', '/', $seite);
    // Die Listen der Kontakte teilen sich eine Seite und unterscheiden sich nur durch ?rolle=
    if ($eintrag[2] === 'kontakte') {
        $rolle = (string)($_GET['rolle'] ?? '');
        parse_str((string)parse_url((string)$eintrag[1], PHP_URL_QUERY), $ziel);
        return $app === 'kontakte' && ($ziel['rolle'] ?? '') === (isset(Kontakte::LISTEN[$rolle]) ? $rolle : '');
    }
    if ($eintrag[3] === 'kalender/index.php') {
        return in_array($seite, ['kalender/index.php', 'kalender/termin.php'], true);
    }
    if ($eintrag[3] === 'kommunikation/briefe.php') {
        return in_array($seite, ['kommunikation/briefe.php', 'kommunikation/brief.php'], true);
    }
    if ($eintrag[3] !== null && $eintrag[3] !== 'fibu/index.php') {
        return $seite === $eintrag[3];
    }
    $andere = ['eingangsrechnungen/ueberweisungen.php', 'fibu/bilanz.php', 'fibu/guv.php', 'fibu/kassenbuch.php', 'kommunikation/konnektoren.php', 'kommunikation/briefe.php', 'kommunikation/brief.php'];
    return $eintrag[2] === $app && !in_array($seite, $andere, true);
}

/** Menüpunkt „Workflows“: CRM und Rechnungen, Administrator oder eine App aus den Bereichen der eigenen Workflows. */
function workflowsMenueSichtbar(): bool
{
    if ((appAn('crm') && appAn('rechnungen')) || anmeldungPflicht()['benutzer']['rolle'] === 'admin') {
        return true;
    }
    // Posteingang-Workflows: wer ein Postfach lesen kann, braucht die Seite
    $ich = anmeldungPflicht();
    if ((new PosteingangWorkflow(db(), $ich['org_id']))->konten((int)$ich['benutzer']['id']) !== []) {
        return true;
    }
    foreach (WorkflowKatalog::AUSLOESER as $a) {
        foreach ($a['bereiche'] as $bereich) {
            if (appAn($bereich)) {
                return true;
            }
        }
    }
    // Der Bereich ist frei wählbar: auch eine App, der ein Administrator einen Workflow zugeordnet hat
    foreach ((new WorkflowDefinitionen(db(), anmeldungPflicht()['org_id']))->liste() as $d) {
        if (appAn((string)$d['bereich'])) {
            return true;
        }
    }
    return false;
}

/** Darf der angemeldete Benutzer die App nutzen (für die Organisation freigeschaltet und für ihn nicht gesperrt)? */
function appAn(string $app): bool
{
    return Apps::an(anmeldungPflicht()['org'], $app);
}

/**
 * Auslöser „Verkaufschance gewonnen“: startet die eigenen Workflows und gibt die Adresse der Kontrollansicht des
 * Rechnungs-Workflows zurück, sonst null.
 */
function workflowNachGewinn(int $chanceId): ?string
{
    $ich = anmeldungPflicht();
    try { // Eigene Workflows dürfen das CRM nie stören
        WorkflowAusloeser::ereignis(db(), $ich['org_id'], 'chance_gewonnen', $chanceId, $ich['benutzer_id']);
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Chance gewonnen) gescheitert: ' . $ex->getMessage());
    }
    return offenerRechnungsLauf($ich, $chanceId);
}

/** Adresse des noch nicht ausgeführten Rechnungs-Workflows zur Chance (eigener Workflow, sonst alter fester Lauf), sonst null. */
function offenerRechnungsLauf(array $ich, int $chanceId): ?string
{
    $l = rechnungsLaufZurChance($ich, $chanceId);
    return $l !== null && in_array($l['status'], ['zu_pruefen', 'fehler'], true) ? $l['url'] : null;
}

/** @return array{status:string,url:string}|null Rechnungs-Workflow zur Chance, soweit der Benutzer ihn sehen darf. */
function rechnungsLaufZurChance(array $ich, int $chanceId): ?array
{
    $engine = new WorkflowEngine(db(), $ich['org_id']);
    $l = $engine->rechnungsLauf($chanceId);
    if ($l !== null) {
        return $engine->sichtbar($l, $ich['org']) ? ['status' => $l['status'], 'url' => url('workflows/eigener-lauf.php', ['id' => $l['id']])] : null;
    }
    if (!Workflows::chanceGewonnenAktiv($ich['org'])) {
        return null;
    }
    $alt = (new Workflows(db(), $ich['org_id']))->laufZuBezug('chance_gewonnen', $chanceId);
    return $alt === null ? null : ['status' => (string)$alt['status'], 'url' => url('workflows/lauf.php', ['id' => $alt['id']])];
}

/** Kürzel (g, t, k, q) der Ampeln, die in $neu auf Rot stehen und in $alt (leer = neues Projekt) nicht. */
function ampelnNeuRot(array $alt, array $neu): array
{
    $kurz = ['ampel_gesamt' => 'g', 'ampel_termine' => 't', 'ampel_kosten' => 'k', 'ampel_qualitaet' => 'q'];
    return array_values(array_filter($kurz, fn($feld) => ($neu[$feld] ?? '') === 'rot' && ($alt[$feld] ?? '') !== 'rot', ARRAY_FILTER_USE_KEY));
}

/**
 * Auslöser „Projektampel auf Rot“ für eigene Workflows: je Ampel, die gegenüber $alt (Projekt vor dem Speichern, [] bei neuem Projekt) neu auf Rot steht,
 * ein Lauf; der Anlass „<g|t|k|q>:Datum“ unterscheidet Ampel und Tag. Ein Fehler darf das Speichern nie stören.
 */
function workflowNachAmpel(int $projektId, array $alt): void
{
    $ich = anmeldungPflicht();
    try {
        foreach (ampelnNeuRot($alt, (new Projekte(db(), $ich['org_id']))->nachId($projektId) ?? []) as $k) {
            WorkflowAusloeser::ereignis(db(), $ich['org_id'], 'projekt_ampel_rot', $projektId, $ich['benutzer_id'], $k . ':' . date('Y-m-d'));
        }
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Projektampel rot) gescheitert: ' . $ex->getMessage());
    }
}

/** Auslöser „Kilometerstand springt“ für eigene Workflows; ein Fehler darf das Speichern einer Fahrt nie stören. */
function workflowNachFahrt(int $fahrtId): void
{
    $ich = anmeldungPflicht();
    try {
        WorkflowAusloeser::fahrtGespeichert(db(), $ich['org_id'], $fahrtId, $ich['benutzer_id']);
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Kilometerstand springt) gescheitert: ' . $ex->getMessage());
    }
}

/** Auslöser „Integritätsprüfung fehlerhaft“ für eigene Workflows; ein Fehler darf die Prüfung des Archivs nie stören. */
function workflowNachArchivPruefung(array $ergebnis): void
{
    $ich = anmeldungPflicht();
    try {
        WorkflowAusloeser::archivGeprueft(db(), $ich['org_id'], $ergebnis, $ich['benutzer_id']);
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Integritätsprüfung fehlerhaft) gescheitert: ' . $ex->getMessage());
    }
}

/** Auslöser „Verkaufschance verloren“ für eigene Workflows; ein Fehler darf das CRM nie stören. */
function workflowNachVerlust(int $chanceId): void
{
    $ich = anmeldungPflicht();
    try {
        WorkflowAusloeser::ereignis(db(), $ich['org_id'], 'chance_verloren', $chanceId, $ich['benutzer_id']);
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Chance verloren) gescheitert: ' . $ex->getMessage());
    }
}

/** Auslöser „Antwort auf eine Kampagne erhalten“ für eigene Workflows; ein Fehler darf das Vermerken nie stören. */
function workflowNachMarketingAntwort(int $empfaengerId): void
{
    $ich = anmeldungPflicht();
    try {
        WorkflowAusloeser::ereignis(db(), $ich['org_id'], 'marketing_antwort', $empfaengerId, $ich['benutzer_id']);
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Antwort auf Kampagne) gescheitert: ' . $ex->getMessage());
    }
}

/** Marke zum Werbestatus einer Adresse (Pilot „Bestandskunden ansprechen“). */
function werbestatusBadge(string $status): string
{
    $klasse = match ($status) { 'einwilligung', 'bestandskunde', 'mutmasslich' => 'badge-plus', 'widersprochen' => 'badge-minus', default => 'badge-warn' };
    return '<span class="badge ' . $klasse . '">' . e(Werbestatus::STATUS[$status] ?? $status) . '</span>';
}

/** Auslöser „Mitarbeiter angelegt“ für eigene Workflows (Läufe nur für Administratoren); ein Fehler darf das Speichern nie stören. */
function workflowNachMitarbeiter(int $mitarbeiterId): void
{
    $ich = anmeldungPflicht();
    try {
        WorkflowAusloeser::ereignis(db(), $ich['org_id'], 'mitarbeiter_angelegt', $mitarbeiterId, $ich['benutzer_id']);
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Mitarbeiter angelegt) gescheitert: ' . $ex->getMessage());
    }
}

/** Auslöser „Bestellung freigegeben“ für eigene Workflows; ein Fehler darf die Freigabe nie stören. */
function workflowNachBestellfreigabe(int $bestellungId): void
{
    $ich = anmeldungPflicht();
    try {
        WorkflowAusloeser::ereignis(db(), $ich['org_id'], 'bestellung_freigegeben', $bestellungId, $ich['benutzer_id']);
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Bestellung freigegeben) gescheitert: ' . $ex->getMessage());
    }
}

/** Auslöser „Kundenprojekt abgeschlossen“ für eigene Workflows (nur Projektart „Kunde“ mit Kontakt); ein Fehler darf das Speichern nie stören. */
function workflowNachProjektabschluss(int $projektId): void
{
    $ich = anmeldungPflicht();
    try {
        $p = (new Projekte(db(), $ich['org_id']))->kurzinfo($projektId);
        $art = (string)db()->query('SELECT projektart FROM kbs_projekte WHERE id = ' . (int)$projektId)->fetchColumn();
        if ($p !== null && $art === 'kunde' && $p['kontakt_id'] !== null) {
            WorkflowAusloeser::ereignis(db(), $ich['org_id'], 'projekt_abgeschlossen', $projektId, $ich['benutzer_id']);
        }
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Projekt abgeschlossen) gescheitert: ' . $ex->getMessage());
    }
}

/** Auslöser „Rechnung bezahlt“ für eigene Workflows; ein Fehler darf die verbuchte Zahlung nie stören. */
function workflowNachZahlung(int $rechnungId): void
{
    $ich = anmeldungPflicht();
    try {
        WorkflowAusloeser::ereignis(db(), $ich['org_id'], 'rechnung_bezahlt', $rechnungId, $ich['benutzer_id']);
    } catch (Throwable $ex) {
        error_log('[KBS] Eigene Workflows (Rechnung bezahlt) gescheitert: ' . $ex->getMessage());
    }
}

/**
 * Sperrt Seiten abgeschalteter Apps zentral (aus bootstrap.php), auch JSON-Schnittstellen und PDFs:
 * Seiten leiten mit Hinweis zur Übersicht um, JSON-Aufrufe bekommen 403. Ohne Anmeldung entscheidet die Seite selbst.
 */
function appSperrePruefen(): void
{
    $datei = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $wurzel = realpath(KBS_WURZEL);
    if ($datei === false || $wurzel === false || !str_starts_with($datei, $wurzel . DIRECTORY_SEPARATOR)) {
        return;
    }
    $app = Apps::ausPfad(substr($datei, strlen($wurzel) + 1));
    if ($app === null) {
        return;
    }
    $b = (new Auth(db()))->aktuell();
    if ($b === null || Apps::an(Apps::mitBenutzer($b, $b), $app)) {
        return;
    }
    $name = Apps::SCHALTBAR[$app][0];
    $meldung = Apps::an($b, $app)
        ? "Die App „{$name}“ ist für dich nicht freigegeben. Bitte wende dich an den Administrator eurer Organisation."
        : (Apps::testAbgelaufen($b)
        ? 'Der kostenlose Testzeitraum ist abgelaufen; eure Daten bleiben erhalten. Unter Einstellungen → Kunde werden wählt der Administrator die Apps und die Zahlungsweise.'
        : "Die App „{$name}“ ist für eure Organisation nicht freigeschaltet.");
    $json = in_array(basename($datei), ['api.php', 'phase.php', 'status.php'], true);
    if ($json) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok' => false, 'fehler' => $meldung], JSON_UNESCAPED_UNICODE));
    }
    flash($meldung, 'fehler');
    umleiten('index.php');
}

/**
 * Rundes Profilbild eines Benutzers (Spalten id, name, profilbild) oder – ohne Bild – seine Initialen.
 * $klassen bestimmen Größe und Hintergrund der Initialen, z. B. 'size-7 bg-white/15 text-xs'.
 */
function profilbildHtml(array $benutzer, string $klassen): string
{
    if (!empty($benutzer['profilbild'])) {
        // Versionsmerkmal aus dem (zufälligen) Dateinamen: ein neues Bild hat eine neue Adresse
        $src = url('profilbild.php', ['id' => (int)$benutzer['id'], 'v' => substr((string)$benutzer['profilbild'], 0, 8)]);
        return '<img src="' . e($src) . '" alt="" class="shrink-0 rounded-full object-cover ' . e($klassen) . '">';
    }
    return '<span class="grid shrink-0 place-items-center rounded-full font-semibold ' . e($klassen) . '" aria-hidden="true">' . e(initialen((string)$benutzer['name'])) . '</span>';
}

function initialen(string $name): string
{
    $teile = preg_split('/\s+/', trim($name)) ?: [];
    $i = '';
    foreach (array_slice($teile, 0, 2) as $t) {
        $i .= mb_strtoupper(mb_substr($t, 0, 1));
    }
    return $i !== '' ? $i : '?';
}

/** Passwortfeld mit Augen-Schalter zum Ein- und Ausblenden der Eingabe (assets/js/passwort-auge.js). */
function passwortFeld(string $id, string $name, string $autocomplete, string $extra = ''): string
{
    ob_start(); ?>
<div class="relative">
  <input class="input pr-11" id="<?= e($id) ?>" name="<?= e($name) ?>" type="password" autocomplete="<?= e($autocomplete) ?>" <?= $extra ?>>
  <button type="button" class="absolute inset-y-0 right-0 grid w-11 cursor-pointer place-items-center rounded-r-md text-leise hover:text-tinte focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-akzent" data-passwort-auge="<?= e($id) ?>" aria-controls="<?= e($id) ?>" aria-pressed="false" aria-label="Passwort anzeigen" title="Passwort anzeigen">
    <svg class="auge-offen size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.06 12.35a1 1 0 0 1 0-.7 10.75 10.75 0 0 1 19.88 0 1 1 0 0 1 0 .7 10.75 10.75 0 0 1-19.88 0"/><circle cx="12" cy="12" r="3"/></svg>
    <svg class="auge-zu hidden size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c4.29 0 7.98 2.58 9.94 6.65a1 1 0 0 1 0 .7 10.8 10.8 0 0 1-1.44 2.49"/><path d="M14.08 14.16a3 3 0 0 1-4.24-4.24"/><path d="M17.48 17.5A10.75 10.75 0 0 1 2.06 12.35a1 1 0 0 1 0-.7 10.8 10.8 0 0 1 4.45-5.14"/><path d="m2 2 20 20"/></svg>
  </button>
</div>
<?php
    return (string)ob_get_clean();
}

/** Kleines Symbol (Sprechblase mit Fragezeichen) für den Support-Link. */
function supportSymbol(string $klasse = 'size-4'): string
{
    return '<svg class="' . e($klasse) . ' shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/><path d="M9.6 9.5a2.5 2.5 0 0 1 4.8.9c0 1.6-2.4 2.1-2.4 3.4"/><path d="M12 16.6h.01"/></svg>';
}

