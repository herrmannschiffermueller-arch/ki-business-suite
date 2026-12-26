<?php
declare(strict_types=1);

/**
 * Konnektoren mit eigener Verbindung je Benutzer (Slack, Zoom, Microsoft 365, LinkedIn, Notion, Supabase), im Gegensatz zu Gmail und Google (persönliche Zugänge
 * des Besitzers, AgentBausteine).
 *
 * - Ein Administrator der Organisation hinterlegt die App, die die Organisation beim Anbieter angelegt hat
 *   (kbs_konnektor_apps: Client-ID und Clientschlüssel, verschlüsselt). Eine neue Client-ID trennt alle Verbindungen.
 * - Jeder Benutzer der Organisation verbindet per OAuth sein eigenes Konto (kbs_konnektor_verbindungen, verschlüsselt);
 *   Administratoren sehen, wer verbunden ist, und können Verbindungen trennen.
 * - Zugriffstoken werden bei Bedarf erneuert. Zoom tauscht dabei auch den Erneuerungs-Token aus: Der neue wird sofort
 *   gespeichert, sonst wäre die Verbindung beim nächsten Mal verloren.
 */
final class Konnektor
{
    /**
     * @var array<string, array{name:string, anmelden:string, token:string, rechte_feld:?string, rechte:list<string>,
     *     client:string, konto_url:?string, anleitung:list<string>}>
     */
    public const DIENSTE = [
        'slack' => [
            'name' => 'Slack',
            'anmelden' => 'https://slack.com/oauth/v2/authorize',
            'token' => 'https://slack.com/api/oauth.v2.access',
            'rechte_feld' => 'user_scope',
            'rechte' => ['channels:read', 'channels:history', 'groups:read', 'groups:history', 'im:read', 'im:history',
                'mpim:read', 'mpim:history', 'users:read', 'search:read', 'chat:write'],
            'client' => 'body',
            'konto_url' => null,
            'anleitung' => [
                'Unter api.slack.com/apps „Create New App“ → „From scratch“ wählen, einen Namen (z. B. „KI Business Suite“) und euren Workspace angeben.',
                'Unter „OAuth &amp; Permissions“ bei „Redirect URLs“ die Rücksprungadresse von unten eintragen und speichern.',
                'Darunter bei „User Token Scopes“ diese Rechte hinzufügen: {rechte}. Bot-Rechte braucht die Suite nicht.',
                'Unter „Basic Information“ die Client ID und das Client Secret kopieren und hier eintragen.',
                'Optional unter „Manage Distribution“ nichts ändern: Die App bleibt eine interne App eures Workspaces.',
            ],
        ],
        'zoom' => [
            'name' => 'Zoom',
            'anmelden' => 'https://zoom.us/oauth/authorize',
            'token' => 'https://zoom.us/oauth/token',
            'rechte_feld' => null, // die Rechte stehen in der App im Zoom App Marketplace
            'rechte' => ['user:read:user', 'meeting:read:list_meetings', 'meeting:read:meeting', 'meeting:read:past_meeting',
                'meeting:write:meeting', 'meeting:update:meeting', 'meeting:delete:meeting', 'cloud_recording:read:list_user_recordings',
                'cloud_recording:read:list_recording_files'],
            'client' => 'basic',
            'konto_url' => 'https://api.zoom.us/v2/users/me',
            'anleitung' => [
                'Im Zoom App Marketplace (marketplace.zoom.us) „Develop“ → „Build App“ → „General App“ wählen, Verwaltung „User-managed“.',
                'Unter „Basic Information“ → „OAuth Information“ die Rücksprungadresse von unten bei „OAuth Redirect URL“ und in der „OAuth Allow List“ eintragen.',
                'Unter „Scopes“ diese Rechte hinzufügen: {rechte}.',
                'Unter „Basic Information“ Client ID und Client Secret (Development oder Production) kopieren und hier eintragen.',
                'Nicht veröffentlichen: Die App gilt nur für Konten eures Zoom-Kontos. Kollegen aus demselben Zoom-Konto können sich damit verbinden.',
            ],
        ],
        'microsoft' => [
            'name' => 'Microsoft 365',
            'anmelden' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize',
            'token' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token',
            'rechte_feld' => 'scope',
            'rechte_trenner' => ' ',
            'rechte' => ['openid', 'profile', 'offline_access', 'User.Read'],
            'client' => 'body',
            'konto_url' => 'https://graph.microsoft.com/v1.0/me?$select=mail,userPrincipalName,displayName',
            'tenant' => true,
            'scope_beim_token' => true, // Microsoft will die Rechte auch beim Token-Abruf
            // Einzeln erlaubte Teile (Rahmen des Administrators, Auswahl des Benutzers) mit den Rechten, die sie brauchen
            'teile' => [
                'teams' => ['name' => 'Microsoft Teams', 'rechte' => ['Chat.ReadWrite', 'ChannelMessage.Read.All', 'ChannelMessage.Send', 'Team.ReadBasic.All',
                    'Channel.ReadBasic.All', 'OnlineMeetings.ReadWrite', 'OnlineMeetingTranscript.Read.All']],
                'outlook' => ['name' => 'Outlook-Mail', 'rechte' => ['Mail.Read', 'Mail.Send']],
                'outlookkalender' => ['name' => 'Outlook-Kalender', 'rechte' => ['Calendars.ReadWrite']],
                'onedrive' => ['name' => 'OneDrive', 'rechte' => ['Files.ReadWrite']],
            ],
            'anleitung' => [
                'Im Microsoft Entra Admin Center (entra.microsoft.com) „App-Registrierungen“ → „Neue Registrierung“ wählen, einen Namen (z. B. „KI Business Suite“) angeben, Kontotyp „Nur Konten in diesem Organisationsverzeichnis“ (ein Mandant).',
                'Als Umleitungs-URI die Plattform „Web“ und die Rücksprungadresse von unten eintragen.',
                'Unter „API-Berechtigungen“ → „Berechtigung hinzufügen“ → „Microsoft Graph“ → „Delegierte Berechtigungen“ diese Rechte hinzufügen: {rechte}. Danach „Administratorzustimmung für … erteilen“ wählen – ChannelMessage.Read.All und OnlineMeetingTranscript.Read.All gehen nur so.',
                'Unter „Zertifikate &amp; Geheimnisse“ einen neuen geheimen Clientschlüssel anlegen und seinen <em>Wert</em> kopieren (er ist nur einmal sichtbar; Ablaufdatum notieren).',
                'Auf der Übersichtsseite „Anwendungs-ID (Client)“ und „Verzeichnis-ID (Mandant)“ kopieren und hier mit dem Clientschlüssel eintragen.',
            ],
        ],
        'linkedin' => [
            'name' => 'LinkedIn',
            'anmelden' => 'https://www.linkedin.com/oauth/v2/authorization',
            'token' => 'https://www.linkedin.com/oauth/v2/accessToken',
            'rechte_feld' => 'scope',
            'rechte_trenner' => ' ',
            'rechte' => ['openid', 'profile', 'email', 'w_member_social'],
            'client' => 'body',
            'konto_url' => 'https://api.linkedin.com/v2/userinfo',
            'anleitung' => [
                'Im LinkedIn Developer Portal (linkedin.com/developers/apps) „Create app“ wählen, Namen und die LinkedIn-Unternehmensseite eurer Organisation angeben (ein Administrator der Seite muss die Zuordnung bestätigen).',
                'Unter „Products“ die Produkte „Sign In with LinkedIn using OpenID Connect“ und „Share on LinkedIn“ hinzufügen.',
                'Unter „Auth“ bei „Authorized redirect URLs for your app“ die Rücksprungadresse von unten eintragen. Die Rechte {rechte} erscheinen dort, sobald die Produkte freigeschaltet sind.',
                'Unter „Auth“ Client ID und Primary Client Secret kopieren und hier eintragen.',
                'Hinweis: LinkedIn erteilt Zugänge für 60 Tage ohne Erneuerung – danach verbindet jeder Benutzer sein Konto neu.',
            ],
        ],
        'notion' => [
            'name' => 'Notion',
            'anmelden' => 'https://api.notion.com/v1/oauth/authorize',
            'token' => 'https://api.notion.com/v1/oauth/token',
            'rechte_feld' => null, // die Rechte stehen in der App; die Seiten wählt jeder beim Verbinden
            'rechte' => [],
            'client' => 'basic',
            'konto_url' => null, // der Name des Workspaces kommt mit dem Token
            'parameter' => ['owner' => 'user'],
            'json' => true,
            'token_kopf' => ['Notion-Version: 2026-03-11'],
            'anleitung' => [
                'Unter app.notion.com/developers/connections „New connection“ wählen, einen Namen (z. B. „KI Business Suite“) angeben und bei „Authentication method“ „OAuth“ wählen.',
                'Die Rücksprungadresse von unten als „Redirect URI“ eintragen und bei „Installable in“ „Any workspace“ wählen (lässt sich später nicht ändern).',
                'Im Reiter „Configuration“ bei den Rechten „Read content“, „Update content“ und „Insert content“ einschalten; Benutzerinformationen braucht die Suite nicht.',
                'Dort „OAuth client ID“ und „OAuth client secret“ kopieren und hier eintragen.',
                'Beim Verbinden wählt jeder Benutzer selbst, welche Seiten der KI-Assistent sehen darf; Unterseiten gehören dazu.',
            ],
        ],
        'supabase' => [
            'name' => 'Supabase',
            'anmelden' => 'https://api.supabase.com/v1/oauth/authorize',
            'token' => 'https://api.supabase.com/v1/oauth/token',
            'rechte_feld' => null, // die Rechte stehen in der App bei Supabase
            'rechte' => [],
            'client' => 'basic',
            'konto_url' => 'https://api.supabase.com/v1/organizations',
            'pkce' => true,
            'anleitung' => [
                'Im Supabase-Dashboard (supabase.com/dashboard) bei eurer Organisation den Reiter „OAuth Apps“ öffnen, „Publish OAuth app“ wählen und einen Namen (z. B. „KI Business Suite“) angeben.',
                'Die Rücksprungadresse von unten als Rücksprungadresse (Redirect/Callback URL) eintragen.',
                'Bei den Rechten (Scopes) einschalten: Organizations „Read“, Projects „Read“, Database „Read“ und „Write“. Mehr braucht die Suite nicht; wer nur lesen lassen will, lässt Database „Write“ weg.',
                'Mit „Confirm“ speichern, Client ID und Client Secret kopieren und hier eintragen.',
                'Verbinden kann sich nur, wessen Rolle in der Supabase-Organisation diese Rechte selbst hat.',
            ],
        ],
    ];

