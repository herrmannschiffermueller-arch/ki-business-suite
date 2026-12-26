<?php
declare(strict_types=1);

/**
 * Zugelassene KI-Anbieter für den KI-Assistenten. Grundsatz: Betrieb in der EU oder Open-Weight auf eigenem Server.
 * Ausnahme für alle Organisationen: Claude direkt bei Anthropic und die GPT-Modelle direkt bei OpenAI (jeweils USA, eigener
 * Schlüssel der Organisation, optional und auf eigene Verantwortung der Organisation in Sachen Datenschutz,
 * die ein Administrator beim Einrichten bestätigt). Mistral läuft über den EU-Endpunkt, ebenfalls mit eigenem Schlüssel.
 * Bildmodelle von Stability AI wählt man beim Anbieter Bedrock mit dessen Schlüssel; AWS bietet sie nur in der Region Oregon
 * (USA) an. Es geht nur die Bildbeschreibung dorthin, nie Daten der Organisation (nurChat).
 * Fast alle sprechen die OpenAI-kompatible Chat-Completions-Schnittstelle mit Werkzeugaufrufen (KiClient);
 * Claude über Amazon Bedrock in einer EU-Region läuft über die Messages-API von Anthropic (BedrockClaude).
 * OpenRouter ist nur mit Open-Weight-Modellen zugelassen (Modellliste und Speichern filtern danach) und leitet jede Anfrage
 * nur an Betreiber ohne Speicherung und ohne Training weiter (KiClient::OPENROUTER_PROVIDER).
 * Modellnamen ändern sich laufend – deshalb lädt die Einstellungsseite die aktuelle Liste beim Anbieter (/models).
 */
final class KiAnbieter
{
    /** Kennung => [Name, Basis-URL (leer = eigene Adresse), Hinweis, Modellvorschlag] */
    public const LISTE = [
        'bedrock' => ['Modelle über Amazon Bedrock (EU-Region)', '',
            'Modelle bei AWS in Frankfurt, Irland oder Stockholm – Claude von Anthropic sowie offene Modelle (gpt-oss, Qwen3, NVIDIA Nemotron 3, DeepSeek, Pixtral Large, Amazon Nova Lite); Claude läuft über das EU-Profil von AWS (Verarbeitung innerhalb der EU), die offenen Modelle in der gewählten Region. Nicht jedes Modell läuft in jeder Region (siehe Liste). Als Schlüssel dient ein Amazon-Bedrock-API-Schlüssel; den Modellzugriff in der AWS-Konsole freischalten. Zusätzlich lassen sich Bildmodelle von Stability AI wählen: Sie gibt es bei AWS nur in der Region Oregon (us-west-2, USA); dorthin geht ausschließlich die Bildbeschreibung, nie Daten der Organisation. Für „Mit KI-Modell“ braucht ihr mindestens ein Claude-Modell.',
            'anthropic.claude-opus-5-5'],
        'mistral' => ['Mistral AI direkt (EU-Endpunkt)', 'https://api.eu.mistral.ai/v1',
            'Die Modelle des französischen Anbieters Mistral AI mit eurem eigenen Schlüssel. Die Anfragen gehen an den EU-Endpunkt; laut Mistral werden sie dort in der EU bzw. EFTA verarbeitet und kosten 10 % mehr als der Listenpreis. Vertrag und Auftragsverarbeitung schließt ihr selbst mit Mistral. Bitte prüft im Mistral-Konto, dass eure Eingaben nicht zum Training verwendet werden. Fotos und gescannte PDFs liest nur ein Claude-Modell.',
            'mistral-large-latest'],
        'anthropic' => ['Claude direkt bei Anthropic (USA)', '',
            'Claude über die API von Anthropic mit eurem eigenen Schlüssel; die Daten werden in den USA verarbeitet, also nicht in der EU. Mit dem Baustein „Websuche“ sucht Claude mit der Websuche von Anthropic. Vertrag und Auftragsverarbeitung schließt ihr mit Anthropic – für personenbezogene Daten bitte vorher prüfen, ob das für euch passt.',
            'claude-opus-5-5'],
        'openai' => ['GPT direkt bei OpenAI (USA)', 'https://api.openai.com/v1',
            'Die GPT-Modelle von OpenAI über deren API mit eurem eigenen Schlüssel (platform.openai.com). Die Daten werden in den USA verarbeitet, also nicht in der EU. Die Nutzung ist freiwillig und geschieht auf eigene Verantwortung: Vertrag und Auftragsverarbeitung schließt ihr selbst mit OpenAI, und ihr prüft vorher, ob das für eure personenbezogenen Daten datenschutzrechtlich zulässig ist. Die Suite hat mit OpenAI keinen Vertrag. Die Websuche läuft wie bei den EU-Modellen über das eigene Werkzeug der Suite; Fotos und gescannte PDFs liest nur ein Claude-Modell.',
            'gpt-6.2-sol'],
        'eigen' => ['Eigener Server (Ollama, vLLM o. Ä.)', '',
            'Für selbst betriebene Open-Weight-Modelle mit OpenAI-kompatibler Schnittstelle. Adresse mit https:// und /v1, öffentlich erreichbar (keine internen Adressen).', ''],
    ];

