<?php
declare(strict_types=1);

/**
 * Zusätzliche Fähigkeiten des KI-Assistenten („Bausteine“) und die persönlichen Zugänge dazu.
 *
 * - Alle Bausteine stehen jeder Organisation zur Verfügung; nutzbar werden sie, sobald ein Administrator der Organisation
 *   sie einmal einrichtet: Zugänge bzw. App hinterlegen oder – bei Websuche und Firmenpostfächern – einschalten (SCHALTER,
 *   gespeichert in kbs_organisationen.agent_bausteine).
 * - Persönliche Zugänge (Postfächer, Google, ElevenLabs) gehören genau einem Administrator der Organisation (kbs_agent_persoenlich):
 *   Nur er nutzt und sieht sie. Wer sie zuerst speichert, wird Besitzer. Übernimmt ein anderer Administrator,
 *   werden die gespeicherten Zugänge gelöscht; mit dem Besitzer verschwinden sie ebenfalls.
 * - Das Postfach der Organisation (Einstellungen → Postfach) wird mitgelesen, sobald der Besitzer dazu einen
 *   IMAP-Server nennt.
 */
final class AgentBausteine
{
    /** @var array<string, array{0:string,1:string}> Kennung => [Name, Beschreibung] */
    public const LISTE = [
        'mail' => ['Postfächer', 'Mails suchen, lesen, senden (auch mit Anhängen) und in den Papierkorb legen (Gmail und das Postfach der Organisation). Senden und Papierkorb nur nach Freigabe.'],
        'google' => ['Google', 'Kalender, Meet, Drive, Docs, Sheets, Slides, Aufgaben, Kontakte und Formulare lesen; ändern nur nach Freigabe. Mit eigenem Google-OAuth-Client der Organisation.'],
        'websuche' => ['Websuche', 'Im Internet suchen und öffentliche Webseiten lesen – für alle Benutzer der Organisation. Adressen, die weder aus der Suche noch aus der Frage stammen, nur nach Freigabe.'],
        'elevenlabs' => ['ElevenLabs-Stimmen', 'Antworten mit den Stimmen von ElevenLabs vorlesen. Mit eigenem API-Schlüssel; der vorgelesene Text geht an ElevenLabs.'],
        'slack' => ['Slack', 'Kanäle, Direktnachrichten und Threads lesen und durchsuchen; Nachrichten senden nur nach Freigabe. Mit eigener Slack-App der Organisation, jeder Benutzer verbindet sein Konto.'],
        'zoom' => ['Zoom', 'Meetings, Aufzeichnungen und Transkripte lesen; Meetings anlegen, ändern und absagen nur nach Freigabe. Mit eigener Zoom-App der Organisation, jeder Benutzer verbindet sein Konto.'],
        'microsoft' => ['Microsoft 365', 'Teams, Outlook-Mail, Outlook-Kalender und OneDrive lesen; senden, anlegen, ändern und löschen nur nach Freigabe. Mit eigener Entra-App der Organisation, jeder Benutzer verbindet sein Konto.'],
        'linkedin' => ['LinkedIn', 'Beiträge im eigenen LinkedIn-Profil veröffentlichen (Text, optional ein Bild), nur nach Freigabe. Mit eigener LinkedIn-App der Organisation, jeder Benutzer verbindet sein Konto.'],
        'notion' => ['Notion', 'Seiten und Datenbanken suchen und lesen; Seiten anlegen, Text anhängen und Einträge ändern nur nach Freigabe. Mit eigener Notion-App der Organisation, jeder Benutzer verbindet sein Konto und wählt die Seiten.'],
        'supabase' => ['Supabase', 'Projekte und Tabellen ansehen und Abfragen ausführen; SQL mit Änderungen nur nach Freigabe. Mit eigener Supabase-OAuth-App der Organisation, jeder Benutzer verbindet sein Konto.'],
    ];

