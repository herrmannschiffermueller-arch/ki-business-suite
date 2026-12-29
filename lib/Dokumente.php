<?php
declare(strict_types=1);

/**
 * Dokumente (Werkzeuge): Schriftstücke je Benutzer. Gehört dem Benutzer, der sie anlegt; andere Benutzer derselben
 * Organisation sehen sie nur lesend, wenn sie freigegeben sind. JEDE Abfrage filtert nach Organisation. Name und Inhalt
 * (bereinigtes HTML, siehe Formattext) sind mit dem Datenschlüssel der Organisation verschlüsselt.
 */
final class Dokumente
{
    public const MAX_DOKUMENTE = 500;
    public const MAX_NAME = 120;
    /** Höchstlänge des Editor-HTML. Deutlich unter Formattext::MAX_EINGABE, damit nirgends still gekürzt wird. */
    public const MAX_ZEICHEN = 100000;
    private const ZU_LANG = 'Der Text ist zu lang. Bitte verteile ihn auf mehrere Dokumente.';
    private const GIBT_ES_NICHT = 'Dieses Dokument gibt es nicht (mehr).';

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId)
    {
    }

    /** @return list<array{id:int, name:string, freigegeben:bool, geaendert_am:string}> eigene, zuletzt geänderte zuerst */
    public function liste(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, `name`, freigegeben, geaendert_am FROM kbs_dokumente WHERE org_id = ? AND benutzer_id = ? ORDER BY geaendert_am DESC, id DESC');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        return array_map(static fn(array $z): array => ['id' => (int)$z['id'], 'name' => (string)Tresor::auf($z['name']),
            'freigegeben' => (bool)$z['freigegeben'], 'geaendert_am' => (string)$z['geaendert_am']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array{id:int, name:string, besitzer:string, geaendert_am:string}> von anderen freigegeben (nur lesend) */
    public function freigegebene(): array
    {
        $stmt = $this->pdo->prepare('SELECT d.id, d.`name`, d.geaendert_am, b.`name` AS besitzer FROM kbs_dokumente d JOIN kbs_benutzer b ON b.id = d.benutzer_id AND b.org_id = d.org_id'
            . ' WHERE d.org_id = ? AND d.benutzer_id <> ? AND d.freigegeben = 1 ORDER BY d.geaendert_am DESC, d.id DESC');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        return array_map(static fn(array $z): array => ['id' => (int)$z['id'], 'name' => (string)Tresor::auf($z['name']),
            'besitzer' => (string)Tresor::auf($z['besitzer']), 'geaendert_am' => (string)$z['geaendert_am']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Ein eigenes oder freigegebenes Dokument samt Inhalt. „eigene“ = false: nur lesen.
     * @return array{id:int, name:string, inhalt:string, freigegeben:bool, version:int, eigene:bool, besitzer:string}
     * @throws EingabeFehler
     */
    public function laden(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT d.*, b.`name` AS besitzer FROM kbs_dokumente d JOIN kbs_benutzer b ON b.id = d.benutzer_id AND b.org_id = d.org_id'
            . ' WHERE d.id = ? AND d.org_id = ? AND (d.benutzer_id = ? OR d.freigegeben = 1)');
        $stmt->execute([$id, $this->orgId, $this->benutzerId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new EingabeFehler(self::GIBT_ES_NICHT);
        return ['id' => (int)$z['id'], 'name' => (string)Tresor::auf($z['name']), 'inhalt' => (string)Tresor::auf($z['inhalt']),
            'freigegeben' => (bool)$z['freigegeben'], 'version' => (int)$z['version'], 'eigene' => (int)$z['benutzer_id'] === $this->benutzerId,
            'besitzer' => (string)Tresor::auf($z['besitzer'])];
    }

    /** Legt ein leeres Dokument an und gibt die Nummer zurück. @throws EingabeFehler */
    public function anlegen(string $name): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_dokumente WHERE org_id = ? AND benutzer_id = ?');
        $stmt->execute([$this->orgId, $this->benutzerId]);
        if ((int)$stmt->fetchColumn() >= self::MAX_DOKUMENTE) {
            throw new EingabeFehler('Du hast schon ' . self::MAX_DOKUMENTE . ' Dokumente. Bitte lösche zuerst nicht mehr benötigte.');
        }
        $jetzt = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO kbs_dokumente (org_id, benutzer_id, `name`, inhalt, erstellt_am, geaendert_am) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $this->benutzerId, Tresor::zu($this->orgId, self::name($name)), Tresor::zu($this->orgId, ''), $jetzt, $jetzt]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Speichert Inhalt (HTML aus dem Editor) und Namen eines eigenen Dokuments, wenn $version noch stimmt. Gibt die
     * Version zurück; sie bleibt gleich, wenn sich nichts geändert hat.
     * @throws EingabeFehler
     */
    public function speichern(int $id, string $inhalt, string $name, int $version): int
    {
        $alt = $this->laden($id);
        if (!$alt['eigene']) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        $name = self::name($name);
        $inhalt = self::bereinigen($inhalt);
        if ($alt['version'] === $version && $alt['name'] === $name && $alt['inhalt'] === $inhalt) {
            return $version;
        }
        $stmt = $this->pdo->prepare('UPDATE kbs_dokumente SET `name` = ?, inhalt = ?, geaendert_am = ?, version = version + 1 WHERE id = ? AND org_id = ? AND benutzer_id = ? AND version = ?');
        $stmt->execute([Tresor::zu($this->orgId, $name), Tresor::zu($this->orgId, $inhalt), date('Y-m-d H:i:s'), $id, $this->orgId, $this->benutzerId, $version]);
        if ($stmt->rowCount() !== 1) {
            throw new EingabeFehler('Dieses Dokument wurde inzwischen an anderer Stelle gespeichert. Kopiere deinen Text und lade die Seite neu.');
        }
        return $version + 1;
    }

    /** Gibt ein eigenes Dokument für die Organisation frei (nur lesend) oder nimmt die Freigabe zurück. */
    public function freigeben(int $id, bool $an): void
    {
        $this->eigene($id);
        $this->pdo->prepare('UPDATE kbs_dokumente SET freigegeben = ? WHERE id = ? AND org_id = ? AND benutzer_id = ?')->execute([$an ? 1 : 0, $id, $this->orgId, $this->benutzerId]);
    }

    /** Löscht ein eigenes Dokument endgültig. */
    public function loeschen(int $id): void
    {
        $this->eigene($id);
        $this->pdo->prepare('DELETE FROM kbs_dokumente WHERE id = ? AND org_id = ? AND benutzer_id = ?')->execute([$id, $this->orgId, $this->benutzerId]);
    }

    /** Beim Löschen eines Benutzers (die Fremdschlüssel würden es auch tun, so bleibt es ausdrücklich). */
    public static function benutzerLoeschen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        $pdo->prepare('DELETE FROM kbs_dokumente WHERE org_id = ? AND benutzer_id = ?')->execute([$orgId, $benutzerId]);
    }

    /**
     * HTML aus dem Editor auf die erlaubten Blöcke bringen (zum Speichern und zum erneuten Anzeigen nach einem Fehler).
     * Der vorangestellte leere Absatz sorgt dafür, dass auch eine erste Zeile ohne <p> als HTML gelesen wird und nicht
     * als sichtbarer Quelltext erscheint; er entfällt beim Bereinigen wieder.
     */
    public static function fuerEditor(string $html): string
    {
        return $html === '' ? '' : Formattext::bereinigen('<p></p>' . $html);
    }

    private static function bereinigen(string $html): string
    {
        if (mb_strlen($html) > self::MAX_ZEICHEN) {
            throw new EingabeFehler(self::ZU_LANG);
        }
        $html = self::fuerEditor($html);
        if (mb_strlen($html) > Formattext::MAX_EINGABE) { // Maskieren (&quot; usw.) verlängert den Text
            throw new EingabeFehler(self::ZU_LANG);
        }
        return $html;
    }

    private static function name(string $name): string
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            throw new EingabeFehler('Bitte gib dem Dokument einen Namen.');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new EingabeFehler('Der Name hat höchstens ' . self::MAX_NAME . ' Zeichen.');
        }
        return $name;
    }

    private function eigene(int $id): void
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM kbs_dokumente WHERE id = ? AND org_id = ? AND benutzer_id = ?');
        $stmt->execute([$id, $this->orgId, $this->benutzerId]);
        if ($stmt->fetchColumn() === false) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
    }
}
