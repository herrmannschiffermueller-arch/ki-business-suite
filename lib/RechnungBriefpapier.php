<?php
declare(strict_types=1);

/**
 * Eigenes Briefpapier für Rechnungen: JPG (A4 hoch) als Seitenhintergrund. Ablage unter
 * daten/briefpapier/<Organisation>/ mit Zufallsnamen, je Datei eine Zeile in kbs_rechnung_briefpapier.
 * Der Server nimmt nur JPG an, weil er ohne GD nichts umwandeln kann; PDF und DOCX macht der Browser vorher zu JPG
 * (assets/js/briefpapier.js).
 */
class RechnungBriefpapier
{
    /** Tabelle und Ordner unter daten/; BriefPapier (Geschäftsbriefe) überschreibt beide samt $basis. */
    protected const TABELLE = 'kbs_rechnung_briefpapier';
    protected const ORDNER = 'briefpapier';

    public const MAX_BYTES = 3 * 1024 * 1024;
    public const MIN_BREITE = 1240;
    public const MIN_HOEHE = 1754;
    public const MAX_JE_TAG = 20;

    protected static ?string $basis = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Anderer Ablageordner (nur für Tests); null = daten/briefpapier. */
    public static function setzeBasis(?string $ordner): void
    {
        static::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    public static function ordner(int $orgId): string
    {
        return (static::$basis ?? KBS_WURZEL . '/daten/' . static::ORDNER) . '/' . $orgId;
    }

    /**
     * Prüft einen Eintrag aus $_FILES und speichert ihn. Gibt die ID zurück oder null, wenn nichts hochgeladen wurde.
     * $nurHochgeladen = false erlaubt Tests mit normalen Dateien.
     * @throws EingabeFehler
     */
    public function speichern(?array $datei, bool $nurHochgeladen = true): ?int
    {
        if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        $zuGross = 'Das Briefpapier ist zu groß (höchstens 3 MB).';
        $fehler = $datei['error'] ?? UPLOAD_ERR_OK;
        if ($fehler !== UPLOAD_ERR_OK) {
            throw new EingabeFehler($fehler === UPLOAD_ERR_INI_SIZE || $fehler === UPLOAD_ERR_FORM_SIZE
                ? $zuGross : 'Das Briefpapier konnte nicht hochgeladen werden.');
        }
        $tmp = (string)$datei['tmp_name'];
        if ($nurHochgeladen && !is_uploaded_file($tmp)) {
            throw new EingabeFehler('Das Briefpapier wurde nicht hochgeladen.');
        }
        if (filesize($tmp) > self::MAX_BYTES) {
            throw new EingabeFehler($zuGross);
        }
        if (in_array(strtolower(pathinfo((string)($datei['name'] ?? ''), PATHINFO_EXTENSION)), ['pdf', 'docx'], true)) {
            throw new EingabeFehler('PDF und Word-Dateien wandelt der Browser vor dem Hochladen um. Das hat nicht geklappt: Bitte die Seite neu laden und die Datei noch einmal wählen oder ein JPG hochladen.');
        }
        $info = @getimagesize($tmp);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG || (new finfo(FILEINFO_MIME_TYPE))->file($tmp) !== 'image/jpeg') {
            throw new EingabeFehler('Das Briefpapier muss ein JPG-Bild sein.');
        }
        if (($info['channels'] ?? 0) !== 3) {
            throw new EingabeFehler('Das Briefpapier muss in RGB-Farben gespeichert sein (nicht CMYK oder Graustufen).');
        }
        if ($info[0] >= $info[1]) {
            throw new EingabeFehler('Das Briefpapier muss im Hochformat sein (A4 hoch).');
        }
        if ($info[0] < self::MIN_BREITE || $info[1] < self::MIN_HOEHE) {
            throw new EingabeFehler('Das Briefpapier muss mindestens ' . self::MIN_BREITE . ' × ' . self::MIN_HOEHE . ' Pixel groß sein (150 dpi).');
        }
        // A4 hoch: Das Bild wird auf die ganze Seite gezogen, andere Formate (z. B. US Letter) wären verzerrt
        if (abs($info[1] / $info[0] - 297 / 210) > 0.03) {
            throw new EingabeFehler('Das Briefpapier muss das Format A4 hoch haben (Seitenverhältnis 210 × 297).');
        }
        if (!self::vollstaendig($tmp)) {
            throw new EingabeFehler('Das Briefpapier ist unvollständig (abgeschnittene Datei). Bitte das Bild neu speichern und erneut hochladen.');
        }
        // Grenze je 24 Stunden statt insgesamt: Dateien werden nie gelöscht, sonst wäre die Organisation irgendwann gesperrt
        $zahl = $this->pdo->prepare('SELECT COUNT(*) FROM ' . static::TABELLE . ' WHERE org_id = ? AND erstellt_am > NOW() - INTERVAL 1 DAY');
        $zahl->execute([$this->orgId]);
        if ((int)$zahl->fetchColumn() >= self::MAX_JE_TAG) {
            throw new EingabeFehler('Es sind höchstens ' . self::MAX_JE_TAG . ' neue Briefpapier-Dateien innerhalb von 24 Stunden möglich. Bitte später erneut versuchen.');
        }
        $ordner = static::ordner($this->orgId);
        if (!is_dir($ordner) && !mkdir($ordner, 0775, true) && !is_dir($ordner)) {
            throw new EingabeFehler('Das Briefpapier konnte nicht gespeichert werden.');
        }
        $name = bin2hex(random_bytes(16)) . '.jpg';
        $ziel = "$ordner/$name";
        if (!($nurHochgeladen ? move_uploaded_file($tmp, $ziel) : copy($tmp, $ziel))) {
            throw new EingabeFehler('Das Briefpapier konnte nicht gespeichert werden.');
        }
        try {
            $this->pdo->prepare('INSERT INTO ' . static::TABELLE . ' (org_id, datei, erstellt_am) VALUES (?, ?, NOW())')->execute([$this->orgId, $name]);
        } catch (Throwable $e) {
            @unlink($ziel);
            throw $e;
        }
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Endet das JPG ordentlich (FF D9 in den letzten 64 KB, manche Kameras hängen Daten an)? Gesucht wird erst
     * hinter dem Beginn der Bilddaten: Ein Vorschaubild im EXIF-Block hat eine eigene Endmarke.
     */
    private static function vollstaendig(string $pfad): bool
    {
        $d = (string)file_get_contents($pfad);
        $laenge = strlen($d);
        // Abschnitte nach ihrer Längenangabe überspringen, bis zum Beginn der Bilddaten (FF DA)
        for ($pos = 2; $pos + 4 <= $laenge;) {
            $marke = ord($d[$pos + 1]);
            if ($d[$pos] !== "\xFF" || $marke === 0xFF) {
                $pos++;
            } elseif ($marke === 0x01 || ($marke >= 0xD0 && $marke <= 0xD7)) {
                $pos += 2;
            } elseif ($marke === 0xDA) {
                return strpos($d, "\xFF\xD9", max($pos, $laenge - 65536)) !== false;
            } else {
                $pos += 2 + unpack('n', $d, $pos + 2)[1];
            }
        }
        return false;
    }

    /** ID einer bereits abgelegten Datei dieser Organisation mit gleichem Inhalt, sonst null. */
    public function vorhandene(string $datei): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM ' . static::TABELLE . ' WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $inhalt = hash_file('sha256', $datei);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $pfad = $this->pfad((int)$id);
            if ($pfad !== null && hash_file('sha256', $pfad) === $inhalt) {
                return (int)$id;
            }
        }
        return null;
    }

    /** Zeitpunkt des Hochladens; leer für fremde oder unbekannte IDs. */
    public function erstelltAm(int $id): string
    {
        $stmt = $this->pdo->prepare('SELECT erstellt_am FROM ' . static::TABELLE . ' WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return (string)$stmt->fetchColumn();
    }

    /** Pfad der Datei; null ohne ID, für fremde Organisationen und wenn die Datei fehlt. */
    public function pfad(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT datei FROM ' . static::TABELLE . ' WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $name = (string)$stmt->fetchColumn();
        if (!preg_match('/^[a-f0-9]{32}\.jpg$/D', $name)) {
            return null;
        }
        $pfad = static::ordner($this->orgId) . "/$name";
        return is_file($pfad) ? $pfad : null;
    }

    public static function dateienDerOrganisationLoeschen(int $orgId): void
    {
        $ordner = static::ordner($orgId);
        foreach (glob($ordner . '/*.jpg') ?: [] as $pfad) {
            @unlink($pfad);
        }
        if (is_dir($ordner)) {
            @rmdir($ordner);
        }
    }
}
