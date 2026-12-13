<?php
declare(strict_types=1);

/** Fortlaufende Nummern je Organisation, Bereich und Jahr – atomar per LAST_INSERT_ID-Kniff. */
final class Zaehler
{
    public static function naechste(PDO $pdo, int $orgId, string $bereich, int $jahr): int
    {
        $pdo->prepare('INSERT INTO kbs_zaehler (org_id, bereich, jahr, letzte_nummer) VALUES (?, ?, ?, LAST_INSERT_ID(1))
                       ON DUPLICATE KEY UPDATE letzte_nummer = LAST_INSERT_ID(letzte_nummer + 1)')
            ->execute([$orgId, $bereich, $jahr]);
        return (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    }
}
