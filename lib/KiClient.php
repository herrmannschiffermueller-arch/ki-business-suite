<?php
declare(strict_types=1);

/**
 * Client für OpenAI-kompatible Chat-Completions-Schnittstellen (OpenAI, Mistral, offene Modelle bei Amazon Bedrock über bedrock-mantle,
 * eigener Server mit Ollama/vLLM). Übersetzt das interne Format des Agents (KiModell) in Nachrichten mit
 * tool_calls und zurück. curl ohne Composer; der Transport ist austauschbar, damit Tests ohne Netz laufen.
 */
final class KiClient implements KiModell
{
    public const MAX_TOKENS = 4096;

    /** OpenAI: Denkschritte der GPT-Modelle zählen zur Grenze mit; mit 4096 bliebe oft keine Antwort übrig. */
    public const MAX_TOKENS_OPENAI = 16384;

    /**
     * Routing bei OpenRouter: nur Betreiber ohne Datenspeicherung (zdr) und ohne Training (data_collection), die alle
     * Parameter – vor allem Werkzeugaufrufe – unterstützen; sonst lehnt OpenRouter die Anfrage ab, statt auszuweichen.
     */
    public const OPENROUTER_PROVIDER = ['data_collection' => 'deny', 'zdr' => true, 'require_parameters' => true];

    /** @var callable(string $methode, string $url, ?array $daten): array{status:int, body:string} */
    private $transport;

    public function __construct(private string $anbieter, private string $basisUrl, private string $schluessel, ?callable $transport = null,
        private ?string $festeIp = null, private int $frist = 170)
    {
        $this->transport = $transport ?? [$this, 'senden'];
    }

    public function nachricht(array $anfrage): array
    {
        $koerper = [
            'model' => (string)$anfrage['model'],
            'messages' => self::nachrichten((string)($anfrage['system'] ?? ''), $anfrage['messages'] ?? []),
        ];
        // Ohne Werkzeuge (Entwürfe, Test des Zugangs) beide Felder weglassen: Nicht jeder Anbieter nimmt eine leere Liste an
        if (!empty($anfrage['tools'])) {
            $koerper['tools'] = self::werkzeuge($anfrage['tools']);
            $koerper['tool_choice'] = 'auto';
        }
        if ($this->anbieter === 'openai') {
            // Die neuen GPT-Modelle kennen nur max_completion_tokens
            $koerper['max_completion_tokens'] = self::MAX_TOKENS_OPENAI;
        } else {
            $koerper['max_tokens'] = min((int)($anfrage['max_tokens'] ?? self::MAX_TOKENS), self::MAX_TOKENS);
        }
        if ($this->anbieter === 'openrouter') {
            $koerper['provider'] = self::OPENROUTER_PROVIDER;
        }
        $daten = $this->aufruf('POST', '/chat/completions', $koerper);
        $m = $daten['choices'][0]['message'] ?? null;
        if (!is_array($m)) {
            throw new EingabeFehler(KiAnbieter::name($this->anbieter) . ' hat keine verwertbare Antwort geliefert.');
        }
        $antwort = self::antwort($m);
        $antwort['content'] = array_map(fn($b) => array_diff_key($b, ['reasoning_content' => 0]), $antwort['content']);
        return $antwort;
    }

    /** Aktuelle Modellnamen des Anbieters (GET /models), sortiert; bei OpenRouter nur Open-Weight-Modelle, bei Mistral nur Chat-Modelle, jeweils mit Werkzeugaufrufen. */
    public function modelle(): array
    {
        $daten = $this->aufruf('GET', '/models', null);
        $liste = array_filter($daten['data'] ?? [], 'is_array');
        if ($this->anbieter === 'openrouter') {
            $liste = array_filter($liste, [self::class, 'openWeightMitWerkzeugen']);
        } elseif ($this->anbieter === 'mistral') {
            $liste = array_filter($liste, [self::class, 'mistralChat']);
        }
        $namen = array_values(array_filter(array_map(fn($m) => (string)($m['id'] ?? ''), $liste), fn($n) => $n !== ''));
        sort($namen, SORT_NATURAL | SORT_FLAG_CASE);
        return array_values(array_unique($namen));
    }

