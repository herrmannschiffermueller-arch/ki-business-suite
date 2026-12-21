<?php
declare(strict_types=1);

/** Dateien zu einem Vertrag (unterschriebene Fassung, Anlagen, Nachträge). Änderbar, solange es den Vertrag gibt. */
final class VertragDateien extends EinkaufDateien
{
    protected const TABELLE = 'kbs_einkauf_vertrag_dateien';
    protected const SPALTE = 'vertrag_id';
    protected const ORDNER = 'vertrag-dateien';

    protected function aenderbarPflicht(int $bezugId): void
    {
        (new Vertraege($this->pdo, $this->orgId))->nachId($bezugId) ?? throw new EingabeFehler('Vertrag nicht gefunden.');
    }
}
