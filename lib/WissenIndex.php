<?php
declare(strict_types=1);

/**
 * Suchindex der Wissensdatenbank. Je Fassung stehen in kbs_wissen_index nur gehashte Wörter (HMAC-SHA256 mit einem aus dem
 * Datenschlüssel der Organisation abgeleiteten Schlüssel, auf 12 Byte gekürzt) mit Gewicht und Herkunft – kein Klartext.
 * Wörter werden normalisiert (Kleinbuchstaben, ohne Umlaute), deutsche Stoppwörter und Wörter unter zwei Zeichen entfallen;
 * zu Wörtern ab vier Zeichen kommen Präfixe von 3 bis 6 Zeichen hinzu, damit „Reklam“ auch „Reklamation“ findet.
 * Die Kategorie-Sichtbarkeit prüft NICHT diese Klasse, sondern Wissen::suchen().
 */
final class WissenIndex
{
    public const MAX_TOKEN = 5000;
    public const MAX_TREFFER = 500;
    private const MAX_SUCHWOERTER = 8;
    private const MAX_WORTLAENGE = 40;
    public const GEWICHT = ['titel' => 5, 'schlagwort' => 4, 'text' => 1, 'anhang' => 1];
    private const ZUSTAENDE = ['entwurf', 'vorgelegt', 'veroeffentlicht', 'ersetzt', 'verworfen'];
    private const STOPPWOERTER = ['der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einen', 'einem', 'einer', 'eines', 'und', 'oder', 'ist',
        'sind', 'war', 'wird', 'werden', 'zu', 'zum', 'zur', 'von', 'vom', 'mit', 'bei', 'auf', 'aus', 'für', 'im', 'in', 'an', 'am', 'nicht', 'auch',
        'als', 'wie', 'wenn', 'dass', 'daß', 'es', 'er', 'sie', 'wir', 'ihr', 'ich', 'du', 'sich', 'so', 'nur', 'noch', 'aber', 'nach', 'über', 'unter',
        'vor', 'bis', 'durch', 'kann', 'können', 'soll', 'sollen', 'muss', 'müssen', 'hat', 'haben', 'hatte', 'wurde', 'wurden', 'dann', 'da', 'dort', 'hier'];

    /** @var array<string, true>|null normalisierte Stoppwörter */
    private static ?array $stopp = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------------------------------------------------------------- Wörter und Hashes

