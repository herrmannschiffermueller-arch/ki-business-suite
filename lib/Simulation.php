<?php
declare(strict_types=1);

/**
 * Rechenkern der Monte-Carlo-Simulation im Controlling: Zufallszahlen mit Startwert (xorshift32, nur Ganzzahl-Operationen,
 * damit dieselben Eingaben überall dieselben Ergebnisse liefern), Perzentile, Schätzung aus Vergleichswerten und
 * Treiberanalyse. Kennt weder Datenbank noch Seiten; Beträge sind Cent als Fließkommazahl.
 *
 * Modelle ziehen ihre Zufallszahlen immer in derselben Reihenfolge, auch wenn ein Eingang festgehalten ist ($fix) –
 * nur dann vergleicht die Treiberanalyse dieselben Läufe miteinander.
 */
final class Simulation
{
    public const LAEUFE = [1000, 5000, 10000];
    public const STANDARD_LAEUFE = 5000;
    /** Anzeigename => Faktor auf alle Streuungen. */
    public const FAKTOREN = ['niedriger' => 0.5, 'normal' => 1.0, 'hoeher' => 1.5];
    public const STANDARD_STARTWERT = 20261206;
    public const MINDEST_WERTE = 5;

    private int $zustand;

    public function __construct(int $startwert)
    {
        $this->zustand = ($startwert & 0xFFFFFFFF) ^ 0x9E3779B9;
        if ($this->zustand === 0) {
            $this->zustand = 1;
        }
        for ($i = 0; $i < 16; $i++) {
            $this->naechster();
        }
    }

    private function naechster(): int
    {
        $x = $this->zustand;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        return $this->zustand = $x;
    }

    /** Gleichverteilt in [0, 1). */
    public function zufall(): float
    {
        return $this->naechster() / 4294967296.0;
    }

