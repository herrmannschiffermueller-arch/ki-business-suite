<?php
declare(strict_types=1);

/**
 * Sicherung der Daten einer Organisation beim Abmelden und Zurückspielen (Einstellungen → Datensicherung).
 *
 * Je Organisation ein Ordner db-sql-exports/<org_id>/ mit verschlüsselten Dateien (*.bin) und der Liste
 * liste.json. Eine Datei enthält den vollständigen Stand aller Tabellen aus SICHERN, so wie er in der Datenbank
 * steht (verschlüsselte Spalten bleiben verschlüsselt), und wird nur angelegt, wenn sich etwas geändert hat.
 * Aufbau: Kennung „KBSS1\n“, Salz (32), Nonce (12), Prüfwert (16), AES-256-GCM(gzip(serialize(Stand))).
 *
 * Nie gesichert und nie zurückgesetzt (GESCHUETZT): Organisation und Vertrag, Benutzerkonten, Zugänge zu Diensten,
 * Archiv, Nummernzähler (sonst würden Rechnungs- und Archivnummern doppelt vergeben), Marketing-Sperrliste,
 * bereits bearbeitete Posteingangsmails, verschickte Fristerinnerungen und kurzlebige Vormerkungen. Hochgeladene Dateien werden nicht gesichert.
 *
 * Nach dem Zurückspielen sind die Automatisierungen angehalten (Datei „pausiert“), währenddessen sind die
 * anderen Benutzer gesperrt (Datei „sperre“). Jede neue kbs_-Tabelle gehört in SICHERN oder GESCHUETZT.
 */
final class Datensicherung
{
    public const SICHERN = [
        'kbs_kontakte', 'kbs_crm_chancen', 'kbs_crm_historie', 'kbs_crm_aktivitaeten', 'kbs_crm_phasen',
        'kbs_ppm_bereiche', 'kbs_projekte', 'kbs_aufgaben', 'kbs_zeiten', 'kbs_ppm_meilensteine', 'kbs_ppm_risiken',
        'kbs_ppm_ressourcen', 'kbs_agil_projekte', 'kbs_rechnungen', 'kbs_rechnung_positionen', 'kbs_rechnung_anhaenge',
        'kbs_rechnung_briefpapier', 'kbs_rechnung_vorlagen',
        'kbs_euer_konten', 'kbs_euer_kategorien', 'kbs_euer_buchungen', 'kbs_dp_konten', 'kbs_dp_jahre', 'kbs_dp_buchungen',
        'kbs_dp_zeilen', 'kbs_dp_anlagen', 'kbs_dp_anlagen_buchungen', 'kbs_euer_anlagen_jahre', 'kbs_fibu_abschluesse', 'kbs_dauerbuchungen', 'kbs_dauerbuchungen_laeufe',
        'kbs_agent_nachrichten', 'kbs_mkt_kampagnen', 'kbs_mkt_empfaenger', 'kbs_mkt_webseiten', 'kbs_mitglieder', 'kbs_mitglieder_beitraege',
        'kbs_fahrt_einstellungen', 'kbs_fahrzeuge', 'kbs_fahrer', 'kbs_fahrten',
        'kbs_reise_einstellungen', 'kbs_reisen', 'kbs_reise_posten', 'kbs_reise_belege', 'kbs_personal_einstellungen',
        'kbs_mitarbeiter', 'kbs_abwesenheiten', 'kbs_lohnlaeufe', 'kbs_personal_dokumente',
        'kbs_workflow_laeufe', 'kbs_workflow_schritte', 'kbs_workflow_definitionen', 'kbs_workflow_vorlagen_vergeben',
        'kbs_posteingang_regeln', 'kbs_lieferanten_bewertungen', 'kbs_debitoren_bewertungen', 'kbs_einkauf_anfragen', 'kbs_einkauf_angebote',
        'kbs_einkauf_vertraege', 'kbs_einkauf_eingangsrechnungen', 'kbs_einkauf_er_dateien', 'kbs_einkauf_bestellungen',
        'kbs_einkauf_bestellpositionen', 'kbs_einkauf_wareneingaenge', 'kbs_einkauf_ausschreibungen', 'kbs_einkauf_bieter',
        'kbs_einkauf_aus_dateien', 'kbs_einkauf_anf_dateien', 'kbs_einkauf_best_dateien', 'kbs_einkauf_vertrag_dateien',
        'kbs_ctl_budgets', 'kbs_ctl_budget_werte', 'kbs_ctl_ziele', 'kbs_ctl_kostensaetze', 'kbs_ctl_einstellungen',
        'kbs_ctl_projektplaene', 'kbs_wissen_kategorien', 'kbs_wissen_artikel', 'kbs_wissen_fassungen',
        'kbs_wissen_anhaenge', 'kbs_wissen_verweise', 'kbs_wissen_index', 'kbs_wissen_einstellungen',
        'kbs_wissen_dokumente', 'kbs_wissen_abschnitte', 'kbs_wissen_abschnitt_index', 'kbs_notizen',
        'kbs_notiz_anhaenge', 'kbs_todos', 'kbs_todo_einstellungen', 'kbs_tabellen', 'kbs_dokumente',
        'kbs_briefe', 'kbs_brief_versand', 'kbs_brief_vorlagen', 'kbs_brief_papier', 'kbs_termine',
    ];

