<?php
declare(strict_types=1);

/**
 * Zentrales, revisionssicheres Archiv der App „Archiv“ (archiv/), nach dem Vorbild des Archivs der hsc-fbd-apps,
 * angepasst an die Suite: je Organisation getrennt, Dateien und Texte verschlüsselt.
 *
 * - Jede Datei, die in einer App der Suite hochgeladen oder erzeugt wird (Belege der FIBU, gestellte Rechnungen,
 *   Personaldokumente, Importdateien), landet zusätzlich als unveränderliche Kopie im Archiv der Organisation –
 *   sofern die App „Archiv“ für die Organisation freigeschaltet ist (Archiv::fuerOrg()).
 * - Datei: verschlüsselt mit dem Datenschlüssel der Organisation (Tresor) unter daten/archiv/<org>/JJJJ/MM/<zufall>.bin,
 *   schreibgeschützt. Die SHA-256-Prüfsumme gilt für den Originalinhalt.
 * - Metadaten in kbs_archiv (Dateiname, Schlagwörter, Beschreibung verschlüsselt), Archivnummer AR-000001-<Jahr>
 *   je Organisation (kbs_zaehler, Bereich „archiv“), Aufbewahrungsfrist nach Dokumentart, Versionskette über vorgaenger_id.
 * - Jede Aktion steht in kbs_archiv_protokoll (nur anhängen, Angaben verschlüsselt). Die Zeilen einer Organisation sind
 *   per SHA-256 verkettet (über den Klartext); der Kettenkopf je Organisation in kbs_archiv_kette wird bei jeder neuen
 *   Zeile gesperrt, damit die Kette auch bei gleichzeitigen Zugriffen linear bleibt.
 * - Löschen in einer Quell-App vermerkt nur „in der Quelle entfernt“ (quelleEntfernt()); die Kopie bleibt. Vernichtet
 *   wird erst nach Ablauf der Frist (vernichten()): die Datei verschwindet, Eintrag, Prüfsumme und Protokoll bleiben.
 * - Einträge aus der App „Personal“ sehen nur Administratoren.
 */
final class Archiv
{
    public const QUELLEN = [
        'fibu' => 'FIBU',
        'briefe' => 'Geschäftsbriefe',
        'rechnungen' => 'Rechnungen',
        'eingangsrechnungen' => 'Eingangsrechnungen',
        'crm' => 'CRM',
        'personal' => 'Personal',
        'mitglieder' => 'Mitglieder',
        'marketing' => 'Marketing',
        'controlling' => 'Controlling',
        'wissen' => 'Wissen',
        'tabellen' => 'Tabellenkalkulation',
        'vertraege' => 'Verträge',
        'reisekosten' => 'Reisekosten',
        'manuell' => 'Manuell',
    ];

    /** Quellen, deren Einträge nur Administratoren sehen (Gehälter, Personen- und Finanzzahlen). */
    private const NUR_ADMIN = ['personal', 'controlling', 'wissen', 'reisekosten'];
    private const OHNE_NUR_ADMIN = "quelle NOT IN ('personal', 'controlling', 'wissen', 'reisekosten')";

    /**
     * Dokumentart => Bezeichnung und Aufbewahrungsfrist in Jahren (§ 147 AO, § 257 HGB; Buchungsbelege seit 2025
     * acht Jahre). Die Frist läuft bis zum 31.12. des Jahres (Belegdatum, sonst Ablage) plus diese Jahre.
     */
    public const DOKUMENTARTEN = [
        'buchungsbeleg' => ['name' => 'Buchungsbeleg', 'jahre' => 8, 'hilfe' => 'Rechnungen, Quittungen, Kontoauszüge, Buchungsimporte'],
        'jahresabschluss' => ['name' => 'Jahresabschluss und Bücher', 'jahre' => 10, 'hilfe' => 'Bilanz, GuV, EÜR, Inventar, Journale'],
        'geschaeftsbrief' => ['name' => 'Geschäftsbrief', 'jahre' => 6, 'hilfe' => 'empfangene und abgesandte Handels- und Geschäftsbriefe'],
        'vertrag' => ['name' => 'Vertrag', 'jahre' => 6, 'hilfe' => 'Verträge und sonstige steuerlich bedeutsame Unterlagen'],
        'personalunterlage' => ['name' => 'Personalunterlage', 'jahre' => 6, 'hilfe' => 'Arbeitsverträge, Zeugnisse, Bescheinigungen'],
        'importdatei' => ['name' => 'Importdatei', 'jahre' => 6, 'hilfe' => 'Listen und Dateien aus Mitglieder-, Personal- und Marketing-Importen'],
        'sonstiges' => ['name' => 'Sonstiges', 'jahre' => 10, 'hilfe' => 'alles Übrige'],
        'wissensunterlage' => ['name' => 'Wissensunterlage', 'jahre' => null, 'hilfe' => 'Anhänge der Wissensdatenbank, ohne Aufbewahrungsfrist (nur aus der Wissensdatenbank)'],
    ];

    /** Bezug in einer Quell-App: Typ => Bezeichnung. */
    public const BEZUG_TYPEN = [
        'euer_buchung' => 'Buchung (EÜR)',
        'dp_buchung' => 'Buchung (Doppik)',
        'dauerbuchung' => 'Dauerbuchung',
        'rechnung' => 'Rechnung',
        'eingangsrechnung' => 'Eingangsrechnung',
        'chance' => 'Verkaufschance',
        'mitarbeiter' => 'Mitarbeiter',
        'wissen_artikel' => 'Wissensartikel',
        'brief' => 'Geschäftsbrief',
        'tabelle' => 'Tabelle',
        'vertrag' => 'Vertrag',
        'reise' => 'Reisekostenabrechnung',
    ];

