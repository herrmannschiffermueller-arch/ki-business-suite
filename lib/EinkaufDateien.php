<?php
declare(strict_types=1);

/**
 * Dateien zu einem Einkaufsvorgang (Leistungsverzeichnis, Zeichnung, Preisblatt …). Sie liegen mit dem
 * Datenschlüssel der Organisation verschlüsselt unter daten/<Ordner>/<Organisation>/.
 */
abstract class EinkaufDateien
{
    /** Tabelle, Spalte mit dem Bezug und Unterordner von daten/ – legt die Unterklasse fest. */
    protected const TABELLE = '';
    protected const SPALTE = '';
    protected const ORDNER = '';
    public const MAX_BYTES = 10 * 1048576;
    public const MAX_ANZAHL = 10;
    /** Erlaubte Typen (MIME => Endung): die des Archivs und zusätzlich Präsentationen. */
    public const TYPEN = Archiv::TYPEN + [
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
    ];

    /** @var array<string,string> abweichende Verzeichnisse je Unterklasse (Tests) */
    private static array $basis = [];

    public function __construct(protected PDO $pdo, protected int $orgId)
    {
    }

    /** Wirft EingabeFehler, wenn die Dateien dieses Vorgangs nicht (mehr) geändert werden dürfen. */
    abstract protected function aenderbarPflicht(int $bezugId): void;

    /** Für Tests: ein anderes Verzeichnis (null = Standard unter daten/). */
    public static function setzeBasis(?string $ordner): void
    {
        if ($ordner === null) {
            unset(self::$basis[static::class]);
        } else {
            self::$basis[static::class] = rtrim($ordner, '/\\');
        }
    }

    private static function basis(): string
    {
        return self::$basis[static::class] ?? KBS_WURZEL . '/daten/' . static::ORDNER;
    }

    private static function pfad(int $orgId, string $datei): ?string
    {
        return preg_match('/^[a-f0-9]{32}\.bin$/D', $datei) ? static::basis() . "/$orgId/$datei" : null;
    }

    public static function zuGross(): string
    {
        return 'Die Dateien sind zu groß (höchstens ' . (self::MAX_BYTES / 1048576) . ' MB je Datei).';
    }

    /** Für das accept-Attribut des Dateifelds. */
    public static function endungen(): string
    {
        return '.' . implode(',.', array_unique(self::TYPEN)) . ',.jpeg';
    }

