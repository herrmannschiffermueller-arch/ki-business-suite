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

    /**
     * Belegnummer einer Buchung zu einer Rechnung: deren Nummer (RE-…, ER-…). Belegnummern sind je Organisation eindeutig,
     * deshalb bekommen weitere Buchungen zur selben Rechnung (je Steuersatz, Forderung und Zahlung) -2, -3 usw. angehängt.
     */
    public static function belegZu(PDO $pdo, int $orgId, string $tabelle, string $nummer): string
    {
        if (!in_array($tabelle, ['kbs_euer_buchungen', 'kbs_dp_buchungen'], true)) {
            throw new InvalidArgumentException('Unbekannte Buchungstabelle.');
        }
        $da = $pdo->prepare("SELECT 1 FROM $tabelle WHERE org_id = ? AND belegnummer = ?");
        for ($i = 1; ; $i++) {
            $beleg = $i === 1 ? $nummer : "$nummer-$i";
            $da->execute([$orgId, $beleg]);
            if ($da->fetchColumn() === false) {
                return $beleg;
            }
        }
    }
}