    /**
     * Bausteine mit persönlichen Zugängen: Sie nutzt nur der Besitzer. Websuche gilt für die ganze Organisation; bei den
     * Konnektoren mit eigener Verbindung (Konnektor::DIENSTE) verbindet jeder Benutzer sein Konto.
     */
    public const PERSOENLICH = ['mail', 'google', 'elevenlabs'];

    /**
     * Was ein Administrator der Organisation nur einschaltet, weil es nichts zu hinterlegen gibt. Kennung => [Name, was
     * dabei an wen geht]. „mail“ betrifft die Firmenpostfächer der Benutzer; die persönlichen Zugänge des Besitzers (Gmail,
     * Postfach der Organisation) sind mit dem Hinterlegen eingerichtet.
     *
     * @var array<string, array{0:string,1:string}>
     */
    public const SCHALTER = [
        'websuche' => ['Websuche', 'Alle Benutzer können im KI-Assistenten im Internet suchen und öffentliche Webseiten lesen lassen. Suchbegriffe gehen an DuckDuckGo, aufgerufene Seiten sehen die Adresse dieses Servers.'],
        'mail' => ['Firmenpostfächer im KI-Assistenten', 'Der Assistent darf für jeden Benutzer in dessen eigenem Firmenpostfach suchen und lesen; senden und in den Papierkorb legen nur nach Freigabe. Gelesene Mails gehen an das KI-Modell eurer Organisation. Die App „E-Mail“ funktioniert auch ohne diesen Schalter.'],
    ];

    public const IMAP_PORT = 993;

    /** Ist das die Organisation des Betreibers (KBS_EIGENE_ORG)? */
    public static function eigeneOrg(array $org): bool
    {
        return (string)($org['kennung'] ?? '') === KBS_EIGENE_ORG;
    }

    /** Hat ein Administrator der Organisation diesen Schalter eingeschaltet? */
    public static function eingeschaltet(array $org, string $schalter): bool
    {
        return in_array($schalter, explode(',', (string)($org['agent_bausteine'] ?? '')), true);
    }

    /** Setzt die Schalter der Organisation: eingeschaltet sind genau die genannten (nur ein Administrator). */
    public static function schalten(PDO $pdo, int $orgId, int $benutzerId, array $an): void
    {
        self::adminPflicht($pdo, $orgId, $benutzerId, 'Nur ein Administrator der Organisation kann das ein- und ausschalten.');
        $an = array_map('strval', $an);
        foreach ($an as $s) {
            if (!isset(self::SCHALTER[$s])) {
                throw new EingabeFehler('Unbekannter Schalter „' . $s . '“.');
            }
        }
        $pdo->prepare('UPDATE kbs_organisationen SET agent_bausteine = ? WHERE id = ?')
            ->execute([implode(',', array_intersect(array_keys(self::SCHALTER), $an)), $orgId]);
    }

