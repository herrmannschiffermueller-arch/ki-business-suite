<?php
declare(strict_types=1);

/**
 * Wissensdatenbank einer Organisation: Kategorien (Sichtbarkeit „alle“ oder „admin“), Artikel mit Fassungen
 * (Entwurf → vorgelegt → veröffentlicht → ersetzt), Freigabe durch Administratoren, Verweise und Protokoll.
 *
 * Rechte (immer serverseitig aus der Rolle in der Datenbank): Mitglieder lesen veröffentlichte Artikel in Kategorien „alle“,
 * legen Entwürfe an, bearbeiten ihre eigenen und beginnen neue Fassungen; Administratoren veröffentlichen, geben zurück,
 * setzen auf „überholt“, löschen und verwalten Kategorien. Was ein Benutzer nicht sehen darf, „wurde nicht gefunden“.
 * Titel, Text, Schlagwörter und Notizen sind verschlüsselt (Tresor); der Suchindex (WissenIndex) enthält nur gehashte Wörter.
 */
final class Wissen
{
    public const RHYTHMEN = [0, 3, 6, 12, 24];
    public const MAX_TEXT = 200000;
    private const MAX_TITEL = 200;
    private const MAX_NAME = 80;
    private const MAX_SCHLAGWOERTER = 500;
    private const MAX_NOTIZ = 1000;
    private const KEINE_BERECHTIGUNG = 'Dafür hast du keine Berechtigung.';
    private const KEIN_ARTIKEL = 'Der Artikel wurde nicht gefunden.';
    private const FASSUNG_SPALTEN = ['titel', 'text', 'schlagwoerter', 'notiz', 'rueckgabegrund'];

