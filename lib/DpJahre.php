<?php
declare(strict_types=1);

/** Geschäftsjahre der Doppelten Buchführung je Organisation. */
final class DpJahre
{
    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    public function anlegen(int $jahr): int
    {
        if ($jahr < 1990 || $jahr > 2100) {
            throw new EingabeFehler('Das Jahr muss zwischen 1990 und 2100 liegen.');
        }
        if ($this->nachJahr($jahr) !== null) {
            throw new EingabeFehler("Das Geschäftsjahr {$jahr} gibt es bereits.");
        }
        $this->pdo->prepare('INSERT INTO kbs_dp_jahre (org_id, jahr, von, bis) VALUES (?, ?, ?, ?)')
            ->execute([$this->orgId, $jahr, "$jahr-01-01", "$jahr-12-31"]);
        return (int)$this->pdo->lastInsertId();
    }

    public function liste(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_jahre WHERE org_id = ? ORDER BY jahr DESC');
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_jahre WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function nachJahr(int $jahr): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_jahre WHERE jahr = ? AND org_id = ?');
        $stmt->execute([$jahr, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function fuerDatum(string $datum): ?array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_dp_jahre WHERE org_id = ? AND ? BETWEEN von AND bis');
        $stmt->execute([$this->orgId, $datum]);
        return $stmt->fetch() ?: null;
    }

    /** Hält alle Geschäftsjahre bis zum Ende der Transaktion fest (Abschluss, Vortrag); Buchungen warten so lange. */
    public function sperren(): void
    {
        $this->pdo->prepare('SELECT id FROM kbs_dp_jahre WHERE org_id = ? FOR UPDATE')->execute([$this->orgId]);
    }

    public function setzeSperre(int $id, bool $gesperrt): void
    {
        $this->pdo->prepare('UPDATE kbs_dp_jahre SET gesperrt = ? WHERE id = ? AND org_id = ?')->execute([$gesperrt ? 1 : 0, $id, $this->orgId]);
    }
}
