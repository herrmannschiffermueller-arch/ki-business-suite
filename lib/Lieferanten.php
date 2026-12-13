<?php
declare(strict_types=1);

/**
 * Einkauf: Lieferanten und ihre Bewertung. Stammdaten sind Firmen aus den Kontakten mit der Rolle „Lieferant“
 * (kbs_kontakte.lieferant = 1); dazu kommen Bewertungen nach Qualität, Liefertreue und Preis (Noten 1 bis 5).
 * Die Einstufung und der Hinweis sind regelbasiert (gewichtete Note, Entwicklung), kein Sprachmodell.
 */
final class Lieferanten
{
    /** Kriterien mit Gewicht in Prozent. */
    public const KRITERIEN = ['qualitaet' => ['Qualität', 40], 'liefertreue' => ['Liefertreue', 35], 'preis' => ['Preis', 25]];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Gewichtete Gesamtnote (1,0 bis 5,0, eine Nachkommastelle) aus den drei Einzelnoten. */
    public static function gesamtnote(int $qualitaet, int $liefertreue, int $preis): float
    {
        return round(($qualitaet * 40 + $liefertreue * 35 + $preis * 25) / 100, 1);
    }

    /** Einstufung A (bevorzugt), B (beobachten), C (kritisch) nach der Gesamtnote. */
    public static function klasse(?float $note): string
    {
        return match (true) {
            $note === null => '–',
            $note >= 4.0 => 'A',
            $note >= 3.0 => 'B',
            default => 'C',
        };
    }

    /**
     * Regelbasierter Hinweis für den Einkäufer aus den Bewertungen (neueste zuerst): schwächstes Kriterium,
     * Entwicklung gegenüber der Bewertung davor, veraltete Bewertung.
     */
    public static function hinweis(array $bewertungen): string
    {
        if ($bewertungen === []) {
            return 'Noch nicht bewertet. Bewerte den Lieferanten nach der ersten Lieferung.';
        }
        $neu = $bewertungen[0];
        $teile = [];
        $schwach = null;
        foreach (self::KRITERIEN as $schluessel => [$name]) {
            if ($schwach === null || (int)$neu[$schluessel] < (int)$neu[$schwach]) {
                $schwach = $schluessel;
            }
        }
        if ((int)$neu[$schwach] <= 2) {
            $teile[] = 'Schwach bei „' . self::KRITERIEN[$schwach][0] . '“ – im Gespräch ansprechen oder Alternativen anfragen.';
        }
        if (isset($bewertungen[1])) {
            $diff = self::gesamtnote((int)$neu['qualitaet'], (int)$neu['liefertreue'], (int)$neu['preis'])
                - self::gesamtnote((int)$bewertungen[1]['qualitaet'], (int)$bewertungen[1]['liefertreue'], (int)$bewertungen[1]['preis']);
            if ($diff <= -0.5) {
                $teile[] = 'Verschlechterung gegenüber der letzten Bewertung um ' . number_format(abs($diff), 1, ',', '') . ' Punkte.';
            } elseif ($diff >= 0.5) {
                $teile[] = 'Verbesserung gegenüber der letzten Bewertung um ' . number_format($diff, 1, ',', '') . ' Punkte.';
            }
        }
        if (strtotime((string)$neu['datum']) < strtotime('-12 months')) {
            $teile[] = 'Die letzte Bewertung ist älter als ein Jahr – bitte aktualisieren.';
        }
        return $teile === [] ? 'Unauffällig. Weiter beobachten.' : implode(' ', $teile);
    }

