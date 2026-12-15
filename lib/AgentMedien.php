<?php
declare(strict_types=1);

/**
 * Bild und Video im KI-Assistenten (Venice, mit dem Schlüssel der Organisation). Ergebnisse und Startbilder liegen mit dem
 * Datenschlüssel der Organisation verschlüsselt unter daten/agent-medien/<Organisation>/, sind nur für den
 * erzeugenden Benutzer abrufbar und werden nach einem Tag gelöscht.
 */
final class AgentMedien
{
    private const STUNDEN = 24;
    private const MAX_STARTBILD = 10 * 1024 * 1024;
    private const MIN_KANTE = 300;
    private const HOECHSTDAUER = 900; // Sekunden, die ein Video höchstens brauchen darf
    private const VIDEO_LAEUFT = 'Es wird noch ein Video erzeugt. Bitte warte, bis es fertig ist.';
    private const NICHT_VERFUEGBAR = 'Bild und Video sind hier nicht verfügbar.';
    private const WEG = 'Dieses Bild oder Video gibt es nicht mehr (es wird nach einem Tag gelöscht).';
    private const KOSTEN_PRUEFEN = ' Ob dabei Kosten entstanden sind, bitte am Guthaben bei Venice prüfen.';

    private static ?string $basis = null;

    public function __construct(private PDO $pdo, private array $org, private int $benutzerId, private VeniceMedien $venice)
    {
    }

    /** Für Tests: ein anderes Verzeichnis (null = Standard daten/agent-medien). */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    /** Zugriff auf Venice mit dem hinterlegten Schlüssel der Organisation. */
    public static function venice(int $orgId, PDO $pdo): VeniceMedien
    {
        $schluessel = KiModelle::zugaenge($orgId, $pdo)['venice']['schluessel'] ?? null;
        return new VeniceMedien($schluessel ?? throw new EingabeFehler('Für Venice ist kein Schlüssel hinterlegt. Ein Administrator kann ihn unter Einstellungen → KI-Assistent eintragen.'));
    }

    /** Wie venice(), aber ein fehlender Schlüssel scheitert erst beim Abfragen – so greift auch dann die Frist. */
    public static function veniceZumAbfragen(int $orgId, PDO $pdo): VeniceMedien
    {
        try {
            return self::venice($orgId, $pdo);
        } catch (EingabeFehler $e) {
            return new VeniceMedien('', static fn() => throw $e);
        }
    }

