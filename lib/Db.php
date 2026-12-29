<?php
declare(strict_types=1);

final class Db
{
    private static ?PDO $instanz = null;

    public static function optionen(): array
    {
        $o = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // Entschlüsselt beim Lesen automatisch alle verschlüsselten Werte (siehe Tresor).
            PDO::ATTR_STATEMENT_CLASS => [TresorStatement::class],
            self::mysql('ATTR_INIT_COMMAND') => "SET NAMES utf8mb4, SESSION sql_mode = TRIM(BOTH ',' FROM CONCAT(@@SESSION.sql_mode, ',STRICT_ALL_TABLES'))",
        ];
        if (self::tls()) {
            // Mit DB_SSL_CA wird zusätzlich das Serverzertifikat geprüft, sonst nur verschlüsselt (Hetzner: eigene CA).
            $ca = defined('DB_SSL_CA') ? (string)DB_SSL_CA : '';
            $o[self::mysql('ATTR_SSL_CA')] = $ca;
            $o[self::mysql('ATTR_SSL_VERIFY_SERVER_CERT')] = $ca !== '';
        }
        return $o;
    }

    /** Pdo\Mysql::ATTR_* ab PHP 8.4, sonst die älteren PDO::MYSQL_ATTR_*-Konstanten (ab 8.5 veraltet). */
    private static function mysql(string $name): int
    {
        $neu = 'Pdo\Mysql::' . $name;
        return defined($neu) ? (int)constant($neu) : (int)constant('PDO::MYSQL_' . $name);
    }

    private static function tls(): bool
    {
        return defined('DB_SSL') && DB_SSL === true;
    }

    /** Bricht ab, wenn TLS verlangt ist, die Verbindung aber unverschlüsselt läuft. */
    private static function tlsPruefen(PDO $pdo): PDO
    {
        if (self::tls()) {
            $z = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
            if (!is_array($z) || (string)($z[1] ?? '') === '') {
                throw new PDOException('Die Datenbankverbindung ist nicht verschlüsselt, obwohl DB_SSL gesetzt ist.');
            }
        }
        return $pdo;
    }

    public static function verbinden(string $datenbank): PDO
    {
        return self::tlsPruefen(new PDO('mysql:host=' . DB_HOST . ';dbname=' . $datenbank . ';charset=utf8mb4', DB_USER, DB_PASS, self::optionen()));
    }

    public static function server(): PDO
    {
        return self::tlsPruefen(new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, self::optionen()));
    }

    /** Stand des Schemas; ändert er sich, rüstet die erste Anfrage die Datenbank nach (siehe aktualisieren()). */
    public const SCHEMA_STAND = '2026-12-29-ueberweisungen-3';

    public static function get(): PDO
    {
        if (self::$instanz === null) {
            self::$instanz = self::verbinden(DB_NAME);
            self::aktualisieren(self::$instanz);
        }
        return self::$instanz;
    }

    /**
     * Bringt eine bestehende Datenbank einmalig auf den aktuellen Stand (neue Spalten, TEXT-Spalten für
     * verschlüsselte Werte, Verschlüsselung vorhandener Daten). Der erreichte Stand steht in daten/schema-stand-*.txt.
     */
    public static function aktualisieren(PDO $pdo): void
    {
        // Je Datenbank eine eigene Datei: eine vom lokalen Rechner mit hochgeladene Datei gilt auf dem Server nicht.
        $datei = KBS_WURZEL . '/daten/schema-stand-' . substr(hash('sha256', DB_HOST . '|' . DB_NAME), 0, 12) . '.txt';
        if (is_file($datei) && trim((string)file_get_contents($datei)) === self::SCHEMA_STAND) {
            return;
        }
        if ((int)$pdo->query("SELECT GET_LOCK('kbs_schema', 60)")->fetchColumn() !== 1) {
            throw new RuntimeException('Die Datenbank wird gerade aktualisiert – bitte gleich noch einmal versuchen.');
        }
        try {
            self::nachruesten($pdo);
            self::imapUebernehmen($pdo);
            @mkdir(dirname($datei), 0775, true);
            file_put_contents($datei, self::SCHEMA_STAND . "
");
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('kbs_schema')")->fetchColumn();
        }
    }

    /**
     * Der Eingangsserver des Org-Postfachs stand bisher nur in den persönlichen Zugängen des KI-Assistenten: einmalig in
     * das Postfach der Organisation übernehmen (dort liest ihn die App Kommunikation). Ein vorhandener Wert bleibt.
     */
    public static function imapUebernehmen(PDO $pdo): void
    {
        $zeilen = $pdo->query("SELECT o.id, o.mkt_smtp, p.daten FROM kbs_organisationen o JOIN kbs_agent_persoenlich p ON p.org_id = o.id WHERE o.mkt_smtp IS NOT NULL AND p.daten <> ''");
        foreach ($zeilen->fetchAll() as $z) {
            $smtp = json_decode((string)Krypto::entschluesseln((string)$z['mkt_smtp']), true);
            $persoenlich = json_decode((string)Krypto::entschluesseln((string)$z['daten']), true);
            if (!is_array($smtp) || isset($smtp['imap_host']) || empty($persoenlich['imap_host'])) {
                continue;
            }
            $smtp['imap_host'] = (string)$persoenlich['imap_host'];
            $pdo->prepare('UPDATE kbs_organisationen SET mkt_smtp = ? WHERE id = ?')
                ->execute([Krypto::verschluesseln(json_encode($smtp, JSON_UNESCAPED_UNICODE)), (int)$z['id']]);
        }
    }

    /** Für Tests: eine andere Verbindung als Standard setzen. */
    public static function setzen(PDO $pdo): void
    {
        self::$instanz = $pdo;
    }

    /** Führt alle Anweisungen aus schema.sql aus und rüstet nach (wiederholbar). */
    public static function schemaAnlegen(PDO $pdo): void
    {
        self::nachruesten($pdo);
    }

    /** Legt fehlende Tabellen aus schema.sql an (nur CREATE TABLE IF NOT EXISTS kbs_…; bestehende bleiben unberührt). */
    private static function tabellenAnlegen(PDO $pdo): void
    {
        $sql = file_get_contents(__DIR__ . '/../schema.sql');
        $sql = preg_replace('/^--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $anweisung) {
            if (!preg_match('/^CREATE TABLE IF NOT EXISTS kbs_/i', $anweisung)) {
                throw new RuntimeException('schema.sql darf nur CREATE TABLE IF NOT EXISTS kbs_… enthalten.');
            }
            $pdo->exec($anweisung);
        }
    }

    /**
     * Lieferanten ohne Nummer (Bestand aus der Zeit vor der Lieferantennummer) bekommen eine: je Organisation in der
     * Reihenfolge des Anlegens, mit dem Jahr des Anlegens. Wiederholbar; vergebene Nummern bleiben.
     */
    private static function lieferantennummernNachvergeben(PDO $pdo): void
    {
        $offen = $pdo->query("SELECT id, org_id, YEAR(erstellt_am) AS jahr FROM kbs_kontakte
            WHERE lieferant = 1 AND lieferantennummer IS NULL AND (typ = 'firma' OR firma_id IS NULL) ORDER BY org_id, erstellt_am, id")->fetchAll();
        $setze = $pdo->prepare('UPDATE kbs_kontakte SET lieferantennummer = ?, geaendert_am = geaendert_am WHERE id = ? AND lieferantennummer IS NULL');
        foreach ($offen as $z) {
            $nummer = Zaehler::naechste($pdo, (int)$z['org_id'], 'lieferant', (int)$z['jahr']);
            $setze->execute([sprintf('LI-%04d-%d', $nummer, $z['jahr']), $z['id']]);
        }
    }

    /**
     * Eingangsrechnungen ohne eigene Nummer (Bestand) bekommen eine, je Organisation in der Reihenfolge des Anlegens mit dem
     * Jahr des Rechnungsdatums. Wer schon von Hand im Format ER-00000-Jahr nummeriert hat, behält diese Nummern: Sie werden
     * zuerst übernommen, der Zähler steht danach mindestens auf der höchsten. Wiederholbar; vergebene Nummern bleiben. Auch nach dem Zurückspielen
     * einer Datensicherung aus der Zeit vor den ER-Nummern.
     */
    public static function erNummernNachvergeben(PDO $pdo): void
    {
        $offen = $pdo->query('SELECT id, org_id, YEAR(datum) AS jahr, rechnungsnummer FROM kbs_einkauf_eingangsrechnungen WHERE er_nummer IS NULL ORDER BY org_id, id')->fetchAll();
        if ($offen === []) {
            return;
        }
        $eigene = !$pdo->inTransaction();
        if ($eigene) {
            $pdo->beginTransaction();
        }
        try {
            $da = $pdo->prepare('SELECT COUNT(*) FROM kbs_einkauf_eingangsrechnungen WHERE org_id = ? AND er_nummer = ?');
            $setze = $pdo->prepare('UPDATE kbs_einkauf_eingangsrechnungen SET er_nummer = ? WHERE id = ? AND er_nummer IS NULL');
            $stand = $pdo->prepare("INSERT INTO kbs_zaehler (org_id, bereich, jahr, letzte_nummer) VALUES (?, 'eingangsrechnung', ?, ?)
                ON DUPLICATE KEY UPDATE letzte_nummer = GREATEST(letzte_nummer, VALUES(letzte_nummer))");
            foreach ($offen as $i => $z) {
                if (!preg_match('/^ER-(\d{5})-(20\d{2})$/', trim((string)Tresor::auf($z['rechnungsnummer'])), $m)) {
                    continue;
                }
                $da->execute([$z['org_id'], $m[0]]);
                if ((int)$da->fetchColumn() === 0) {
                    $setze->execute([$m[0], $z['id']]);
                    $stand->execute([$z['org_id'], (int)$m[2], (int)$m[1]]);
                    unset($offen[$i]);
                }
            }
            foreach ($offen as $z) {
                $setze->execute([Eingangsrechnungen::naechsteNummer($pdo, (int)$z['org_id'], (int)$z['jahr']), $z['id']]);
            }
            if ($eigene) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($eigene && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Neue Tabellen (z. B. einer neuen App) und Spalten, die nach dem ersten Anlegen hinzugekommen sind
     * (CREATE TABLE IF NOT EXISTS ergänzt keine Spalten).
     */
    public static function nachruesten(PDO $pdo): void
    {
        $tabelleDa = fn(string $t): bool => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($t))->fetchColumn() > 0;
        $fahrtenbuchNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_fahrten');
        $personalNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_mitarbeiter');
        $archivNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_archiv');
        $lieferantenNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_lieferanten_bewertungen');
        $anfragenNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_einkauf_anfragen');
        $vertraegeNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_einkauf_vertraege');
        $eingangNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_einkauf_eingangsrechnungen');
        $erechnungNeu = $tabelleDa('kbs_kontakte') && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_kontakte' AND COLUMN_NAME = 'erechnung'")->fetchColumn() === 0;
        $bestellNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_einkauf_bestellungen');
        $ausschreibNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_einkauf_ausschreibungen');
        $controllingNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_ctl_budgets');
        $wissenNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_wissen_artikel');
        $reiseNeu = $tabelleDa('kbs_organisationen') && !$tabelleDa('kbs_reisen');
        self::tabellenAnlegen($pdo);
        // Neues Paket „Controlling“: bei bestehenden Organisationen abgeschaltet, bis sie es buchen
        if ($controllingNeu) {
            $pdo->exec('ALTER TABLE kbs_organisationen MODIFY apps_aus VARCHAR(500) NOT NULL DEFAULT \'\'');
            foreach (Apps::NUR_FREIGABE as $controllingApp) {
                $pdo->exec("UPDATE kbs_organisationen SET apps_aus = IF(apps_aus = '', '$controllingApp', CONCAT(apps_aus, ',$controllingApp'))
                    WHERE FIND_IN_SET('$controllingApp', apps_aus) = 0");
            }
        }
        // Neues Paket „Wissen“: bei bestehenden Organisationen abgeschaltet, bis sie es buchen
        if ($wissenNeu) {
            $pdo->exec('ALTER TABLE kbs_organisationen MODIFY apps_aus VARCHAR(500) NOT NULL DEFAULT \'\'');
            $pdo->exec("UPDATE kbs_organisationen SET apps_aus = IF(apps_aus = '', 'wissen', CONCAT(apps_aus, ',wissen'))
                WHERE FIND_IN_SET('wissen', apps_aus) = 0");
        }
        // Neue App „Lieferanten“ (Einkauf, im Paket Finanzen): nur dort freigeschaltet, wo das Paket Finanzen schon gebucht ist
        // (FIBU, Archiv oder Rechnungen an) – sonst bekäme eine Organisation ohne Finanzen das ganze Paket geschenkt.
        // Ebenso „Anfragen“.
        foreach (['lieferanten' => $lieferantenNeu, 'anfragen' => $anfragenNeu, 'vertraege' => $vertraegeNeu, 'ausgaben' => $vertraegeNeu, 'eingangsrechnungen' => $eingangNeu, 'bestellungen' => $bestellNeu, 'ausschreibungen' => $ausschreibNeu] as $einkaufsApp => $neuApp) {
            if ($neuApp) {
                $pdo->exec("UPDATE kbs_organisationen SET apps_aus = IF(apps_aus = '', '$einkaufsApp', CONCAT(apps_aus, ',$einkaufsApp'))
                    WHERE FIND_IN_SET('$einkaufsApp', apps_aus) = 0 AND FIND_IN_SET('fibu', apps_aus) > 0
                    AND FIND_IN_SET('archiv', apps_aus) > 0 AND FIND_IN_SET('rechnungen', apps_aus) > 0");
            }
        }
        // Neue App „Archiv“: für bestehende Organisationen abgeschaltet – sie wird unter Finanzen gebucht
        if ($archivNeu) {
            $pdo->exec("UPDATE kbs_organisationen SET apps_aus = IF(apps_aus = '', 'archiv', CONCAT(apps_aus, ',archiv'))
                WHERE FIND_IN_SET('archiv', apps_aus) = 0");
        }
        // Neue App „Personal“: ebenfalls für bestehende Organisationen abgeschaltet
        if ($personalNeu) {
            $pdo->exec("UPDATE kbs_organisationen SET apps_aus = IF(apps_aus = '', 'personal', CONCAT(apps_aus, ',personal'))
                WHERE FIND_IN_SET('personal', apps_aus) = 0");
        }
        // Neue App „Fahrtenbuch“: für bestehende Organisationen abgeschaltet – sie wird gebucht, nicht verschenkt.
        if ($fahrtenbuchNeu) {
            $pdo->exec("UPDATE kbs_organisationen SET apps_aus = IF(apps_aus = '', 'fahrtenbuch', CONCAT(apps_aus, ',fahrtenbuch'))
                WHERE FIND_IN_SET('fahrtenbuch', apps_aus) = 0");
        }
        $neu = [
            // Eingangsrechnung gehört zu einer Bestellung (3-Wege-Abgleich); ohne Fremdschlüssel, die Tabelle gab es vor dem Bestellwesen
            'kbs_einkauf_eingangsrechnungen' => ['bestellung_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER angebot_id',
                // Zahlungsbuchung der doppelten Buchführung (EÜR: euer_buchung_id)
                'dp_buchung_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER euer_buchung_id',
                // Mehrere Steuersätze je Rechnung (JSON); NULL = ein Satz (ust_satz)
                'steuer' => 'TEXT NULL AFTER brutto_cent',
                // Eigene fortlaufende Nummer ER-00001-Jahr
                'er_nummer' => 'VARCHAR(20) NULL DEFAULT NULL AFTER bestellung_id, ADD UNIQUE KEY uq_kbs_einkauf_er_nummer (org_id, er_nummer)'],
            // Verträge ins Archiv (VertragArchiv)
            'kbs_einkauf_vertraege' => [
                'archiv_angefragt_von' => 'INT UNSIGNED NULL DEFAULT NULL',
                'archiv_angefragt_am' => 'DATETIME NULL DEFAULT NULL',
                'archiviert_am' => 'DATETIME NULL DEFAULT NULL',
                'archiviert_von' => 'INT UNSIGNED NULL DEFAULT NULL',
                'archiv_id' => 'INT UNSIGNED NULL DEFAULT NULL',
                'archiv_stand' => 'CHAR(64) NULL DEFAULT NULL',
            ],
            'kbs_organisationen' => [
                'vertraege_archiv_mitglieder' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'mkt_pilot' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'assistent_beendet_am' => 'DATETIME NULL DEFAULT NULL',
                'assistent_ohne' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'freigabe_status' => "ENUM('wartend','freigegeben','gesperrt','beendet') NOT NULL DEFAULT 'freigegeben' AFTER agent_modell",
                'freigabe_schluessel' => 'CHAR(64) NULL DEFAULT NULL AFTER freigabe_status',
                'freigegeben_am' => 'DATETIME NULL DEFAULT NULL AFTER freigabe_schluessel',
                'daten_schluessel' => 'TEXT NULL DEFAULT NULL AFTER freigegeben_am',
                'vertrag_beginn' => 'DATE NULL DEFAULT NULL AFTER freigegeben_am',
                'agent_anbieter' => 'VARCHAR(20) NULL DEFAULT NULL AFTER fibu_modus',
                'agent_url' => 'VARCHAR(255) NULL DEFAULT NULL AFTER agent_anbieter',
                'apps_aus' => "VARCHAR(255) NOT NULL DEFAULT '' AFTER freigabe_status",
                'app_preise' => 'TEXT NULL DEFAULT NULL AFTER apps_aus',
                'testzeitraum' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER app_preise',
                'zahlungsweise' => "ENUM('monatlich','jaehrlich') NOT NULL DEFAULT 'monatlich' AFTER testzeitraum",
                'test_erinnert_am' => 'DATETIME NULL DEFAULT NULL AFTER zahlungsweise',
                'mkt_smtp' => 'TEXT NULL DEFAULT NULL AFTER test_erinnert_am',
                'kontenrahmen' => "ENUM('skr03','skr04') NOT NULL DEFAULT 'skr04' AFTER fibu_modus",
                'max_benutzer' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 20 AFTER zahlungsweise',
                'agent_bausteine' => "VARCHAR(100) NOT NULL DEFAULT '' AFTER agent_modell",
                'mail_server' => 'TEXT NULL DEFAULT NULL',
                'mail_stil' => 'TEXT NULL DEFAULT NULL',
                'mail_gruss' => 'VARCHAR(100) NULL DEFAULT NULL',
                'mail_unterzeile' => 'VARCHAR(120) NULL DEFAULT NULL',
                'mail_hinweis' => 'TEXT NULL DEFAULT NULL',
                'datenschutz_url' => 'VARCHAR(255) NULL DEFAULT NULL',
                'termin_url' => 'VARCHAR(255) NULL DEFAULT NULL',
                'mail_web_zusatz' => 'VARCHAR(255) NULL DEFAULT NULL',
                // FIBU: Deckblatt des PDF-Exports
                'finanzamt' => 'TEXT NULL DEFAULT NULL AFTER steuernummer',
                'steuerberater' => 'TEXT NULL DEFAULT NULL AFTER finanzamt',
                // Plattform-Abrechnung: Kontakt beim Betreiber, Jahreslaufzeit und vorgemerkte Änderungen
                'abrechnung_kontakt_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER vertrag_beginn',
                'laufzeit_beginn' => 'DATE NULL DEFAULT NULL AFTER abrechnung_kontakt_id',
                'abrechnung_ab' => 'DATE NULL DEFAULT NULL AFTER laufzeit_beginn',
                'zahlungsweise_neu' => "ENUM('monatlich','jaehrlich') NULL DEFAULT NULL AFTER abrechnung_ab",
                'zahlungsweise_ab' => 'DATE NULL DEFAULT NULL AFTER zahlungsweise_neu',
            ],
            // KI-Assistent: getrennter Gesprächskreis reiner Chat-Anbieter (Bildmodelle)
            'kbs_agent_nachrichten' => [
                'kreis' => "VARCHAR(10) NOT NULL DEFAULT '' AFTER inhalt",
            ],
            'kbs_kontakte' => [
                'kontakt_rolle' => "VARCHAR(20) NOT NULL DEFAULT '' AFTER `position`",
                'fax' => 'TEXT NULL AFTER mobil',
                'rechnungsmail' => 'TEXT NULL AFTER email',
                'lieferantennummer' => 'VARCHAR(20) NULL DEFAULT NULL AFTER lieferant, ADD UNIQUE KEY uq_kbs_kontakte_liefnr (org_id, lieferantennummer)',
                'foto' => 'VARCHAR(40) NULL DEFAULT NULL AFTER notiz',
                'kontaktperson' => 'TEXT NULL AFTER ust_id',
                'partner' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER lieferant',
                'erechnung' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER notiz',
                'leitweg_id' => 'TEXT NULL AFTER erechnung',
                'letzter_auftrag_am' => 'DATE NULL DEFAULT NULL AFTER leitweg_id',
            ],
            // Marketing: Bestandskunden ansprechen
            'kbs_mkt_kampagnen' => [
                'anlass' => "VARCHAR(40) NOT NULL DEFAULT '' AFTER status",
                'abgleich_am' => 'DATETIME NULL DEFAULT NULL AFTER gesendet_am',
            ],
            'kbs_mkt_empfaenger' => [
                'chance_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER followup_am, ADD CONSTRAINT fk_kbs_mkt_e_chance FOREIGN KEY (chance_id) REFERENCES kbs_crm_chancen (id) ON DELETE SET NULL',
                'anruf' => "ENUM('erreicht','nicht_erreicht','chance','keine_anrufe') NULL DEFAULT NULL AFTER chance_id",
                'anruf_am' => 'DATETIME NULL DEFAULT NULL AFTER anruf',
            ],
            'kbs_crm_chancen' => [
                'unterlagen_erstellt' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER verantwortlich_id',
                'reise' => "ENUM('nein','bahn','auto','flugzeug') NOT NULL DEFAULT 'nein' AFTER unterlagen_erstellt",
                'unterkunft_gebucht' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER reise',
                'lokation' => "VARCHAR(20) NOT NULL DEFAULT '' AFTER unterkunft_gebucht",
                'angebot_erstellt' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER verantwortlich_id',
                'projektstart_am' => 'DATE NULL DEFAULT NULL AFTER erwartet_am',
            ],
            // Workflows: Forderungsbuchung beim Stellen (doppelte Buchführung) und Versand der Rechnung per E-Mail
            'kbs_rechnungen' => [
                'forderung_buchung_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER bezahlt_am',
                'versendet_am' => 'DATETIME NULL DEFAULT NULL AFTER forderung_buchung_id',
                'versendet_an' => 'TEXT NULL AFTER versendet_am',
                // Rechnungsvorlage: beim Stellen festgehaltener Stand (verschlüsselt)
                'vorlage' => 'MEDIUMTEXT NULL AFTER versendet_an',
                // Plattform-Abrechnung: Gutschriften
                'art' => "ENUM('rechnung','gutschrift') NOT NULL DEFAULT 'rechnung' AFTER status",
                'bezug_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER art',
                'verrechnet' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER bezug_id',
                // E-Rechnung
                'e_stand' => 'MEDIUMTEXT NULL AFTER vorlage',
                'e_xml' => 'MEDIUMTEXT NULL AFTER e_stand',
                'e_geladen_am' => 'DATETIME NULL DEFAULT NULL AFTER e_xml',
                'leistung_von' => 'DATE NULL DEFAULT NULL AFTER e_geladen_am',
                'leistung_bis' => 'DATE NULL DEFAULT NULL AFTER leistung_von',
                'referenz' => 'TEXT NULL AFTER leistung_bis',
                'ust0_grund' => "VARCHAR(20) NOT NULL DEFAULT '' AFTER referenz",
                'ust0_paragraf' => "VARCHAR(40) NOT NULL DEFAULT '' AFTER ust0_grund",
            ],
            // Eigene Workflows: Schnappschuss der Definition am Lauf (verschlüsselt, daher TEXT)
            'kbs_workflow_laeufe' => [
                'definition_name' => 'TEXT NULL AFTER ausgefuehrt_am',
                'definition_json' => 'TEXT NULL AFTER definition_name',
            ],
            // Eigene Workflows: Eingaben aus der Laufansicht, z. B. Empfänger und Text einer E-Mail (verschlüsselt)
            'kbs_workflow_schritte' => [
                'eingabe' => 'MEDIUMTEXT NULL AFTER meldung',
            ],
            // Umbuchung zwischen eigenen Konten: beide Hälften tragen dieselbe Nummer
            'kbs_euer_buchungen' => [
                'umbuchung_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER storno_von_id',
            ],
            // Jahresabschluss: gewähltes Eigenkapitalkonto für das Jahresergebnis
            'kbs_dp_jahre' => [
                'ergebnis_konto' => 'VARCHAR(5) NULL DEFAULT NULL AFTER gesperrt',
            ],
            'kbs_euer_kategorien' => [
                'konto' => 'VARCHAR(5) NULL DEFAULT NULL AFTER typ',
            ],
            // Projekt- und Portfoliomanagement (aus hsc-ppm)
            'kbs_projekte' => [
                'kuerzel' => 'VARCHAR(20) NULL DEFAULT NULL AFTER org_id',
                'bereich_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER kontakt_id',
                'leitung_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER bereich_id',
                'leitung_mitarbeiter_id' => 'INT UNSIGNED NULL DEFAULT NULL AFTER leitung_id',
                'projektart' => "ENUM('kunde','intern','gefoerdert') NOT NULL DEFAULT 'kunde' AFTER leitung_id",
                'foerdergeber' => 'TEXT NULL AFTER projektart',
                'phase' => "ENUM('initiierung','planung','durchfuehrung','abschluss') NOT NULL DEFAULT 'planung' AFTER status",
                'prioritaet' => "ENUM('hoch','mittel','niedrig') NOT NULL DEFAULT 'mittel' AFTER phase",
                'kosten_ist' => 'TEXT NULL AFTER budget',
                'fortschritt' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER stundensatz',
                'ampel_gesamt' => "ENUM('gruen','gelb','rot') NOT NULL DEFAULT 'gruen' AFTER fortschritt",
                'ampel_termine' => "ENUM('gruen','gelb','rot') NOT NULL DEFAULT 'gruen' AFTER ampel_gesamt",
                'ampel_kosten' => "ENUM('gruen','gelb','rot') NOT NULL DEFAULT 'gruen' AFTER ampel_termine",
                'ampel_qualitaet' => "ENUM('gruen','gelb','rot') NOT NULL DEFAULT 'gruen' AFTER ampel_kosten",
                'bedeutung' => 'TINYINT UNSIGNED NOT NULL DEFAULT 3 AFTER ampel_qualitaet',
                'risiko' => 'TINYINT UNSIGNED NOT NULL DEFAULT 3 AFTER bedeutung',
                'geaendert_am' => 'TIMESTAMP NULL DEFAULT NULL AFTER erstellt_am',
            ],
            'kbs_aufgaben' => [
                'beginn_am' => 'DATE NULL DEFAULT NULL AFTER prioritaet',
            ],
            'kbs_agent_zugaenge' => [
                'aws_zugang' => 'TEXT NULL DEFAULT NULL AFTER schluessel',
                'abgelehnt' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER modelle',
                'pruefen_ab' => 'DATETIME NULL DEFAULT NULL AFTER abgelehnt',
                'bestaetigt_am' => 'DATETIME NULL DEFAULT NULL AFTER pruefen_ab',
                'bestaetigt_von' => 'INT UNSIGNED NULL DEFAULT NULL AFTER bestaetigt_am',
            ],
            'kbs_kuendigungen' => [
                'link_verlaengert_am' => 'DATETIME NULL DEFAULT NULL AFTER link_erinnert_am',
                'vorher_gesperrt' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER status',
                'wechsel_entfallen' => "ENUM('monatlich','jaehrlich') NULL DEFAULT NULL AFTER zahlungsweise",
                'wechsel_entfallen_ab' => 'DATE NULL DEFAULT NULL AFTER wechsel_entfallen',
                'pause_bis' => 'DATE NULL DEFAULT NULL AFTER wechsel_entfallen_ab',
            ],
            'kbs_wissen_kategorien' => [
                'sichtbar_app' => 'VARCHAR(30) NULL DEFAULT NULL AFTER sichtbarkeit',
            ],
            'kbs_wissen_einstellungen' => [
                'ki_antwort' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER ki_erkennung',
            ],
            'kbs_benutzer' => [
                'profilbild' => 'VARCHAR(80) NULL DEFAULT NULL AFTER passwort_hash',
                'neues_passwort_hash' => 'VARCHAR(255) NULL DEFAULT NULL AFTER passwort_hash',
                'neues_passwort_bis' => 'DATETIME NULL DEFAULT NULL AFTER neues_passwort_hash',
                'agent_modell' => 'VARCHAR(180) NULL DEFAULT NULL AFTER profilbild',
                'passwort_wechseln' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER neues_passwort_bis',
                'apps_gesperrt' => "VARCHAR(255) NOT NULL DEFAULT '' AFTER passwort_wechseln",
                'apps_frei' => "VARCHAR(255) NOT NULL DEFAULT '' AFTER apps_gesperrt",
                'postfach_org' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER apps_frei',
                'brief_online' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER postfach_org',
                'mail_adresse' => 'TEXT NULL',
                'funktion' => 'TEXT NULL',
                'telefon' => 'TEXT NULL',
                'termin_url' => 'TEXT NULL',
                'bild_in_mail' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'unterschrift' => 'VARCHAR(80) NULL DEFAULT NULL',
            ],
            'kbs_brief_versand' => [
                'status' => "ENUM('vorbereitet','unklar','uebergeben','versendet','storniert','fehler') NOT NULL DEFAULT 'versendet'",
                'test' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'extern_id' => 'VARCHAR(80) NULL DEFAULT NULL',
                'extern_status' => 'VARCHAR(255) NULL DEFAULT NULL',
                'sendung' => 'VARCHAR(80) NULL DEFAULT NULL',
                'optionen' => 'VARCHAR(200) NULL DEFAULT NULL',
                'seiten' => 'SMALLINT UNSIGNED NULL DEFAULT NULL',
                'preis' => 'DECIMAL(8,2) NULL DEFAULT NULL',
                'waehrung' => 'CHAR(3) NULL DEFAULT NULL',
                'schluessel' => 'CHAR(32) NULL DEFAULT NULL',
                'geprueft_am' => 'DATETIME NULL DEFAULT NULL',
            ],
        ];
        foreach ($neu as $tabelle => $spalten) {
            foreach ($spalten as $spalte => $definition) {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
                $stmt->execute([$tabelle, $spalte]);
                if ((int)$stmt->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE `$tabelle` ADD COLUMN `$spalte` $definition");
                }
            }
        }
        // Neue App „Reisekosten“: in beiden Paketen enthalten; Organisationen ohne gebuchtes Paket bekommen sie abgeschaltet.
        if ($reiseNeu) {
            $pdo->exec("UPDATE kbs_organisationen SET apps_aus = IF(apps_aus = '', 'reisekosten', CONCAT(apps_aus, ',reisekosten'))
                WHERE paket IS NULL AND FIND_IN_SET('reisekosten', apps_aus) = 0");
        }
        // Einmalig beim Umstieg: Kunden der Plattform erhalten E-Rechnungen (je Kunde abschaltbar).
        if ($erechnungNeu) {
            $pdo->exec('UPDATE kbs_kontakte k JOIN kbs_organisationen o ON o.abrechnung_kontakt_id = k.id SET k.erechnung = 1');
        }
        // Stornorechnung als eigene Belegart
        $artEnum = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_rechnungen' AND COLUMN_NAME = 'art'")->fetchColumn();
        if ($artEnum !== false && !str_contains((string)$artEnum, 'storno')) {
            $pdo->exec("ALTER TABLE kbs_rechnungen MODIFY art ENUM('rechnung','gutschrift','storno') NOT NULL DEFAULT 'rechnung'");
        }
        // Phase „Abnahme“ der Projektaufgaben
        $aufgabenEnum = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_aufgaben' AND COLUMN_NAME = 'status'")->fetchColumn();
        if ($aufgabenEnum !== false && !str_contains((string)$aufgabenEnum, 'abnahme')) {
            $pdo->exec("ALTER TABLE kbs_aufgaben MODIFY status ENUM('offen','in_arbeit','abnahme','erledigt') NOT NULL DEFAULT 'offen'");
        }
        self::lieferantennummernNachvergeben($pdo);
        self::erNummernNachvergeben($pdo);
        // „Kunde“ und „Partner“ sind Schalter statt Rollen: bisherige Rollen wandern in den Schalter.
        $pdo->exec("UPDATE kbs_kontakte SET kunde = 1, kontakt_rolle = '' WHERE kontakt_rolle = 'kunde'");
        $pdo->exec("UPDATE kbs_kontakte SET partner = 1, kontakt_rolle = '' WHERE kontakt_rolle = 'partner'");
        // Rollen gibt es nur noch für Personen; eine Person mit Firma übernimmt Kunde, Lieferant und Partner von ihr.
        $pdo->exec("UPDATE kbs_kontakte SET kontakt_rolle = '' WHERE typ = 'firma' AND kontakt_rolle <> ''");
        $pdo->exec("UPDATE kbs_kontakte SET kontakt_rolle = 'andere' WHERE kontakt_rolle = 'administrator'");
        $pdo->exec("UPDATE kbs_kontakte p JOIN kbs_kontakte f ON f.id = p.firma_id AND f.org_id = p.org_id
            SET p.kunde = f.kunde, p.lieferant = f.lieferant, p.partner = f.partner WHERE p.typ = 'person'");
        $enum = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_wissen_kategorien' AND COLUMN_NAME = 'sichtbarkeit'")->fetchColumn();
        if ($enum !== false && !str_contains((string)$enum, "'app'")) {
            $pdo->exec("ALTER TABLE kbs_wissen_kategorien MODIFY sichtbarkeit ENUM('alle','admin','app') NOT NULL DEFAULT 'alle'");
        }

        // Verkaufschancen: Kontakt ist die Firma, dazu ein Ansprechpartner (Person). Beim Nachrüsten wandern bisher
        // direkt zugeordnete Personen in den Ansprechpartner, ihre Firma wird zum Kontakt der Chance.
        $hatAp = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_crm_chancen' AND COLUMN_NAME = 'ansprechpartner_id'")->fetchColumn();
        if ((int)$hatAp === 0) {
            $pdo->exec('ALTER TABLE kbs_crm_chancen ADD COLUMN ansprechpartner_id INT UNSIGNED NULL DEFAULT NULL AFTER kontakt_id,
                ADD CONSTRAINT fk_kbs_chancen_ansprechpartner FOREIGN KEY (ansprechpartner_id) REFERENCES kbs_kontakte (id) ON DELETE SET NULL');
            $pdo->exec("UPDATE kbs_crm_chancen c JOIN kbs_kontakte k ON k.id = c.kontakt_id AND k.org_id = c.org_id AND k.typ = 'person'
                SET c.ansprechpartner_id = k.id, c.kontakt_id = k.firma_id");
        }

        // Neue Phase „Bestätigt“ (90 %) in der Pipeline der Verkaufschancen.
        $phaseEnum = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_crm_chancen' AND COLUMN_NAME = 'phase'")->fetchColumn();
        if ($phaseEnum !== false && !str_contains((string)$phaseEnum, 'bestaetigt')) {
            $pdo->exec("ALTER TABLE kbs_crm_chancen MODIFY phase ENUM('neu','qualifiziert','angebot','verhandlung','bestaetigt','gewonnen','verloren') NOT NULL DEFAULT 'neu'");
        }

        // Erlösbuchung eines Anlagenabgangs in der EÜR (für die Rücknahme)
        $hatErloes = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_dp_anlagen' AND COLUMN_NAME = 'euer_erloes_id'")->fetchColumn();
        if ((int)$hatErloes === 0) {
            $pdo->exec('ALTER TABLE kbs_dp_anlagen ADD COLUMN euer_erloes_id INT UNSIGNED NULL DEFAULT NULL AFTER abgang_am');
        }

        // Kategorien für Umsatzsteuer-Zahlung und -Erstattung in jeder bestehenden EÜR (vor den Sachkonten, die folgen)
        $ustKategorie = $pdo->prepare('INSERT IGNORE INTO kbs_euer_kategorien (org_id, name, typ) SELECT DISTINCT org_id, ?, ? FROM kbs_euer_kategorien');
        foreach (Fibu::UST_KATEGORIEN as $typ => $name) {
            $ustKategorie->execute([$name, $typ]);
        }
        $ustKategorie->execute([Fibu::ANLAGE_KATEGORIE, 'ausgabe']);
        $ustKategorie->execute([Fibu::ANLAGE_ERLOES, 'einnahme']);
        // Sachkonten der Standard-Kategorien der EÜR (bestehende Organisationen nutzen SKR04, neue ihren Kontenrahmen).
        $sachkonto = $pdo->prepare("UPDATE kbs_euer_kategorien c JOIN kbs_organisationen o ON o.id = c.org_id
            SET c.konto = IF(o.kontenrahmen = 'skr03', ?, ?) WHERE c.name = ? AND c.konto IS NULL");
        foreach (Kontenrahmen::EUER_KONTEN as $name => [$skr03, $skr04]) {
            $sachkonto->execute([$skr03, $skr04, $name]);
        }

        // Organisations-ID „KBS-123456“ (Pflicht bei der Anmeldung); bestehende Organisationen bekommen eine beim Nachrüsten.
        $hatKennung = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'kennung'")->fetchColumn();
        if ((int)$hatKennung === 0) {
            $pdo->exec('ALTER TABLE kbs_organisationen ADD COLUMN kennung CHAR(10) NULL DEFAULT NULL AFTER id, ADD UNIQUE KEY uq_kbs_organisationen_kennung (kennung)');
        }
        foreach ($pdo->query('SELECT id FROM kbs_organisationen WHERE kennung IS NULL')->fetchAll(PDO::FETCH_COLUMN) as $ohne) {
            $pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ? AND kennung IS NULL')->execute([Organisationen::kennungErzeugen($pdo), (int)$ohne]);
        }

        // KI-Assistent-Modus: lokal (Suche ohne KI-Modell, Standard) oder mit KI-Modell. Organisationen, die schon einen
        // Anbieter mit Schlüssel und Modell eingerichtet haben, behalten beim Nachrüsten das KI-Modell.
        $modus = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'agent_modus'")->fetchColumn();
        if ((int)$modus === 0) {
            $pdo->exec("ALTER TABLE kbs_organisationen ADD COLUMN agent_modus ENUM('lokal','ki') NOT NULL DEFAULT 'lokal' AFTER agent_modell");
            $pdo->exec("UPDATE kbs_organisationen o SET agent_modus = 'ki' WHERE (agent_anbieter IS NOT NULL AND agent_schluessel IS NOT NULL AND agent_modell <> '')
                OR EXISTS (SELECT 1 FROM kbs_agent_zugaenge z WHERE z.org_id = o.id)");
        }

        // Paket der Organisation (Apps::PAKETE)
        $hatPaket = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'paket'")->fetchColumn();
        if ((int)$hatPaket === 0) {
            $pdo->exec('ALTER TABLE kbs_organisationen ADD COLUMN paket VARCHAR(60) NULL DEFAULT NULL AFTER zahlungsweise');
        }

        // Organisationen lassen sich sperren und enden nach einer Kündigung; Plattform-Administratoren haben eine eigene Tabelle.
        $enum = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'freigabe_status'")->fetchColumn();
        if ($enum !== false && !str_contains((string)$enum, 'beendet')) {
            $pdo->exec("ALTER TABLE kbs_organisationen MODIFY freigabe_status ENUM('wartend','freigegeben','gesperrt','beendet') NOT NULL DEFAULT 'freigegeben'");
        }
        $enum = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_loeschprotokoll' AND COLUMN_NAME = 'art'")->fetchColumn();
        if ($enum !== false && !str_contains((string)$enum, 'manuell')) {
            $pdo->exec("ALTER TABLE kbs_loeschprotokoll MODIFY art ENUM('testkonto','altbestand','manuell') NOT NULL");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS kbs_plattform_admins (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT, benutzername VARCHAR(60) NOT NULL, `name` VARCHAR(120) NOT NULL,
            passwort_hash VARCHAR(255) NOT NULL, aktiv TINYINT(1) NOT NULL DEFAULT 1, letzte_anmeldung DATETIME NULL DEFAULT NULL,
            erstellt_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_kbs_plattform_admins_name (benutzername)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Preisliste der Apps (Plattform-Verwaltung, monatlich netto) – siehe Apps::preise()
        $pdo->exec("CREATE TABLE IF NOT EXISTS kbs_app_preise (
            app VARCHAR(20) NOT NULL, preis_cent INT UNSIGNED NOT NULL DEFAULT 0,
            geaendert_am TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (app)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Agile Projekte (Scrum, Nexus, Kanban) – siehe AgilProjekte
        $pdo->exec("CREATE TABLE IF NOT EXISTS kbs_agil_projekte (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id INT UNSIGNED NOT NULL,
  `name` TEXT NOT NULL,
  typ ENUM('scrum','nexus','kanban') NOT NULL,
  `daten` MEDIUMTEXT NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  archiviert TINYINT(1) NOT NULL DEFAULT 0,
  erstellt_von INT UNSIGNED NULL DEFAULT NULL,
  geaendert_von INT UNSIGNED NULL DEFAULT NULL,
  erstellt_am DATETIME NOT NULL,
  geaendert_am DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_kbs_agil_org (org_id, archiviert, geaendert_am),
  CONSTRAINT fk_kbs_agil_org FOREIGN KEY (org_id) REFERENCES kbs_organisationen (id) ON DELETE CASCADE,
  CONSTRAINT fk_kbs_agil_erstellt FOREIGN KEY (erstellt_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL,
  CONSTRAINT fk_kbs_agil_geaendert FOREIGN KEY (geaendert_von) REFERENCES kbs_benutzer (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Modellnamen offener Modelle sind länger (z. B. „Qwen/Qwen3-…-FP8“); Claude ist kein zugelassener Anbieter mehr.
        $laenge = $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'agent_modell'")->fetchColumn();
        if ($laenge !== false && (int)$laenge < 150) {
            $pdo->exec("ALTER TABLE kbs_organisationen MODIFY agent_modell VARCHAR(150) NOT NULL DEFAULT ''");
            $pdo->exec("UPDATE kbs_organisationen SET agent_modell = '' WHERE agent_anbieter IS NULL AND agent_modell LIKE 'claude-%'");
        }

        // KI-Assistent mit mehreren Anbietern: Der bisher einzige Zugang (agent_anbieter/url/schluessel) wandert nach
        // kbs_agent_zugaenge, agent_modell wird zum Standardmodell „anbieter:modell“. Danach sind die alten Felder leer.
        $laenge = $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'agent_modell'")->fetchColumn();
        if ($laenge !== false && (int)$laenge < 180) {
            $pdo->exec("ALTER TABLE kbs_organisationen MODIFY agent_modell VARCHAR(180) NOT NULL DEFAULT ''");
        }
        KiModelle::altzugaengeUebernehmen($pdo);

        // PPM: Bestehende Projekte bekommen ein Kürzel (P-001 …), das je Organisation eindeutig ist.
        $pdo->exec("UPDATE kbs_projekte SET kuerzel = CONCAT('P-', LPAD(id, 3, '0')) WHERE kuerzel IS NULL OR kuerzel = ''");
        $index = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $index->execute(['kbs_projekte', 'uq_kbs_projekte_kuerzel']);
        if ((int)$index->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE kbs_projekte ADD UNIQUE KEY uq_kbs_projekte_kuerzel (org_id, kuerzel)');
        }

        // Benutzernamen sind nur noch je Organisation eindeutig (gleicher Name in verschiedenen Organisationen erlaubt).
        $index = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $index->execute(['kbs_benutzer', 'uq_kbs_benutzer_org_name']);
        if ((int)$index->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE kbs_benutzer ADD UNIQUE KEY uq_kbs_benutzer_org_name (org_id, benutzername)');
        }
        $index->execute(['kbs_benutzer', 'uq_kbs_benutzer_name']);
        if ((int)$index->fetchColumn() > 0) {
            $pdo->exec('ALTER TABLE kbs_benutzer DROP INDEX uq_kbs_benutzer_name');
        }

        // Verschlüsselte Werte brauchen TEXT-Spalten; die Prüfregel auf Soll/Haben kann über Geheimtext nicht rechnen.
        $regel = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME = 'kbs_dp_zeilen' AND CONSTRAINT_NAME = 'ck_kbs_dp_z_seite'")->fetchColumn();
        if ((int)$regel > 0) {
            $pdo->exec('ALTER TABLE kbs_dp_zeilen DROP CONSTRAINT ck_kbs_dp_z_seite');
        }
        $typ = $pdo->prepare('SELECT DATA_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        foreach (Tresor::SPALTEN as $tabelle => $spalten) {
            foreach ($spalten as $spalte) {
                $typ->execute([$tabelle, $spalte]);
                $z = $typ->fetch();
                if ($z && !in_array(strtolower((string)$z['DATA_TYPE']), ['text', 'mediumtext', 'longtext'], true)) {
                    $pdo->exec("ALTER TABLE `$tabelle` MODIFY `$spalte` TEXT " . ($z['IS_NULLABLE'] === 'YES' ? 'NULL' : 'NOT NULL'));
                }
            }
        }
        // Freigaben des KI-Assistenten enthalten ganze Mailtexte und Google-Inhalte – dafür reicht TEXT nicht.
        $typ->execute(['kbs_agent_freigaben', 'parameter']);
        if (strtolower((string)($typ->fetch()['DATA_TYPE'] ?? '')) === 'text') {
            $pdo->exec('ALTER TABLE kbs_agent_freigaben MODIFY parameter MEDIUMTEXT NOT NULL');
        }

        // Workflow-Läufe: Der Anlass (auslösender Termin) gehört zum eindeutigen Schlüssel, damit ein verschobener Termin neu auslöst.
        $spalte = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_workflow_laeufe' AND COLUMN_NAME = 'anlass'");
        if ((int)$spalte->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE kbs_workflow_laeufe ADD COLUMN anlass VARCHAR(20) NOT NULL DEFAULT '' AFTER bezug_id");
        }
        $schluessel = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_workflow_laeufe'
            AND INDEX_NAME = 'uq_kbs_workflow_bezug' AND COLUMN_NAME = 'anlass'");
        if ((int)$schluessel->fetchColumn() === 0) {
            // In einer Anweisung: Der Fremdschlüssel auf org_id braucht durchgehend einen Index.
            $pdo->exec('ALTER TABLE kbs_workflow_laeufe DROP INDEX uq_kbs_workflow_bezug, ADD UNIQUE KEY uq_kbs_workflow_bezug (org_id, workflow, bezug_typ, bezug_id, anlass)');
        }
        // IBAN des Zahlungsempfängers an Eingangsrechnung und Lieferant (Überweisungen)
        foreach (['kbs_einkauf_eingangsrechnungen' => 'notiz', 'kbs_kontakte' => 'kontaktperson'] as $tabelle => $nach) {
            $da = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$tabelle' AND COLUMN_NAME = 'iban'");
            if ((int)$da->fetchColumn() === 0) {
                $pdo->exec("ALTER TABLE $tabelle ADD COLUMN `iban` TEXT NULL AFTER `$nach`");
            }
        }
        Tresor::migrieren($pdo);
        // Workflow-Vorlagen: je Organisation einmal, sobald die nötige App freigeschaltet ist
        WorkflowVorlagen::allenNachlegen($pdo);
    }
}
