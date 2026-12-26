<?php
declare(strict_types=1);

/**
 * Belege zu Reiseposten (PDF oder Foto). Sie liegen mit dem Datenschlüssel der Organisation verschlüsselt unter
 * daten/reise-belege/<Organisation>/. Rechte prüft Reisen; diese Klasse prüft nur die Organisation.
 */
final class ReiseBelege
{
    private const GIBT_ES_NICHT = 'Diesen Beleg gibt es nicht (mehr).';

    private static ?string $basis = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Für Tests: ein anderes Verzeichnis (null = Standard daten/reise-belege). */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    private static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/reise-belege';
    }

    private static function pfad(int $orgId, string $datei): ?string
    {
        return preg_match('/^[a-f0-9]{32}\.bin$/D', $datei) ? self::basis() . "/$orgId/$datei" : null;
    }

    public function speichern(int $postenId, string $inhalt, string $name): int
    {
        if ($inhalt === '') {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        if (strlen($inhalt) > EingangsrechnungDateien::MAX_BYTES) {
            throw new EingabeFehler(EingangsrechnungDateien::zuGross());
        }
        $mime = Archiv::mimeTyp($inhalt, $name);
        if (!isset(EingangsrechnungDateien::TYPEN[$mime])) {
            throw new EingabeFehler('Bitte den Beleg als PDF oder Bild (JPG, PNG, WebP) hochladen.');
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_reise_posten WHERE id = ? AND org_id = ?');
        $stmt->execute([$postenId, $this->orgId]);
        if ((int)$stmt->fetchColumn() !== 1) {
            throw new EingabeFehler('Diesen Posten gibt es nicht (mehr).');
        }
        $datei = bin2hex(random_bytes(16)) . '.bin';
        $pfad = (string)self::pfad($this->orgId, $datei);
        if (!is_dir(dirname($pfad)) && !@mkdir(dirname($pfad), 0775, true) && !is_dir(dirname($pfad))) {
            throw new RuntimeException('Der Ordner für Reisebelege konnte nicht angelegt werden.');
        }
        // Das vorangestellte Byte stellt sicher, dass Tresor immer verschlüsselt (wie bei den Eingangsrechnungen).
        if (@file_put_contents($pfad, Tresor::zu($this->orgId, "\0" . $inhalt)) === false) {
            throw new RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }
        $this->pdo->prepare('INSERT INTO kbs_reise_belege (org_id, posten_id, datei, name, mime, sha256, groesse) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $postenId, $datei, Tresor::zu($this->orgId, Archiv::sichererDateiname($name)), $mime, hash('sha256', $inhalt), strlen($inhalt)]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @return array{inhalt:string, name:string, mime:string} */
    public function lesen(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT datei, name, mime FROM kbs_reise_belege WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new EingabeFehler(self::GIBT_ES_NICHT);
        $pfad = self::pfad($this->orgId, (string)$z['datei']);
        $roh = $pfad !== null && is_file($pfad) ? Tresor::auf((string)file_get_contents($pfad)) : null;
        if (!is_string($roh) || $roh === '' || $roh[0] !== "\0") {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        return ['inhalt' => substr($roh, 1), 'name' => (string)$z['name'], 'mime' => (string)$z['mime']];
    }

    public function loeschen(int $id): void
    {
        $stmt = $this->pdo->prepare('SELECT datei FROM kbs_reise_belege WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $datei = $stmt->fetchColumn();
        if ($datei === false) {
            return;
        }
        $pfad = self::pfad($this->orgId, (string)$datei);
        if ($pfad !== null && is_file($pfad)) {
            @unlink($pfad);
        }
        $this->pdo->prepare('DELETE FROM kbs_reise_belege WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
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
}
