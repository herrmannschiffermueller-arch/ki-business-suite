<?php
declare(strict_types=1);

/**
 * Projektplanung aus hsc-ppm je Organisation: Geschäftsfelder mit Kapazität (FTE), Meilensteine, Risiken und
 * Ressourcen (FTE je Projekt, Geschäftsfeld und Quartal). Texte sind verschlüsselt (Tresor::SPALTEN).
 */
final class ProjektPlanung
{
    public const MEILENSTEIN_STATUS = ['offen' => 'Offen', 'erreicht' => 'Erreicht', 'verschoben' => 'Verschoben'];
    public const RISIKO_STATUS = ['offen' => 'Offen', 'geschlossen' => 'Geschlossen'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Prüft, dass das Projekt zur Organisation gehört. */
    private function projektPruefen(int $projektId): void
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_projekte WHERE id = ? AND org_id = ?');
        $stmt->execute([$projektId, $this->orgId]);
        if ((int)$stmt->fetchColumn() === 0) {
            throw new EingabeFehler('Projekt nicht gefunden.');
        }
    }

    private static function text(mixed $wert, string $bezeichnung, int $max, bool $pflicht = true): string
    {
        $t = trim((string)$wert);
        if ($pflicht && $t === '') {
            throw new EingabeFehler("Bitte „{$bezeichnung}“ angeben.");
        }
        if (mb_strlen($t) > $max) {
            throw new EingabeFehler("„{$bezeichnung}“: höchstens $max Zeichen.");
        }
        return $t;
    }

    /** Zahl mit Komma oder Punkt („1,5“), sonst null. */
    private static function zahl(mixed $wert): ?float
    {
        $t = str_replace(',', '.', trim((string)$wert));
        return preg_match('/^\d{1,3}(\.\d)?$/', $t) ? (float)$t : null;
    }

    // ---------- Geschäftsfelder ----------

