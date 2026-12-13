<?php
declare(strict_types=1);

/**
 * Dateianhänge an Rechnungen (jedes Format). Die Dateien liegen mit dem Datenschlüssel der Organisation verschlüsselt
 * unter daten/rechnung-anhaenge/<Organisation>/. Solange eine neue Rechnung noch nicht gespeichert ist, hängen sie an
 * einem zufälligen Formular-Schlüssel und verfallen nach einem Tag. Nach dem Stellen kann man nur noch ergänzen.
 */
final class RechnungAnhaenge
{
    public const MAX_ANZAHL = 10;
    public const MAX_BYTES = 5 * 1048576;
    /** PDF und Anhänge zusammen: Größere Mails weisen viele Postfächer ab. */
    public const MAX_MAIL_BYTES = 20 * 1048576;
    private const STUNDEN = 24;
    private const GIBT_ES_NICHT = 'Diesen Anhang gibt es nicht (mehr).';

    private static ?string $basis = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Für Tests: ein anderes Verzeichnis (null = Standard daten/rechnung-anhaenge). */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    private static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/rechnung-anhaenge';
    }

    private static function pfad(int $orgId, string $datei): ?string
    {
        return preg_match('/^[a-f0-9]{32}\.bin$/D', $datei) ? self::basis() . "/$orgId/$datei" : null;
    }

    public static function neuerSchluessel(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function gueltigerSchluessel(string $formular): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $formular) === 1;
    }

    /** Hängt eine Datei an die Rechnung oder, bei einer noch nicht gespeicherten, an den Formular-Schlüssel. */
    public function speichern(?int $rechnungId, string $formular, int $benutzerId, string $inhalt, string $name): int
    {
        if ($rechnungId !== null) {
            $this->rechnungStatus($rechnungId) ?? throw new EingabeFehler('Rechnung nicht gefunden.');
            $formular = '';
        } elseif (!self::gueltigerSchluessel($formular)) {
            throw new EingabeFehler('Bitte die Seite neu laden und die Datei noch einmal wählen.');
        }
        self::aufraeumen($this->pdo);
        if ($inhalt === '') {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler(self::zuGross());
        }
        if (count($this->liste($rechnungId, $formular, $benutzerId)) >= self::MAX_ANZAHL) {
            throw new EingabeFehler('Eine Rechnung hat höchstens ' . self::MAX_ANZAHL . ' Anhänge.');
        }
        $datei = bin2hex(random_bytes(16)) . '.bin';
        $pfad = (string)self::pfad($this->orgId, $datei);
        if (!is_dir(dirname($pfad)) && !@mkdir(dirname($pfad), 0775, true) && !is_dir(dirname($pfad))) {
            throw new RuntimeException('Der Ordner für Rechnungsanhänge konnte nicht angelegt werden.');
        }
        // Das vorangestellte Byte stellt sicher, dass Tresor immer verschlüsselt – auch wenn die Datei wie ein
        // bereits verschlüsselter Wert beginnt.
        if (@file_put_contents($pfad, Tresor::zu($this->orgId, "\0" . $inhalt)) === false) {
            throw new RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }
        $this->pdo->prepare('INSERT INTO kbs_rechnung_anhaenge (org_id, rechnung_id, formular, benutzer_id, name, groesse, datei, erstellt_am) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $rechnungId, $formular, $benutzerId, Tresor::zu($this->orgId, Archiv::sichererDateiname($name)), strlen($inhalt), $datei, date('Y-m-d H:i:s')]);
        return (int)$this->pdo->lastInsertId();
    }

    public static function zuGross(): string
    {
        return 'Die Datei ist zu groß (höchstens ' . (self::MAX_BYTES / 1048576) . ' MB je Datei).';
    }

    /** @return list<array{id:int, name:string, groesse:int}> Anhänge der Rechnung bzw. eigene Dateien am Formular-Schlüssel */
    public function liste(?int $rechnungId, string $formular = '', int $benutzerId = 0): array
    {
        [$wo, $werte] = $rechnungId !== null
            ? ['rechnung_id = ?', [$rechnungId]]
            : ['rechnung_id IS NULL AND formular = ? AND benutzer_id = ?', [$formular, $benutzerId]];
        $stmt = $this->pdo->prepare("SELECT id, name, groesse FROM kbs_rechnung_anhaenge WHERE org_id = ? AND $wo ORDER BY id");
        $stmt->execute([$this->orgId, ...$werte]);
        return array_map(static fn(array $z): array => ['id' => (int)$z['id'], 'name' => (string)Tresor::auf($z['name']), 'groesse' => (int)$z['groesse']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{name:string, inhalt:string} */
    public function lesen(int $id, int $benutzerId): array
    {
        $z = $this->zeile($id, $benutzerId);
        $pfad = self::pfad($this->orgId, (string)$z['datei']);
        if ($pfad === null || !is_file($pfad)) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        return ['name' => (string)Tresor::auf($z['name']), 'inhalt' => substr((string)Tresor::auf((string)file_get_contents($pfad)), 1)];
    }

    public function loeschen(int $id, int $benutzerId): void
    {
        $z = $this->zeile($id, $benutzerId);
        if ($z['rechnung_id'] !== null && $this->rechnungStatus((int)$z['rechnung_id']) !== 'entwurf') {
            throw new EingabeFehler('Anhänge einer gestellten Rechnung werden nicht mehr entfernt.');
        }
        self::entfernen($this->pdo, 'id = ?', [$id]);
    }

    /** Ordnet die an einem neuen Formular hochgeladenen Dateien der gespeicherten Rechnung zu. */
    public function binden(string $formular, int $benutzerId, int $rechnungId): void
    {
        if (!self::gueltigerSchluessel($formular) || $this->rechnungStatus($rechnungId) === null) {
            return;
        }
        $this->pdo->prepare("UPDATE kbs_rechnung_anhaenge SET rechnung_id = ?, formular = '' WHERE org_id = ? AND benutzer_id = ? AND rechnung_id IS NULL AND formular = ?")
            ->execute([$rechnungId, $this->orgId, $benutzerId, $formular]);
    }

    /**
     * Anhänge für die Rechnungsmail; null = alle.
     * @return list<array{name:string, mime:string, inhalt:string}>
     */
    public function fuerVersand(int $rechnungId, ?array $ids = null): array
    {
        $vorhanden = array_column($this->liste($rechnungId), 'id');
        $ids = $ids === null ? $vorhanden : array_values(array_unique(array_map('intval', $ids)));
        if (array_diff($ids, $vorhanden) !== []) {
            throw new EingabeFehler(self::GIBT_ES_NICHT . ' Bitte die Seite neu laden.');
        }
        return array_map(function (int $id): array {
            $a = $this->lesen($id, 0);
            return ['name' => $a['name'], 'mime' => 'application/octet-stream', 'inhalt' => $a['inhalt']];
        }, $ids);
    }

    public function rechnungLoeschen(int $rechnungId): void
    {
        self::entfernen($this->pdo, 'org_id = ? AND rechnung_id = ?', [$this->orgId, $rechnungId]);
    }

    /** Löscht nie zugeordnete Dateien aller Organisationen nach einem Tag. */
    public static function aufraeumen(PDO $pdo): void
    {
        self::entfernen($pdo, 'rechnung_id IS NULL AND erstellt_am < ?', [date('Y-m-d H:i:s', time() - self::STUNDEN * 3600)]);
    }

    /** Beim endgültigen Löschen der Organisation (die Zeilen löscht die Datenbank). */
    public static function dateienDerOrganisationLoeschen(int $orgId): void
    {
        $ordner = self::basis() . '/' . $orgId;
        foreach (glob($ordner . '/*.bin') ?: [] as $pfad) {
            @unlink($pfad);
        }
        if (is_dir($ordner)) {
            @rmdir($ordner);
        }
    }

    /** Zeile eines Anhangs der Organisation; noch nicht zugeordnete nur für den, der sie hochgeladen hat. */
    private function zeile(int $id, int $benutzerId): array
    {
        $stmt = $this->pdo->prepare('SELECT rechnung_id, benutzer_id, name, datei FROM kbs_rechnung_anhaenge WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$z || ($z['rechnung_id'] === null && (int)$z['benutzer_id'] !== $benutzerId)) {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        return $z;
    }

    private function rechnungStatus(int $rechnungId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT status FROM kbs_rechnungen WHERE id = ? AND org_id = ?');
        $stmt->execute([$rechnungId, $this->orgId]);
        $status = $stmt->fetchColumn();
        return $status === false ? null : (string)$status;
    }

    private static function entfernen(PDO $pdo, string $bedingung, array $werte): void
    {
        $stmt = $pdo->prepare("SELECT id, org_id, datei FROM kbs_rechnung_anhaenge WHERE $bedingung");
        $stmt->execute($werte);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $z) {
            $pfad = self::pfad((int)$z['org_id'], (string)$z['datei']);
            if ($pfad !== null && is_file($pfad)) {
                @unlink($pfad);
            }
            $pdo->prepare('DELETE FROM kbs_rechnung_anhaenge WHERE id = ?')->execute([$z['id']]);
        }
    }
}