    /**
     * Eintrag im Modellkatalog von OpenRouter: offene Gewichte (Hugging-Face-Kennung vorhanden), Werkzeugaufrufe und
     * keine Gratis-Variante („:free“ – deren Betreiber dürfen Eingaben oft speichern).
     */
    public static function openWeightMitWerkzeugen(array $m): bool
    {
        return trim((string)($m['hugging_face_id'] ?? '')) !== ''
            && in_array('tools', (array)($m['supported_parameters'] ?? []), true)
            && !str_ends_with((string)($m['id'] ?? ''), ':free');
    }

    /** Eintrag der Modellliste von Mistral: Chat mit Werkzeugaufrufen (fehlende Angaben gelten als geeignet), keine Labs-Modelle. */
    public static function mistralChat(array $m): bool
    {
        $kann = (array)($m['capabilities'] ?? []);
        return ($kann['completion_chat'] ?? true) && ($kann['function_calling'] ?? true) && !KiAnbieter::mistralLabs((string)($m['id'] ?? ''));
    }

    // ---------- Übersetzung ----------

    /** Werkzeug-IDs auf 9 Zeichen [a-z0-9] bringen (das Format von Mistral; einheitlich für alle Anbieter). */
    private static function id(string $id): string
    {
        return substr(hash('sha256', $id), 0, 9);
    }

