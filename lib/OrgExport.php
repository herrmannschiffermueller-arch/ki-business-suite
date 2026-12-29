<?php
declare(strict_types=1);

/**
 * Export aller Daten einer Organisation als ZIP (Plattform-Verwaltung → „Daten exportieren“), z. B. zur Übergabe an
 * die Organisation selbst (Datenübertragbarkeit) vor dem Löschen.
 *
 * Inhalt:
 *   LIESMICH.txt                    Aufbau und Import-Hinweise
 *   sql/NN_<tabelle>.sql            je Tabelle CREATE TABLE und INSERTs mit den Zeilen der Organisation – entschlüsselt,
 *                                   damit die Daten ohne die Schlüssel der Suite lesbar sind
 *   csv/NN_<tabelle>.csv            dieselben Zeilen für Excel (UTF-8 mit BOM, Semikolon, Formeln entschärft)
 *   rechnungen-pdf/<name>.pdf       alle gestellten (offenen, bezahlten) Rechnungen, keine Entwürfe;
 *                                   <name> wie RE-00001-Kundenname-2026, stornierte mit Zusatz _storniert
 *   dateien/logo.<png|jpg|webp>     Logo im hochgeladenen Format
 *   dateien/briefpapier/<id>.jpg    Briefpapier der Rechnungsvorlage
 *   dateien/brief-papier/<id>.jpg   Briefpapier der Geschäftsbriefe
 *   dateien/briefe/<versand-id>.pdf Versendete Geschäftsbriefe (entschlüsselt)
 *   dateien/unterschriften/<benutzername>-<id>.<png|jpg>  Unterschriftbilder (entschlüsselt)
 *   dateien/profilbilder/<benutzername>.<png|jpg|webp>  Profilbilder (entschlüsselt)
 *   dateien/personal/<id>_<titel>.<pdf|png|jpg|webp>   Personaldokumente der App „Personal“ (entschlüsselt)
 *   dateien/archiv/<archivnummer>_<dateiname>          Dateien des Archivs (entschlüsselt, ohne vernichtete)
 *   dateien/rechnungen/<nummer>/<id>_<dateiname>       Anhänge der Rechnungen (entschlüsselt)
 *   wissen/<kategorie>/W-0001-<titel>[_entwurf].md     Artikel der Wissensdatenbank als Markdown (veröffentlichte und offene
 *                                   Fassung); die Anhänge liegen im Archiv (dateien/archiv/)
 *
 * Nicht exportiert werden Geheimnisse der Suite: Passwort-Hashes (leer), Datenschlüssel, Freigabe-Schlüssel und der
 * verschlüsselte KI-Schlüssel (NULL). Globale Tabellen ohne Bezug zur Organisation (Plattform-Admins, Anmeldeversuche,
 * Captcha) und das Löschprotokoll des Betreibers (Kündigungen) fehlen. Jede neue kbs_-Tabelle muss hier einer Regel
 * zugeordnet sein, sonst bricht der Export ab.
 *
 * Läuft ohne angemeldeten Benutzer (Cron). Lässt sich ein Rechnungs-PDF nicht erzeugen, bricht der Export ab und es
 * bleibt kein ZIP zurück. Hochgeladene Dateien, die auf dem Server fehlen, werden übersprungen und in der Übersicht
 * ('fehlend') sowie in LIESMICH.txt ausgewiesen.
 */
final class OrgExport
{
    /** Tabellen des Betreibers, die nicht zu den Daten einer Organisation gehören (auch das Löschprotokoll der Kündigungen und das Laufprotokoll der Plattform-Abrechnung). */
    public const GLOBAL = ['kbs_plattform_admins', 'kbs_anmeldeversuche', 'kbs_captcha_verbraucht', 'kbs_app_preise', 'kbs_kuendigungen', 'kbs_loeschprotokoll', 'kbs_plattform_abrechnungen', 'kbs_plattform_einstellungen'];

    /** Tabellen ohne org_id, die über eine Elterntabelle zur Organisation gehören: Tabelle => [Spalte, Elterntabelle]. */
    public const UEBER_ELTERN = [
        'kbs_rechnung_positionen' => ['rechnung_id', 'kbs_rechnungen'],
        'kbs_dp_zeilen' => ['buchung_id', 'kbs_dp_buchungen'],
    ];

    /** Spalten, die nicht mit ausgegeben werden: Tabelle => [Spalte => Ersatzwert]. */
    public const GEHEIM = [
        'kbs_organisationen' => ['daten_schluessel' => null, 'freigabe_schluessel' => null, 'agent_schluessel' => null, 'mkt_smtp' => null],
        'kbs_benutzer' => ['passwort_hash' => '', 'neues_passwort_hash' => null, 'neues_passwort_bis' => null],
        'kbs_agent_zugaenge' => ['schluessel' => '', 'aws_zugang' => null],
        'kbs_mail_zugaenge' => ['passwort' => ''],
        'kbs_agent_persoenlich' => ['daten' => ''],
        'kbs_konnektor_apps' => ['daten' => ''], // Client-ID und Clientschlüssel beim Anbieter
        'kbs_konnektor_verbindungen' => ['daten' => ''], // Zugangs-Token der Benutzer
        'kbs_kalender' => ['adresse' => '', 'zwischenspeicher' => null], // geheime Kalender-Adresse und Termine
        'kbs_agent_uploads' => ['name' => '', 'datei' => ''], // nur kurz vorgemerkte Anhänge

        'kbs_agent_medien' => ['daten' => '', 'datei' => null], // Bilder bleiben höchstens einen Tag
    ];

