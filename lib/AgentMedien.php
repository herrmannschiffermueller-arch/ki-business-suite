<?php
declare(strict_types=1);

/**
 * Bilder im KI-Assistenten (Stability AI über Amazon Bedrock, mit dem Schlüssel der Organisation). Ergebnisse und eigene Bilder liegen mit dem
 * Datenschlüssel der Organisation verschlüsselt unter daten/agent-medien/<Organisation>/, sind nur für den
 * erzeugenden Benutzer abrufbar und werden nach einem Tag gelöscht.
 */
final class AgentMedien
{
    private const STUNDEN = 24;
    private const MAX_STARTBILD = 10 * 1024 * 1024;
    private const MIN_KANTE = 300;
    private const NICHT_VERFUEGBAR = 'Bilder sind hier nicht verfügbar.';
    private const WEG = 'Dieses Bild gibt es nicht mehr (es wird nach einem Tag gelöscht).';
    private const KOSTEN_PRUEFEN = ' Ob dabei Kosten entstanden sind, bitte in der AWS-Rechnung prüfen.';

    private static ?string $basis = null;

    public function __construct(private PDO $pdo, private array $org, private int $benutzerId, private BedrockBild $bild)
    {
    }

    /** Für Tests: ein anderes Verzeichnis (null = Standard daten/agent-medien). */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    /** Zugriff auf Stability über Bedrock mit dem Bedrock-Schlüssel der Organisation und dem gewählten Modell. */
    public static function bildZugang(int $orgId, PDO $pdo, string $modell = KiAnbieter::STABILITY_MODELL_STANDARD): BedrockBild
    {
        $z = KiModelle::zugaenge($orgId, $pdo)['bedrock'] ?? null;
        $schluessel = $z['schluessel'] ?? null;
        return new BedrockBild($schluessel ?? throw new EingabeFehler('Für Amazon Bedrock ist kein Schlüssel hinterlegt. Ein Administrator kann ihn unter Einstellungen → KI-Assistent eintragen.'),
            isset(KiAnbieter::STABILITY_MODELLE[$modell]) ? $modell : KiAnbieter::STABILITY_MODELL_STANDARD, null, $z['aws'] ?? null);
    }

    /** Erzeugt ein Bild aus der Beschreibung (kostet Geld) und legt es ab. */
    public function erzeugeBild(string $wunsch): int
    {
        $this->pflicht();
        self::aufraeumen($this->pdo);
        $this->ablagePruefen();
        try {
            $bild = $this->bild->bild($wunsch);
        } catch (BildAbgelehnt $e) {
            throw $e;
        } catch (EingabeFehler $e) {
            throw new EingabeFehler($e->getMessage() . self::KOSTEN_PRUEFEN);
        }
        try {
            return $this->anlegen('bild', 'fertig', $bild, ['wunsch' => $wunsch, 'typ' => 'image/png']);
        } catch (RuntimeException) {
            throw new EingabeFehler('Das Bild wurde erzeugt und hat Geld gekostet, konnte aber nicht gespeichert werden. Bitte den Ablageordner auf dem Server prüfen.');
        }
    }

    /** @return ?array{id:int, art:string, status:string, meldung:string} */
    public function info(int $id): ?array
    {
        $z = $this->zeile($id);
        return $z === null ? null : ['id' => (int)$z['id'], 'art' => $z['art'], 'status' => $z['status'], 'meldung' => (string)($z['daten']['meldung'] ?? '')];
    }

