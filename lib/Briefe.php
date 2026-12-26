<?php
declare(strict_types=1);

/**
 * Geschäftsbriefe (Kommunikation → Geschäftsbrief). Inhalt als verschlüsseltes JSON in kbs_briefe.daten.
 * Jeder sieht und bearbeitet nur eigene Briefe, Administratoren alle der Organisation.
 */
final class Briefe
{
    /** Textfelder: Schlüssel => [Bezeichnung, höchstens Zeichen]. */
    private const TEXTE = [
        'empfaenger' => ['Die Anschrift', 400], 'betreff' => ['Der Betreff', 190], 'anrede' => ['Die Anrede', 190], 'text' => ['Der Brieftext', 40000],
        'gruss' => ['Die Grußformel', 100], 'ihr_zeichen' => ['Ihr Zeichen', 190], 'unser_zeichen' => ['Unser Zeichen', 190],
        'ansprechperson' => ['Die Ansprechperson', 190], 'telefon' => ['Die Telefonnummer', 190],
    ];
    public const ANSCHRIFT_ZEILEN = 6;
    /** Nutzbare Breite im Fenster des Umschlags: 80 mm in PDF-Punkten, bei der Schriftgröße der Anschrift. */
    public const ANSCHRIFT_BREITE = 226.77;
    public const ANSCHRIFT_GROESSE = 10.5;

    /** Versandzeilen, die wirklich auf den Weg gegangen sind (keine Vorbereitung, kein Test, nicht storniert). */
    public const ECHT = "test = 0 AND status IN ('uebergeben','versendet')";