    /** Lieferanten (Firmen mit Rolle Lieferant) mit Durchschnittsnote, Anzahl und letzter Bewertung; schwächste zuerst. */
    public function liste(string $suche = ''): array
    {
        $firmen = (new Kontakte($this->pdo, $this->orgId))->liste($suche, 'firma', 'lieferant', 5000);
        $stmt = $this->pdo->prepare('SELECT kontakt_id, COUNT(*) AS n, AVG(qualitaet * 40 + liefertreue * 35 + preis * 25) / 100 AS note, MAX(datum) AS zuletzt
            FROM kbs_lieferanten_bewertungen WHERE org_id = ? GROUP BY kontakt_id');
        $stmt->execute([$this->orgId]);
        $werte = [];
        foreach ($stmt->fetchAll() as $z) {
            $werte[(int)$z['kontakt_id']] = $z;
        }
        $liste = [];
        foreach ($firmen as $f) {
            $w = $werte[(int)$f['id']] ?? null;
            $note = $w !== null ? round((float)$w['note'], 1) : null;
            $liste[] = ['id' => (int)$f['id'], 'name' => (string)$f['firmenname'], 'ort' => (string)$f['ort'], 'email' => (string)$f['email'],
                'anzahl' => $w !== null ? (int)$w['n'] : 0, 'note' => $note, 'klasse' => self::klasse($note), 'zuletzt' => $w['zuletzt'] ?? null];
        }
        usort($liste, fn($a, $b) => ($a['note'] ?? 99) <=> ($b['note'] ?? 99) ?: strnatcasecmp($a['name'], $b['name']));
        return $liste;
    }

    /** Bewertungen eines Lieferanten, neueste zuerst. */
    public function bewertungen(int $kontaktId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_lieferanten_bewertungen WHERE org_id = ? AND kontakt_id = ? ORDER BY datum DESC, id DESC');
        $stmt->execute([$this->orgId, $kontaktId]);
        return $stmt->fetchAll();
    }

    /** Lieferant (Firma mit Rolle Lieferant) nach id, sonst null. */
    public function lieferant(int $id): ?array
    {
        $k = (new Kontakte($this->pdo, $this->orgId))->nachId($id);
        return $k !== null && $k['typ'] === 'firma' && (int)$k['lieferant'] === 1 ? $k : null;
    }

    /** Neue Bewertung speichern; gibt die id zurück. */
    public function bewerten(int $kontaktId, array $d): int
    {
        $this->lieferant($kontaktId) ?? throw new EingabeFehler('Lieferant nicht gefunden.');
        $noten = [];
        foreach (self::KRITERIEN as $schluessel => [$name]) {
            $n = (int)($d[$schluessel] ?? 0);
            if ($n < 1 || $n > 5) {
                throw new EingabeFehler("Bitte für „{$name}“ eine Note von 1 bis 5 angeben.");
            }
            $noten[$schluessel] = $n;
        }
        $datum = (string)($d['datum'] ?? '') !== '' ? (string)$d['datum'] : date('Y-m-d');
        $dt = DateTime::createFromFormat('Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Das Datum ist ungültig.');
        }
        $bemerkung = mb_substr(trim((string)($d['bemerkung'] ?? '')), 0, 255);
        $this->pdo->prepare('INSERT INTO kbs_lieferanten_bewertungen (org_id, kontakt_id, datum, qualitaet, liefertreue, preis, bemerkung) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $kontaktId, $datum, $noten['qualitaet'], $noten['liefertreue'], $noten['preis'], $bemerkung]);
        return (int)$this->pdo->lastInsertId();
    }

    public function bewertungLoeschen(int $kontaktId, int $id): void
    {
        $this->pdo->prepare('DELETE FROM kbs_lieferanten_bewertungen WHERE id = ? AND kontakt_id = ? AND org_id = ?')->execute([$id, $kontaktId, $this->orgId]);
    }

    /** Legt einen Lieferanten an (Firma mit Rolle Lieferant) und gibt die id zurück. */
    public function anlegen(array $d): int
    {
        $d['typ'] = 'firma';
        $d['lieferant'] = 1;
        $d['kunde'] = 0;
        return (new Kontakte($this->pdo, $this->orgId))->speichern(null, $d);
    }
}