    private const ANMELDUNG_SEKUNDEN = 600;
    public const MAX_ANTWORT = 30000;

    /** @var callable|null ersetzt den HTTP-Aufruf (Test): fn(string $methode, string $url, array $kopf, ?string $body): array{0:int,1:string,2:string} */
    public static $http = null;

    public static function dienst(mixed $kennung): ?string
    {
        return is_string($kennung) && isset(self::DIENSTE[$kennung]) ? $kennung : null;
    }

    public static function name(string $dienst): string
    {
        return self::DIENSTE[$dienst]['name'];
    }

    /** Rücksprungadresse für alle Dienste; sie gehört in die App beim Anbieter. */
    public static function ruecksprung(): string
    {
        return absoluteUrl('kommunikation/konnektor-callback.php');
    }

    // ---------- App der Organisation ----------

    /** @return ?array{client_id:string, client_secret:string} */
    public static function app(PDO $pdo, int $orgId, string $dienst): ?array
    {
        $stmt = $pdo->prepare('SELECT daten FROM kbs_konnektor_apps WHERE org_id = ? AND dienst = ?');
        $stmt->execute([$orgId, $dienst]);
        $roh = $stmt->fetchColumn();
        $daten = is_string($roh) && $roh !== '' ? json_decode((string)Krypto::entschluesseln($roh), true) : null;
        return is_array($daten) ? $daten : null;
    }

