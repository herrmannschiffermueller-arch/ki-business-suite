<?php
declare(strict_types=1);

/**
 * Unterschriftbild eines Benutzers für Geschäftsbriefe: verschlüsselt unter daten/unterschriften/<zufall>.bin,
 * Name in kbs_benutzer.unterschrift. Eingesetzt wird es nur in Briefe, die die Person selbst erzeugt (BriefPdf).
 */
final class Unterschrift
{
    public const MAX_BYTES = 1024 * 1024;
    public const MAX_BREITE = 2000;
    public const MAX_HOEHE = 800;

    private static ?string $basis = null;

    /** Anderer Ablageordner (nur für Tests); null = daten/unterschriften. */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    public static function ordner(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/unterschriften';
    }

    /** $nurHochgeladen = false erlaubt Tests mit normalen Dateien. @throws EingabeFehler */
    public static function hochladen(PDO $pdo, int $orgId, int $benutzerId, ?array $datei, bool $nurHochgeladen = true): void
    {
        if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new EingabeFehler('Bitte ein Bild auswählen.');
        }
        $tmp = (string)($datei['tmp_name'] ?? '');
        if (($datei['error'] ?? 0) !== UPLOAD_ERR_OK || ($nurHochgeladen && !is_uploaded_file($tmp)) || !is_file($tmp)) {
            throw new EingabeFehler('Das Bild konnte nicht hochgeladen werden (höchstens 1 MB).');
        }
        if (filesize($tmp) > self::MAX_BYTES) {
            throw new EingabeFehler('Das Bild ist zu groß (höchstens 1 MB).');
        }
        $info = @getimagesize($tmp);
        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            throw new EingabeFehler('Die Unterschrift muss ein PNG- oder JPG-Bild sein.');
        }
        if ($info[0] > self::MAX_BREITE || $info[1] > self::MAX_HOEHE) {
            throw new EingabeFehler('Das Bild darf höchstens 2000 × 800 Pixel groß sein.');
        }
        // Probehalber in ein PDF setzen: nicht jede PNG-Variante kann der eigene PDF-Code lesen
        try {
            (new MinimalPdf())->bild($tmp, 0, 0, 100, 40);
        } catch (Throwable) {
            throw new EingabeFehler('Dieses Bild lässt sich nicht verwenden. Bitte speichere es als einfaches PNG- oder JPG-Bild.');
        }
        $daten = Profilbild::ohneMetadaten((string)file_get_contents($tmp), $info['mime']);
        if (!is_dir(self::ordner()) && !mkdir(self::ordner(), 0775, true) && !is_dir(self::ordner())) {
            throw new RuntimeException('Ordner für Unterschriften lässt sich nicht anlegen.');
        }
        $name = bin2hex(random_bytes(16)) . '.bin';
        if (file_put_contents(self::ordner() . "/$name", Tresor::zu($orgId, $daten)) === false) {
            throw new EingabeFehler('Das Bild konnte nicht gespeichert werden.');
        }
        $alt = self::name($pdo, $orgId, $benutzerId);
        $pdo->prepare('UPDATE kbs_benutzer SET unterschrift = ? WHERE id = ? AND org_id = ?')->execute([$name, $benutzerId, $orgId]);
        self::dateienLoeschen([$alt]);
    }

    public static function entfernen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        $alt = self::name($pdo, $orgId, $benutzerId);
        $pdo->prepare('UPDATE kbs_benutzer SET unterschrift = NULL WHERE id = ? AND org_id = ?')->execute([$benutzerId, $orgId]);
        self::dateienLoeschen([$alt]);
    }

    /** Entschlüsselter Inhalt oder null. */
    public static function inhalt(PDO $pdo, int $orgId, int $benutzerId): ?string
    {
        $pfad = self::pfad(self::name($pdo, $orgId, $benutzerId));
        return $pfad !== null ? Tresor::auf((string)file_get_contents($pfad)) : null;
    }

    /** Entschlüsselte Kopie als temporäre Datei (für das PDF), wird am Ende der Anfrage gelöscht. */
    public static function tempPfad(PDO $pdo, int $orgId, int $benutzerId): ?string
    {
        $daten = self::inhalt($pdo, $orgId, $benutzerId);
        if ($daten === null || ($temp = tempnam(sys_get_temp_dir(), 'kbs-u')) === false) {
            return null;
        }
        file_put_contents($temp, $daten);
        register_shutdown_function(static function () use ($temp): void {
            @unlink($temp);
        });
        return $temp;
    }

    public static function dateienLoeschen(array $namen): void
    {
        foreach ($namen as $name) {
            if (($pfad = self::pfad($name === null ? null : (string)$name)) !== null) {
                @unlink($pfad);
            }
        }
    }

    private static function name(PDO $pdo, int $orgId, int $benutzerId): ?string
    {
        $stmt = $pdo->prepare('SELECT unterschrift FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$benutzerId, $orgId]);
        $name = $stmt->fetchColumn();
        return is_string($name) && $name !== '' ? $name : null;
    }

    private static function pfad(?string $name): ?string
    {
        if ($name === null || !preg_match('/^[a-f0-9]{32}\.bin$/D', $name)) {
            return null;
        }
        $pfad = self::ordner() . "/$name";
        return is_file($pfad) ? $pfad : null;
    }
}