    /** Früher gab es Anbieter nur für die Organisation des Betreibers; heute keinen mehr (Aufbau wie LISTE). */
    public const EIGENE = [];

    /** Region, in der AWS die Stability-Modelle anbietet (USA); die Bildmodelle gehören zum Anbieter „bedrock“ und nutzen dessen Schlüssel. */
    public const STABILITY_REGION = 'us-west-2';
    public const STABILITY_MODELL_STANDARD = 'stability.stable-image-core-v1:1';

    /** Bildmodelle von Stability AI auf Amazon Bedrock (Modell-ID => Bezeichnung). */
    public const STABILITY_MODELLE = [
        'stability.stable-image-core-v1:1' => 'Stable Image Core – schnell, günstig',
        'stability.stable-image-ultra-v1:1' => 'Stable Image Ultra – beste Qualität',
        'stability.sd3-5-large-v1:0' => 'Stable Diffusion 3.5 Large',
    ];

    /** 'bild' bei den Bildmodellen (Modellname ohne Anbieter), sonst null. */
    public static function medienArt(string $modell): ?string
    {
        return isset(self::STABILITY_MODELLE[$modell]) ? 'bild' : null;
    }

    /** Bildmodelle chatten nur: ohne Daten, Postfächer, Google und nie als Standardmodell. */
    public static function nurChat(string $anbieter, string $modell = ''): bool
    {
        return $anbieter === 'bedrock' && self::medienArt($modell) !== null;
    }

    /** Claude-Modelle bei Anthropic (Modell-ID => Bezeichnung). */
    public const ANTHROPIC_MODELLE = [
        'claude-opus-5-5' => 'Claude Opus 5.5',
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5 – schnell, günstiger',
        'claude-haiku-5-5' => 'Claude Haiku 5.5 – am günstigsten',
        'claude-fable-5-2' => 'Claude Fable 5.2 – am leistungsfähigsten, teurer',
    ];

    /** Vorschläge für Mistral (Modell-ID => Bezeichnung); „-latest“ zeigt auf die neueste Fassung. Weitere lädt die Einstellungsseite. */
    public const MISTRAL_MODELLE = [
        'mistral-large-latest' => 'Mistral Large – beste Qualität',
        'mistral-small-latest' => 'Mistral Small – schnell, günstiger',
    ];

    /** Labs-Modelle darf Mistral laut seinen Bedingungen mit den Eingaben der Kunden trainieren: nicht zugelassen. */
    public static function mistralLabs(string $modell): bool
    {
        return str_starts_with(strtolower($modell), 'labs-');
    }