    /** @return array{inhalt:string, typ:string, name:string} */
    public function datei(int $id): array
    {
        $z = $this->zeile($id);
        $pfad = $z !== null ? self::pfad((int)$this->org['id'], (string)$z['datei']) : null;
        if ($pfad === null || !is_file($pfad)) {
            throw new EingabeFehler(self::WEG);
        }
        $typ = (string)($z['daten']['typ'] ?? 'application/octet-stream');
        $endung = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'video/mp4' => 'mp4'][$typ] ?? 'bin';
        return ['inhalt' => substr((string)Tresor::auf((string)file_get_contents($pfad)), 1), 'typ' => $typ, 'name' => "{$z['art']}-$id.$endung"];
    }

    // ---------- Eigenes Bild (für Beiträge, z. B. LinkedIn) ----------

    /** Ein hochgeladenes Startbild ersetzt das vorige und gilt, bis es entfernt wird oder abläuft. @return array{id:int, name:string, quelle:string} */
    public function startbildSpeichern(string $inhalt, string $name): array
    {
        $this->pflicht();
        self::aufraeumen($this->pdo);
        if (strlen($inhalt) > self::MAX_STARTBILD) {
            throw new EingabeFehler('Das Startbild ist größer als 10 MB.');
        }
        $masse = @getimagesizefromstring($inhalt);
        $typ = match (true) {
            str_starts_with($inhalt, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($inhalt, "\xff\xd8\xff") => 'image/jpeg',
            str_starts_with($inhalt, 'RIFF') && substr($inhalt, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
        if ($typ === null || $masse === false) {
            throw new EingabeFehler('Als Startbild gehen nur PNG, JPEG oder WebP.');
        }
        if (min((int)$masse[0], (int)$masse[1]) < self::MIN_KANTE) {
            throw new EingabeFehler('Das Startbild ist zu klein: Die kürzere Seite braucht mindestens ' . self::MIN_KANTE . ' Pixel.');
        }
        $this->startbildEntfernen();
        $this->anlegen('startbild', 'fertig', $inhalt, ['name' => Mime::reinerName($name), 'typ' => $typ]);
        return $this->startbild() ?? throw new RuntimeException('Das Startbild fehlt.');
    }

    public function startbildEntfernen(): void
    {
        self::entfernen($this->pdo, "org_id = ? AND benutzer_id = ? AND art = 'startbild'", [(int)$this->org['id'], $this->benutzerId]);
    }

    /** Bild für den nächsten Beitrag: das hochgeladene, sonst das zuletzt erzeugte Bild. @return ?array{id:int, name:string, quelle:string} */
    public function startbild(): ?array
    {
        $stmt = $this->pdo->prepare("SELECT id FROM kbs_agent_medien WHERE org_id = ? AND benutzer_id = ? AND art IN ('startbild', 'bild') AND status = 'fertig' AND erstellt_am >= ?
            ORDER BY art = 'startbild' DESC, id DESC LIMIT 1");
        $stmt->execute([(int)$this->org['id'], $this->benutzerId, self::grenze()]);
        $z = ($id = $stmt->fetchColumn()) !== false ? $this->zeile((int)$id) : null;
        if ($z === null) {
            return null;
        }
        $upload = $z['art'] === 'startbild';
        return ['id' => (int)$z['id'], 'name' => $upload ? (string)($z['daten']['name'] ?? 'Startbild') : 'zuletzt erzeugtes Bild', 'quelle' => $upload ? 'upload' : 'bild'];
    }

    /** Vor jedem bezahlten Auftrag: Lässt sich das Ergebnis überhaupt speichern? */
    private function ablagePruefen(): void
    {
        try {
            $probe = $this->ablegen('');
        } catch (RuntimeException) {
            throw new EingabeFehler('Der Ablageordner daten/agent-medien ist nicht beschreibbar. Es wurde nichts bestellt; bitte die Schreibrechte auf dem Server prüfen.');
        }
        @unlink((string)self::pfad((int)$this->org['id'], $probe));
    }

    private function fehlgeschlagen(int $id, array $daten, string $meldung): void
    {
        $this->pdo->prepare("UPDATE kbs_agent_medien SET status = 'fehler', daten = ? WHERE id = ?")->execute([$this->verpackt($daten + ['meldung' => $meldung]), $id]);
    }

    /**
     * Wertet den Range-Kopf aus (Safari spielt Videos nur mit Teilabruf ab).
     * @return array{0:int,1:int}|false|null null = ganze Datei, false = nicht erfüllbar
     */
    public static function bereich(?string $kopf, int $laenge): array|false|null
    {
        if ($kopf === null || !preg_match('/^bytes=(\d{0,15})-(\d{0,15})$/D', $kopf, $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            return (int)$m[2] === 0 || $laenge === 0 ? false : [max(0, $laenge - (int)$m[2]), $laenge - 1];
        }
        $von = (int)$m[1];
        if ($von >= $laenge) {
            return false;
        }
        $bis = $m[2] === '' ? $laenge - 1 : min((int)$m[2], $laenge - 1);
        return $bis < $von ? null : [$von, $bis];
    }

    public static function benutzerLoeschen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        self::entfernen($pdo, 'org_id = ? AND benutzer_id = ?', [$orgId, $benutzerId]);
    }

    /** „Neues Gespräch“: erzeugte Bilder gehen mit dem Verlauf, das Startbild bleibt. */
    public static function verlaufLoeschen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        self::entfernen($pdo, "org_id = ? AND benutzer_id = ? AND art = 'bild'", [$orgId, $benutzerId]);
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

    private function pflicht(): void
    {
        if (Agent::lokal($this->org) || !KiModelle::bildFrei((int)$this->org['id'], $this->pdo)) {
            throw new EingabeFehler(self::NICHT_VERFUEGBAR);
        }
    }

    private static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/agent-medien';
    }

    private static function pfad(int $orgId, string $datei): ?string
    {
        return preg_match('/^[a-f0-9]{32}\.bin$/D', $datei) ? self::basis() . "/$orgId/$datei" : null;
    }

    private static function grenze(): string
    {
        return date('Y-m-d H:i:s', time() - self::STUNDEN * 3600);
    }

    /** Eigene, nicht abgelaufene Zeile mit entschlüsselten Angaben. */
    private function zeile(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_agent_medien WHERE id = ? AND org_id = ? AND benutzer_id = ? AND erstellt_am >= ?');
        $stmt->execute([$id, (int)$this->org['id'], $this->benutzerId, self::grenze()]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$z) {
            return null;
        }
        $z['daten'] = json_decode((string)Tresor::auf($z['daten']), true) ?: [];
        return $z;
    }

    private function anlegen(string $art, string $status, ?string $inhalt, array $daten): int
    {
        $datei = $inhalt !== null ? $this->ablegen($inhalt) : null;
        $this->pdo->prepare('INSERT INTO kbs_agent_medien (org_id, benutzer_id, art, status, datei, daten, erstellt_am) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int)$this->org['id'], $this->benutzerId, $art, $status, $datei, $this->verpackt($daten), date('Y-m-d H:i:s')]);
        return (int)$this->pdo->lastInsertId();
    }

    private function verpackt(array $daten): string
    {
        return (string)Tresor::zu((int)$this->org['id'], json_encode($daten, JSON_UNESCAPED_UNICODE));
    }

    /** Schreibt den Inhalt verschlüsselt in eine neue Datei und liefert deren Namen. */
    private function ablegen(string $inhalt): string
    {
        $orgId = (int)$this->org['id'];
        $datei = bin2hex(random_bytes(16)) . '.bin';
        $pfad = (string)self::pfad($orgId, $datei);
        if (!is_dir(dirname($pfad)) && !@mkdir(dirname($pfad), 0775, true) && !is_dir(dirname($pfad))) {
            throw new RuntimeException('Der Ordner für Bilder konnte nicht angelegt werden.');
        }
        // Das vorangestellte Byte stellt sicher, dass Tresor immer verschlüsselt (wie in AgentUpload)
        if (@file_put_contents($pfad, Tresor::zu($orgId, "\0" . $inhalt)) === false) {
            throw new RuntimeException('Das Bild konnte nicht gespeichert werden.');
        }
        return $datei;
    }

    private static function entfernen(PDO $pdo, string $bedingung, array $werte): void
    {
        $stmt = $pdo->prepare("SELECT id, org_id, datei FROM kbs_agent_medien WHERE $bedingung");
        $stmt->execute($werte);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $z) {
            $pfad = self::pfad((int)$z['org_id'], (string)$z['datei']);
            if ($pfad !== null && is_file($pfad)) {
                @unlink($pfad);
            }
            $pdo->prepare('DELETE FROM kbs_agent_medien WHERE id = ?')->execute([$z['id']]);
        }
    }
}
