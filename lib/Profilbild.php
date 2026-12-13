<?php
declare(strict_types=1);

/**
 * Profilbilder der Benutzer: PNG, JPG oder WebP bis 2 MB. Persönliche Daten – deshalb
 * - werden Metadaten entfernt (EXIF mit GPS-Position, Kamera, Aufnahmezeit; XMP; Textblöcke),
 * - mit GD (falls vorhanden) auf 256 × 256 Pixel quadratisch zugeschnitten und neu kodiert,
 * - verschlüsselt abgelegt (Tresor, Schlüssel der Organisation) unter daten/profilbilder/<Zufallsname>.bin.
 * Ausgeliefert wird nur an angemeldete Benutzer derselben Organisation (profilbild.php).
 */
final class Profilbild
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const KANTE = 256;
    private const TYPEN = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public static function ordner(): string
    {
        return KBS_WURZEL . '/daten/profilbilder';
    }

    /** Prüft einen Eintrag aus $_FILES, speichert ihn verschlüsselt und setzt ihn beim Benutzer (altes Bild wird gelöscht). */
    public static function hochladen(PDO $pdo, int $orgId, int $benutzerId, ?array $datei, bool $nurHochgeladen = true): void
    {
        if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new EingabeFehler('Bitte ein Bild auswählen.');
        }
        if (($datei['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new EingabeFehler(in_array($datei['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Das Bild ist zu groß (höchstens 2 MB).' : 'Das Bild konnte nicht hochgeladen werden.');
        }
        $tmp = (string)$datei['tmp_name'];
        if (($nurHochgeladen && !is_uploaded_file($tmp)) || !is_file($tmp)) {
            throw new EingabeFehler('Das Bild konnte nicht hochgeladen werden.');
        }
        if (filesize($tmp) > self::MAX_BYTES) {
            throw new EingabeFehler('Das Bild ist zu groß (höchstens 2 MB).');
        }
        $info = @getimagesize($tmp);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if ($info === false || !isset(self::TYPEN[$mime]) || $info['mime'] !== $mime) {
            throw new EingabeFehler('Das Profilbild muss ein PNG-, JPG- oder WebP-Bild sein.');
        }
        if ($info[0] > 6000 || $info[1] > 6000 || $info[0] < 32 || $info[1] < 32) {
            throw new EingabeFehler('Das Bild muss zwischen 32 und 6000 Pixel breit und hoch sein.');
        }
        $daten = self::verkleinern((string)file_get_contents($tmp), $mime) ?? self::ohneMetadaten((string)file_get_contents($tmp), $mime);

        if (!is_dir(self::ordner()) && !mkdir(self::ordner(), 0775, true) && !is_dir(self::ordner())) {
            throw new RuntimeException('Ordner für Profilbilder lässt sich nicht anlegen.');
        }
        $name = bin2hex(random_bytes(16)) . '.bin';
        if (file_put_contents(self::ordner() . '/' . $name, Tresor::zu($orgId, $daten)) === false) {
            throw new EingabeFehler('Das Bild konnte nicht gespeichert werden.');
        }
        $alt = self::dateiname($pdo, $orgId, $benutzerId);
        $pdo->prepare('UPDATE kbs_benutzer SET profilbild = ? WHERE id = ? AND org_id = ?')->execute([$name, $benutzerId, $orgId]);
        self::dateiLoeschen($alt);
    }

    public static function entfernen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        $alt = self::dateiname($pdo, $orgId, $benutzerId);
        $pdo->prepare('UPDATE kbs_benutzer SET profilbild = NULL WHERE id = ? AND org_id = ?')->execute([$benutzerId, $orgId]);
        self::dateiLoeschen($alt);
    }

    /** Entschlüsseltes Bild eines Benutzers der Organisation: [Inhalt, MIME-Typ] oder null. */
    public static function laden(PDO $pdo, int $orgId, int $benutzerId): ?array
    {
        $pfad = self::pfad(self::dateiname($pdo, $orgId, $benutzerId));
        if ($pfad === null) {
            return null;
        }
        $daten = (string)Tresor::auf((string)file_get_contents($pfad));
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($daten);
        return isset(self::TYPEN[$mime]) ? [$daten, $mime] : null;
    }

    private static function dateiname(PDO $pdo, int $orgId, int $benutzerId): ?string
    {
        $stmt = $pdo->prepare('SELECT profilbild FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$benutzerId, $orgId]);
        $n = $stmt->fetchColumn();
        return is_string($n) && $n !== '' ? $n : null;
    }

    private static function pfad(?string $name): ?string
    {
        if ($name === null || !preg_match('/^[a-f0-9]{32}\.bin$/', $name)) {
            return null;
        }
        $p = self::ordner() . '/' . $name;
        return is_file($p) ? $p : null;
    }

    /**
     * Löscht die Dateien mit diesen Namen (aus der Datenbank vor dem Löschen der Organisation gemerkt); fehlende und
     * ungültige Namen werden übergangen.
     */
    public static function dateienLoeschen(array $namen): void
    {
        foreach ($namen as $name) {
            self::dateiLoeschen($name === null ? null : (string)$name);
        }
    }

    private static function dateiLoeschen(?string $name): void
    {
        $p = self::pfad($name);
        if ($p !== null) {
            @unlink($p);
        }
    }

    /** Mit GD: mittig quadratisch zuschneiden, auf KANTE verkleinern, neu kodieren (ohne Metadaten). Ohne GD: null. */
    private static function verkleinern(string $daten, string $mime): ?string
    {
        if (!function_exists('imagecreatefromstring') || ($mime === 'image/webp' && !function_exists('imagewebp'))) {
            return null;
        }
        $bild = @imagecreatefromstring($daten);
        if ($bild === false) {
            return null;
        }
        $b = imagesx($bild);
        $h = imagesy($bild);
        $seite = min($b, $h);
        $ziel = imagecreatetruecolor(self::KANTE, self::KANTE);
        imagealphablending($ziel, false);
        imagesavealpha($ziel, true);
        imagecopyresampled($ziel, $bild, 0, 0, intdiv($b - $seite, 2), intdiv($h - $seite, 2), self::KANTE, self::KANTE, $seite, $seite);
        ob_start();
        match ($mime) {
            'image/png' => imagepng($ziel, null, 6),
            'image/webp' => imagewebp($ziel, null, 85),
            default => imagejpeg($ziel, null, 88),
        };
        return (string)ob_get_clean();
    }

    /** Entfernt Metadaten ohne Neukodierung: JPEG EXIF/XMP/IPTC und Kommentare, PNG-Text/EXIF-Blöcke, WebP EXIF/XMP. */
    public static function ohneMetadaten(string $d, string $mime): string
    {
        if ($mime === 'image/jpeg' && str_starts_with($d, "\xFF\xD8")) {
            $aus = "\xFF\xD8";
            $i = 2;
            while ($i + 4 <= strlen($d) && $d[$i] === "\xFF") {
                $marker = ord($d[$i + 1]);
                if ($marker === 0xDA) { // Bilddaten beginnen: Rest unverändert
                    return $aus . substr($d, $i);
                }
                $laenge = unpack('n', substr($d, $i + 2, 2))[1];
                $segment = substr($d, $i, 2 + $laenge);
                // APP1 (EXIF, XMP), APP13 (IPTC) und Kommentare verwerfen; Farbprofil (APP2) und Adobe (APP14) behalten
                if (!in_array($marker, [0xE1, 0xED, 0xFE], true)) {
                    $aus .= $segment;
                }
                $i += 2 + $laenge;
            }
            return $d;
        }
        if ($mime === 'image/png' && str_starts_with($d, "\x89PNG\r\n\x1a\n")) {
            $aus = substr($d, 0, 8);
            $i = 8;
            while ($i + 12 <= strlen($d)) {
                $laenge = unpack('N', substr($d, $i, 4))[1];
                $typ = substr($d, $i + 4, 4);
                $chunk = substr($d, $i, 12 + $laenge);
                if (!in_array($typ, ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME'], true)) {
                    $aus .= $chunk;
                }
                $i += 12 + $laenge;
            }
            return $aus;
        }
        if ($mime === 'image/webp' && str_starts_with($d, 'RIFF') && substr($d, 8, 4) === 'WEBP') {
            $aus = '';
            $i = 12;
            while ($i + 8 <= strlen($d)) {
                $typ = substr($d, $i, 4);
                $laenge = unpack('V', substr($d, $i + 4, 4))[1];
                $chunk = substr($d, $i, 8 + $laenge + ($laenge % 2));
                if ($typ === 'VP8X') {
                    $chunk[8] = chr(ord($chunk[8]) & ~0x0C); // Merker für EXIF und XMP löschen
                }
                if (!in_array($typ, ['EXIF', 'XMP '], true)) {
                    $aus .= $chunk;
                }
                $i += 8 + $laenge + ($laenge % 2);
            }
            return 'RIFF' . pack('V', strlen($aus) + 4) . 'WEBP' . $aus;
        }
        return $d;
    }
}