    public const GESCHUETZT = [
        'kbs_organisationen', 'kbs_benutzer', 'kbs_archiv', 'kbs_archiv_protokoll', 'kbs_archiv_kette', 'kbs_zaehler',
        'kbs_mkt_sperrliste', 'kbs_mkt_werbestatus', 'kbs_mkt_vorschlaege', 'kbs_mail_zugaenge', 'kbs_agent_zugaenge', 'kbs_konnektor_apps',
        'kbs_konnektor_verbindungen', 'kbs_agent_persoenlich', 'kbs_kalender', 'kbs_agent_freigaben',
        'kbs_agent_uploads', 'kbs_agent_medien', 'kbs_posteingang_treffer', 'kbs_mkt_webanfragen', 'kbs_wissen_protokoll', 'kbs_personal_erinnert', 'kbs_termin_erinnert',
        'kbs_einkauf_ueberweisungen', 'kbs_einkauf_ueberweisungsdateien',
    ];

    /** Anzeigename eines Bereichs nach Tabellenanfang (ohne „kbs_“), längster Treffer zuerst. */
    private const BEREICHE = [
        'einkauf' => 'Einkauf', 'lieferanten' => 'Einkauf', 'kontakte' => 'Kontakte', 'crm' => 'CRM',
        'ppm' => 'Projekte', 'projekte' => 'Projekte', 'aufgaben' => 'Projekte', 'zeiten' => 'Projekte',
        'agil' => 'Agile Projekte', 'rechnung' => 'Rechnungen', 'euer' => 'Buchhaltung', 'dp' => 'Buchhaltung',
        'dauerbuchungen' => 'Buchhaltung', 'fibu' => 'Buchhaltung', 'agent' => 'KI-Assistent', 'mkt' => 'Marketing', 'mitglieder' => 'Mitglieder',
        'fahr' => 'Fahrtenbuch', 'personal' => 'Personal', 'mitarbeiter' => 'Personal', 'abwesenheiten' => 'Personal',
        'lohnlaeufe' => 'Personal', 'workflow' => 'Workflows', 'posteingang' => 'Workflows', 'ctl' => 'Controlling',
        'wissen' => 'Wissen', 'notiz' => 'Notizen und To-dos', 'todo' => 'Notizen und To-dos', 'tabellen' => 'Tabellen', 'dokumente' => 'Dokumente',
        'brief' => 'Geschäftsbriefe', 'termin' => 'Kalender',
    ];

    /** Tabellen mit Dateien auf dem Server: Tabelle => [Ordner unter daten/, Unterordner je Organisation]. */
    private const DATEIEN = [
        'kbs_rechnung_anhaenge' => ['rechnung-anhaenge', true], 'kbs_notiz_anhaenge' => ['notiz-anhaenge', true],
        'kbs_einkauf_er_dateien' => ['eingangsrechnung-dateien', true], 'kbs_einkauf_anf_dateien' => ['anfrage-dateien', true],
        'kbs_einkauf_aus_dateien' => ['ausschreibung-dateien', true], 'kbs_einkauf_best_dateien' => ['bestellung-dateien', true],
        'kbs_einkauf_vertrag_dateien' => ['vertrag-dateien', true], 'kbs_personal_dokumente' => ['personal', false],
        'kbs_rechnung_briefpapier' => ['briefpapier', true],
        'kbs_brief_versand' => ['briefe', true], 'kbs_brief_papier' => ['brief-papier', true],
        'kbs_reise_belege' => ['reise-belege', true],
    ];