    private static function adminPflicht(PDO $pdo, int $orgId, int $benutzerId): void
    {
        $b = (new Benutzer($pdo, $orgId))->nachId($benutzerId);
        if (($b['rolle'] ?? '') !== 'admin') {
            throw new EingabeFehler('Nur ein Administrator der Organisation kann die App hinterlegen.');
        }
    }

    private static function organisation(PDO $pdo, int $orgId): array
    {
        return (new Organisationen($pdo))->nachId($orgId) ?? throw new RuntimeException('Organisation fehlt.');
    }

    /** Speichert Client-ID und Clientschlüssel (leer = behalten). Eine neue Client-ID trennt alle Verbindungen des Dienstes. */
    public static function appSpeichern(PDO $pdo, int $orgId, int $benutzerId, string $dienst, array $d): void
    {
        self::adminPflicht($pdo, $orgId, $benutzerId);
        $alt = self::app($pdo, $orgId, $dienst) ?? [];
        $id = trim((string)($d['client_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{5,150}$/D', $id)) {
            throw new EingabeFehler('Bitte die Client-ID der App bei ' . self::name($dienst) . ' angeben.');
        }
        $gleich = ($alt['client_id'] ?? '') === $id;
        $geheim = trim((string)($d['client_secret'] ?? ''));
        $geheim = $geheim !== '' ? $geheim : ($gleich ? (string)($alt['client_secret'] ?? '') : '');
        if (!preg_match('/^[!-~]{5,200}$/D', $geheim)) {
            throw new EingabeFehler('Bitte den Clientschlüssel (Client Secret) der App angeben.');
        }
        $daten = ['client_id' => $id, 'client_secret' => $geheim] + array_intersect_key($alt, ['rahmen' => 1]);
        if (!empty(self::DIENSTE[$dienst]['tenant'])) {
            $mandant = strtolower(trim((string)($d['tenant'] ?? '')));
            if (!preg_match('/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[a-z0-9-]{1,63}(\.[a-z0-9-]{1,63})+)$/D', $mandant)) {
                throw new EingabeFehler('Bitte die Verzeichnis-ID (Mandant) angeben, z. B. 0a1b2c3d-… oder eure-firma.onmicrosoft.com.');
            }
            $gleich = $gleich && ($alt['tenant'] ?? '') === $mandant;
            $daten['tenant'] = $mandant;
        }
        $pdo->prepare('INSERT INTO kbs_konnektor_apps (org_id, dienst, daten) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE daten = VALUES(daten)')
            ->execute([$orgId, $dienst, Krypto::verschluesseln(json_encode($daten, JSON_UNESCAPED_UNICODE))]);
        if (!$gleich) {
            $pdo->prepare('DELETE FROM kbs_konnektor_verbindungen WHERE org_id = ? AND dienst = ?')->execute([$orgId, $dienst]);
        }
    }

    /** Löscht die App samt allen Verbindungen des Dienstes in der Organisation. */
    public static function appEntfernen(PDO $pdo, int $orgId, int $benutzerId, string $dienst): void
    {
        self::adminPflicht($pdo, $orgId, $benutzerId);
        $pdo->prepare('DELETE FROM kbs_konnektor_verbindungen WHERE org_id = ? AND dienst = ?')->execute([$orgId, $dienst]);
        $pdo->prepare('DELETE FROM kbs_konnektor_apps WHERE org_id = ? AND dienst = ?')->execute([$orgId, $dienst]);
    }

    // ---------- Verbindungen der Benutzer ----------

    /** @return ?array{access_token:string, refresh_token:string, ablauf:int, konto:string} */
    public static function verbindung(PDO $pdo, int $orgId, int $benutzerId, string $dienst): ?array
    {
        $stmt = $pdo->prepare('SELECT daten FROM kbs_konnektor_verbindungen WHERE org_id = ? AND benutzer_id = ? AND dienst = ?');
        $stmt->execute([$orgId, $benutzerId, $dienst]);
        $roh = $stmt->fetchColumn();
        $daten = is_string($roh) && $roh !== '' ? json_decode((string)Tresor::auf($roh), true) : null;
        return is_array($daten) ? $daten : null;
    }

    private static function verbindungSchreiben(PDO $pdo, int $orgId, int $benutzerId, string $dienst, array $daten): void
    {
        $pdo->prepare('INSERT INTO kbs_konnektor_verbindungen (org_id, benutzer_id, dienst, daten, verbunden_am) VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE daten = VALUES(daten)')
            ->execute([$orgId, $benutzerId, $dienst, Tresor::zu($orgId, json_encode($daten, JSON_UNESCAPED_UNICODE))]);
    }

    /**
     * Wer in der Organisation verbunden ist (für die Übersicht der Administratoren).
     *
     * @return list<array{benutzer_id:int, name:string, konto:string, verbunden_am:string}>
     */
    public static function verbindungen(PDO $pdo, int $orgId, string $dienst): array
    {
        $stmt = $pdo->prepare('SELECT v.benutzer_id, v.daten, v.verbunden_am FROM kbs_konnektor_verbindungen v
            WHERE v.org_id = ? AND v.dienst = ? ORDER BY v.verbunden_am');
        $stmt->execute([$orgId, $dienst]);
        $benutzer = new Benutzer($pdo, $orgId);
        $liste = [];
        foreach ($stmt->fetchAll() as $z) {
            $daten = json_decode((string)Tresor::auf((string)$z['daten']), true);
            $liste[] = ['benutzer_id' => (int)$z['benutzer_id'], 'name' => (string)($benutzer->nachId((int)$z['benutzer_id'])['name'] ?? '–'),
                'konto' => (string)($daten['konto'] ?? ''), 'verbunden_am' => (string)$z['verbunden_am']];
        }
        return $liste;
    }

    /** Trennt eine Verbindung: die eigene oder – als Administrator – die eines anderen Benutzers. */
    public static function trennen(PDO $pdo, int $orgId, int $handelnder, int $benutzerId, string $dienst): void
    {
        if ($handelnder !== $benutzerId) {
            $b = (new Benutzer($pdo, $orgId))->nachId($handelnder);
            if (($b['rolle'] ?? '') !== 'admin') {
                throw new EingabeFehler('Nur Administratoren können die Verbindungen anderer Benutzer trennen.');
            }
        }
        $pdo->prepare('DELETE FROM kbs_konnektor_verbindungen WHERE org_id = ? AND benutzer_id = ? AND dienst = ?')->execute([$orgId, $benutzerId, $dienst]);
    }

    /** Darf der KI-Assistent dieses Benutzers den Dienst nutzen? App hinterlegt, Konto verbunden. */
    public static function darf(array $org, int $benutzerId, string $dienst, PDO $pdo): bool
    {
        return self::app($pdo, (int)$org['id'], $dienst) !== null
            && self::verbindung($pdo, (int)$org['id'], $benutzerId, $dienst) !== null;
    }

    // ---------- Anmeldung (OAuth) ----------

    /**
     * Beginnt die Anmeldung: Der State bleibt in der Sitzung und ist an Organisation, Benutzer und Dienst gebunden. So
     * kann niemand mit einer fremden Anmeldeadresse sein Konto bei einem anderen Benutzer hinterlegen.
     */
    public static function anmeldungStarten(PDO $pdo, array $org, int $benutzerId, string $dienst, array &$sitzung, string $ruecksprung): string
    {
        $app = self::app($pdo, (int)$org['id'], $dienst)
            ?? throw new EingabeFehler('Für ' . self::name($dienst) . ' hat noch kein Administrator die App der Organisation hinterlegt.');
        $state = bin2hex(random_bytes(16));
        $sitzung['konnektor_anmeldung'] = ['state' => $state, 'dienst' => $dienst, 'org' => (int)$org['id'], 'benutzer' => $benutzerId, 'zeit' => time()];
        $d = self::DIENSTE[$dienst];
        $parameter = ['client_id' => $app['client_id'], 'redirect_uri' => $ruecksprung, 'response_type' => 'code', 'state' => $state];
        if ($d['rechte_feld'] !== null) {
            $parameter[$d['rechte_feld']] = implode($d['rechte_trenner'] ?? ',', self::rechte($dienst, $app));
        }
        $parameter += $d['parameter'] ?? [];
        if (!empty($d['pkce'])) {
            // PKCE: Der Prüfwert bleibt in der Sitzung, an den Anbieter geht nur sein Hash
            $pruefwert = bin2hex(random_bytes(32));
            $sitzung['konnektor_anmeldung']['pkce'] = $pruefwert;
            $parameter['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $pruefwert, true)), '+/', '-_'), '=');
            $parameter['code_challenge_method'] = 'S256';
        }
        if ($dienst === 'microsoft') {
            $parameter['prompt'] = 'select_account';
        }
        return self::adresse($d['anmelden'], $app) . '?' . http_build_query($parameter);
    }

    /** Der Dienst der laufenden Anmeldung (für die Rückkehr zur richtigen Karte), ohne sie zu verbrauchen. */
    public static function laufenderDienst(array $sitzung): ?string
    {
        return self::dienst($sitzung['konnektor_anmeldung']['dienst'] ?? null);
    }

    /** Rücksprung vom Anbieter: prüft den State (einmalig, zehn Minuten), tauscht den Code und speichert die Verbindung. */
    public static function anmeldungAbschliessen(PDO $pdo, array $org, int $benutzerId, array &$sitzung, array $anfrage, string $ruecksprung): string
    {
        $s = $sitzung['konnektor_anmeldung'] ?? null;
        unset($sitzung['konnektor_anmeldung']);
        $state = is_string($anfrage['state'] ?? null) ? $anfrage['state'] : '';
        if (!is_array($s) || !hash_equals((string)$s['state'], $state) || $s['org'] !== (int)$org['id'] || $s['benutzer'] !== $benutzerId
            || self::dienst($s['dienst'] ?? null) === null) {
            throw new EingabeFehler('Die Anmeldung ist ungültig. Bitte noch einmal „Verbinden“ wählen.');
        }
        $dienst = (string)$s['dienst'];
        if ($s['zeit'] < time() - self::ANMELDUNG_SEKUNDEN) {
            throw new EingabeFehler('Die Anmeldung ist abgelaufen. Bitte noch einmal „Verbinden“ wählen.');
        }
        if (isset($anfrage['error'])) {
            throw new EingabeFehler(self::name($dienst) . ' hat die Anmeldung abgelehnt: ' . mb_substr(is_string($anfrage['error']) ? $anfrage['error'] : '', 0, 100));
        }
        $code = is_string($anfrage['code'] ?? null) ? $anfrage['code'] : '';
        $app = self::app($pdo, (int)$org['id'], $dienst);
        if ($code === '' || $app === null) {
            throw new EingabeFehler(self::name($dienst) . ' hat keinen Code geliefert.');
        }
        $token = self::token($dienst, $app, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $ruecksprung]
            + (isset($s['pkce']) ? ['code_verifier' => (string)$s['pkce']] : []));
        $token['konto'] = $token['konto'] !== '' ? $token['konto'] : self::kontoName($dienst, $token['access_token']);
        if (self::teile($dienst) !== []) {
            // Welche Teile mit dieser Anmeldung Rechte bekommen haben; die eigene Auswahl bleibt bei „Neu verbinden“
            $token['teile'] = self::rahmen($app, $dienst);
            $alt = self::verbindung($pdo, (int)$org['id'], $benutzerId, $dienst);
            if (isset($alt['apps'])) {
                $token['apps'] = $alt['apps'];
            }
        }
        self::verbindungSchreiben($pdo, (int)$org['id'], $benutzerId, $dienst, $token);
        return $dienst;
    }

    /**
     * Token-Anfrage an den Anbieter (Code einlösen oder erneuern).
     *
     * @return array{access_token:string, refresh_token:string, ablauf:int, konto:string}
     */
    private static function token(string $dienst, array $app, array $felder): array
    {
        $d = self::DIENSTE[$dienst];
        $json = !empty($d['json']);
        $kopf = ['content-type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded'), 'accept: application/json', ...($d['token_kopf'] ?? [])];
        if ($d['client'] === 'basic') {
            $kopf[] = 'authorization: Basic ' . base64_encode($app['client_id'] . ':' . $app['client_secret']);
        } else {
            $felder = ['client_id' => $app['client_id'], 'client_secret' => $app['client_secret']] + $felder;
        }
        if (!empty($d['scope_beim_token'])) {
            $felder['scope'] = implode($d['rechte_trenner'] ?? ' ', self::rechte($dienst, $app));
        }
        [$status, , $body] = ($d['token_methode'] ?? 'POST') === 'GET'
            ? self::senden('GET', self::adresse($d['token'], $app) . '?' . http_build_query($felder), ['accept: application/json'], null)
            : self::senden('POST', self::adresse($d['token'], $app), $kopf, $json ? json_encode($felder, JSON_UNESCAPED_SLASHES) : http_build_query($felder));
        $j = json_decode($body, true);
        $j = is_array($j) ? $j : [];
        // Slack: Der Benutzer-Token steht beim Einlösen unter authed_user, bei der Erneuerung oben
        $t = isset($j['authed_user']['access_token']) ? $j['authed_user'] : $j;
        if ($status >= 400 || ($j['ok'] ?? true) === false || empty($t['access_token'])) {
            $fehler = (string)($j['error_description'] ?? $j['reason'] ?? $j['error']['message'] ?? $j['error'] ?? $status);
            throw new EingabeFehler(in_array($j['error'] ?? '', ['invalid_grant', 'invalid_refresh_token', 'token_revoked', 'invalid_code', 'interaction_required'], true)
                ? self::erneuernHinweis($dienst)
                : self::name($dienst) . ' hat keinen Zugang erteilt: ' . mb_substr($fehler, 0, 200));
        }
        return [
            'access_token' => (string)$t['access_token'],
            'refresh_token' => (string)($t['refresh_token'] ?? ''),
            'ablauf' => isset($t['expires_in']) ? time() + (int)$t['expires_in'] : 0, // 0 = läuft nicht ab
            'konto' => mb_substr((string)($j['team']['name'] ?? $j['workspace_name'] ?? ''), 0, 200),
        ];
    }

    private static function kontoName(string $dienst, string $zugriff): string
    {
        $url = self::DIENSTE[$dienst]['konto_url'];
        if ($url === null) {
            return '';
        }
        try {
            [$status, , $body] = self::senden('GET', $url, ['authorization: Bearer ' . $zugriff, 'accept: application/json'], null);
        } catch (RuntimeException) {
            return '';
        }
        $j = json_decode($body, true);
        return $status < 400 && is_array($j) ? mb_substr((string)($j['email'] ?? $j['mail'] ?? $j['userPrincipalName'] ?? $j['display_name'] ?? $j['name'] ?? $j[0]['name'] ?? ''), 0, 200) : '';
    }

    public static function erneuernHinweis(string $dienst): string
    {
        return 'Die Verbindung zu ' . self::name($dienst) . ' ist abgelaufen oder wurde widerrufen. Bitte unter Kommunikation → Konnektoren neu verbinden.';
    }

    /**
     * Gültiges Zugriffstoken des Benutzers; erneuert es kurz vor dem Ablauf und speichert die neuen Token sofort. Mit
     * $erneuern auch ohne bekannten Ablauf (Notion nennt keinen: erneuert wird, wenn der Dienst 401 antwortet).
     */
    public static function zugriffstoken(PDO $pdo, int $orgId, int $benutzerId, string $dienst, bool $erneuern = false): string
    {
        $v = self::verbindung($pdo, $orgId, $benutzerId, $dienst) ?? throw new EingabeFehler(self::name($dienst) . ' ist nicht verbunden.');
        if (!$erneuern && ((int)$v['ablauf'] === 0 || (int)$v['ablauf'] > time() + 60)) {
            return (string)$v['access_token'];
        }
        if ((string)$v['refresh_token'] === '') {
            throw new EingabeFehler(self::erneuernHinweis($dienst));
        }
        $app = self::app($pdo, $orgId, $dienst) ?? throw new EingabeFehler(self::erneuernHinweis($dienst));
        $neu = self::token($dienst, $app, ['grant_type' => 'refresh_token', 'refresh_token' => (string)$v['refresh_token']]);
        $neu['refresh_token'] = $neu['refresh_token'] !== '' ? $neu['refresh_token'] : (string)$v['refresh_token'];
        $neu['konto'] = (string)$v['konto'];
        $neu += array_intersect_key($v, ['teile' => 1, 'apps' => 1]);
        self::verbindungSchreiben($pdo, $orgId, $benutzerId, $dienst, $neu);
        return $neu['access_token'];
    }

    // ---------- Teile (Microsoft 365): Rahmen des Administrators, Auswahl des Benutzers ----------

    /** @return array<string, array{name:string, rechte:list<string>}> */
    public static function teile(string $dienst): array
    {
        return self::DIENSTE[$dienst]['teile'] ?? [];
    }

    private static function adresse(string $vorlage, array $app): string
    {
        return str_replace('{tenant}', rawurlencode((string)($app['tenant'] ?? '')), $vorlage);
    }

    /** Rechte, die die Anmeldung anfragt: die festen und die der Teile im Rahmen. @return list<string> */
    public static function rechte(string $dienst, ?array $app = null): array
    {
        $rechte = self::DIENSTE[$dienst]['rechte'];
        foreach (self::teile($dienst) as $teil => $t) {
            if ($app === null || in_array($teil, self::rahmen($app, $dienst), true)) {
                array_push($rechte, ...$t['rechte']);
            }
        }
        return $rechte;
    }

    /** Vom Administrator erlaubte Teile; ohne Auswahl alle. @return list<string> */
    public static function rahmen(array $app, string $dienst): array
    {
        $alle = array_keys(self::teile($dienst));
        return isset($app['rahmen']) ? array_values(array_intersect($alle, (array)$app['rahmen'])) : $alle;
    }

    /** Erlaubt oder sperrt einen Teil für die ganze Organisation (Administrator). Neu Erlaubtes braucht „Neu verbinden“. */
    public static function rahmenSetzen(PDO $pdo, int $orgId, int $benutzerId, string $dienst, string $teil, bool $an): void
    {
        self::adminPflicht($pdo, $orgId, $benutzerId);
        $app = self::app($pdo, $orgId, $dienst);
        if ($app === null || !isset(self::teile($dienst)[$teil])) {
            throw new EingabeFehler('Bitte zuerst die App der Organisation hinterlegen.');
        }
        $rahmen = self::rahmen($app, $dienst);
        $app['rahmen'] = array_values($an ? array_unique([...$rahmen, $teil]) : array_diff($rahmen, [$teil]));
        $pdo->prepare('UPDATE kbs_konnektor_apps SET daten = ? WHERE org_id = ? AND dienst = ?')
            ->execute([Krypto::verschluesseln(json_encode($app, JSON_UNESCAPED_UNICODE)), $orgId, $dienst]);
    }

    /** Der Benutzer erlaubt oder sperrt einen Teil für seinen eigenen KI-Assistenten. */
    public static function teilSetzen(PDO $pdo, int $orgId, int $benutzerId, string $dienst, string $teil, bool $an): void
    {
        $v = self::verbindung($pdo, $orgId, $benutzerId, $dienst);
        if ($v === null || !isset(self::teile($dienst)[$teil])) {
            throw new EingabeFehler('Bitte zuerst verbinden.');
        }
        $apps = isset($v['apps']) ? (array)$v['apps'] : array_keys(self::teile($dienst));
        $v['apps'] = array_values($an ? array_unique([...$apps, $teil]) : array_diff($apps, [$teil]));
        self::verbindungSchreiben($pdo, $orgId, $benutzerId, $dienst, $v);
    }

    /**
     * Zustand eines Teils für diesen Benutzer: 'gesperrt' (Rahmen), 'neu' (erlaubt, aber die Anmeldung hat das Recht noch
     * nicht), 'aus' (vom Benutzer gesperrt) oder 'frei'.
     */
    public static function teilZustand(?array $app, ?array $verbindung, string $dienst, string $teil): string
    {
        if ($app === null || !in_array($teil, self::rahmen($app, $dienst), true)) {
            return 'gesperrt';
        }
        if ($verbindung !== null && !in_array($teil, (array)($verbindung['teile'] ?? []), true)) {
            return 'neu';
        }
        if ($verbindung !== null && isset($verbindung['apps']) && !in_array($teil, (array)$verbindung['apps'], true)) {
            return 'aus';
        }
        return 'frei';
    }

    /** Teile, die der KI-Assistent dieses Benutzers gerade nutzen darf. @return list<string> */
    public static function freieTeile(PDO $pdo, int $orgId, int $benutzerId, string $dienst): array
    {
        $app = self::app($pdo, $orgId, $dienst);
        $v = self::verbindung($pdo, $orgId, $benutzerId, $dienst);
        if ($v === null) {
            return [];
        }
        return array_values(array_filter(array_keys(self::teile($dienst)), fn($t) => self::teilZustand($app, $v, $dienst, $t) === 'frei'));
    }

    // ---------- HTTP ----------

    /**
     * Eine Anfrage ohne Weiterleitungen (die prüft der Aufrufer selbst).
     *
     * @return array{0:int, 1:string, 2:string, 3:string} Status, Inhaltstyp, Antwort, Weiterleitungsziel
     */
    public static function senden(string $methode, string $url, array $kopf, ?string $body, int $maxBytes = 0, int $sekunden = 0): array
    {
        if (self::$http) {
            $r = (self::$http)($methode, $url, $kopf, $body);
            return [$r[0], $r[1], $r[2], $r[3] ?? ''];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_HTTPHEADER => $kopf,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $sekunden > 0 ? $sekunden : ($maxBytes > 0 ? 90 : 30),
            CURLOPT_CONNECTTIMEOUT => $sekunden > 0 ? min(10, $sekunden) : 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if ($maxBytes > 0) {
            curl_setopt_array($ch, [CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => static fn($c, $gesamt, $geladen) => $geladen > $maxBytes ? 1 : 0]);
        }
        $antwort = curl_exec($ch);
        if ($antwort === false) {
            throw new RuntimeException(curl_errno($ch) === 28 ? 'Der Dienst hat nicht rechtzeitig geantwortet.' : 'Verbindung zum Dienst fehlgeschlagen.');
        }
        return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE), (string)$antwort,
            (string)(curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '')];
    }