    private static ?string $basis = null;

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId, private bool $istAdmin)
    {
    }

    /** Anderer Ablageordner der versendeten PDFs (nur für Tests); null = daten/briefe. */
    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    public static function ordner(int $orgId): string
    {
        return (self::$basis ?? KBS_WURZEL . '/daten/briefe') . '/' . $orgId;
    }

    public static function dateienDerOrganisationLoeschen(int $orgId): void
    {
        foreach (glob(self::ordner($orgId) . '/*.bin') ?: [] as $pfad) {
            @unlink($pfad);
        }
        if (is_dir(self::ordner($orgId))) {
            @rmdir(self::ordner($orgId));
        }
    }

    /** @return string[] */
    public static function felder(): array
    {
        return [...array_keys(self::TEXTE), 'unterschrift'];
    }

    /** Prüft die Eingaben eines Briefs. @return array{0: array, 1: string} [Felder, Datum] @throws EingabeFehler */
    public static function pruefen(array $eingabe): array
    {
        $f = [];
        foreach (self::TEXTE as $schluessel => [$name, $max]) {
            $wert = $eingabe[$schluessel] ?? '';
            if (!is_string($wert) || !mb_check_encoding($wert, 'UTF-8')) {
                throw new EingabeFehler("$name ist ungültig.");
            }
            $wert = trim(str_replace(["\r\n", "\r"], "\n", $wert));
            if (mb_strlen($wert) > $max || ($schluessel !== 'text' && $schluessel !== 'empfaenger' && str_contains($wert, "\n"))) {
                throw new EingabeFehler("$name ist zu lang oder ungültig (höchstens $max Zeichen).");
            }
            if ($schluessel === 'text') {
                $wert = Formattext::bereinigen($wert);
                if (mb_strlen($wert) > $max) {
                    throw new EingabeFehler("$name ist zu lang (höchstens $max Zeichen).");
                }
            }
            $f[$schluessel] = $wert;
        }
        $zeilen = $f['empfaenger'] === '' ? [] : array_values(array_filter(array_map('trim', explode("\n", $f['empfaenger'])), fn($z) => $z !== ''));
        $mass = new MinimalPdf();
        if (count($zeilen) > self::ANSCHRIFT_ZEILEN || array_filter($zeilen, fn($z) => $mass->breite($z, self::ANSCHRIFT_GROESSE) > self::ANSCHRIFT_BREITE) !== []) {
            throw new EingabeFehler('Die Anschrift passt nicht ins Fensterkuvert: höchstens ' . self::ANSCHRIFT_ZEILEN
                . ' Zeilen, jede höchstens 8 cm breit (etwa 40 Zeichen). Bitte lange Namen auf zwei Zeilen verteilen.');
        }
        $f['empfaenger'] = implode("\n", $zeilen);
        $f['unterschrift'] = !empty($eingabe['unterschrift']);
        $datum = (string)($eingabe['datum'] ?? date('Y-m-d'));
        if (!Archiv::gueltigesDatum($datum)) {
            throw new EingabeFehler('Bitte ein gültiges Datum angeben.');
        }
        return [$f, $datum];
    }

    /** @throws EingabeFehler */
    public function speichern(?int $id, array $eingabe): int
    {
        [$f, $datum] = self::pruefen($eingabe);
        $kontakt = (int)($eingabe['kontakt_id'] ?? 0);
        if ($kontakt > 0 && (new Kontakte($this->pdo, $this->orgId))->nachId($kontakt) === null) {
            $kontakt = 0;
        }
        $daten = Tresor::zu($this->orgId, json_encode($f, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        if ($id !== null) {
            $this->pflicht($id);
            $this->pdo->prepare('UPDATE kbs_briefe SET kontakt_id = ?, datum = ?, daten = ?, geaendert_am = NOW() WHERE id = ? AND org_id = ?')
                ->execute([$kontakt ?: null, $datum, $daten, $id, $this->orgId]);
            return $id;
        }
        $this->pdo->prepare('INSERT INTO kbs_briefe (org_id, benutzer_id, kontakt_id, datum, daten, erstellt_am, geaendert_am) VALUES (?, ?, ?, ?, ?, NOW(), NOW())')
            ->execute([$this->orgId, $this->benutzerId, $kontakt ?: null, $datum, $daten]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Brief mit entschlüsselten Feldern; null, wenn es ihn nicht gibt oder er jemand anderem gehört. */
    public function finden(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_briefe WHERE id = ? AND org_id = ?' . ($this->istAdmin ? '' : ' AND benutzer_id = ?'));
        $stmt->execute($this->istAdmin ? [$id, $this->orgId] : [$id, $this->orgId, $this->benutzerId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC);
        return $z === false ? null : self::zeile($z);
    }

    /** Sichtbare Briefe, neueste zuerst, mit letztem Versand (versendet_am, weg) und Verfasser. */
    public function liste(): array
    {
        $stmt = $this->pdo->prepare('SELECT b.*, u.name AS verfasser,
                (SELECT v.versendet_am FROM kbs_brief_versand v WHERE v.brief_id = b.id AND ' . self::ECHT . ' ORDER BY v.id DESC LIMIT 1) AS versendet_am,
                (SELECT v.weg FROM kbs_brief_versand v WHERE v.brief_id = b.id AND ' . self::ECHT . ' ORDER BY v.id DESC LIMIT 1) AS weg,
                (SELECT v.status FROM kbs_brief_versand v WHERE v.brief_id = b.id AND ' . self::ECHT . ' ORDER BY v.id DESC LIMIT 1) AS versand_status
            FROM kbs_briefe b LEFT JOIN kbs_benutzer u ON u.id = b.benutzer_id
            WHERE b.org_id = ?' . ($this->istAdmin ? '' : ' AND b.benutzer_id = ?') . ' ORDER BY b.datum DESC, b.id DESC');
        $stmt->execute($this->istAdmin ? [$this->orgId] : [$this->orgId, $this->benutzerId]);
        return array_map(self::zeile(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Neuer Entwurf mit dem Inhalt eines Briefs, Datum heute; gehört dem Kopierenden. @throws EingabeFehler */
    public function kopieren(int $id): int
    {
        $brief = $this->pflicht($id);
        $brief['datum'] = date('Y-m-d');
        return $this->speichern(null, $brief);
    }

    /** Nur nie versendete Entwürfe. @throws EingabeFehler */
    public function loeschen(int $id): void
    {
        $this->pflicht($id);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_brief_versand WHERE brief_id = ? AND org_id = ? AND test = 0 AND status IN ('unklar','uebergeben','versendet')");
        $stmt->execute([$id, $this->orgId]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new EingabeFehler('Dieser Brief wurde versendet und lässt sich nicht löschen.');
        }
        $dateien = $this->pdo->prepare('SELECT datei FROM kbs_brief_versand WHERE brief_id = ? AND org_id = ?');
        $dateien->execute([$id, $this->orgId]);
        foreach ($dateien->fetchAll(PDO::FETCH_COLUMN) as $name) {
            @unlink(self::ordner($this->orgId) . '/' . basename((string)$name));
        }
        $this->pdo->prepare('DELETE FROM kbs_briefe WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        Archiv::quelleEntferntFallsAktiv($this->pdo, $this->orgId, 'brief', $id, null, 'Entwurf gelöscht');
    }

    /**
     * Hält die versendete Fassung fest: PDF verschlüsselt ablegen, Versandzeile schreiben, Status „versendet“.
     * Gleiches PDF mit gleichem Datum (Doppelklick) legt nichts Neues an.
     * @throws EingabeFehler
     */
    public function versendetMarkieren(int $id, string $datum, array $org): void
    {
        $brief = $this->pflicht($id);
        if (!Archiv::gueltigesDatum($datum)) {
            throw new EingabeFehler('Bitte ein gültiges Versanddatum angeben.');
        }
        $pdf = BriefPdf::erzeugen($this->pdo, $org, $brief, $this->benutzerId);
        $sha = hash('sha256', $pdf);
        $letzter = $this->letzterVersand($id);
        if ($letzter !== null && $letzter['sha256'] === $sha && $letzter['versendet_am'] === $datum) {
            return;
        }
        $name = self::dateiAblegen($this->orgId, $pdf);
        $this->pdo->prepare('INSERT INTO kbs_brief_versand (org_id, brief_id, weg, versendet_am, datei, sha256, benutzer_id, erstellt_am)
                VALUES (?, ?, \'selbst\', ?, ?, ?, ?, NOW())')->execute([$this->orgId, $id, $datum, $name, $sha, $this->benutzerId]);
        $this->pdo->prepare("UPDATE kbs_briefe SET status = 'versendet' WHERE id = ? AND org_id = ?")->execute([$id, $this->orgId]);
    }

    /** Legt ein PDF verschlüsselt ab und gibt den Dateinamen zurück. @throws EingabeFehler */
    public static function dateiAblegen(int $orgId, string $pdf): string
    {
        $ordner = self::ordner($orgId);
        $name = bin2hex(random_bytes(16)) . '.bin';
        if ((!is_dir($ordner) && !mkdir($ordner, 0775, true) && !is_dir($ordner)) || file_put_contents("$ordner/$name", Tresor::zu($orgId, $pdf)) === false) {
            throw new EingabeFehler('Die versendete Fassung konnte nicht gespeichert werden.');
        }
        return $name;
    }

    /** Die zuletzt versendete Fassung oder null. @throws EingabeFehler */
    public function versandPdf(int $id): ?string
    {
        $this->pflicht($id);
        $letzter = $this->letzterVersand($id);
        if ($letzter === null) {
            return null;
        }
        $pfad = self::ordner($this->orgId) . '/' . basename((string)$letzter['datei']);
        $pdf = is_file($pfad) ? Tresor::auf((string)file_get_contents($pfad)) : null;
        return is_string($pdf) && $pdf !== '' ? $pdf : throw new EingabeFehler('Die versendete Fassung wurde auf dem Server nicht gefunden.');
    }

    /**
     * Legt die zuletzt versendete Fassung ins Archiv, bei nie versendeten Briefen den aktuellen Stand. Liegt schon
     * ein Eintrag vor, entsteht eine neue Version.
     * @throws EingabeFehler
     */
    public function archivieren(int $id, array $org): int
    {
        $brief = $this->pflicht($id);
        $archiv = Archiv::fuerOrg($this->pdo, $this->orgId, $this->benutzerId)
            ?? throw new EingabeFehler('Das Archiv ist für eure Organisation nicht freigeschaltet.');
        $pdf = $this->versandPdf($id) ?? BriefPdf::erzeugen($this->pdo, $org, $brief, $this->benutzerId);
        $vorgaenger = $brief['archiv_id'] !== null ? $archiv->finden($brief['archiv_id'], true) : null;
        if ($vorgaenger !== null && $vorgaenger['status'] !== 'aktiv') {
            $vorgaenger = null;
        }
        if ($vorgaenger !== null && $vorgaenger['sha256'] === hash('sha256', $pdf)) {
            throw new EingabeFehler('Diese Fassung liegt schon im Archiv.');
        }
        $nr = $archiv->ablegen($pdf, BriefPdf::dateiname($brief), 'briefe', 'geschaeftsbrief', 'brief', $id, $brief['datum'],
            $vorgaenger !== null ? (int)$vorgaenger['id'] : null);
        $this->pdo->prepare('UPDATE kbs_briefe SET archiv_id = ? WHERE id = ? AND org_id = ?')->execute([$nr, $id, $this->orgId]);
        return $nr;
    }

    private function letzterVersand(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_brief_versand WHERE brief_id = ? AND org_id = ? AND ' . self::ECHT . ' ORDER BY id DESC LIMIT 1');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Anschrift und Anrede aus einem Kontakt. @return array{empfaenger:string, anrede:string} @throws EingabeFehler */
    public function vorbelegung(int $kontaktId): array
    {
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $k = $kontakte->nachId($kontaktId) ?? throw new EingabeFehler('Der Kontakt wurde nicht gefunden.');
        $zeilen = [];
        $mass = new MinimalPdf();
        foreach ($kontakte->anschrift($k) as $zeile) {
            array_push($zeilen, ...$mass->umbrechen($zeile, self::ANSCHRIFT_BREITE, self::ANSCHRIFT_GROESSE));
        }
        $anrede = 'Sehr geehrte Damen und Herren,';
        if ($k['typ'] === 'person' && trim((string)$k['nachname']) !== '') {
            if (str_starts_with((string)$k['anrede'], 'Frau')) {
                $anrede = 'Sehr geehrte Frau ' . trim($k['nachname']) . ',';
            } elseif (str_starts_with((string)$k['anrede'], 'Herr')) {
                $anrede = 'Sehr geehrter Herr ' . trim($k['nachname']) . ',';
            }
        }
        return ['empfaenger' => implode("\n", array_slice($zeilen, 0, self::ANSCHRIFT_ZEILEN)), 'anrede' => $anrede];
    }

    /**
     * Speichern aus dem Editor: Ein neues Formular trägt ein Kennzeichen (entwurf_token). Kommt es ein zweites Mal
     * ohne ID an (Doppelklick, Knöpfe kurz nacheinander), wird derselbe Brief geändert statt ein zweiter angelegt.
     * $merker (Kennzeichen => Brief-ID) hält die Seite in der Sitzung.
     * @throws EingabeFehler
     */
    public function speichernEinmal(?int $id, array $eingabe, array &$merker): int
    {
        $token = $id === null && is_string($eingabe['entwurf_token'] ?? null) ? $eingabe['entwurf_token'] : '';
        if ($token !== '' && isset($merker[$token]) && $this->finden($merker[$token]) !== null) {
            $id = $merker[$token];
        }
        $id = $this->speichern($id, $eingabe);
        if ($token !== '') {
            $merker = array_slice([$token => $id] + $merker, 0, 20, true);
        }
        return $id;
    }

    private function pflicht(int $id): array
    {
        return $this->finden($id) ?? throw new EingabeFehler('Der Brief wurde nicht gefunden.');
    }

    private static function zeile(array $z): array
    {
        $felder = json_decode((string)$z['daten'], true);
        $felder = is_array($felder) ? $felder : [];
        unset($z['daten']);
        foreach (['id', 'org_id', 'benutzer_id', 'kontakt_id', 'archiv_id'] as $s) {
            $z[$s] = $z[$s] === null ? null : (int)$z[$s];
        }
        foreach (array_keys(self::TEXTE) as $s) {
            $z[$s] = (string)($felder[$s] ?? '');
        }
        $z['unterschrift'] = !empty($felder['unterschrift']);
        return $z;
    }
}