    /** @return list<string> normalisierte Wörter ohne Stoppwörter, eindeutig, in der Reihenfolge des Auftretens */
    private static function woerter(string $text): array
    {
        self::$stopp ??= array_fill_keys(array_map([Tresor::class, 'normal'], self::STOPPWOERTER), true);
        $roh = preg_split('/[^\p{L}\p{N}]+/u', Tresor::normal($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $aus = [];
        foreach ($roh as $w) {
            if (mb_strlen($w) >= 2 && !isset(self::$stopp[$w])) {
                $aus[$w] = true;
            }
        }
        return array_map('strval', array_keys($aus));
    }

    /**
     * Token eines Textes: die Wörter und zu Wörtern ab vier Zeichen die Präfixe „p:xyz“ (3 bis 6 Zeichen), eindeutig,
     * höchstens MAX_TOKEN (zuerst die Wörter).
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        $woerter = array_slice(self::woerter($text), 0, self::MAX_TOKEN);
        $aus = array_fill_keys($woerter, true);
        foreach ($woerter as $w) {
            $laenge = mb_strlen($w);
            for ($k = 3; $laenge >= 4 && $k <= min(6, $laenge); $k++) {
                if (count($aus) >= self::MAX_TOKEN) {
                    break 2;
                }
                $aus['p:' . mb_substr($w, 0, $k)] = true;
            }
        }
        return array_map('strval', array_keys($aus));
    }

    /**
     * Suchgruppen für eine Frage oder einen Suchbegriff: je Suchwort (höchstens acht, ohne Stoppwörter) die Token, unter denen
     * es im Index stehen kann (das Wort selbst, bei 3 bis 6 Zeichen auch als Präfix). Leer, wenn nichts Suchbares übrig bleibt.
     * @return list<list<string>>
     */
    public static function suchgruppen(string $begriff): array
    {
        $woerter = array_slice(array_map(fn($w) => mb_substr($w, 0, self::MAX_WORTLAENGE), self::woerter($begriff)), 0, self::MAX_SUCHWOERTER);
        $gruppen = [];
        foreach ($woerter as $w) {
            $laenge = mb_strlen($w);
            $gruppen[] = $laenge >= 3 && $laenge <= 6 ? [$w, 'p:' . $w] : [$w];
        }
        return $gruppen;
    }

    /** Hash eines Tokens (12 Byte), je Organisation verschieden. */
    public static function hash(int $orgId, string $token): string
    {
        return substr(hash_hmac('sha256', $token, 'kbs-wissen-index|' . Tresor::schluesselFuer($orgId), true), 0, 12);
    }

    // ---------------------------------------------------------------- Aufbau

    /**
     * Baut den Index einer Fassung neu auf (ersetzt den alten).
     * @param array{titel?: string, schlagwoerter?: string, text?: string, anhaenge?: array<int, string>} $teile Anhänge: Anhang-ID => ausgelesener Text
     */
    public function aufbauen(int $fassungId, array $teile): void
    {
        $quellen = [
            ['titel', 0, (string)($teile['titel'] ?? '')],
            ['schlagwort', 0, (string)($teile['schlagwoerter'] ?? '')],
            ['text', 0, (string)($teile['text'] ?? '')],
        ];
        foreach (($teile['anhaenge'] ?? []) as $anhangId => $text) {
            $quellen[] = ['anhang', (int)$anhangId, (string)$text];
        }
        $this->schreiben($fassungId, $quellen, '');
    }

    /**
     * Baut nur Titel, Schlagwörter und Text einer Fassung neu auf; die Token der Anhänge bleiben stehen.
     * @param array{titel?: string, schlagwoerter?: string, text?: string} $teile
     */
    public function aufbauenText(int $fassungId, array $teile): void
    {
        $this->schreiben($fassungId, [
            ['titel', 0, (string)($teile['titel'] ?? '')],
            ['schlagwort', 0, (string)($teile['schlagwoerter'] ?? '')],
            ['text', 0, (string)($teile['text'] ?? '')],
        ], " AND herkunft <> 'anhang'");
    }

    /** Ersetzt die Token eines Anhangs (Anhang-ID = Archiv-ID) in der Fassung; $text = null entfernt sie nur. */
    public function anhangAufbauen(int $fassungId, int $anhangId, ?string $text): void
    {
        $this->schreiben($fassungId, $text === null ? [] : [['anhang', $anhangId, $text]], " AND herkunft = 'anhang' AND anhang_id = " . $anhangId);
    }

    /** @param list<array{0:string, 1:int, 2:string}> $quellen Herkunft, Anhang-ID, Text; $loeschBedingung: SQL-Zusatz, welche alten Zeilen entfallen */
    private function schreiben(int $fassungId, array $quellen, string $loeschBedingung): void
    {
        $eigene = $this->pdo->inTransaction();
        if (!$eigene) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare('SELECT id FROM kbs_wissen_fassungen WHERE id = ? AND org_id = ?');
            $stmt->execute([$fassungId, $this->orgId]);
            if ($stmt->fetchColumn() === false) {
                throw new EingabeFehler('Die Fassung wurde nicht gefunden.');
            }
            $this->pdo->prepare('DELETE FROM kbs_wissen_index WHERE fassung_id = ? AND org_id = ?' . $loeschBedingung)->execute([$fassungId, $this->orgId]);
            foreach ($quellen as [$herkunft, $anhangId, $text]) {
                $zeilen = [];
                foreach (self::tokens($text) as $token) {
                    $zeilen[] = [$herkunft, $anhangId, bin2hex(self::hash($this->orgId, $token)), self::GEWICHT[$herkunft]];
                }
                foreach (array_chunk($zeilen, 500) as $teil) {
                    $werte = [];
                    foreach ($teil as [$h, $a, $hex, $g]) {
                        $werte[] = '(' . $this->orgId . ',' . $fassungId . ',' . $this->pdo->quote($h) . ',' . $a . ",UNHEX('" . $hex . "')," . $g . ')';
                    }
                    $this->pdo->exec('INSERT INTO kbs_wissen_index (org_id, fassung_id, herkunft, anhang_id, token, gewicht) VALUES ' . implode(',', $werte));
                }
            }
            if (!$eigene) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if (!$eigene && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function entfernen(int $fassungId): void
    {
        $this->pdo->prepare('DELETE FROM kbs_wissen_index WHERE fassung_id = ? AND org_id = ?')->execute([$fassungId, $this->orgId]);
    }

    // ---------------------------------------------------------------- Abfrage

    /**
     * Sucht Fassungen, die alle Suchwörter enthalten (UND), sortiert nach Summe der besten Gewichte je Suchwort, dann nach
     * Aktualität. Standardmäßig nur veröffentlichte Fassungen; Entwürfe und vorgelegte Fassungen anderer Autoren zeigt
     * $nurAutorId nicht (null = kein Autorenfilter).
     * @param list<string> $zustaende Zustände der Fassung (veroeffentlicht, entwurf, vorgelegt, ersetzt, verworfen)
     * @return list<array{fassung_id:int, artikel_id:int, kategorie_id:int, artikel_status:string, punkte:int, anhang_ids:list<int>}>
     * @throws EingabeFehler bei Begriffen unter zwei Zeichen oder nur aus Stoppwörtern
     */
    public function suchen(string $begriff, array $zustaende = ['veroeffentlicht'], ?int $nurAutorId = null): array
    {
        if (mb_strlen(trim(Tresor::normal($begriff))) < 2) {
            throw new EingabeFehler('Bitte gib mindestens zwei Zeichen als Suchbegriff ein.');
        }
        $woerter = array_slice(array_map(fn($w) => mb_substr($w, 0, self::MAX_WORTLAENGE), self::woerter($begriff)), 0, self::MAX_SUCHWOERTER);
        if ($woerter === []) {
            throw new EingabeFehler('Bitte gib einen aussagekräftigeren Suchbegriff ein (Füllwörter wie „und“ oder „die“ werden nicht gesucht).');
        }
        $zustaende = array_values(array_intersect($zustaende, self::ZUSTAENDE)) ?: ['veroeffentlicht'];

        $alle = [];
        $je = [];
        foreach ($woerter as $i => $w) {
            $tokens = [$w];
            $laenge = mb_strlen($w);
            if ($laenge >= 3 && $laenge <= 6) {
                $tokens[] = 'p:' . $w;
            }
            $hex = array_map(fn($t) => "UNHEX('" . bin2hex(self::hash($this->orgId, $t)) . "')", $tokens);
            $je[$i] = implode(',', $hex);
            array_push($alle, ...$hex);
        }
        $alleListe = implode(',', array_unique($alle));
        $punkte = implode(' + ', array_map(fn($l) => "COALESCE(MAX(CASE WHEN ix.token IN ($l) THEN ix.gewicht END), 0)", $je));
        $having = implode(' AND ', array_map(fn($l) => "SUM(ix.token IN ($l)) > 0", $je));
        $zustandListe = implode(',', array_map(fn($z) => $this->pdo->quote($z), $zustaende));
        $autor = $nurAutorId !== null ? " AND (f.zustand IN ('veroeffentlicht','ersetzt') OR f.autor_id = " . (int)$nurAutorId . ')' : '';

        $sql = "SELECT f.id AS fassung_id, f.artikel_id, a.kategorie_id, a.status AS artikel_status, ($punkte) AS punkte,
                GROUP_CONCAT(DISTINCT CASE WHEN ix.herkunft = 'anhang' AND ix.token IN ($alleListe) THEN ix.anhang_id END) AS anhang_ids
            FROM kbs_wissen_index ix
            JOIN kbs_wissen_fassungen f ON f.id = ix.fassung_id AND f.org_id = ix.org_id
            JOIN kbs_wissen_artikel a ON a.id = f.artikel_id AND a.org_id = f.org_id
            WHERE ix.org_id = " . $this->orgId . " AND f.zustand IN ($zustandListe)$autor AND ix.token IN ($alleListe)
            GROUP BY f.id, f.artikel_id, a.kategorie_id, a.status, f.geaendert_am
            HAVING $having
            ORDER BY punkte DESC, f.geaendert_am DESC, f.id DESC
            LIMIT " . self::MAX_TREFFER;
        $aus = [];
        foreach ($this->pdo->query($sql)->fetchAll() as $z) {
            $aus[] = [
                'fassung_id' => (int)$z['fassung_id'],
                'artikel_id' => (int)$z['artikel_id'],
                'kategorie_id' => (int)$z['kategorie_id'],
                'artikel_status' => (string)$z['artikel_status'],
                'punkte' => (int)$z['punkte'],
                'anhang_ids' => $z['anhang_ids'] === null || $z['anhang_ids'] === '' ? [] : array_map('intval', explode(',', (string)$z['anhang_ids'])),
            ];
        }
        return $aus;
    }
}
