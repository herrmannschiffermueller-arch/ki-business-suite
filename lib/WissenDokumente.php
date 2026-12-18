<?php
declare(strict_types=1);

/**
 * Dokumentensuche der Wissensdatenbank: hochgeladene Dokumente (die Datei liegt im Archiv) werden in Abschnitte zerlegt, deren
 * Text verschlüsselt (Tresor) in kbs_wissen_abschnitte liegt. Durchsuchbar sind sie über gehashte Wörter in
 * kbs_wissen_abschnitt_index (dieselben Token und Hashes wie WissenIndex, je Organisation verschieden) – kein Klartext im Index.
 * Die Rechte (Mandant, Kategorie) prüft die Abfrage selbst vor jeder Ausgabe, nie erst bei der Anzeige.
 */
final class WissenDokumente
{
    /** Zielgröße eines Abschnitts in Zeichen: kürzer wird nur der Rest einer Seite oder eines Dokuments. */
    public const ABSCHNITT_MIN = 800;
    public const ABSCHNITT_MAX = 1200;
    /** Beginn des nächsten Abschnitts wiederholt höchstens so viele Zeichen vom Ende des vorigen. */
    public const UEBERLAPPUNG = 120;
    /** Mehr Abschnitte als diese nimmt ein Dokument nicht auf (2 MB Text ergeben etwa 2.000). */
    public const MAX_ABSCHNITTE = 2500;

    /** Standardgrenzen in MB (die Plattform-Verwaltung ändert sie für alle Organisationen): je Datei und Gesamtbelegung je Organisation. */
    public const STANDARD_MB_DATEI = 25;
    public const STANDARD_MB_ORG = 500;
    public const GRENZE_MB_DATEI = 100;
    public const GRENZE_MB_ORG = 100000;
    private const SCHLUESSEL_DATEI = 'wissen_max_mb_datei';
    private const SCHLUESSEL_ORG = 'wissen_max_mb_org';
    /** Ein Dokument im Zustand „wird gelesen“, das so lange nicht weiterkam, gilt als abgebrochen und wird neu gelesen. */
    private const ABBRUCH_SEKUNDEN = 120;
    private const KEINE_BERECHTIGUNG = 'Dafür hast du keine Berechtigung.';

    private ?bool $admin = null;
    private ?KiModell $kiModell = null;

    public function __construct(private PDO $pdo, private int $orgId, private int $benutzerId)
    {
    }

    // ---------------------------------------------------------------- Rechte, Grenzen, Hilfen

    public function istAdmin(): bool
    {
        if ($this->admin === null) {
            $stmt = $this->pdo->prepare('SELECT rolle FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$this->benutzerId, $this->orgId]);
            $this->admin = $stmt->fetchColumn() === 'admin';
        }
        return $this->admin;
    }

    private function adminPflicht(): void
    {
        if (!$this->istAdmin()) {
            throw new EingabeFehler(self::KEINE_BERECHTIGUNG);
        }
    }

    /**
     * Grenzen der Plattform in MB; ohne gespeicherten Wert gelten die Standardwerte.
     * @return array{datei:int, org:int}
     */
    public static function grenzen(PDO $pdo): array
    {
        $stmt = $pdo->prepare('SELECT schluessel, wert FROM kbs_plattform_einstellungen WHERE schluessel IN (?, ?)');
        $stmt->execute([self::SCHLUESSEL_DATEI, self::SCHLUESSEL_ORG]);
        $werte = array_column($stmt->fetchAll(), 'wert', 'schluessel');
        $zahl = static fn(mixed $w, int $standard, int $max): int => is_string($w) && ctype_digit($w) && (int)$w >= 1 && (int)$w <= $max ? (int)$w : $standard;
        return [
            'datei' => $zahl($werte[self::SCHLUESSEL_DATEI] ?? null, self::STANDARD_MB_DATEI, self::GRENZE_MB_DATEI),
            'org' => $zahl($werte[self::SCHLUESSEL_ORG] ?? null, self::STANDARD_MB_ORG, self::GRENZE_MB_ORG),
        ];
    }

    /** Speichert die Grenzen der Plattform (MB). Gilt sofort für alle Organisationen; bereits aufgenommene Dokumente bleiben. @throws EingabeFehler */
    public static function grenzenSpeichern(PDO $pdo, string $mbDatei, string $mbOrg): void
    {
        $mbDatei = trim($mbDatei);
        $mbOrg = trim($mbOrg);
        if (!ctype_digit($mbDatei) || (int)$mbDatei < 1 || (int)$mbDatei > self::GRENZE_MB_DATEI) {
            throw new EingabeFehler('Die Dateigröße muss eine ganze Zahl von 1 bis ' . self::GRENZE_MB_DATEI . ' MB sein.');
        }
        if (!ctype_digit($mbOrg) || (int)$mbOrg < 1 || (int)$mbOrg > self::GRENZE_MB_ORG) {
            throw new EingabeFehler('Der Platz je Organisation muss eine ganze Zahl von 1 bis ' . self::GRENZE_MB_ORG . ' MB sein.');
        }
        if ((int)$mbDatei > (int)$mbOrg) {
            throw new EingabeFehler('Eine Datei darf nicht größer sein als der gesamte Platz der Organisation.');
        }
        $stmt = $pdo->prepare('INSERT INTO kbs_plattform_einstellungen (schluessel, wert) VALUES (?, ?) ON DUPLICATE KEY UPDATE wert = VALUES(wert)');
        $stmt->execute([self::SCHLUESSEL_DATEI, (string)(int)$mbDatei]);
        $stmt->execute([self::SCHLUESSEL_ORG, (string)(int)$mbOrg]);
    }

    /** Größte erlaubte Datei in Bytes (Einstellung der Plattform). */
    public function limitDatei(): int
    {
        return self::grenzen($this->pdo)['datei'] * 1048576;
    }

    /** Gesamtplatz der Organisation für Dokumente in Bytes (Dateien, Abschnittstext und Index; Einstellung der Plattform). */
    public function limitOrg(): int
    {
        return self::grenzen($this->pdo)['org'] * 1048576;
    }

    /** Belegter Platz der Organisation in Bytes; $ohneDokument zählt ein Dokument nicht mit (beim Neulesen). */
    public function belegung(?int $ohneDokument = null): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(SUM(d.bytes + IF(d.eigene_datei = 1, COALESCE(a.groesse, 0), 0)), 0)
            FROM kbs_wissen_dokumente d LEFT JOIN kbs_archiv a ON a.id = d.archiv_id AND a.org_id = d.org_id
            WHERE d.org_id = ? AND d.id <> ?');
        $stmt->execute([$this->orgId, $ohneDokument ?? 0]);
        return (int)$stmt->fetchColumn();
    }