    /** Anbieter mit Verarbeitung in den USA: Die Organisation bestätigt vor dem ersten Speichern ihre eigene Verantwortung. */
    public const EIGENE_VERANTWORTUNG = ['anthropic', 'openai'];
    public const BESTAETIGUNG = 'Wir nutzen diesen Anbieter auf eigene Verantwortung. Uns ist bekannt, dass die Daten in den USA verarbeitet werden. Vertrag, Auftragsverarbeitung und Zulässigkeit nach DSGVO klären wir selbst.';

    public static function eigeneVerantwortung(string $kennung): bool
    {
        return in_array($kennung, self::EIGENE_VERANTWORTUNG, true);
    }

    /** GPT-Modelle bei OpenAI (Modell-ID => Bezeichnung), Stand der Modellseite von OpenAI am 21.12.2026. */
    public const OPENAI_MODELLE = [
        'gpt-6.3-astra' => 'GPT-6.3 Astra – Flaggschiff, am leistungsfähigsten, teurer',
        'gpt-6.2-sol' => 'GPT-6.2 Sol – ausgewogen',
        'gpt-6.1-terra' => 'GPT-6.1 Terra – schnell, günstiger',
        'gpt-6-luna' => 'GPT-6 Luna – am günstigsten',
    ];

    /** Die für diese Organisation zugelassenen Anbieter. */
    public static function fuerOrg(array $org): array
    {
        return AgentBausteine::eigeneOrg($org) ? array_replace(self::LISTE, self::EIGENE) : self::LISTE;
    }

    /**
     * EU-Regionen für Amazon Bedrock. Claude läuft hier über das EU-Inferenzprofil (BedrockClaude::euId), die offenen Modelle
     * über „bedrock-mantle“ in der Region (BEDROCK_OFFEN).
     */
    public const BEDROCK_REGIONEN = ['eu-central-1' => 'Frankfurt (eu-central-1)', 'eu-west-1' => 'Irland (eu-west-1)', 'eu-north-1' => 'Stockholm (eu-north-1)'];

    /**
     * Weitere Modelle auf Amazon Bedrock mit Betrieb in der EU-Region, über den OpenAI-kompatiblen Endpunkt von „bedrock-mantle“
     * (Modell-ID => [Bezeichnung, Regionen mit Betrieb in der Region laut AWS-Modellkarten]). Kimi K3 und GPT-5.6 Luna laufen
     * bei AWS nur über globale Inferenz und sind deshalb nicht aufgenommen; Nova läuft über die Converse-Schnittstelle (BEDROCK_NOVA).
     */
    public const BEDROCK_OFFEN = [
        'mistral.pixtral-large-2502-v1:0' => ['Pixtral Large 25.02 (Mistral, Text und Bilder)', ['eu-central-1', 'eu-west-1', 'eu-north-1']],
        'openai.gpt-oss-20b' => ['gpt-oss-20b', ['eu-central-1', 'eu-west-1', 'eu-north-1']],
        'qwen.qwen3-235b-a22b-2507' => ['Qwen3 235B A22B 2507', ['eu-central-1', 'eu-north-1']],
        'nvidia.nemotron-super-3-120b' => ['NVIDIA Nemotron 3 Super 120B', ['eu-central-1', 'eu-west-1', 'eu-north-1']],
        'nvidia.nemotron-nano-3-30b' => ['NVIDIA Nemotron 3 Nano 30B', ['eu-central-1', 'eu-west-1', 'eu-north-1']],
        'deepseek.v3.2' => ['DeepSeek V3.2', ['eu-north-1']],
    ];

    /** Basis-Adresse des OpenAI-kompatiblen Endpunkts von „bedrock-mantle“ in einer Region. */
    public static function bedrockOffenUrl(string $region): string
    {
        return 'https://bedrock-mantle.' . $region . '.api.aws/v1';
    }

    /** Bezeichnung eines Bedrock-Modells mit den Regionen, in denen es läuft (nur bei den offenen Modellen). */
    public static function bedrockOffenName(string $modell): string
    {
        [$name, $regionen] = self::BEDROCK_OFFEN[$modell];
        return $name . ' – ' . implode(', ', array_map(fn($r) => explode(' ', self::BEDROCK_REGIONEN[$r])[0], $regionen));
    }

