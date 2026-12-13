<?php
declare(strict_types=1);

/** Versionskonflikt: Jemand anderes hat das agile Projekt seit dem Laden gespeichert. */
final class AgilKonflikt extends RuntimeException
{
    /** @param array<string,mixed> $aktuell */
    public function __construct(public readonly array $aktuell)
    {
        parent::__construct('Das Projekt wurde zwischenzeitlich geändert.');
    }
}

/**
 * Agile Projekte (Scrum, Nexus, Kanban) je Organisation in kbs_agil_projekte – übernommen aus PM-Agile der hsc-fbd-apps.
 * Der gesamte Projektstand liegt als JSON-Dokument in `daten` (verschlüsselt wie alle Projektdaten), die Regeln stecken
 * im Browser (assets/js/agil/modell.js). Gleichzeitiges Bearbeiten wird über die Versionsnummer erkannt.
 */
final class AgilProjekte
{
    public const TYPEN = ['scrum' => 'Scrum', 'nexus' => 'Scrum mit Nexus', 'kanban' => 'Kanban'];
    public const MAX_BYTES = 2 * 1024 * 1024;
    private const LISTEN = ['personen', 'epics', 'teams', 'stories', 'abhaengigkeiten', 'aufgaben', 'sprints', 'karten'];

    private const AUSWAHL = 'SELECT p.*, be.name AS erstellt_von_name, bg.name AS geaendert_von_name FROM kbs_agil_projekte p
        LEFT JOIN kbs_benutzer be ON be.id = p.erstellt_von AND be.org_id = p.org_id
        LEFT JOIN kbs_benutzer bg ON bg.id = p.geaendert_von AND bg.org_id = p.org_id';

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /**
     * Prüft ein Projektdokument und liefert es als JSON samt Name und Typ.
     * @return array{json:string,name:string,typ:string}
     */
    public static function pruefen(mixed $daten): array
    {
        if (!is_array($daten) || ($daten['version'] ?? null) !== 1 || !is_array($daten['projekt'] ?? null)) {
            throw new EingabeFehler('Das ist kein gültiges agiles Projekt.');
        }
        $name = trim((string)($daten['projekt']['name'] ?? ''));
        if ($name === '') {
            throw new EingabeFehler('Bitte einen Projektnamen angeben.');
        }
        if (mb_strlen($name) > 120) {
            throw new EingabeFehler('Der Projektname ist zu lang (höchstens 120 Zeichen).');
        }
        $typ = (string)($daten['projekt']['framework'] ?? '');
        if (!isset(self::TYPEN[$typ])) {
            throw new EingabeFehler('Unbekannter Projekttyp.');
        }
        foreach (self::LISTEN as $liste) {
            if (isset($daten[$liste]) && !is_array($daten[$liste])) {
                throw new EingabeFehler("Fehlerhafte Projektdaten ($liste).");
            }
        }
        $json = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new EingabeFehler('Die Projektdaten lassen sich nicht speichern.');
        }
        if (strlen($json) > self::MAX_BYTES) {
            throw new EingabeFehler('Das Projekt ist zu groß (höchstens 2 MB).');
        }
        return ['json' => $json, 'name' => $name, 'typ' => $typ];
    }

    /**
     * Übersicht ohne Projektdaten, aber mit Kennzahlen für die Karten. $archiv: false = aktive, true = archivierte,
     * null = alle. Suche über Name und Vision (in PHP, beides ist verschlüsselt).
     * @return list<array<string,mixed>>
     */
    public function liste(?bool $archiv = false, string $suche = ''): array
    {
        $sql = self::AUSWAHL . ' WHERE p.org_id = ?';
        $p = [$this->orgId];
        if ($archiv !== null) {
            $sql .= ' AND p.archiviert = ?';
            $p[] = $archiv ? 1 : 0;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY p.archiviert, p.geaendert_am DESC, p.id DESC');
        $stmt->execute($p);
        $liste = [];
        foreach ($stmt->fetchAll() as $z) {
            $d = json_decode((string)$z['daten'], true) ?: [];
            unset($z['daten']);
            $z['kennzahlen'] = self::kennzahlen($d);
            if (!Tresor::passt($suche, (string)$z['name'], (string)$z['kennzahlen']['vision'])) {
                continue;
            }
            $liste[] = self::typisieren($z);
        }
        return $liste;
    }

    /** @return array<string,mixed>|null */
    public function laden(int $id): ?array
    {
        $stmt = $this->pdo->prepare(self::AUSWAHL . ' WHERE p.id = ? AND p.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $z = $stmt->fetch();
        if (!$z) {
            return null;
        }
        $z['daten'] = json_decode((string)$z['daten'], true);
        return self::typisieren($z);
    }

    /** @return array<string,mixed> */
    public function anlegen(mixed $daten, int $benutzerId): array
    {
        $p = self::pruefen($daten);
        $jetzt = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO kbs_agil_projekte (org_id, `name`, typ, `daten`, version, erstellt_von, geaendert_von, erstellt_am, geaendert_am)
                             VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?)')
            ->execute([$this->orgId, Tresor::zu($this->orgId, $p['name']), $p['typ'], Tresor::zu($this->orgId, $p['json']),
                $benutzerId, $benutzerId, $jetzt, $jetzt]);
        return $this->laden((int)$this->pdo->lastInsertId());
    }

    /** @return array<string,mixed> neuer Stand */
    public function speichern(int $id, int $version, mixed $daten, int $benutzerId): array
    {
        $p = self::pruefen($daten);
        $stmt = $this->pdo->prepare('UPDATE kbs_agil_projekte SET `name` = ?, typ = ?, `daten` = ?, version = version + 1, geaendert_von = ?, geaendert_am = ?
                                     WHERE id = ? AND org_id = ? AND version = ?');
        $stmt->execute([Tresor::zu($this->orgId, $p['name']), $p['typ'], Tresor::zu($this->orgId, $p['json']), $benutzerId,
            date('Y-m-d H:i:s'), $id, $this->orgId, $version]);
        if ($stmt->rowCount() === 0) {
            $aktuell = $this->laden($id) ?? throw new EingabeFehler('Das Projekt gibt es nicht mehr.');
            throw new AgilKonflikt($aktuell);
        }
        return $this->laden($id);
    }

    public function archivieren(int $id, bool $archiviert): void
    {
        $this->laden($id) ?? throw new EingabeFehler('Das Projekt gibt es nicht (mehr).');
        $this->pdo->prepare('UPDATE kbs_agil_projekte SET archiviert = ? WHERE id = ? AND org_id = ?')->execute([$archiviert ? 1 : 0, $id, $this->orgId]);
    }

    public function loeschen(int $id): void
    {
        $this->laden($id) ?? throw new EingabeFehler('Das Projekt gibt es nicht (mehr).');
        $this->pdo->prepare('DELETE FROM kbs_agil_projekte WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /**
     * Sprintende als JJJJ-MM-TT: Arbeitstag „Start + Dauer“ (nur Wochenenden zählen nicht, wie assets/js/agil/modell.js arbeitstag()),
     * so zeigt es auch die Sprint-Ansicht. Leer bei unbrauchbarem Start oder unsinniger Dauer.
     */
    public static function sprintEnde(string $start, int $dauer): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1 || $dauer < 0 || $dauer > 366) {
            return '';
        }
        $t = strtotime($start . ' 12:00:00');
        if ($t === false) {
            return '';
        }
        for ($rest = $dauer; $rest > 0;) {
            $t = strtotime('+1 day', $t);
            if ((int)date('N', $t) < 6) {
                $rest--;
            }
        }
        return date('Y-m-d', $t);
    }

    /**
     * Der aktive Sprint eines Projektdokuments (wie im Browser der zuletzt als aktiv geführte) oder null; mit Nummer, Ziel, Start,
     * Ende und der Zahl der noch nicht abgenommenen Stories. $nr > 0: der Sprint mit dieser Nummer, egal in welchem Status.
     * @return array{nr:int,ziel:string,start:string,dauer:int,ende:string,offen:int,status:string}|null
     */
    public static function sprintAus(array $d, int $nr = 0): ?array
    {
        $gefunden = null;
        foreach (is_array($d['sprints'] ?? null) ? $d['sprints'] : [] as $s) {
            if (is_array($s) && ($nr > 0 ? (int)($s['nr'] ?? 0) === $nr : ($s['status'] ?? '') === 'aktiv')) {
                $gefunden = $s;
            }
        }
        if ($gefunden === null) {
            return null;
        }
        $offen = 0;
        foreach (is_array($d['stories'] ?? null) ? $d['stories'] : [] as $st) {
            if (is_array($st) && ($st['sprintId'] ?? null) === ($gefunden['id'] ?? false) && ($st['status'] ?? '') !== 'fertig') {
                $offen++;
            }
        }
        $dauer = (int)($gefunden['dauer'] ?? 0);
        return ['nr' => (int)($gefunden['nr'] ?? 0), 'ziel' => (string)($gefunden['ziel'] ?? ''), 'start' => (string)($gefunden['start'] ?? ''), 'dauer' => $dauer,
            'ende' => self::sprintEnde((string)($gefunden['start'] ?? ''), $dauer), 'offen' => $offen, 'status' => (string)($gefunden['status'] ?? '')];
    }

    /**
     * Nicht archivierte Projekte mit entschlüsseltem Dokument für die Zeitauslöser der Workflows.
     * @return list<array{id:int,name:string,geaendert_am:string,daten:array}>
     */
    public function fuerWorkflows(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, `name`, `daten`, geaendert_am FROM kbs_agil_projekte WHERE org_id = ? AND archiviert = 0 ORDER BY id');
        $stmt->execute([$this->orgId]);
        $aus = [];
        foreach ($stmt->fetchAll() as $z) {
            $d = json_decode((string)$z['daten'], true);
            $aus[] = ['id' => (int)$z['id'], 'name' => (string)$z['name'], 'geaendert_am' => (string)$z['geaendert_am'], 'daten' => is_array($d) ? $d : []];
        }
        return $aus;
    }

    /** @param array<string,mixed> $d @return array<string,int|string|null> */
    public static function kennzahlen(array $d): array
    {
        $sprints = is_array($d['sprints'] ?? null) ? $d['sprints'] : [];
        $aktiv = null;
        foreach ($sprints as $s) {
            if (is_array($s) && ($s['status'] ?? '') === 'aktiv') {
                $aktiv = $s;
            }
        }
        $karten = is_array($d['karten'] ?? null) ? $d['karten'] : [];
        $stories = is_array($d['stories'] ?? null) ? $d['stories'] : [];
        return [
            'sprintNr' => $aktiv ? (int)($aktiv['nr'] ?? 0) : null,
            'sprintStart' => $aktiv ? (string)($aktiv['start'] ?? '') : null,
            'sprintDauer' => $aktiv ? (int)($aktiv['dauer'] ?? 0) : null,
            'sprintZiel' => $aktiv ? (string)($aktiv['ziel'] ?? '') : null,
            'backlog' => count(array_filter($stories, fn($s) => is_array($s) && ($s['status'] ?? '') === 'backlog')),
            'stories' => count($stories),
            'storiesFertig' => count(array_filter($stories, fn($s) => is_array($s) && ($s['status'] ?? '') === 'fertig')),
            'karten' => count($karten),
            'kartenOffen' => count(array_filter($karten, fn($k) => is_array($k) && ($k['phase'] ?? '') !== 'fertig')),
            'personen' => is_array($d['personen'] ?? null) ? count($d['personen']) : 0,
            'vision' => mb_substr((string)($d['projekt']['vision'] ?? ''), 0, 200),
        ];
    }

    /** Für die JSON-Schnittstelle: nur die Felder, die der Browser braucht. @param array<string,mixed> $z @return array<string,mixed> */
    private static function typisieren(array $z): array
    {
        $aus = [
            'id' => (int)$z['id'],
            'name' => (string)$z['name'],
            'typ' => (string)$z['typ'],
            'version' => (int)$z['version'],
            'archiviert' => (bool)$z['archiviert'],
            'erstellt_von' => (string)($z['erstellt_von_name'] ?? ''),
            'geaendert_von' => (string)($z['geaendert_von_name'] ?? ''),
            'erstellt_am' => (string)$z['erstellt_am'],
            'geaendert_am' => (string)$z['geaendert_am'],
        ];
        if (array_key_exists('daten', $z)) {
            $aus['daten'] = $z['daten'];
        }
        if (isset($z['kennzahlen'])) {
            $aus['kennzahlen'] = $z['kennzahlen'];
        }
        return $aus;
    }
}
