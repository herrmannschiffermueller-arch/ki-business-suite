<?php
declare(strict_types=1);

/**
 * Fotos zu Kontakten: das Porträt einer Person oder das Logo bzw. Foto einer Firma. PNG, JPG oder WebP bis 2 MB.
 * Persönliche Daten – deshalb wie bei den Profilbildern (Profilbild):
 * - Metadaten werden entfernt (EXIF mit GPS-Position, Kamera, Aufnahmezeit; XMP; Textblöcke),
 * - mit GD (falls vorhanden) verkleinert und neu kodiert: Personen quadratisch zugeschnitten auf 256 × 256 Pixel,
 *   Firmen ohne Zuschnitt auf höchstens 256 Pixel Kantenlänge (damit ein Logo vollständig bleibt),
 * - verschlüsselt abgelegt (Tresor, Schlüssel der Organisation) unter daten/kontaktfotos/<Zufallsname>.bin;
 *   der Dateiname steht in kbs_kontakte.foto.
 * Ausgeliefert wird nur an angemeldete Benutzer derselben Organisation (kontakte/foto.php).
 */
final class KontaktFoto
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const KANTE = 256;
    private const TYPEN = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    private static ?string $basis = null;

    /** Für Tests: ein anderes Verzeichnis (null = Standard daten/kontaktfotos). */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    public static function ordner(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/kontaktfotos';
    }

    /**
     * Prüft einen Eintrag aus $_FILES und bereitet das Bild auf (Metadaten entfernt, verkleinert). null, wenn keine Datei
     * gewählt wurde. Speichert noch nichts – so scheitert ein ungültiges Foto, bevor der Kontakt gespeichert wird.
     * @return array{daten:string, mime:string}|null
     * @throws EingabeFehler
     */
    public static function vorbereiten(?array $datei, string $kontaktTyp, bool $nurHochgeladen = true): ?array
    {
        if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($datei['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new EingabeFehler(in_array($datei['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Das Foto ist zu groß (höchstens 2 MB).' : 'Das Foto konnte nicht hochgeladen werden.');
        }
        $tmp = (string)$datei['tmp_name'];
        if (($nurHochgeladen && !is_uploaded_file($tmp)) || !is_file($tmp)) {
            throw new EingabeFehler('Das Foto konnte nicht hochgeladen werden.');
        }
        if (filesize($tmp) > self::MAX_BYTES) {
            throw new EingabeFehler('Das Foto ist zu groß (höchstens 2 MB).');
        }
        $info = @getimagesize($tmp);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if ($info === false || !isset(self::TYPEN[$mime]) || $info['mime'] !== $mime) {
            throw new EingabeFehler('Das Foto muss ein PNG-, JPG- oder WebP-Bild sein.');
        }
        if ($info[0] > 6000 || $info[1] > 6000 || $info[0] < 32 || $info[1] < 32) {
            throw new EingabeFehler('Das Foto muss zwischen 32 und 6000 Pixel breit und hoch sein.');
        }
        $roh = (string)file_get_contents($tmp);
        return ['daten' => self::verkleinern($roh, $mime, $kontaktTyp === 'firma') ?? Profilbild::ohneMetadaten($roh, $mime), 'mime' => $mime];
    }

    /** Speichert ein vorbereitetes Foto beim Kontakt der Organisation (ein altes Foto wird gelöscht). */
    public static function speichern(PDO $pdo, int $orgId, int $kontaktId, array $bild): void
    {
        if (!is_dir(self::ordner()) && !mkdir(self::ordner(), 0775, true) && !is_dir(self::ordner())) {
            throw new RuntimeException('Ordner für Kontaktfotos lässt sich nicht anlegen.');
        }
        $alt = self::dateiname($pdo, $orgId, $kontaktId);
        $name = bin2hex(random_bytes(16)) . '.bin';
        if (file_put_contents(self::ordner() . '/' . $name, Tresor::zu($orgId, $bild['daten'])) === false) {
            throw new EingabeFehler('Das Foto konnte nicht gespeichert werden.');
        }
        $pdo->prepare('UPDATE kbs_kontakte SET foto = ? WHERE id = ? AND org_id = ?')->execute([$name, $kontaktId, $orgId]);
        self::dateiLoeschen($alt);
    }

    public static function entfernen(PDO $pdo, int $orgId, int $kontaktId): void
    {
        $alt = self::dateiname($pdo, $orgId, $kontaktId);
        $pdo->prepare('UPDATE kbs_kontakte SET foto = NULL WHERE id = ? AND org_id = ?')->execute([$kontaktId, $orgId]);
        self::dateiLoeschen($alt);
    }

    /** Entschlüsseltes Foto eines Kontakts der Organisation: [Inhalt, MIME-Typ] oder null. */
    public static function laden(PDO $pdo, int $orgId, int $kontaktId): ?array
    {
        $pfad = self::pfad(self::dateiname($pdo, $orgId, $kontaktId));
        if ($pfad === null) {
            return null;
        }
        $daten = (string)Tresor::auf((string)file_get_contents($pfad));
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($daten);
        return isset(self::TYPEN[$mime]) ? [$daten, $mime] : null;
    }

    /** Foto oder – ohne Foto – die Initialen (Spalten id, typ, foto des Kontakts). $klassen: Größe und Farben, z. B. 'size-12 bg-akzent-hauch'. */
    public static function html(array $k, string $name, string $klassen): string
    {
        $form = ($k['typ'] ?? '') === 'firma' ? 'rounded-lg' : 'rounded-full';
        if (!empty($k['foto'])) {
            $src = url('kontakte/foto.php', ['id' => (int)$k['id'], 'v' => substr((string)$k['foto'], 0, 8)]);
            return '<img src="' . e($src) . '" alt="" class="shrink-0 ' . $form . ' ' . (($k['typ'] ?? '') === 'firma' ? 'object-contain bg-white' : 'object-cover') . ' ' . e($klassen) . '">';
        }
        return '<span class="grid shrink-0 place-items-center ' . $form . ' ' . e($klassen) . '" aria-hidden="true">' . e(initialen($name)) . '</span>';
    }

    private static function dateiname(PDO $pdo, int $orgId, int $kontaktId): ?string
    {
        $stmt = $pdo->prepare('SELECT foto FROM kbs_kontakte WHERE id = ? AND org_id = ?');
        $stmt->execute([$kontaktId, $orgId]);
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

    /** Löscht die Dateien mit diesen Namen (vor dem Löschen der Zeilen gemerkt); fehlende und ungültige Namen werden übergangen. */
    public static function dateienLoeschen(array $namen): void
    {
        foreach ($namen as $name) {
            self::dateiLoeschen($name === null ? null : (string)$name);
        }
    }

    /** Dateinamen der Fotos aller Kontakte einer Organisation (zum Löschen der Dateien nach dem Löschen der Organisation). */
    public static function namenDerOrganisation(PDO $pdo, int $orgId): array
    {
        $stmt = $pdo->prepare('SELECT foto FROM kbs_kontakte WHERE org_id = ? AND foto IS NOT NULL');
        $stmt->execute([$orgId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function dateiLoeschen(?string $name): void
    {
        $p = self::pfad($name);
        if ($p !== null) {
            @unlink($p);
        }
    }

    /** Mit GD: Person quadratisch zuschneiden, Firma nur verkleinern; auf KANTE bringen und neu kodieren (ohne Metadaten). Ohne GD: null. */
    private static function verkleinern(string $daten, string $mime, bool $ohneZuschnitt): ?string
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
        if ($ohneZuschnitt) {
            $faktor = min(1.0, self::KANTE / max($b, $h));
            $zb = max(1, (int)round($b * $faktor));
            $zh = max(1, (int)round($h * $faktor));
            $quelle = [0, 0, $b, $h];
        } else {
            $seite = min($b, $h);
            $zb = $zh = self::KANTE;
            $quelle = [intdiv($b - $seite, 2), intdiv($h - $seite, 2), $seite, $seite];
        }
        $ziel = imagecreatetruecolor($zb, $zh);
        imagealphablending($ziel, false);
        imagesavealpha($ziel, true);
        imagecopyresampled($ziel, $bild, 0, 0, $quelle[0], $quelle[1], $zb, $zh, $quelle[2], $quelle[3]);
        ob_start();
        match ($mime) {
            'image/png' => imagepng($ziel, null, 6),
            'image/webp' => imagewebp($ziel, null, 85),
            default => imagejpeg($ziel, null, 88),
        };
        return (string)ob_get_clean();
    }
}
