<?php
declare(strict_types=1);

/**
 * Chat-Client für den Anbieter „Modelle über Amazon Bedrock“: Claude-Modelle (anthropic.…) laufen über die Messages-API
 * (BedrockClaude), alle anderen Modelle über den OpenAI-kompatiblen Chat-Completions-Endpunkt von „bedrock-mantle“
 * (KiClient) in derselben EU-Region mit demselben Bedrock-API-Schlüssel.
 */
final class BedrockWahl implements KiModell
{
    /** @param callable|null $transport für Tests (wie bei KiClient) */
    /** @param array{kennung:string,geheim:string}|null $aws IAM-Zugang für Claude (Signatur statt Schlüssel) */
    public function __construct(private string $region, private string $schluessel, private $transport = null, private ?array $aws = null, private int $frist = 170)
    {
        if (!isset(KiAnbieter::BEDROCK_REGIONEN[$region])) {
            throw new EingabeFehler('Bitte eine der angebotenen EU-Regionen für Amazon Bedrock wählen.');
        }
    }

    public function nachricht(array $anfrage): array
    {
        $modell = (string)($anfrage['model'] ?? '');
        if (str_starts_with($modell, 'anthropic.')) {
            return (new BedrockClaude($this->region, $this->schluessel, $this->transport, $this->aws, $this->frist))->nachricht($anfrage);
        }
        if (isset(KiAnbieter::BEDROCK_NOVA[$modell])) {
            return (new BedrockConverse($this->region, $this->schluessel, $this->transport, $this->aws, $this->frist))->nachricht($anfrage);
        }
        $regionen = KiAnbieter::BEDROCK_OFFEN[$modell][1] ?? null;
        if ($regionen === null) {
            throw new EingabeFehler('Dieses Modell gibt es bei Amazon Bedrock hier nicht.');
        }
        if (!in_array($this->region, $regionen, true)) {
            throw new EingabeFehler(KiAnbieter::BEDROCK_OFFEN[$modell][0] . ' ist in der Region ' . KiAnbieter::BEDROCK_REGIONEN[$this->region] . ' nicht verfügbar. Bitte die Region ändern oder ein anderes Modell wählen.');
        }
        return (new KiClient('bedrock', KiAnbieter::bedrockOffenUrl($this->region), $this->schluessel, $this->transport, null, $this->frist))->nachricht($anfrage);
    }
}