    /** Amazon-Nova-Modelle auf Amazon Bedrock über die Converse-Schnittstelle (BedrockConverse, EU-Inferenzprofil): Modell-ID => Bezeichnung. */
    public const BEDROCK_NOVA = [
        'amazon.nova-lite-v1:0' => 'Nova Lite (Amazon, Text und Bilder, günstig)',
    ];

    /** Claude-Modelle auf Amazon Bedrock (Modell-ID => Bezeichnung); nicht jedes ist in jeder Region freigeschaltet. */
    public const BEDROCK_MODELLE = [
        'anthropic.claude-opus-5-5' => 'Claude Opus 5.5 – beste Qualität',
        'anthropic.claude-sonnet-5-5' => 'Claude Sonnet 5.5 – schnell, günstiger',
        'anthropic.claude-haiku-5-5' => 'Claude Haiku 5.5 – am günstigsten',
        'anthropic.claude-opus-5' => 'Claude Opus 5',
        'anthropic.claude-sonnet-5' => 'Claude Sonnet 5',
        'anthropic.claude-opus-4-8' => 'Claude Opus 4.8',
        'anthropic.claude-opus-4-7' => 'Claude Opus 4.7',
    ];

    public static function gibt(string $kennung): bool
    {
        return isset(self::LISTE[$kennung]) || isset(self::EIGENE[$kennung]);
    }

    public static function name(string $kennung): string
    {
        return self::LISTE[$kennung][0] ?? self::EIGENE[$kennung][0] ?? $kennung;
    }

    /** Auswahlliste Kennung => Name. */
    public static function auswahl(): array
    {
        return array_map(fn($a) => $a[0], self::LISTE);
    }

    /** Basis-URL eines Anbieters; beim eigenen Server die geprüfte Adresse der Organisation. */
    public static function url(string $kennung, ?string $eigeneUrl = null): string
    {
        if (!self::gibt($kennung)) {
            throw new EingabeFehler('Bitte einen KI-Anbieter aus der Liste wählen.');
        }
        if ($kennung === 'bedrock') {
            throw new LogicException('Amazon Bedrock nutzt BedrockClaude, nicht KiClient.');
        }
        if ($kennung === 'anthropic') {
            throw new LogicException('Anthropic nutzt AnthropicClaude, nicht KiClient.');
        }
        return $kennung === 'eigen' ? self::eigeneUrlPruefen((string)$eigeneUrl)['url'] : (self::LISTE + self::EIGENE)[$kennung][1];
    }

    /**
     * Prüft die Adresse eines eigenen Servers: nur https, öffentlicher Rechnername, keine internen oder reservierten
     * IP-Adressen (sonst könnte man über den Agent Dienste im Netz des Webservers ansprechen).
     * @return array{url:string, host:string, ip:string}
     */
    public static function eigeneUrlPruefen(string $url): array
    {
        $url = rtrim(trim($url), '/');
        $teile = parse_url($url);
        if ($url === '' || !is_array($teile) || ($teile['scheme'] ?? '') !== 'https' || empty($teile['host']) || isset($teile['user']) || isset($teile['query'])) {
            throw new EingabeFehler('Bitte die Adresse des eigenen Servers mit https:// angeben, z. B. https://ki.beispiel.de/v1.');
        }
        if (isset($teile['port']) && (int)$teile['port'] !== 443) {
            throw new EingabeFehler('Der eigene Server muss über den Standard-Port 443 (https) erreichbar sein.');
        }
        $host = strtolower($teile['host']);
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if ($ips === []) {
            throw new EingabeFehler("Der Rechnername „{$host}“ lässt sich nicht auflösen.");
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new EingabeFehler('Interne oder reservierte Adressen sind für den eigenen Server nicht erlaubt.');
            }
        }
        return ['url' => $url, 'host' => $host, 'ip' => $ips[0]];
    }
}
