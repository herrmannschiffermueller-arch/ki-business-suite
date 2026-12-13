<?php
declare(strict_types=1);

/**
 * Zugriff auf die Google-Apps (Drive, Kalender, Meet, Docs, Sheets, Slides, Aufgaben, Kontakte, Formulare) über die
 * REST-APIs mit dem OAuth-Zugang der Organisation (aus MyVoiceAgent bzw. mywebagent). Nur Google-API-Server,
 * keine Weiterleitungen, kein Gmail. Das Zugriffstoken bleibt im Server.
 */
final class GoogleApi
{
    public const SCOPES = [
        'https://www.googleapis.com/auth/drive',
        'https://www.googleapis.com/auth/calendar',
        'https://www.googleapis.com/auth/documents',
        'https://www.googleapis.com/auth/spreadsheets',
        'https://www.googleapis.com/auth/presentations',
        'https://www.googleapis.com/auth/tasks',
        'https://www.googleapis.com/auth/contacts',
        'https://www.googleapis.com/auth/forms.body',
        'https://www.googleapis.com/auth/forms.responses.readonly',
        'https://www.googleapis.com/auth/meetings.space.created',
        'https://www.googleapis.com/auth/meetings.space.readonly',
    ];
    /** Einzeln freigebbare Teile des Google-Zugangs (Kommunikation → Konnektoren) mit ihrem Namen für Meldungen. */
    public const FREIGABEN = ['drive' => 'Google Drive', 'calendar' => 'Google Kalender', 'meet' => 'Google Meet', 'docs' => 'Google Docs',
        'slides' => 'Google Präsentationen', 'sheets' => 'Google Tabellen', 'weitere' => 'Aufgaben, Kontakte und Formulare'];
    /** Native Google-Dateien in Drive und die App, deren Inhalt sie sind. */
    private const DATEIARTEN = ['document' => 'docs', 'spreadsheet' => 'sheets', 'presentation' => 'slides'];
    private const ERLAUBTE_HOSTS = [
        'www.googleapis.com', 'docs.googleapis.com', 'sheets.googleapis.com', 'slides.googleapis.com',
        'people.googleapis.com', 'tasks.googleapis.com', 'forms.googleapis.com', 'meet.googleapis.com',
    ];
    public const ERNEUERN_HINWEIS = 'Die Google-Anmeldung ist abgelaufen oder wurde widerrufen. Bitte unter Kommunikation → Konnektoren erneut mit Google verbinden.';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const MAX_ANTWORT = 30000;
    public const MAX_BODY = 50000;
    private const SCHREIB_METHODEN = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** @var callable|null ersetzt den HTTP-Aufruf (Test): fn(string $methode, string $url, array $kopf, ?string $body): array{0:int,1:string,2:string} */
    public static $http = null;

    private ?string $zugriff = null;

    public function __construct(private string $clientId, private string $clientSecret, private string $refreshToken = '')
    {
    }

    // ---- Anmeldung (OAuth-Code-Flow mit PKCE) ----

