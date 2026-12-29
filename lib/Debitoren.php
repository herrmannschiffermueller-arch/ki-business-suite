<?php
declare(strict_types=1);

/**
 * Debitoren (Kontakte mit dem Kennzeichen „kunde“) und ihre Bewertung nach Zahlungsverhalten, Umsatz und Zusammenarbeit
 * (Noten 1 bis 5). Bewertet werden Firmen und Personen ohne Firma. Die Zahlungsnote schlägt eine feste Regel aus den
 * Rechnungen vor, kein Sprachmodell.
 */
final class Debitoren
{
    /** Kriterien mit Gewicht in Prozent. */
    public const KRITERIEN = ['zahlung' => ['Zahlungsverhalten', 50], 'umsatz' => ['Umsatz und Potenzial', 30], 'zusammenarbeit' => ['Zusammenarbeit', 20]];
    /** So viele Monate zurück zählen Rechnungen für den Vorschlag. */
    public const MONATE = 24;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Gewichtete Gesamtnote (1,0 bis 5,0, eine Nachkommastelle). Einstufung dazu: Lieferanten::klasse(). */
    public static function gesamtnote(array $b): float
    {
        $summe = 0;
        foreach (self::KRITERIEN as $schluessel => [, $gewicht]) {
            $summe += (int)$b[$schluessel] * $gewicht;
        }
        return round($summe / 100, 1);
    }

    /** Debitor, der bewertet werden kann, sonst null. */
    public function bewertbar(int $id): ?array
    {
        $k = (new Kontakte($this->pdo, $this->orgId))->nachId($id);
        return $k !== null && (int)$k['kunde'] === 1 && Kontakte::bewertbarerKontakt($k) ? $k : null;
    }

    /** Bewertungen eines Debitors, neueste zuerst. */
    public function bewertungen(int $kontaktId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_debitoren_bewertungen WHERE org_id = ? AND kontakt_id = ? ORDER BY datum DESC, id DESC');
        $stmt->execute([$this->orgId, $kontaktId]);
        return $stmt->fetchAll();
    }

