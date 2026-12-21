<?php
declare(strict_types=1);

/**
 * Claude über Amazon Bedrock (Endpunkt „bedrock-runtime“, Messages-API von Anthropic) in einer EU-Region.
 * Die Claude-Modelle 5.5 laufen laut AWS in Frankfurt, Irland und Stockholm nicht mit der einfachen Modell-ID, sondern nur
 * über das EU-Inferenzprofil (eu.anthropic.claude-…): Es verarbeitet innerhalb der EU und kann auf Frankfurt, Stockholm,
 * Mailand, Spanien, Irland und Paris verteilen. „bedrock-mantle“ gibt es für Claude in der EU nicht.
 * Anmeldung mit einem Amazon-Bedrock-API-Schlüssel (x-api-key, Messages-API) oder – wenn die Organisation das über eine Richtlinie
 * sperrt – mit IAM-Zugangskennung und Geheimschlüssel (Signatur SigV4, InvokeModel, AwsSigV4); das Projekt kommt ohne Composer und AWS-SDK aus,
 * daher roher HTTP-Aufruf mit curl. Das interne Nachrichtenformat des Agents ist bereits das der Messages-API.
 */
final class BedrockClaude implements KiModell
{
    public const API_VERSION = '2026-10-21';
    /** Pflichtfeld im Körper von InvokeModel für Claude. */
    public const INVOKE_VERSION = 'bedrock-2023-05-31';
    /** Thinking ist bei den aktuellen Claude-Modellen an und zählt mit; deshalb mehr Raum als bei den offenen Modellen. */
    public const MAX_TOKENS = 16000;

    /** @var callable(string $methode, string $url, ?array $daten): array{status:int, body:string} */
    private $transport;

    /** @param array{kennung:string,geheim:string}|null $aws IAM-Zugang: dann InvokeModel mit Signatur statt Messages-API mit Schlüssel */
    public function __construct(private string $region, private string $schluessel, ?callable $transport = null, private ?array $aws = null)
    {
        if (!isset(KiAnbieter::BEDROCK_REGIONEN[$region])) {
            throw new EingabeFehler('Bitte eine der angebotenen EU-Regionen für Amazon Bedrock wählen.');
        }
        $this->transport = $transport ?? [$this, 'senden'];
    }

    public function basisUrl(): string
    {
        return self::url($this->region);
    }

    /** Basis-Adresse der Messages-API auf bedrock-runtime in einer Region. */
    public static function url(string $region): string
    {
        return 'https://bedrock-runtime.' . $region . '.amazonaws.com/anthropic/v1';
    }

    /** Modell-ID für die EU: das EU-Inferenzprofil (eu.-Präfix), das Bedrock in der EU verteilt. */
    public static function euId(string $modell): string
    {
        return str_starts_with($modell, 'eu.') ? $modell : 'eu.' . $modell;
    }

    public function nachricht(array $anfrage): array
    {
        $modell = self::euId((string)$anfrage['model']);
        if ($this->aws !== null) {
            // InvokeModel: Modell steht im Pfad, nicht im Körper; leere Felder weglassen
            $daten = ['anthropic_version' => self::INVOKE_VERSION, 'max_tokens' => self::MAX_TOKENS];
            if ((string)($anfrage['system'] ?? '') !== '') {
                $daten['system'] = (string)$anfrage['system'];
            }
            if (($anfrage['tools'] ?? []) !== []) {
                $daten['tools'] = $anfrage['tools'];
            }
            $daten['messages'] = $anfrage['messages'] ?? [];
            $adresse = 'https://bedrock-runtime.' . $this->region . '.amazonaws.com/model/' . rawurlencode($modell) . '/invoke';
        } else {
            $daten = ['model' => $modell, 'max_tokens' => self::MAX_TOKENS, 'system' => (string)($anfrage['system'] ?? ''),
                'tools' => $anfrage['tools'] ?? [], 'messages' => $anfrage['messages'] ?? []];
            $adresse = $this->basisUrl() . '/messages';
        }
        $ergebnis = ($this->transport)('POST', $adresse, $daten);
        $antwort = json_decode($ergebnis['body'], true);
        if ($ergebnis['status'] !== 200 || !is_array($antwort)) {
            $name = KiAnbieter::name('bedrock');
            $text = is_array($antwort) ? (string)($antwort['error']['message'] ?? $antwort['message'] ?? $antwort['Message'] ?? '') : '';
            if ($text === '' && !is_array($antwort)) {
                $text = trim(strip_tags((string)$ergebnis['body'])); // z. B. Text statt JSON
            }
            throw new EingabeFehler(match (true) {
                in_array($ergebnis['status'], [401, 403], true) && str_contains($text, 'no identity-based policy') => "Amazon Bedrock: Dem AWS-Zugang fehlt die Berechtigung für dieses Modell. Bitte in der AWS-Konsole unter IAM → Benutzer → Berechtigungen eine Richtlinie anhängen, die bedrock:InvokeModel für das EU-Inferenzprofil (inference-profile/eu.anthropic.claude-*) und die Claude-Basismodelle (foundation-model/anthropic.claude-*) erlaubt. Antwort von AWS: " . mb_substr($text, 0, 300),
                in_array($ergebnis['status'], [401, 403], true) => "Amazon Bedrock lehnt den Schlüssel ab oder das Modell ist für dieses AWS-Konto nicht freigeschaltet. Bitte unter Einstellungen → KI-Assistent und in der AWS-Konsole (Modellzugriff) prüfen." . ($text !== '' ? ' Antwort von AWS: ' . mb_substr($text, 0, 300) : ''),
                $ergebnis['status'] === 404 => "{$name}: Das Modell (EU-Inferenzprofil) ist in dieser Region nicht verfügbar oder im AWS-Konto nicht freigeschaltet. Bitte unter Einstellungen → KI-Assistent ein anderes Modell oder eine andere EU-Region wählen und in der AWS-Konsole den Modellzugriff prüfen.",
                $ergebnis['status'] === 429 => "{$name} ist gerade ausgelastet (Ratenbegrenzung). Bitte gleich noch einmal versuchen.",
                $ergebnis['status'] === 0 => "{$name} ist nicht erreichbar. Bitte später noch einmal versuchen.",
                $ergebnis['status'] >= 500 => "{$name} antwortet gerade nicht (Serverfehler {$ergebnis['status']}). Bitte gleich noch einmal versuchen.",
                default => "Anfrage an {$name} fehlgeschlagen ({$ergebnis['status']}" . ($text !== '' ? ': ' . mb_substr($text, 0, 200) : '') . ').',
            });
        }
        return ['content' => is_array($antwort['content'] ?? null) ? $antwort['content'] : [], 'stop_reason' => (string)($antwort['stop_reason'] ?? 'end_turn')];
    }

    /** Bedrock bietet auf diesem Endpunkt keine Modellliste; die Auswahl kommt aus dem Katalog. */
    public function modelle(): array
    {
        return array_keys(KiAnbieter::BEDROCK_MODELLE);
    }

    private function senden(string $methode, string $url, ?array $daten): array
    {
        $koerper = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $kopf = $this->aws !== null
            ? ['accept: application/json', ...AwsSigV4::kopfzeilen($methode, $url, $koerper, $this->region, 'bedrock', $this->aws['kennung'], $this->aws['geheim'], null, ['content-type' => 'application/json'])]
            : ['content-type: application/json', 'anthropic-version: ' . self::API_VERSION, 'x-api-key: ' . $this->schluessel];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_POSTFIELDS => $koerper,
            CURLOPT_HTTPHEADER => $kopf,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => 170,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : (string)$body];
    }
}
