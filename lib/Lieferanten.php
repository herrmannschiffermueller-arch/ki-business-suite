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
            return 'Noch nicht bewertet. Bewerte den Kreditor nach der ersten Lieferung.';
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
    public function liste(string $suche = '', bool $mitPersonen = false): array
    {
        $firmen = array_filter((new Kontakte($this->pdo, $this->orgId))->liste($suche, $mitPersonen ? '' : 'firma', 'lieferant', 5000), [Kontakte::class, 'bewertbarerKontakt']);
        $werte = $this->auswertung();
        $liste = [];
        foreach ($firmen as $f) {
            $w = $werte[(int)$f['id']] ?? null;
            $note = $w !== null ? round((float)$w['note'], 1) : null;
            $liste[] = ['id' => (int)$f['id'], 'name' => Kontakte::name($f), 'nummer' => (string)$f['lieferantennummer'], 'ort' => (string)$f['ort'], 'email' => (string)$f['email'],
                'anzahl' => $w !== null ? (int)$w['n'] : 0, 'note' => $note, 'klasse' => self::klasse($note), 'zuletzt' => $w['zuletzt'] ?? null];
        }
        usort($liste, fn($a, $b) => ($a['note'] ?? 99) <=> ($b['note'] ?? 99) ?: strnatcasecmp($a['name'], $b['name']));
        return $liste;
    }

    /** @return array<int, array<string, mixed>> je Kontakt Anzahl, Durchschnittsnote und Datum der letzten Bewertung. */
    private function auswertung(): array
    {
        $stmt = $this->pdo->prepare('SELECT kontakt_id, COUNT(*) AS n, AVG(qualitaet * 40 + liefertreue * 35 + preis * 25) / 100 AS note, MAX(datum) AS zuletzt
            FROM kbs_lieferanten_bewertungen WHERE org_id = ? GROUP BY kontakt_id');
        $stmt->execute([$this->orgId]);
        $werte = [];
        foreach ($stmt->fetchAll() as $z) {
            $werte[(int)$z['kontakt_id']] = $z;
        }
        return $werte;
    }

    /** @return array<int, float> Durchschnittsnote je bewertetem Kontakt. */
    public function noten(): array
    {
        return array_map(fn($w) => round((float)$w['note'], 1), $this->auswertung());
    }

    /** Kreditor, der bewertet werden kann: Firma oder Person ohne Firma. Im Einkauf wählbar sind nur Firmen (lieferant()). */
    public function bewertbar(int $id): ?array
    {
        $k = (new Kontakte($this->pdo, $this->orgId))->nachId($id);
        return $k !== null && (int)$k['lieferant'] === 1 && Kontakte::bewertbarerKontakt($k) ? $k : null;
    }

    /** Bewertungen eines Lieferanten, neueste zuerst. */
    public function bewertungen(int $kontaktId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_lieferanten_bewertungen WHERE org_id = ? AND kontakt_id = ? ORDER BY datum DESC, id DESC');
        $stmt->execute([$this->orgId, $kontaktId]);
        return $stmt->fetchAll();
    }

    /** Briefanrede für Schreiben an den Lieferanten; ohne Ansprechpartner „Sehr geehrte Damen und Herren,“. */
    public static function anrede(array $k): string
    {
        $name = trim((string)($k['kontaktperson'] ?? ''));
        if ($name === '') {
            return 'Sehr geehrte Damen und Herren,';
        }
        return match ((string)($k['anrede'] ?? '')) {
            'Frau' => "Sehr geehrte Frau {$name},",
            'Herr' => "Sehr geehrter Herr {$name},",
            default => "Guten Tag {$name},",
        };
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
        $this->bewertbar($kontaktId) ?? throw new EingabeFehler('Kreditor nicht gefunden.');
        $this->pdo->prepare('INSERT INTO kbs_lieferanten_bewertungen (datum, qualitaet, liefertreue, preis, bemerkung, org_id, kontakt_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([...$this->bewertungWerte($d), $this->orgId, $kontaktId]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Eine vorhandene Bewertung ändern. */
    public function bewertungAendern(int $kontaktId, int $id, array $d): void
    {
        if (!in_array($id, array_map(static fn(array $b): int => (int)$b['id'], $this->bewertungen($kontaktId)), true)) {
            throw new EingabeFehler('Bewertung nicht gefunden.');
        }
        $this->pdo->prepare('UPDATE kbs_lieferanten_bewertungen SET datum = ?, qualitaet = ?, liefertreue = ?, preis = ?, bemerkung = ? WHERE id = ? AND kontakt_id = ? AND org_id = ?')
            ->execute([...$this->bewertungWerte($d), $id, $kontaktId, $this->orgId]);
    }

    /** Geprüfte Eingaben in der Reihenfolge datum, qualitaet, liefertreue, preis, bemerkung. */
    private function bewertungWerte(array $d): array
    {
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
        return [$datum, $noten['qualitaet'], $noten['liefertreue'], $noten['preis'], Tresor::zu($this->orgId, mb_substr(trim((string)($d['bemerkung'] ?? '')), 0, 255))];
    }

    public function bewertungLoeschen(int $kontaktId, int $id): void
    {
        $this->pdo->prepare('DELETE FROM kbs_lieferanten_bewertungen WHERE id = ? AND kontakt_id = ? AND org_id = ?')->execute([$id, $kontaktId, $this->orgId]);
    }

    /** Namen vorhandener Lieferanten, die zu Firmenname (ohne Rechtsform) oder USt-IdNr. passen – Hinweis auf eine Dublette. */
    public function aehnliche(string $name, string $ustId): array
    {
        $name = WorkflowRechnungHochladen::normal($name);
        $id = fn(string $u): string => strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $u));
        $ustId = $id($ustId);
        $treffer = array_filter((new Kontakte($this->pdo, $this->orgId))->liste('', 'firma', 'lieferant', 5000),
            fn($f) => ($name !== '' && WorkflowRechnungHochladen::normal((string)$f['firmenname']) === $name) || ($ustId !== '' && $id((string)$f['ust_id']) === $ustId));
        return array_values(array_map(fn($f) => (string)$f['firmenname'], $treffer));
    }

    /**
     * Stammdaten samt Lieferantennummer nachträglich ändern. Angaben, die nicht im Formular stehen
     * (Kunde, Rolle, Mobil …), bleiben erhalten.
     */
    public function bearbeiten(int $id, array $d): void
    {
        $alt = $this->lieferant($id) ?? throw new EingabeFehler('Kreditor nicht gefunden.');
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $nummer = isset($d['lieferantennummer']) ? trim((string)$d['lieferantennummer']) : (string)$alt['lieferantennummer'];
        if ($nummer !== (string)$alt['lieferantennummer']) {
            if ($nummer === '' || mb_strlen($nummer) > 20) {
                throw new EingabeFehler('Bitte eine Kreditorennummer mit höchstens 20 Zeichen angeben.');
            }
            if ($kontakte->nummerVergeben($nummer, $id)) {
                throw new EingabeFehler("Die Kreditorennummer „{$nummer}“ ist schon vergeben.");
            }
        }
        $kontakte->speichern($id, array_merge($alt, $d, ['typ' => 'firma', 'lieferant' => 1]));
        if ($nummer !== '') {
            $this->pdo->prepare('UPDATE kbs_kontakte SET lieferantennummer = ? WHERE id = ? AND org_id = ?')->execute([$nummer, $id, $this->orgId]);
        }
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
