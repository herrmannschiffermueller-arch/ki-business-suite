<?php
declare(strict_types=1);

/**
 * Kassenbuch: nur lesende Sicht auf die Bargeld-Bewegungen der FIBU (EÜR: Konten der Art „Kasse“,
 * Doppik: Konten im Kassenbereich des Kontenrahmens) mit laufendem Bestand. Erfasst wird in der FIBU.
 */
final class Kassenbuch
{
    private int $orgId;

    public function __construct(private PDO $pdo, private array $org)
    {
        $this->orgId = (int)$org['id'];
    }

    private function doppik(): bool
    {
        return ($this->org['fibu_modus'] ?? null) === 'doppik';
    }

    /** Kassen der Organisation als [Konto-ID => Name]. */
    public function kassen(): array
    {
        if (!$this->doppik()) {
            $kassen = array_filter((new Euer($this->pdo, $this->orgId))->konten(), fn($k) => $k['art'] === 'kasse');
            usort($kassen, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
            return array_column($kassen, 'name', 'id');
        }
        $rahmen = Kontenrahmen::fuerOrgId($this->pdo, $this->orgId);
        [$von, $bis] = Kontenrahmen::kassenBereich($rahmen);
        $stmt = $this->pdo->prepare(
            'SELECT k.id, k.nummer, k.bezeichnung, EXISTS(SELECT 1 FROM kbs_dp_zeilen z WHERE z.konto_id = k.id) AS bebucht
             FROM kbs_dp_konten k WHERE k.org_id = ? AND k.nummer BETWEEN ? AND ? AND CHAR_LENGTH(k.nummer) = 4 ORDER BY k.nummer'
        );
        $stmt->execute([$this->orgId, $von, $bis]);
        $kassen = [];
        foreach ($stmt->fetchAll() as $k) {
            // Der Kontenplan bringt Nebenkassen mit: ohne Buchung blieben sie nur leere Auswahl
            if ((int)$k['bebucht'] === 1 || $k['nummer'] === Kontenrahmen::konto($rahmen, 'kasse')) {
                $kassen[(int)$k['id']] = $k['nummer'] . ' ' . $k['bezeichnung'];
            }
        }
        return $kassen;
    }

    /**
     * Kassenbuch eines Jahres oder Monats ($monat 1–12, 0 = ganzes Jahr). Beträge in Cent.
     * „negativ“ bezieht sich auf den Stand am Tagesende.
     */
    public function lies(int $jahr, int $kontoId, int $monat = 0): array
    {
        if (!isset($this->kassen()[$kontoId])) {
            throw new EingabeFehler('Die Kasse wurde nicht gefunden.');
        }
        $monat = $monat >= 1 && $monat <= 12 ? $monat : 0;
        $von = sprintf('%04d-%02d-01', $jahr, $monat ?: 1);
        $bis = $monat ? (new DateTimeImmutable($von))->modify('last day of this month')->format('Y-m-d') : "$jahr-12-31";

        [$anfang, $bewegungen, $fehlt] = $this->doppik() ? $this->ausDoppik($jahr, $kontoId) : $this->ausEuer($kontoId);

        $zeilen = [];
        $einnahmen = $ausgaben = 0;
        foreach ($bewegungen as $b) {
            if ($b['datum'] < $von) {
                $anfang += $b['ein'] - $b['aus'];
            } elseif ($b['datum'] <= $bis) {
                $zeilen[] = $b;
                $einnahmen += $b['ein'];
                $ausgaben += $b['aus'];
            }
        }
        $bestand = $anfang;
        $negativ = $anfang < 0;
        foreach ($zeilen as $i => $z) {
            $bestand += $z['ein'] - $z['aus'];
            $tagesende = ($zeilen[$i + 1]['datum'] ?? null) !== $z['datum'];
            $zeilen[$i]['bestand'] = $bestand;
            $zeilen[$i]['negativ'] = $tagesende && $bestand < 0;
            $negativ = $negativ || $zeilen[$i]['negativ'];
        }
        return ['von' => $von, 'bis' => $bis, 'anfang' => $anfang, 'einnahmen' => $einnahmen, 'ausgaben' => $ausgaben,
            'ende' => $bestand, 'zeilen' => $zeilen, 'negativ' => $negativ, 'eroeffnung_fehlt' => $fehlt];
    }

    /** [Anfangsbestand des Kontos, alle Bewegungen chronologisch, false]. */
    private function ausEuer(int $kontoId): array
    {
        $konto = (new Euer($this->pdo, $this->orgId))->konto($kontoId);
        $stmt = $this->pdo->prepare('SELECT datum, belegnummer, `text`, typ, brutto FROM kbs_euer_buchungen
                                     WHERE org_id = ? AND konto_id = ? ORDER BY datum, id');
        $stmt->execute([$this->orgId, $kontoId]);
        $bewegungen = array_map(fn($b) => ['datum' => $b['datum'], 'belegnummer' => $b['belegnummer'], 'text' => $b['text'],
            'ein' => $b['typ'] === 'einnahme' ? Geld::ausDb($b['brutto']) : 0,
            'aus' => $b['typ'] === 'ausgabe' ? Geld::ausDb($b['brutto']) : 0], $stmt->fetchAll());
        return [Geld::ausDb($konto['anfangsbestand']), $bewegungen, false];
    }

    /**
     * Wie das Kontoblatt je Geschäftsjahr. Buchungen gegen Konto 9000 (Saldenvortrag) sind der Anfangsbestand,
     * keine Einnahmen oder Ausgaben; eine stornierte Eröffnung hebt sich dabei auf.
     */
    private function ausDoppik(int $jahr, int $kontoId): array
    {
        $jahre = new DpJahre($this->pdo, $this->orgId);
        $auswertung = new DpAuswertung($this->pdo, $this->orgId);
        $dieses = $jahre->nachJahr($jahr);
        if ($dieses === null) {
            return [0, [], false];
        }
        $stmt = $this->pdo->prepare(
            "SELECT b.belegnummer FROM kbs_dp_buchungen b
             JOIN kbs_dp_zeilen z ON z.buchung_id = b.id JOIN kbs_dp_konten k ON k.id = z.konto_id
             WHERE k.nummer = '9000' AND b.jahr_id = ? AND b.org_id = ?"
        );
        $stmt->execute([$dieses['id'], $this->orgId]);
        $vortraege = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));

        $anfang = 0;
        $bewegungen = [];
        foreach ($auswertung->kontoblatt($kontoId, (int)$dieses['id'])['zeilen'] as $z) {
            if (isset($vortraege[$z['belegnummer']])) {
                $anfang += $z['soll'] - $z['haben'];
                continue;
            }
            $bewegungen[] = ['datum' => $z['datum'], 'belegnummer' => $z['belegnummer'], 'text' => $z['text'], 'ein' => $z['soll'], 'aus' => $z['haben']];
        }

        $vorjahr = $jahre->nachJahr($jahr - 1);
        $fehlt = $anfang === 0 && $vorjahr !== null && $auswertung->kontoblatt($kontoId, (int)$vorjahr['id'])['saldo'] !== 0;
        return [$anfang, $bewegungen, $fehlt];
    }
}
