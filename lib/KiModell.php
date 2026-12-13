<?php
declare(strict_types=1);

/**
 * Sprachmodell für den KI-Assistenten. Anfrage und Antwort im internen Format des Agents:
 * Anfrage: model, max_tokens, system, tools (name, description, input_schema), messages (role, content als Text oder
 * Blöcke text / tool_use / tool_result). Antwort: content (Blöcke text / tool_use), stop_reason (tool_use | end_turn).
 * KiClient übersetzt das für OpenAI-kompatible Anbieter; Tests setzen eine Attrappe ein.
 */
interface KiModell
{
    /** @throws EingabeFehler mit verständlicher Meldung */
    public function nachricht(array $anfrage): array;
}
