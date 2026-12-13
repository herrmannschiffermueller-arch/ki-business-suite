<?php
declare(strict_types=1);

/**
 * Vorlesen mit ElevenLabs für den Besitzer der persönlichen Zugänge (AgentBausteine, Baustein „elevenlabs“), nur im Modus
 * „Mit KI-Modell“ – der lokale Modus verspricht, dass nichts den Server verlässt. Der Schlüssel bleibt im Server; der
 * Browser bekommt nur die Stimmenliste und die fertigen MP3-Daten (webagent/stimme.php).
 */
final class AgentStimme
{
    private const BASIS = 'https://api.elevenlabs.io';
    private const MODELL = 'eleven_multilingual_v2';
    private const ID = '/^[A-Za-z0-9]{8,40}$/D';
    public const MAX_ZEICHEN = 1500;
    private const MAX_AUDIO = 8 * 1024 * 1024;

    /** @var callable|null ersetzt den HTTP-Aufruf (Test): fn(string $methode, string $url, array $kopf, ?string $body): array{0:int,1:string,2:string} */
    public static $http = null;

    private function __construct(private string $schluessel)
    {
    }

    /** null, wenn dieser Benutzer ElevenLabs gerade nicht nutzen darf oder kein Schlüssel gespeichert ist. */
    public static function fuer(array $org, int $benutzerId, PDO $pdo): ?self
    {
        if (Agent::lokal($org) || !AgentBausteine::darf($org, $benutzerId, 'elevenlabs', $pdo)) {
            return null;
        }
        $schluessel = AgentBausteine::stimmeSchluessel($org, $pdo);
        return $schluessel === null ? null : new self($schluessel);
    }

    /** Verbindungstest aus den Einstellungen (auch im lokalen Modus, ausgelöst vom Besitzer). @return int Anzahl der Stimmen */
    public static function testen(string $schluessel): int
    {
        return count((new self($schluessel))->stimmen());
    }

    /** @return list<array{id:string, name:string}> Stimmen des Kontos, nach Namen sortiert; id = „el:<Kennung>“ */
    public function stimmen(): array
    {
        $daten = json_decode($this->anfrage('GET', '/v2/voices?page_size=100'), true);
        $liste = [];
        foreach ((array)($daten['voices'] ?? []) as $s) {
            $id = (string)($s['voice_id'] ?? '');
            if (preg_match(self::ID, $id)) {
                $liste[] = ['id' => 'el:' . $id, 'name' => mb_substr(trim((string)($s['name'] ?? '')) ?: $id, 0, 80)];
            }
        }
        usort($liste, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        return $liste;
    }

    /** Spricht einen Textabschnitt und liefert MP3-Daten. */
    public function sprich(string $text, string $stimme): string
    {
        $id = str_starts_with($stimme, 'el:') ? substr($stimme, 3) : '';
        if (!preg_match(self::ID, $id)) {
            throw new EingabeFehler('Unbekannte Stimme.');
        }
        $text = trim(mb_scrub($text, 'UTF-8'));
        if ($text === '') {
            throw new EingabeFehler('Es gibt keinen Text zum Vorlesen.');
        }
        if (mb_strlen($text) > self::MAX_ZEICHEN) {
            throw new EingabeFehler('Der Abschnitt ist zu lang zum Vorlesen.');
        }
        return $this->anfrage('POST', "/v1/text-to-speech/$id?output_format=mp3_44100_128", ['text' => $text, 'model_id' => self::MODELL], true);
    }

    private function anfrage(string $methode, string $pfad, ?array $inhalt = null, bool $audio = false): string
    {
        $kopf = ['xi-api-key: ' . $this->schluessel];
        $body = null;
        if ($inhalt !== null) {
            $kopf[] = 'content-type: application/json';
            $body = (string)json_encode($inhalt, JSON_UNESCAPED_UNICODE);
        }
        [$status, $typ, $roh] = self::senden($methode, self::BASIS . $pfad, $kopf, $body);
        if ($status >= 300) {
            throw new EingabeFehler(self::meldung($status, $roh));
        }
        if ($audio && (!str_starts_with(strtolower($typ), 'audio/') || $roh === '' || strlen($roh) > self::MAX_AUDIO)) {
            throw new EingabeFehler('ElevenLabs hat keine Audiodaten geliefert.');
        }
        return $roh;
    }

    private static function meldung(int $status, string $roh): string
    {
        $art = (string)(json_decode($roh, true)['detail']['status'] ?? '');
        return match (true) {
            $art === 'quota_exceeded' || $status === 402 => 'Das Guthaben bei ElevenLabs reicht nicht (bitte Tarif und Verbrauch prüfen).',
            $art === 'missing_permissions' => 'Dem ElevenLabs-Schlüssel fehlen Rechte: Er braucht „Text to Speech“ und „Voices: Read“.',
            $status === 401 || $status === 403 => 'ElevenLabs lehnt den API-Schlüssel ab.',
            $status === 429 => 'Zu viele Anfragen an ElevenLabs – bitte gleich noch einmal versuchen.',
            default => "ElevenLabs meldet Fehler $status.",
        };
    }

    /** @return array{0:int,1:string,2:string} */
    private static function senden(string $methode, string $url, array $kopf, ?string $body): array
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
        $antwort = curl_exec($ch);
        if ($antwort === false) {
            throw new EingabeFehler(curl_errno($ch) === 28 ? 'ElevenLabs hat nicht rechtzeitig geantwortet.' : 'Verbindung zu ElevenLabs fehlgeschlagen.');
        }
        return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE), (string)$antwort];
    }
}
