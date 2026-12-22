<?php
declare(strict_types=1);

/** Für die E-Rechnung fehlen Angaben; jede nennt, wo sie einzutragen ist. */
class ERechnungFehlt extends EingabeFehler
{
    /** @param list<string> $felder */
    public function __construct(public readonly array $felder)
    {
        parent::__construct('Für die E-Rechnung fehlt: ' . implode('; ', $felder) . '.');
    }
}
