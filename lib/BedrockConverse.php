<?php
declare(strict_types=1);

/**
 * Amazon-Nova-Modelle über Amazon Bedrock (Endpunkt „bedrock-runtime“, Converse-Schnittstelle) in einer EU-Region.
 * Nova läuft in der EU nur über das EU-Inferenzprofil (eu.amazon.nova-…), das innerhalb der EU verarbeitet. Das interne
 * Nachrichtenformat des Agents ist das der Messages-API von Anthropic; hier wird es in das Converse-Format übersetzt
 * (Text, Bilder, Werkzeugaufrufe und -ergebnisse) und die Antwort zurückübersetzt. Anmeldung wie bei Claude: Bedrock-API-Schlüssel
 * (Bearer) oder IAM-Zugang mit Signatur (AwsSigV4).
 */
final class BedrockConverse implements KiModell
{
    public const MAX_TOKENS = 5000;

    /** @var callable(string $methode, string $url, ?array $daten): array{status:int, body:string} */
    private $transport;

    /** @param array{kennung:string,geheim:string}|null $aws */
    public function __construct(private string $region, private string $schluessel, ?callable $transport = null, private ?array $aws = null, private int $frist = 170)
    {
        if (!isset(KiAnbieter::BEDROCK_REGIONEN[$region])) {
            throw new EingabeFehler('Bitte eine der angebotenen EU-Regionen für Amazon Bedrock wählen.');
        }
        $this->transport = $transport ?? [$this, 'senden'];
    }

    public static function euId(string $modell): string
    {
        return str_starts_with($modell, 'eu.') ? $modell : 'eu.' . $modell;
    }

    /** Messages-API-Nachrichten → Converse-Nachrichten. */
    public static function nachrichten(array $nachrichten): array
    {
        $aus = [];
        foreach ($nachrichten as $n) {
            $inhalt = $n['content'] ?? '';
            $teile = [];
            foreach (is_array($inhalt) ? $inhalt : [['type' => 'text', 'text' => (string)$inhalt]] as $b) {
                $teile[] = match ($b['type'] ?? '') {
                    'text' => ['text' => (string)($b['text'] ?? '')],
                    'image' => ['image' => ['format' => explode('/', (string)($b['source']['media_type'] ?? 'image/png'))[1] === 'jpg' ? 'jpeg' : explode('/', (string)($b['source']['media_type'] ?? 'image/png'))[1],
                        'source' => ['bytes' => (string)($b['source']['data'] ?? '')]]],
                    'tool_use' => ['toolUse' => ['toolUseId' => (string)$b['id'], 'name' => (string)$b['name'], 'input' => (object)($b['input'] ?? [])]],
                    'tool_result' => ['toolResult' => ['toolUseId' => (string)$b['tool_use_id'],
                        'content' => [['text' => is_array($b['content'] ?? null) ? implode("\n", array_map(fn($x) => (string)($x['text'] ?? ''), $b['content'])) : (string)($b['content'] ?? '')]]]],
                    default => null,
                };
            }
            $teile = array_values(array_filter($teile, fn($t) => $t !== null && $t !== ['text' => '']));
            if ($teile !== []) {
                $aus[] = ['role' => ($n['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user', 'content' => $teile];
            }
        }
        return $aus;
    }

    public function nachricht(array $anfrage): array
    {
        $modell = self::euId((string)$anfrage['model']);
        $daten = ['messages' => self::nachrichten($anfrage['messages'] ?? []), 'inferenceConfig' => ['maxTokens' => self::MAX_TOKENS]];
        if ((string)($anfrage['system'] ?? '') !== '') {
            $daten['system'] = [['text' => (string)$anfrage['system']]];
        }
        $werkzeuge = [];
        foreach ($anfrage['tools'] ?? [] as $w) {
            $werkzeuge[] = ['toolSpec' => ['name' => (string)$w['name'], 'description' => (string)($w['description'] ?? ''),
                'inputSchema' => ['json' => $w['input_schema'] ?? ['type' => 'object', 'properties' => (object)[]]]]];
        }
        if ($werkzeuge !== []) {
            $daten['toolConfig'] = ['tools' => $werkzeuge];
        }
        $adresse = 'https://bedrock-runtime.' . $this->region . '.amazonaws.com/model/' . rawurlencode($modell) . '/converse';
        $ergebnis = ($this->transport)('POST', $adresse, $daten);
        $antwort = json_decode($ergebnis['body'], true);
        if ($ergebnis['status'] !== 200 || !is_array($antwort)) {
            $name = KiAnbieter::name('bedrock');
            $text = is_array($antwort) ? (string)($antwort['message'] ?? $antwort['Message'] ?? '') : trim(strip_tags((string)$ergebnis['body']));
            throw new EingabeFehler(match (true) {
                in_array($ergebnis['status'], [401, 403], true) => "Amazon Bedrock lehnt den Schlüssel ab oder das Modell ist für dieses AWS-Konto nicht freigeschaltet. Bitte unter Einstellungen → KI-Assistent und in der AWS-Konsole prüfen.",
                $ergebnis['status'] === 404 => "{$name}: Das Modell (EU-Inferenzprofil) ist in dieser Region nicht verfügbar oder im AWS-Konto nicht freigeschaltet. Bitte ein anderes Modell oder eine andere Region wählen.",
                $ergebnis['status'] === 429 => "{$name} ist gerade ausgelastet (Ratenbegrenzung). Bitte gleich noch einmal versuchen.",
                $ergebnis['status'] === 0 => "{$name} ist nicht erreichbar. Bitte später noch einmal versuchen.",
                $ergebnis['status'] >= 500 => "{$name} antwortet gerade nicht (Serverfehler {$ergebnis['status']}). Bitte gleich noch einmal versuchen.",
                default => "Anfrage an {$name} fehlgeschlagen ({$ergebnis['status']}" . ($text !== '' ? ': ' . mb_substr($text, 0, 200) : '') . ').',
            });
        }
        $inhalt = [];
        foreach ($antwort['output']['message']['content'] ?? [] as $b) {
            if (isset($b['text'])) {
                $inhalt[] = ['type' => 'text', 'text' => (string)$b['text']];
            } elseif (isset($b['toolUse'])) {
                $inhalt[] = ['type' => 'tool_use', 'id' => (string)$b['toolUse']['toolUseId'], 'name' => (string)$b['toolUse']['name'], 'input' => $b['toolUse']['input'] ?? []];
            }
        }
        $stopp = (string)($antwort['stopReason'] ?? 'end_turn');
        return ['content' => $inhalt, 'stop_reason' => match ($stopp) { 'tool_use' => 'tool_use', 'max_tokens' => 'max_tokens', default => 'end_turn' }];
    }

    private function senden(string $methode, string $url, ?array $daten): array
    {
        $koerper = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $kopf = $this->aws !== null
            ? ['accept: application/json', ...AwsSigV4::kopfzeilen($methode, $url, $koerper, $this->region, 'bedrock', $this->aws['kennung'], $this->aws['geheim'], null, ['content-type' => 'application/json'])]
            : ['content-type: application/json', 'accept: application/json', 'authorization: Bearer ' . $this->schluessel];
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_POSTFIELDS => $koerper, CURLOPT_HTTPHEADER => $kopf, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_TIMEOUT => $this->frist, CURLOPT_CONNECTTIMEOUT => 15]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : (string)$body];
    }
}