    /** Laufende Stände der Postfachprüfung: bleiben beim Zurückspielen erhalten und zählen nicht als Änderung. */
    private const ZEIGER = ['kbs_posteingang_regeln' => ['uid_gueltig', 'letzte_uid', 'geprueft_am'],
        'kbs_mkt_webseiten' => ['uid_gueltig', 'letzte_uid', 'geprueft_am']];

    private const KENNUNG = "KBSS1\n";
    private const SPERRE_SEKUNDEN = 900;
    private const TAGE = 30;
    private const NEUESTE = 10;

    private static ?string $basis = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    public static function setzeBasis(?string $ordner): void
    {
        self::$basis = $ordner !== null ? rtrim($ordner, '/\\') : null;
    }

    public static function basis(): string
    {
        return self::$basis ?? KBS_WURZEL . '/db-sql-exports';
    }

    private static function ordner(int $orgId): string
    {
        return self::basis() . '/' . $orgId;
    }

    private static function anlegen(int $orgId): string
    {
        $ordner = self::ordner($orgId);
        if (!is_dir($ordner) && !@mkdir($ordner, 0770, true) && !is_dir($ordner)) {
            throw new RuntimeException('Der Ordner für die Datensicherung kann nicht angelegt werden.');
        }
        $schutz = self::basis() . '/.htaccess';
        if (!is_file($schutz)) {
            file_put_contents($schutz, "Require all denied\n");
        }
        return $ordner;
    }