    /** Geschäftsfelder nach Name, mit Anzahl der Projekte. */
    public function bereiche(): array
    {
        $stmt = $this->pdo->prepare('SELECT b.*, (SELECT COUNT(*) FROM kbs_projekte p WHERE p.bereich_id = b.id AND p.org_id = b.org_id) AS projekte
            FROM kbs_ppm_bereiche b WHERE b.org_id = ?');
        $stmt->execute([$this->orgId]);
        return Tresor::sortieren($stmt->fetchAll(), fn($b) => $b['name']);
    }

    /** id => Name, für Auswahlfelder. */
    public function bereichAuswahl(): array
    {
        return array_column($this->bereiche(), 'name', 'id');
    }

    public function bereich(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_ppm_bereiche WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function bereichSpeichern(?int $id, string $name, string $kapazitaet): int
    {
        $name = self::text($name, 'Name', 100);
        $fte = trim($kapazitaet) === '' ? 0.0 : self::zahl($kapazitaet);
        if ($fte === null) {
            throw new EingabeFehler('Die Kapazität bitte als Zahl in FTE angeben (z. B. 4,5).');
        }
        foreach ($this->bereiche() as $b) {
            if ((int)$b['id'] !== $id && Tresor::normal($b['name']) === Tresor::normal($name)) {
                throw new EingabeFehler("Das Geschäftsfeld „{$name}“ gibt es schon.");
            }
        }
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_ppm_bereiche (org_id, `name`, kapazitaet_fte) VALUES (?, ?, ?)')
                ->execute([$this->orgId, Tresor::zu($this->orgId, $name), $fte]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->bereich($id) ?? throw new EingabeFehler('Geschäftsfeld nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_ppm_bereiche SET `name` = ?, kapazitaet_fte = ? WHERE id = ? AND org_id = ?')
            ->execute([Tresor::zu($this->orgId, $name), $fte, $id, $this->orgId]);
        return $id;
    }

    /** Löscht ein Geschäftsfeld samt seiner Ressourcenplanung; Projekte behalten sich, aber ohne Geschäftsfeld. */
    public function bereichLoeschen(int $id): void
    {
        $this->bereich($id) ?? throw new EingabeFehler('Geschäftsfeld nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_projekte SET bereich_id = NULL WHERE bereich_id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        $this->pdo->prepare('DELETE FROM kbs_ppm_bereiche WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Meilensteine ----------

    public function meilensteine(int $projektId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_ppm_meilensteine WHERE org_id = ? AND projekt_id = ? ORDER BY plan_datum, id');
        $stmt->execute([$this->orgId, $projektId]);
        return $stmt->fetchAll();
    }

    public function meilenstein(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_ppm_meilensteine WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function meilensteinSpeichern(int $projektId, ?int $id, array $d): int
    {
        $this->projektPruefen($projektId);
        $titel = self::text($d['titel'] ?? '', 'Titel', 200);
        $plan = datumEingabe((string)($d['plan_datum'] ?? ''), 'Plandatum', true);
        $ist = datumEingabe((string)($d['ist_datum'] ?? ''), 'Ist-Datum');
        $status = (string)($d['status'] ?? 'offen');
        if (!isset(self::MEILENSTEIN_STATUS[$status])) {
            throw new EingabeFehler('Unbekannter Status des Meilensteins.');
        }
        if ($status === 'erreicht' && $ist === null) {
            $ist = date('Y-m-d');
        }
        $w = [Tresor::zu($this->orgId, $titel), $plan, $ist, $status];
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_ppm_meilensteine (org_id, projekt_id, titel, plan_datum, ist_datum, status) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $projektId, ...$w]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->vorhanden('kbs_ppm_meilensteine', $id, 'Meilenstein');
        $this->pdo->prepare('UPDATE kbs_ppm_meilensteine SET titel = ?, plan_datum = ?, ist_datum = ?, status = ? WHERE id = ? AND projekt_id = ? AND org_id = ?')
            ->execute([...$w, $id, $projektId, $this->orgId]);
        return $id;
    }

    public function meilensteinLoeschen(int $id): void
    {
        $this->vorhanden('kbs_ppm_meilensteine', $id, 'Meilenstein');
        $this->pdo->prepare('DELETE FROM kbs_ppm_meilensteine WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Risiken ----------

    /** Risiken mit score = Wahrscheinlichkeit × Auswirkung, offene zuerst, dann nach Score. */
    public function risiken(int $projektId): array
    {
        $stmt = $this->pdo->prepare("SELECT *, wahrscheinlichkeit * auswirkung AS score FROM kbs_ppm_risiken WHERE org_id = ? AND projekt_id = ?
            ORDER BY status = 'geschlossen', score DESC, id");
        $stmt->execute([$this->orgId, $projektId]);
        return $stmt->fetchAll();
    }

    public function risikoSpeichern(int $projektId, ?int $id, array $d): int
    {
        $this->projektPruefen($projektId);
        $titel = self::text($d['titel'] ?? '', 'Risiko', 200);
        $massnahme = self::text($d['massnahme'] ?? '', 'Maßnahme', 2000, false);
        $wk = (string)($d['wahrscheinlichkeit'] ?? '3');
        $aw = (string)($d['auswirkung'] ?? '3');
        if (!preg_match('/^[1-5]$/', $wk) || !preg_match('/^[1-5]$/', $aw)) {
            throw new EingabeFehler('Wahrscheinlichkeit und Auswirkung müssen zwischen 1 und 5 liegen.');
        }
        $status = (string)($d['status'] ?? 'offen');
        if (!isset(self::RISIKO_STATUS[$status])) {
            throw new EingabeFehler('Unbekannter Status des Risikos.');
        }
        $w = [Tresor::zu($this->orgId, $titel), (int)$wk, (int)$aw, $massnahme === '' ? null : Tresor::zu($this->orgId, $massnahme), $status];
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_ppm_risiken (org_id, projekt_id, titel, wahrscheinlichkeit, auswirkung, massnahme, status) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $projektId, ...$w]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->vorhanden('kbs_ppm_risiken', $id, 'Risiko');
        $this->pdo->prepare('UPDATE kbs_ppm_risiken SET titel = ?, wahrscheinlichkeit = ?, auswirkung = ?, massnahme = ?, status = ? WHERE id = ? AND projekt_id = ? AND org_id = ?')
            ->execute([...$w, $id, $projektId, $this->orgId]);
        return $id;
    }

    public function risikoLoeschen(int $id): void
    {
        $this->vorhanden('kbs_ppm_risiken', $id, 'Risiko');
        $this->pdo->prepare('DELETE FROM kbs_ppm_risiken WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Ressourcen ----------

    public function ressourcen(int $projektId): array
    {
        $stmt = $this->pdo->prepare('SELECT r.*, b.name AS bereich FROM kbs_ppm_ressourcen r JOIN kbs_ppm_bereiche b ON b.id = r.bereich_id
            WHERE r.org_id = ? AND r.projekt_id = ? ORDER BY r.quartal, r.id');
        $stmt->execute([$this->orgId, $projektId]);
        return $stmt->fetchAll();
    }

    public function ressourceSpeichern(int $projektId, ?int $id, array $d): int
    {
        $this->projektPruefen($projektId);
        $bereichId = (int)($d['bereich_id'] ?? 0);
        $this->bereich($bereichId) ?? throw new EingabeFehler('Bitte ein Geschäftsfeld wählen.');
        $quartal = strtoupper(trim((string)($d['quartal'] ?? '')));
        if (!preg_match('/^\d{4}-Q[1-4]$/', $quartal)) {
            throw new EingabeFehler('Das Quartal bitte im Format JJJJ-Qn angeben (z. B. 2027-Q1).');
        }
        $fte = self::zahl($d['fte'] ?? '');
        if ($fte === null || $fte <= 0) {
            throw new EingabeFehler('FTE bitte als Zahl größer als 0 angeben (z. B. 1,5).');
        }
        $doppelt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_ppm_ressourcen WHERE projekt_id = ? AND bereich_id = ? AND quartal = ? AND id <> ?');
        $doppelt->execute([$projektId, $bereichId, $quartal, $id ?? 0]);
        if ((int)$doppelt->fetchColumn() > 0) {
            throw new EingabeFehler('Für dieses Geschäftsfeld und Quartal gibt es schon einen Eintrag – bitte diesen ändern.');
        }
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_ppm_ressourcen (org_id, projekt_id, bereich_id, quartal, fte) VALUES (?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $projektId, $bereichId, $quartal, $fte]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->vorhanden('kbs_ppm_ressourcen', $id, 'Ressourceneintrag');
        $this->pdo->prepare('UPDATE kbs_ppm_ressourcen SET bereich_id = ?, quartal = ?, fte = ? WHERE id = ? AND projekt_id = ? AND org_id = ?')
            ->execute([$bereichId, $quartal, $fte, $id, $projektId, $this->orgId]);
        return $id;
    }

    public function ressourceLoeschen(int $id): void
    {
        $this->vorhanden('kbs_ppm_ressourcen', $id, 'Ressourceneintrag');
        $this->pdo->prepare('DELETE FROM kbs_ppm_ressourcen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /**
     * Quartale (JJJJ-Qn), die der Zeitraum berührt. Ohne Start oder Ende: vom laufenden Quartal (bzw. Start) vier
     * Quartale weiter. Höchstens 40 Quartale.
     *
     * @return list<string>
     */
    public static function quartale(?string $start, ?string $ende): array
    {
        $von = $start ?: date('Y-m-d');
        $bis = $ende ?: date('Y-m-d', strtotime($von . ' +12 months'));
        if ($bis < $von) {
            $bis = $von;
        }
        $jahr = (int)substr($von, 0, 4);
        $q = intdiv((int)substr($von, 5, 2) - 1, 3) + 1;
        $endJahr = (int)substr($bis, 0, 4);
        $endQ = intdiv((int)substr($bis, 5, 2) - 1, 3) + 1;
        $liste = [];
        while (($jahr < $endJahr || ($jahr === $endJahr && $q <= $endQ)) && count($liste) < 40) {
            $liste[] = sprintf('%d-Q%d', $jahr, $q);
            if (++$q > 4) {
                $q = 1;
                $jahr++;
            }
        }
        return $liste;
    }

    private function vorhanden(string $tabelle, int $id, string $bezeichnung): void
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM $tabelle WHERE id = ? AND org_id = ?");
        $stmt->execute([$id, $this->orgId]);
        if ((int)$stmt->fetchColumn() === 0) {
            throw new EingabeFehler("$bezeichnung nicht gefunden.");
        }
    }
}
