<?php
declare(strict_types=1);

/**
 * Claude über Amazon Bedrock (Endpunkt „bedrock-mantle“, Messages-API von Anthropic) in einer EU-Region.
 * In eu-west-1 (Irland) und eu-north-1 (Stockholm) verarbeitet Bedrock Anfragen mit der einfachen Modell-ID
 * (anthropic.claude-…) nur in dieser Region – keine globale oder geografische Weiterleitung.
 * Anmeldung mit einem Amazon-Bedrock-API-Schlüssel (Bearer-Token); das Projekt kommt ohne Composer und AWS-SDK aus,
 * daher roher HTTP-Aufruf mit curl. Das interne Nachrichtenformat des Agents ist bereits das der Messages-API.
 */
final class BedrockClaude implements KiModell
{
    public const API_VERSION = '2026-10-21';
    /** Thinking ist bei den aktuellen Claude-Modellen an und zählt mit; deshalb mehr Raum als bei den offenen Modellen. */
    public const MAX_TOKENS = 16000;

    /** @var callable(string $methode, string $url, ?array $daten): array{status:int, body:string} */
    private $transport;

    public function __construct(private string $region, private string $schluessel, ?callable $transport = null)
    {
        if (!isset(KiAnbieter::BEDROCK_REGIONEN[$region])) {
            throw new EingabeFehler('Bitte eine der angebotenen EU-Regionen für Amazon Bedrock wählen.');
        }
        $this->transport = $transport ?? [$this, 'senden'];
    }

    public function basisUrl(): string
    {
        return 'https://bedrock-mantle.' . $this->region . '.api.aws/anthropic/v1';
    }

    public function nachricht(array $anfrage): array
    {
        $daten = [
            'model' => (string)$anfrage['model'],
            'max_tokens' => self::MAX_TOKENS,
            'system' => (string)($anfrage['system'] ?? ''),
            'tools' => $anfrage['tools'] ?? [],
            'messages' => $anfrage['messages'] ?? [],
        ];
        $ergebnis = ($this->transport)('POST', $this->basisUrl() . '/messages', $daten);
        $antwort = json_decode($ergebnis['body'], true);
        if ($ergebnis['status'] !== 200 || !is_array($antwort)) {
            $name = KiAnbieter::name('bedrock');
            $text = is_array($antwort) ? (string)($antwort['error']['message'] ?? $antwort['message'] ?? '') : '';
            throw new EingabeFehler(match (true) {
                in_array($ergebnis['status'], [401, 403], true) => "Amazon Bedrock lehnt den Schlüssel ab oder das Modell ist für dieses AWS-Konto nicht freigeschaltet. Bitte unter Einstellungen → KI-Assistent und in der AWS-Konsole (Modellzugriff) prüfen.",
                $ergebnis['status'] === 404 => "{$name}: Das Modell ist in dieser Region nicht verfügbar. Bitte ein anderes Modell oder die andere EU-Region wählen.",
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
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_POSTFIELDS => json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => ['content-type: application/json', 'anthropic-version: ' . self::API_VERSION, 'authorization: Bearer ' . $this->schluessel],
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