    /** Normalverteilt mit Mittel 0 und Streuung 1 (Box-Muller). */
    public function normal(): float
    {
        $u1 = max($this->zufall(), 1e-12);
        $u2 = $this->zufall();
        return sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);
    }

    /** Wahrscheinlichkeit in ganzen Prozent; Randwerte werden nie zu 0 oder 100 gerundet. */
    public static function prozentText(?float $p): string
    {
        if ($p === null) {
            return '–';
        }
        if ($p > 0 && $p < 0.005) {
            return '< 1 %';
        }
        if ($p < 1 && $p >= 0.995) {
            return '> 99 %';
        }
        return (int)round($p * 100) . ' %';
    }

    /** Begrenzt Läufe × Eingänge (Modellrechnungen), damit Seite, Bericht und Agent nicht in die Zeitüberschreitung laufen; mindestens 500 Läufe. */
    public static function laeufeBegrenzt(int $laeufe, int $eingaenge, int $obergrenze = 2000000): int
    {
        return min($laeufe, max(500, intdiv($obergrenze, max(1, $eingaenge))));
    }

    /** Datum (Y-m-d) um eine – auch negative – Zahl Tage verschoben. */
    public static function tagePlus(string $datum, int $tage): string
    {
        return (new DateTimeImmutable($datum))->modify(sprintf('%+d days', $tage))->format('Y-m-d');
    }

    /**
     * Regler aus der Adresszeile; Ungültiges fällt auf die Standardwerte zurück.
     * @return array{laeufe:int, faktor:float, faktor_name:string, start:int, schwelle:?int}
     */
    public static function optionen(array $abfrage): array
    {
        $skalar = fn(string $k): string => is_scalar($abfrage[$k] ?? null) ? (string)$abfrage[$k] : '';
        $laeufe = (int)$skalar('laeufe');
        $name = $skalar('faktor');
        $name = isset(self::FAKTOREN[$name]) ? $name : 'normal';
        $start = trim($skalar('start'));
        $start = ctype_digit($start) && strlen($start) <= 10 && (int)$start >= 1 && (int)$start <= 2147483647 ? (int)$start : self::STANDARD_STARTWERT;
        $schwelle = null;
        $text = trim($skalar('schwelle'));
        if ($text !== '') {
            try {
                $betrag = Geld::parse($text);
                $schwelle = $betrag >= 0 && $betrag <= Geld::MAX_CENT ? $betrag : null;
            } catch (EingabeFehler) {
                $schwelle = null;
            }
        }
        return ['laeufe' => in_array($laeufe, self::LAEUFE, true) ? $laeufe : self::STANDARD_LAEUFE, 'faktor' => self::FAKTOREN[$name],
            'faktor_name' => $name, 'start' => $start, 'schwelle' => $schwelle];
    }

    /**
     * Führt das Modell $laeufe-mal aus; jeder Lauf hat seinen eigenen Zufallsstrom (abgeleitet vom Startwert).
     * @param callable(Simulation, array):array $modell erhält den Zufall und die festgehaltenen Eingänge
     * @return list<array>
     */
    public static function lauf(callable $modell, int $laeufe, int $start, array $fix = []): array
    {
        $ergebnisse = [];
        for ($i = 0; $i < $laeufe; $i++) {
            $ergebnisse[] = $modell(new self($start * 1000003 + $i + 1), $fix);
        }
        return $ergebnisse;
    }

    /** @return list<mixed> */
    public static function spalte(array $laeufe, string $schluessel): array
    {
        return array_column($laeufe, $schluessel);
    }

    /** Perzentil $p (0 bis 1), linear zwischen den Nachbarwerten. */
    public static function perzentil(array $werte, float $p): float
    {
        $n = count($werte);
        if ($n === 0) {
            return 0.0;
        }
        $werte = array_map('floatval', array_values($werte));
        sort($werte);
        $pos = max(0.0, min(1.0, $p)) * ($n - 1);
        $unten = (int)floor($pos);
        $oben = min($n - 1, $unten + 1);
        return $werte[$unten] + ($werte[$oben] - $werte[$unten]) * ($pos - $unten);
    }

    private static function streuung(array $werte): float
    {
        $n = count($werte);
        if ($n < 2) {
            return 0.0;
        }
        $mittel = array_sum($werte) / $n;
        return sqrt(array_sum(array_map(fn($w) => ($w - $mittel) ** 2, $werte)) / ($n - 1));
    }

    /**
     * Kennzahlen einer Verteilung. $richtung 'unter': Anteil der Werte unter der Schwelle; 'ueber': über der Schwelle.
     * @return array{p10:float, p25:float, p50:float, p75:float, p90:float, mittel:float, streuung:float, min:float, max:float, wahrscheinlichkeit:?float}
     */
    public static function zusammenfassung(array $werte, ?float $schwelle = null, string $richtung = 'unter'): array
    {
        $werte = array_map('floatval', array_values($werte));
        $n = count($werte);
        $wahr = null;
        if ($schwelle !== null && $n > 0) {
            $treffer = count(array_filter($werte, fn($w) => $richtung === 'ueber' ? $w > $schwelle : $w < $schwelle));
            $wahr = (float)($treffer / $n);
        }
        return ['p10' => self::perzentil($werte, 0.10), 'p25' => self::perzentil($werte, 0.25), 'p50' => self::perzentil($werte, 0.50),
            'p75' => self::perzentil($werte, 0.75), 'p90' => self::perzentil($werte, 0.90),
            'mittel' => $n > 0 ? array_sum($werte) / $n : 0.0, 'streuung' => self::streuung($werte),
            'min' => $n > 0 ? min($werte) : 0.0, 'max' => $n > 0 ? max($werte) : 0.0, 'wahrscheinlichkeit' => $wahr];
    }

    /** @return list<array{von:float, bis:float, anzahl:int}> */
    public static function klassen(array $werte, int $anzahl = 20): array
    {
        $werte = array_map('floatval', array_values($werte));
        if ($werte === []) {
            return [];
        }
        $min = min($werte);
        $max = max($werte);
        if ($max <= $min || $anzahl < 2) {
            return [['von' => $min, 'bis' => $max, 'anzahl' => count($werte)]];
        }
        $breite = ($max - $min) / $anzahl;
        $klassen = [];
        for ($i = 0; $i < $anzahl; $i++) {
            $klassen[] = ['von' => $min + $i * $breite, 'bis' => $min + ($i + 1) * $breite, 'anzahl' => 0];
        }
        foreach ($werte as $w) {
            $klassen[min($anzahl - 1, (int)floor(($w - $min) / $breite))]['anzahl']++;
        }
        return $klassen;
    }

    /**
     * Perzentile je Zeitpunkt über alle Läufe.
     * @param list<list<float|int>> $reihen jeder Lauf eine Zeitreihe gleicher Länge
     * @return list<array{p10:float, p25:float, p50:float, p75:float, p90:float}>
     */
    public static function faecher(array $reihen): array
    {
        if ($reihen === []) {
            return [];
        }
        $fach = [];
        for ($t = 0, $anzahl = count($reihen[0]); $t < $anzahl; $t++) {
            $spalte = array_column($reihen, $t);
            $fach[] = ['p10' => self::perzentil($spalte, 0.10), 'p25' => self::perzentil($spalte, 0.25), 'p50' => self::perzentil($spalte, 0.50),
                'p75' => self::perzentil($spalte, 0.75), 'p90' => self::perzentil($spalte, 0.90)];
        }
        return $fach;
    }

    /**
     * Mittel und Streuung aus Vergleichswerten; unter $mindest Werten gilt die Standardannahme.
     * @return array{mittel:float, streuung:float, aus_daten:bool, n:int}
     */
    public static function schaetzung(array $stichprobe, float $standardMittel, float $standardStreuung, int $mindest = self::MINDEST_WERTE): array
    {
        $werte = array_map('floatval', array_values($stichprobe));
        $n = count($werte);
        if ($n < $mindest || $n < 2) {
            return ['mittel' => $standardMittel, 'streuung' => $standardStreuung, 'aus_daten' => false, 'n' => $n];
        }
        return ['mittel' => array_sum($werte) / $n, 'streuung' => self::streuung($werte), 'aus_daten' => true, 'n' => $n];
    }

    /**
     * Treiber des Risikos: je Kandidat ein Lauf mit festgehaltenem Eingang; die Wirkung ist der Rückgang der Streuung
     * des Ergebnisses gegenüber dem Basislauf.
     * @param array<string,string> $kandidaten [Schlüssel => Anzeigename]
     * @return list<array{name:string, wirkung:float}> absteigend, ohne Wirkung 0, höchstens $max
     */
    public static function treiber(array $kandidaten, callable $modell, string $ergebnis, int $laeufe, int $start, int $max = 8): array
    {
        $basis = self::streuung(array_map('floatval', self::spalte(self::lauf($modell, $laeufe, $start), $ergebnis)));
        $liste = [];
        foreach ($kandidaten as $schluessel => $name) {
            $fest = self::streuung(array_map('floatval', self::spalte(self::lauf($modell, $laeufe, $start, [(string)$schluessel]), $ergebnis)));
            $wirkung = max(0.0, $basis - $fest);
            if ($wirkung > 1e-9) {
                $liste[] = ['name' => (string)$name, 'wirkung' => $wirkung];
            }
        }
        usort($liste, fn($a, $b) => $b['wirkung'] <=> $a['wirkung']);
        return array_slice($liste, 0, $max);
    }
}
