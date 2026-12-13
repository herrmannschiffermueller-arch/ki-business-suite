<?php
declare(strict_types=1);

/**
 * Im KI-Assistenten hochgeladene Dateien, die an eine Mail angehängt werden sollen. Sie liegen mit dem Datenschlüssel der
 * Organisation verschlüsselt unter daten/agent-uploads/<Organisation>/ und bleiben nur bis zum Versand, höchstens
 * einen Tag. Nur der Besitzer der Postfächer (AgentBausteine, Baustein „mail“) lädt hoch und sieht seine Dateien.
 */
final class AgentUpload
{
    public const MAX_ANZAHL = 5;
    public const MAX_BYTES = 20 * 1024 * 1024;
    private const STUNDEN = 24;

    private static ?string $basis = null;

    /** Für Tests: ein anderes Verzeichnis (null = Standard daten/agent-uploads). */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    private static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/agent-uploads';
    }

    private static function pfad(int $orgId, string $datei): ?string
    {
        return preg_match('/^[a-f0-9]{32}\.bin$/D', $datei) ? self::basis() . "/$orgId/$datei" : null;
    }

    private static function grenze(): string
    {
        return date('Y-m-d H:i:s', time() - self::STUNDEN * 3600);
    }

    public static function speichern(PDO $pdo, array $org, int $benutzerId, string $inhalt, string $name): int
    {
        $orgId = (int)$org['id'];
        if (Agent::lokal($org) || !AgentBausteine::darf($org, $benutzerId, 'mail', $pdo)) {
            throw new EingabeFehler('Dateien lädt nur hoch, wer die Postfächer im KI-Assistenten nutzt (Arbeitsweise „Mit KI-Modell“).');
        }
        self::aufraeumen($pdo);
        if ($inhalt === '') {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        $vorhanden = self::liste($pdo, $orgId, $benutzerId);
        if (count($vorhanden) >= self::MAX_ANZAHL) {
            throw new EingabeFehler('Es sind höchstens ' . self::MAX_ANZAHL . ' Dateien gleichzeitig vorgemerkt.');
        }
        if (array_sum(array_column($vorhanden, 'groesse')) + strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler('Die Anhänge dürfen zusammen höchstens ' . (self::MAX_BYTES / 1048576) . ' MB groß sein.');
        }
        $datei = bin2hex(random_bytes(16)) . '.bin';
        $pfad = (string)self::pfad($orgId, $datei);
        if (!is_dir(dirname($pfad)) && !@mkdir(dirname($pfad), 0775, true) && !is_dir(dirname($pfad))) {
            throw new RuntimeException('Der Ordner für hochgeladene Dateien konnte nicht angelegt werden.');
        }
        // Das vorangestellte Byte stellt sicher, dass Tresor immer verschlüsselt – auch wenn die Datei wie ein
        // bereits verschlüsselter Wert beginnt.
        if (@file_put_contents($pfad, Tresor::zu($orgId, "\0" . $inhalt)) === false) {
            throw new RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }
        $pdo->prepare('INSERT INTO kbs_agent_uploads (org_id, benutzer_id, name, groesse, datei, erstellt_am) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$orgId, $benutzerId, Tresor::zu($orgId, Archiv::sichererDateiname($name)), strlen($inhalt), $datei, date('Y-m-d H:i:s')]);
        return (int)$pdo->lastInsertId();
    }

    /** @return list<array{id:int, name:string, groesse:int}> vorgemerkte Dateien des Benutzers */
    public static function liste(PDO $pdo, int $orgId, int $benutzerId): array
    {
        $stmt = $pdo->prepare('SELECT id, name, groesse FROM kbs_agent_uploads WHERE org_id = ? AND benutzer_id = ? AND erstellt_am >= ? ORDER BY id');
        $stmt->execute([$orgId, $benutzerId, self::grenze()]);
        return array_map(static fn(array $z): array => ['id' => (int)$z['id'], 'name' => (string)Tresor::auf($z['name']), 'groesse' => (int)$z['groesse']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{name:string, inhalt:string} */
    public static function lesen(PDO $pdo, int $orgId, int $benutzerId, int $id): array
    {
        $stmt = $pdo->prepare('SELECT name, datei FROM kbs_agent_uploads WHERE id = ? AND org_id = ? AND benutzer_id = ? AND erstellt_am >= ?');
        $stmt->execute([$id, $orgId, $benutzerId, self::grenze()]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC);
        $pfad = $z ? self::pfad($orgId, (string)$z['datei']) : null;
        if ($pfad === null || !is_file($pfad)) {
            throw new EingabeFehler('Diese hochgeladene Datei gibt es nicht mehr. Bitte noch einmal hochladen.');
        }
        return ['name' => (string)Tresor::auf($z['name']), 'inhalt' => substr((string)Tresor::auf((string)file_get_contents($pfad)), 1)];
    }

    public static function loeschen(PDO $pdo, int $orgId, int $benutzerId, int $id): void
    {
        self::entfernen($pdo, 'org_id = ? AND benutzer_id = ? AND id = ?', [$orgId, $benutzerId, $id]);
    }

    public static function benutzerLoeschen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        self::entfernen($pdo, 'org_id = ? AND benutzer_id = ?', [$orgId, $benutzerId]);
    }

    /** Alle vorgemerkten Dateien der Organisation (die persönlichen Zugänge werden gelöscht oder übernommen). */
    public static function organisationLeeren(PDO $pdo, int $orgId): void
    {
        self::entfernen($pdo, 'org_id = ?', [$orgId]);
    }

    /** Löscht Abgelaufenes aller Organisationen, auch liegen gebliebene Dateien ohne Datensatz. */
    public static function aufraeumen(PDO $pdo): void
    {
        self::entfernen($pdo, 'erstellt_am < ?', [self::grenze()]);
        foreach (glob(self::basis() . '/*/*.bin') ?: [] as $pfad) {
            if ((int)@filemtime($pfad) < time() - self::STUNDEN * 3600) {
                @unlink($pfad);
            }
        }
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

    private static function entfernen(PDO $pdo, string $bedingung, array $werte): void
    {
        $stmt = $pdo->prepare("SELECT id, org_id, datei FROM kbs_agent_uploads WHERE $bedingung");
        $stmt->execute($werte);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $z) {
            $pfad = self::pfad((int)$z['org_id'], (string)$z['datei']);
            if ($pfad !== null && is_file($pfad)) {
                @unlink($pfad);
            }
            $pdo->prepare('DELETE FROM kbs_agent_uploads WHERE id = ?')->execute([$z['id']]);
        }
    }
}
