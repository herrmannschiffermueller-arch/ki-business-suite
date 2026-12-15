<?php
declare(strict_types=1);

/**
 * Bild und Video über Venice.ai, nach der Vorlage des MyVoiceAgent. An Venice gehen ausschließlich die Beschreibung
 * und beim Video das Startbild. Beides kostet Guthaben; deshalb wird kein Aufruf selbsttätig wiederholt.
 * Das Video entsteht in Etappen: Preis abfragen, einreihen, später abholen.
 */
final class VeniceMedien
{
    public const VIDEO_EINSTELLUNG = ['duration' => '5s', 'resolution' => '720p', 'audio' => true];
    private const BILD_EINSTELLUNG = ['aspect_ratio' => '1:1', 'resolution' => '1K', 'quality' => 'medium', 'format' => 'png'];
    private const BASIS = 'https://api.venice.ai/api/v1';
    private const MAX_ANTWORT = 100 * 1024 * 1024;
    private const FRIST = 180;

    /** @var callable(string $methode, string $url, ?array $daten, bool $mitSchluessel): array{status:int, body:string, typ:string} */
    private $transport;

    public function __construct(private string $schluessel, ?callable $transport = null)
    {
        $this->transport = $transport ?? [$this, 'senden'];
    }

    /** @return string PNG-Bytes */
    public function bild(string $beschreibung): string
    {
        $d = $this->json('/image/generate', ['model' => KiAnbieter::BILD_MODELL, 'prompt' => $beschreibung] + self::BILD_EINSTELLUNG);
        $bild = is_string($d['images'][0] ?? null) ? base64_decode($d['images'][0], true) : false;
        if ($bild === false || !str_starts_with($bild, "\x89PNG")) {
            throw new EingabeFehler('Venice hat kein Bild geliefert.');
        }
        return $bild;
    }

    /** Kostenlose Abfrage: Preis eines Videos in US-Dollar für die feste Einstellung. */
    public function preis(string $modell = KiAnbieter::VIDEO_MODELL): float
    {
        $d = $this->json('/video/quote', ['model' => self::videoModell($modell)] + self::einstellung($modell));
        if (!is_int($d['quote'] ?? null) && !is_float($d['quote'] ?? null)) {
            throw new EingabeFehler('Venice hat keinen Preis genannt.');
        }
        return (float)$d['quote'];
    }

    /** Reiht den bezahlten Auftrag ein. @return array{auftrag:string, adresse:string} */
    public function einreihen(string $beschreibung, string $startbild, string $mime, string $modell = KiAnbieter::VIDEO_MODELL): array
    {
        $d = $this->json('/video/queue', ['model' => self::videoModell($modell), 'prompt' => $beschreibung] + self::einstellung($modell)
            + ['image_url' => "data:$mime;base64," . base64_encode($startbild)]);
        if (!is_string($d['queue_id'] ?? null) || $d['queue_id'] === '') {
            throw new EingabeFehler('Venice hat keine Auftragsnummer geliefert.');
        }
        return ['auftrag' => $d['queue_id'], 'adresse' => is_string($d['download_url'] ?? null) ? $d['download_url'] : ''];
    }

    /** @return ?string MP4-Bytes oder null, solange Venice noch arbeitet */
    public function abholen(string $auftrag, string $adresse, string $modell = KiAnbieter::VIDEO_MODELL): ?string
    {
        $r = $this->aufruf('POST', self::BASIS . '/video/retrieve', ['model' => self::videoModell($modell), 'queue_id' => $auftrag], true);
        if (str_starts_with(strtolower($r['typ']), 'video/')) {
            return self::mp4($r['body']);
        }
        $d = json_decode($r['body'], true);
        $stand = is_array($d) && is_string($d['status'] ?? null) ? strtoupper($d['status']) : '';
        if (in_array($stand, ['FAILED', 'ERROR'], true)) {
            throw new VeniceAbgelehnt('Venice konnte das Video nicht erzeugen.');
        }
        if ($stand === 'COMPLETED') {
            if (!str_starts_with($adresse, 'https://')) {
                throw new EingabeFehler('Das fertige Video lässt sich nicht laden: Venice hat keine gültige Adresse genannt.');
            }
            return self::mp4($this->aufruf('GET', $adresse, null, false)['body']);
        }
        if ($stand === '') {
            throw new EingabeFehler('Venice hat zum Video eine unbrauchbare Antwort geliefert.');
        }
        return null;
    }

