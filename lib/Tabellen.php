<?php
declare(strict_types=1);

/** Die Tabelle wurde inzwischen an anderer Stelle gespeichert; es wird nichts überschrieben. */
final class TabellenKonflikt extends EingabeFehler
{
}

/**
 * Tabellenkalkulation (Werkzeuge): Tabellen mit einem Blatt je Benutzer. Gehört dem Benutzer, der sie anlegt; andere
 * Benutzer derselben Organisation sehen sie nur lesend, wenn sie freigegeben ist. JEDE Abfrage filtert nach
 * Organisation. Name und Inhalt sind mit dem Datenschlüssel der Organisation verschlüsselt. Gerechnet wird im Browser
 * (assets/js/tabellen/); der Server speichert nur die eingegebenen Rohwerte, nie berechnete Ergebnisse.
 *
 * Inhalt (JSON): {"z": {"A1": "Text, Zahl oder =Formel"}, "f": {"A1": {"b":1,"i":1,"a":"l|m|r","z":"zahl|euro|prozent|datum"}},
 * "w": {"A": 120}, "sp": 26, "ze": 200}
 */
final class Tabellen
{
    public const MAX_TABELLEN = 200;
    public const MAX_NAME = 120;
    public const MAX_BYTES = 2 * 1048576;
    public const MAX_SPALTEN = 52;
    public const MAX_ZEILEN = 1000;
    public const MAX_ZELLE = 2000;
    public const STANDARD_SPALTEN = 26;
    public const STANDARD_ZEILEN = 200;
    private const GIBT_ES_NICHT = 'Diese Tabelle gibt es nicht (mehr).';
    private const FORMATE = ['zahl', 'euro', 'prozent', 'datum'];

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId)
    {
    }

    /** Der Inhalt einer neuen, leeren Tabelle. */
    public static function leererInhalt(): string
    {
        return '{"z":{},"f":{},"w":{},"sp":' . self::STANDARD_SPALTEN . ',"ze":' . self::STANDARD_ZEILEN . '}';
    }

    // ---------- Lesen ----------

    /**
     * Eigene Tabellen, zuletzt geänderte zuerst, ohne Inhalt.
     * @return list<array{id:int, name:string, freigegeben:bool, geaendert_am:string}>
     */
    public function liste(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, `name`, freigegeben, geaendert_am FROM kbs_tabellen WHERE org_id = ? AND benutzer_id = ? ORDER BY geaendert_am DESC, id DESC');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        return array_map(static fn(array $z): array => ['id' => (int)$z['id'], 'name' => self::anzeigeName((string)Tresor::auf($z['name'])),
            'freigegeben' => (bool)$z['freigegeben'], 'geaendert_am' => (string)$z['geaendert_am']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Freigegebene Tabellen anderer Benutzer der Organisation (lesend), ohne Inhalt.
     * @return list<array{id:int, name:string, besitzer:string, geaendert_am:string}>
     */
    public function freigegebene(): array
    {
        $stmt = $this->pdo->prepare('SELECT t.id, t.`name`, t.geaendert_am, b.`name` AS besitzer FROM kbs_tabellen t JOIN kbs_benutzer b ON b.id = t.benutzer_id AND b.org_id = t.org_id'
            . ' WHERE t.org_id = ? AND t.benutzer_id <> ? AND t.freigegeben = 1 ORDER BY t.geaendert_am DESC, t.id DESC');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        return array_map(static fn(array $z): array => ['id' => (int)$z['id'], 'name' => self::anzeigeName((string)Tresor::auf($z['name'])),
            'besitzer' => (string)Tresor::auf($z['besitzer']), 'geaendert_am' => (string)$z['geaendert_am']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Eine eigene oder freigegebene Tabelle samt Inhalt und Version. „eigene“ = false: nur lesen.
     * @return array{id:int, name:string, inhalt:string, freigegeben:bool, version:int, eigene:bool, besitzer:string, geaendert_am:string}
     * @throws EingabeFehler
     */
    public function laden(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT t.*, b.`name` AS besitzer FROM kbs_tabellen t JOIN kbs_benutzer b ON b.id = t.benutzer_id AND b.org_id = t.org_id'
            . ' WHERE t.id = ? AND t.org_id = ? AND (t.benutzer_id = ? OR t.freigegeben = 1)');
        $stmt->execute([$id, $this->orgId, $this->benutzerId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new EingabeFehler(self::GIBT_ES_NICHT);
        return ['id' => (int)$z['id'], 'name' => self::anzeigeName((string)Tresor::auf($z['name'])), 'inhalt' => (string)Tresor::auf($z['inhalt']),
            'freigegeben' => (bool)$z['freigegeben'], 'version' => (int)$z['version'], 'eigene' => (int)$z['benutzer_id'] === $this->benutzerId,
            'besitzer' => (string)Tresor::auf($z['besitzer']), 'geaendert_am' => (string)$z['geaendert_am']];
    }

    // ---------- Ändern ----------

    /** Legt eine Tabelle an (leer oder mit geprüftem Inhalt, etwa aus einer CSV-Datei) und gibt die Nummer zurück. @throws EingabeFehler */
    public function anlegen(string $name, ?string $inhalt = null): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_tabellen WHERE org_id = ? AND benutzer_id = ?');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        if ((int)$stmt->fetchColumn() >= self::MAX_TABELLEN) {
            throw new EingabeFehler('Du hast schon ' . self::MAX_TABELLEN . ' Tabellen. Bitte lösche zuerst nicht mehr benötigte.');
        }
        $name = self::name($name);
        $inhalt = self::pruefeInhalt($inhalt ?? self::leererInhalt());
        $jetzt = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO kbs_tabellen (org_id, benutzer_id, `name`, inhalt, erstellt_am, geaendert_am) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $this->benutzerId, Tresor::zu($this->orgId, $name), Tresor::zu($this->orgId, $inhalt), $jetzt, $jetzt]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Speichert Inhalt (JSON) und/oder Namen einer eigenen Tabelle, wenn $version noch stimmt; gibt die neue Version zurück.
     * @throws EingabeFehler|TabellenKonflikt
     */
    public function speichern(int $id, ?string $inhalt, ?string $name, int $version): int
    {
        $this->eigene($id);
        $spalten = [];
        if ($inhalt !== null) {
            $spalten['inhalt'] = Tresor::zu($this->orgId, self::pruefeInhalt($inhalt));
        }
        if ($name !== null) {
            $spalten['name'] = Tresor::zu($this->orgId, self::name($name));
        }
        $spalten['geaendert_am'] = date('Y-m-d H:i:s');
        $setzen = implode(', ', array_map(static fn(string $s): string => "`$s` = ?", array_keys($spalten)));
        $stmt = $this->pdo->prepare("UPDATE kbs_tabellen SET $setzen, version = version + 1 WHERE id = ? AND org_id = ? AND benutzer_id = ? AND version = ?");
        $stmt->execute([...array_values($spalten), $id, $this->orgId, $this->benutzerId, $version]);
        if ($stmt->rowCount() !== 1) {
            throw new TabellenKonflikt('Diese Tabelle wurde inzwischen an anderer Stelle gespeichert. Lade die Seite neu, bevor du weiterarbeitest.');
        }
        return $version + 1;
    }

    /** Gibt eine eigene Tabelle für die Organisation frei (nur lesend) oder nimmt die Freigabe zurück. */
    public function freigeben(int $id, bool $an): void
    {
        $this->eigene($id);
        $this->pdo->prepare('UPDATE kbs_tabellen SET freigegeben = ? WHERE id = ? AND org_id = ? AND benutzer_id = ?')->execute([$an ? 1 : 0, $id, $this->orgId, $this->benutzerId]);
    }

    /**
     * Legt einen festgehaltenen Stand einer eigenen Tabelle als CSV-Datei ins Archiv (Werte wie angezeigt, ohne Formeln).
     * Die CSV-Datei baut der Browser, denn nur dort läuft die Formelrechnung. Liegt schon ein Stand vor, entsteht eine
     * neue Version; ein unveränderter Stand wird abgelehnt.
     * @return int Nummer des Archiveintrags
     * @throws EingabeFehler
     */
    public function archivieren(int $id, string $csv): int
    {
        $this->eigene($id);
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId, $this->benutzerId)
            ?? throw new EingabeFehler('Das Archiv ist für eure Organisation nicht freigeschaltet.');
        $csv = (string)preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        if (trim($csv) === '' || strlen($csv) > self::MAX_BYTES || !mb_check_encoding($csv, 'UTF-8')) {
            throw new EingabeFehler('Der Stand der Tabelle ist leer oder zu groß für das Archiv.');
        }
        $csv = "\xEF\xBB\xBF" . $csv; // Excel erkennt so die Umlaute
        $tabelle = $this->laden($id);
        $vorgaenger = null;
        foreach ($archiv->zuBezug('tabelle', $id) as $e) {
            if ($e['status'] === 'aktiv') {
                $vorgaenger = $e;
                break;
            }
        }
        if ($vorgaenger !== null && $vorgaenger['sha256'] === hash('sha256', $csv)) {
            throw new EingabeFehler('Dieser Stand liegt schon im Archiv.');
        }
        return $archiv->ablegen($csv, 'Tabelle ' . $tabelle['name'] . ' ' . date('Y-m-d') . '.csv', 'tabellen', 'sonstiges', 'tabelle', $id, date('Y-m-d'),
            $vorgaenger !== null ? (int)$vorgaenger['id'] : null);
    }

    /** Löscht eine eigene Tabelle endgültig. */
    public function loeschen(int $id): void
    {
        $this->eigene($id);
        Archiv::quelleEntferntFallsAktiv($this->pdo, $this->orgId, 'tabelle', $id, null, 'Tabelle gelöscht');
        $this->pdo->prepare('DELETE FROM kbs_tabellen WHERE id = ? AND org_id = ? AND benutzer_id = ?')->execute([$id, $this->orgId, $this->benutzerId]);
    }

    /** Beim Löschen eines Benutzers (die Fremdschlüssel würden es auch tun, so bleibt es ausdrücklich). */
    public static function benutzerLoeschen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        $pdo->prepare('DELETE FROM kbs_tabellen WHERE org_id = ? AND benutzer_id = ?')->execute([$orgId, $benutzerId]);
    }

    // ---------- Prüfung ----------

    /** Prüft und normalisiert den Inhalt; gibt das JSON zurück, das gespeichert wird. @throws EingabeFehler */
    public static function pruefeInhalt(string $json): string
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new EingabeFehler('Die Tabelle ist zu groß (höchstens ' . (self::MAX_BYTES / 1048576) . ' MB).');
        }
        $d = json_decode($json, true);
        if (!is_array($d) || array_is_list($d) && $d !== []) {
            throw new EingabeFehler('Der Inhalt der Tabelle ist ungültig.');
        }
        $sp = (int)($d['sp'] ?? self::STANDARD_SPALTEN);
        $ze = (int)($d['ze'] ?? self::STANDARD_ZEILEN);
        if ($sp < 1 || $sp > self::MAX_SPALTEN || $ze < 1 || $ze > self::MAX_ZEILEN) {
            throw new EingabeFehler('Eine Tabelle hat höchstens ' . self::MAX_SPALTEN . ' Spalten und ' . self::MAX_ZEILEN . ' Zeilen.');
        }
        $z = [];
        foreach ((array)($d['z'] ?? []) as $ref => $wert) {
            if (!self::zellenBezug((string)$ref, $sp, $ze)) {
                throw new EingabeFehler('Der Inhalt der Tabelle ist ungültig (Zelle „' . mb_substr((string)$ref, 0, 20) . '“).');
            }
            if (!is_string($wert) && !is_int($wert) && !is_float($wert)) {
                throw new EingabeFehler('Der Inhalt der Tabelle ist ungültig (Zelle ' . $ref . ').');
            }
            $wert = (string)$wert;
            if (mb_strlen($wert) > self::MAX_ZELLE) {
                throw new EingabeFehler('Eine Zelle hat höchstens ' . self::MAX_ZELLE . ' Zeichen (' . $ref . ').');
            }
            if ($wert !== '') {
                $z[(string)$ref] = $wert;
            }
        }
        $f = [];
        foreach ((array)($d['f'] ?? []) as $ref => $fm) {
            if (!self::zellenBezug((string)$ref, $sp, $ze) || !is_array($fm)) {
                throw new EingabeFehler('Der Inhalt der Tabelle ist ungültig (Format ' . mb_substr((string)$ref, 0, 20) . ').');
            }
            $eintrag = [];
            if (!empty($fm['b'])) {
                $eintrag['b'] = 1;
            }
            if (!empty($fm['i'])) {
                $eintrag['i'] = 1;
            }
            if (isset($fm['a']) && in_array($fm['a'], ['l', 'm', 'r'], true)) {
                $eintrag['a'] = $fm['a'];
            }
            if (isset($fm['z']) && in_array($fm['z'], self::FORMATE, true)) {
                $eintrag['z'] = $fm['z'];
            }
            if ($eintrag !== []) {
                $f[(string)$ref] = $eintrag;
            }
        }
        $w = [];
        foreach ((array)($d['w'] ?? []) as $spalte => $breite) {
            if (!preg_match('/^[A-Z]{1,2}$/D', (string)$spalte) || !is_numeric($breite)) {
                throw new EingabeFehler('Der Inhalt der Tabelle ist ungültig (Spaltenbreite).');
            }
            $w[(string)$spalte] = max(40, min(600, (int)$breite));
        }
        return json_encode(['z' => (object)$z, 'f' => (object)$f, 'w' => (object)$w, 'sp' => $sp, 'ze' => $ze], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function zellenBezug(string $ref, int $sp, int $ze): bool
    {
        if (!preg_match('/^([A-Z]{1,2})([1-9]\d{0,3})$/D', $ref, $m)) {
            return false;
        }
        $spalte = strlen($m[1]) === 1 ? ord($m[1]) - 64 : (ord($m[1][0]) - 64) * 26 + ord($m[1][1]) - 64;
        return $spalte <= $sp && (int)$m[2] <= $ze;
    }

    private static function name(string $name): string
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            throw new EingabeFehler('Bitte gib der Tabelle einen Namen.');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new EingabeFehler('Der Name hat höchstens ' . self::MAX_NAME . ' Zeichen.');
        }
        return $name;
    }

    private static function anzeigeName(string $name): string
    {
        return $name !== '' ? $name : 'Ohne Namen';
    }

    private function eigene(int $id): void
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM kbs_tabellen WHERE id = ? AND org_id = ? AND benutzer_id = ?');
        $stmt->execute([$id, $this->orgId, $this->benutzerId]);
        if ($stmt->fetchColumn() === false) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
    }
}