    /**
     * Prüft eine Adresse: nur https, genau dieser Server (oder einer der erlaubten), keine Zugangsdaten, kein Port, keine
     * Steuerzeichen und keine Punkt-Abschnitte (curl würde sie vor dem Senden auflösen).
     *
     * @param list<string> $hosts erlaubte Server; ein Eintrag „.zoom.us“ erlaubt alle Unterdomänen
     * @return array{host:string, path:string, query:string}
     */
    public static function pruefeUrl(string $wert, array $hosts): array
    {
        if (preg_match('/[\x00-\x20\x7f]/', $wert)) {
            throw new EingabeFehler('Die Adresse enthält Leer- oder Steuerzeichen.');
        }
        $u = parse_url($wert);
        if ($u === false || empty($u['scheme']) || empty($u['host']) || strtolower($u['scheme']) !== 'https') {
            throw new EingabeFehler('Es sind nur vollständige https-Adressen erlaubt.');
        }
        if (isset($u['user']) || isset($u['pass']) || isset($u['port']) || isset($u['fragment'])) {
            throw new EingabeFehler('Die Adresse darf keine Zugangsdaten, Portnummer oder Sprungmarke enthalten.');
        }
        $host = strtolower($u['host']);
        $erlaubt = false;
        foreach ($hosts as $h) {
            $erlaubt = $erlaubt || $host === $h || (str_starts_with($h, '.') && str_ends_with($host, $h) && preg_match('/^[a-z0-9.-]+$/', $host));
        }
        if (!$erlaubt) {
            throw new EingabeFehler("Der Server {$host} ist hier nicht erlaubt.");
        }
        $pfad = $u['path'] ?? '/';
        $teile = explode('/', str_replace('\\', '/', rawurldecode($pfad)));
        if (in_array('.', $teile, true) || in_array('..', $teile, true)) {
            throw new EingabeFehler('Die Adresse darf keine Punkt-Abschnitte (. oder ..) im Pfad enthalten.');
        }
        return ['host' => $host, 'path' => $pfad, 'query' => (string)($u['query'] ?? '')];
    }

    /** Kürzt lange Antworten für das Modell. */
    public static function kuerze(string $text): string
    {
        return mb_strlen($text) > self::MAX_ANTWORT ? mb_substr($text, 0, self::MAX_ANTWORT) . "\n[… gekürzt]" : $text;
    }
}
