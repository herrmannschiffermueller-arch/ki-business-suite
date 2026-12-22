<?php
declare(strict_types=1);

/**
 * Dateien zu Eingangsrechnungen (PDF, Foto, Scan, E-Rechnung als XML). Sie liegen mit dem Datenschlüssel der Organisation verschlüsselt unter
 * daten/eingangsrechnung-dateien/<Organisation>/. Eine hochgeladene Datei hängt zunächst an keiner Rechnung: Sie wartet
 * auf den Workflow „Rechnung hochladen“ (siehe WorkflowRechnungHochladen) oder auf das Erfassungsformular und wird beim
 * Eintragen der Rechnung zugeordnet. Nie zugeordnete Dateien verfallen nach einem Tag – außer, ein offener Workflow-Lauf
 * wartet noch auf sie.
 */
final class EingangsrechnungDateien
{
    public const MAX_BYTES = 10 * 1048576;
    /** Erlaubte Typen (MIME => Endung); alles andere kann das KI-Modell nicht als Rechnung lesen. */
    public const TYPEN = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    /** E-Rechnungen als XML; sie stehen bewusst nicht in TYPEN, denn XML geht nie an die KI. */
    private const XML_TYPEN = ['application/xml', 'text/xml'];
    private const STUNDEN = 24;
    private const GIBT_ES_NICHT = 'Diese Datei gibt es nicht (mehr).';

