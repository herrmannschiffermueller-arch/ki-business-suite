<?php
declare(strict_types=1);

/**
 * Zugelassene KI-Anbieter für den KI-Assistenten. Regel: Das Modell ist Open-Weight oder wird in der EU betrieben.
 * Ausnahme für alle Organisationen: Claude direkt bei Anthropic (USA, eigener Schlüssel der Organisation).
 * Venice (USA) gibt es für alle mit den Medienmodellen GPT Image und Kling; Chat und weitere Videomodelle von Venice
 * nur für die Organisation des Betreibers (KBS_EIGENE_ORG, EIGENE). Venice sieht nie Daten der Organisation (nurChat).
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
        'mistral' => ['Mistral AI – EU-Endpunkt (Paris)', 'https://api.eu.mistral.ai/v1',
            'Französischer Anbieter, Verarbeitung über den EU-Endpunkt in der EU. Bitte mit bezahltem Tarif (Scale) nutzen: Im kostenlosen Experiment-Tarif kann Mistral Eingaben zum Training verwenden.',
            'mistral-large-latest'],
        'ionos' => ['IONOS AI Model Hub (Berlin)', 'https://openai.inference.de-txl.ionos.com/v1',
            'Open-Weight-Modelle in deutschen Rechenzentren. Als Schlüssel dient ein IONOS-API-Token. Werkzeugaufrufe beherrschen nicht alle Modelle – siehe Modellkarte.', ''],
        'stackit' => ['STACKIT AI Model Serving (Deutschland)', 'https://api.openai-compat.model-serving.eu01.onstackit.cloud/v1',
            'Open-Weight-Modelle in deutschen Rechenzentren. Als Schlüssel dient das AI-Model-Serving-Token. Bitte ein Chat-Modell mit Werkzeugaufrufen wählen.', ''],
        'scaleway' => ['Scaleway Generative APIs (Paris)', 'https://api.scaleway.ai/v1',
            'Open-Weight-Modelle in französischen Rechenzentren. Als Schlüssel dient der geheime Teil eines Scaleway-API-Schlüssels.', ''],
        'ovh' => ['OVHcloud AI Endpoints (Frankreich)', 'https://oai.endpoints.kepler.ai.cloud.ovh.net/v1',
            'Open-Weight-Modelle in französischen Rechenzentren. Werkzeugaufrufe nur mit Modellen, die laut Katalog „Function Calling“ unterstützen.', ''],
        'openrouter' => ['OpenRouter – nur Open-Weight-Modelle', 'https://openrouter.ai/api/v1',
            'Zugang zu vielen Open-Weight-Modellen (z. B. Llama, Qwen, DeepSeek, Mistral, Gemma, gpt-oss) über einen Schlüssel. Zugelassen und auswählbar sind nur Modelle mit offenen Gewichten und Werkzeugaufrufen; jede Anfrage geht nur an Betreiber, die Eingaben nicht speichern und nicht zum Training nutzen (Zero Data Retention). OpenRouter sitzt in den USA, die Betreiber teils außerhalb der EU – für personenbezogene Daten bitte vorher prüfen, ob das für euch passt.',
            ''],
        'bedrock' => ['Claude über Amazon Bedrock (EU-Region)', '',
            'Claude-Modelle von Anthropic, betrieben von AWS in Irland oder Stockholm – die Anfragen bleiben in der gewählten Region. Als Schlüssel dient ein Amazon-Bedrock-API-Schlüssel; den Modellzugriff in der AWS-Konsole freischalten.',
            'anthropic.claude-opus-5-5'],
        'anthropic' => ['Claude direkt bei Anthropic (USA)', '',
            'Claude über die API von Anthropic mit eurem eigenen Schlüssel; die Daten werden in den USA verarbeitet, also nicht in der EU. Mit dem Baustein „Websuche“ sucht Claude mit der Websuche von Anthropic. Vertrag und Auftragsverarbeitung schließt ihr mit Anthropic – für personenbezogene Daten bitte vorher prüfen, ob das für euch passt.',
            'claude-opus-5-5'],
        'venice' => ['Venice.ai', 'https://api.venice.ai/api/v1',
            'Bilder mit GPT Image 2.6 und Videos mit Kling 4.0 Flash, mit eurem eigenen Venice-Schlüssel. Venice bekommt nur die Beschreibung und beim Video das Startbild – keine Daten der Organisation. Venice ist ein Anbieter aus den USA; für Bilder mit erkennbaren Personen bitte vorher prüfen, ob das für euch passt. Für „Mit KI-Modell“ braucht ihr zusätzlich einen Anbieter für den Chat.',
            'gpt-image-2-6-flare'],
        'eigen' => ['Eigener Server (Ollama, vLLM o. Ä.)', '',
            'Für selbst betriebene Open-Weight-Modelle mit OpenAI-kompatibler Schnittstelle. Adresse mit https:// und /v1, öffentlich erreichbar (keine internen Adressen).', ''],
    ];

    /** Für die Organisation des Betreibers (AgentBausteine::eigeneOrg) erweiterte Fassung eines Anbieters, Aufbau wie LISTE. */
    public const EIGENE = [
        'venice' => ['Venice.ai – Chat, Websuche, Bild und Video', 'https://api.venice.ai/api/v1',
            'Wenig gefilterte Chat-Modelle sowie Bild- und Videoerzeugung über Venice. Venice bekommt nie Daten der Organisation, Mails oder Google und ist nie Standardmodell; für Bild und Video gehen nur die Beschreibung und das Startbild dorthin. Chat-Modelle sowie Seedance und HappyWan gibt es nur für eure Organisation.',
            'glm-5-3-flash-uncensored'],
    ];

    /** Modelle bei Venice (Modell-ID => Bezeichnung). */
    public const VENICE_MODELLE = [
        'glm-5-3-flash-uncensored' => 'GLM 5.3 Flash Uncensored – nur Chat und Websuche',
        'kimi-k3-1-pro' => 'Kimi K3.1 Pro – nur Chat und Websuche',
        self::BILD_MODELL => 'GPT Image 2.6 Flare – Bild (kostet Venice-Guthaben)',
        self::VIDEO_MODELL => 'Seedance 2.5 Flash – Video aus Startbild (kostet Venice-Guthaben)',
        self::HAPPYWAN_MODELL => 'HappyWan – Video aus Startbild (kostet Venice-Guthaben)',
        self::KLING_MODELL => 'Kling 4.0 Flash – Video aus Startbild (kostet Venice-Guthaben)',
    ];

    /** Venice-Modelle, die jede Organisation wählen kann; die übrigen nur die des Betreibers. */
    private const VENICE_FUER_ALLE = [self::BILD_MODELL, self::KLING_MODELL];

    /** Die für diese Organisation zugelassenen Venice-Modelle (Modell-ID => Bezeichnung). */
    public static function veniceModelle(array $org): array
    {
        return AgentBausteine::eigeneOrg($org) ? self::VENICE_MODELLE : array_intersect_key(self::VENICE_MODELLE, array_flip(self::VENICE_FUER_ALLE));
    }

    public const BILD_MODELL = 'gpt-image-2-6-flare';
    /** Standard-Videomodell; gilt auch für Aufträge aus der Zeit vor der Modellwahl. */
    public const VIDEO_MODELL = 'seedance-2-5-flash-image-to-video-basic';
    public const HAPPYWAN_MODELL = 'happywan-image-to-video';
    public const KLING_MODELL = 'kling-v4-flash-image-to-video';

    /** Videomodelle (Bild zu Video) bei Venice: Modell-ID => Kurzname für Freigabe und Meldungen. */
    public const VIDEO_MODELLE = [
        self::VIDEO_MODELL => 'Seedance',
        self::HAPPYWAN_MODELL => 'HappyWan',
        self::KLING_MODELL => 'Kling',
    ];

    /** 'bild' oder 'video' bei den Medienmodellen von Venice (Modellname ohne Anbieter), sonst null. */
    public static function medienArt(string $modell): ?string
    {
        return match ($modell) {
            self::BILD_MODELL => 'bild',
            self::VIDEO_MODELL, self::HAPPYWAN_MODELL, self::KLING_MODELL => 'video',
            default => null,
        };
    }

    /** Ob die Organisation mindestens ein Videomodell eingerichtet hat (Startbild wählen). */
    public static function videoErlaubt(int $orgId, ?PDO $pdo = null): bool
    {
        foreach (array_keys(self::VIDEO_MODELLE) as $modell) {
            if (KiModelle::erlaubt($orgId, KiModelle::id('venice', $modell), $pdo)) {
                return true;
            }
        }
        return false;
    }

    /** Anbieter, die nur chatten und im Internet suchen dürfen: ohne Daten, Postfächer, Google und nie als Standardmodell. */
    public static function nurChat(string $anbieter): bool
    {
        return $anbieter === 'venice';
    }

    /** Claude-Modelle bei Anthropic (Modell-ID => Bezeichnung). */
    public const ANTHROPIC_MODELLE = [
        'claude-opus-5-5' => 'Claude Opus 5.5',
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5 – schnell, günstiger',
        'claude-haiku-5-5' => 'Claude Haiku 5.5 – am günstigsten',
        'claude-fable-5-2' => 'Claude Fable 5.2 – am leistungsfähigsten, teurer',
    ];

    /** Die für diese Organisation zugelassenen Anbieter. */
    public static function fuerOrg(array $org): array
    {
        return AgentBausteine::eigeneOrg($org) ? array_replace(self::LISTE, self::EIGENE) : self::LISTE;
    }

    /**
     * EU-Regionen, in denen Bedrock Claude über „bedrock-mantle“ mit der einfachen Modell-ID nur in der Region verarbeitet
     * (keine globale oder geografische Weiterleitung).
     */
    public const BEDROCK_REGIONEN = ['eu-west-1' => 'Irland (eu-west-1)', 'eu-north-1' => 'Stockholm (eu-north-1)'];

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
