<?php
declare(strict_types=1);

/** Kontenplan der Doppelten Buchführung je Organisation (SKR03 oder SKR04, siehe Kontenrahmen). */
final class DpKonten
{
    public const ARTEN = ['aktiv', 'passiv', 'aufwand', 'ertrag', 'neutral'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Kontonummer am Anfang einer Eingabe wie „1200 Forderungen“; sonst null. */
    public static function nummerAusText(string $text): ?string
    {
        return preg_match('/^\s*(\d{4,5})(?:\s|$)/', $text, $m) ? $m[1] : null;
    }

    public function liste(string $suche = '', bool $nurAktive = false): array
    {
        $sql = 'SELECT * FROM kbs_dp_konten WHERE org_id = ?';
        $p = [$this->orgId];
        $suche = trim($suche);
        if ($suche !== '') {
            $sql .= ' AND (nummer LIKE ? OR bezeichnung LIKE ?)';
            $p[] = $suche . '%';
            $p[] = '%' . $suche . '%';
        }
        if ($nurAktive) {
            $sql .= ' AND aktiv = 1';
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY nummer');
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    public function nachNummer(string $nummer): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_konten WHERE nummer = ? AND org_id = ?');
        $stmt->execute([$nummer, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_konten WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function nachUstSchluessel(string $schluessel): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_konten WHERE ust_schluessel = ? AND org_id = ?');
        $stmt->execute([$schluessel, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function anlegen(string $nummer, string $bezeichnung, string $art): int
    {
        if (!preg_match('/^\d{4,5}$/', $nummer)) {
            throw new EingabeFehler('Die Kontonummer muss aus 4 oder 5 Ziffern bestehen.');
        }
        $bezeichnung = trim($bezeichnung);
        if ($bezeichnung === '' || mb_strlen($bezeichnung) > 255) {
            throw new EingabeFehler('Die Bezeichnung darf nicht leer und höchstens 255 Zeichen lang sein.');
        }
        if (!in_array($art, self::ARTEN, true)) {
            throw new EingabeFehler('Unbekannte Kontoart.');
        }
        $klasse = (int)$nummer[0];
        $rahmen = Kontenrahmen::fuerOrgId($this->pdo, $this->orgId);
        $arten = Kontenrahmen::artenJeKlasse($rahmen);
        if (!isset($arten[$klasse])) {
            throw new EingabeFehler("Die Kontenklasse $klasse gibt es im " . Kontenrahmen::name($rahmen) . ' nicht.');
        }
        if (!in_array($art, $arten[$klasse], true)) {
            throw new EingabeFehler("Die Art „{$art}“ passt nicht zur Kontenklasse {$klasse} (erlaubt: " . implode(', ', $arten[$klasse]) . ').');
        }
        if ($this->nachNummer($nummer) !== null) {
            throw new EingabeFehler("Das Konto $nummer gibt es bereits.");
        }
        $this->pdo->prepare('INSERT INTO kbs_dp_konten (org_id, nummer, bezeichnung, klasse, art) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $nummer, $bezeichnung, $klasse, $art]);
        return (int)$this->pdo->lastInsertId();
    }

    public function aendern(int $id, string $bezeichnung, bool $aktiv): void
    {
        $bezeichnung = trim($bezeichnung);
        if ($bezeichnung === '' || mb_strlen($bezeichnung) > 255) {
            throw new EingabeFehler('Die Bezeichnung darf nicht leer und höchstens 255 Zeichen lang sein.');
        }
        $this->pdo->prepare('UPDATE kbs_dp_konten SET bezeichnung = ?, aktiv = ? WHERE id = ? AND org_id = ?')
            ->execute([$bezeichnung, $aktiv ? 1 : 0, $id, $this->orgId]);
    }
}
