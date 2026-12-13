<?php
declare(strict_types=1);

/**
 * Einkauf: Anfragen an mehrere Lieferanten mit Angebotsvergleich. Zu einem Bedarf (Anfrage) gibt es je Lieferant einen
 * Mailentwurf (mit KI oder aus Vorlage, EinkaufAgent) und – nach Eingang – das Angebot (Preis, Lieferzeit, Zahlungsziel).
 * Der Vergleich ist eine gewichtete Nutzwertanalyse, Lieferantennote aus der App Lieferanten.
 */
final class Anfragen
{
    public const STATUS = ['entwurf' => 'Entwurf', 'angefragt' => 'Angefragt', 'angebot' => 'Angebot erhalten', 'abgesagt' => 'Abgesagt'];
    /** Gewichte des Vergleichs in Prozent. */
    public const GEWICHTE = ['preis' => 40, 'lieferzeit' => 20, 'zahlungsziel' => 15, 'lieferant' => 25];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    public function anlegen(array $d): int
    {
        $titel = trim((string)($d['titel'] ?? ''));
        if ($titel === '' || mb_strlen($titel) > 150) {
            throw new EingabeFehler('Bitte einen Titel für den Bedarf angeben (höchstens 150 Zeichen).');
        }
        $frist = trim((string)($d['frist'] ?? ''));
        if ($frist !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $frist);
            if ($dt === false || $dt->format('Y-m-d') !== $frist) {
                throw new EingabeFehler('Die Frist ist kein gültiges Datum.');
            }
        }
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_anfragen', ['titel' => $titel, 'bedarf' => mb_substr(trim((string)($d['bedarf'] ?? '')), 0, 5000)]);
        $this->pdo->prepare('INSERT INTO kbs_einkauf_anfragen (org_id, titel, bedarf, menge, frist) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $w['titel'], $w['bedarf'], mb_substr(trim((string)($d['menge'] ?? '')), 0, 60), $frist !== '' ? $frist : null]);
        return (int)$this->pdo->lastInsertId();
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_einkauf_anfragen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Alle Anfragen, neueste zuerst, mit Anzahl angefragter Lieferanten und erhaltener Angebote. */
    public function liste(): array
    {
        $stmt = $this->pdo->prepare("SELECT a.*, COUNT(g.id) AS lieferanten, COALESCE(SUM(g.status = 'angebot'), 0) AS angebote
            FROM kbs_einkauf_anfragen a LEFT JOIN kbs_einkauf_angebote g ON g.anfrage_id = a.id WHERE a.org_id = ? GROUP BY a.id ORDER BY a.id DESC");
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    public function statusSetzen(int $id, string $status): void
    {
        if (!in_array($status, ['offen', 'vergeben', 'abgebrochen'], true)) {
            throw new EingabeFehler('Unbekannter Status.');
        }
        $this->nachId($id) ?? throw new EingabeFehler('Anfrage nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_einkauf_anfragen SET status = ? WHERE id = ? AND org_id = ?')->execute([$status, $id, $this->orgId]);
    }

    // ---------- Lieferanten zur Anfrage ----------

    public function lieferantHinzufuegen(int $anfrageId, int $kontaktId): int
    {
        $this->nachId($anfrageId) ?? throw new EingabeFehler('Anfrage nicht gefunden.');
        (new Lieferanten($this->pdo, $this->orgId))->lieferant($kontaktId) ?? throw new EingabeFehler('Lieferant nicht gefunden.');
        $da = $this->pdo->prepare('SELECT id FROM kbs_einkauf_angebote WHERE anfrage_id = ? AND kontakt_id = ? AND org_id = ?');
        $da->execute([$anfrageId, $kontaktId, $this->orgId]);
        if ($da->fetchColumn()) {
            throw new EingabeFehler('Dieser Lieferant ist bei der Anfrage schon dabei.');
        }
        $this->pdo->prepare('INSERT INTO kbs_einkauf_angebote (org_id, anfrage_id, kontakt_id) VALUES (?, ?, ?)')->execute([$this->orgId, $anfrageId, $kontaktId]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Angebote einer Anfrage mit Lieferantenname, nach Name sortiert. */
    public function angebote(int $anfrageId): array
    {
        $stmt = $this->pdo->prepare('SELECT g.*, k.firmenname, k.email FROM kbs_einkauf_angebote g JOIN kbs_kontakte k ON k.id = g.kontakt_id AND k.org_id = g.org_id
            WHERE g.anfrage_id = ? AND g.org_id = ?');
        $stmt->execute([$anfrageId, $this->orgId]);
        return Tresor::sortieren($stmt->fetchAll(), fn($g) => (string)$g['firmenname']);
    }

    public function angebot(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_einkauf_angebote WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    public function entwurfSpeichern(int $angebotId, string $betreff, string $text): void
    {
        $this->angebot($angebotId) ?? throw new EingabeFehler('Eintrag nicht gefunden.');
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_angebote', ['entwurf_betreff' => mb_substr(trim($betreff), 0, 200), 'entwurf_text' => mb_substr(trim($text), 0, 10000)]);
        $this->pdo->prepare('UPDATE kbs_einkauf_angebote SET entwurf_betreff = ?, entwurf_text = ? WHERE id = ? AND org_id = ?')
            ->execute([$w['entwurf_betreff'], $w['entwurf_text'], $angebotId, $this->orgId]);
    }

    /**
     * Entwurf ohne Schlussgruß und alles darunter. Beim Versand aus der Suite hängt das Design der Organisation
     * Gruß und Signatur selbst an – sonst stünden beide doppelt in der Mail.
     */
    public static function ohneGruss(string $text): string
    {
        $zeilen = explode("\n", str_replace("\r\n", "\n", trim($text)));
        for ($i = count($zeilen) - 1; $i >= max(0, count($zeilen) - 12); $i--) {
            if (preg_match('/^\s*(vielen dank und |mit )?(freundlichen?|viele|beste|herzliche) grü(ß|ss)e[n]?\s*[.,!]?\s*$/iu', $zeilen[$i], $m)) {
                $zeilen = array_slice($zeilen, 0, $i);
                if (mb_strtolower(trim($m[1] ?? '')) === 'vielen dank und') {
                    $zeilen[] = 'Vielen Dank.';
                }
                break;
            }
        }
        return trim((string)preg_replace('/(\n\s*-{2,}\s*)+$/', '', trim(implode("\n", $zeilen))));
    }

    /** Stand setzen: angefragt (Mail wurde versendet) oder abgesagt. Ein Angebot kommt nur über angebotErfassen(). */
    public function standSetzen(int $angebotId, string $status): void
    {
        if (!in_array($status, ['entwurf', 'angefragt', 'abgesagt'], true)) {
            throw new EingabeFehler('Unbekannter Stand.');
        }
        $this->angebot($angebotId) ?? throw new EingabeFehler('Eintrag nicht gefunden.');
        $this->pdo->prepare('UPDATE kbs_einkauf_angebote SET status = ? WHERE id = ? AND org_id = ?')->execute([$status, $angebotId, $this->orgId]);
    }

    /** Angebot des Lieferanten erfassen: Preis (z. B. „1.250,00“), Lieferzeit und Zahlungsziel in Tagen. */
    public function angebotErfassen(int $angebotId, array $d): void
    {
        $this->angebot($angebotId) ?? throw new EingabeFehler('Eintrag nicht gefunden.');
        $preis = Geld::parse((string)($d['preis'] ?? ''));
        if ($preis <= 0) {
            throw new EingabeFehler('Bitte einen Preis über 0 € angeben.');
        }
        $tage = function (string $feld, string $name, int $max) use ($d): int {
            $t = trim((string)($d[$feld] ?? ''));
            if ($t === '' || !ctype_digit($t) || (int)$t > $max) {
                throw new EingabeFehler("Bitte {$name} in Tagen angeben (0 bis {$max}).");
            }
            return (int)$t;
        };
        $w = Tresor::werteZu($this->orgId, 'kbs_einkauf_angebote', ['notiz' => mb_substr(trim((string)($d['notiz'] ?? '')), 0, 2000)]);
        $this->pdo->prepare("UPDATE kbs_einkauf_angebote SET status = 'angebot', preis_cent = ?, lieferzeit_tage = ?, zahlungsziel_tage = ?, notiz = ? WHERE id = ? AND org_id = ?")
            ->execute([$preis, $tage('lieferzeit', 'die Lieferzeit', 999), $tage('zahlungsziel', 'das Zahlungsziel', 365), $w['notiz'], $angebotId, $this->orgId]);
    }

    public function angebotLoeschen(int $angebotId): void
    {
        $this->pdo->prepare('DELETE FROM kbs_einkauf_angebote WHERE id = ? AND org_id = ?')->execute([$angebotId, $this->orgId]);
    }

    // ---------- Vergleich ----------

    /** Skala 0 bis 1: niedrigster Wert = 1 (bei $kleinerBesser), höchster = 0; bei nur einem Wert oder gleichen Werten 1. */
    private static function skala(float $wert, float $min, float $max, bool $kleinerBesser): float
    {
        if ($max - $min < 1e-9) {
            return 1.0;
        }
        $x = ($wert - $min) / ($max - $min);
        return $kleinerBesser ? 1 - $x : $x;
    }

    /**
     * Nutzwertanalyse der erhaltenen Angebote: Preis (40 %), Lieferzeit (20 %), Zahlungsziel (15 %, länger ist besser) und
     * Lieferantennote (25 %, ohne Bewertung neutral 3,0). Gibt die Angebote nach Punkten absteigend zurück (Punkte 0 bis 100,
     * Rang, Begründung des ersten Platzes gegenüber dem zweiten).
     * @return array{rangliste: list<array>, empfehlung: string}
     */
    public function vergleich(int $anfrageId): array
    {
        $angebote = array_values(array_filter($this->angebote($anfrageId), fn($g) => $g['status'] === 'angebot'));
        if ($angebote === []) {
            return ['rangliste' => [], 'empfehlung' => 'Noch kein Angebot erfasst.'];
        }
        $noten = [];
        foreach ((new Lieferanten($this->pdo, $this->orgId))->liste() as $l) {
            $noten[$l['id']] = $l['note'];
        }
        $preise = array_map(fn($g) => (float)$g['preis_cent'], $angebote);
        $zeiten = array_map(fn($g) => (float)$g['lieferzeit_tage'], $angebote);
        $ziele = array_map(fn($g) => (float)$g['zahlungsziel_tage'], $angebote);
        $liste = [];
        foreach ($angebote as $g) {
            $note = $noten[(int)$g['kontakt_id']] ?? null;
            $teile = [
                'preis' => self::skala((float)$g['preis_cent'], min($preise), max($preise), true),
                'lieferzeit' => self::skala((float)$g['lieferzeit_tage'], min($zeiten), max($zeiten), true),
                'zahlungsziel' => self::skala((float)$g['zahlungsziel_tage'], min($ziele), max($ziele), false),
                'lieferant' => (($note ?? 3.0) - 1) / 4,
            ];
            $punkte = 0.0;
            foreach (self::GEWICHTE as $k => $gewicht) {
                $punkte += $teile[$k] * $gewicht;
            }
            $liste[] = $g + ['punkte' => round($punkte, 1), 'teile' => $teile, 'note' => $note];
        }
        usort($liste, fn($a, $b) => $b['punkte'] <=> $a['punkte'] ?: $a['preis_cent'] <=> $b['preis_cent']);
        foreach ($liste as $i => &$z) {
            $z['rang'] = $i + 1;
        }
        unset($z);
        $erster = $liste[0];
        $text = 'Empfehlung: ' . $erster['firmenname'] . ' mit ' . number_format($erster['punkte'], 1, ',', '') . ' von 100 Punkten (' . Geld::format((int)$erster['preis_cent']) . ' €, '
            . (int)$erster['lieferzeit_tage'] . ' Tage Lieferzeit).';
        if (isset($liste[1])) {
            $zweiter = $liste[1];
            $gewinn = [];
            foreach (self::GEWICHTE as $k => $gewicht) {
                $gewinn[$k] = ($erster['teile'][$k] - $zweiter['teile'][$k]) * $gewicht;
            }
            arsort($gewinn);
            $namen = ['preis' => 'beim Preis', 'lieferzeit' => 'bei der Lieferzeit', 'zahlungsziel' => 'beim Zahlungsziel', 'lieferant' => 'bei der Lieferantenbewertung'];
            $vorn = array_key_first($gewinn);
            $text .= ' Vorsprung vor ' . $zweiter['firmenname'] . ' vor allem ' . ($gewinn[$vorn] > 0 ? $namen[$vorn] : 'durch ein ausgeglichenes Gesamtbild') . '.';
            if ($zweiter['preis_cent'] < $erster['preis_cent']) {
                $text .= ' ' . $zweiter['firmenname'] . ' ist günstiger (' . Geld::format((int)$zweiter['preis_cent']) . ' €) – ein Preisgespräch mit ' . $erster['firmenname'] . ' lohnt sich.';
            }
        }
        if (count($liste) < 2) {
            $text .= ' Nur ein Angebot – hole mindestens ein weiteres ein.';
        }
        return ['rangliste' => $liste, 'empfehlung' => $text];
    }
}