    /** Räumt den abgeholten Auftrag bei Venice auf; Fehler dabei sind unschädlich. */
    public function abschliessen(string $auftrag, string $modell = KiAnbieter::VIDEO_MODELL): void
    {
        try {
            $this->aufruf('POST', self::BASIS . '/video/complete', ['model' => self::videoModell($modell), 'queue_id' => $auftrag], true);
        } catch (EingabeFehler) {
        }
    }

    /** Kling erzeugt den Ton immer mit und lässt ihn nicht einstellen. */
    private static function einstellung(string $modell): array
    {
        return $modell === KiAnbieter::KLING_MODELL ? array_diff_key(self::VIDEO_EINSTELLUNG, ['audio' => true]) : self::VIDEO_EINSTELLUNG;
    }

    /** Nur zugelassene Videomodelle gehen an Venice. */
    private static function videoModell(string $modell): string
    {
        if (!isset(KiAnbieter::VIDEO_MODELLE[$modell])) {
            throw new EingabeFehler('Unbekanntes Videomodell.');
        }
        return $modell;
    }

    private static function mp4(string $daten): string
    {
        if (substr($daten, 4, 4) !== 'ftyp') {
            throw new EingabeFehler('Venice hat kein abspielbares Video geliefert.');
        }
        return $daten;
    }

    private function json(string $pfad, array $daten): array
    {
        $d = json_decode($this->aufruf('POST', self::BASIS . $pfad, $daten, true)['body'], true);
        return is_array($d) ? $d : [];
    }

    private function aufruf(string $methode, string $url, ?array $daten, bool $mitSchluessel): array
    {
        $r = ($this->transport)($methode, $url, $daten, $mitSchluessel);
        if ($r['status'] === 200) {
            return $r;
        }
        $d = json_decode($r['body'], true);
        $grund = is_array($d) && is_string($d['error'] ?? null) ? $d['error'] : '';
        if ($r['status'] === 422) {
            throw new VeniceAbgelehnt('Venice hat die Beschreibung oder das Bild aus Inhaltsgründen abgelehnt. Bitte formuliere den Wunsch anders.');
        }
        throw new EingabeFehler(match (true) {
            $r['status'] === 0 => 'Venice ist nicht erreichbar oder braucht zu lange.',
            in_array($r['status'], [401, 403], true) => 'Der hinterlegte Schlüssel für Venice wird abgelehnt. Bitte unter Einstellungen → KI-Assistent prüfen.',
            $r['status'] === 402 => 'Venice: Das Guthaben ist aufgebraucht oder das Ausgabenlimit des Schlüssels ist erreicht.',
            $r['status'] === 429 => 'Venice ist gerade ausgelastet. Bitte gleich noch einmal versuchen.',
            $r['status'] >= 500 => "Venice antwortet gerade nicht (Serverfehler {$r['status']}).",
            default => "Venice hat die Anfrage nicht angenommen ({$r['status']}" . ($grund !== '' ? ': ' . mb_substr($grund, 0, 200) : '') . ').',
        });
    }

    /** Echter HTTP-Aufruf (nur https). Weiterleitungen folgt nur der Download ohne Schlüssel. */
    private function senden(string $methode, string $url, ?array $daten, bool $mitSchluessel): array
    {
        $body = '';
        $ch = curl_init($url);
        $kopf = ['accept: application/json, video/mp4'];
        if ($mitSchluessel) {
            $kopf[] = 'authorization: Bearer ' . $this->schluessel;
        }
        if ($daten !== null) {
            $kopf[] = 'content-type: application/json';
        }
        $optionen = [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_HTTPHEADER => $kopf,
            CURLOPT_FOLLOWLOCATION => !$mitSchluessel,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => self::FRIST,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $teil) use (&$body): int {
                $body .= $teil;
                return strlen($body) > self::MAX_ANTWORT ? 0 : strlen($teil);
            },
        ];
        if ($daten !== null) {
            $optionen[CURLOPT_POSTFIELDS] = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($ch, $optionen);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $typ = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        return ['status' => $ok === false ? 0 : $status, 'body' => $ok === false ? '' : $body, 'typ' => $typ];
    }
}
