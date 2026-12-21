<?php
declare(strict_types=1);

/** Dateien zu einer Ausschreibung. Wie Gewichte und Unterlagen lassen sie sich nur im Entwurf ändern. */
final class AusschreibungDateien extends EinkaufDateien
{
    protected const TABELLE = 'kbs_einkauf_aus_dateien';
    protected const SPALTE = 'ausschreibung_id';
    protected const ORDNER = 'ausschreibung-dateien';

    protected function aenderbarPflicht(int $bezugId): void
    {
        $a = (new Ausschreibungen($this->pdo, $this->orgId))->nachId($bezugId) ?? throw new EingabeFehler('Ausschreibung nicht gefunden.');
        if ($a['status'] !== 'entwurf') {
            throw new EingabeFehler('Nach der Veröffentlichung lassen sich die Dateien nicht mehr ändern.');
        }
    }
}