    /** Reihenfolge für den Import (Eltern vor Kindern); übrige Tabellen folgen alphabetisch. */
    private const REIHENFOLGE = ['kbs_organisationen', 'kbs_benutzer', 'kbs_mail_zugaenge', 'kbs_zaehler', 'kbs_kontakte', 'kbs_crm_chancen', 'kbs_crm_aktivitaeten', 'kbs_crm_historie', 'kbs_crm_phasen',
        'kbs_ppm_bereiche', 'kbs_projekte', 'kbs_aufgaben', 'kbs_zeiten', 'kbs_ppm_meilensteine', 'kbs_ppm_risiken', 'kbs_ppm_ressourcen', 'kbs_agil_projekte', 'kbs_rechnungen', 'kbs_rechnung_positionen', 'kbs_rechnung_anhaenge', 'kbs_rechnung_briefpapier', 'kbs_rechnung_vorlagen', 'kbs_briefe', 'kbs_brief_versand', 'kbs_brief_vorlagen', 'kbs_brief_papier', 'kbs_euer_konten', 'kbs_euer_kategorien',
        'kbs_euer_buchungen', 'kbs_dp_konten', 'kbs_dp_jahre', 'kbs_dp_buchungen', 'kbs_dp_zeilen', 'kbs_dp_anlagen', 'kbs_dp_anlagen_buchungen', 'kbs_euer_anlagen_jahre', 'kbs_fibu_abschluesse', 'kbs_dauerbuchungen', 'kbs_dauerbuchungen_laeufe', 'kbs_agent_nachrichten', 'kbs_agent_freigaben',
        'kbs_mkt_kampagnen', 'kbs_mkt_empfaenger', 'kbs_mkt_sperrliste', 'kbs_mkt_werbestatus', 'kbs_mkt_vorschlaege', 'kbs_mitglieder', 'kbs_mitglieder_beitraege',
        'kbs_fahrt_einstellungen', 'kbs_fahrzeuge', 'kbs_fahrer', 'kbs_fahrten',
        'kbs_reise_einstellungen', 'kbs_reisen', 'kbs_reise_posten', 'kbs_reise_belege',
        'kbs_personal_einstellungen', 'kbs_mitarbeiter', 'kbs_abwesenheiten', 'kbs_lohnlaeufe', 'kbs_personal_dokumente', 'kbs_personal_erinnert',
        'kbs_archiv', 'kbs_archiv_protokoll', 'kbs_archiv_kette',
        'kbs_ctl_budgets', 'kbs_ctl_budget_werte', 'kbs_ctl_ziele', 'kbs_ctl_kostensaetze', 'kbs_ctl_einstellungen', 'kbs_ctl_projektplaene', 'kbs_notizen', 'kbs_notiz_anhaenge', 'kbs_todos', 'kbs_todo_einstellungen', 'kbs_tabellen', 'kbs_dokumente', 'kbs_kalender', 'kbs_termine', 'kbs_termin_erinnert'];

    /** $nurBenutzer für Exporte, die mehrere abholen können (Kündigung): keine privaten Zeilen. */
    public const NIEMAND = 0;

    /** Private Verläufe und Notizen: Mit $nurBenutzer stehen darin nur dessen eigene Zeilen. */
    public const PRIVAT = ['kbs_agent_nachrichten', 'kbs_agent_freigaben', 'kbs_notizen', 'kbs_notiz_anhaenge', 'kbs_todos', 'kbs_todo_einstellungen', 'kbs_tabellen', 'kbs_dokumente', 'kbs_kalender'];

    /** @param ?int $nurBenutzer Selbst-Export: der Benutzer, der herunterlädt; Kündigung: NIEMAND; Betreiber: null = alles */
    public function __construct(private PDO $pdo, private int $orgId, private ?int $nurBenutzer = null)
    {
    }