    private static function zeile(PDO $pdo, int $orgId): ?array
    {
        $stmt = $pdo->prepare('SELECT benutzer_id, daten FROM kbs_agent_persoenlich WHERE org_id = ?');
        $stmt->execute([$orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Benutzer-ID des Besitzers der persönlichen Zugänge oder null. */
    public static function besitzer(array $org, ?PDO $pdo = null): ?int
    {
        $z = self::zeile($pdo ?? Db::get(), (int)$org['id']);
        return $z === null ? null : (int)$z['benutzer_id'];
    }

    /** Darf dieser Benutzer den Baustein nutzen? Als Besitzer der Zugänge; Postfächer auch mit eigenem Firmenpostfach, wenn eingeschaltet. */
    public static function darf(array $org, int $benutzerId, string $baustein, ?PDO $pdo = null): bool
    {
        return self::besitzer($org, $pdo) === $benutzerId
            || ($baustein === 'mail' && self::eingeschaltet($org, 'mail')
                && (new BenutzerPostfach($pdo ?? Db::get(), (int)$org['id']))->konto($benutzerId) !== null);
    }

    /**
     * Die Postfächer, die dieser Benutzer nutzen darf: 'eigen' (sein Firmenpostfach, zuerst; nur wenn eingeschaltet) und – nur für den Besitzer
     * der persönlichen Zugänge – die aus konten().
     *
     * @return array<string, array{adresse:string, benutzer:string, passwort:string, name:string, imapHost:string, imapPort:int, smtpHost:string, smtpPort:int, sicherheit:string}>
     */
    public static function postfaecher(array $org, int $benutzerId, ?PDO $pdo = null): array
    {
        $eigen = self::eingeschaltet($org, 'mail') ? (new BenutzerPostfach($pdo ?? Db::get(), (int)$org['id']))->konto($benutzerId) : null;
        return ($eigen !== null ? ['eigen' => $eigen] : []) + (self::besitzer($org, $pdo) === $benutzerId ? self::konten($org, $pdo) : []);
    }

    /** Die gespeicherten persönlichen Angaben (entschlüsselt). */
    public static function zugaenge(array $org, ?PDO $pdo = null): array
    {
        $z = self::zeile($pdo ?? Db::get(), (int)$org['id']);
        $daten = $z !== null && $z['daten'] !== '' ? json_decode((string)Krypto::entschluesseln((string)$z['daten']), true) : null;
        return is_array($daten) ? $daten : [];
    }

    private static function adminPflicht(PDO $pdo, int $orgId, int $benutzerId, string $meldung = 'Nur ein Administrator der Organisation kann persönliche Zugänge einrichten.'): void
    {
        $b = (new Benutzer($pdo, $orgId))->nachId($benutzerId);
        if (($b['rolle'] ?? '') !== 'admin') {
            throw new EingabeFehler($meldung);
        }
    }

    private static function organisation(PDO $pdo, int $orgId): array
    {
        return (new Organisationen($pdo))->nachId($orgId) ?? throw new RuntimeException('Organisation fehlt.');
    }

    private static function schreiben(PDO $pdo, int $orgId, int $benutzerId, array $daten): void
    {
        $geheim = $daten === [] ? '' : Krypto::verschluesseln(json_encode($daten, JSON_UNESCAPED_UNICODE));
        $pdo->prepare('INSERT INTO kbs_agent_persoenlich (org_id, benutzer_id, daten) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE benutzer_id = VALUES(benutzer_id), daten = VALUES(daten)')->execute([$orgId, $benutzerId, $geheim]);
    }

    /** Ein anderer Administrator übernimmt: Die Zugänge des Vorgängers werden dabei gelöscht. */
    public static function uebernehmen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        self::adminPflicht($pdo, $orgId, $benutzerId);
        if (self::besitzer(self::organisation($pdo, $orgId), $pdo) !== $benutzerId) {
            $vorher = self::besitzer(self::organisation($pdo, $orgId), $pdo);
            if ($vorher !== null) {
                AgentUpload::benutzerLoeschen($pdo, $orgId, $vorher);
            }
            self::schreiben($pdo, $orgId, $benutzerId, []);
        }
    }

    /**
     * Speichert die Postfachangaben: gmail_adresse (leer = Gmail entfernen), gmail_passwort (App-Passwort, leer = behalten),
     * imap_host (IMAP-Server zum Postfach der Organisation, leer = es wird nicht gelesen). Gmail (Konnektoren) und der
     * IMAP-Server (Einstellungen → KI-Assistent) stehen auf verschiedenen Seiten: Geändert wird nur, was in $d vorkommt.
     */
    public static function mailSpeichern(PDO $pdo, int $orgId, int $benutzerId, array $d): void
    {
        $daten = self::schreibrecht($pdo, $orgId, $benutzerId);

        if (array_key_exists('gmail_adresse', $d)) {
            $adresse = mb_strtolower(trim((string)$d['gmail_adresse']));
            if ($adresse === '') {
                unset($daten['gmail']);
            } else {
                if (!filter_var($adresse, FILTER_VALIDATE_EMAIL)) {
                    throw new EingabeFehler('Bitte eine gültige Gmail-Adresse angeben.');
                }
                $alt = ($daten['gmail']['adresse'] ?? '') === $adresse ? (string)($daten['gmail']['passwort'] ?? '') : '';
                $passwort = trim((string)($d['gmail_passwort'] ?? ''));
                $passwort = $passwort !== '' ? $passwort : $alt;
                if ($passwort === '' || mb_strlen($passwort) > 200) {
                    throw new EingabeFehler('Bitte das App-Passwort des Gmail-Kontos angeben.');
                }
                $daten['gmail'] = ['adresse' => $adresse, 'passwort' => $passwort];
            }
        }

        if (array_key_exists('imap_host', $d)) {
            $host = strtolower(trim((string)$d['imap_host']));
            if ($host === '') {
                unset($daten['imap_host']);
            } else {
                self::serverPruefen($host);
                $daten['imap_host'] = $host;
            }
        }
        self::schreiben($pdo, $orgId, $benutzerId, $daten);
    }

    /** Nur öffentlich erreichbare Server (kein Zugriff auf interne Netze des Webservers). */
    public static function serverPruefen(string $host, string $art = 'IMAP'): void
    {
        if (!preg_match('/^[a-z0-9.-]{3,253}$/', $host)) {
            throw new EingabeFehler("Bitte den {$art}-Server angeben, z. B. mail.ihre-domain.de.");
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if ($ips === []) {
            throw new EingabeFehler("Der {$art}-Server „{$host}“ lässt sich nicht auflösen.");
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new EingabeFehler("Interne oder reservierte Adressen sind als {$art}-Server nicht erlaubt.");
            }
        }
    }

    /**
     * Speichert den Google-Zugang der Organisation (OAuth-Client aus der Google Cloud Console): google_client_id und
     * google_client_secret (leer = behalten). Eine neue Client-ID verwirft die bisherige Anmeldung.
     */
    public static function googleSpeichern(PDO $pdo, int $orgId, int $benutzerId, array $d): void
    {
        $daten = self::schreibrecht($pdo, $orgId, $benutzerId);
        $alt = $daten['google'] ?? [];
        $id = trim((string)($d['google_client_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{3,150}\.apps\.googleusercontent\.com$/', $id)) {
            throw new EingabeFehler('Bitte die Client-ID aus der Google Cloud Console angeben (endet auf .apps.googleusercontent.com).');
        }
        $gleich = ($alt['client_id'] ?? '') === $id;
        $geheim = trim((string)($d['google_client_secret'] ?? ''));
        $geheim = $geheim !== '' ? $geheim : ($gleich ? (string)($alt['client_secret'] ?? '') : '');
        if ($geheim === '' || mb_strlen($geheim) > 200) {
            throw new EingabeFehler('Bitte den Clientschlüssel zum OAuth-Client angeben.');
        }
        $daten['google'] = ['client_id' => $id, 'client_secret' => $geheim, 'refresh_token' => $gleich ? (string)($alt['refresh_token'] ?? '') : '']
            + array_intersect_key($alt, ['apps' => 1]); // die Freigaben je App bleiben, auch bei neuer Client-ID
        self::schreiben($pdo, $orgId, $benutzerId, $daten);
    }

    /** Speichert den Erneuerungs-Token nach der Anmeldung bei Google. */
    public static function googleVerbinden(PDO $pdo, int $orgId, int $benutzerId, string $refreshToken): void
    {
        $daten = self::schreibrecht($pdo, $orgId, $benutzerId);
        if (!isset($daten['google'])) {
            throw new EingabeFehler('Bitte zuerst Client-ID und Clientschlüssel speichern.');
        }
        $daten['google']['refresh_token'] = $refreshToken;
        self::schreiben($pdo, $orgId, $benutzerId, $daten);
    }

    /**
     * Welche Google-Apps der KI-Assistent nutzen darf. Ohne Auswahl (auch bei früher eingerichteten Zugängen) alle.
     *
     * @return list<string> Schlüssel aus GoogleApi::FREIGABEN
     */
    public static function googleApps(array $org, ?PDO $pdo = null): array
    {
        $g = self::google($org, $pdo);
        $alle = array_keys(GoogleApi::FREIGABEN);
        return isset($g['apps']) ? array_values(array_intersect($alle, (array)$g['apps'])) : $alle;
    }

    /** Gibt genau eine Google-App frei oder sperrt sie; die übrigen bleiben, wie sie sind (nur der Besitzer). */
    public static function googleFreigeben(PDO $pdo, int $orgId, int $benutzerId, string $app, bool $an): void
    {
        $daten = self::schreibrecht($pdo, $orgId, $benutzerId);
        if (!isset(GoogleApi::FREIGABEN[$app]) || !isset($daten['google'])) {
            throw new EingabeFehler('Bitte zuerst den Google-Zugang speichern.');
        }
        $apps = self::googleApps(self::organisation($pdo, $orgId), $pdo);
        $daten['google']['apps'] = array_values($an ? array_unique([...$apps, $app]) : array_diff($apps, [$app]));
        self::schreiben($pdo, $orgId, $benutzerId, $daten);
    }

    /** @return ?array{client_id:string, client_secret:string, refresh_token:string, apps?:list<string>} */
    public static function google(array $org, ?PDO $pdo = null): ?array
    {
        return self::zugaenge($org, $pdo)['google'] ?? null;
    }

    /** Speichert den ElevenLabs-Zugang: elevenlabs_schluessel (leer = den gespeicherten behalten). */
    public static function stimmeSpeichern(PDO $pdo, int $orgId, int $benutzerId, array $d): void
    {
        $daten = self::schreibrecht($pdo, $orgId, $benutzerId);
        $schluessel = trim((string)($d['elevenlabs_schluessel'] ?? ''));
        $schluessel = $schluessel !== '' ? $schluessel : (string)($daten['elevenlabs']['schluessel'] ?? '');
        // Nur druckbare Zeichen ohne Leerraum: Der Schlüssel steht später in einem HTTP-Kopf.
        if (!preg_match('/^[!-~]{20,200}$/D', $schluessel)) {
            throw new EingabeFehler('Bitte den API-Schlüssel von ElevenLabs angeben.');
        }
        $daten['elevenlabs'] = ['schluessel' => $schluessel];
        self::schreiben($pdo, $orgId, $benutzerId, $daten);
    }

    public static function stimmeSchluessel(array $org, ?PDO $pdo = null): ?string
    {
        return self::zugaenge($org, $pdo)['elevenlabs']['schluessel'] ?? null;
    }

    /** Löscht den ElevenLabs-Schlüssel (nur der Besitzer). */
    public static function stimmeEntfernen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        self::teileEntfernen($pdo, $orgId, $benutzerId, ['elevenlabs']);
    }

    /** Löscht Postfachangaben (nur der Besitzer): Gmail, den IMAP-Server der Organisation oder beides. */
    public static function mailEntfernen(PDO $pdo, int $orgId, int $benutzerId, array $teile = ['gmail', 'imap_host']): void
    {
        $org = self::organisation($pdo, $orgId);
        // Vorgemerkte Anhänge erst verwerfen, wenn kein persönliches Postfach mehr übrig bleibt
        if (self::besitzer($org, $pdo) === $benutzerId
            && array_intersect_key(self::zugaenge($org, $pdo), array_flip(array_diff(['gmail', 'imap_host'], $teile))) === []) {
            AgentUpload::benutzerLoeschen($pdo, $orgId, $benutzerId);
        }
        self::teileEntfernen($pdo, $orgId, $benutzerId, $teile);
    }

    /** Löscht den Google-Zugang samt Anmeldung (nur der Besitzer). */
    public static function googleEntfernen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        self::teileEntfernen($pdo, $orgId, $benutzerId, ['google']);
    }

    private static function teileEntfernen(PDO $pdo, int $orgId, int $benutzerId, array $schluessel): void
    {
        $org = self::organisation($pdo, $orgId);
        if (self::besitzer($org, $pdo) !== $benutzerId) {
            return;
        }
        $daten = array_diff_key(self::zugaenge($org, $pdo), array_flip($schluessel));
        if ($daten === []) {
            self::entfernen($pdo, $orgId, $benutzerId);
        } else {
            self::schreiben($pdo, $orgId, $benutzerId, $daten);
        }
    }

    /** Prüft Rolle und Besitz und liefert die gespeicherten Angaben. */
    private static function schreibrecht(PDO $pdo, int $orgId, int $benutzerId): array
    {
        $org = self::organisation($pdo, $orgId);
        self::adminPflicht($pdo, $orgId, $benutzerId);
        $besitzer = self::besitzer($org, $pdo);
        if ($besitzer !== null && $besitzer !== $benutzerId) {
            throw new EingabeFehler('Die persönlichen Zugänge gehören einem anderen Administrator. Bitte zuerst übernehmen (seine Angaben werden dabei gelöscht).');
        }
        return self::zugaenge($org, $pdo);
    }

    /** Löscht alle persönlichen Zugänge (nur der Besitzer). */
    public static function entfernen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        AgentUpload::benutzerLoeschen($pdo, $orgId, $benutzerId);
        $pdo->prepare('DELETE FROM kbs_agent_persoenlich WHERE org_id = ? AND benutzer_id = ?')->execute([$orgId, $benutzerId]);
    }

