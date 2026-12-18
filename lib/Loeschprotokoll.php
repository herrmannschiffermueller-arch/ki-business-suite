<?php
declare(strict_types=1);

/**
 * Löschprotokoll der Organisationen, die der Betreiber ohne Kündigung sofort löscht: abgelaufene Testkonten, Konten ohne
 * gebuchte Pakete und von Hand gelöschte Kunden (Tabelle kbs_loeschprotokoll). Mit Kündigung steht es in kbs_kuendigungen.
 * Gespeichert werden nur Angaben zur Organisation, keine zum Kunden-Administrator.
 */
final class Loeschprotokoll
{
    public const ARTEN = ['testkonto' => 'Testkonto', 'altbestand' => 'Ohne Pakete', 'manuell' => 'Manuell'];

    public function __construct(private PDO $pdo)
    {
    }

    /** $org ist die Zeile aus kbs_organisationen, $durch der Benutzername des Plattform-Administrators. */
    public function eintragen(array $org, string $art, string $durch, int $jetzt): void
    {
        $testBis = $art === 'testkonto' ? Apps::testBis($org) : null;
        $this->pdo->prepare('INSERT INTO kbs_loeschprotokoll (organisation_id, kennung, org_name, art, test_bis, geloescht_am, geloescht_durch)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
            (int)$org['id'], (string)$org['kennung'], Krypto::verschluesseln((string)$org['name']), $art,
            $testBis === null ? null : date('Y-m-d H:i:s', $testBis), date('Y-m-d H:i:s', $jetzt), $durch,
        ]);
    }

    /** Alle Einträge, neueste zuerst, org_name entschlüsselt. */
    public function liste(): array
    {
        $zeilen = $this->pdo->query('SELECT * FROM kbs_loeschprotokoll ORDER BY geloescht_am DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($zeilen as &$z) {
            $z['org_name'] = (string)Krypto::entschluesseln((string)$z['org_name']);
        }
        return $zeilen;
    }

    /** Entfernt Einträge, die älter als Kuendigung::PROTOKOLL_JAHRE sind. @return int Anzahl */
    public function bereinigen(int $jetzt): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM kbs_loeschprotokoll WHERE geloescht_am < ?');
        $stmt->execute([date('Y-m-d H:i:s', (int)strtotime('-' . Kuendigung::PROTOKOLL_JAHRE . ' years', $jetzt))]);
        return $stmt->rowCount();
    }
}
