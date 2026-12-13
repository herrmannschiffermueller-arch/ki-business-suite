<?php
declare(strict_types=1);

/** Logo-Upload: PNG, JPG oder WebP bis 2 MB; Ablage unter daten/logos mit Zufallsnamen. */
final class Logo
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const TYPEN = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public static function ordner(): string
    {
        return __DIR__ . '/../daten/logos';
    }

    /**
     * Prüft einen Eintrag aus $_FILES und speichert ihn. Gibt den Dateinamen zurück oder null, wenn nichts hochgeladen wurde.
     * $nurHochgeladen = false erlaubt Tests mit normalen Dateien.
     */
    public static function speichern(?array $datei, bool $nurHochgeladen = true): ?string
    {
        if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($datei['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new EingabeFehler(($datei['error'] === UPLOAD_ERR_INI_SIZE || $datei['error'] === UPLOAD_ERR_FORM_SIZE)
                ? 'Das Logo ist zu groß (höchstens 2 MB).' : 'Das Logo konnte nicht hochgeladen werden.');
        }
        $tmp = (string)$datei['tmp_name'];
        if ($nurHochgeladen && !is_uploaded_file($tmp)) {
            throw new EingabeFehler('Das Logo konnte nicht hochgeladen werden.');
        }
        if (filesize($tmp) > self::MAX_BYTES) {
            throw new EingabeFehler('Das Logo ist zu groß (höchstens 2 MB).');
        }
        $info = @getimagesize($tmp);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if ($info === false || !isset(self::TYPEN[$mime]) || $info['mime'] !== $mime) {
            throw new EingabeFehler('Das Logo muss ein PNG-, JPG- oder WebP-Bild sein.');
        }
        if ($info[0] > 5000 || $info[1] > 5000 || $info[0] < 16 || $info[1] < 16) {
            throw new EingabeFehler('Das Logo muss zwischen 16 und 5000 Pixel breit und hoch sein.');
        }
        if (!is_dir(self::ordner())) {
            mkdir(self::ordner(), 0775, true);
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::TYPEN[$mime];
        $ziel = self::ordner() . '/' . $name;
        if (!($nurHochgeladen ? move_uploaded_file($tmp, $ziel) : copy($tmp, $ziel))) {
            throw new EingabeFehler('Das Logo konnte nicht gespeichert werden.');
        }
        return $name;
    }

    public static function pfad(?string $name): ?string
    {
        if ($name === null || !preg_match('/^[a-f0-9]{32}\.(png|jpg|webp)$/', $name)) {
            return null;
        }
        $p = self::ordner() . '/' . $name;
        return is_file($p) ? $p : null;
    }

    public static function loeschen(?string $name): void
    {
        $p = self::pfad($name);
        if ($p !== null) {
            @unlink($p);
        }
    }
}