    /**
     * Nutzbare Postfächer: 'firma' (Postfach der Organisation, wenn ein IMAP-Server genannt ist) und 'gmail'.
     *
     * @return array<string, array{adresse:string, benutzer:string, passwort:string, name:string, imapHost:string, imapPort:int, smtpHost:string, smtpPort:int, sicherheit:string}>
     */
    public static function konten(array $org, ?PDO $pdo = null): array
    {
        $daten = self::zugaenge($org, $pdo);
        $konten = [];
        $firma = MarketingMail::postfach($org);
        // Das Postfach der Organisation nur, solange der Besitzer noch Administrator ist
        $besitzer = self::besitzer($org, $pdo);
        $admin = $besitzer !== null && ((new Benutzer($pdo ?? Db::get(), (int)$org['id']))->nachId($besitzer)['rolle'] ?? '') === 'admin';
        if (isset($daten['imap_host']) && $firma !== null && $admin) {
            $konten['firma'] = [
                'adresse' => (string)$firma['absender'], 'benutzer' => (string)$firma['user'], 'passwort' => (string)$firma['pass'],
                'name' => (string)($firma['absender_name'] ?: $org['name']),
                'imapHost' => (string)$daten['imap_host'], 'imapPort' => self::IMAP_PORT,
                'smtpHost' => (string)$firma['host'], 'smtpPort' => (int)$firma['port'], 'sicherheit' => (string)$firma['sicherheit'],
            ];
        }
        if (isset($daten['gmail'])) {
            $konten['gmail'] = [
                'adresse' => (string)$daten['gmail']['adresse'], 'benutzer' => (string)$daten['gmail']['adresse'], 'passwort' => (string)$daten['gmail']['passwort'],
                'name' => '', 'imapHost' => 'imap.gmail.com', 'imapPort' => self::IMAP_PORT, 'smtpHost' => 'smtp.gmail.com', 'smtpPort' => 465, 'sicherheit' => 'ssl',
            ];
        }
        return $konten;
    }
}
