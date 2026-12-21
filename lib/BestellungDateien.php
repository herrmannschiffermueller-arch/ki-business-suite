<?php
declare(strict_types=1);

/** Dateien zu einer Bestellung. Wie Positionen und Bemerkung lassen sie sich nur im Entwurf ändern. */
final class BestellungDateien extends EinkaufDateien
{
    protected const TABELLE = 'kbs_einkauf_best_dateien';
    protected const SPALTE = 'bestellung_id';
    protected const ORDNER = 'bestellung-dateien';

    protected function aenderbarPflicht(int $bezugId): void
    {
        $b = (new Bestellungen($this->pdo, $this->orgId))->nachId($bezugId) ?? throw new EingabeFehler('Bestellung nicht gefunden.');
        if ($b['status'] !== 'entwurf') {
            throw new EingabeFehler('Nur im Entwurf lassen sich die Dateien ändern.');
        }
    }
}