    /** Erzeugt ein Bild aus der Beschreibung (kostet Guthaben) und legt es ab. */
    public function erzeugeBild(string $wunsch): int
    {
        $this->pflicht();
        self::aufraeumen($this->pdo);
        $this->ablagePruefen();
        try {
            $bild = $this->venice->bild($wunsch);
        } catch (VeniceAbgelehnt $e) {
            throw $e;
        } catch (EingabeFehler $e) {
            throw new EingabeFehler($e->getMessage() . self::KOSTEN_PRUEFEN);
        }
        try {
            return $this->anlegen('bild', 'fertig', $bild, ['wunsch' => $wunsch, 'typ' => 'image/png']);
        } catch (RuntimeException) {
            throw new EingabeFehler('Das Bild wurde erzeugt und hat Guthaben gekostet, konnte aber nicht gespeichert werden. Bitte den Ablageordner auf dem Server prüfen.');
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

    public function videoLaeuft(): bool
    {
        return self::laeuftVideo($this->pdo, (int)$this->org['id'], $this->benutzerId);
    }

    public static function laeuftVideo(PDO $pdo, int $orgId, int $benutzerId): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM kbs_agent_medien WHERE org_id = ? AND benutzer_id = ? AND art = 'video' AND status = 'laeuft' AND erstellt_am >= ?");
        $stmt->execute([$orgId, $benutzerId, self::grenze()]);
        return (int)$stmt->fetchColumn() > 0;
    }

    // ---------- Startbild ----------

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

    /** Startbild für das nächste Video: das hochgeladene, sonst das zuletzt erzeugte Bild. @return ?array{id:int, name:string, quelle:string} */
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

    // ---------- Video ----------

    /** Vor der Freigabe: Startbild bestimmen und den Preis erfragen. Es entstehen keine Kosten. @return array{startbild:int, preis:float, beschreibung:string} */
    public function videoVorbereiten(string $wunsch, string $modell = KiAnbieter::VIDEO_MODELL): array
    {
        $this->pflicht();
        self::aufraeumen($this->pdo);
        if ($this->videoLaeuft()) {
            throw new EingabeFehler(self::VIDEO_LAEUFT);
        }
        $this->ablagePruefen();
        $start = $this->startbild() ?? throw new EingabeFehler('Es gibt noch kein Startbild. Wähle eines mit „Startbild wählen“ oder erzeuge zuerst eines mit GPT Image.');
        if ($modell === KiAnbieter::KLING_MODELL) {
            $masse = @getimagesizefromstring($this->datei($start['id'])['inhalt']);
            $verhaeltnis = $masse !== false && $masse[1] > 0 ? $masse[0] / $masse[1] : 0;
            if ($verhaeltnis < 0.4 || $verhaeltnis > 2.5) {
                throw new EingabeFehler('Für Kling darf das Startbild höchstens 2,5-mal so breit wie hoch (bzw. so hoch wie breit) sein. Bitte ein anderes Bild wählen.');
            }
        }
        $preis = $this->venice->preis($modell);
        $e = VeniceMedien::VIDEO_EINSTELLUNG;
        return ['startbild' => $start['id'], 'preis' => $preis,
            'beschreibung' => 'Video mit ' . (KiAnbieter::VIDEO_MODELLE[$modell] ?? $modell) . ' erzeugen – kostet ' . number_format($preis, 2, ',', '.') . " \$ Venice-Guthaben.\n"
                . 'Länge: ' . str_replace('s', ' s', $e['duration']) . ", {$e['resolution']}, mit Ton\n"
                . 'Startbild: ' . $start['name'] . "\n"
                . 'Beschreibung: ' . $wunsch];
    }

    /** Bestellt das freigegebene Video (kostet Guthaben). Die Auftragsnummer bleibt bis zum Ergebnis gespeichert. */
    public function videoStarten(string $wunsch, int $startbildId, string $modell = KiAnbieter::VIDEO_MODELL): int
    {
        $this->pflicht();
        if ($this->videoLaeuft()) {
            throw new EingabeFehler(self::VIDEO_LAEUFT);
        }
        $this->ablagePruefen();
        $bild = $this->datei($startbildId);
        try {
            $auftrag = $this->venice->einreihen($wunsch, $bild['inhalt'], $bild['typ'], $modell);
        } catch (VeniceAbgelehnt $e) {
            throw $e;
        } catch (EingabeFehler $e) {
            throw new EingabeFehler($e->getMessage() . self::KOSTEN_PRUEFEN);
        }
        return $this->anlegen('video', 'laeuft', null, ['wunsch' => $wunsch, 'typ' => 'video/mp4', 'modell' => $modell] + $auftrag);
    }

    /**
     * Stand eines Videos; solange es läuft, wird es bei Venice abgefragt und, wenn fertig, gespeichert.
     * @return array{id:int, art:string, status:string, meldung:string}
     */
    public function stand(int $id, ?int $jetzt = null): array
    {
        $info = $this->info($id) ?? throw new EingabeFehler(self::WEG);
        if ($info['art'] !== 'video' || $info['status'] !== 'laeuft') {
            return $info;
        }
        // Nur eine Abfrage zur selben Zeit (zweiter Tab, Neuladen)
        $sperre = "kbs_medium_$id";
        if ((int)$this->pdo->query("SELECT GET_LOCK('$sperre', 0)")->fetchColumn() !== 1) {
            return $info;
        }
        try {
            $this->abfragen($id, $jetzt ?? time());
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('$sperre')")->fetchColumn();
        }
        return $this->info($id) ?? throw new EingabeFehler(self::WEG);
    }

    private function abfragen(int $id, int $jetzt): void
    {
        $z = $this->zeile($id);
        if ($z === null || $z['status'] !== 'laeuft') {
            return;
        }
        $daten = $z['daten'];
        $auftrag = (string)($daten['auftrag'] ?? '');
        $modell = (string)($daten['modell'] ?? KiAnbieter::VIDEO_MODELL); // ältere Aufträge: Seedance
        $video = null;
        $grund = '';
        try {
            $video = $this->venice->abholen($auftrag, (string)($daten['adresse'] ?? ''), $modell);
        } catch (VeniceAbgelehnt $e) {
            $this->fehlgeschlagen($id, $daten, $e->getMessage() . " (Auftrag $auftrag)");
            return;
        } catch (EingabeFehler $e) {
            $grund = ' ' . $e->getMessage(); // ein Aussetzer verwirft das bezahlte Video nicht
        }
        $datei = null;
        if ($video !== null) {
            try {
                $datei = $this->ablegen($video);
            } catch (RuntimeException $e) {
                $grund = ' Das fertige Video konnte nicht gespeichert werden: ' . $e->getMessage();
            }
        }
        unset($daten['meldung']);
        if ($datei !== null) {
            $this->pdo->prepare("UPDATE kbs_agent_medien SET status = 'fertig', datei = ?, daten = ? WHERE id = ?")->execute([$datei, $this->verpackt($daten), $id]);
            $this->venice->abschliessen($auftrag, $modell); // erst nach dem Speichern: Venice räumt dabei auf
            return;
        }
        // Die Frist zählt erst, wenn auch diese Abfrage kein gespeichertes Video gebracht hat
        if ($jetzt - strtotime((string)$z['erstellt_am']) > self::HOECHSTDAUER) {
            $this->fehlgeschlagen($id, $daten, ($grund === '' ? 'Das Video war nach 15 Minuten noch nicht fertig' : 'Das Video ließ sich 15 Minuten lang nicht abholen') . " (Auftrag $auftrag).$grund");
            return;
        }
        // Der Grund wird schon während des Wartens angezeigt
        if (trim($grund) !== (string)($z['daten']['meldung'] ?? '')) {
            $this->pdo->prepare('UPDATE kbs_agent_medien SET daten = ? WHERE id = ?')->execute([$this->verpackt($daten + ($grund !== '' ? ['meldung' => trim($grund)] : [])), $id]);
        }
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

    /** „Neues Gespräch“: erzeugte Bilder und Videos gehen mit dem Verlauf, das Startbild bleibt. */
    public static function verlaufLoeschen(PDO $pdo, int $orgId, int $benutzerId): void
    {
        self::entfernen($pdo, "org_id = ? AND benutzer_id = ? AND art IN ('bild', 'video') AND status <> 'laeuft'", [$orgId, $benutzerId]);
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
        if (Agent::lokal($this->org) || !isset(KiModelle::zugaenge((int)$this->org['id'], $this->pdo)['venice'])) {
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
            throw new RuntimeException('Der Ordner für Bilder und Videos konnte nicht angelegt werden.');
        }
        // Das vorangestellte Byte stellt sicher, dass Tresor immer verschlüsselt (wie in AgentUpload)
        if (@file_put_contents($pfad, Tresor::zu($orgId, "\0" . $inhalt)) === false) {
            throw new RuntimeException('Bild oder Video konnte nicht gespeichert werden.');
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