    /** Erlaubte Dateitypen (MIME => Endung). */
    public const TYPEN = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/xml' => 'xml',
        'text/xml' => 'xml',
    ];

    /** Im Browser anzeigbar (sonst nur Download). */
    public const ANZEIGBAR = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'text/plain'];

    public const MAX_BYTES = 20 * 1024 * 1024;

    public const AKTIONEN = [
        'ablegen' => 'Abgelegt',
        'neue_version' => 'Neue Version abgelegt',
        'ansehen' => 'Angesehen',
        'herunterladen' => 'Heruntergeladen',
        'metadaten' => 'Schlagwörter/Beschreibung geändert',
        'quelle_entfernt' => 'In der Quell-App entfernt',
        'vernichten' => 'Vernichtet',
        'pruefung' => 'Integritätsprüfung',
        'export' => 'Prüfer-Export',
    ];

    public const PRO_SEITE = 50;

    private const NULL_HASH = '0000000000000000000000000000000000000000000000000000000000000000';
    private const BESCHREIBUNG_MAX = 10000;

    private static ?string $basis = null;

    /** @var list<string>|null während zusammen(): die schon geschriebenen Dateien */
    private ?array $geschrieben = null;

    public function __construct(private PDO $pdo, private int $orgId, private ?int $benutzerId = null)
    {
    }

    // ---------------------------------------------------------------- Freischaltung

    /**
     * Archiv der Organisation, wenn die App „Archiv“ für sie freigeschaltet ist (unabhängig von Sperren einzelner
     * Benutzer – die automatische Ablage aus anderen Apps gilt für die ganze Organisation), sonst null.
     */
    public static function fuerOrg(PDO $pdo, int $orgId, ?int $benutzerId = null): ?self
    {
        $stmt = $pdo->prepare('SELECT apps_aus, testzeitraum, freigegeben_am, paket FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$orgId]);
        $org = $stmt->fetch();
        if (!$org || !Apps::an($org, 'archiv')) {
            return null;
        }
        return self::fuer($pdo, $orgId, $benutzerId);
    }

    /**
     * Archiv für die Anhänge der Wissensdatenbank: auch ohne freigeschaltete Archiv-App, wenn die Wissensdatenbank
     * (oder das Archiv) freigeschaltet ist, sonst null.
     */
    public static function fuerWissen(PDO $pdo, int $orgId, ?int $benutzerId = null): ?self
    {
        $stmt = $pdo->prepare('SELECT apps_aus, testzeitraum, freigegeben_am, paket FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$orgId]);
        $org = $stmt->fetch();
        if (!$org || (!Apps::an($org, 'archiv') && !Apps::an($org, 'wissen'))) {
            return null;
        }
        return self::fuer($pdo, $orgId, $benutzerId);
    }

    private static function fuer(PDO $pdo, int $orgId, ?int $benutzerId): self
    {
        // Ohne Angabe: der angemeldete Benutzer derselben Organisation (für das Protokoll)
        if ($benutzerId === null && (int)($_SESSION['org_id'] ?? 0) === $orgId && !empty($_SESSION['benutzer_id'])) {
            $benutzerId = (int)$_SESSION['benutzer_id'];
        }
        return new self($pdo, $orgId, $benutzerId);
    }

    /**
     * Automatische Ablage aus einer anderen App: legt den Inhalt ab, wenn das Archiv für die Organisation
     * freigeschaltet ist, und gibt die ID zurück (sonst null). Technische Fehler werden zu EingabeFehler, damit die
     * Quell-App eine verständliche Meldung zeigt; in einer laufenden Transaktion bricht sie damit ab.
     */
    public static function ablegenFallsAktiv(PDO $pdo, int $orgId, string $inhalt, string $name, string $quelle, string $dokumentart,
        ?string $bezugTyp = null, ?int $bezugId = null, ?string $belegdatum = null, array $meta = []): ?int
    {
        $archiv = self::fuerOrg($pdo, $orgId);
        if ($archiv === null) {
            return null;
        }
        try {
            return $archiv->ablegen($inhalt, $name, $quelle, $dokumentart, $bezugTyp, $bezugId, $belegdatum, null, $meta);
        } catch (EingabeFehler $ex) {
            throw new EingabeFehler('Archiv: ' . $ex->getMessage());
        } catch (Throwable $ex) {
            throw new EingabeFehler('Die Datei konnte nicht im Archiv abgelegt werden: ' . $ex->getMessage());
        }
    }

    /** Vermerkt in der Quell-App entfernte Dateien, wenn das Archiv freigeschaltet ist (sonst nichts). */
    public static function quelleEntferntFallsAktiv(PDO $pdo, int $orgId, string $bezugTyp, int $bezugId, ?string $sha256, string $grund): void
    {
        self::fuerOrg($pdo, $orgId)?->quelleEntfernt($bezugTyp, $bezugId, $sha256, $grund);
    }

    // ---------------------------------------------------------------- Ablage im Dateisystem

    /** Ordner für alle Archive (Standard daten/archiv); Tests setzen ein eigenes Verzeichnis. */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    public static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/daten/archiv';
    }

    /** Absoluter Pfad einer Archivdatei (nur gültige relative Pfade „<org>/JJJJ/MM/<32 hex>.bin“), sonst null. */
    public function absoluterPfad(string $relativ): ?string
    {
        if (!preg_match('#^(\d+)/\d{4}/\d{2}/[a-f0-9]{32}\.bin$#', $relativ, $m) || (int)$m[1] !== $this->orgId) {
            return null;
        }
        return self::basis() . '/' . $relativ;
    }

    /** Löscht alle Archivdateien einer Organisation (beim endgültigen Löschen der Organisation; die Zeilen löscht die Datenbank). */
    public static function dateienDerOrganisationLoeschen(int $orgId): void
    {
        $ordner = self::basis() . '/' . $orgId;
        if (!is_dir($ordner)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ordner, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $datei) {
            if ($datei->isDir()) {
                @rmdir($datei->getPathname());
            } else {
                @chmod($datei->getPathname(), 0644);
                @unlink($datei->getPathname());
            }
        }
        @rmdir($ordner);
    }

    // ---------------------------------------------------------------- Hilfen

    /** Frist: 31.12. des Jahres (Belegdatum, sonst Ablagedatum) plus die Jahre der Dokumentart. */
    public static function aufbewahrenBis(string $dokumentart, ?string $belegdatum, DateTimeImmutable $ablage): string
    {
        if (!isset(self::DOKUMENTARTEN[$dokumentart])) {
            throw new InvalidArgumentException('Unbekannte Dokumentart „' . $dokumentart . '“.');
        }
        $jahr = $belegdatum !== null && self::gueltigesDatum($belegdatum) ? (int)substr($belegdatum, 0, 4) : (int)$ablage->format('Y');
        $jahre = self::DOKUMENTARTEN[$dokumentart]['jahre'];
        if ($jahre === null) {
            return $ablage->modify('-1 day')->format('Y-m-d'); // keine Frist: sofort frei zur Vernichtung
        }
        return sprintf('%04d-12-31', $jahr + $jahre);
    }

    public static function gueltigesDatum(string $wert): bool
    {
        return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $wert, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** Originalname ohne Pfad, Steuer- und Sonderzeichen, die in Dateinamen stören. */
    public static function sichererDateiname(string $name): string
    {
        $name = basename(str_replace('\\', '/', mb_scrub($name, 'UTF-8')));
        $name = trim(preg_replace('/[\x00-\x1F\x7F"*:<>?|\/]/u', '', $name) ?? '', ' .');
        return $name !== '' ? mb_substr($name, 0, 200) : 'datei';
    }

    /** MIME-Typ aus dem Inhalt; CSV-Dateien erkennt finfo oft als Text, XML je nach Deklaration als Text oder text/xml. */
    public static function mimeTyp(string $inhalt, string $name = ''): string
    {
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($inhalt);
        // Nur diese Typen: HTML, SVG oder Skripte mit der Endung .xml behalten ihren eigenen
        if (in_array($mime, ['text/plain', 'text/xml', 'application/xml'], true) && str_ends_with(mb_strtolower($name), '.xml')
            && preg_match('/^(\xEF\xBB\xBF)?\s*<[?!A-Za-z_]/', substr($inhalt, 0, 1024)) && !str_contains($inhalt, "\0")) {
            return 'application/xml';
        }
        if ((str_starts_with($mime, 'text/') || $mime === 'application/csv') && str_ends_with(mb_strtolower($name), '.csv')) {
            return 'text/csv';
        }
        // Andere Textarten (z. B. text/x-c bei Kontoauszügen) nur mit der Endung .txt als Text – Skripte wie
        // text/x-php oder text/html bleiben abgelehnt
        if (str_starts_with($mime, 'text/') && !isset(self::TYPEN[$mime]) && (str_ends_with(mb_strtolower($name), '.txt') || str_ends_with(mb_strtolower($name), '.md'))
            && !in_array($mime, ['text/x-php', 'text/html', 'text/x-shellscript', 'text/javascript'], true)) {
            return 'text/plain';
        }
        // Manche Programme schreiben Word- und Excel-Dateien so, dass finfo nur ein ZIP oder unbekannte Bytes erkennt
        if (in_array($mime, ['application/octet-stream', 'application/zip'], true) && str_starts_with($inhalt, "PK\x03\x04")) {
            foreach (['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml'] as $endung => $teil) {
                if (str_ends_with(mb_strtolower($name), '.' . $endung) && str_contains($inhalt, $teil)) {
                    return (string)array_search($endung, self::TYPEN, true);
                }
            }
        }
        return $mime;
    }

    public static function groesseText(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        return $bytes < 1048576 ? number_format($bytes / 1024, 0, ',', '.') . ' KB' : number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }

    public static function istFreiZurVernichtung(array $eintrag, ?string $heute = null): bool
    {
        return $eintrag['status'] === 'aktiv' && $eintrag['aufbewahren_bis'] < ($heute ?? date('Y-m-d'));
    }

    public static function zeilenHash(string $hashVorher, string $zeitpunkt, ?int $benutzerId, string $aktion, ?int $archivId, string $details): string
    {
        return hash('sha256', implode("\n", [$hashVorher, $zeitpunkt, (string)$benutzerId, $aktion, (string)$archivId, $details]));
    }

    // ---------------------------------------------------------------- Protokoll

    /**
     * Hängt eine Zeile an die Protokollkette der Organisation an. Der Kettenkopf wird per FOR UPDATE gesperrt.
     * Nutzt eine laufende Transaktion des Aufrufers.
     */
    public function protokollieren(string $aktion, ?int $archivId, array $details = []): void
    {
        $this->inTransaktion(function () use ($aktion, $archivId, $details): void {
            $this->pdo->prepare('INSERT IGNORE INTO kbs_archiv_kette (org_id, letzter_hash) VALUES (?, ?)')->execute([$this->orgId, self::NULL_HASH]);
            $stmt = $this->pdo->prepare('SELECT letzter_hash FROM kbs_archiv_kette WHERE org_id = ? FOR UPDATE');
            $stmt->execute([$this->orgId]);
            $hashVorher = (string)$stmt->fetchColumn();
            $zeitpunkt = (new DateTimeImmutable())->format('Y-m-d H:i:s.u');
            $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            if (strlen($json) > 1048576) {
                throw new RuntimeException('Die Protokollangaben sind zu umfangreich.');
            }
            $hash = self::zeilenHash($hashVorher, $zeitpunkt, $this->benutzerId, $aktion, $archivId, $json);
            $this->pdo->prepare('INSERT INTO kbs_archiv_protokoll (org_id, zeitpunkt, benutzer_id, aktion, archiv_id, details, hash_vorher, hash)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $zeitpunkt, $this->benutzerId, $aktion, $archivId, Tresor::zu($this->orgId, $json), $hashVorher, $hash]);
            $this->pdo->prepare('UPDATE kbs_archiv_kette SET letzter_hash = ? WHERE org_id = ?')->execute([$hash, $this->orgId]);
        });
    }

    /** Protokoll eines Eintrags mit Namen der Benutzer. */
    public function protokollZu(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT p.*, b.name AS benutzer_name FROM kbs_archiv_protokoll p
            LEFT JOIN kbs_benutzer b ON b.id = p.benutzer_id AND b.org_id = p.org_id
            WHERE p.org_id = ? AND p.archiv_id = ? ORDER BY p.id');
        $stmt->execute([$this->orgId, $id]);
        return $stmt->fetchAll();
    }

    // ---------------------------------------------------------------- Ablegen

    /**
     * Legt einen Inhalt als neue, unveränderliche Archivdatei ab und protokolliert das. Wirft bei jedem Fehler eine
     * Exception und hinterlässt dann weder Eintrag noch Datei. Gibt die ID des Eintrags zurück.
     * $meta: schlagwoerter, beschreibung, details (zusätzliche Protokollangaben).
     */
    public function ablegen(
        string $inhalt, string $originalname, string $quelle, string $dokumentart,
        ?string $bezugTyp = null, ?int $bezugId = null, ?string $belegdatum = null, ?int $vorgaengerId = null, array $meta = [], ?int $maxBytes = null
    ): int {
        $maxBytes ??= self::MAX_BYTES;
        if (!isset(self::QUELLEN[$quelle])) {
            throw new InvalidArgumentException('Unbekannte Quelle „' . $quelle . '“.');
        }
        if (!isset(self::DOKUMENTARTEN[$dokumentart])) {
            throw new EingabeFehler('Bitte eine Dokumentart wählen.');
        }
        if ($bezugTyp !== null && (!isset(self::BEZUG_TYPEN[$bezugTyp]) || $bezugId === null)) {
            throw new InvalidArgumentException('Unbekannter Bezug „' . $bezugTyp . '“.');
        }
        if ($dokumentart === 'wissensunterlage' && $quelle !== 'wissen') {
            throw new EingabeFehler('Die Dokumentart „Wissensunterlage“ gibt es nur für Anhänge der Wissensdatenbank.');
        }
        if ($inhalt === '') {
            throw new EingabeFehler('Die Datei ist leer.');
        }
        if (strlen($inhalt) > $maxBytes) {
            throw new EingabeFehler('Die Datei ist zu groß (höchstens ' . round($maxBytes / 1048576, 1) . ' MB).');
        }
        $name = self::sichererDateiname($originalname);
        $mime = self::mimeTyp($inhalt, $name);
        // Verträge bringen auch Präsentationen und Tabellen mit, die ihre App annimmt
        if (!isset(($quelle === 'vertraege' ? EinkaufDateien::TYPEN : self::TYPEN)[$mime])) {
            throw new EingabeFehler('„' . $name . '“ hat ein nicht erlaubtes Format (erlaubt: PDF, JPG, PNG, WebP, Word, Excel, OpenDocument-Text, Text, CSV).');
        }
        if ($vorgaengerId !== null) {
            $vorgaenger = $this->finden($vorgaengerId, true);
            if ($vorgaenger === null || $vorgaenger['status'] !== 'aktiv') {
                throw new EingabeFehler('Zu diesem Eintrag kann keine neue Version abgelegt werden.');
            }
        }
        $belegdatum = $belegdatum !== null && self::gueltigesDatum($belegdatum) ? $belegdatum : null;
        $sha = hash('sha256', $inhalt);
        $jetzt = new DateTimeImmutable();

        $relativ = $this->orgId . '/' . $jetzt->format('Y/m') . '/' . bin2hex(random_bytes(16)) . '.bin';
        $abs = self::basis() . '/' . $relativ;
        if (!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0775, true) && !is_dir(dirname($abs))) {
            throw new RuntimeException('Der Archiv-Ordner konnte nicht angelegt werden.');
        }
        if (@file_put_contents($abs, Tresor::zu($this->orgId, $inhalt)) === false
            || hash('sha256', (string)Tresor::auf((string)file_get_contents($abs))) !== $sha) {
            self::dateiEntfernen($abs);
            throw new RuntimeException('Die Datei konnte nicht ins Archiv geschrieben werden.');
        }
        @chmod($abs, 0444);
        if ($this->geschrieben !== null) {
            $this->geschrieben[] = $abs;
        }

        $text = static function (mixed $wert, int $laenge): ?string {
            $wert = is_string($wert) ? trim($wert) : '';
            return $wert !== '' ? mb_substr($wert, 0, $laenge) : null;
        };
        try {
            return $this->inTransaktion(function () use ($name, $relativ, $mime, $inhalt, $sha, $quelle, $bezugTyp, $bezugId, $dokumentart,
                $belegdatum, $vorgaengerId, $meta, $jetzt, $text): int {
                $jahr = (int)$jetzt->format('Y');
                $nummer = sprintf('AR-%06d-%d', Zaehler::naechste($this->pdo, $this->orgId, 'archiv', $jahr), $jahr);
                $bis = self::aufbewahrenBis($dokumentart, $belegdatum, $jetzt);
                $this->pdo->prepare('INSERT INTO kbs_archiv (org_id, archivnummer, dateiname, datei, mime, groesse, sha256, quelle, bezug_typ, bezug_id,
                        dokumentart, belegdatum, schlagwoerter, beschreibung, vorgaenger_id, aufbewahren_bis, angelegt_am, angelegt_von)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$this->orgId, $nummer, Tresor::zu($this->orgId, $name), $relativ, $mime, strlen($inhalt), $sha, $quelle, $bezugTyp, $bezugId,
                        $dokumentart, $belegdatum, Tresor::zu($this->orgId, $text($meta['schlagwoerter'] ?? null, 500)),
                        Tresor::zu($this->orgId, $text($meta['beschreibung'] ?? null, self::BESCHREIBUNG_MAX)), $vorgaengerId, $bis,
                        $jetzt->format('Y-m-d H:i:s'), $this->benutzerId]);
                $id = (int)$this->pdo->lastInsertId();
                $this->protokollieren($vorgaengerId === null ? 'ablegen' : 'neue_version', $id, [
                    'archivnummer' => $nummer,
                    'dateiname' => $name,
                    'sha256' => $sha,
                    'groesse' => strlen($inhalt),
                    'quelle' => $quelle,
                    'bezug' => $bezugTyp !== null ? $bezugTyp . ':' . $bezugId : null,
                    'vorgaenger_id' => $vorgaengerId,
                    // Für die Integritätsprüfung: diese Felder dürfen sich nie ändern
                    'datei' => $relativ,
                    'dokumentart' => $dokumentart,
                    'belegdatum' => $belegdatum,
                    'aufbewahren_bis' => $bis,
                ] + (is_array($meta['details'] ?? null) ? $meta['details'] : []));
                return $id;
            });
        } catch (Throwable $e) {
            self::dateiEntfernen($abs);
            throw $e;
        }
    }

    /**
     * Legt mehrere Dateien gemeinsam ab: $fn läuft in einer Transaktion und ruft ablegen() beliebig oft auf. Scheitert
     * irgendetwas (auch der Abschluss der Transaktion), bleiben weder Einträge noch Dateien zurück.
     */
    public function zusammen(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('zusammen() braucht eine eigene Transaktion.');
        }
        $this->geschrieben = [];
        try {
            return $this->inTransaktion(fn() => $fn($this));
        } catch (Throwable $e) {
            array_map(self::dateiEntfernen(...), $this->geschrieben);
            throw $e;
        } finally {
            $this->geschrieben = null;
        }
    }

    /** Zu diesem Bezug legt nur die Quell-App ab (Verträge und Reisekosten: erst nach Freigabe), nicht der Upload im Archiv. */
    public static function uploadGesperrt(?string $bezugTyp): bool
    {
        return in_array($bezugTyp, ['vertrag', 'reise'], true);
    }

    /**
     * Prüft einen Eintrag aus $_FILES und liefert [Inhalt, Originalname]. Wirft EingabeFehler.
     * $nurHochgeladen = false erlaubt in Tests lokale Dateien.
     */
    public static function uploadLesen(?array $datei, bool $nurHochgeladen = true, ?int $maxBytes = null): array
    {
        $maxBytes ??= self::MAX_BYTES;
        if ($datei === null || !is_string($datei['tmp_name'] ?? null) || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new EingabeFehler('Bitte eine Datei auswählen.');
        }
        $name = self::sichererDateiname((string)($datei['name'] ?? 'datei'));
        if (($datei['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new EingabeFehler(in_array($datei['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? '„' . $name . '“ ist zu groß (höchstens ' . round($maxBytes / 1048576, 1) . ' MB).' : '„' . $name . '“ konnte nicht hochgeladen werden.');
        }
        $tmp = $datei['tmp_name'];
        if (($nurHochgeladen && !is_uploaded_file($tmp)) || !is_file($tmp)) {
            throw new EingabeFehler('„' . $name . '“ konnte nicht hochgeladen werden.');
        }
        if ((int)filesize($tmp) > $maxBytes) {
            throw new EingabeFehler('„' . $name . '“ ist zu groß (höchstens ' . round($maxBytes / 1048576, 1) . ' MB).');
        }
        $inhalt = (string)file_get_contents($tmp);
        if ($inhalt === '') {
            throw new EingabeFehler('„' . $name . '“ ist leer.');
        }
        if (!isset(self::TYPEN[self::mimeTyp($inhalt, $name)])) {
            throw new EingabeFehler('„' . $name . '“ hat ein nicht erlaubtes Format (erlaubt: PDF, JPG, PNG, WebP, Word, Excel, OpenDocument-Text, Text, CSV).');
        }
        return [$inhalt, $name];
    }

    /** Prüft, ob ein Bezug zur eigenen Organisation gehört. */
    public function bezugPruefen(string $bezugTyp, int $bezugId): bool
    {
        $tabelle = match ($bezugTyp) {
            'euer_buchung' => 'kbs_euer_buchungen',
            'dp_buchung' => 'kbs_dp_buchungen',
            'dauerbuchung' => 'kbs_dauerbuchungen',
            'rechnung' => 'kbs_rechnungen',
            'eingangsrechnung' => 'kbs_einkauf_eingangsrechnungen',
            'chance' => 'kbs_crm_chancen',
            'mitarbeiter' => 'kbs_mitarbeiter',
            'wissen_artikel' => 'kbs_wissen_artikel',
            'brief' => 'kbs_briefe',
            'tabelle' => 'kbs_tabellen',
            'vertrag' => 'kbs_einkauf_vertraege',
            'reise' => 'kbs_reisen',
            default => null,
        };
        if ($tabelle === null) {
            return false;
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM $tabelle WHERE id = ? AND org_id = ?");
        $stmt->execute([$bezugId, $this->orgId]);
        return (int)$stmt->fetchColumn() === 1;
    }

    // ---------------------------------------------------------------- Lesen

    /** Eintrag der Organisation; Einträge der App „Personal“ nur mit $mitPersonal (Administratoren). */
    public function finden(int $id, bool $mitPersonal = false): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_archiv WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $e = $stmt->fetch() ?: null;
        return $e !== null && ($mitPersonal || !in_array($e['quelle'], self::NUR_ADMIN, true)) ? $e : null;
    }

    /** Aktiver Eintrag mit genau diesem Inhalt (gleiche SHA-256-Prüfsumme) oder null – ohne Personaldokumente. */
    public function mitInhalt(string $inhalt): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM kbs_archiv WHERE org_id = ? AND sha256 = ? AND status = 'aktiv' AND " . self::OHNE_NUR_ADMIN . ' ORDER BY id LIMIT 1');
        $stmt->execute([$this->orgId, hash('sha256', $inhalt)]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Legt eine Datei nur ab, wenn derselbe Inhalt noch nicht im Archiv liegt (z. B. Unterlagen aus dem CRM).
     * Gibt ['id' => Archiv-ID, 'neu' => false, wenn der vorhandene Eintrag zurückkommt] zurück.
     */
    public function ablegenEinmal(string $inhalt, string $originalname, string $quelle, string $dokumentart, ?string $bezugTyp = null, ?int $bezugId = null, array $meta = []): array
    {
        $vorhanden = $this->mitInhalt($inhalt);
        if ($vorhanden !== null) {
            return ['id' => (int)$vorhanden['id'], 'neu' => false];
        }
        return ['id' => $this->ablegen($inhalt, $originalname, $quelle, $dokumentart, $bezugTyp, $bezugId, null, null, $meta), 'neu' => true];
    }

    /** Einträge zu einem Bezug, neueste zuerst. */
    public function zuBezug(string $bezugTyp, int $bezugId, bool $mitPersonal = false): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_archiv WHERE org_id = ? AND bezug_typ = ? AND bezug_id = ?' . ($mitPersonal ? '' : ' AND ' . self::OHNE_NUR_ADMIN)
            . ' ORDER BY id DESC');
        $stmt->execute([$this->orgId, $bezugTyp, $bezugId]);
        return $stmt->fetchAll();
    }

    /** Anzahl aktiver Einträge je Bezug eines Typs: [bezug_id => Anzahl] (für Hinweise in Buchungslisten). */
    public function anzahlJeBezug(string $bezugTyp): array
    {
        $stmt = $this->pdo->prepare("SELECT bezug_id, COUNT(*) AS n FROM kbs_archiv WHERE org_id = ? AND bezug_typ = ? AND status = 'aktiv' GROUP BY bezug_id");
        $stmt->execute([$this->orgId, $bezugTyp]);
        $ergebnis = [];
        foreach ($stmt->fetchAll() as $z) {
            $ergebnis[(int)$z['bezug_id']] = (int)$z['n'];
        }
        return $ergebnis;
    }

    /** Entschlüsselter Inhalt einer aktiven Archivdatei oder null. */
    public function inhalt(array $eintrag): ?string
    {
        $pfad = $eintrag['status'] === 'aktiv' ? $this->absoluterPfad((string)$eintrag['datei']) : null;
        if ($pfad === null || !is_file($pfad)) {
            return null;
        }
        return (string)Tresor::auf((string)file_get_contents($pfad));
    }

    /** Liest die Listenfilter robust aus $_GET (Arrays und ungültige Werte werden verworfen). */
    public static function filterAusRequest(array $get): array
    {
        $text = static fn(string $k): string => is_string($get[$k] ?? null) ? trim($get[$k]) : '';
        $datum = static fn(string $k): string => self::gueltigesDatum($text($k)) ? $text($k) : '';
        $bezug = $text('bezug');
        return [
            'q' => mb_substr($text('q'), 0, 100),
            'quelle' => isset(self::QUELLEN[$text('quelle')]) ? $text('quelle') : '',
            'dokumentart' => isset(self::DOKUMENTARTEN[$text('dokumentart')]) ? $text('dokumentart') : '',
            'status' => in_array($text('status'), ['aktiv', 'entfernt', 'frei', 'vernichtet'], true) ? $text('status') : '',
            'von' => $datum('von'),
            'bis' => $datum('bis'),
            'bezug' => preg_match('/^([a-z_]+)-(\d+)$/', $bezug, $m) && isset(self::BEZUG_TYPEN[$m[1]]) ? $bezug : '',
            'seite' => min(max(1, (int)$text('seite')), 100000),
        ];
    }

    /**
     * Suche: Datei- und Archivnummer, Schlagwörter und Beschreibung (verschlüsselt, daher in PHP – jedes Wort muss
     * vorkommen), dazu Quelle, Dokumentart, Status, Ablagezeitraum und Bezug (in SQL).
     * @return array{eintraege: list<array>, gesamt: int}
     */
    public function suchen(array $filter, bool $mitPersonal = false, int $seite = 1, int $proSeite = self::PRO_SEITE, ?string $heute = null): array
    {
        $where = ['org_id = ?'];
        $params = [$this->orgId];
        if (!$mitPersonal) {
            $where[] = self::OHNE_NUR_ADMIN;
        }
        foreach (['quelle', 'dokumentart'] as $spalte) {
            if (($filter[$spalte] ?? '') !== '') {
                $where[] = "$spalte = ?";
                $params[] = $filter[$spalte];
            }
        }
        if (($filter['von'] ?? '') !== '') {
            $where[] = 'angelegt_am >= ?';
            $params[] = $filter['von'] . ' 00:00:00';
        }
        if (($filter['bis'] ?? '') !== '') {
            $where[] = 'angelegt_am <= ?';
            $params[] = $filter['bis'] . ' 23:59:59';
        }
        if (($filter['bezug'] ?? '') !== '' && preg_match('/^([a-z_]+)-(\d+)$/', $filter['bezug'], $m)) {
            $where[] = 'bezug_typ = ? AND bezug_id = ?';
            array_push($params, $m[1], (int)$m[2]);
        }
        switch ($filter['status'] ?? '') {
            case 'aktiv':
                $where[] = "status = 'aktiv'";
                break;
            case 'entfernt':
                $where[] = "status = 'aktiv' AND quelle_entfernt_am IS NOT NULL";
                break;
            case 'frei':
                $where[] = "status = 'aktiv' AND aufbewahren_bis < ?";
                $params[] = $heute ?? date('Y-m-d');
                break;
            case 'vernichtet':
                $where[] = "status = 'vernichtet'";
                break;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_archiv WHERE ' . implode(' AND ', $where) . ' ORDER BY angelegt_am DESC, id DESC');
        $stmt->execute($params);
        $alle = $stmt->fetchAll();
        $woerter = preg_split('/\s+/u', (string)($filter['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($woerter !== []) {
            $alle = array_values(array_filter($alle, function (array $e) use ($woerter): bool {
                foreach ($woerter as $wort) {
                    if (!Tresor::passt($wort, $e['dateiname'], $e['archivnummer'], $e['schlagwoerter'], $e['beschreibung'])) {
                        return false;
                    }
                }
                return true;
            }));
        }
        $proSeite = max(1, $proSeite);
        return ['eintraege' => array_slice($alle, (max(1, $seite) - 1) * $proSeite, $proSeite), 'gesamt' => count($alle)];
    }

    /** Kennzahlen für den Kopf der Liste. */
    public function kennzahlen(bool $mitPersonal = false, ?string $heute = null): array
    {
        $stmt = $this->pdo->prepare("SELECT
                SUM(status = 'aktiv') AS aktiv,
                COALESCE(SUM(CASE WHEN status = 'aktiv' THEN groesse END), 0) AS bytes,
                SUM(status = 'aktiv' AND aufbewahren_bis < ?) AS frei,
                SUM(status = 'aktiv' AND quelle_entfernt_am IS NOT NULL) AS entfernt
            FROM kbs_archiv WHERE org_id = ?" . ($mitPersonal ? '' : ' AND ' . self::OHNE_NUR_ADMIN));
        $stmt->execute([$heute ?? date('Y-m-d'), $this->orgId]);
        $z = $stmt->fetch();
        return ['aktiv' => (int)$z['aktiv'], 'bytes' => (int)$z['bytes'], 'frei' => (int)$z['frei'], 'entfernt' => (int)$z['entfernt']];
    }

    /** Alle Versionen der Kette, zu der $id gehört, vom ersten bis zum neuesten Eintrag. */
    public function versionen(int $id, bool $mitPersonal = false): array
    {
        $eintrag = $this->finden($id, $mitPersonal);
        if ($eintrag === null) {
            return [];
        }
        for ($i = 0; $eintrag['vorgaenger_id'] !== null && $i < 1000; $i++) {
            $vorher = $this->finden((int)$eintrag['vorgaenger_id'], $mitPersonal);
            if ($vorher === null) {
                break;
            }
            $eintrag = $vorher;
        }
        $kette = [$eintrag];
        $nachfolger = $this->pdo->prepare('SELECT * FROM kbs_archiv WHERE vorgaenger_id = ? AND org_id = ? ORDER BY id LIMIT 1');
        for ($i = 0; $i < 1000; $i++) {
            $nachfolger->execute([(int)end($kette)['id'], $this->orgId]);
            $naechster = $nachfolger->fetch();
            if (!$naechster) {
                break;
            }
            $kette[] = $naechster;
        }
        return $kette;
    }

    // ---------------------------------------------------------------- Ändern

    /**
     * Vermerkt, dass die Quell-App ihre Datei gelöscht oder ersetzt hat. Die Archivkopie bleibt. Ohne $sha256
     * betrifft es alle Einträge des Bezugs. Gibt die Zahl der betroffenen Einträge zurück.
     */
    public function quelleEntfernt(string $bezugTyp, int $bezugId, ?string $sha256 = null, string $grund = ''): int
    {
        return $this->inTransaktion(function () use ($bezugTyp, $bezugId, $sha256, $grund): int {
            $sql = 'SELECT id FROM kbs_archiv WHERE org_id = ? AND bezug_typ = ? AND bezug_id = ? AND quelle_entfernt_am IS NULL';
            $params = [$this->orgId, $bezugTyp, $bezugId];
            if ($sha256 !== null) {
                $sql .= ' AND sha256 = ?';
                $params[] = $sha256;
            }
            $stmt = $this->pdo->prepare($sql . ' ORDER BY id FOR UPDATE');
            $stmt->execute($params);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $update = $this->pdo->prepare('UPDATE kbs_archiv SET quelle_entfernt_am = ? WHERE id = ? AND org_id = ?');
            foreach ($ids as $id) {
                $update->execute([date('Y-m-d H:i:s'), $id, $this->orgId]);
                $this->protokollieren('quelle_entfernt', $id, ['grund' => $grund]);
            }
            return count($ids);
        });
    }

    /** Ändert Schlagwörter und Beschreibung; alte und neue Werte kommen ins Protokoll. Gibt zurück, ob sich etwas änderte. */
    public function metadatenAendern(int $id, string $schlagwoerter, string $beschreibung, bool $mitPersonal = false): bool
    {
        $neu = [
            'schlagwoerter' => trim($schlagwoerter) !== '' ? mb_substr(trim($schlagwoerter), 0, 500) : null,
            'beschreibung' => trim($beschreibung) !== '' ? mb_substr(trim($beschreibung), 0, self::BESCHREIBUNG_MAX) : null,
        ];
        return $this->inTransaktion(function () use ($id, $neu, $mitPersonal): bool {
            $stmt = $this->pdo->prepare('SELECT quelle, schlagwoerter, beschreibung FROM kbs_archiv WHERE id = ? AND org_id = ? FOR UPDATE');
            $stmt->execute([$id, $this->orgId]);
            $alt = $stmt->fetch();
            if (!$alt || (!$mitPersonal && in_array($alt['quelle'], self::NUR_ADMIN, true))) {
                throw new EingabeFehler('Der Archiveintrag wurde nicht gefunden.');
            }
            unset($alt['quelle']);
            if ($alt === $neu) {
                return false;
            }
            $this->pdo->prepare('UPDATE kbs_archiv SET schlagwoerter = ?, beschreibung = ? WHERE id = ? AND org_id = ?')
                ->execute([Tresor::zu($this->orgId, $neu['schlagwoerter']), Tresor::zu($this->orgId, $neu['beschreibung']), $id, $this->orgId]);
            $this->protokollieren('metadaten', $id, ['alt' => $alt, 'neu' => $neu]);
            return true;
        });
    }

    /**
     * Löscht die Datei nach Fristablauf; Eintrag, Prüfsumme und Protokoll bleiben als Nachweis. Mit $vorzeitig auch vor
     * Fristende (z. B. Testbelege): Begründung von mindestens 10 Zeichen Pflicht, das Protokoll vermerkt „vorzeitig“.
     * Die Kette bleibt unverändert gültig, nur die Datei fehlt.
     */
    public function vernichten(int $id, string $begruendung, ?string $heute = null, bool $vorzeitig = false): void
    {
        $begruendung = trim($begruendung);
        if ($begruendung === '') {
            throw new EingabeFehler('Bitte eine Begründung für die Vernichtung angeben.');
        }
        if ($vorzeitig && mb_strlen($begruendung) < 10) {
            throw new EingabeFehler('Für die vorzeitige Vernichtung bitte eine Begründung von mindestens 10 Zeichen angeben (z. B. „Testbeleg, keine echte Rechnung“).');
        }
        $pfad = $this->inTransaktion(function () use ($id, $begruendung, $heute, $vorzeitig): ?string {
            $stmt = $this->pdo->prepare('SELECT * FROM kbs_archiv WHERE id = ? AND org_id = ? FOR UPDATE');
            $stmt->execute([$id, $this->orgId]);
            $e = $stmt->fetch() ?: throw new EingabeFehler('Der Archiveintrag wurde nicht gefunden.');
            if ($e['status'] !== 'aktiv') {
                throw new EingabeFehler('Der Eintrag ist bereits vernichtet.');
            }
            if (!$vorzeitig && !self::istFreiZurVernichtung($e, $heute)) {
                throw new EingabeFehler('Die Aufbewahrungsfrist läuft noch bis ' . datumDe($e['aufbewahren_bis']) . '.');
            }
            $this->pdo->prepare("UPDATE kbs_archiv SET status = 'vernichtet' WHERE id = ? AND org_id = ?")->execute([$id, $this->orgId]);
            $this->protokollieren('vernichten', $id, [
                'begruendung' => mb_substr($begruendung, 0, 1000), 'sha256' => $e['sha256'], 'aufbewahren_bis' => $e['aufbewahren_bis'],
            ] + ($vorzeitig && $e['aufbewahren_bis'] >= ($heute ?? date('Y-m-d')) ? ['vorzeitig' => true] : []));
            return $this->absoluterPfad((string)$e['datei']);
        });
        if ($pfad !== null) {
            self::dateiEntfernen($pfad);
        }
    }

    // ---------------------------------------------------------------- Prüfung und Export

    /**
     * Integritätsprüfung: rechnet die Protokollkette der Organisation nach, vergleicht Prüfsumme und unveränderliche
     * Angaben jedes Eintrags mit dem Protokoll und jede aktive Datei (entschlüsselt) mit ihrer Prüfsumme. Das Ergebnis
     * wird protokolliert.
     */
    public function pruefen(): array
    {
        $ergebnis = ['kette_ok' => true, 'kette_fehler' => null, 'zeilen' => 0, 'dateien_geprueft' => 0, 'fehler' => []];
        $erwartet = self::NULL_HASH;
        $abgelegt = [];
        $vernichtet = [];
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_archiv_protokoll WHERE org_id = ? ORDER BY id');
        $stmt->execute([$this->orgId]);
        while ($z = $stmt->fetch()) {
            $ergebnis['zeilen']++;
            $neu = self::zeilenHash((string)$z['hash_vorher'], (string)$z['zeitpunkt'], $z['benutzer_id'] === null ? null : (int)$z['benutzer_id'],
                (string)$z['aktion'], $z['archiv_id'] === null ? null : (int)$z['archiv_id'], (string)$z['details']);
            if ($ergebnis['kette_ok'] && ($z['hash_vorher'] !== $erwartet || $z['hash'] !== $neu)) {
                $ergebnis['kette_ok'] = false;
                $ergebnis['kette_fehler'] = 'Protokollzeile ' . $z['id'] . ' passt nicht zur Kette.';
            }
            $erwartet = (string)$z['hash'];
            if ($z['archiv_id'] !== null && in_array($z['aktion'], ['ablegen', 'neue_version'], true)) {
                $d = json_decode((string)$z['details'], true);
                $abgelegt[(int)$z['archiv_id']] = is_array($d) ? $d : [];
            }
            if ($z['archiv_id'] !== null && $z['aktion'] === 'vernichten') {
                $vernichtet[(int)$z['archiv_id']] = true;
            }
        }
        $kopf = $this->pdo->prepare('SELECT letzter_hash FROM kbs_archiv_kette WHERE org_id = ?');
        $kopf->execute([$this->orgId]);
        $kopfHash = $kopf->fetchColumn();
        if ($ergebnis['kette_ok'] && $ergebnis['zeilen'] > 0 && $kopfHash !== $erwartet) {
            $ergebnis['kette_ok'] = false;
            $ergebnis['kette_fehler'] = 'Das Ende der Kette passt nicht zum Kettenkopf (Zeilen entfernt?).';
        }
        $vorhanden = [];
        $eintraege = $this->pdo->prepare('SELECT * FROM kbs_archiv WHERE org_id = ? ORDER BY id');
        $eintraege->execute([$this->orgId]);
        foreach ($eintraege->fetchAll() as $e) {
            $id = (int)$e['id'];
            $vorhanden[$id] = true;
            $problem = static fn(string $text): array => ['id' => $id, 'archivnummer' => (string)$e['archivnummer'], 'problem' => $text];
            $soll = $abgelegt[$id] ?? [];
            if (($soll['sha256'] ?? null) !== $e['sha256']) {
                $ergebnis['fehler'][] = $problem('Prüfsumme weicht vom Protokoll ab');
            } else {
                foreach (['archivnummer', 'datei', 'dokumentart', 'belegdatum', 'aufbewahren_bis'] as $feld) {
                    if (array_key_exists($feld, $soll) && $soll[$feld] !== $e[$feld]) {
                        $ergebnis['fehler'][] = $problem('Angaben weichen vom Protokoll ab');
                        break;
                    }
                }
            }
            if ($e['status'] !== 'aktiv') {
                if (!isset($vernichtet[$id])) {
                    $ergebnis['fehler'][] = $problem('Vernichtung nicht protokolliert');
                }
                continue;
            }
            $ergebnis['dateien_geprueft']++;
            $pfad = $this->absoluterPfad((string)$e['datei']);
            if ($pfad === null || !is_file($pfad)) {
                $ergebnis['fehler'][] = $problem('Datei fehlt');
                continue;
            }
            try {
                $inhalt = (string)Tresor::auf((string)file_get_contents($pfad));
            } catch (Throwable) {
                $ergebnis['fehler'][] = $problem('Datei wurde verändert (nicht entschlüsselbar)');
                continue;
            }
            if (hash('sha256', $inhalt) !== $e['sha256']) {
                $ergebnis['fehler'][] = $problem('Datei wurde verändert');
            }
        }
        foreach (array_diff_key($abgelegt, $vorhanden) as $id => $d) {
            $ergebnis['fehler'][] = ['id' => (int)$id, 'archivnummer' => (string)($d['archivnummer'] ?? ''), 'problem' => 'Eintrag fehlt'];
        }
        $this->protokollieren('pruefung', null, [
            'kette_ok' => $ergebnis['kette_ok'], 'kette_fehler' => $ergebnis['kette_fehler'],
            'zeilen' => $ergebnis['zeilen'], 'dateien' => $ergebnis['dateien_geprueft'], 'fehler' => count($ergebnis['fehler']),
        ]);
        return $ergebnis;
    }

    /** Aktive Einträge nach Ablauf der Aufbewahrungsfrist (alle Bereiche, auch Personal): Anzahl und Größe in Bytes. */
    public function freiZurVernichtung(?string $heute = null): array
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*), COALESCE(SUM(groesse), 0) FROM kbs_archiv WHERE org_id = ? AND status = 'aktiv' AND aufbewahren_bis < ?");
        $stmt->execute([$this->orgId, $heute ?? date('Y-m-d')]);
        [$n, $bytes] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
        return ['anzahl' => $n, 'bytes' => $bytes];
    }

    /** Datum (JJJJ-MM-TT) des ältesten Archiveintrags oder null. */
    public function ersterEintragDatum(): ?string
    {
        $stmt = $this->pdo->prepare('SELECT MIN(angelegt_am) FROM kbs_archiv WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $d = $stmt->fetchColumn();
        return $d === false || $d === null ? null : substr((string)$d, 0, 10);
    }

    /** Angaben aller Integritätsprüfungen eines Tages (JJJJ-MM-TT), älteste zuerst. */
    public function pruefungenAm(string $tag): array
    {
        $stmt = $this->pdo->prepare("SELECT details FROM kbs_archiv_protokoll WHERE org_id = ? AND aktion = 'pruefung' AND zeitpunkt LIKE ? ORDER BY id");
        $stmt->execute([$this->orgId, $tag . '%']);
        return array_map(fn($z) => json_decode((string)$z, true) ?: [], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function letztePruefung(): ?array
    {
        $stmt = $this->pdo->prepare("SELECT zeitpunkt, details FROM kbs_archiv_protokoll WHERE org_id = ? AND aktion = 'pruefung' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$this->orgId]);
        $z = $stmt->fetch();
        return $z ? ['zeitpunkt' => (string)$z['zeitpunkt'], 'details' => json_decode((string)$z['details'], true) ?: []] : null;
    }

    /**
     * Prüfer-Export (Datenträgerüberlassung) eines Zeitraums nach Ablagedatum als ZIP: die Dateien (entschlüsselt),
     * index.csv mit Angaben und Prüfsummen, protokoll.csv. Schreibt nach $ziel und gibt die Zahl der Einträge zurück.
     */
    public function exportZip(string $von, string $bis, string $ziel, bool $mitPersonal = true): int
    {
        if (!self::gueltigesDatum($von) || !self::gueltigesDatum($bis) || $von > $bis) {
            throw new EingabeFehler('Bitte einen gültigen Zeitraum angeben.');
        }
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_archiv WHERE org_id = ? AND angelegt_am BETWEEN ? AND ?' . ($mitPersonal ? '' : ' AND ' . self::OHNE_NUR_ADMIN) . ' ORDER BY id');
        $stmt->execute([$this->orgId, $von . ' 00:00:00', $bis . ' 23:59:59']);
        $eintraege = $stmt->fetchAll();
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_archiv_protokoll WHERE org_id = ? AND zeitpunkt BETWEEN ? AND ? ORDER BY id');
        $stmt->execute([$this->orgId, $von . ' 00:00:00', $bis . ' 23:59:59.999999']);
        $protokoll = $stmt->fetchAll();

        $zip = new ZipSchreiber($ziel);
        $index = [['Archivnummer', 'Dateiname', 'Datei im Export', 'Quelle', 'Bezug', 'Dokumentart', 'Belegdatum', 'Abgelegt am', 'Aufbewahren bis',
            'Status', 'In Quelle entfernt am', 'SHA-256', 'Schlagwörter', 'Beschreibung']];
        foreach ($eintraege as $e) {
            $imZip = '';
            $inhalt = $this->inhalt($e);
            if ($inhalt !== null) {
                $imZip = 'dateien/' . $e['archivnummer'] . '_' . preg_replace('/[^A-Za-z0-9ÄÖÜäöüß._ -]+/u', '_', self::sichererDateiname((string)$e['dateiname']));
                $zip->hinzufuegen($imZip, $inhalt);
            }
            $index[] = [
                $e['archivnummer'], $e['dateiname'], $imZip, self::QUELLEN[$e['quelle']] ?? $e['quelle'],
                $e['bezug_typ'] !== null ? (self::BEZUG_TYPEN[$e['bezug_typ']] ?? $e['bezug_typ']) . ' ' . $e['bezug_id'] : '',
                self::DOKUMENTARTEN[$e['dokumentart']]['name'] ?? $e['dokumentart'], (string)$e['belegdatum'], $e['angelegt_am'], $e['aufbewahren_bis'],
                $e['status'], (string)$e['quelle_entfernt_am'], $e['sha256'], (string)$e['schlagwoerter'], (string)$e['beschreibung'],
            ];
        }
        $zeilen = [['Zeitpunkt', 'Benutzer-ID', 'Aktion', 'Archiv-ID', 'Details', 'Hash vorher', 'Hash']];
        foreach ($protokoll as $p) {
            $zeilen[] = [$p['zeitpunkt'], (string)$p['benutzer_id'], $p['aktion'], (string)$p['archiv_id'], $p['details'], $p['hash_vorher'], $p['hash']];
        }
        $zip->hinzufuegen('index.csv', self::csv($index));
        $zip->hinzufuegen('protokoll.csv', self::csv($zeilen));
        $zip->hinzufuegen('LIESMICH.txt', "Prüfer-Export des Archivs der KI Business Suite\nZeitraum (Ablagedatum): $von bis $bis\n\n"
            . "index.csv     Angaben je archivierter Datei mit SHA-256-Prüfsumme des Originals\n"
            . "protokoll.csv Protokoll aller Aktionen im Zeitraum; jede Zeile ist per SHA-256 mit der vorherigen verkettet:\n"
            . "              Hash = SHA-256(Hash vorher \\n Zeitpunkt \\n Benutzer-ID \\n Aktion \\n Archiv-ID \\n Details)\n"
            . "dateien/      die archivierten Dateien (vernichtete fehlen)\n");
        $zip->schliessen();
        $this->protokollieren('export', null, ['von' => $von, 'bis' => $bis, 'eintraege' => count($eintraege), 'protokollzeilen' => count($protokoll)]);
        return count($eintraege);
    }

    /**
     * Übernimmt Dateien, die vor dem Archiv entstanden sind: Personaldokumente und die PDFs gestellter Rechnungen.
     * Schon archivierte (gleicher Bezug, gleiche Prüfsumme bzw. Rechnung mit Eintrag) werden übersprungen; kann daher
     * mehrfach laufen. @return array{uebernommen: int, vorhanden: int, fehlend: int}
     */
    public function bestandUebernehmen(bool $nurZaehlen = false): array
    {
        $ergebnis = ['uebernommen' => 0, 'vorhanden' => 0, 'fehlend' => 0];
        $vorhanden = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_archiv WHERE org_id = ? AND bezug_typ = ? AND bezug_id = ? AND sha256 = ?');

        $doks = $this->pdo->prepare('SELECT id, mitarbeiter_id, kategorie FROM kbs_personal_dokumente WHERE org_id = ? ORDER BY id');
        $doks->execute([$this->orgId]);
        foreach ($doks->fetchAll() as $d) {
            $dok = PersonalDokument::laden($this->pdo, $this->orgId, (int)$d['id']);
            if ($dok === null) {
                $ergebnis['fehlend']++;
                continue;
            }
            $vorhanden->execute([$this->orgId, 'mitarbeiter', (int)$d['mitarbeiter_id'], hash('sha256', $dok[0])]);
            if ((int)$vorhanden->fetchColumn() > 0) {
                $ergebnis['vorhanden']++;
                continue;
            }
            if (!$nurZaehlen) {
                $this->ablegen($dok[0], $dok[2], 'personal', 'personalunterlage', 'mitarbeiter', (int)$d['mitarbeiter_id'], null, null,
                    ['details' => ['uebernahme' => true, 'kategorie' => $d['kategorie']]]);
            }
            $ergebnis['uebernommen']++;
        }

        $rech = new Rechnungen($this->pdo, $this->orgId);
        $liste = $this->pdo->prepare("SELECT id, nummer, datum, e_xml FROM kbs_rechnungen WHERE org_id = ? AND status <> 'entwurf' AND nummer IS NOT NULL ORDER BY id");
        $liste->execute([$this->orgId]);
        foreach ($liste->fetchAll() as $r) {
            // PDF und XML je für sich: Eines kann schon da sein, das andere fehlen
            $endungen = [];
            foreach ($this->zuBezug('rechnung', (int)$r['id']) as $eintrag) {
                if ($eintrag['status'] === 'aktiv') {
                    $endungen[strtolower(pathinfo((string)$eintrag['dateiname'], PATHINFO_EXTENSION))] = true;
                }
            }
            $xml = (string)($r['e_xml'] ?? '');
            $fehltPdf = !isset($endungen['pdf']);
            $fehltXml = $xml !== '' && !isset($endungen['xml']);
            if (!$fehltPdf && !$fehltXml) {
                $ergebnis['vorhanden']++;
                continue;
            }
            if (!$nurZaehlen && $fehltPdf) {
                $this->ablegen($rech->pdf((int)$r['id']), Rechnungen::dateiname($rech->nachId((int)$r['id'])), 'rechnungen', 'buchungsbeleg', 'rechnung', (int)$r['id'], $r['datum'], null,
                    ['details' => ['uebernahme' => true]]);
            }
            if (!$nurZaehlen && $fehltXml) {
                $this->ablegen($xml, Rechnungen::dateiname($rech->nachId((int)$r['id']), 'xml'), 'rechnungen', 'buchungsbeleg', 'rechnung', (int)$r['id'], $r['datum'], null,
                    ['details' => ['uebernahme' => true], 'schlagwoerter' => 'E-Rechnung ' . $r['nummer']]);
            }
            $ergebnis['uebernommen']++;
        }
        return $ergebnis;
    }

    // ---------------------------------------------------------------- intern

    /** CSV mit Semikolon und UTF-8-BOM (Excel), Schutz vor Formel-Einschleusung. */
    private static function csv(array $zeilen): string
    {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        foreach ($zeilen as $z) {
            fputcsv($f, array_map(static fn($w) => preg_match('/^[=+\-@\t\r]/', (string)$w) ? "'" . $w : (string)$w, $z), ';', '"', '');
        }
        rewind($f);
        $inhalt = (string)stream_get_contents($f);
        fclose($f);
        return $inhalt;
    }

    private static function dateiEntfernen(string $absPfad): void
    {
        if (is_file($absPfad)) {
            @chmod($absPfad, 0644);
            @unlink($absPfad);
        }
    }

    /** Führt $fn in der laufenden Transaktion aus oder öffnet eine eigene. */
    private function inTransaktion(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $ergebnis = $fn();
            $this->pdo->commit();
            return $ergebnis;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