    /** @return array<int, float> Durchschnittsnote je bewertetem Kontakt. */
    public function noten(): array
    {
        $stmt = $this->pdo->prepare('SELECT kontakt_id, AVG(zahlung * 50 + umsatz * 30 + zusammenarbeit * 20) / 100 AS note
            FROM kbs_debitoren_bewertungen WHERE org_id = ? GROUP BY kontakt_id');
        $stmt->execute([$this->orgId]);
        $noten = [];
        foreach ($stmt->fetchAll() as $z) {
            $noten[(int)$z['kontakt_id']] = round((float)$z['note'], 1);
        }
        return $noten;
    }

    public function bewerten(int $kontaktId, array $d): int
    {
        $this->bewertbar($kontaktId) ?? throw new EingabeFehler('Debitor nicht gefunden.');
        $w = Tresor::werteZu($this->orgId, 'kbs_debitoren_bewertungen', self::werte($d)) + ['org_id' => $this->orgId, 'kontakt_id' => $kontaktId];
        $this->pdo->prepare('INSERT INTO kbs_debitoren_bewertungen (' . implode(', ', array_keys($w)) . ') VALUES (' . implode(', ', array_fill(0, count($w), '?')) . ')')
            ->execute(array_values($w));
        return (int)$this->pdo->lastInsertId();
    }

    public function aendern(int $kontaktId, int $id, array $d): void
    {
        if (!in_array($id, array_map(static fn(array $b): int => (int)$b['id'], $this->bewertungen($kontaktId)), true)) {
            throw new EingabeFehler('Bewertung nicht gefunden.');
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_debitoren_bewertungen', self::werte($d));
        $this->pdo->prepare('UPDATE kbs_debitoren_bewertungen SET ' . implode(', ', array_map(fn($s) => "$s = ?", array_keys($w))) . ' WHERE id = ? AND kontakt_id = ? AND org_id = ?')
            ->execute([...array_values($w), $id, $kontaktId, $this->orgId]);
    }

    public function loeschen(int $kontaktId, int $id): void
    {
        $this->pdo->prepare('DELETE FROM kbs_debitoren_bewertungen WHERE id = ? AND kontakt_id = ? AND org_id = ?')->execute([$id, $kontaktId, $this->orgId]);
    }

    /** Geprüfte Eingaben als Spalte => Wert. */
    private static function werte(array $d): array
    {
        $w = [];
        foreach (self::KRITERIEN as $schluessel => [$name]) {
            $n = (int)($d[$schluessel] ?? 0);
            if ($n < 1 || $n > 5) {
                throw new EingabeFehler("Bitte für „{$name}“ eine Note von 1 bis 5 angeben.");
            }
            $w[$schluessel] = $n;
        }
        $datum = (string)($d['datum'] ?? '') !== '' ? (string)$d['datum'] : date('Y-m-d');
        $dt = DateTime::createFromFormat('Y-m-d', $datum);
        if ($dt === false || $dt->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Das Datum ist ungültig.');
        }
        return $w + ['datum' => $datum, 'bemerkung' => mb_substr(trim((string)($d['bemerkung'] ?? '')), 0, 255)];
    }

    /** Note zum durchschnittlichen Zahlungsverzug in Tagen. */
    public static function zahlungsnote(int $verzug): int
    {
        return match (true) {
            $verzug <= 0 => 5,
            $verzug <= 7 => 4,
            $verzug <= 14 => 3,
            $verzug <= 30 => 2,
            default => 1,
        };
    }

    /**
     * Vorschlag für das Zahlungsverhalten aus den Rechnungen der letzten 24 Monate, auch an Personen der Firma. Bezahlte zählen
     * mit dem Verzug bis zum Zahltag, offene nur, wenn sie überfällig sind. Durch eine Gutschrift ausgeglichene Rechnungen
     * sind keine Zahlung und zählen nicht.
     *
     * @return ?array{note:int, anzahl:int, verzug:int, ueberfaellig:int}
     */
    public function vorschlag(int $kontaktId, ?string $heute = null): ?array
    {
        $heute = new DateTimeImmutable($heute ?? 'today');
        $stmt = $this->pdo->prepare('SELECT id FROM kbs_kontakte WHERE org_id = ? AND firma_id = ?');
        $stmt->execute([$this->orgId, $kontaktId]);
        $ids = [$kontaktId, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))];
        $stmt = $this->pdo->prepare('SELECT id, art, status, faellig_am, bezahlt_am, brutto, bezug_id, verrechnet FROM kbs_rechnungen WHERE org_id = ? AND datum >= ?
            AND kontakt_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$this->orgId, $heute->modify('-' . self::MONATE . ' months')->format('Y-m-d'), ...$ids]);
        $zeilen = $stmt->fetchAll();
        $gutgeschrieben = [];
        foreach ($zeilen as $r) {
            if ($r['art'] === 'gutschrift' && (int)$r['verrechnet'] === 1) {
                $gutgeschrieben[(int)$r['bezug_id']] = ($gutgeschrieben[(int)$r['bezug_id']] ?? 0) + abs(Geld::ausDb($r['brutto']));
            }
        }
        $tage = [];
        $ueberfaellig = 0;
        foreach ($zeilen as $r) {
            if ($r['art'] !== 'rechnung' || !in_array($r['status'], ['offen', 'bezahlt'], true)
                || ($gutgeschrieben[(int)$r['id']] ?? 0) >= Geld::ausDb($r['brutto']) && isset($gutgeschrieben[(int)$r['id']])) {
                continue;
            }
            $faellig = new DateTimeImmutable($r['faellig_am']);
            if ($r['status'] === 'offen') {
                if ($faellig >= $heute) {
                    continue;
                }
                $ueberfaellig++;
                $bis = $heute;
            } else {
                $bis = new DateTimeImmutable($r['bezahlt_am'] ?? $r['faellig_am']);
            }
            $tage[] = max(0, (int)$faellig->diff($bis)->format('%r%a'));
        }
        if ($tage === []) {
            return null;
        }
        $verzug = (int)ceil(array_sum($tage) / count($tage));
        return ['note' => self::zahlungsnote($verzug), 'anzahl' => count($tage), 'verzug' => $verzug, 'ueberfaellig' => $ueberfaellig];
    }
}