    /**
     * Liest und prüft alle Dateien eines Mehrfach-Dateifelds aus $_FILES, bevor irgendetwas gespeichert wird.
     * $nurHochgeladen = false erlaubt in Tests lokale Dateien.
     * @return list<array{0:string, 1:string}> [Inhalt, Name]
     */
    public static function uploadsLesen(?array $feld, bool $nurHochgeladen = true): array
    {
        $liste = [];
        foreach ((array)($feld['error'] ?? []) as $i => $fehler) {
            if ($fehler === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $name = Archiv::sichererDateiname((string)($feld['name'][$i] ?? 'datei'));
            if (in_array($fehler, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new EingabeFehler(self::zuGross());
            }
            $tmp = (string)($feld['tmp_name'][$i] ?? '');
            if ($fehler !== UPLOAD_ERR_OK || ($nurHochgeladen && !is_uploaded_file($tmp)) || !is_file($tmp)) {
                throw new EingabeFehler("„{$name}“ konnte nicht hochgeladen werden.");
            }
            $inhalt = (string)file_get_contents($tmp);
            self::pruefen($inhalt, $name);
            $liste[] = [$inhalt, $name];
        }
        return $liste;
    }

    /** Prüft Größe und Typ (aus dem Inhalt) und gibt den MIME-Typ zurück. */
    private static function pruefen(string $inhalt, string $name): string
    {
        if ($inhalt === '') {
            throw new EingabeFehler("„{$name}“ ist leer.");
        }
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler(self::zuGross());
        }
        $mime = Archiv::mimeTyp($inhalt, $name);
        if (!isset(self::TYPEN[$mime])) {
            throw new EingabeFehler("„{$name}“: Dieses Format geht nicht. Möglich sind PDF, Word, Excel, PowerPoint, OpenDocument, Bilder (JPG, PNG, WebP), TXT und CSV.");
        }
        return $mime;
    }

    public function speichern(int $bezugId, int $benutzerId, string $inhalt, string $name): int
    {
        $mime = self::pruefen($inhalt, $name);
        $this->aenderbarPflicht($bezugId);
        if (count($this->liste($bezugId)) >= self::MAX_ANZAHL) {
            throw new EingabeFehler('Je Vorgang sind höchstens ' . self::MAX_ANZAHL . ' Dateien möglich.');
        }
        $datei = bin2hex(random_bytes(16)) . '.bin';
        $pfad = (string)static::pfad($this->orgId, $datei);
        if (!is_dir(dirname($pfad)) && !@mkdir(dirname($pfad), 0775, true) && !is_dir(dirname($pfad))) {
            throw new RuntimeException('Der Ordner für die Dateien konnte nicht angelegt werden.');
        }
        // Das vorangestellte Byte stellt sicher, dass Tresor immer verschlüsselt (wie bei den Rechnungsdateien).
        if (@file_put_contents($pfad, Tresor::zu($this->orgId, "\0" . $inhalt)) === false) {
            throw new RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }
        $this->pdo->prepare('INSERT INTO ' . static::TABELLE . ' (org_id, ' . static::SPALTE . ', benutzer_id, name, mime, groesse, datei, erstellt_am) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $bezugId, $benutzerId, Tresor::zu($this->orgId, Archiv::sichererDateiname($name)), $mime, strlen($inhalt), $datei, date('Y-m-d H:i:s')]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @return list<array{id:int, bezug_id:int, name:string, groesse:int}> */
    public function liste(int $bezugId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . static::TABELLE . ' WHERE org_id = ? AND ' . static::SPALTE . ' = ? ORDER BY id');
        $stmt->execute([$this->orgId, $bezugId]);
        return array_map(static::zeile(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{name:string, inhalt:string} */
    public function lesen(int $id): array
    {
        $z = $this->roh($id);
        $pfad = $z ? static::pfad($this->orgId, (string)$z['datei']) : null;
        $roh = $pfad !== null && is_file($pfad) ? Tresor::auf((string)file_get_contents($pfad)) : null;
        if (!is_string($roh) || $roh === '' || $roh[0] !== "\0") {
            throw new EingabeFehler('Diese Datei gibt es nicht (mehr).');
        }
        return ['name' => self::zeile($z)['name'], 'inhalt' => substr($roh, 1)];
    }

    /** Entfernt eine Datei eines Entwurfs; fremde oder unbekannte IDs bleiben ohne Wirkung. */
    public function loeschen(int $bezugId, int $id): void
    {
        $this->aenderbarPflicht($bezugId);
        $z = $this->roh($id);
        if ($z !== null && (int)$z[static::SPALTE] === $bezugId) {
            $this->entfernen($z);
        }
    }

    /** Vor dem Löschen des Vorgangs: Die Zeilen löschte die Datenbank, die Dateien blieben sonst liegen. */
    public function alleLoeschen(int $bezugId): void
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . static::TABELLE . ' WHERE org_id = ? AND ' . static::SPALTE . ' = ?');
        $stmt->execute([$this->orgId, $bezugId]);
        array_map($this->entfernen(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Beim endgültigen Löschen der Organisation (die Zeilen löscht die Datenbank). */
    public static function dateienDerOrganisationLoeschen(int $orgId): void
    {
        $ordner = static::basis() . '/' . $orgId;
        foreach (glob($ordner . '/*.bin') ?: [] as $pfad) {
            @unlink($pfad);
        }
        if (is_dir($ordner)) {
            @rmdir($ordner);
        }
    }

    private function roh(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . static::TABELLE . ' WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function zeile(array $z): array
    {
        return ['id' => (int)$z['id'], 'bezug_id' => (int)$z[static::SPALTE], 'name' => (string)Tresor::auf($z['name']), 'groesse' => (int)$z['groesse']];
    }

    private function entfernen(array $z): void
    {
        $pfad = static::pfad($this->orgId, (string)$z['datei']);
        if ($pfad !== null && is_file($pfad)) {
            @unlink($pfad);
        }
        $this->pdo->prepare('DELETE FROM ' . static::TABELLE . ' WHERE id = ? AND org_id = ?')->execute([$z['id'], $this->orgId]);
    }
}