    /** Beim Abmelden: sichert, nachdem die Antwort an den Browser gegangen ist. Fehler landen nur im Protokoll. */
    public static function nachAbmeldung(int $orgId, int $benutzerId): void
    {
        if (PHP_SAPI === 'cli' || $orgId <= 0) {
            return;
        }
        ignore_user_abort(true);
        register_shutdown_function(static function () use ($orgId, $benutzerId): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                @set_time_limit(120);
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close(); // die nächste Seite wartet sonst auf die Sicherung
                }
                $stmt = db()->prepare('SELECT name FROM kbs_benutzer WHERE id = ? AND org_id = ?');
                $stmt->execute([$benutzerId, $orgId]);
                (new self(db(), $orgId))->sichern((string)($stmt->fetchColumn() ?: 'unbekannt'));
            } catch (Throwable $e) {
                error_log('Datensicherung Organisation ' . $orgId . ': ' . $e->getMessage());
            }
        });
    }

    /**
     * Sichert den Stand, wenn er sich von der letzten Sicherung unterscheidet (oder $immer).
     * @return ?array der neue Listeneintrag, null ohne Änderung
     */
    public function sichern(string $wer, string $art = 'abmeldung', ?int $zeit = null, bool $immer = false): ?array
    {
        return $this->gesperrt(function () use ($wer, $art, $zeit, $immer): ?array {
            $zeit ??= time();
            $stand = $this->standLesen();
            $hashes = [];
            foreach ($stand as $tabelle => $t) {
                $hashes[$tabelle] = self::hash($tabelle, $t);
            }
            $liste = $this->liste();
            $letzte = $liste[0]['hashes'] ?? null;
            $geaendert = [];
            foreach ($hashes as $tabelle => $hash) {
                if ($letzte === null ? $stand[$tabelle]['zeilen'] !== [] : ($letzte[$tabelle] ?? null) !== $hash) {
                    $geaendert[self::bereich($tabelle)] = true;
                }
            }
            if (!$immer && $geaendert === []) {
                return null;
            }
            $ordner = self::anlegen($this->orgId);
            $datei = bin2hex(random_bytes(16)) . '.bin';
            if (file_put_contents("$ordner/$datei.teil", $this->verschluesseln($stand)) === false || !rename("$ordner/$datei.teil", "$ordner/$datei")) {
                throw new RuntimeException('Die Sicherung kann nicht geschrieben werden.');
            }
            ksort($geaendert);
            $eintrag = ['datei' => $datei, 'zeit' => $zeit, 'wer' => $wer, 'art' => $art,
                'bereiche' => array_keys($geaendert), 'hashes' => $hashes];
            array_unshift($liste, $eintrag);
            $behalten = self::ausduennen($liste, $zeit);
            $this->listeSchreiben($behalten);
            foreach (array_diff(array_column($liste, 'datei'), array_column($behalten, 'datei')) as $alt) {
                @unlink("$ordner/$alt");
            }
            return $eintrag;
        });
    }

    /** Sicherungen der Organisation, neueste zuerst. */
    public function liste(): array
    {
        $pfad = self::ordner($this->orgId) . '/liste.json';
        $liste = is_file($pfad) ? json_decode((string)file_get_contents($pfad), true) : [];
        return is_array($liste) ? $liste : [];
    }

    private function listeSchreiben(array $liste): void
    {
        $pfad = self::ordner($this->orgId) . '/liste.json';
        file_put_contents("$pfad.teil", json_encode(array_values($liste), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        rename("$pfad.teil", $pfad);
    }

    /**
     * Die neuesten 10 bleiben, ältere nur als jeweils letzte ihres Tages und höchstens 30 Tage; die neueste immer.
     * @param array $liste neueste zuerst
     */
    public static function ausduennen(array $liste, int $jetzt): array
    {
        $behalten = [];
        $tage = [];
        foreach (array_values($liste) as $i => $e) {
            $tag = date('Y-m-d', (int)$e['zeit']);
            if ($i === 0 || ($e['zeit'] >= $jetzt - self::TAGE * 86400 && ($i < self::NEUESTE || !isset($tage[$tag])))) {
                $behalten[] = $e;
            }
            $tage[$tag] = true;
        }
        return $behalten;
    }

    /** Was beim Zurückspielen passiert, je Bereich: danach angelegt (geht verloren), geändert, gelöscht (kommt wieder). */
    public function vorschau(string $datei): array
    {
        $stand = $this->laden($datei);
        $jetzt = $this->standLesen();
        $aus = [];
        foreach ($stand as $tabelle => $t) {
            $alt = self::nachSchluessel($tabelle, $t);
            $neu = self::nachSchluessel($tabelle, $jetzt[$tabelle]);
            $bereich = self::bereich($tabelle);
            $z = ['neu' => count(array_diff_key($neu, $alt)), 'geloescht' => count(array_diff_key($alt, $neu)),
                'geaendert' => count(array_filter(array_intersect_key($alt, $neu), fn($wert, $k) => $wert !== $neu[$k], ARRAY_FILTER_USE_BOTH))];
            if (array_sum($z) === 0 || str_contains($tabelle, '_index') || $tabelle === 'kbs_wissen_abschnitte') {
                continue;
            }
            foreach ($z as $art => $anzahl) {
                $aus[$bereich][$art] = ($aus[$bereich][$art] ?? 0) + $anzahl;
            }
        }
        ksort($aus);
        return $aus;
    }

    /**
     * Spielt eine Sicherung zurück. Vorher wird der aktuelle Stand gesichert; scheitert etwas, bleibt alles, wie es ist.
     * @return string[] Namen der Dateien, die zu wiederhergestellten Einträgen auf dem Server fehlen
     */
    public function zurueckspielen(string $datei, string $wer, int $benutzerId): array
    {
        $stand = $this->laden($datei);
        $this->passtZurDatenbank($stand);
        $ordner = self::anlegen($this->orgId);
        file_put_contents("$ordner/sperre", (string)$benutzerId);
        try {
            $fehlend = $this->fehlendeDateien($stand); // vor dem Einspielen: danach darf nichts mehr scheitern
            $this->sichern($wer, 'vor-zurueckspielen', null, true);
            $this->einspielen($stand);
            Db::erNummernNachvergeben($this->pdo);
            file_put_contents("$ordner/pausiert", date('Y-m-d H:i:s'));
            try {
                WorkflowVorlagen::nachlegen($this->pdo, $this->orgId); // Vorlagen, die es beim Sichern noch nicht gab
            } catch (Throwable $e) {
                error_log('Workflow-Vorlagen nach dem Zurückspielen: ' . $e->getMessage()); // der Stand ist eingespielt, das zählt
            }
        } finally {
            @unlink("$ordner/sperre");
        }
        return $fehlend;
    }

    /** Läuft gerade ein Zurückspielen durch jemand anderen? Eine liegen gebliebene Sperre verfällt nach 15 Minuten. */
    public static function gesperrtFuer(int $orgId, int $benutzerId): bool
    {
        $pfad = self::ordner($orgId) . '/sperre';
        clearstatcache(true, $pfad);
        return is_file($pfad) && filemtime($pfad) > time() - self::SPERRE_SEKUNDEN && (int)file_get_contents($pfad) !== $benutzerId;
    }

    public static function pausiert(int $orgId): bool
    {
        return is_file(self::ordner($orgId) . '/pausiert');
    }

    public static function fortsetzen(int $orgId): void
    {
        @unlink(self::ordner($orgId) . '/pausiert');
    }

    /** Beim Löschen einer Organisation. */
    public static function entfernen(int $orgId): void
    {
        $ordner = self::ordner($orgId);
        if ($orgId > 0 && is_dir($ordner)) {
            array_map(unlink(...), array_filter(glob("$ordner/*") ?: [], is_file(...)));
            @rmdir($ordner);
        }
    }

    public static function bereich(string $tabelle): string
    {
        $name = substr($tabelle, 4);
        $treffer = '';
        foreach (self::BEREICHE as $anfang => $bereich) {
            if (str_starts_with($name, $anfang) && strlen($anfang) > strlen($treffer)) {
                $treffer = $anfang;
            }
        }
        return self::BEREICHE[$treffer] ?? $name;
    }

    // ---------------------------------------------------------------- Datenbank

    /** Arbeitet mit den Rohwerten: ohne die automatische Entschlüsselung der Suite (TresorStatement). */
    private function roh(callable $f): mixed
    {
        $vorher = $this->pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        try {
            return $f();
        } finally {
            $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $vorher);
        }
    }

    private function zeilen(string $sql, array $parameter = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parameter);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Bedingung für die Zeilen der Organisation; dieselbe gilt beim Lesen und beim Löschen. */
    private function auswahl(string $tabelle): string
    {
        if (isset(OrgExport::UEBER_ELTERN[$tabelle])) {
            [$spalte, $eltern] = OrgExport::UEBER_ELTERN[$tabelle];
            return "`$spalte` IN (SELECT id FROM `$eltern` WHERE org_id = ?)";
        }
        return 'org_id = ?';
    }

    /** Spalten (ohne berechnete) und Primärschlüssel einer Tabelle. */
    private function aufbau(string $tabelle): array
    {
        $spalten = $schluessel = [];
        foreach ($this->zeilen("SHOW COLUMNS FROM `$tabelle`") as $s) {
            if (!str_contains(strtoupper((string)$s['Extra']), 'VIRTUAL') && !str_contains(strtoupper((string)$s['Extra']), 'STORED')) {
                $spalten[] = $s['Field'];
            }
            if ($s['Key'] === 'PRI') {
                $schluessel[] = $s['Field'];
            }
        }
        return [$spalten, $schluessel];
    }

    private function pruefeZuordnung(): void
    {
        $alle = array_column($this->zeilen("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'kbs\\_%'"), 't');
        $offen = array_diff($alle, self::SICHERN, self::GESCHUETZT, OrgExport::GLOBAL);
        if ($offen !== []) {
            throw new RuntimeException('Datensicherung: Tabelle ohne Zuordnung: ' . implode(', ', $offen));
        }
    }

    /** Stand aller Tabellen aus SICHERN, in sich stimmig (eine Lesetransaktion). */
    private function standLesen(): array
    {
        // Der ganze Stand liegt im Speicher (rund 4 KB je Zeile bei Sichern und Vergleichen): Grenze anheben, nie senken
        $grenze = (string)ini_get('memory_limit');
        if ($grenze !== '-1' && function_exists('ini_parse_quantity') && ini_parse_quantity($grenze) < 512 * 1024 ** 2) {
            @ini_set('memory_limit', '512M');
        }
        return $this->roh(function (): array {
            $this->pruefeZuordnung();
            $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            try {
                $stand = [];
                foreach (self::SICHERN as $tabelle) {
                    [$spalten, $schluessel] = $this->aufbau($tabelle);
                    $liste = implode(', ', array_map(fn($s) => "`$s`", $spalten));
                    $folge = implode(', ', array_map(fn($s) => "`$s`", $schluessel ?: $spalten));
                    $stmt = $this->pdo->prepare("SELECT $liste FROM `$tabelle` WHERE " . $this->auswahl($tabelle) . " ORDER BY $folge");
                    $stmt->execute([$this->orgId]);
                    $stand[$tabelle] = ['spalten' => $spalten, 'schluessel' => $schluessel, 'zeilen' => $stmt->fetchAll(PDO::FETCH_NUM)];
                }
                return $stand;
            } finally {
                $this->pdo->exec('COMMIT');
            }
        });
    }

    private static function hash(string $tabelle, array $t): string
    {
        return hash('sha256', serialize([$t['spalten'], self::nachSchluessel($tabelle, $t)]));
    }

    /** Zeilen nach Primärschlüssel, ohne die laufenden Zeiger. */
    private static function nachSchluessel(string $tabelle, array $t): array
    {
        $aus = [];
        foreach ($t['zeilen'] as $werte) {
            $z = array_combine($t['spalten'], $werte);
            $schluessel = implode('|', array_map(fn($s) => (string)$z[$s], $t['schluessel'] ?: $t['spalten']));
            $aus[$schluessel] = serialize(array_diff_key($z, array_flip(self::ZEIGER[$tabelle] ?? [])));
        }
        return $aus;
    }

    /** Eine Sicherung aus der Zeit vor einem Update passt, solange keine ihrer Tabellen oder Spalten fehlt. */
    private function passtZurDatenbank(array $stand): void
    {
        $this->roh(function () use ($stand): void {
            $this->pruefeZuordnung();
            foreach ($stand as $tabelle => $t) {
                if (!in_array($tabelle, self::SICHERN, true) || array_diff($t['spalten'], $this->aufbau($tabelle)[0]) !== []) {
                    throw new EingabeFehler('Diese Sicherung passt nach einem Update der Suite nicht mehr zur Datenbank und wurde nicht eingespielt.');
                }
            }
        });
    }

    private function einspielen(array $stand): void
    {
        $this->roh(function () use ($stand): void {
            // Ohne Fremdschlüsselprüfung: Sonst risse das Löschen geschützte Zeilen mit (ON DELETE CASCADE). Verwaiste
            // Verweise räumt verweiseBereinigen() danach auf.
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $this->pdo->beginTransaction();
            try {
                $zeiger = [];
                foreach (array_keys(self::ZEIGER) as $tabelle) {
                    foreach ($this->zeilen("SELECT id, uid_gueltig, letzte_uid, geprueft_am FROM `$tabelle` WHERE org_id = ?", [$this->orgId]) as $r) {
                        $zeiger[$tabelle][(int)$r['id']] = $r;
                    }
                }
                // Was inzwischen verschickt wurde, bleibt verschickt – sonst ginge dieselbe Mail ein zweites Mal raus
                $mails = $this->zeilen("SELECT id, gesendet_am, followup_am FROM kbs_mkt_empfaenger WHERE org_id = ? AND status = 'gesendet'", [$this->orgId]);
                $kampagnen = $this->zeilen("SELECT id, gesendet_am FROM kbs_mkt_kampagnen WHERE org_id = ? AND status = 'versendet'", [$this->orgId]);
                // Welche Überweisungen jetzt gebucht sind: nur sie dürfen wieder offen werden, wenn die Buchung im Stand fehlt
                $gebuchte = array_column($this->zeilen('SELECT u.id FROM kbs_einkauf_ueberweisungen u JOIN kbs_einkauf_eingangsrechnungen r ON r.id = u.rechnung_id AND r.org_id = u.org_id
                    WHERE u.org_id = ? AND (r.euer_buchung_id IS NOT NULL OR r.dp_buchung_id IS NOT NULL)', [$this->orgId]), 'id');
                // Zuerst die Zeilen, die nur über ihre Elterntabelle zur Organisation gehören
                $reihe = array_unique([...array_keys(OrgExport::UEBER_ELTERN), ...array_keys($stand)]);
                foreach ($reihe as $tabelle) {
                    if (isset($stand[$tabelle])) {
                        $this->pdo->prepare("DELETE FROM `$tabelle` WHERE " . $this->auswahl($tabelle))->execute([$this->orgId]);
                    }
                }
                foreach ($stand as $tabelle => $t) {
                    $liste = implode(', ', array_map(fn($s) => "`$s`", $t['spalten']));
                    $platz = '(' . implode(', ', array_fill(0, count($t['spalten']), '?')) . ')';
                    foreach (array_chunk($t['zeilen'], 100) as $block) {
                        // Die Sicherung enthält Rohwerte; sie gehen unverändert zurück
                        $this->roh(fn() => $this->pdo->prepare("INSERT INTO `$tabelle` ($liste) VALUES " . implode(', ', array_fill(0, count($block), $platz)))
                            ->execute(array_merge(...$block)));
                    }
                }
                foreach (array_keys(self::ZEIGER) as $tabelle) {
                    foreach ($this->zeilen("SELECT id FROM `$tabelle` WHERE org_id = ?", [$this->orgId]) as $r) {
                        $z = $zeiger[$tabelle][(int)$r['id']] ?? null;
                        if ($z !== null) {
                            $this->pdo->prepare("UPDATE `$tabelle` SET uid_gueltig = ?, letzte_uid = ?, geprueft_am = ? WHERE id = ?")
                                ->execute([$z['uid_gueltig'], $z['letzte_uid'], $z['geprueft_am'], $r['id']]);
                        } else {
                            // Wiederhergestellte Regel ohne bekannten Stand: bleibt aus, sonst verschickte sie alte Mails erneut
                            $this->pdo->prepare("UPDATE `$tabelle` SET aktiv = 0 WHERE id = ?")->execute([$r['id']]);
                        }
                    }
                }
                foreach ($mails as $m) {
                    $this->pdo->prepare("UPDATE kbs_mkt_empfaenger SET status = 'gesendet', gesendet_am = ?, followup_am = COALESCE(?, followup_am) WHERE id = ? AND org_id = ?")
                        ->execute([$m['gesendet_am'], $m['followup_am'], $m['id'], $this->orgId]);
                }
                foreach ($kampagnen as $k) {
                    $this->pdo->prepare("UPDATE kbs_mkt_kampagnen SET status = 'versendet', gesendet_am = ? WHERE id = ? AND org_id = ?")
                        ->execute([$k['gesendet_am'], $k['id'], $this->orgId]);
                }
                $this->verweiseBereinigen();
                // Überweisungen bleiben erhalten: Was der zurückgespielte Stand nicht mehr als bezahlt oder gebucht kennt, ist wieder offen.
                // Eine schon vorher von Hand gelöschte Buchung bleibt erledigt, sonst würde doppelt gebucht
                $war = $gebuchte === [] ? '0' : 'u.id IN (' . implode(',', array_map('intval', $gebuchte)) . ')';
                $this->pdo->prepare("UPDATE kbs_einkauf_ueberweisungen u
                    LEFT JOIN kbs_einkauf_eingangsrechnungen r ON r.id = u.rechnung_id AND r.org_id = u.org_id
                    SET u.gebucht_am = NULL
                    WHERE u.org_id = ? AND (r.id IS NULL OR r.status <> 'bezahlt'
                        OR ($war AND r.euer_buchung_id IS NULL AND r.dp_buchung_id IS NULL))")->execute([$this->orgId]);
                $this->pdo->commit();
            } catch (Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            } finally {
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        });
    }

    /** Verweise auf Zeilen, die es nicht (mehr) gibt, z. B. auf inzwischen gelöschte Benutzer: leeren oder Zeile entfernen. */
    private function verweiseBereinigen(): void
    {
        $verweise = $this->zeilen("SELECT k.TABLE_NAME AS kind, k.COLUMN_NAME AS spalte, k.REFERENCED_TABLE_NAME AS eltern,
                k.REFERENCED_COLUMN_NAME AS ziel, c.IS_NULLABLE AS leer
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
            WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME LIKE 'kbs\\_%' AND k.REFERENCED_TABLE_NAME IS NOT NULL
              AND k.COLUMN_NAME <> 'org_id'");
        $mitOrg = array_flip(array_column($this->zeilen("SELECT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'org_id'"), 't'));
        do {
            $anzahl = 0;
            foreach ($verweise as $v) {
                if (!isset($mitOrg[$v['kind']])) {
                    continue; // Zeilen ohne org_id kommen nur zusammen mit ihren Eltern aus der Sicherung
                }
                $von = "`{$v['kind']}` k LEFT JOIN `{$v['eltern']}` e ON e.`{$v['ziel']}` = k.`{$v['spalte']}`";
                $wo = "k.org_id = ? AND k.`{$v['spalte']}` IS NOT NULL AND e.`{$v['ziel']}` IS NULL";
                $stmt = $this->pdo->prepare($v['leer'] === 'YES'
                    ? "UPDATE $von SET k.`{$v['spalte']}` = NULL WHERE $wo"
                    : "DELETE k FROM $von WHERE $wo");
                $stmt->execute([$this->orgId]);
                $anzahl += $stmt->rowCount();
            }
        } while ($anzahl > 0);
        // Ein privater Termin ohne Besitzer (Benutzer inzwischen gelöscht) wäre für niemanden sichtbar oder löschbar
        $this->pdo->prepare('DELETE FROM kbs_termine WHERE org_id = ? AND benutzer_id IS NULL AND freigegeben = 0')->execute([$this->orgId]);
    }

    /** @return string[] */
    private function fehlendeDateien(array $stand): array
    {
        $fehlend = [];
        foreach (self::DATEIEN as $tabelle => [$ordner, $jeOrg]) {
            $t = $stand[$tabelle] ?? null;
            if ($t === null || !in_array('datei', $t['spalten'], true)) {
                continue;
            }
            foreach ($t['zeilen'] as $werte) {
                $z = array_combine($t['spalten'], $werte);
                if ((string)$z['datei'] !== '' && !is_file(KBS_WURZEL . "/daten/$ordner/" . ($jeOrg ? $this->orgId . '/' : '') . $z['datei'])) {
                    // Briefpapier hat keinen eigenen Namen
                    $name = ['kbs_rechnung_briefpapier' => 'Briefpapier', 'kbs_brief_papier' => 'Briefpapier', 'kbs_brief_versand' => 'Versendeter Brief'][$tabelle]
                        ?? Tresor::auf($z['name'] ?? $z['titel'] ?? null);
                    $fehlend[] = self::bereich($tabelle) . ': ' . ((string)$name !== '' ? (string)$name : 'Datei ohne Namen');
                }
            }
        }
        return $fehlend;
    }

    // ---------------------------------------------------------------- Dateien

    private function schluessel(string $salz): string
    {
        return hash_hkdf('sha256', APP_SCHLUESSEL, 32, 'kbs-datensicherung|v1', $salz);
    }

    private function verschluesseln(array $stand): string
    {
        $salz = random_bytes(32);
        $nonce = random_bytes(12);
        $pruefwert = '';
        $geheim = openssl_encrypt((string)gzencode(serialize($stand)), 'aes-256-gcm', $this->schluessel($salz), OPENSSL_RAW_DATA,
            $nonce, $pruefwert, self::KENNUNG . $this->orgId, 16);
        if ($geheim === false) {
            throw new RuntimeException('Verschlüsselung der Sicherung fehlgeschlagen.');
        }
        return self::KENNUNG . $salz . $nonce . $pruefwert . $geheim;
    }

    /** Nur Dateien aus der eigenen Liste; die Organisation steckt in den geprüften Zusatzdaten. */
    private function laden(string $datei): array
    {
        $fehler = new EingabeFehler('Die Sicherung ist nicht (mehr) vorhanden oder beschädigt.');
        if (!in_array($datei, array_column($this->liste(), 'datei'), true)) {
            throw $fehler;
        }
        $inhalt = @file_get_contents(self::ordner($this->orgId) . '/' . $datei);
        if ($inhalt === false || strlen($inhalt) < 66 || !str_starts_with($inhalt, self::KENNUNG)) {
            throw $fehler;
        }
        $klar = openssl_decrypt(substr($inhalt, 66), 'aes-256-gcm', $this->schluessel(substr($inhalt, 6, 32)), OPENSSL_RAW_DATA,
            substr($inhalt, 38, 12), substr($inhalt, 50, 16), self::KENNUNG . $this->orgId);
        if ($klar === false) {
            throw $fehler;
        }
        return unserialize((string)gzdecode($klar), ['allowed_classes' => false]);
    }

    /** Nur ein Vorgang je Organisation gleichzeitig. */
    private function gesperrt(callable $f): mixed
    {
        $name = $this->pdo->quote('kbs_sicherung_' . $this->orgId . '_' . substr(hash('sha256', self::basis()), 0, 8));
        if ((int)$this->pdo->query("SELECT GET_LOCK($name, 30)")->fetchColumn() !== 1) {
            throw new RuntimeException('Es läuft bereits eine Datensicherung für diese Organisation.');
        }
        try {
            return $f();
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK($name)")->fetchColumn();
        }
    }
}
