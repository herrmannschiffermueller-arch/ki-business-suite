<?php
declare(strict_types=1);

/**
 * Claude direkt über die Messages-API von Anthropic (Verarbeitung in den USA), für alle Organisationen mit eigenem
 * Schlüssel wählbar. Wer die Daten in der EU halten will, nimmt Claude über Amazon Bedrock (BedrockClaude).
 * Roher HTTP-Aufruf mit curl, nicht streamend (kein Composer). Die Websuche ist hier das Werkzeug von Anthropic.
 *
 * Denkblöcke: Der Agent gibt sie nur innerhalb der laufenden Runde zurück. Ändert sich dabei der Anfang des Verlaufs
 * (Begrenzung auf die letzten Nachrichten, Datumswechsel), lässt „drop_block“ die API sie verwerfen, statt abzulehnen.
 */
final class AnthropicClaude implements KiModell
{
    public const URL = 'https://api.anthropic.com/v1/messages';
    public const MAX_TOKENS = 16000;
    private const BETA_DENKEN = 'thinking-binding-controls-2026-08-01';
    private const BETA_AUSWEICHEN = 'server-side-fallback-2026-07-01';
    /** Modelle, bei denen Anthropic eine abgelehnte Anfrage selbst an ein Ausweichmodell gibt. */
    private const MIT_AUSWEICHMODELL = ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-fable-5-2'];
    /** Modelle mit der neueren Websuche (gefilterte Ergebnisse); die übrigen bekommen die einfache Fassung. */
    private const NEUE_WEBSUCHE = ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-fable-5-2'];

    /** @var callable(array $kopf, array $daten): array{status:int, body:string} */
    private $transport;

    public function __construct(private string $schluessel, ?callable $transport = null, private int $frist = 170)
    {
        $this->transport = $transport ?? [$this, 'senden'];
    }

    public function nachricht(array $anfrage): array
    {
        $modell = (string)$anfrage['model'];
        $werkzeuge = $anfrage['tools'] ?? [];
        if (!empty($anfrage['websuche'])) {
            $werkzeuge[] = ['type' => in_array($modell, self::NEUE_WEBSUCHE, true) ? 'web_search_20260209' : 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 3];
        }
        $daten = [
            'model' => $modell,
            'max_tokens' => self::MAX_TOKENS,
            'system' => (string)($anfrage['system'] ?? ''),
            'tools' => $werkzeuge,
            'messages' => $anfrage['messages'] ?? [],
            'thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']],
        ];
        $betas = [self::BETA_DENKEN];
        if (in_array($modell, self::MIT_AUSWEICHMODELL, true)) {
            $daten['fallbacks'] = 'default';
            $betas[] = self::BETA_AUSWEICHEN;
        }
        $kopf = ['content-type: application/json', 'x-api-key: ' . $this->schluessel, 'anthropic-version: ' . BedrockClaude::API_VERSION,
            'anthropic-beta: ' . implode(',', $betas)];
        $ergebnis = ($this->transport)($kopf, $daten);
        $antwort = json_decode($ergebnis['body'], true);
        if ($ergebnis['status'] !== 200 || !is_array($antwort)) {
            $name = 'Anthropic';
            $text = is_array($antwort) ? (string)($antwort['error']['message'] ?? '') : '';
            throw new EingabeFehler(match (true) {
                in_array($ergebnis['status'], [401, 403], true) => "{$name} lehnt den Schlüssel ab. Bitte unter Einstellungen → KI-Assistent prüfen.",
                $ergebnis['status'] === 404 => "{$name} kennt das Modell nicht. Bitte unter Einstellungen → KI-Assistent ein anderes wählen.",
                $ergebnis['status'] === 429 => "{$name} ist gerade ausgelastet (Ratenbegrenzung). Bitte gleich noch einmal versuchen.",
                $ergebnis['status'] === 0 => "{$name} ist nicht erreichbar. Bitte später noch einmal versuchen.",
                $ergebnis['status'] >= 500 => "{$name} antwortet gerade nicht (Serverfehler {$ergebnis['status']}). Bitte gleich noch einmal versuchen.",
                default => "Anfrage an {$name} fehlgeschlagen ({$ergebnis['status']}" . ($text !== '' ? ': ' . mb_substr($text, 0, 200) : '') . ').',
            });
        }
        return ['content' => is_array($antwort['content'] ?? null) ? $antwort['content'] : [], 'stop_reason' => (string)($antwort['stop_reason'] ?? 'end_turn')];
    }

    /** Die Auswahl kommt aus dem Katalog (KiAnbieter::ANTHROPIC_MODELLE). */
    public function modelle(): array
    {
        return array_keys(KiAnbieter::ANTHROPIC_MODELLE);
    }

    private function senden(array $kopf, array $daten): array
    {
        $ch = curl_init(self::URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $kopf,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => $this->frist,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : (string)$body];
    }
}