    /** @return array{verifier:string, challenge:string, state:string} */
    public static function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        return [
            'verifier' => $verifier,
            'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'state' => bin2hex(random_bytes(16)),
        ];
    }

    public function anmeldeUrl(string $ruecksprung, string $state, string $challenge): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $this->clientId, 'redirect_uri' => $ruecksprung, 'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES), 'access_type' => 'offline', 'prompt' => 'consent',
            'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);
    }

    /** Tauscht den Code aus dem Rücksprung gegen den Erneuerungs-Token. */
    public function tauscheCode(string $code, string $verifier, string $ruecksprung): string
    {
        [$status, $daten] = $this->token(['code' => $code, 'redirect_uri' => $ruecksprung, 'grant_type' => 'authorization_code', 'code_verifier' => $verifier]);
        if ($status >= 400 || empty($daten['refresh_token'])) {
            throw new RuntimeException('Google hat keinen Zugang erteilt: ' . ($daten['error_description'] ?? $daten['error'] ?? $status));
        }
        return (string)$daten['refresh_token'];
    }

    private function token(array $felder): array
    {
        [$status, , $body] = $this->senden('POST', self::TOKEN_URL, ['content-type: application/x-www-form-urlencoded'],
            http_build_query(['client_id' => $this->clientId, 'client_secret' => $this->clientSecret] + $felder));
        return [$status, json_decode($body, true) ?: []];
    }

    /** Holt ein Zugriffstoken (je Objekt einmal); zugleich der Verbindungstest. */
    public function zugriffstoken(): string
    {
        if ($this->zugriff !== null) {
            return $this->zugriff;
        }
        if ($this->refreshToken === '') {
            throw new RuntimeException(self::ERNEUERN_HINWEIS);
        }
        [$status, $daten] = $this->token(['refresh_token' => $this->refreshToken, 'grant_type' => 'refresh_token']);
        if ($status >= 400 || empty($daten['access_token'])) {
            throw new RuntimeException(($daten['error'] ?? '') === 'invalid_grant'
                ? self::ERNEUERN_HINWEIS
                : 'Google-Anmeldung fehlgeschlagen: ' . ($daten['error_description'] ?? $daten['error'] ?? $status));
        }
        return $this->zugriff = (string)$daten['access_token'];
    }

    // ---- Prüfung der Adressen und Anfragen ----

    /** @return array{host:string, path:string} */
    public static function pruefeUrl(string $wert): array
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $wert)) {
            throw new EingabeFehler('Die Adresse enthält Steuerzeichen.');
        }
        $u = parse_url($wert);
        if ($u === false || empty($u['scheme']) || empty($u['host'])) {
            throw new EingabeFehler('Die Adresse ist ungültig.');
        }
        if (strtolower($u['scheme']) !== 'https') {
            throw new EingabeFehler('Es sind nur https-Adressen erlaubt.');
        }
        if (isset($u['user']) || isset($u['pass']) || isset($u['port'])) {
            throw new EingabeFehler('Die Adresse darf keine Zugangsdaten oder Portnummer enthalten.');
        }
        $host = strtolower($u['host']);
        if (!in_array($host, self::ERLAUBTE_HOSTS, true)) {
            throw new EingabeFehler("Der Server {$host} ist nicht erlaubt. Erlaubt sind nur Google-API-Server.");
        }
        $pfad = $u['path'] ?? '/';
        // curl löst „..“ vor dem Senden auf – sonst ginge eine Anfrage an eine andere Adresse als die geprüfte.
        $teile = explode('/', str_replace('\\', '/', rawurldecode($pfad)));
        if (in_array('.', $teile, true) || in_array('..', $teile, true)) {
            throw new EingabeFehler('Die Adresse darf keine Punkt-Abschnitte (. oder ..) im Pfad enthalten.');
        }
        if ($host === 'www.googleapis.com' && preg_match('#^/+(batch\b|((upload|resumable)/+)*(gmail|oauth2|auth)\b)#i', rawurldecode($pfad))) {
            throw new EingabeFehler('Dieser Bereich ist nicht erlaubt. Mails laufen über die Mail-Werkzeuge.');
        }
        return ['host' => $host, 'path' => $pfad];
    }

    /**
     * Welche Freigaben eine Anfrage an diese Adresse braucht. Unbekanntes wird abgelehnt. Wer über Drive den Inhalt
     * exportiert oder hochlädt, kann an Dokumente, Tabellen und Präsentationen kommen: dann braucht es auch deren Freigabe.
     *
     * @return list<string> Schlüssel aus FREIGABEN
     */
    public static function appsVon(string $url): array
    {
        ['host' => $host, 'path' => $pfad] = self::pruefeUrl($url);
        $pfad = strtolower((string)preg_replace('#/+#', '/', rawurldecode($pfad)));
        $ohne = (string)preg_replace('#^/((upload|resumable)/)*#', '/', $pfad);
        $teil = explode('/', ltrim($ohne, '/'))[0];
        $app = match ($host) {
            'docs.googleapis.com' => str_starts_with($ohne, '/v1/documents') ? 'docs' : null,
            'sheets.googleapis.com' => str_starts_with($ohne, '/v4/spreadsheets') ? 'sheets' : null,
            'slides.googleapis.com' => str_starts_with($ohne, '/v1/presentations') ? 'slides' : null,
            'people.googleapis.com' => str_starts_with($ohne, '/v1/') ? 'weitere' : null,
            'forms.googleapis.com' => str_starts_with($ohne, '/v1/forms') ? 'weitere' : null,
            'meet.googleapis.com' => preg_match('#^/v2/(spaces|conferencerecords)(/|:|$)#', $ohne) ? 'meet' : null,
            'tasks.googleapis.com' => $teil === 'tasks' ? 'weitere' : null,
            default => ['drive' => 'drive', 'calendar' => 'calendar', 'tasks' => 'weitere'][$teil] ?? null,
        };
        if ($app === null) {
            throw new EingabeFehler('Diese Google-Adresse gehört zu keiner freigebbaren App.');
        }
        if ($app === 'drive' && ($ohne !== $pfad || preg_match('#/(export|download)/*$#', $pfad))) {
            return ['drive', ...array_values(self::DATEIARTEN)];
        }
        return [$app];
    }

    /** @param ?list<string> $frei freigegebene Apps; null = alle (Zugänge ohne Auswahl) */
    public static function pruefeFreigabe(array $apps, ?array $frei): void
    {
        $fehlt = $frei === null ? [] : array_diff($apps, $frei);
        if ($fehlt !== []) {
            throw new EingabeFehler('Nicht freigegeben: ' . implode(', ', array_map(fn($a) => self::FREIGABEN[$a], $fehlt))
                . '. Ändern lässt sich das unter Kommunikation → Konnektoren.');
        }
    }

    /** Prüft eine verändernde Anfrage (google_aendern). */
    public static function pruefeAnfrage(array $eingabe): void
    {
        $methode = $eingabe['methode'] ?? '';
        $u = self::pruefeUrl(is_string($eingabe['url'] ?? null) ? $eingabe['url'] : '');
        if (!in_array($methode, self::SCHREIB_METHODEN, true)) {
            throw new EingabeFehler('Methode muss POST, PUT, PATCH oder DELETE sein.');
        }
        $hatInhalt = array_key_exists('inhalt', $eingabe);
        if ($methode === 'DELETE') {
            if (!preg_match('#^/(calendar/v3|tasks/v1)/#', $u['path'])) {
                throw new EingabeFehler('Löschen per DELETE gibt es nur für Kalendertermine und Aufgaben. Dateien kommen per PATCH {"trashed":true} in den Papierkorb.');
            }
            if ($hatInhalt) {
                throw new EingabeFehler('Bei DELETE gibt es keinen Inhalt.');
            }
        } elseif ($hatInhalt && !is_array($eingabe['inhalt'])) {
            throw new EingabeFehler('Der Inhalt muss ein JSON-Objekt sein.');
        }
        if ($hatInhalt && strlen((string)json_encode($eingabe['inhalt'], JSON_UNESCAPED_UNICODE)) > self::MAX_BODY) {
            throw new EingabeFehler('Der Inhalt ist länger als ' . self::MAX_BODY . ' Zeichen.');
        }
    }

    // ---- Anfragen ----

    private function senden(string $methode, string $url, array $kopf, ?string $body, int $maxBytes = 0): array
    {
        if (self::$http) {
            return (self::$http)($methode, $url, $kopf, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_HTTPHEADER => $kopf,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if ($maxBytes > 0) {
            // Dateiabruf: mehr Zeit, aber abbrechen, sobald mehr als erlaubt ankommt
            curl_setopt_array($ch, [CURLOPT_TIMEOUT => 90, CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => static fn($c, $gesamt, $geladen) => $geladen > $maxBytes ? 1 : 0]);
        }
        $antwort = curl_exec($ch);
        if ($antwort === false) {
            throw new RuntimeException(curl_errno($ch) === 28 ? 'Google hat nicht rechtzeitig geantwortet.' : 'Verbindung zu Google fehlgeschlagen.');
        }
        return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE), (string)$antwort];
    }

    public function anfrage(string $methode, string $url, ?array $inhalt = null): string
    {
        self::pruefeUrl($url);
        // Leerzeichen, Umlaute und Anführungszeichen in der Adresse (z. B. im Suchfilter q=…) prozentcodieren
        $url = (string)preg_replace_callback('/[^\x21-\x7E]|["<>\\\\^`{|}]/', static fn(array $m): string => rawurlencode($m[0]), $url);
        $kopf = ['authorization: Bearer ' . $this->zugriffstoken()];
        $body = null;
        if ($inhalt !== null) {
            $kopf[] = 'content-type: application/json';
            $body = $inhalt === [] ? '{}' : (string)json_encode($inhalt, JSON_UNESCAPED_UNICODE);
        }
        [$status, $typ, $roh] = $this->senden($methode, $url, $kopf, $body);
        if ($status >= 400) {
            $j = json_decode($roh, true);
            throw new RuntimeException("Google meldet Fehler {$status}: " . mb_substr((string)($j['error']['message'] ?? $roh), 0, 500));
        }
        if ($typ !== '' && !preg_match('/json|text|xml|csv|html/i', $typ)) {
            return "Antwort ist keine Textdatei ({$typ}). Für Binärdateien gibt es keinen Abruf.";
        }
        return trim($roh) !== '' ? self::kuerze($roh) : "Erledigt (Status {$status}).";
    }

    /**
     * Lädt eine Datei aus Google Drive (für Mailanhänge); Google-Dokumente, -Tabellen, -Präsentationen und -Zeichnungen
     * als PDF.
     *
     * @return array{name:string, typ:string, inhalt:string}
     */
    public function datei(string $id, int $maxBytes, ?array $frei = null): array
    {
        self::pruefeFreigabe(['drive'], $frei);
        if (!preg_match('/^[A-Za-z0-9_-]{10,200}$/D', $id)) {
            throw new EingabeFehler('Die Drive-Datei-ID ist ungültig.');
        }
        $basis = 'https://www.googleapis.com/drive/v3/files/' . $id;
        $zuGross = 'Die Drive-Datei ist zu groß (höchstens ' . ($maxBytes / 1048576) . ' MB).';
        $holen = function (string $url) use ($maxBytes, $zuGross): array {
            [$status, $typ, $roh] = $this->senden('GET', $url, ['authorization: Bearer ' . $this->zugriffstoken()], null, $maxBytes);
            if ($status >= 400) {
                $j = json_decode($roh, true);
                throw new RuntimeException("Google meldet Fehler {$status}: " . mb_substr((string)($j['error']['message'] ?? ''), 0, 300));
            }
            if (strlen($roh) > $maxBytes) {
                throw new EingabeFehler($zuGross);
            }
            return [$typ, $roh];
        };
        $angaben = json_decode($holen($basis . '?fields=name%2CmimeType%2Csize&supportsAllDrives=true')[1], true);
        $name = (string)($angaben['name'] ?? 'datei');
        $typ = (string)($angaben['mimeType'] ?? 'application/octet-stream');
        if (str_starts_with($typ, 'application/vnd.google-apps.')) {
            if (!in_array(substr($typ, 28), ['document', 'spreadsheet', 'presentation', 'drawing'], true)) {
                throw new EingabeFehler('Diese Drive-Datei lässt sich nicht anhängen (z. B. Ordner oder Formular).');
            }
            self::pruefeFreigabe(array_filter([self::DATEIARTEN[substr($typ, 28)] ?? null]), $frei);
            $inhalt = $holen($basis . '/export?mimeType=application%2Fpdf')[1];
            $name .= '.pdf';
            $typ = 'application/pdf';
        } else {
            if ((int)($angaben['size'] ?? 0) > $maxBytes) {
                throw new EingabeFehler($zuGross);
            }
            $inhalt = $holen($basis . '?alt=media&supportsAllDrives=true')[1];
        }
        if ($inhalt === '') {
            throw new EingabeFehler('Die Drive-Datei ist leer.');
        }
        $typ = preg_match('#^[a-zA-Z0-9.+-]+/[a-zA-Z0-9.+-]+$#D', $typ) ? $typ : 'application/octet-stream';
        return ['name' => Archiv::sichererDateiname($name), 'typ' => $typ, 'inhalt' => $inhalt];
    }

    private static function kuerze(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        return mb_strlen($text) > self::MAX_ANTWORT ? mb_substr($text, 0, self::MAX_ANTWORT) . "\n… (Antwort gekürzt, nutze fields= oder Filter)" : $text;
    }
}
