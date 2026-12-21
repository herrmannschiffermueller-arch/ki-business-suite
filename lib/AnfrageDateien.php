<?php
declare(strict_types=1);

/** Dateien zu einer Anfrage. Änderbar, solange die Anfrage offen ist. */
final class AnfrageDateien extends EinkaufDateien
{
    protected const TABELLE = 'kbs_einkauf_anf_dateien';
    protected const SPALTE = 'anfrage_id';
    protected const ORDNER = 'anfrage-dateien';

    protected function aenderbarPflicht(int $bezugId): void
    {
        $a = (new Anfragen($this->pdo, $this->orgId))->nachId($bezugId) ?? throw new EingabeFehler('Anfrage nicht gefunden.');
        if ($a['status'] !== 'offen') {
            throw new EingabeFehler('Bei einer abgeschlossenen Anfrage lassen sich die Dateien nicht mehr ändern.');
        }
    }
}
