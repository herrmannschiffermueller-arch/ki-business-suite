<?php
declare(strict_types=1);

/**
 * Bilder mit Stability AI über Amazon Bedrock (Endpunkt „bedrock-runtime“, InvokeModel) mit einem Amazon-Bedrock-API-Schlüssel.
 * Die Stability-Modelle gibt es bei AWS nur in der Region Oregon (us-west-2, USA); deshalb geht ausschließlich die Beschreibung
 * dorthin. Jedes Bild kostet Geld, darum wird kein Aufruf selbsttätig wiederholt.
 */
final class BedrockBild
{
    private const MAX_ANTWORT = 30 * 1024 * 1024;
    private const FRIST = 120;

    /** @var callable(string $url, array $daten): array{status:int, body:string} */
    private $transport;

    /** @param array{kennung:string,geheim:string}|null $aws IAM-Zugang: Anmeldung per Signatur statt Bearer-Schlüssel */
    public function __construct(private string $schluessel, private string $modell = KiAnbieter::STABILITY_MODELL_STANDARD, ?callable $transport = null, private ?array $aws = null)
    {
        if (!isset(KiAnbieter::STABILITY_MODELLE[$modell])) {
            throw new EingabeFehler('Unbekanntes Bildmodell.');
        }
        $this->transport = $transport ?? [$this, 'senden'];
    }

    /** Adresse des Modellaufrufs (die Modell-ID enthält einen Doppelpunkt, der im Pfad kodiert wird). */
    public static function adresse(string $modell): string
    {
        return 'https://bedrock-runtime.' . KiAnbieter::STABILITY_REGION . '.amazonaws.com/model/' . rawurlencode($modell) . '/invoke';
    }

    /** @return string PNG-Bytes */
    public function bild(string $beschreibung): string
    {
        $daten = ['prompt' => $beschreibung, 'aspect_ratio' => '1:1', 'output_format' => 'png'];
        if (str_contains($this->modell, 'sd3-5')) {
            $daten['mode'] = 'text-to-image';
        }
        $r = ($this->transport)(self::adresse($this->modell), $daten);
        $antwort = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($antwort)) {
            $text = is_array($antwort) ? (string)($antwort['message'] ?? '') : '';
            throw new EingabeFehler(match (true) {
                $r['status'] === 200 => 'Amazon Bedrock hat kein Bild geliefert.',
                $r['status'] === 0 => 'Amazon Bedrock ist nicht erreichbar oder braucht zu lange.',
                in_array($r['status'], [401, 403], true) => 'Amazon Bedrock lehnt den Schlüssel ab oder das Bildmodell ist für dieses AWS-Konto in us-west-2 nicht freigeschaltet. Bitte unter Einstellungen → KI-Assistent und in der AWS-Konsole (Modellzugriff) prüfen.',
                $r['status'] === 404 => 'Das Bildmodell ist bei Amazon Bedrock nicht verfügbar. Bitte ein anderes Modell wählen.',
                $r['status'] === 429 => 'Amazon Bedrock ist gerade ausgelastet. Bitte gleich noch einmal versuchen.',
                $r['status'] >= 500 => "Amazon Bedrock antwortet gerade nicht (Serverfehler {$r['status']}).",
                default => "Amazon Bedrock hat die Anfrage nicht angenommen ({$r['status']}" . ($text !== '' ? ': ' . mb_substr($text, 0, 200) : '') . ').',
            });
        }
        if (($antwort['finish_reasons'][0] ?? null) !== null) {
            throw new BildAbgelehnt('Stability AI hat die Beschreibung aus Inhaltsgründen abgelehnt. Bitte formuliere den Wunsch anders.');
        }
        $bild = is_string($antwort['images'][0] ?? null) ? base64_decode($antwort['images'][0], true) : false;
        if ($bild === false || !str_starts_with($bild, "\x89PNG")) {
            throw new EingabeFehler('Amazon Bedrock hat kein Bild geliefert.');
        }
        return $bild;
    }

    /** Echter HTTP-Aufruf (nur https, ohne Weiterleitungen). */
    private function senden(string $url, array $daten): array
    {
        $body = '';
        $koerper = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $anmeldung = $this->aws !== null
            ? AwsSigV4::kopfzeilen('POST', $url, $koerper, KiAnbieter::STABILITY_REGION, 'bedrock', $this->aws['kennung'], $this->aws['geheim'], null, ['content-type' => 'application/json'])
            : ['content-type: application/json', 'authorization: Bearer ' . $this->schluessel];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $koerper,
            CURLOPT_HTTPHEADER => ['accept: application/json', ...$anmeldung],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => self::FRIST,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $teil) use (&$body): int {
                $body .= $teil;
                return strlen($body) > self::MAX_ANTWORT ? 0 : strlen($teil);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $ok === false ? 0 : $status, 'body' => $ok === false ? '' : $body];
    }
}