    /** Dateiname für den Download, z. B. kbs-export-muster-beratung-gmbh-2026-11-19.zip */
    public static function dateiname(string $orgName, ?int $zeit = null): string
    {
        $slug = strtolower(strtr($orgName, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss']));
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        return 'kbs-export-' . ($slug !== '' ? substr($slug, 0, 50) : 'organisation') . '-' . date('Y-m-d', $zeit ?? time()) . '.zip';
    }

    /**
     * Selbst-Export (Einstellungen → „Datenexport“): schreibt das ZIP der Organisation in eine temporäre Datei, wenn
     * $benutzerId ein aktiver Administrator dieser Organisation ist und sein Passwort stimmt. Der Aufrufer löscht
     * 'pfad'; scheitert der Export, bleibt keine Datei zurück.
     * @return array{pfad:string,name:string} @throws EingabeFehler
     */
    public static function fuerAdministrator(PDO $pdo, int $orgId, int $benutzerId, string $passwort): array
    {
        $stmt = $pdo->prepare("SELECT passwort_hash FROM kbs_benutzer WHERE id = ? AND org_id = ? AND rolle = 'admin' AND aktiv = 1");
        $stmt->execute([$benutzerId, $orgId]);
        $hash = $stmt->fetchColumn();
        if ($hash === false) {
            throw new EingabeFehler('Nur ein Administrator der Organisation kann die Daten herunterladen.');
        }
        if (!password_verify($passwort, (string)$hash)) {
            throw new EingabeFehler('Das Passwort ist falsch.');
        }
        $org = (new Plattform($pdo))->organisation($orgId) ?? throw new EingabeFehler('Die Organisation existiert nicht mehr.');
        $pfad = self::tempDatei();
        try {
            (new self($pdo, $orgId, $benutzerId))->zipSchreiben($pfad);
        } catch (Throwable $ex) {
            @unlink($pfad);
            throw $ex;
        }
        return ['pfad' => $pfad, 'name' => self::dateiname((string)$org['name'])];
    }

    /**
     * Temporäre Datei für ein unverschlüsseltes ZIP. Sie wird spätestens beim Ende des Skripts entfernt, auch wenn es
     * abbricht (Zeit- oder Speicherlimit, Verbindung weg) und kein finally mehr läuft.
     */
    public static function tempDatei(): string
    {
        $pfad = (string)tempnam(sys_get_temp_dir(), 'kbs-export-');
        register_shutdown_function(static function () use ($pfad): void {
            if (is_file($pfad)) {
                @unlink($pfad);
            }
        });
        return $pfad;
    }

    /** Tabellen der Organisation ohne eigenen Datenwert im Export: der Suchindex der Wissensdatenbank (gehashte Wörter, wird neu aufgebaut). */
    public const OHNE_EXPORT = ['kbs_wissen_index', 'kbs_wissen_abschnitte', 'kbs_wissen_abschnitt_index'];

    /** Die kbs_-Tabellen der Datenbank, die zur Organisation gehören, in Import-Reihenfolge. */
    public function tabellen(): array
    {
        $alle = $this->pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'kbs\\_%'")->fetchAll(PDO::FETCH_COLUMN);
        $alle = array_values(array_diff($alle, self::GLOBAL, self::OHNE_EXPORT));
        $rang = array_flip(self::REIHENFOLGE);
        usort($alle, fn($a, $b) => [$rang[$a] ?? 999, $a] <=> [$rang[$b] ?? 999, $b]);
        return $alle;
    }

    /** SQL-Bedingung und Parameter, mit denen die Zeilen der Organisation in $tabelle ausgewählt werden. */
    private function auswahl(string $tabelle): array
    {
        if ($tabelle === 'kbs_organisationen') {
            return ['id = ?', [$this->orgId]];
        }
        // Posteingang-Workflows auf persönlichen Postfächern stehen in keinem Export
        if ($tabelle === 'kbs_posteingang_regeln') {
            return ["org_id = ? AND postfach = 'firma'", [$this->orgId]];
        }
        if ($tabelle === 'kbs_posteingang_treffer') {
            return ["org_id = ? AND regel_id IN (SELECT id FROM kbs_posteingang_regeln WHERE org_id = ? AND postfach = 'firma')", [$this->orgId, $this->orgId]];
        }
        // Dasselbe für Web-Anfragen auf persönlichen Postfächern
        if ($tabelle === 'kbs_mkt_webseiten') {
            return ["org_id = ? AND postfach = 'firma'", [$this->orgId]];
        }
        if ($tabelle === 'kbs_mkt_webanfragen') {
            return ["org_id = ? AND webseite_id IN (SELECT id FROM kbs_mkt_webseiten WHERE org_id = ? AND postfach = 'firma')", [$this->orgId, $this->orgId]];
        }
        // Kalender: eigene und für die Organisation freigegebene Termine
        if ($this->nurBenutzer !== null && $tabelle === 'kbs_termine') {
            return ['org_id = ? AND (benutzer_id = ? OR freigegeben = 1)', [$this->orgId, $this->nurBenutzer]];
        }
        // … und nur die Erinnerungsmerker zu solchen Terminen
        if ($this->nurBenutzer !== null && $tabelle === 'kbs_termin_erinnert') {
            return ['org_id = ? AND termin_id IN (SELECT id FROM kbs_termine WHERE org_id = ? AND (benutzer_id = ? OR freigegeben = 1))', [$this->orgId, $this->orgId, $this->nurBenutzer]];
        }
        if ($this->nurBenutzer !== null && in_array($tabelle, self::PRIVAT, true)) {
            return ['org_id = ? AND benutzer_id = ?', [$this->orgId, $this->nurBenutzer]];
        }
        if (isset(self::UEBER_ELTERN[$tabelle])) {
            [$spalte, $eltern] = self::UEBER_ELTERN[$tabelle];
            return ["`$spalte` IN (SELECT id FROM `$eltern` WHERE org_id = ?)", [$this->orgId]];
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'org_id'");
        $stmt->execute([$tabelle]);
        if ((int)$stmt->fetchColumn() === 1) {
            return ['org_id = ?', [$this->orgId]];
        }
        throw new RuntimeException("Für die Tabelle $tabelle ist nicht festgelegt, wie sie zur Organisation gehört (OrgExport).");
    }

    /** SQL-Datei einer Tabelle: Struktur und INSERTs der Zeilen der Organisation (entschlüsselt). */
    public function sql(string $tabelle): array
    {
        [$wo, $parameter] = $this->auswahl($tabelle);
        $erstellen = (string)$this->pdo->query("SHOW CREATE TABLE `$tabelle`")->fetch(PDO::FETCH_NUM)[1];
        $erstellen = preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $erstellen);
        $erstellen = preg_replace('/\sAUTO_INCREMENT=\d+/', '', (string)$erstellen);

        $stmt = $this->pdo->prepare("SELECT * FROM `$tabelle` WHERE $wo ORDER BY 1");
        $stmt->execute($parameter);
        $zeilen = $stmt->fetchAll();   // TresorStatement entschlüsselt hier

        $aus = "-- KI Business Suite – Export der Tabelle $tabelle\n-- Zeilen: " . count($zeilen) . "\n\n"
            . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n" . $erstellen . ";\n\n";
        $geheim = self::GEHEIM[$tabelle] ?? [];
        foreach (array_chunk($zeilen, 100) as $block) {
            $spalten = array_keys($block[0]);
            $aus .= 'INSERT INTO `' . $tabelle . '` (' . implode(', ', array_map(fn($s) => "`$s`", $spalten)) . ") VALUES\n";
            $werte = [];
            foreach ($block as $z) {
                foreach ($geheim as $spalte => $ersatz) {
                    if (array_key_exists($spalte, $z)) {
                        $z[$spalte] = $ersatz;
                    }
                }
                $werte[] = '(' . implode(', ', array_map(fn($v) => $this->wert($v), $z)) . ')';
            }
            $aus .= implode(",\n", $werte) . ";\n\n";
        }
        $aus .= "SET FOREIGN_KEY_CHECKS = 1;\n";
        return ['inhalt' => $aus, 'zeilen' => count($zeilen)];
    }

    /** CSV-Datei einer Tabelle für Excel: dieselben Zeilen und Ausschlüsse wie sql(), UTF-8 mit BOM, Semikolon. */
    public function csv(string $tabelle): string
    {
        [$wo, $parameter] = $this->auswahl($tabelle);
        $stmt = $this->pdo->prepare("SELECT * FROM `$tabelle` WHERE $wo ORDER BY 1");
        $stmt->execute($parameter);
        $spalten = [];
        for ($i = 0; $i < $stmt->columnCount(); $i++) {
            $spalten[] = (string)$stmt->getColumnMeta($i)['name'];
        }
        $geheim = self::GEHEIM[$tabelle] ?? [];
        $f = fopen('php://temp', 'w+'); // größere Tabellen lagert PHP auf die Platte aus
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, $spalten, ';', '"', '');
        while (($z = $stmt->fetch()) !== false) { // zeilenweise, TresorStatement entschlüsselt
            foreach ($geheim as $spalte => $ersatz) {
                if (array_key_exists($spalte, $z)) {
                    $z[$spalte] = $ersatz;
                }
            }
            fputcsv($f, array_map(self::zelle(...), array_values($z)), ';', '"', '');
        }
        rewind($f);
        $inhalt = (string)stream_get_contents($f);
        fclose($f);
        return $inhalt;
    }

    /** Wert als CSV-Zelle: Was Excel als Formel läse, bekommt ein Hochkomma – reine (auch negative) Zahlen nicht. */
    private static function zelle(mixed $v): string
    {
        $text = (string)($v ?? '');
        if (preg_match('/^[=+\-@\t\r]/', $text) !== 1 || preg_match('/^-(?:\d+(?:[.,]\d+)?|\d{1,3}(?:\.\d{3})+(?:,\d+)?)$/D', $text) === 1) {
            return $text;
        }
        return "'" . $text;
    }

    private function wert(mixed $v): string
    {
        return match (true) {
            $v === null => 'NULL',
            is_int($v), is_float($v) => (string)$v,
            is_bool($v) => $v ? '1' : '0',
            default => $this->pdo->quote((string)$v),
        };
    }

    /** Teil eines Dateinamens aus Buchstaben und Ziffern: Umlaute umgeschrieben, alles andere zu „_“. */
    private static function schlicht(string $text, string $leer): string
    {
        $text = strtr($text, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
        $text = trim((string)preg_replace('/[^A-Za-z0-9]+/', '_', $text), '_');
        return $text === '' ? $leer : substr($text, 0, 60);
    }

    /**
     * Artikel der Wissensdatenbank als Markdown (Pfad im ZIP => Inhalt): je Artikel die veröffentlichte Fassung und, falls
     * vorhanden, die offene Fassung (Zusatz „_entwurf“ bzw. „_vorgelegt“). Überholte Artikel sind als solche gekennzeichnet.
     * Ohne Rücksicht auf die Sichtbarkeit der Kategorie: Der Export gehört der Organisation.
     */
    private function wissenArtikel(): Generator
    {
        $stmt = $this->pdo->prepare("SELECT f.zustand, f.nummer AS fassung, f.`titel`, f.`text`, f.`schlagwoerter`, f.veroeffentlicht_am,
                a.nummer, a.status, k.`name` AS kategorie
            FROM kbs_wissen_fassungen f
            JOIN kbs_wissen_artikel a ON a.id = f.artikel_id AND a.org_id = f.org_id
            JOIN kbs_wissen_kategorien k ON k.id = a.kategorie_id AND k.org_id = a.org_id
            WHERE f.org_id = ? AND f.zustand IN ('veroeffentlicht', 'vorgelegt', 'entwurf') ORDER BY a.nummer, f.nummer");
        $stmt->execute([$this->orgId]);
        $zustand = ['veroeffentlicht' => 'veröffentlicht', 'vorgelegt' => 'vorgelegt (wartet auf Freigabe)', 'entwurf' => 'Entwurf'];
        foreach ($stmt->fetchAll() as $z) {
            $z = Tresor::aufAlles($z);
            $nummer = sprintf('W-%04d', (int)$z['nummer']);
            $titel = (string)$z['titel'];
            $veroeffentlicht = $z['zustand'] === 'veroeffentlicht';
            $status = $veroeffentlicht && $z['status'] === 'ueberholt' ? 'überholt' : $zustand[$z['zustand']];
            $kopf = "# $titel\n\n- Nummer: $nummer\n- Kategorie: " . $z['kategorie'] . "\n- Status: $status\n- Fassung: " . (int)$z['fassung'] . "\n"
                . (trim((string)$z['schlagwoerter']) !== '' ? '- Schlagwörter: ' . $z['schlagwoerter'] . "\n" : '')
                . ($veroeffentlicht && $z['veroeffentlicht_am'] ? '- Veröffentlicht am: ' . date('d.m.Y', (int)strtotime((string)$z['veroeffentlicht_am'])) . "\n" : '');
            $pfad = 'wissen/' . self::schlicht((string)$z['kategorie'], 'Kategorie') . '/' . $nummer . '-' . self::schlicht($titel, 'ohne_Titel')
                . ($veroeffentlicht ? '' : '_' . ($z['zustand'] === 'vorgelegt' ? 'vorgelegt' : 'entwurf')) . '.md';
            yield $pfad => $kopf . "\n" . (string)$z['text'] . "\n";
        }
    }

    /** Ein Name als sicherer Bestandteil eines ZIP-Pfads (ZipSchreiber lehnt „..“ ab). */
    private static function sicher(string $name): string
    {
        return (string)preg_replace('/\.{2,}/', '.', (string)preg_replace('/[^A-Za-z0-9._-]/', '_', $name));
    }

    /** Dateien der Organisation im Originalformat: Pfad im ZIP => Inhalt. */
    public function dateien(): array
    {
        $fehlend = [];
        return iterator_to_array($this->dateiEintraege($fehlend));
    }

    /**
     * Liefert die Dateien einzeln (Pfad im ZIP => Inhalt), damit nie alle zugleich im Speicher liegen.
     * Was in der Datenbank steht, aber nicht mehr lesbar auf dem Server liegt, kommt nach $fehlend.
     */
    private function dateiEintraege(array &$fehlend): Generator
    {
        yield from $this->wissenArtikel();
        $org = $this->pdo->prepare('SELECT logo_datei FROM kbs_organisationen WHERE id = ?');
        $org->execute([$this->orgId]);
        $logo = $org->fetchColumn();
        if (is_string($logo) && $logo !== '') {
            if (($pfad = Logo::pfad($logo)) !== null) {
                yield 'dateien/logo.' . pathinfo($pfad, PATHINFO_EXTENSION) => (string)file_get_contents($pfad);
            } else {
                $fehlend[] = 'Logo der Organisation';
            }
        }
        $papiere = $this->pdo->prepare('SELECT id FROM kbs_rechnung_briefpapier WHERE org_id = ? ORDER BY id');
        $papiere->execute([$this->orgId]);
        $briefpapier = new RechnungBriefpapier($this->pdo, $this->orgId);
        foreach ($papiere->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (($pfad = $briefpapier->pfad((int)$id)) !== null) {
                yield 'dateien/briefpapier/' . (int)$id . '.jpg' => (string)file_get_contents($pfad);
            } else {
                $fehlend[] = 'Briefpapier ' . (int)$id;
            }
        }
        $papiere = $this->pdo->prepare('SELECT id FROM kbs_brief_papier WHERE org_id = ? ORDER BY id');
        $papiere->execute([$this->orgId]);
        $briefpapier = new BriefPapier($this->pdo, $this->orgId);
        foreach ($papiere->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (($pfad = $briefpapier->pfad((int)$id)) !== null) {
                yield 'dateien/brief-papier/' . (int)$id . '.jpg' => (string)file_get_contents($pfad);
            } else {
                $fehlend[] = 'Briefpapier der Briefe ' . (int)$id;
            }
        }
        $b = $this->pdo->prepare("SELECT id, benutzername FROM kbs_benutzer WHERE org_id = ? AND profilbild <> '' ORDER BY id");
        $b->execute([$this->orgId]);
        $endung = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        $vergeben = [];
        foreach ($b->fetchAll() as $z) {
            $bild = Profilbild::laden($this->pdo, $this->orgId, (int)$z['id']);
            if ($bild === null) {
                $fehlend[] = 'Profilbild von ' . $z['benutzername'];
                continue;
            }
            $ext = $endung[$bild[1]] ?? 'bin';
            $stamm = (string)$z['benutzername'];
            $name = self::sicher($stamm . '.' . $ext);
            while (isset($vergeben[strtolower($name)])) {
                $stamm .= '-' . (int)$z['id'];
                $name = self::sicher($stamm . '.' . $ext);
            }
            $vergeben[strtolower($name)] = true;
            yield 'dateien/profilbilder/' . $name => $bild[0];
        }
        $v = $this->pdo->prepare("SELECT id, datei FROM kbs_brief_versand WHERE org_id = ? AND status <> 'vorbereitet' ORDER BY id");
        $v->execute([$this->orgId]);
        foreach ($v->fetchAll() as $z) {
            $pfad = Briefe::ordner($this->orgId) . '/' . basename((string)$z['datei']);
            $pdf = is_file($pfad) ? Tresor::auf((string)file_get_contents($pfad)) : null;
            if (!is_string($pdf) || $pdf === '') {
                $fehlend[] = 'Versendeter Brief ' . (int)$z['id'];
                continue;
            }
            yield 'dateien/briefe/' . (int)$z['id'] . '.pdf' => $pdf;
        }
        $u = $this->pdo->prepare('SELECT id, benutzername FROM kbs_benutzer WHERE org_id = ? AND unterschrift IS NOT NULL ORDER BY id');
        $u->execute([$this->orgId]);
        foreach ($u->fetchAll() as $z) {
            $bild = Unterschrift::inhalt($this->pdo, $this->orgId, (int)$z['id']);
            if ($bild === null) {
                $fehlend[] = 'Unterschrift von ' . $z['benutzername'];
                continue;
            }
            $ext = str_starts_with($bild, "\x89PNG") ? 'png' : 'jpg';
            yield 'dateien/unterschriften/' . self::sicher($z['benutzername'] . '-' . (int)$z['id'] . '.' . $ext) => $bild;
        }
        $d = $this->pdo->prepare('SELECT id, titel FROM kbs_personal_dokumente WHERE org_id = ? ORDER BY id');
        $d->execute([$this->orgId]);
        foreach ($d->fetchAll() as $z) {
            $dok = PersonalDokument::laden($this->pdo, $this->orgId, (int)$z['id']);
            if ($dok === null) {
                $fehlend[] = 'Personaldokument ' . (int)$z['id'] . ': ' . $z['titel'];
                continue;
            }
            yield 'dateien/personal/' . self::sicher((int)$z['id'] . '_' . $dok[2]) => $dok[0];
        }
        $anhaenge = new RechnungAnhaenge($this->pdo, $this->orgId);
        $r = $this->pdo->prepare('SELECT a.id, a.name, r.id AS rechnung_id, r.nummer FROM kbs_rechnung_anhaenge a JOIN kbs_rechnungen r ON r.id = a.rechnung_id WHERE a.org_id = ? ORDER BY a.id');
        $r->execute([$this->orgId]);
        foreach ($r->fetchAll() as $z) {
            $rechnung = (string)($z['nummer'] ?? 'entwurf-' . $z['rechnung_id']);
            try {
                $anhang = $anhaenge->lesen((int)$z['id'], 0);
            } catch (EingabeFehler) {
                $fehlend[] = 'Anhang ' . (int)$z['id'] . ' der Rechnung ' . $rechnung . ': ' . $z['name'];
                continue;
            }
            yield 'dateien/rechnungen/' . self::sicher($rechnung) . '/' . self::sicher((int)$z['id'] . '_' . $anhang['name']) => $anhang['inhalt'];
        }
        yield from $this->notizDateien($fehlend);
        $erDateien = new EingangsrechnungDateien($this->pdo, $this->orgId);
        $r = $this->pdo->prepare('SELECT d.id, e.id AS rechnung_id FROM kbs_einkauf_er_dateien d JOIN kbs_einkauf_eingangsrechnungen e ON e.id = d.rechnung_id WHERE d.org_id = ? ORDER BY d.id');
        $r->execute([$this->orgId]);
        foreach ($r->fetchAll() as $z) {
            try {
                $d = $erDateien->lesen((int)$z['id']);
            } catch (EingabeFehler) {
                $fehlend[] = 'Datei ' . (int)$z['id'] . ' der Eingangsrechnung ' . (int)$z['rechnung_id'];
                continue;
            }
            yield 'dateien/eingangsrechnungen/' . (int)$z['rechnung_id'] . '/' . self::sicher((int)$z['id'] . '_' . $d['name']) => $d['inhalt'];
        }
        $reiseBelege = new ReiseBelege($this->pdo, $this->orgId);
        $r = $this->pdo->prepare('SELECT d.id, p.reise_id FROM kbs_reise_belege d JOIN kbs_reise_posten p ON p.id = d.posten_id WHERE d.org_id = ? ORDER BY d.id');
        $r->execute([$this->orgId]);
        foreach ($r->fetchAll() as $z) {
            try {
                $d = $reiseBelege->lesen((int)$z['id']);
            } catch (EingabeFehler) {
                $fehlend[] = 'Beleg ' . (int)$z['id'] . ' der Reise ' . (int)$z['reise_id'];
                continue;
            }
            yield 'dateien/reisebelege/' . (int)$z['reise_id'] . '/' . self::sicher((int)$z['id'] . '_' . $d['name']) => $d['inhalt'];
        }
        $einkauf = ['ausschreibungen' => [new AusschreibungDateien($this->pdo, $this->orgId), 'kbs_einkauf_aus_dateien', 'ausschreibung_id', 'der Ausschreibung'],
            'anfragen' => [new AnfrageDateien($this->pdo, $this->orgId), 'kbs_einkauf_anf_dateien', 'anfrage_id', 'der Anfrage'],
            'bestellungen' => [new BestellungDateien($this->pdo, $this->orgId), 'kbs_einkauf_best_dateien', 'bestellung_id', 'der Bestellung'],
            'vertraege' => [new VertragDateien($this->pdo, $this->orgId), 'kbs_einkauf_vertrag_dateien', 'vertrag_id', 'des Vertrags']];
        foreach ($einkauf as $ordner => [$ablage, $tabelle, $spalte, $wozu]) {
            $r = $this->pdo->prepare("SELECT id, $spalte AS bezug FROM $tabelle WHERE org_id = ? ORDER BY id");
            $r->execute([$this->orgId]);
            foreach ($r->fetchAll() as $z) {
                try {
                    $d = $ablage->lesen((int)$z['id']);
                } catch (EingabeFehler) {
                    $fehlend[] = 'Datei ' . (int)$z['id'] . " $wozu " . (int)$z['bezug'];
                    continue;
                }
                yield "dateien/$ordner/" . (int)$z['bezug'] . '/' . self::sicher((int)$z['id'] . '_' . $d['name']) => $d['inhalt'];
            }
        }
        $archiv = new Archiv($this->pdo, $this->orgId);
        $a = $this->pdo->prepare("SELECT * FROM kbs_archiv WHERE org_id = ? AND status = 'aktiv' ORDER BY id");
        $a->execute([$this->orgId]);
        foreach ($a->fetchAll() as $e) {
            $inhalt = $archiv->inhalt($e);
            if ($inhalt === null) {
                $fehlend[] = 'Archiv ' . $e['archivnummer'] . ': ' . $e['dateiname'];
                continue;
            }
            yield 'dateien/archiv/' . self::sicher($e['archivnummer'] . '_' . $e['dateiname']) => $inhalt;
        }
    }

    /** Anhänge der Notizen, nach derselben Regel wie die Zeilen (PRIVAT). */
    private function notizDateien(array &$fehlend): Generator
    {
        [$wo, $parameter] = $this->auswahl('kbs_notiz_anhaenge');
        $stmt = $this->pdo->prepare("SELECT id, benutzer_id, notiz_id FROM kbs_notiz_anhaenge WHERE $wo ORDER BY id");
        $stmt->execute($parameter);
        foreach ($stmt->fetchAll() as $z) {
            try {
                $anhang = (new Notizen($this->pdo, $this->orgId, (int)$z['benutzer_id']))->anhang((int)$z['id']);
            } catch (EingabeFehler) {
                $fehlend[] = 'Anhang ' . (int)$z['id'] . ' der Notiz ' . (int)$z['notiz_id'];
                continue;
            }
            yield 'dateien/notizen/' . (int)$z['notiz_id'] . '/' . self::sicher((int)$z['id'] . '_' . $anhang['name']) => $anhang['inhalt'];
        }
    }

    /**
     * PDFs aller gestellten und stornierten Rechnungen, einzeln erzeugt (Pfad im ZIP => Inhalt).
     * $storniert erhält die Nummern der stornierten Rechnungen. Scheitert ein PDF, bricht der Export ab.
     */
    private function rechnungPdfs(array &$storniert): Generator
    {
        $rechnungen = new Rechnungen($this->pdo, $this->orgId);
        $stmt = $this->pdo->prepare("SELECT id, nummer, empfaenger, status, art, e_xml FROM kbs_rechnungen WHERE org_id = ? AND status <> 'entwurf' ORDER BY id");
        $stmt->execute([$this->orgId]);
        $vergeben = [];
        foreach ($stmt->fetchAll() as $r) {
            $nummer = (string)$r['nummer'];
            try {
                $pdf = $rechnungen->pdf((int)$r['id']);
            } catch (Throwable $e) {
                throw new RuntimeException("Das PDF der Rechnung $nummer (ID {$r['id']}) lässt sich nicht erzeugen: " . $e->getMessage(), 0, $e);
            }
            // nur die Endung abschneiden: pathinfo() würde einen „/“ in der Nummer als Ordner verstehen
            $name = $nummer === '' ? '' : trim(self::sicher(substr(Rechnungen::dateiname($r), 0, -4)), '.');
            $name = $name !== '' ? $name : 'rechnung-' . (int)$r['id'];
            // Das PDF selbst trägt keinen Stornovermerk, deshalb steht er im Dateinamen (immer am Ende).
            // Eine Stornorechnung hat den Status „storniert“, ist selbst aber nicht aufgehoben
            $zusatz = $r['status'] === 'storniert' && $r['art'] !== 'storno' ? '_storniert' : '';
            while (isset($vergeben[strtolower($name . $zusatz)])) { // ohne Groß-/Kleinschreibung: auch unter Windows entpackbar
                $name .= '-' . (int)$r['id'];
            }
            $vergeben[strtolower($name . $zusatz)] = true;
            if ($zusatz !== '') {
                $storniert[] = $nummer;
            }
            yield "rechnungen-pdf/$name$zusatz.pdf" => $pdf;
            // Die XRechnung so, wie sie beim Stellen entstanden ist
            if ((string)($r['e_xml'] ?? '') !== '') {
                yield "rechnungen-xml/$name$zusatz.xml" => (string)$r['e_xml'];
            }
        }
    }

    /**
     * Schreibt das ZIP nach $ziel. Gibt eine Übersicht zurück: ['tabellen' => [Tabelle => Zeilen], 'dateien' => [Pfade],
     * 'rechnungen' => [Pfade der PDFs], 'fehlend' => [Beschreibungen nicht lesbarer Dateien]]. Bei einem Fehler wird
     * das angefangene ZIP gelöscht.
     */
    public function zipSchreiben(string $ziel): array
    {
        $org = (new Plattform($this->pdo))->organisation($this->orgId);
        if ($org === null) {
            throw new RuntimeException('Organisation nicht gefunden.');
        }
        $zip = new ZipSchreiber($ziel);
        $uebersicht = ['tabellen' => [], 'dateien' => [], 'rechnungen' => [], 'fehlend' => []];
        $storniert = [];
        try {
            foreach ($this->tabellen() as $i => $tabelle) {
                $nr = sprintf('%02d_%s', $i + 1, $tabelle);
                $sql = $this->sql($tabelle);
                $uebersicht['tabellen'][$tabelle] = $sql['zeilen'];
                $zip->hinzufuegen("sql/$nr.sql", $sql['inhalt']);
                unset($sql);
                $zip->hinzufuegen("csv/$nr.csv", $this->csv($tabelle));
            }
            foreach ($this->rechnungPdfs($storniert) as $pfad => $inhalt) {
                $zip->hinzufuegen($pfad, $inhalt);
                $uebersicht['rechnungen'][] = $pfad;
            }
            foreach ($this->dateiEintraege($uebersicht['fehlend']) as $pfad => $inhalt) {
                $zip->hinzufuegen($pfad, $inhalt);
                $uebersicht['dateien'][] = $pfad;
            }
            $zip->hinzufuegen('LIESMICH.txt', $this->liesmich($org, $uebersicht, $storniert));
            $zip->schliessen();
        } catch (Throwable $e) {
            try {
                $zip->schliessen();
            } catch (Throwable) {
                // der ursprüngliche Fehler zählt
            }
            @unlink($ziel);
            throw $e;
        }
        return $uebersicht;
    }

    private function liesmich(array $org, array $u, array $storniert): string
    {
        $z = [];
        foreach ($u['tabellen'] as $t => $n) {
            $z[] = sprintf('  %-28s %6d Zeilen', $t, $n);
        }
        $liste = static fn(array $pfade): string => implode("\r\n", $pfade === [] ? ['  (keine)'] : array_map(static fn($p) => '  ' . $p, $pfade));
        $fehlt = $u['fehlend'] === [] ? '' : "Nicht exportiert\r\n----------------\r\n"
            . "ACHTUNG: Diese Dateien sind verzeichnet, ließen sich aber auf dem Server nicht lesen und fehlen im Export:\r\n"
            . $liste($u['fehlend']) . "\r\n\r\n";
        return "KI Business Suite – Datenexport\r\n"
            . "================================\r\n\r\n"
            . 'Organisation: ' . $org['name'] . "\r\n"
            . 'Erstellt am:  ' . date('d.m.Y, H:i') . " Uhr\r\n\r\n"
            . "Aufbewahrung\r\n------------\r\n"
            . "Für Ihre gesetzlichen Aufbewahrungspflichten (z. B. nach Handels- und Steuerrecht) sind Sie selbst\r\n"
            . "verantwortlich. Bitte bewahren Sie diesen Export sicher auf – nach der Löschung der Daten in der Suite lässt er\r\n"
            . "sich nicht erneut erzeugen.\r\n\r\n"
            . $fehlt
            . "Inhalt\r\n------\r\n"
            . "sql/             Je Tabelle eine SQL-Datei (MySQL/MariaDB, UTF-8) mit der Tabellenstruktur und allen Zeilen\r\n"
            . "                 dieser Organisation. Die Werte sind entschlüsselt (in der Suite liegen sie verschlüsselt).\r\n"
            . "                 Beträge stehen in Cent. Import in eine leere Datenbank in der Reihenfolge der Nummern, z. B.:\r\n"
            . "                 mysql -u BENUTZER -p DATENBANK < sql/01_kbs_organisationen.sql\r\n"
            . "csv/             Dieselben Tabellen zum Öffnen in Excel (UTF-8, Trennzeichen Semikolon). Beträge stehen in Cent.\r\n"
            . "                 Texte, die Excel als Formel lesen würde, beginnen mit einem Hochkomma.\r\n"
            . "rechnungen-pdf/  Alle gestellten und stornierten Rechnungen als PDF (ohne Entwürfe), beim Export aus den\r\n"
            . "                 gespeicherten Daten mit den aktuellen Angaben der Organisation erzeugt. Stornierte Rechnungen\r\n"
            . "                 erkennt man am Zusatz „_storniert“ im Dateinamen; im PDF selbst steht kein Stornovermerk.\r\n"
            . ($storniert === [] ? '' : '                 Storniert: ' . implode(', ', $storniert) . "\r\n")
            . "rechnungen-xml/  Die E-Rechnungen (XRechnung, XML), unverändert wie beim Erzeugen gespeichert.\r\n"
            . "dateien/         Hochgeladene und archivierte Dateien im Originalformat (Logo, Briefpapier, Profilbilder, Personaldokumente,\r\n"
            . "                 Anhänge der Rechnungen, Archiv – darin auch die Anhänge der Wissensdatenbank).\r\n"
            . "wissen/          Artikel der Wissensdatenbank als Markdown, je Kategorie ein Ordner (Zusatz „_entwurf“ bzw.\r\n"
            . "                 „_vorgelegt“: noch nicht veröffentlichte Fassung).\r\n\r\n"
            . "Nicht enthalten (aus Sicherheitsgründen): Passwörter der Benutzer (Spalte passwort_hash ist leer),\r\n"
            . "interne Schlüssel der Suite und der hinterlegte API-Schlüssel des KI-Anbieters.\r\n\r\n"
            . match ($this->nurBenutzer) {
                null => '',
                self::NIEMAND => "Verläufe des KI-Assistenten sind privat und in diesem Export nicht enthalten.\r\n\r\n",
                default => "Verläufe des KI-Assistenten sind privat: Enthalten sind nur die eigenen des Benutzers, der diesen Export\r\n"
                    . "heruntergeladen hat.\r\n\r\n",
            }
            . "Tabellen\r\n--------\r\n" . implode("\r\n", $z) . "\r\n\r\n"
            . "Rechnungen (PDF und XML)\r\n------------------------\r\n" . $liste($u['rechnungen']) . "\r\n\r\n"
            . "Dateien\r\n-------\r\n" . $liste($u['dateien']) . "\r\n";
    }
}