    public static function nachrichten(string $system, array $verlauf): array
    {
        $aus = $system !== '' ? [['role' => 'system', 'content' => $system]] : [];
        foreach ($verlauf as $n) {
            $inhalt = $n['content'];
            if (is_string($inhalt)) {
                $aus[] = ['role' => $n['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $inhalt];
                continue;
            }
            if ($n['role'] === 'assistant') {
                $texte = [];
                $aufrufe = [];
                $denken = '';
                foreach ((array)$inhalt as $b) {
                    $denken .= (string)($b['reasoning_content'] ?? '');
                    if (($b['type'] ?? '') === 'text' && trim((string)$b['text']) !== '') {
                        $texte[] = (string)$b['text'];
                    } elseif (($b['type'] ?? '') === 'tool_use') {
                        $eingabe = $b['input'] ?? [];
                        $aufrufe[] = ['id' => self::id((string)$b['id']), 'type' => 'function', 'function' => [
                            'name' => (string)$b['name'],
                            'arguments' => json_encode(is_array($eingabe) && $eingabe === [] ? new stdClass() : $eingabe, JSON_UNESCAPED_UNICODE),
                        ]];
                    }
                }
                $m = ['role' => 'assistant', 'content' => $texte !== [] ? implode("\n\n", $texte) : ($aufrufe !== [] ? null : '')];
                if ($aufrufe !== []) {
                    $m['tool_calls'] = $aufrufe;
                    if ($denken !== '') {
                        $m['reasoning_content'] = $denken;
                    }
                }
                $aus[] = $m;
                continue;
            }
            $texte = [];
            foreach ((array)$inhalt as $b) {
                if (($b['type'] ?? '') === 'tool_result') {
                    $c = $b['content'] ?? '';
                    $aus[] = ['role' => 'tool', 'tool_call_id' => self::id((string)$b['tool_use_id']),
                        'content' => is_string($c) ? $c : json_encode($c, JSON_UNESCAPED_UNICODE)];
                } elseif (($b['type'] ?? '') === 'text') {
                    $texte[] = (string)$b['text'];
                }
            }
            if ($texte !== []) {
                $aus[] = ['role' => 'user', 'content' => implode("\n\n", $texte)];
            }
        }
        return $aus;
    }

    public static function werkzeuge(array $werkzeuge): array
    {
        return array_map(fn($w) => ['type' => 'function', 'function' => [
            'name' => (string)$w['name'], 'description' => (string)($w['description'] ?? ''), 'parameters' => $w['input_schema'],
        ]], $werkzeuge);
    }

    /** Antwortnachricht (OpenAI-Format) in Blöcke des internen Formats. */
    public static function antwort(array $m): array
    {
        $text = $m['content'] ?? '';
        if (is_array($text)) {
            $text = implode('', array_map(fn($t) => is_array($t) ? (string)($t['text'] ?? '') : (string)$t, $text));
        }
        // Denkschritte mancher Open-Weight-Modelle (<think>…</think>) nicht anzeigen
        $text = trim((string)preg_replace('#<think>.*?</think>#s', '', (string)$text));
        $bloecke = $text !== '' ? [['type' => 'text', 'text' => $text]] : [];
        foreach ($m['tool_calls'] ?? [] as $i => $t) {
            $argumente = $t['function']['arguments'] ?? '{}';
            $eingabe = is_array($argumente) ? $argumente : json_decode((string)$argumente, true);
            $bloecke[] = ['type' => 'tool_use', 'id' => (string)($t['id'] ?? '') !== '' ? (string)$t['id'] : 'call' . $i . bin2hex(random_bytes(4)),
                'name' => (string)($t['function']['name'] ?? ''), 'input' => is_array($eingabe) ? $eingabe : []];
        }
        $werkzeug = array_filter($bloecke, fn($b) => $b['type'] === 'tool_use') !== [];
        // Denktext denkender Modelle muss mit dem Werkzeugaufruf zurückgehen (wird in nachricht() wieder entfernt)
        if ($werkzeug && is_string($m['reasoning_content'] ?? null) && $m['reasoning_content'] !== '') {
            foreach ($bloecke as &$b) {
                if ($b['type'] === 'tool_use') {
                    $b['reasoning_content'] = $m['reasoning_content'];
                    break;
                }
            }
            unset($b);
        }
        return ['content' => $bloecke, 'stop_reason' => $werkzeug ? 'tool_use' : 'end_turn'];
    }

    // ---------- HTTP ----------

    private function aufruf(string $methode, string $pfad, ?array $daten): array
    {
        $ergebnis = ($this->transport)($methode, $this->basisUrl . $pfad, $daten);
        $antwort = json_decode($ergebnis['body'], true);
        if ($ergebnis['status'] !== 200 || !is_array($antwort)) {
            $name = KiAnbieter::name($this->anbieter);
            $text = is_array($antwort) ? ($antwort['error']['message'] ?? $antwort['message'] ?? $antwort['detail'] ?? '') : '';
            // Mistral meldet Eingabefehler als Liste
            $text = is_string($text) ? $text : (string)json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            throw new EingabeFehler(match (true) {
                in_array($ergebnis['status'], [401, 403], true) => "Der hinterlegte Schlüssel für {$name} wird abgelehnt. Bitte unter Einstellungen → KI-Assistent prüfen.",
                $ergebnis['status'] === 402 => "{$name}: Das Guthaben ist aufgebraucht oder das Ausgabenlimit des Schlüssels ist erreicht.",
                $ergebnis['status'] === 404 => "{$name} kennt das Modell oder die Adresse nicht. Bitte unter Einstellungen → KI-Assistent ein verfügbares Modell wählen.",
                $ergebnis['status'] === 429 => "{$name} ist gerade ausgelastet (Ratenbegrenzung). Bitte gleich noch einmal versuchen.",
                $ergebnis['status'] === 0 => "{$name} ist nicht erreichbar. Bitte später noch einmal versuchen.",
                $ergebnis['status'] >= 500 => "{$name} antwortet gerade nicht (Serverfehler {$ergebnis['status']}). Bitte gleich noch einmal versuchen.",
                default => "Anfrage an {$name} fehlgeschlagen ({$ergebnis['status']}" . ($text !== '' ? ': ' . mb_substr($text, 0, 200) : '') . ').',
            });
        }
        return $antwort;
    }

    /** Echter HTTP-Aufruf (nur https, keine Weiterleitungen; beim eigenen Server auf die geprüfte IP festgelegt). */
    private function senden(string $methode, string $url, ?array $daten): array
    {
        $ch = curl_init($url);
        $optionen = [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_HTTPHEADER => ['content-type: application/json', 'accept: application/json', 'authorization: Bearer ' . $this->schluessel],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => $this->frist,
            CURLOPT_CONNECTTIMEOUT => 15,
        ];
        if ($daten !== null) {
            $optionen[CURLOPT_POSTFIELDS] = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($this->festeIp !== null) {
            $ip = str_contains($this->festeIp, ':') ? '[' . $this->festeIp . ']' : $this->festeIp;
            $optionen[CURLOPT_RESOLVE] = [trim((string)parse_url($url, PHP_URL_HOST), '[]') . ':443:' . $ip];
        }
        curl_setopt_array($ch, $optionen);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : (string)$body];
    }
}