    private ?bool $admin = null;
    private ?WissenIndex $index = null;

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId)
    {
    }

    // ---------------------------------------------------------------- Rolle und Hilfen

    public function istAdmin(): bool
    {
        if ($this->admin === null) {
            $stmt = $this->pdo->prepare('SELECT rolle FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$this->benutzerId, $this->orgId]);
            $this->admin = $stmt->fetchColumn() === 'admin';
        }
        return $this->admin;
    }

    /** @var array<string,mixed>|null Organisation aus Sicht dieses Benutzers (Apps::mitBenutzer) */
    private ?array $appKontext = null;

    /** Darf dieser Benutzer die App nutzen? Administratoren immer (die Kategorien-Sichtbarkeit gilt für Mitglieder). */
    private function hatApp(string $app): bool
    {
        if ($this->istAdmin()) {
            return true;
        }
        if ($this->appKontext === null) {
            $org = (new Organisationen($this->pdo))->nachId($this->orgId);
            $stmt = $this->pdo->prepare('SELECT rolle, apps_gesperrt, apps_frei FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$this->benutzerId, $this->orgId]);
            $benutzer = $stmt->fetch();
            // Ohne Organisation oder Benutzer gilt jede App als gesperrt
            $this->appKontext = $org === null || !$benutzer ? ['benutzer_apps_aus' => $app, 'paket' => '__keines__'] : Apps::mitBenutzer($org, $benutzer);
        }
        return isset($this->appKontext['benutzer_apps_aus']) && $this->appKontext['paket'] !== '__keines__' && Apps::an($this->appKontext, $app);
    }

    /** Darf der Benutzer eine Kategorie mit dieser Sichtbarkeit sehen? Administratoren sehen alle. */
    private function kategorieSichtbar(string $sichtbarkeit, ?string $app): bool
    {
        return $this->istAdmin() || $sichtbarkeit === 'alle' || ($sichtbarkeit === 'app' && $app !== null && $app !== '' && $this->hatApp($app));
    }

    private function adminPflicht(): void
    {
        if (!$this->istAdmin()) {
            throw new EingabeFehler(self::KEINE_BERECHTIGUNG);
        }
    }

    private function index(): WissenIndex
    {
        return $this->index ??= new WissenIndex($this->pdo, $this->orgId);
    }

    private function dokumente(): WissenDokumente
    {
        return new WissenDokumente($this->pdo, $this->orgId, $this->benutzerId);
    }

    /**
     * Schneidet veröffentlichte Fassungen, die noch keine Abschnitte für die Fragesuche haben (vor dem Einführen der Dokumentensuche
     * veröffentlicht), nachträglich in Abschnitte. Höchstens $max je Aufruf; liefert die Zahl der bearbeiteten Fassungen.
     */
    public function abschnitteNachholen(int $max = 20): int
    {
        $this->adminPflicht();
        $stmt = $this->pdo->prepare("SELECT f.id, f.titel, f.`text` FROM kbs_wissen_fassungen f
            JOIN kbs_wissen_artikel a ON a.id = f.artikel_id AND a.org_id = f.org_id AND a.veroeffentlichte_fassung_id = f.id
            WHERE f.org_id = ? AND f.zustand = 'veroeffentlicht' AND NOT EXISTS (SELECT 1 FROM kbs_wissen_abschnitte ab WHERE ab.fassung_id = f.id AND ab.org_id = f.org_id)
            ORDER BY f.id LIMIT " . max(1, $max));
        $stmt->execute([$this->orgId]);
        $n = 0;
        foreach ($stmt->fetchAll() as $f) {
            $this->dokumente()->artikelAufbauen((int)$f['id'], (string)$f['titel'], (string)$f['text'], $this->anhangTexte((int)$f['id']));
            $n++;
        }
        return $n;
    }

    /** Texte der Anhänge einer Fassung für die Abschnittssuche (ohne KI; was sich nicht lesen lässt, entfällt). @return list<string> */
    private function anhangTexte(int $fassungId): array
    {
        $stmt = $this->pdo->prepare('SELECT archiv_id FROM kbs_wissen_anhaenge WHERE fassung_id = ? AND org_id = ? ORDER BY reihenfolge, id');
        $stmt->execute([$fassungId, $this->orgId]);
        $archiv = Archiv::fuerWissen($this->pdo, $this->orgId, $this->benutzerId);
        $aus = [];
        foreach ($archiv === null ? [] : $stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $e = $archiv->finden((int)$id, true);
            $inhalt = $e !== null && $e['status'] === 'aktiv' ? $archiv->inhalt($e) : null;
            $text = $inhalt === null ? null : WissenText::auslesen($inhalt, (string)$e['mime'], (string)$e['dateiname']);
            if ($text !== null && trim($text) !== '') {
                $aus[] = $text;
            }
        }
        return $aus;
    }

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

    private function protokollieren(?int $artikelNummer, string $aktion, array $details = []): void
    {
        $this->pdo->prepare('INSERT INTO kbs_wissen_protokoll (org_id, artikel_nummer, benutzer_id, aktion, `details`, zeit) VALUES (?, ?, ?, ?, ?, NOW())')
            ->execute([$this->orgId, $artikelNummer, $this->benutzerId, $aktion, $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE)]);
    }

    /** Entschlüsselt die Textspalten einer Zeile. */
    private static function klar(array $zeile, array $spalten): array
    {
        foreach ($spalten as $s) {
            if (array_key_exists($s, $zeile) && $zeile[$s] !== null) {
                $zeile[$s] = (string)Tresor::auf($zeile[$s]);
            }
        }
        return $zeile;
    }

    /** Prüft und bereinigt Titel, Text, Schlagwörter und Notiz. @return array{0:string,1:string,2:string,3:string} */
    private static function inhaltPruefen(string $titel, string $text, string $schlagwoerter, string $notiz): array
    {
        $titel = trim($titel);
        $schlagwoerter = trim($schlagwoerter);
        $notiz = trim($notiz);
        if ($titel === '' || mb_strlen($titel) > self::MAX_TITEL) {
            throw new EingabeFehler('Bitte gib einen Titel an (höchstens ' . self::MAX_TITEL . ' Zeichen).');
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            throw new EingabeFehler('Der Text ist zu lang (höchstens ' . number_format(self::MAX_TEXT, 0, ',', '.') . ' Zeichen).');
        }
        if (mb_strlen($schlagwoerter) > self::MAX_SCHLAGWOERTER) {
            throw new EingabeFehler('Die Schlagwörter sind zu lang (höchstens ' . self::MAX_SCHLAGWOERTER . ' Zeichen).');
        }
        if (mb_strlen($notiz) > self::MAX_NOTIZ) {
            throw new EingabeFehler('Die Änderungsnotiz ist zu lang (höchstens ' . self::MAX_NOTIZ . ' Zeichen).');
        }
        // Ein Anfang wie der Verschlüsselungs-Präfix würde beim Lesen als verschlüsselter Wert missverstanden
        $neutral = static fn(string $s): string => preg_replace('/^kbs1:/', 'kbs1 :', $s) ?? $s;
        return [$neutral($titel), $neutral($text), $neutral($schlagwoerter), $neutral($notiz)];
    }

    // ---------------------------------------------------------------- Kategorien

    /**
     * Sichtbare Kategorien mit Zahl der Artikel (Mitglieder zählen nur Veröffentlichtes). Mitglieder sehen Kategorien „für alle“ und
     * Kategorien „App“, wenn sie die App nutzen dürfen; Administratoren sehen alle.
     * @return list<array{id:int,name:string,sichtbarkeit:string,sichtbar_app:?string,sortierung:int,anzahl:int}>
     */
    public function kategorien(): array
    {
        $sql = 'SELECT k.id, k.`name`, k.sichtbarkeit, k.sichtbar_app, k.sortierung,
                (SELECT COUNT(*) FROM kbs_wissen_artikel a WHERE a.kategorie_id = k.id AND a.org_id = k.org_id' . ($this->istAdmin() ? '' : " AND a.status <> 'entwurf'") . ') AS anzahl
            FROM kbs_wissen_kategorien k WHERE k.org_id = ?' . ($this->istAdmin() ? '' : " AND k.sichtbarkeit IN ('alle', 'app')");
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->orgId]);
        $zeilen = array_map(fn($z) => ['id' => (int)$z['id'], 'name' => (string)Tresor::auf($z['name']), 'sichtbarkeit' => (string)$z['sichtbarkeit'],
            'sichtbar_app' => $z['sichtbar_app'] === null ? null : (string)$z['sichtbar_app'],
            'sortierung' => (int)$z['sortierung'], 'anzahl' => (int)$z['anzahl']],
            array_filter($stmt->fetchAll(), fn($z) => $this->kategorieSichtbar((string)$z['sichtbarkeit'], $z['sichtbar_app'] === null ? null : (string)$z['sichtbar_app'])));
        $zeilen = Tresor::sortieren($zeilen, fn($z) => $z['name']);
        usort($zeilen, fn($x, $y) => $x['sortierung'] <=> $y['sortierung']); // stabil: innerhalb gleicher Sortierung nach Name
        return $zeilen;
    }

    /**
     * Die einzige Stelle, die bestimmt, welche Kategorien dieser Benutzer sehen darf (Artikelsuche und Abschnittssuche stützen sich darauf).
     * @return array<int,string> Kategorie-ID => Name
     */
    public function sichtbareKategorien(): array
    {
        $aus = [];
        foreach ($this->kategorien() as $k) {
            $aus[$k['id']] = $k['name'];
        }
        return $aus;
    }

    /** Sichtbare Kategorie oder null. */
    private function kategorie(int $id): ?array
    {
        foreach ($this->kategorien() as $k) {
            if ($k['id'] === $id) {
                return $k;
            }
        }
        return null;
    }

    public function kategorieSpeichern(?int $id, string $name, string $sichtbarkeit, ?string $app = null): int
    {
        $this->adminPflicht();
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new EingabeFehler('Bitte gib einen Namen für die Kategorie an (höchstens ' . self::MAX_NAME . ' Zeichen).');
        }
        if (!in_array($sichtbarkeit, ['alle', 'admin', 'app'], true)) {
            throw new EingabeFehler('Die Sichtbarkeit ist ungültig.');
        }
        if ($sichtbarkeit === 'app') {
            $app = trim((string)$app);
            $org = (new Organisationen($this->pdo))->nachId($this->orgId);
            if ($app === '' || $app === 'wissen' || !isset(Apps::SCHALTBAR[$app]) || $org === null || !Apps::an($org, $app)) {
                throw new EingabeFehler('Bitte wähle eine freigeschaltete App aus, deren Nutzer die Kategorie sehen dürfen.');
            }
        } else {
            $app = null;
        }
        $name = Tresor::zu($this->orgId, preg_replace('/^kbs1:/', 'kbs1 :', $name) ?? $name);
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO kbs_wissen_kategorien (org_id, `name`, sichtbarkeit, sichtbar_app, sortierung, angelegt_am) VALUES (?, ?, ?, ?, 0, NOW())')
                ->execute([$this->orgId, $name, $sichtbarkeit, $app]);
            return (int)$this->pdo->lastInsertId();
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_wissen_kategorien WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        if ((int)$stmt->fetchColumn() !== 1) {
            throw new EingabeFehler('Die Kategorie wurde nicht gefunden.');
        }
        $this->pdo->prepare('UPDATE kbs_wissen_kategorien SET `name` = ?, sichtbarkeit = ?, sichtbar_app = ? WHERE id = ? AND org_id = ?')->execute([$name, $sichtbarkeit, $app, $id, $this->orgId]);
        return $id;
    }

    public function kategorieLoeschen(int $id): void
    {
        $this->adminPflicht();
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_wissen_artikel WHERE kategorie_id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new EingabeFehler('Die Kategorie enthält noch Artikel und lässt sich nicht löschen.');
        }
        $this->pdo->prepare('DELETE FROM kbs_wissen_kategorien WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------------------------------------------------------------- Laden (mit Sichtbarkeitsprüfung)

    /** Roher Artikel der Organisation, wenn der Benutzer ihn sehen darf, sonst Fehler. */
    private function artikelLaden(int $id, bool $sperren = false): array
    {
        $stmt = $this->pdo->prepare('SELECT a.*, k.sichtbarkeit AS kat_sichtbarkeit, k.sichtbar_app AS kat_sichtbar_app, k.`name` AS kat_name FROM kbs_wissen_artikel a
            JOIN kbs_wissen_kategorien k ON k.id = a.kategorie_id AND k.org_id = a.org_id WHERE a.id = ? AND a.org_id = ?' . ($sperren ? ' FOR UPDATE' : ''));
        $stmt->execute([$id, $this->orgId]);
        $a = $stmt->fetch();
        if (!$a) {
            throw new EingabeFehler(self::KEIN_ARTIKEL);
        }
        if (!$this->istAdmin()) {
            if (!$this->kategorieSichtbar((string)$a['kat_sichtbarkeit'], $a['kat_sichtbar_app'] === null ? null : (string)$a['kat_sichtbar_app'])
                || ($a['status'] === 'entwurf' && (int)$a['autor_id'] !== $this->benutzerId)) {
                throw new EingabeFehler(self::KEIN_ARTIKEL);
            }
        }
        return $a;
    }

    /** Fassung (entschlüsselt) samt Artikel; Fassungen anderer Autoren sind nur sichtbar, wenn sie veröffentlicht oder ersetzt sind. @return array{0:array,1:array} */
    private function fassungLaden(int $fassungId, bool $sperren = false): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_wissen_fassungen WHERE id = ? AND org_id = ?' . ($sperren ? ' FOR UPDATE' : ''));
        $stmt->execute([$fassungId, $this->orgId]);
        $f = $stmt->fetch();
        if (!$f) {
            throw new EingabeFehler(self::KEIN_ARTIKEL);
        }
        $artikel = $this->artikelLaden((int)$f['artikel_id'], $sperren);
        if (!$this->istAdmin() && !in_array($f['zustand'], ['veroeffentlicht', 'ersetzt'], true) && (int)$f['autor_id'] !== $this->benutzerId) {
            throw new EingabeFehler(self::KEIN_ARTIKEL);
        }
        return [self::fassungAusZeile($f), $artikel];
    }

    private static function fassungAusZeile(array $f): array
    {
        $f = self::klar($f, self::FASSUNG_SPALTEN);
        foreach (['id', 'artikel_id', 'nummer', 'stand'] as $s) {
            $f[$s] = (int)$f[$s];
        }
        foreach (['autor_id', 'veroeffentlicht_von'] as $s) {
            $f[$s] = $f[$s] === null ? null : (int)$f[$s];
        }
        return $f;
    }

    private function autorOderAdmin(array $fassung): void
    {
        if (!$this->istAdmin() && $fassung['autor_id'] !== $this->benutzerId) {
            throw new EingabeFehler(self::KEINE_BERECHTIGUNG);
        }
    }

    // ---------------------------------------------------------------- Lesen

    /**
     * Artikel mit Kategorie, veröffentlichter Fassung und – für Administratoren und den Autor – der offenen Fassung.
     * @return array<string, mixed>
     */
    public function artikel(int $id): array
    {
        $a = $this->artikelLaden($id);
        $veroeffentlicht = $a['veroeffentlichte_fassung_id'] !== null ? $this->fassungRoh((int)$a['veroeffentlichte_fassung_id']) : null;
        $offen = $a['offene_fassung_id'] !== null ? $this->fassungRoh((int)$a['offene_fassung_id']) : null;
        if ($offen !== null && !$this->istAdmin() && $offen['autor_id'] !== $this->benutzerId) {
            $offen = null;
        }
        return [
            'id' => (int)$a['id'], 'nummer' => (int)$a['nummer'], 'nummer_text' => self::nummerText((int)$a['nummer']),
            'kategorie_id' => (int)$a['kategorie_id'], 'kategorie' => (string)Tresor::auf($a['kat_name']), 'sichtbarkeit' => (string)$a['kat_sichtbarkeit'],
            'status' => (string)$a['status'], 'autor_id' => $a['autor_id'] === null ? null : (int)$a['autor_id'],
            'pruefer_id' => $a['pruefer_id'] === null ? null : (int)$a['pruefer_id'], 'pruef_monate' => (int)$a['pruef_monate'],
            'naechste_pruefung' => $a['naechste_pruefung'], 'angelegt_am' => $a['angelegt_am'], 'geaendert_am' => $a['geaendert_am'],
            'veroeffentlichte_fassung' => $veroeffentlicht, 'offene_fassung' => $offen,
        ];
    }

    public static function nummerText(int $nummer): string
    {
        return sprintf('W-%04d', $nummer);
    }

    private function fassungRoh(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_wissen_fassungen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $f = $stmt->fetch();
        return $f ? self::fassungAusZeile($f) : null;
    }

    /** Eine sichtbare Fassung samt Name des Autors. */
    public function fassung(int $id): array
    {
        [$f] = $this->fassungLaden($id);
        $f['autor_name'] = $this->benutzerName($f['autor_id']);
        return $f;
    }

    /** Alle für den Benutzer sichtbaren Fassungen eines Artikels, neueste zuerst. */
    public function fassungen(int $artikelId): array
    {
        $this->artikelLaden($artikelId);
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_wissen_fassungen WHERE artikel_id = ? AND org_id = ? ORDER BY nummer DESC');
        $stmt->execute([$artikelId, $this->orgId]);
        $aus = [];
        foreach ($stmt->fetchAll() as $z) {
            $f = self::fassungAusZeile($z);
            if ($this->istAdmin() || in_array($f['zustand'], ['veroeffentlicht', 'ersetzt'], true) || $f['autor_id'] === $this->benutzerId) {
                $f['autor_name'] = $this->benutzerName($f['autor_id']);
                $aus[] = $f;
            }
        }
        return $aus;
    }

    private function benutzerName(?int $id): string
    {
        if ($id === null) {
            return '';
        }
        $stmt = $this->pdo->prepare('SELECT `name` FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $n = $stmt->fetchColumn();
        return $n === false ? '' : (string)Tresor::auf($n);
    }

    /** Protokoll eines Artikels (nur Administratoren). @return list<array{aktion:string, zeit:string, benutzer_name:string, details:array}> */
    public function protokoll(int $artikelId): array
    {
        $this->adminPflicht();
        $a = $this->artikelLaden($artikelId);
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_wissen_protokoll WHERE org_id = ? AND artikel_nummer = ? ORDER BY id');
        $stmt->execute([$this->orgId, (int)$a['nummer']]);
        return array_map(fn($z) => ['aktion' => (string)$z['aktion'], 'zeit' => (string)$z['zeit'],
            'benutzer_name' => $this->benutzerName($z['benutzer_id'] === null ? null : (int)$z['benutzer_id']),
            'details' => $z['details'] === null ? [] : (json_decode((string)$z['details'], true) ?: [])], $stmt->fetchAll());
    }

    // ---------------------------------------------------------------- Anlegen und Bearbeiten

    public function artikelAnlegen(int $kategorieId, string $titel, string $text, string $schlagwoerter, string $notiz = ''): int
    {
        if ($this->kategorie($kategorieId) === null) {
            throw new EingabeFehler('Die Kategorie wurde nicht gefunden.');
        }
        [$titel, $text, $schlagwoerter, $notiz] = self::inhaltPruefen($titel, $text, $schlagwoerter, $notiz);
        return $this->inTransaktion(function () use ($kategorieId, $titel, $text, $schlagwoerter, $notiz): int {
            // Nummern werden nie wieder vergeben: auch die gelöschter oder verworfener Artikel (stehen im Protokoll) zählen mit
            $stmt = $this->pdo->prepare('SELECT GREATEST(COALESCE(MAX(nummer), 0), COALESCE((SELECT MAX(artikel_nummer) FROM kbs_wissen_protokoll WHERE org_id = ?), 0))
                FROM kbs_wissen_artikel WHERE org_id = ? FOR UPDATE');
            $stmt->execute([$this->orgId, $this->orgId]);
            $nummer = (int)$stmt->fetchColumn() + 1;
            $this->pdo->prepare("INSERT INTO kbs_wissen_artikel (org_id, nummer, kategorie_id, status, autor_id, pruef_monate, angelegt_am, geaendert_am)
                VALUES (?, ?, ?, 'entwurf', ?, 0, NOW(), NOW())")->execute([$this->orgId, $nummer, $kategorieId, $this->benutzerId]);
            $artikelId = (int)$this->pdo->lastInsertId();
            $fassungId = $this->fassungAnlegen($artikelId, 1, $titel, $text, $schlagwoerter, $notiz);
            $this->pdo->prepare('UPDATE kbs_wissen_artikel SET offene_fassung_id = ? WHERE id = ? AND org_id = ?')->execute([$fassungId, $artikelId, $this->orgId]);
            $this->textIndizieren($fassungId, $titel, $schlagwoerter, $text);
            $this->protokollieren($nummer, 'angelegt', ['fassung' => 1]);
            return $artikelId;
        });
    }

    private function fassungAnlegen(int $artikelId, int $nummer, string $titel, string $text, string $schlagwoerter, string $notiz): int
    {
        $w = Tresor::werteZu($this->orgId, 'kbs_wissen_fassungen', ['titel' => $titel, 'text' => $text, 'schlagwoerter' => $schlagwoerter, 'notiz' => $notiz]);
        $this->pdo->prepare("INSERT INTO kbs_wissen_fassungen (org_id, artikel_id, nummer, zustand, `titel`, `text`, `schlagwoerter`, `notiz`, stand, autor_id, angelegt_am, geaendert_am)
            VALUES (?, ?, ?, 'entwurf', ?, ?, ?, ?, 1, ?, NOW(), NOW())")
            ->execute([$this->orgId, $artikelId, $nummer, $w['titel'], $w['text'], $w['schlagwoerter'], $w['notiz'], $this->benutzerId]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Index von Titel, Schlagwörtern und Text sowie die Verweise einer Fassung neu aufbauen. */
    private function textIndizieren(int $fassungId, string $titel, string $schlagwoerter, string $text): void
    {
        $this->index()->aufbauenText($fassungId, ['titel' => $titel, 'schlagwoerter' => $schlagwoerter, 'text' => $text]);
        $this->pdo->prepare('DELETE FROM kbs_wissen_verweise WHERE fassung_id = ? AND org_id = ?')->execute([$fassungId, $this->orgId]);
        $nummern = Markdown::artikelVerweise($text);
        if ($nummern === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($nummern), '?'));
        $stmt = $this->pdo->prepare("SELECT id FROM kbs_wissen_artikel WHERE org_id = ? AND nummer IN ($in)");
        $stmt->execute([$this->orgId, ...$nummern]);
        $ein = $this->pdo->prepare('INSERT IGNORE INTO kbs_wissen_verweise (org_id, fassung_id, ziel_artikel_id) VALUES (?, ?, ?)');
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ziel) {
            $ein->execute([$this->orgId, $fassungId, (int)$ziel]);
        }
    }

    /** Beginnt eine neue Fassung als Entwurf (Vorlage: die veröffentlichte oder eine gewählte sichtbare Fassung). */
    public function neueFassung(int $artikelId, ?int $vorlageFassungId = null): int
    {
        return $this->fassungBeginnen($artikelId, $vorlageFassungId, false);
    }

    /** Stellt eine ältere Fassung als neuen Entwurf wieder her (Administrator; auch aus „überholt“). Der Administrator veröffentlicht ihn danach. */
    public function wiederherstellen(int $artikelId, int $fassungId): int
    {
        $this->artikelLaden($artikelId);
        $this->adminPflicht();
        return $this->fassungBeginnen($artikelId, $fassungId, true);
    }

    private function fassungBeginnen(int $artikelId, ?int $vorlageFassungId, bool $auchUeberholt): int
    {
        return $this->inTransaktion(function () use ($artikelId, $vorlageFassungId, $auchUeberholt): int {
            $a = $this->artikelLaden($artikelId, true);
            if ($a['status'] !== 'veroeffentlicht' && !($auchUeberholt && $a['status'] === 'ueberholt')) {
                throw new EingabeFehler('Zu diesem Artikel kann keine neue Fassung begonnen werden.');
            }
            if ($a['offene_fassung_id'] !== null) {
                throw new EingabeFehler('Zu diesem Artikel gibt es schon einen offenen Entwurf.');
            }
            $vorlageId = $vorlageFassungId ?? (int)$a['veroeffentlichte_fassung_id'];
            [$vorlage] = $this->fassungLaden($vorlageId);
            if ($vorlage['artikel_id'] !== $artikelId || !in_array($vorlage['zustand'], ['veroeffentlicht', 'ersetzt'], true)) {
                throw new EingabeFehler('Diese Fassung lässt sich nicht als Vorlage verwenden.');
            }
            $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(nummer), 0) FROM kbs_wissen_fassungen WHERE artikel_id = ? AND org_id = ?');
            $stmt->execute([$artikelId, $this->orgId]);
            $nummer = (int)$stmt->fetchColumn() + 1;
            $neu = $this->fassungAnlegen($artikelId, $nummer, $vorlage['titel'], $vorlage['text'], (string)$vorlage['schlagwoerter'], '');
            $this->anhaengeKopieren($vorlage['id'], $neu);
            $this->pdo->prepare('UPDATE kbs_wissen_artikel SET offene_fassung_id = ?, geaendert_am = NOW() WHERE id = ? AND org_id = ?')->execute([$neu, $artikelId, $this->orgId]);
            $this->textIndizieren($neu, $vorlage['titel'], (string)$vorlage['schlagwoerter'], $vorlage['text']);
            $this->protokollieren((int)$a['nummer'], 'neue_fassung', ['fassung' => $nummer, 'vorlage' => $vorlage['nummer']]);
            return $neu;
        });
    }

    /** Übernimmt die Anhänge (und deren Index) einer Fassung in eine andere; die Archiv-Dateien bleiben dieselben. */
    private function anhaengeKopieren(int $von, int $nach): void
    {
        $this->pdo->prepare('INSERT INTO kbs_wissen_anhaenge (org_id, fassung_id, archiv_id, reihenfolge)
            SELECT org_id, ?, archiv_id, reihenfolge FROM kbs_wissen_anhaenge WHERE fassung_id = ? AND org_id = ?')->execute([$nach, $von, $this->orgId]);
        $this->pdo->prepare("INSERT INTO kbs_wissen_index (org_id, fassung_id, herkunft, anhang_id, token, gewicht)
            SELECT org_id, ?, herkunft, anhang_id, token, gewicht FROM kbs_wissen_index WHERE fassung_id = ? AND org_id = ? AND herkunft = 'anhang'")->execute([$nach, $von, $this->orgId]);
    }

    /** Speichert den Entwurf; $stand ist der Stand beim Laden (sonst „inzwischen geändert“). Eine vorgelegte Fassung wird wieder zum Entwurf. */
    public function entwurfSpeichern(int $fassungId, string $titel, string $text, string $schlagwoerter, string $notiz, string $stand): void
    {
        [$titel, $text, $schlagwoerter, $notiz] = self::inhaltPruefen($titel, $text, $schlagwoerter, $notiz);
        $this->inTransaktion(function () use ($fassungId, $titel, $text, $schlagwoerter, $notiz, $stand): void {
            [$f, $a] = $this->fassungLaden($fassungId, true);
            $this->autorOderAdmin($f);
            if (!in_array($f['zustand'], ['entwurf', 'vorgelegt'], true)) {
                throw new EingabeFehler('Diese Fassung lässt sich nicht mehr bearbeiten.');
            }
            if ((string)$f['stand'] !== trim($stand)) {
                throw new EingabeFehler('Der Entwurf wurde inzwischen geändert. Bitte lade die Seite neu und übernimm deine Änderungen.');
            }
            $w = Tresor::werteZu($this->orgId, 'kbs_wissen_fassungen', ['titel' => $titel, 'text' => $text, 'schlagwoerter' => $schlagwoerter, 'notiz' => $notiz]);
            $this->pdo->prepare("UPDATE kbs_wissen_fassungen SET `titel` = ?, `text` = ?, `schlagwoerter` = ?, `notiz` = ?, stand = stand + 1, zustand = 'entwurf', geaendert_am = NOW()
                WHERE id = ? AND org_id = ?")->execute([$w['titel'], $w['text'], $w['schlagwoerter'], $w['notiz'], $fassungId, $this->orgId]);
            $this->pdo->prepare('UPDATE kbs_wissen_artikel SET geaendert_am = NOW() WHERE id = ? AND org_id = ?')->execute([(int)$a['id'], $this->orgId]);
            $this->textIndizieren($fassungId, $titel, $schlagwoerter, $text);
        });
    }

    // ---------------------------------------------------------------- Freigabe

    public function vorlegen(int $fassungId): void
    {
        $this->inTransaktion(function () use ($fassungId): void {
            [$f, $a] = $this->fassungLaden($fassungId, true);
            $this->autorOderAdmin($f);
            if ($f['zustand'] !== 'entwurf') {
                throw new EingabeFehler('Nur ein Entwurf lässt sich zur Freigabe vorlegen.');
            }
            $this->pdo->prepare("UPDATE kbs_wissen_fassungen SET zustand = 'vorgelegt', rueckgabegrund = NULL, geaendert_am = NOW() WHERE id = ? AND org_id = ?")->execute([$fassungId, $this->orgId]);
            $this->protokollieren((int)$a['nummer'], 'vorgelegt', ['fassung' => $f['nummer']]);
        });
    }

    public function zurueckgeben(int $fassungId, string $grund): void
    {
        $this->inTransaktion(function () use ($fassungId, $grund): void {
            [$f, $a] = $this->fassungLaden($fassungId, true);
            $this->adminPflicht();
            $grund = trim($grund);
            if ($grund === '' || mb_strlen($grund) > self::MAX_NOTIZ) {
                throw new EingabeFehler('Bitte gib einen Grund für die Rückgabe an (höchstens ' . self::MAX_NOTIZ . ' Zeichen).');
            }
            if ($f['zustand'] !== 'vorgelegt') {
                throw new EingabeFehler('Nur vorgelegte Entwürfe lassen sich zurückgeben.');
            }
            $this->pdo->prepare("UPDATE kbs_wissen_fassungen SET zustand = 'entwurf', rueckgabegrund = ?, stand = stand + 1, geaendert_am = NOW() WHERE id = ? AND org_id = ?")
                ->execute([Tresor::zu($this->orgId, preg_replace('/^kbs1:/', 'kbs1 :', $grund) ?? $grund), $fassungId, $this->orgId]);
            $this->protokollieren((int)$a['nummer'], 'zurueckgegeben', ['fassung' => $f['nummer']]);
        });
    }

    /** Verwirft einen Entwurf; war es die erste Fassung eines nie veröffentlichten Artikels, verschwindet der Artikel. */
    public function verwerfen(int $fassungId): void
    {
        $archivIds = $this->inTransaktion(function () use ($fassungId): array {
            [$f, $a] = $this->fassungLaden($fassungId, true);
            $this->autorOderAdmin($f);
            if (!in_array($f['zustand'], ['entwurf', 'vorgelegt'], true)) {
                throw new EingabeFehler('Nur Entwürfe lassen sich verwerfen.');
            }
            $this->pdo->prepare("UPDATE kbs_wissen_fassungen SET zustand = 'verworfen', geaendert_am = NOW() WHERE id = ? AND org_id = ?")->execute([$fassungId, $this->orgId]);
            $this->pdo->prepare('UPDATE kbs_wissen_artikel SET offene_fassung_id = NULL, geaendert_am = NOW() WHERE id = ? AND org_id = ?')->execute([(int)$a['id'], $this->orgId]);
            $this->index()->entfernen($fassungId);
            $this->pdo->prepare('DELETE FROM kbs_wissen_verweise WHERE fassung_id = ? AND org_id = ?')->execute([$fassungId, $this->orgId]);
            $this->protokollieren((int)$a['nummer'], 'verworfen', ['fassung' => $f['nummer']]);
            if ($a['veroeffentlichte_fassung_id'] === null) {
                $ids = $this->archivIdsDesArtikels((int)$a['id']);
                $this->artikelEntfernen((int)$a['id']);
                return $ids;
            }
            return [];
        });
        $this->archivEntfernen($archivIds, 'Wissensartikel verworfen');
    }

    /** @return list<int> Archiv-IDs aller Anhänge aller Fassungen eines Artikels */
    private function archivIdsDesArtikels(int $artikelId): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT an.archiv_id FROM kbs_wissen_anhaenge an JOIN kbs_wissen_fassungen f ON f.id = an.fassung_id AND f.org_id = an.org_id
            WHERE f.artikel_id = ? AND an.org_id = ?');
        $stmt->execute([$artikelId, $this->orgId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Vernichtet Archiv-Dateien; was schon in der Archiv-App vernichtet wurde, ist erledigt und bricht nichts ab. */
    private function archivEntfernen(array $archivIds, string $begruendung): void
    {
        $archiv = $archivIds === [] ? null : Archiv::fuerWissen($this->pdo, $this->orgId, $this->benutzerId);
        foreach ($archivIds as $id) {
            try {
                $archiv?->vernichten((int)$id, $begruendung);
            } catch (EingabeFehler $e) {
                if (!str_contains($e->getMessage(), 'bereits vernichtet')) {
                    throw $e;
                }
            }
        }
    }

    /** Entfernt einen Artikel mit allen Fassungen, Verweisen und Indexzeilen (die Protokollzeilen bleiben mit der Nummer). */
    private function artikelEntfernen(int $artikelId): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM kbs_wissen_fassungen WHERE artikel_id = ? AND org_id = ?');
        $stmt->execute([$artikelId, $this->orgId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $fid) {
            foreach (['kbs_wissen_index', 'kbs_wissen_verweise', 'kbs_wissen_anhaenge'] as $tabelle) {
                $this->pdo->prepare("DELETE FROM $tabelle WHERE fassung_id = ? AND org_id = ?")->execute([(int)$fid, $this->orgId]);
            }
            $this->dokumente()->artikelEntfernen((int)$fid);
        }
        $this->pdo->prepare('DELETE FROM kbs_wissen_verweise WHERE ziel_artikel_id = ? AND org_id = ?')->execute([$artikelId, $this->orgId]);
        $this->pdo->prepare('DELETE FROM kbs_wissen_fassungen WHERE artikel_id = ? AND org_id = ?')->execute([$artikelId, $this->orgId]);
        $this->pdo->prepare('DELETE FROM kbs_wissen_artikel WHERE id = ? AND org_id = ?')->execute([$artikelId, $this->orgId]);
    }

    /** Veröffentlicht einen Entwurf (Administrator): die bisherige Fassung wird „ersetzt“, der Prüf-Rhythmus beginnt neu. */
    public function veroeffentlichen(int $fassungId): void
    {
        $this->inTransaktion(function () use ($fassungId): void {
            [$f, $a] = $this->fassungLaden($fassungId, true);
            $this->adminPflicht();
            if (!in_array($f['zustand'], ['entwurf', 'vorgelegt'], true)) {
                throw new EingabeFehler('Diese Fassung lässt sich nicht veröffentlichen.');
            }
            if ($a['veroeffentlichte_fassung_id'] !== null) {
                $alt = (int)$a['veroeffentlichte_fassung_id'];
                $this->pdo->prepare("UPDATE kbs_wissen_fassungen SET zustand = 'ersetzt' WHERE id = ? AND org_id = ?")->execute([$alt, $this->orgId]);
                $this->index()->entfernen($alt);
                $this->dokumente()->artikelEntfernen($alt);
                $this->pdo->prepare('DELETE FROM kbs_wissen_verweise WHERE fassung_id = ? AND org_id = ?')->execute([$alt, $this->orgId]);
            }
            $this->pdo->prepare("UPDATE kbs_wissen_fassungen SET zustand = 'veroeffentlicht', veroeffentlicht_am = NOW(), veroeffentlicht_von = ?, geaendert_am = NOW() WHERE id = ? AND org_id = ?")
                ->execute([$this->benutzerId, $fassungId, $this->orgId]);
            $monate = (int)$a['pruef_monate'];
            $this->pdo->prepare("UPDATE kbs_wissen_artikel SET status = 'veroeffentlicht', veroeffentlichte_fassung_id = ?, offene_fassung_id = NULL, naechste_pruefung = ?, geaendert_am = NOW()
                WHERE id = ? AND org_id = ?")->execute([$fassungId, $monate > 0 ? date('Y-m-d', strtotime("+$monate months")) : null, (int)$a['id'], $this->orgId]);
            $this->textIndizieren($fassungId, $f['titel'], (string)$f['schlagwoerter'], $f['text']);
            $this->dokumente()->artikelAufbauen($fassungId, (string)$f['titel'], (string)$f['text'], $this->anhangTexte($fassungId));
            $this->protokollieren((int)$a['nummer'], 'veroeffentlicht', ['fassung' => $f['nummer']]);
        });
    }

    // ---------------------------------------------------------------- Verwaltung (Administrator)

    /** Kategorie, Prüfer und Prüf-Rhythmus (Monate) eines Artikels ändern. */
    public function eigenschaften(int $artikelId, int $kategorieId, ?int $prueferId, int $rhythmus): void
    {
        $a = $this->artikelLaden($artikelId);
        $this->adminPflicht();
        if (!in_array($rhythmus, self::RHYTHMEN, true)) {
            throw new EingabeFehler('Der Prüf-Rhythmus ist ungültig.');
        }
        if ($this->kategorie($kategorieId) === null) {
            throw new EingabeFehler('Die Kategorie wurde nicht gefunden.');
        }
        if ($prueferId !== null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$prueferId, $this->orgId]);
            if ((int)$stmt->fetchColumn() !== 1) {
                throw new EingabeFehler('Der Prüfer wurde nicht gefunden.');
            }
        }
        $naechste = $rhythmus > 0 && $a['status'] === 'veroeffentlicht' ? date('Y-m-d', strtotime("+$rhythmus months")) : null;
        if ($rhythmus === (int)$a['pruef_monate'] && $a['naechste_pruefung'] !== null) {
            $naechste = $a['naechste_pruefung'];
        }
        $this->pdo->prepare('UPDATE kbs_wissen_artikel SET kategorie_id = ?, pruefer_id = ?, pruef_monate = ?, naechste_pruefung = ?, geaendert_am = NOW() WHERE id = ? AND org_id = ?')
            ->execute([$kategorieId, $prueferId, $rhythmus, $naechste, $artikelId, $this->orgId]);
        $this->protokollieren((int)$a['nummer'], 'eigenschaften', ['kategorie' => $kategorieId, 'pruefer' => $prueferId, 'rhythmus' => $rhythmus]);
    }

    /** Setzt einen veröffentlichten Artikel auf „überholt“: er bleibt in der Historie, wird aber nicht mehr gefunden. */
    public function ueberholtSetzen(int $artikelId): void
    {
        $this->inTransaktion(function () use ($artikelId): void {
            $a = $this->artikelLaden($artikelId, true);
            $this->adminPflicht();
            if ($a['status'] !== 'veroeffentlicht') {
                throw new EingabeFehler('Nur veröffentlichte Artikel lassen sich auf „überholt“ setzen.');
            }
            $this->pdo->prepare("UPDATE kbs_wissen_artikel SET status = 'ueberholt', naechste_pruefung = NULL, geaendert_am = NOW() WHERE id = ? AND org_id = ?")->execute([$artikelId, $this->orgId]);
            $this->protokollieren((int)$a['nummer'], 'ueberholt');
        });
    }

    /** Löscht einen Artikel mit allen Fassungen; die Anhänge werden im Archiv sofort vernichtet. */
    public function loeschen(int $artikelId): void
    {
        $a = $this->artikelLaden($artikelId);
        $this->adminPflicht();
        $this->archivEntfernen($this->archivIdsDesArtikels($artikelId), 'Wissensartikel ' . self::nummerText((int)$a['nummer']) . ' gelöscht');
        $this->inTransaktion(function () use ($artikelId, $a): void {
            $this->artikelEntfernen($artikelId);
            $this->protokollieren((int)$a['nummer'], 'geloescht');
        });
    }

    // ---------------------------------------------------------------- Anhänge (Dateien liegen im Archiv)

    public const MAX_ANHAENGE = 20;

    private function archiv(): Archiv
    {
        $a = Archiv::fuerWissen($this->pdo, $this->orgId, $this->benutzerId);
        if ($a === null) {
            throw new EingabeFehler('Das Archiv ist nicht verfügbar.');
        }
        return $a;
    }

    /** Hängt eine hochgeladene Datei (Eintrag aus $_FILES) an einen Entwurf; liefert die Anhang-ID (= Archiv-ID). */
    public function anhangHinzufuegen(int $fassungId, ?array $upload, bool $nurHochgeladen = true): int
    {
        [$inhalt, $name] = Archiv::uploadLesen($upload, $nurHochgeladen);
        return $this->anhangInhaltHinzufuegen($fassungId, $inhalt, $name);
    }

    /** Hängt eine Datei an einen Entwurf, legt sie im Archiv ab (Quelle „wissen“) und nimmt ihren Text in die Suche auf. */
    public function anhangInhaltHinzufuegen(int $fassungId, string $inhalt, string $name): int
    {
        [$f, $a] = $this->fassungLaden($fassungId);
        $this->autorOderAdmin($f);
        if (!in_array($f['zustand'], ['entwurf', 'vorgelegt'], true)) {
            throw new EingabeFehler('Anhänge lassen sich nur an einen Entwurf hängen.');
        }
        if (count($this->anhaenge($fassungId)) >= self::MAX_ANHAENGE) {
            throw new EingabeFehler('Pro Fassung sind höchstens ' . self::MAX_ANHAENGE . ' Anhänge möglich.');
        }
        $archiv = $this->archiv();
        $archivId = $archiv->ablegen($inhalt, $name, 'wissen', 'wissensunterlage', 'wissen_artikel', (int)$a['id']);
        try {
            $eintrag = $archiv->finden($archivId, true);
            $mime = (string)($eintrag['mime'] ?? '');
            $text = WissenText::auslesen($inhalt, $mime, $name);
            if ($text === null && $a['kat_sichtbarkeit'] === 'alle' && WissenKi::modus($this->pdo, $this->orgId) === 'automatisch') {
                $text = $this->kiLesen($inhalt, $mime, (int)$a['nummer'], $archivId);
            }
            $this->inTransaktion(function () use ($fassungId, $archivId, $text, $f, $a): void {
                [$aktuell] = $this->fassungLaden($fassungId, true);
                if (!in_array($aktuell['zustand'], ['entwurf', 'vorgelegt'], true)) { // inzwischen veröffentlicht oder verworfen
                    throw new EingabeFehler('Anhänge lassen sich nur an einen Entwurf hängen.');
                }
                $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(reihenfolge), 0) + 1 FROM kbs_wissen_anhaenge WHERE fassung_id = ? AND org_id = ?');
                $stmt->execute([$fassungId, $this->orgId]);
                $this->pdo->prepare('INSERT INTO kbs_wissen_anhaenge (org_id, fassung_id, archiv_id, reihenfolge) VALUES (?, ?, ?, ?)')
                    ->execute([$this->orgId, $fassungId, $archivId, (int)$stmt->fetchColumn()]);
                $this->index()->anhangAufbauen($fassungId, $archivId, $text ?? '');
                $this->entwurfBewegt($fassungId, (int)$a['id']);
                $this->protokollieren((int)$a['nummer'], 'anhang_hinzugefuegt', ['fassung' => $f['nummer'], 'archiv' => $archivId]);
            });
        } catch (Throwable $e) {
            try {
                $archiv->vernichten($archivId, 'Anhang konnte nicht übernommen werden');
            } catch (Throwable) {
            }
            throw $e;
        }
        return $archivId;
    }

    private ?KiModell $kiModell = null;

    /** Ersetzt den KI-Zugang der Organisation (Test-Transport). */
    public function kiModellSetzen(?KiModell $modell): void
    {
        $this->kiModell = $modell;
    }

    /** Lässt die KI den Text einer Datei lesen und vermerkt das im Protokoll (Datei und Modell, nie der Inhalt). Nur wenn die Erkennung möglich ist. */
    private function kiLesen(string $inhalt, string $mime, int $artikelNummer, int $archivId): ?string
    {
        $m = WissenKi::moeglich($this->pdo, $this->orgId);
        if (!$m['ok']) {
            return null;
        }
        $text = WissenKi::erkennen($this->pdo, $this->orgId, $inhalt, $mime, $this->kiModell);
        $this->protokollieren($artikelNummer, 'ki_erkennung', ['archiv' => $archivId, 'modell' => $m['modell'], 'ergebnis' => $text === null ? 'leer' : 'text']);
        return $text;
    }

    /**
     * Lässt die KI den Text eines Anhangs (Scan, Bild) lesen und nimmt ihn in die Suche auf (nur Entwurf; Modus „manuell“ oder
     * „automatisch“). Liefert false, wenn nichts erkannt wurde. Anhänge aus Kategorien „nur Administratoren“ gehen nie an die KI.
     */
    public function anhangErkennen(int $fassungId, int $archivId): bool
    {
        [$f, $a] = $this->fassungLaden($fassungId);
        $this->autorOderAdmin($f);
        if (!in_array($f['zustand'], ['entwurf', 'vorgelegt'], true)) {
            throw new EingabeFehler('Anhänge lassen sich nur in einem Entwurf erkennen.');
        }
        if (!in_array($archivId, array_column($this->anhaenge($fassungId), 'id'), true)) {
            throw new EingabeFehler('Der Anhang wurde nicht gefunden.');
        }
        if (WissenKi::modus($this->pdo, $this->orgId) === 'aus') {
            throw new EingabeFehler('Die KI-Texterkennung ist ausgeschaltet (Wissensdatenbank → Einstellungen).');
        }
        if ($a['kat_sichtbarkeit'] !== 'alle') {
            throw new EingabeFehler('Anhänge aus Kategorien „nur Administratoren“ gehen nie an die KI.');
        }
        $m = WissenKi::moeglich($this->pdo, $this->orgId);
        if (!$m['ok']) {
            throw new EingabeFehler($m['grund']);
        }
        $archiv = $this->archiv();
        $e = $archiv->finden($archivId, true);
        $inhalt = $e !== null ? $archiv->inhalt($e) : null;
        if ($inhalt === null) {
            throw new EingabeFehler('Der Anhang wurde nicht gefunden.');
        }
        $text = $this->kiLesen($inhalt, (string)$e['mime'], (int)$a['nummer'], $archivId);
        if ($text === null) {
            return false;
        }
        $this->index()->anhangAufbauen($fassungId, $archivId, $text);
        return true;
    }

    /** Nach einer Änderung am Entwurf: Zähler erhöhen, vorgelegte Fassung wird wieder Entwurf. */
    private function entwurfBewegt(int $fassungId, int $artikelId): void
    {
        $this->pdo->prepare("UPDATE kbs_wissen_fassungen SET stand = stand + 1, zustand = 'entwurf', geaendert_am = NOW() WHERE id = ? AND org_id = ?")->execute([$fassungId, $this->orgId]);
        $this->pdo->prepare('UPDATE kbs_wissen_artikel SET geaendert_am = NOW() WHERE id = ? AND org_id = ?')->execute([$artikelId, $this->orgId]);
    }

    /** Nimmt einen Anhang aus einer Entwurfsfassung; die Archiv-Datei wird sofort vernichtet, wenn keine Fassung mehr auf sie verweist. */
    public function anhangEntfernen(int $fassungId, int $archivId): void
    {
        $vernichten = $this->inTransaktion(function () use ($fassungId, $archivId): bool {
            [$f, $a] = $this->fassungLaden($fassungId, true);
            $this->autorOderAdmin($f);
            if (!in_array($f['zustand'], ['entwurf', 'vorgelegt'], true)) {
                throw new EingabeFehler('Anhänge lassen sich nur aus einem Entwurf entfernen.');
            }
            $stmt = $this->pdo->prepare('DELETE FROM kbs_wissen_anhaenge WHERE fassung_id = ? AND archiv_id = ? AND org_id = ?');
            $stmt->execute([$fassungId, $archivId, $this->orgId]);
            if ($stmt->rowCount() === 0) {
                throw new EingabeFehler('Der Anhang wurde nicht gefunden.');
            }
            $this->index()->anhangAufbauen($fassungId, $archivId, null);
            $this->entwurfBewegt($fassungId, (int)$a['id']);
            $this->protokollieren((int)$a['nummer'], 'anhang_entfernt', ['fassung' => $f['nummer'], 'archiv' => $archivId]);
            $rest = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_wissen_anhaenge WHERE archiv_id = ? AND org_id = ?');
            $rest->execute([$archivId, $this->orgId]);
            return (int)$rest->fetchColumn() === 0;
        });
        if ($vernichten) {
            $this->archivEntfernen([$archivId], 'Anhang aus der Wissensdatenbank entfernt');
        }
    }

    /** @return list<array{id:int, name:string, mime:string, groesse:int}> Anhänge einer sichtbaren Fassung (id = Archiv-ID) */
    public function anhaenge(int $fassungId): array
    {
        $this->fassungLaden($fassungId);
        $stmt = $this->pdo->prepare('SELECT k.id, k.dateiname, k.mime, k.groesse FROM kbs_wissen_anhaenge an
            JOIN kbs_archiv k ON k.id = an.archiv_id AND k.org_id = an.org_id WHERE an.fassung_id = ? AND an.org_id = ? ORDER BY an.reihenfolge, an.id');
        $stmt->execute([$fassungId, $this->orgId]);
        return array_map(fn($z) => ['id' => (int)$z['id'], 'name' => (string)Tresor::auf($z['dateiname']), 'mime' => (string)$z['mime'], 'groesse' => (int)$z['groesse']], $stmt->fetchAll());
    }

    /** Inhalt eines Anhangs, wenn der Benutzer mindestens eine Fassung sehen darf, an der er hängt. @return array{name:string, mime:string, inhalt:string} */
    public function anhangInhalt(int $archivId): array
    {
        $stmt = $this->pdo->prepare('SELECT fassung_id FROM kbs_wissen_anhaenge WHERE archiv_id = ? AND org_id = ?');
        $stmt->execute([$archivId, $this->orgId]);
        $sichtbar = false;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $fid) {
            try {
                $this->fassungLaden((int)$fid);
                $sichtbar = true;
                break;
            } catch (EingabeFehler) {
            }
        }
        $archiv = $this->archiv();
        $e = $sichtbar ? $archiv->finden($archivId, true) : null;
        $inhalt = $e !== null ? $archiv->inhalt($e) : null;
        if ($inhalt === null) {
            throw new EingabeFehler('Der Anhang wurde nicht gefunden.');
        }
        return ['name' => (string)$e['dateiname'], 'mime' => (string)$e['mime'], 'inhalt' => $inhalt];
    }

    // ---------------------------------------------------------------- Suche

    public const PRO_SEITE = 20;
    private const AUSZUG_LAENGE = 200;

    /**
     * Sucht in den für den Benutzer sichtbaren Artikeln. Ohne Begriff kommt die Liste nach Aktualität.
     * $filter: kategorie (id), schlagwort, zustaende (veroeffentlicht, ueberholt, entwurf; Standard nur veroeffentlicht).
     * Entwürfe sieht ein Mitglied nur als Autor, ein Administrator alle.
     * @return array{treffer:list<array<string,mixed>>, gesamt:int}
     */
    public function suchen(string $begriff, array $filter = [], int $seite = 1, string $sortierung = 'relevanz'): array
    {
        $begriff = trim($begriff);
        $zustaende = array_values(array_intersect((array)($filter['zustaende'] ?? ['veroeffentlicht']), ['veroeffentlicht', 'ueberholt', 'entwurf']));
        $zustaende = $zustaende === [] ? ['veroeffentlicht'] : $zustaende;
        $mitUeberholt = in_array('ueberholt', $zustaende, true);
        $mitEntwurf = in_array('entwurf', $zustaende, true);
        $sichtbar = $this->sichtbareKategorien();
        $kategorieFilter = isset($filter['kategorie']) && $filter['kategorie'] !== '' ? (int)$filter['kategorie'] : null;
        $schlagwort = Tresor::normal((string)($filter['schlagwort'] ?? ''));

        if ($begriff !== '') {
            $roh = $this->index()->suchen($begriff, $mitEntwurf ? ['veroeffentlicht', 'entwurf', 'vorgelegt'] : ['veroeffentlicht'], $this->istAdmin() ? null : $this->benutzerId);
        } else {
            $roh = $this->liste($mitEntwurf);
        }
        $roh = array_values(array_filter($roh, fn($t) => isset($sichtbar[$t['kategorie_id']])
            && ($kategorieFilter === null || $t['kategorie_id'] === $kategorieFilter)
            && ($mitUeberholt || $t['artikel_status'] !== 'ueberholt')));
        if ($roh === []) {
            return ['treffer' => [], 'gesamt' => 0];
        }

        // Kopfdaten (ohne den langen Text) für alle Kandidaten
        $fids = array_column($roh, 'fassung_id');
        $in = implode(',', array_map('intval', $fids));
        $stmt = $this->pdo->query("SELECT f.id, f.artikel_id, f.`titel`, f.`schlagwoerter`, a.nummer, a.geaendert_am FROM kbs_wissen_fassungen f
            JOIN kbs_wissen_artikel a ON a.id = f.artikel_id AND a.org_id = f.org_id WHERE f.org_id = " . $this->orgId . " AND f.id IN ($in)");
        $kopf = [];
        foreach ($stmt->fetchAll() as $z) {
            $kopf[(int)$z['id']] = ['titel' => (string)Tresor::auf($z['titel']), 'schlagwoerter' => (string)Tresor::auf($z['schlagwoerter']), 'nummer' => (int)$z['nummer'], 'geaendert' => (string)$z['geaendert_am']];
        }
        $treffer = [];
        foreach ($roh as $t) {
            $k = $kopf[$t['fassung_id']] ?? null;
            if ($k === null || ($schlagwort !== '' && !self::hatSchlagwort($k['schlagwoerter'], $schlagwort))) {
                continue;
            }
            $treffer[] = $t + $k;
        }
        if ($sortierung === 'neueste') {
            usort($treffer, fn($x, $y) => [$y['geaendert'], $y['fassung_id']] <=> [$x['geaendert'], $x['fassung_id']]);
        }
        $gesamt = count($treffer);
        $seite = max(1, $seite);
        $teil = array_slice($treffer, ($seite - 1) * self::PRO_SEITE, self::PRO_SEITE);

        // Text, Auszug und Anhangsnamen nur für die angezeigte Seite
        $aus = [];
        if ($teil !== []) {
            $in = implode(',', array_map(fn($t) => (int)$t['fassung_id'], $teil));
            $texte = [];
            foreach ($this->pdo->query("SELECT id, `text` FROM kbs_wissen_fassungen WHERE org_id = " . $this->orgId . " AND id IN ($in)")->fetchAll() as $z) {
                $texte[(int)$z['id']] = (string)Tresor::auf($z['text']);
            }
            $woerter = $begriff === '' ? [] : self::suchwoerter($begriff);
            foreach ($teil as $t) {
                $aus[] = [
                    'artikel_id' => $t['artikel_id'], 'fassung_id' => $t['fassung_id'], 'nummer' => $t['nummer'], 'nummer_text' => self::nummerText($t['nummer']),
                    'titel' => $t['titel'], 'kategorie_id' => $t['kategorie_id'], 'kategorie' => $sichtbar[$t['kategorie_id']], 'status' => $t['artikel_status'],
                    'punkte' => $t['punkte'], 'auszug' => self::auszug($texte[$t['fassung_id']] ?? '', $woerter),
                    'anhang_treffer' => $this->anhangNamen($t['fassung_id'], $t['anhang_ids']),
                ];
            }
        }
        return ['treffer' => $aus, 'gesamt' => $gesamt];
    }

    /** Alle Artikel (nach Aktualität), die angezeigt werden dürfen, im Format der Indexabfrage. */
    private function liste(bool $mitEntwurf): array
    {
        $stmt = $this->pdo->prepare('SELECT a.id AS artikel_id, a.kategorie_id, a.status, a.veroeffentlichte_fassung_id, a.offene_fassung_id, a.autor_id, a.geaendert_am
            FROM kbs_wissen_artikel a WHERE a.org_id = ? ORDER BY a.geaendert_am DESC, a.id DESC LIMIT 2000');
        $stmt->execute([$this->orgId]);
        $aus = [];
        foreach ($stmt->fetchAll() as $z) {
            $fassung = $z['veroeffentlichte_fassung_id'];
            if ($fassung === null && $mitEntwurf && $z['offene_fassung_id'] !== null && ($this->istAdmin() || (int)$z['autor_id'] === $this->benutzerId)) {
                $fassung = $z['offene_fassung_id'];
            }
            if ($fassung === null) {
                continue;
            }
            $aus[] = ['fassung_id' => (int)$fassung, 'artikel_id' => (int)$z['artikel_id'], 'kategorie_id' => (int)$z['kategorie_id'], 'artikel_status' => (string)$z['status'], 'punkte' => 0, 'anhang_ids' => []];
        }
        return $aus;
    }

    private static function hatSchlagwort(string $schlagwoerter, string $normal): bool
    {
        foreach (preg_split('/[,;\n]+/u', Tresor::normal($schlagwoerter), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $s) {
            if (trim($s) === $normal) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> Suchwörter (Kleinbuchstaben, ohne Füllwörter unter zwei Zeichen) für die Hervorhebung */
    private static function suchwoerter(string $begriff): array
    {
        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($begriff), -1, PREG_SPLIT_NO_EMPTY) ?: [], fn($w) => mb_strlen($w) >= 2));
    }

    /** Regulärer Ausdruck, der ein Suchwort auch in Umlaut-Schreibweise trifft (u ↔ ü, ss ↔ ß). */
    private static function wortMuster(string $wort): string
    {
        $wort = strtr(Tresor::normal($wort), []);
        $teile = [];
        for ($i = 0, $n = mb_strlen($wort); $i < $n; $i++) {
            $c = mb_substr($wort, $i, 1);
            if ($c === 's' && mb_substr($wort, $i, 2) === 'ss') {
                $teile[] = '(?:ss|ß)';
                $i++;
                continue;
            }
            $teile[] = match ($c) { 'a' => '[aäÄ]', 'o' => '[oöÖ]', 'u' => '[uüÜ]', default => preg_quote($c, '/') };
        }
        return implode('', $teile);
    }

    /** Auszug (höchstens 200 Zeichen) rund um das erste Suchwort; maskiert, dann Treffer in <mark>. */
    public static function auszug(string $text, array $woerter): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', preg_replace('/[#*_`]+|\[\[|\]\]|!?\[([^\]]*)\]\([^)]*\)/u', '$1 ', $text) ?? $text) ?? $text);
        $muster = $woerter === [] ? null : '/(?:' . implode('|', array_map([self::class, 'wortMuster'], $woerter)) . ')/iu';
        $start = 0;
        if ($muster !== null && preg_match($muster, $text, $m, PREG_OFFSET_CAPTURE)) {
            $start = max(0, mb_strlen(substr($text, 0, $m[0][1])) - 60);
        }
        $teil = mb_substr($text, $start, self::AUSZUG_LAENGE);
        $html = ($start > 0 ? '…' : '') . htmlspecialchars($teil, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ($start + self::AUSZUG_LAENGE < mb_strlen($text) ? '…' : '');
        if ($muster === null) {
            return $html;
        }
        // Treffer nur außerhalb von Entitäten (&amp; …) markieren
        $stuecke = preg_split('/(&(?:[a-z]+|#\d+);)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($stuecke as $i => $s) {
            if ($i % 2 === 0) {
                $stuecke[$i] = preg_replace($muster, '<mark>$0</mark>', $s) ?? $s;
            }
        }
        return implode('', $stuecke);
    }

    /** @param list<int> $archivIds @return list<string> Dateinamen der Anhänge der Fassung, die zu den Archiv-IDs gehören */
    private function anhangNamen(int $fassungId, array $archivIds): array
    {
        if ($archivIds === []) {
            return [];
        }
        return array_values(array_map(fn($a) => $a['name'], array_filter($this->anhaenge($fassungId), fn($a) => in_array($a['id'], $archivIds, true))));
    }

    // ---------------------------------------------------------------- Prüfung, Freigabeliste, Verweise

    /** Prüfung eines Artikels bestätigen (Prüfer des Artikels oder Administrator): der Rhythmus beginnt neu, keine neue Fassung. */
    public function pruefungBestaetigen(int $artikelId): void
    {
        $this->inTransaktion(function () use ($artikelId): void {
            $a = $this->artikelLaden($artikelId, true);
            if (!$this->istAdmin() && (int)$a['pruefer_id'] !== $this->benutzerId) {
                throw new EingabeFehler(self::KEINE_BERECHTIGUNG);
            }
            $monate = (int)$a['pruef_monate'];
            if ($monate <= 0 || $a['status'] !== 'veroeffentlicht') {
                throw new EingabeFehler('Für diesen Artikel ist kein Prüf-Rhythmus eingestellt.');
            }
            $this->pdo->prepare('UPDATE kbs_wissen_artikel SET naechste_pruefung = ? WHERE id = ? AND org_id = ?')
                ->execute([date('Y-m-d', strtotime("+$monate months")), $artikelId, $this->orgId]);
            $this->protokollieren((int)$a['nummer'], 'geprueft');
        });
    }

    private function faelligSql(): string
    {
        return "a.org_id = ? AND a.status = 'veroeffentlicht' AND a.pruef_monate > 0 AND a.naechste_pruefung IS NOT NULL AND a.naechste_pruefung <= CURDATE()"
            . ($this->istAdmin() ? '' : ' AND a.pruefer_id = ? AND k.id IN (' . implode(',', array_map('intval', array_keys($this->sichtbareKategorien())) ?: [0]) . ')');
    }

    /** @return array<int, mixed> */
    private function faelligParameter(): array
    {
        return $this->istAdmin() ? [$this->orgId] : [$this->orgId, $this->benutzerId];
    }

    /** Fällige Prüfungen: der Prüfer sieht seine, der Administrator alle. @return list<array<string,mixed>> */
    public function zuPruefen(): array
    {
        $stmt = $this->pdo->prepare('SELECT a.id, a.nummer, a.naechste_pruefung, a.pruefer_id, k.`name` AS kategorie, f.`titel` FROM kbs_wissen_artikel a
            JOIN kbs_wissen_kategorien k ON k.id = a.kategorie_id AND k.org_id = a.org_id
            LEFT JOIN kbs_wissen_fassungen f ON f.id = a.veroeffentlichte_fassung_id AND f.org_id = a.org_id
            WHERE ' . $this->faelligSql() . ' ORDER BY a.naechste_pruefung, a.id');
        $stmt->execute($this->faelligParameter());
        return array_map(fn($z) => ['artikel_id' => (int)$z['id'], 'nummer' => (int)$z['nummer'], 'nummer_text' => self::nummerText((int)$z['nummer']),
            'titel' => (string)Tresor::auf($z['titel']), 'kategorie' => (string)Tresor::auf($z['kategorie']), 'naechste_pruefung' => (string)$z['naechste_pruefung'],
            'pruefer_name' => $this->benutzerName($z['pruefer_id'] === null ? null : (int)$z['pruefer_id'])], $stmt->fetchAll());
    }

    /** Sichtbarer Artikel zu einer Nummer (für Verweise [[W-0012]] im Text) oder null. @return array{id:int, nummer_text:string, titel:string}|null */
    public function artikelNachNummer(int $nummer): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM kbs_wissen_artikel WHERE org_id = ? AND nummer = ?');
        $stmt->execute([$this->orgId, $nummer]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            return null;
        }
        try {
            $x = $this->artikel((int)$id);
        } catch (EingabeFehler) {
            return null;
        }
        $f = $x['veroeffentlichte_fassung'] ?? $x['offene_fassung'];
        return $f === null ? null : ['id' => $x['id'], 'nummer_text' => $x['nummer_text'], 'titel' => $f['titel']];
    }

    /** Zur Freigabe vorgelegte Entwürfe (nur Administratoren, sonst leer). @return list<array<string,mixed>> */
    public function zurFreigabe(): array
    {
        if (!$this->istAdmin()) {
            return [];
        }
        $stmt = $this->pdo->prepare("SELECT f.id AS fassung_id, f.artikel_id, f.nummer AS fassung_nummer, f.`titel`, f.autor_id, f.geaendert_am, a.nummer, a.veroeffentlichte_fassung_id
            FROM kbs_wissen_fassungen f JOIN kbs_wissen_artikel a ON a.id = f.artikel_id AND a.org_id = f.org_id
            WHERE f.org_id = ? AND f.zustand = 'vorgelegt' ORDER BY f.geaendert_am, f.id");
        $stmt->execute([$this->orgId]);
        return array_map(fn($z) => ['fassung_id' => (int)$z['fassung_id'], 'artikel_id' => (int)$z['artikel_id'], 'nummer_text' => self::nummerText((int)$z['nummer']),
            'titel' => (string)Tresor::auf($z['titel']), 'autor_name' => $this->benutzerName($z['autor_id'] === null ? null : (int)$z['autor_id']),
            'geaendert_am' => (string)$z['geaendert_am'], 'neu' => $z['veroeffentlichte_fassung_id'] === null], $stmt->fetchAll());
    }

    /** Zähler für die Seitenleiste. @return array{freigabe:int, pruefen:int} */
    public function zaehler(): array
    {
        $freigabe = 0;
        if ($this->istAdmin()) {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_wissen_fassungen WHERE org_id = ? AND zustand = 'vorgelegt'");
            $stmt->execute([$this->orgId]);
            $freigabe = (int)$stmt->fetchColumn();
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_wissen_artikel a JOIN kbs_wissen_kategorien k ON k.id = a.kategorie_id AND k.org_id = a.org_id WHERE ' . $this->faelligSql());
        $stmt->execute($this->faelligParameter());
        return ['freigabe' => $freigabe, 'pruefen' => (int)$stmt->fetchColumn()];
    }

    /**
     * Verweise ([[W-0012]]) der veröffentlichten Fassung auf andere Artikel („aus“) und anderer veröffentlichter Fassungen auf diesen („ein“);
     * nur Artikel, die der Benutzer sehen darf.
     * @return array{aus:list<array<string,mixed>>, ein:list<array<string,mixed>>}
     */
    public function verweise(int $artikelId): array
    {
        $a = $this->artikelLaden($artikelId);
        $aus = [];
        $ein = [];
        if ($a['veroeffentlichte_fassung_id'] !== null) {
            $stmt = $this->pdo->prepare('SELECT ziel_artikel_id FROM kbs_wissen_verweise WHERE fassung_id = ? AND org_id = ?');
            $stmt->execute([(int)$a['veroeffentlichte_fassung_id'], $this->orgId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ziel) {
                $aus[] = (int)$ziel;
            }
        }
        $stmt = $this->pdo->prepare('SELECT f.artikel_id FROM kbs_wissen_verweise v
            JOIN kbs_wissen_artikel q ON q.veroeffentlichte_fassung_id = v.fassung_id AND q.org_id = v.org_id
            JOIN kbs_wissen_fassungen f ON f.id = v.fassung_id AND f.org_id = v.org_id
            WHERE v.ziel_artikel_id = ? AND v.org_id = ? ORDER BY f.artikel_id');
        $stmt->execute([$artikelId, $this->orgId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $quelle) {
            $ein[] = (int)$quelle;
        }
        return ['aus' => $this->verweisZeilen($aus), 'ein' => $this->verweisZeilen($ein)];
    }

    /** @param list<int> $ids @return list<array<string,mixed>> */
    private function verweisZeilen(array $ids): array
    {
        $aus = [];
        foreach (array_unique($ids) as $id) {
            try {
                $x = $this->artikel($id);
            } catch (EingabeFehler) {
                continue;
            }
            $f = $x['veroeffentlichte_fassung'] ?? $x['offene_fassung'];
            if ($f === null) {
                continue;
            }
            $aus[] = ['artikel_id' => $x['id'], 'nummer_text' => $x['nummer_text'], 'titel' => $f['titel'], 'status' => $x['status']];
        }
        return $aus;
    }
}