    private static ?string $basis = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** Für Tests: ein anderes Verzeichnis (null = Standard daten/eingangsrechnung-dateien). */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    private static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/eingangsrechnung-dateien';
    }

    private static function pfad(int $orgId, string $datei): ?string
    {
        return preg_match('/^[a-f0-9]{32}\.bin$/D', $datei) ? self::basis() . "/$orgId/$datei" : null;
    }

    public static function istXml(string $mime): bool
    {
        return in_array($mime, self::XML_TYPEN, true);
    }

    /** XML wird nur angenommen, wenn es eine E-Rechnung ist – auch eine, die sich nicht übernehmen lässt. */
    private static function istERechnung(string $inhalt): bool
    {
        try {
            return ERechnungLeser::lesen($inhalt) !== null;
        } catch (ERechnungAbgelehnt) {
            return true;
        }
    }

    public static function zuGross(): string
    {
        return 'Die Datei ist zu groß (höchstens ' . (self::MAX_BYTES / 1048576) . ' MB).';
    }

    /** Prüft einen Eintrag aus $_FILES und liefert [Inhalt, Name]; die Art prüft erst speichern(). $nurHochgeladen = false erlaubt in Tests lokale Dateien. */
    public static function uploadLesen(?array $datei, bool $nurHochgeladen = true): array
    {
        if ($datei === null || !is_string($datei['tmp_name'] ?? null) || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new EingabeFehler('Bitte eine Datei auswählen.');
        }
        if (in_array($datei['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new EingabeFehler(self::zuGross());
        }
        if (($datei['error'] ?? 0) !== UPLOAD_ERR_OK || ($nurHochgeladen && !is_uploaded_file($datei['tmp_name'])) || !is_file($datei['tmp_name'])) {
            throw new EingabeFehler('Die Datei konnte nicht hochgeladen werden.');
        }
        $inhalt = (string)file_get_contents($datei['tmp_name']);
        return [$inhalt, Archiv::sichererDateiname((string)($datei['name'] ?? 'rechnung'))];
    }

    /** Legt die Datei ab (noch ohne Rechnung) und gibt ihre ID zurück. */
    public function speichern(int $benutzerId, string $inhalt, string $name): int
    {
        if ($inhalt === '') {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler(self::zuGross());
        }
        $mime = Archiv::mimeTyp($inhalt, $name);
        if (!isset(self::TYPEN[$mime]) && !(self::istXml($mime) && self::istERechnung($inhalt))) {
            throw new EingabeFehler('Bitte die Rechnung als PDF, Bild oder E-Rechnung (XML) hochladen; Bilder als JPG, PNG oder WebP.');
        }
        self::aufraeumen($this->pdo);
        $datei = bin2hex(random_bytes(16)) . '.bin';
        $pfad = (string)self::pfad($this->orgId, $datei);
        if (!is_dir(dirname($pfad)) && !@mkdir(dirname($pfad), 0775, true) && !is_dir(dirname($pfad))) {
            throw new RuntimeException('Der Ordner für Rechnungsdateien konnte nicht angelegt werden.');
        }
        // Das vorangestellte Byte stellt sicher, dass Tresor immer verschlüsselt – auch wenn die Datei wie ein
        // bereits verschlüsselter Wert beginnt.
        if (@file_put_contents($pfad, Tresor::zu($this->orgId, "\0" . $inhalt)) === false) {
            throw new RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }
        $this->pdo->prepare('INSERT INTO kbs_einkauf_er_dateien (org_id, rechnung_id, benutzer_id, name, mime, groesse, datei, erstellt_am) VALUES (?, NULL, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $benutzerId, Tresor::zu($this->orgId, Archiv::sichererDateiname($name)), $mime, strlen($inhalt), $datei, date('Y-m-d H:i:s')]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @return array{id:int, rechnung_id:?int, name:string, mime:string, groesse:int}|null Angaben zur Datei der Organisation */
    public function info(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, rechnung_id, name, mime, groesse FROM kbs_einkauf_er_dateien WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC);
        return $z ? self::zeile($z) : null;
    }

    /** @return list<array{id:int, rechnung_id:?int, name:string, mime:string, groesse:int}> Dateien einer Rechnung */
    public function liste(int $rechnungId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, rechnung_id, name, mime, groesse FROM kbs_einkauf_er_dateien WHERE org_id = ? AND rechnung_id = ? ORDER BY id');
        $stmt->execute([$this->orgId, $rechnungId]);
        return array_map(self::zeile(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{name:string, mime:string, inhalt:string} */
    public function lesen(int $id): array
    {
        $z = $this->info($id) ?? throw new EingabeFehler(self::GIBT_ES_NICHT);
        $stmt = $this->pdo->prepare('SELECT datei FROM kbs_einkauf_er_dateien WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $pfad = self::pfad($this->orgId, (string)$stmt->fetchColumn());
        $roh = $pfad !== null && is_file($pfad) ? Tresor::auf((string)file_get_contents($pfad)) : null;
        if (!is_string($roh) || $roh === '' || $roh[0] !== "\0") {
            throw new EingabeFehler(self::GIBT_ES_NICHT);
        }
        return ['name' => $z['name'], 'mime' => $z['mime'], 'inhalt' => substr($roh, 1)];
    }

    /** Hängt eine noch freie Datei an die Rechnung; false, wenn sie fehlt oder schon zugeordnet ist. */
    public function zuordnen(int $id, int $rechnungId): bool
    {
        $stmt = $this->pdo->prepare('UPDATE kbs_einkauf_er_dateien SET rechnung_id = ? WHERE id = ? AND org_id = ? AND rechnung_id IS NULL');
        $stmt->execute([$rechnungId, $id, $this->orgId]);
        return $stmt->rowCount() === 1;
    }

    /** Legt die Datei als Buchungsbeleg zur Rechnung ins Archiv – nur mit freigeschalteter App und derselbe Inhalt nur einmal. */
    public function archivieren(int $id, int $rechnungId, ?string $belegdatum): void
    {
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId);
        if ($archiv === null) {
            return;
        }
        $datei = $this->lesen($id);
        if ($archiv->mitInhalt($datei['inhalt']) === null) {
            Archiv::ablegenFallsAktiv($this->pdo, $this->orgId, $datei['inhalt'], $datei['name'], 'eingangsrechnungen', 'buchungsbeleg', 'eingangsrechnung', $rechnungId, $belegdatum);
        }
    }

    /** Entfernt die Datei samt Zeile. */
    public function loeschen(int $id): void
    {
        self::entfernen($this->pdo, 'org_id = ? AND id = ?', [$this->orgId, $id]);
    }

    /** Löscht nie zugeordnete Dateien aller Organisationen nach einem Tag, soweit kein offener Workflow-Lauf auf sie wartet. */
    public static function aufraeumen(PDO $pdo): void
    {
        self::entfernen($pdo, "rechnung_id IS NULL AND erstellt_am < ? AND NOT EXISTS (SELECT 1 FROM kbs_workflow_laeufe l WHERE l.org_id = kbs_einkauf_er_dateien.org_id
            AND l.workflow = '" . WorkflowRechnungHochladen::KEY . "' AND l.bezug_typ = '" . WorkflowRechnungHochladen::BEZUG . "' AND l.bezug_id = kbs_einkauf_er_dateien.id AND l.status IN ('zu_pruefen', 'fehler'))",
            [date('Y-m-d H:i:s', time() - self::STUNDEN * 3600)]);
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

    private static function zeile(array $z): array
    {
        return ['id' => (int)$z['id'], 'rechnung_id' => $z['rechnung_id'] !== null ? (int)$z['rechnung_id'] : null, 'name' => (string)Tresor::auf($z['name']),
            'mime' => (string)$z['mime'], 'groesse' => (int)$z['groesse']];
    }

    private static function entfernen(PDO $pdo, string $bedingung, array $werte): void
    {
        $stmt = $pdo->prepare("SELECT id, org_id, datei FROM kbs_einkauf_er_dateien WHERE $bedingung");
        $stmt->execute($werte);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $z) {
            $pfad = self::pfad((int)$z['org_id'], (string)$z['datei']);
            if ($pfad !== null && is_file($pfad)) {
                @unlink($pfad);
            }
            $pdo->prepare('DELETE FROM kbs_einkauf_er_dateien WHERE id = ?')->execute([$z['id']]);
        }
    }
}