    /** Ersetzt den KI-Zugang der Organisation (Test-Transport). */
    public function kiModellSetzen(?KiModell $modell): void
    {
        $this->kiModell = $modell;
    }

    private function protokollieren(string $aktion, array $details = []): void
    {
        $this->pdo->prepare('INSERT INTO kbs_wissen_protokoll (org_id, artikel_nummer, benutzer_id, aktion, `details`, zeit) VALUES (?, NULL, ?, ?, ?, NOW())')
            ->execute([$this->orgId, $this->benutzerId, $aktion, $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE)]);
    }

    private function archiv(): Archiv
    {
        return Archiv::fuerWissen($this->pdo, $this->orgId, $this->benutzerId) ?? throw new EingabeFehler('Das Archiv ist nicht verfügbar.');
    }

    private function kategorieVorhanden(int $kategorieId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, sichtbarkeit FROM kbs_wissen_kategorien WHERE id = ? AND org_id = ?');
        $stmt->execute([$kategorieId, $this->orgId]);
        return $stmt->fetch() ?: throw new EingabeFehler('Die Kategorie wurde nicht gefunden.');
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

    // ---------------------------------------------------------------- Dokumente aufnehmen und entfernen (nur Administratoren)

    /** Nimmt eine hochgeladene Datei (Eintrag aus $_FILES) auf; sie liegt im Archiv und wartet auf das Lesen. Liefert die Dokument-ID. */
    public function hinzufuegen(int $kategorieId, ?array $upload, bool $nurHochgeladen = true): int
    {
        $this->adminPflicht();
        $this->kategorieVorhanden($kategorieId);
        [$inhalt, $name] = Archiv::uploadLesen($upload, $nurHochgeladen, $this->limitDatei());
        $this->groessePruefen(strlen($inhalt), $name);
        $archiv = $this->archiv();
        $archivId = $archiv->ablegen($inhalt, $name, 'wissen', 'wissensunterlage', null, null, null, null, [], $this->limitDatei());
        try {
            $id = $this->dokumentAnlegen($kategorieId, $archivId, true);
        } catch (Throwable $e) {
            try {
                $archiv->vernichten($archivId, 'Dokument konnte nicht aufgenommen werden');
            } catch (Throwable) {
            }
            throw $e;
        }
        $this->protokollieren('dokument_hinzugefuegt', ['dokument' => $id, 'archiv' => $archivId]);
        return $id;
    }

    /** Nimmt einen vorhandenen Archiveintrag auf (Verweis, keine Kopie). Personal-, Controlling- und Wissensdateien nimmt das nie auf. */
    public function ausArchiv(int $archivId, int $kategorieId): int
    {
        $this->adminPflicht();
        $this->kategorieVorhanden($kategorieId);
        $eintrag = $this->archiv()->finden($archivId, false);
        if ($eintrag === null || $eintrag['status'] !== 'aktiv') {
            throw new EingabeFehler('Der Archiveintrag wurde nicht gefunden.');
        }
        $this->groessePruefen((int)$eintrag['groesse'], (string)$eintrag['dateiname']);
        $id = $this->dokumentAnlegen($kategorieId, $archivId, false);
        $this->protokollieren('dokument_aus_archiv', ['dokument' => $id, 'archiv' => $archivId]);
        return $id;
    }

    /** Formate, aus denen sich Text lesen lässt (Bilder und Scans nur mit der KI-Texterkennung). */
    private const LESBAR_ENDUNGEN = ['pdf', 'txt', 'md', 'csv', 'docx', 'odt', 'xlsx'];

    /** Lässt sich der Archiveintrag in die Dokumentensuche aufnehmen (aktiv, lesbares Format, keine Personal-/Controlling-/Wissensdatei, noch nicht aufgenommen)? */
    public function aufnehmbar(array $eintrag): bool
    {
        if (!$this->istAdmin() || ($eintrag['status'] ?? '') !== 'aktiv' || in_array($eintrag['quelle'] ?? '', ['personal', 'controlling', 'wissen'], true)) {
            return false;
        }
        if (!in_array(strtolower(pathinfo((string)$eintrag['dateiname'], PATHINFO_EXTENSION)), self::LESBAR_ENDUNGEN, true) || (int)$eintrag['groesse'] > $this->limitDatei()) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_wissen_dokumente WHERE org_id = ? AND archiv_id = ?');
        $stmt->execute([$this->orgId, (int)$eintrag['id']]);
        return (int)$stmt->fetchColumn() === 0;
    }

    /**
     * Archiveinträge, die sich aufnehmen lassen, neueste zuerst (höchstens $max).
     * @return list<array{id:int, archivnummer:string, dateiname:string, groesse:int}>
     */
    public function archivKandidaten(int $max = 300): array
    {
        if (!$this->istAdmin()) {
            return [];
        }
        $stmt = $this->pdo->prepare("SELECT a.* FROM kbs_archiv a WHERE a.org_id = ? AND a.status = 'aktiv' AND a.quelle NOT IN ('personal', 'controlling', 'wissen')
            AND a.groesse <= ? AND NOT EXISTS (SELECT 1 FROM kbs_wissen_dokumente d WHERE d.org_id = a.org_id AND d.archiv_id = a.id) ORDER BY a.id DESC LIMIT " . max(1, $max));
        $stmt->execute([$this->orgId, $this->limitDatei()]);
        $aus = [];
        foreach ($stmt->fetchAll() as $e) {
            if ($this->aufnehmbar($e)) {
                $aus[] = ['id' => (int)$e['id'], 'archivnummer' => (string)$e['archivnummer'], 'dateiname' => (string)$e['dateiname'], 'groesse' => (int)$e['groesse']];
            }
        }
        return $aus;
    }

    private function groessePruefen(int $bytes, string $name): void
    {
        if ($bytes > $this->limitDatei()) {
            throw new EingabeFehler('„' . $name . '“ ist zu groß (höchstens ' . Archiv::groesseText($this->limitDatei()) . ').');
        }
        if ($this->belegung() + $bytes > $this->limitOrg()) {
            throw new EingabeFehler('Der Platz für Dokumente ist aufgebraucht (' . Archiv::groesseText($this->limitOrg()) . '). Bitte entferne nicht mehr benötigte Dokumente.');
        }
    }

    private function dokumentAnlegen(int $kategorieId, int $archivId, bool $eigeneDatei): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_wissen_dokumente WHERE org_id = ? AND archiv_id = ?');
        $stmt->execute([$this->orgId, $archivId]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new EingabeFehler('Diese Datei ist schon in der Dokumentensuche.');
        }
        $this->pdo->prepare("INSERT INTO kbs_wissen_dokumente (org_id, kategorie_id, archiv_id, eigene_datei, status, angelegt_am, angelegt_von) VALUES (?, ?, ?, ?, 'wartet', NOW(), ?)")
            ->execute([$this->orgId, $kategorieId, $archivId, $eigeneDatei ? 1 : 0, $this->benutzerId]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Ändert die Kategorie (den Bereich) eines Dokuments; Abschnitte und Index brauchen keine Änderung, die Kategorie wird bei jeder Suche geprüft. */
    public function kategorieAendern(int $id, int $kategorieId): void
    {
        $this->adminPflicht();
        $this->kategorieVorhanden($kategorieId);
        $stmt = $this->pdo->prepare('UPDATE kbs_wissen_dokumente SET kategorie_id = ? WHERE id = ? AND org_id = ?');
        $stmt->execute([$kategorieId, $id, $this->orgId]);
        if ($stmt->rowCount() === 0) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_wissen_dokumente WHERE id = ? AND org_id = ?');
            $stmt->execute([$id, $this->orgId]);
            if ((int)$stmt->fetchColumn() !== 1) {
                throw new EingabeFehler('Das Dokument wurde nicht gefunden.');
            }
            return;
        }
        $this->protokollieren('dokument_kategorie', ['dokument' => $id, 'kategorie' => $kategorieId]);
    }

    /** Entfernt ein Dokument samt Abschnitten und Index; eine eigens hochgeladene Datei wird im Archiv vernichtet, ein Verweis bleibt unberührt. */
    public function entfernen(int $id): void
    {
        $this->adminPflicht();
        $stmt = $this->pdo->prepare('SELECT archiv_id, eigene_datei FROM kbs_wissen_dokumente WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $d = $stmt->fetch() ?: throw new EingabeFehler('Das Dokument wurde nicht gefunden.');
        $this->inTransaktion(function () use ($id): void {
            $this->abschnitteLoeschen($id);
            $this->pdo->prepare('DELETE FROM kbs_wissen_dokumente WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
            $this->protokollieren('dokument_entfernt', ['dokument' => $id]);
        });
        if ((int)$d['eigene_datei'] === 1) {
            try {
                $this->archiv()->vernichten((int)$d['archiv_id'], 'Dokument aus der Dokumentensuche entfernt');
            } catch (EingabeFehler $e) {
                if (!str_contains($e->getMessage(), 'bereits vernichtet') && !str_contains($e->getMessage(), 'nicht gefunden')) {
                    throw $e;
                }
            }
        }
    }

    /** Setzt ein nicht lesbares Dokument zurück in die Warteschlange (etwa nach dem Einschalten der KI-Texterkennung). */
    public function neuLesen(int $id): void
    {
        $this->adminPflicht();
        $stmt = $this->pdo->prepare("UPDATE kbs_wissen_dokumente SET status = 'wartet', meldung = NULL WHERE id = ? AND org_id = ? AND status = 'fehler'");
        $stmt->execute([$id, $this->orgId]);
        if ($stmt->rowCount() === 0) {
            throw new EingabeFehler('Dieses Dokument lässt sich nicht erneut lesen.');
        }
        $this->protokollieren('dokument_neu_lesen', ['dokument' => $id]);
    }

    private function abschnitteLoeschen(int $dokumentId): void
    {
        $this->abschnitteLoeschenWo('dokument_id', $dokumentId);
    }

    /** @param 'dokument_id'|'fassung_id' $spalte */
    private function abschnitteLoeschenWo(string $spalte, int $id): void
    {
        $this->pdo->prepare("DELETE ix FROM kbs_wissen_abschnitt_index ix JOIN kbs_wissen_abschnitte a ON a.id = ix.abschnitt_id AND a.org_id = ix.org_id
            WHERE a.$spalte = ? AND a.org_id = ?")->execute([$id, $this->orgId]);
        $this->pdo->prepare("DELETE FROM kbs_wissen_abschnitte WHERE $spalte = ? AND org_id = ?")->execute([$id, $this->orgId]);
    }

    // ---------------------------------------------------------------- Abschnitte veröffentlichter Artikel

    /**
     * Schneidet die veröffentlichte Fassung eines Artikels (Titel und Text, dazu die Texte der Anhänge) in Abschnitte und ersetzt damit
     * die bisherigen der Fassung. Ruft die Wissensdatenbank beim Veröffentlichen auf; Verhalten und Index der Artikelsuche bleiben unberührt.
     * @param list<string> $anhangTexte ausgelesene Texte der Anhänge
     */
    public function artikelAufbauen(int $fassungId, string $titel, string $text, array $anhangTexte = []): void
    {
        $this->inTransaktion(function () use ($fassungId, $titel, $text, $anhangTexte): void {
            $this->abschnitteLoeschenWo('fassung_id', $fassungId);
            $einfuegen = $this->pdo->prepare("INSERT INTO kbs_wissen_abschnitte (org_id, quelle, fassung_id, nummer, seite, `text`) VALUES (?, 'artikel', ?, ?, NULL, ?)");
            $nummer = 0;
            foreach (array_merge([$titel . "\n\n" . $text], $anhangTexte) as $teil) {
                foreach (self::abschnitte($teil) as $a) {
                    $nummer++;
                    $einfuegen->execute([$this->orgId, $fassungId, $nummer, Tresor::zu($this->orgId, $a['text'])]);
                    $this->abschnittIndexieren((int)$this->pdo->lastInsertId(), $a['text']);
                }
            }
        });
    }

    /** Entfernt die Abschnitte einer Fassung (ersetzt, Artikel gelöscht). */
    public function artikelEntfernen(int $fassungId): void
    {
        $this->abschnitteLoeschenWo('fassung_id', $fassungId);
    }

    // ---------------------------------------------------------------- Suche über Abschnitte

    /**
     * Sucht Abschnitte, die mindestens eines der Wörter der Frage enthalten (ODER). Gesucht wird nur in Dokumenten und
     * veröffentlichten Artikeln aus Kategorien, die der Benutzer sehen darf – die Kategorieliste kommt ausschließlich aus
     * Wissen::sichtbareKategorien(), ist sie leer, gibt es keine Abfrage. Rang: Summe der besten Gewichte je Suchwort plus 3 je
     * getroffenem Wort. Der Text wird erst für die ausgewählten Treffer entschlüsselt.
     * @return list<array{abschnitt_id:int, quelle:string, dokument_id:?int, artikel_id:?int, fassung_id:?int, kategorie_id:int, titel:string, seite:?int, rang:int, text:string}>
     */
    public function abschnitteSuchen(string $frage, int $limit = 8): array
    {
        $gruppen = WissenIndex::suchgruppen($frage);
        $kategorien = array_keys((new Wissen($this->pdo, $this->orgId, $this->benutzerId))->sichtbareKategorien());
        if ($gruppen === [] || $kategorien === []) {
            return [];
        }
        $listen = [];
        foreach ($gruppen as $i => $tokens) {
            $listen[$i] = implode(',', array_map(fn($t) => "UNHEX('" . bin2hex(WissenIndex::hash($this->orgId, $t)) . "')", $tokens));
        }
        $alle = implode(',', array_unique(explode(',', implode(',', $listen))));
        $rang = implode(' + ', array_map(fn($l) => "(COALESCE(MAX(CASE WHEN ix.token IN ($l) THEN ix.gewicht END), 0) + 3 * (SUM(ix.token IN ($l)) > 0))", $listen));
        $kat = implode(',', array_map('intval', $kategorien));
        $sql = "SELECT ab.id, ab.quelle, ab.dokument_id, ab.fassung_id, ab.seite, ($rang) AS rang,
                COALESCE(d.kategorie_id, art.kategorie_id) AS kategorie_id, d.archiv_id, f.artikel_id, f.titel AS artikel_titel
            FROM kbs_wissen_abschnitt_index ix
            JOIN kbs_wissen_abschnitte ab ON ab.id = ix.abschnitt_id AND ab.org_id = ix.org_id
            LEFT JOIN kbs_wissen_dokumente d ON ab.quelle = 'dokument' AND d.id = ab.dokument_id AND d.org_id = ab.org_id
            LEFT JOIN kbs_archiv ar ON ar.id = d.archiv_id AND ar.org_id = d.org_id
            LEFT JOIN kbs_wissen_fassungen f ON ab.quelle = 'artikel' AND f.id = ab.fassung_id AND f.org_id = ab.org_id
            LEFT JOIN kbs_wissen_artikel art ON art.id = f.artikel_id AND art.org_id = f.org_id
            WHERE ix.org_id = " . $this->orgId . " AND ix.token IN ($alle)
              AND ((ab.quelle = 'dokument' AND d.status = 'fertig' AND ar.status = 'aktiv' AND d.kategorie_id IN ($kat))
                OR (ab.quelle = 'artikel' AND f.zustand = 'veroeffentlicht' AND art.status = 'veroeffentlicht' AND art.veroeffentlichte_fassung_id = f.id AND art.kategorie_id IN ($kat)))
            GROUP BY ab.id, ab.quelle, ab.dokument_id, ab.fassung_id, ab.seite, d.kategorie_id, art.kategorie_id, d.archiv_id, f.artikel_id, f.titel
            ORDER BY rang DESC, ab.id
            LIMIT " . max(1, min(50, $limit));
        $treffer = $this->pdo->query($sql)->fetchAll();
        if ($treffer === []) {
            return [];
        }
        $ids = implode(',', array_map(fn($t) => (int)$t['id'], $treffer));
        $stmt = $this->pdo->prepare("SELECT id, `text` FROM kbs_wissen_abschnitte WHERE org_id = ? AND id IN ($ids)");
        $stmt->execute([$this->orgId]);
        $texte = array_column($stmt->fetchAll(), 'text', 'id');
        $namen = [];
        $archivIds = array_values(array_unique(array_filter(array_map(fn($t) => $t['archiv_id'] !== null ? (int)$t['archiv_id'] : null, $treffer))));
        if ($archivIds !== []) {
            $stmt = $this->pdo->prepare('SELECT id, dateiname FROM kbs_archiv WHERE org_id = ? AND id IN (' . implode(',', $archivIds) . ')');
            $stmt->execute([$this->orgId]);
            $namen = array_column($stmt->fetchAll(), 'dateiname', 'id');
        }
        return array_map(fn($t) => [
            'abschnitt_id' => (int)$t['id'],
            'quelle' => (string)$t['quelle'],
            'dokument_id' => $t['dokument_id'] !== null ? (int)$t['dokument_id'] : null,
            'artikel_id' => $t['artikel_id'] !== null ? (int)$t['artikel_id'] : null,
            'fassung_id' => $t['fassung_id'] !== null ? (int)$t['fassung_id'] : null,
            'kategorie_id' => (int)$t['kategorie_id'],
            'titel' => (string)($t['quelle'] === 'artikel' ? ($t['artikel_titel'] ?? '') : ($namen[(int)$t['archiv_id']] ?? '')),
            'seite' => $t['seite'] !== null ? (int)$t['seite'] : null,
            'rang' => (int)$t['rang'],
            'text' => (string)($texte[(int)$t['id']] ?? ''),
        ], $treffer);
    }

    // ---------------------------------------------------------------- Liste und Abgleich

    /**
     * Abgleich mit dem Archiv: Ein Dokument, dessen Archiveintrag vernichtet ist oder fehlt, ist nicht mehr durchsuchbar (Abschnitte
     * und Index entfallen, der Eintrag bleibt mit einer Meldung stehen).
     */
    public function archivAbgleichen(): int
    {
        $stmt = $this->pdo->prepare("SELECT d.id FROM kbs_wissen_dokumente d LEFT JOIN kbs_archiv a ON a.id = d.archiv_id AND a.org_id = d.org_id
            WHERE d.org_id = ? AND (a.id IS NULL OR a.status <> 'aktiv') AND NOT (d.status = 'fehler' AND d.abschnitte = 0)");
        $stmt->execute([$this->orgId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $id) {
            $this->inTransaktion(function () use ($id): void {
                $this->abschnitteLoeschen($id);
                $this->pdo->prepare("UPDATE kbs_wissen_dokumente SET status = 'fehler', abschnitte = 0, seiten = 0, bytes = 0, meldung = ? WHERE id = ? AND org_id = ?")
                    ->execute([Tresor::zu($this->orgId, 'Der Archiveintrag wurde vernichtet, das Dokument ist nicht mehr durchsuchbar.'), $id, $this->orgId]);
                $this->protokollieren('dokument_archiv_vernichtet', ['dokument' => $id]);
            });
        }
        return count($ids);
    }

    /**
     * Dokumente, die der Benutzer sehen darf (Administratoren alle, Mitglieder die aus sichtbaren Kategorien), neueste zuerst.
     * @return list<array{id:int,kategorie_id:int,kategorie:string,name:string,status:string,meldung:string,abschnitte:int,seiten:int,groesse:int,eigene_datei:bool,archiv_id:int,angelegt_am:string}>
     */
    public function liste(): array
    {
        $this->archivAbgleichen();
        $sichtbar = (new Wissen($this->pdo, $this->orgId, $this->benutzerId))->sichtbareKategorien();
        if ($sichtbar === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT d.id, d.kategorie_id, d.status, d.meldung, d.abschnitte, d.seiten, d.eigene_datei, d.archiv_id, d.angelegt_am, a.dateiname, a.groesse
            FROM kbs_wissen_dokumente d LEFT JOIN kbs_archiv a ON a.id = d.archiv_id AND a.org_id = d.org_id
            WHERE d.org_id = ? AND d.kategorie_id IN (' . implode(',', array_map('intval', array_keys($sichtbar))) . ') ORDER BY d.id DESC');
        $stmt->execute([$this->orgId]);
        return array_map(fn($z) => ['id' => (int)$z['id'], 'kategorie_id' => (int)$z['kategorie_id'], 'kategorie' => $sichtbar[(int)$z['kategorie_id']],
            'name' => (string)($z['dateiname'] ?? ''), 'status' => (string)$z['status'], 'meldung' => (string)($z['meldung'] ?? ''), 'abschnitte' => (int)$z['abschnitte'],
            'seiten' => (int)$z['seiten'], 'groesse' => (int)($z['groesse'] ?? 0), 'eigene_datei' => (int)$z['eigene_datei'] === 1, 'archiv_id' => (int)$z['archiv_id'],
            'angelegt_am' => (string)$z['angelegt_am']], $stmt->fetchAll());
    }

    // ---------------------------------------------------------------- Lesen (Warteschlange)

    /**
     * Liest wartende Dokumente der Organisation, bis die Zeit um ist: Text auslesen, in Abschnitte schneiden, verschlüsselt ablegen und
     * indexieren. Je Dokument eine Transaktion – bricht etwas ab, bleibt nichts Halbes im Index. Wiederholt aufrufbar; ein Dokument, das
     * länger als zwei Minuten „wird gelesen“ zeigt, gilt als abgebrochen und kommt wieder an die Reihe.
     * @return array{offen:int, fertig:int, fehler:int, gelesen:int}
     */
    public function verarbeiten(float $maxSekunden = 8.0): array
    {
        $this->adminPflicht();
        $ende = microtime(true) + $maxSekunden;
        $gelesen = 0;
        $this->archivAbgleichen();
        (new Wissen($this->pdo, $this->orgId, $this->benutzerId))->abschnitteNachholen();
        while (microtime(true) < $ende && ($id = $this->naechstes()) !== null) {
            $this->lesen($id);
            $gelesen++;
        }
        $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(status IN ('wartet','wird_gelesen')), 0), COALESCE(SUM(status = 'fertig'), 0), COALESCE(SUM(status = 'fehler'), 0)
            FROM kbs_wissen_dokumente WHERE org_id = ?");
        $stmt->execute([$this->orgId]);
        [$offen, $fertig, $fehler] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
        return ['offen' => $offen, 'fertig' => $fertig, 'fehler' => $fehler, 'gelesen' => $gelesen];
    }

    /** Beansprucht das älteste wartende (oder abgebrochene) Dokument; null, wenn keines mehr offen ist. */
    private function naechstes(): ?int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM kbs_wissen_dokumente WHERE org_id = ? AND (status = 'wartet'
            OR (status = 'wird_gelesen' AND (gelesen_am IS NULL OR gelesen_am < DATE_SUB(NOW(), INTERVAL " . self::ABBRUCH_SEKUNDEN . " SECOND)))) ORDER BY id LIMIT 5");
        $stmt->execute([$this->orgId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $beansprucht = $this->pdo->prepare("UPDATE kbs_wissen_dokumente SET status = 'wird_gelesen', gelesen_am = NOW() WHERE id = ? AND org_id = ?
                AND (status = 'wartet' OR (status = 'wird_gelesen' AND (gelesen_am IS NULL OR gelesen_am < DATE_SUB(NOW(), INTERVAL " . self::ABBRUCH_SEKUNDEN . " SECOND))))");
            $beansprucht->execute([(int)$id, $this->orgId]);
            if ($beansprucht->rowCount() === 1) {
                return (int)$id;
            }
        }
        return null;
    }

    private function lesen(int $id): void
    {
        try {
            $this->dokumentLesen($id);
        } catch (EingabeFehler $e) {
            $this->fehlerSetzen($id, $e->getMessage());
        } catch (Throwable $e) {
            error_log('Dokumentensuche: Dokument ' . $id . ' (Organisation ' . $this->orgId . '): ' . $e->getMessage());
            $this->fehlerSetzen($id, 'Beim Lesen ist ein Fehler aufgetreten. Bitte lade die Datei erneut hoch.');
        }
    }

    private function fehlerSetzen(int $id, string $meldung): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->pdo->prepare("UPDATE kbs_wissen_dokumente SET status = 'fehler', meldung = ?, gelesen_am = NOW() WHERE id = ? AND org_id = ?")
            ->execute([Tresor::zu($this->orgId, $meldung), $id, $this->orgId]);
        $this->protokollieren('dokument_fehler', ['dokument' => $id]);
    }

    /** @throws EingabeFehler mit der Meldung, die beim Dokument steht */
    private function dokumentLesen(int $id): void
    {
        $stmt = $this->pdo->prepare('SELECT d.*, k.sichtbarkeit FROM kbs_wissen_dokumente d JOIN kbs_wissen_kategorien k ON k.id = d.kategorie_id AND k.org_id = d.org_id
            WHERE d.id = ? AND d.org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $d = $stmt->fetch() ?: throw new EingabeFehler('Das Dokument wurde nicht gefunden.');
        $archiv = $this->archiv();
        $e = $archiv->finden((int)$d['archiv_id'], true);
        if ($e === null || $e['status'] !== 'aktiv') {
            throw new EingabeFehler('Der Archiveintrag wurde vernichtet, das Dokument ist nicht mehr durchsuchbar.');
        }
        $inhalt = $archiv->inhalt($e);
        if ($inhalt === null) {
            throw new EingabeFehler('Die Datei ist im Archiv nicht lesbar.');
        }
        $mime = (string)$e['mime'];
        $text = WissenText::auslesen($inhalt, $mime, (string)$e['dateiname'], true);
        $kiGenutzt = false;
        if ($text === null && $d['sichtbarkeit'] === 'alle' && WissenKi::modus($this->pdo, $this->orgId) === 'automatisch' && WissenKi::moeglich($this->pdo, $this->orgId)['ok']) {
            $text = WissenKi::erkennen($this->pdo, $this->orgId, $inhalt, $mime, $this->kiModell);
            $kiGenutzt = true;
            $this->protokollieren('ki_erkennung', ['dokument' => $id, 'modell' => WissenKi::moeglich($this->pdo, $this->orgId)['modell'], 'ergebnis' => $text === null ? 'leer' : 'text']);
        }
        if ($text === null) {
            throw new EingabeFehler(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)
                ? 'Kein Text gefunden, vermutlich gescannt. Mit der KI-Texterkennung (Einstellungen der Wissensdatenbank) lässt sich der Text aus Scans lesen.'
                : 'Aus diesem Dateiformat lässt sich kein Text lesen.');
        }
        $abschnitte = self::abschnitte($text);
        if ($abschnitte === []) {
            throw new EingabeFehler('Kein Text gefunden.');
        }
        $this->inTransaktion(function () use ($id, $abschnitte): void {
            $this->abschnitteLoeschen($id);
            $bytes = 0;
            $seitenMax = 0;
            $einfuegen = $this->pdo->prepare("INSERT INTO kbs_wissen_abschnitte (org_id, quelle, dokument_id, nummer, seite, `text`) VALUES (?, 'dokument', ?, ?, ?, ?)");
            foreach ($abschnitte as $a) {
                $roh = Tresor::zu($this->orgId, $a['text']);
                $einfuegen->execute([$this->orgId, $id, $a['nummer'], $a['seite'], $roh]);
                $bytes += strlen((string)$roh) + $this->abschnittIndexieren((int)$this->pdo->lastInsertId(), $a['text']);
                $seitenMax = max($seitenMax, (int)($a['seite'] ?? 0));
            }
            if ($this->belegung($id) + $bytes > $this->limitOrg()) {
                throw new EingabeFehler('Der Platz für Dokumente reicht für dieses Dokument nicht (' . Archiv::groesseText($this->limitOrg()) . '). Bitte entferne nicht mehr benötigte Dokumente.');
            }
            $this->pdo->prepare("UPDATE kbs_wissen_dokumente SET status = 'fertig', meldung = NULL, seiten = ?, abschnitte = ?, bytes = ?, gelesen_am = NOW() WHERE id = ? AND org_id = ?")
                ->execute([$seitenMax, count($abschnitte), $bytes, $id, $this->orgId]);
        });
    }

    // ---------------------------------------------------------------- Abschnitte

    /**
     * Zerlegt einen Text in Abschnitte: an Absatzgrenzen, zu lange Absätze an Satz- und Zeilenenden, zuletzt an Wortgrenzen.
     * Seiten trennt ein Seitenvorschub („\f“, siehe WissenText::auslesen mit Seitenmarken); ohne ihn haben die Abschnitte keine
     * Seitenzahl. Abschnitte reichen nie über eine Seite hinweg. Der Beginn eines Folgeabschnitts auf derselben Seite wiederholt
     * bis zu UEBERLAPPUNG Zeichen vom Ende des vorigen, damit ein Satz an der Grenze in beiden Abschnitten steht.
     * @return list<array{nummer:int, seite:?int, text:string}>
     */
    public static function abschnitte(string $text): array
    {
        $text = mb_scrub(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text), 'UTF-8');
        $seiten = explode("\f", $text);
        $mitSeiten = count($seiten) > 1;
        $aus = [];
        foreach ($seiten as $index => $seite) {
            $seitenNr = $mitSeiten ? $index + 1 : null;
            $einheiten = [];
            foreach (preg_split('/\n[ \t]*\n/u', $seite) ?: [] as $absatz) {
                $absatz = trim(preg_replace('/[ \t]+/u', ' ', $absatz) ?? $absatz);
                if ($absatz === '') {
                    continue;
                }
                array_push($einheiten, ...self::einheiten($absatz));
            }
            $aktuell = '';
            $emit = function () use (&$aktuell, &$aus, $seitenNr): void {
                $roh = trim($aktuell);
                if ($roh !== '') {
                    $aus[] = ['nummer' => count($aus) + 1, 'seite' => $seitenNr, 'text' => $roh];
                }
            };
            foreach ($einheiten as $einheit) {
                if ($aktuell !== '' && mb_strlen($aktuell) + 1 + mb_strlen($einheit) > self::ABSCHNITT_MAX) {
                    $emit();
                    $aktuell = self::ueberlappung($aktuell);
                }
                $aktuell .= ($aktuell === '' ? '' : "\n") . $einheit;
                if (count($aus) >= self::MAX_ABSCHNITTE) {
                    return $aus;
                }
            }
            $emit();
            if (count($aus) > self::MAX_ABSCHNITTE) {
                return array_slice($aus, 0, self::MAX_ABSCHNITTE);
            }
        }
        return $aus;
    }

    /** Einheiten eines Absatzes, jede höchstens ABSCHNITT_MAX Zeichen: der Absatz selbst, sonst Sätze und Zeilen, sonst Wortgruppen. @return list<string> */
    private static function einheiten(string $absatz): array
    {
        if (mb_strlen($absatz) <= self::ABSCHNITT_MAX) {
            return [$absatz];
        }
        $aus = [];
        $stueck = preg_split('/(?<=[.!?;:])\s+|\n/u', $absatz) ?: [$absatz];
        $puffer = '';
        foreach ($stueck as $s) {
            $s = trim($s);
            if ($s === '') {
                continue;
            }
            if (mb_strlen($s) > self::ABSCHNITT_MAX) {
                if ($puffer !== '') {
                    $aus[] = $puffer;
                    $puffer = '';
                }
                foreach (self::hartTeilen($s) as $teil) {
                    $aus[] = $teil;
                }
                continue;
            }
            if ($puffer !== '' && mb_strlen($puffer) + 1 + mb_strlen($s) > self::ABSCHNITT_MAX) {
                $aus[] = $puffer;
                $puffer = '';
            }
            $puffer .= ($puffer === '' ? '' : ' ') . $s;
        }
        if ($puffer !== '') {
            $aus[] = $puffer;
        }
        return $aus;
    }

    /** Teilt einen Text ohne brauchbare Satzzeichen an Leerzeichen, im Notfall mitten im Wort. @return list<string> */
    private static function hartTeilen(string $s): array
    {
        $aus = [];
        while (mb_strlen($s) > self::ABSCHNITT_MAX) {
            $kopf = mb_substr($s, 0, self::ABSCHNITT_MAX);
            $schnitt = mb_strrpos($kopf, ' ');
            if ($schnitt === false || $schnitt < self::ABSCHNITT_MIN / 2) {
                $schnitt = self::ABSCHNITT_MAX;
            }
            $aus[] = trim(mb_substr($s, 0, $schnitt));
            $s = trim(mb_substr($s, $schnitt));
        }
        if ($s !== '') {
            $aus[] = $s;
        }
        return array_values(array_filter($aus, fn($t) => $t !== ''));
    }

    /** Ende des vorigen Abschnitts für den Beginn des nächsten: höchstens UEBERLAPPUNG Zeichen, ab einer Wortgrenze. */
    private static function ueberlappung(string $abschnitt): string
    {
        if (mb_strlen($abschnitt) <= self::UEBERLAPPUNG) {
            return '';
        }
        $ende = mb_substr($abschnitt, -self::UEBERLAPPUNG);
        $leer = mb_strpos($ende, ' ');
        return $leer === false ? '' : trim(mb_substr($ende, $leer + 1));
    }

    // ---------------------------------------------------------------- Index

    /**
     * Trägt die Token eines Abschnitts in den Abschnittsindex ein (ersetzt vorhandene) und liefert die geschätzten Bytes der Indexzeilen.
     * Gehasht wird mit dem Schlüssel der Organisation, im Index steht kein Klartext.
     */
    public function abschnittIndexieren(int $abschnittId, string $text): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_wissen_abschnitte WHERE id = ? AND org_id = ?');
        $stmt->execute([$abschnittId, $this->orgId]);
        if ((int)$stmt->fetchColumn() !== 1) {
            throw new EingabeFehler('Der Abschnitt wurde nicht gefunden.');
        }
        $this->pdo->prepare('DELETE FROM kbs_wissen_abschnitt_index WHERE abschnitt_id = ? AND org_id = ?')->execute([$abschnittId, $this->orgId]);
        $zeilen = [];
        foreach (WissenIndex::tokens($text) as $token) {
            $zeilen[] = "UNHEX('" . bin2hex(WissenIndex::hash($this->orgId, $token)) . "')";
        }
        foreach (array_chunk($zeilen, 500) as $teil) {
            $werte = array_map(fn($hex) => '(' . $this->orgId . ',' . $abschnittId . ',' . $hex . ',' . WissenIndex::GEWICHT['text'] . ')', $teil);
            $this->pdo->exec('INSERT INTO kbs_wissen_abschnitt_index (org_id, abschnitt_id, token, gewicht) VALUES ' . implode(',', $werte));
        }
        return count($zeilen) * self::BYTES_JE_INDEXZEILE;
    }

    /** Geschätzter Platz einer Indexzeile (Token 12 Byte, Gewicht, Schlüssel, Zeilenkopf). */
    public const BYTES_JE_INDEXZEILE = 40;
}
