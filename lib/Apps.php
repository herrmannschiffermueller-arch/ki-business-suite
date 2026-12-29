<?php
declare(strict_types=1);

/**
 * Lizenzierung der Suite in Paketen und freigeschaltete Apps je Organisation.
 *
 * Jede Organisation hat genau ein Paket (kbs_organisationen.paket), bestimmt durch ihre Rechtsform: eingetragene Vereine
 * („e. V.“) die Vereinsverwaltung, alle anderen das Komplette Paket. Zusätzlich buchbare Apps gibt es nicht. Übersicht,
 * Kommunikation, Einstellungen, der KI-Assistent und die Werkzeuge (Taschenrechner, Tabellenkalkulation, Dokumente, Notizblock, To-Do-Liste) gehören
 * immer dazu.
 *
 * Aus dem Paket ergeben sich die freigeschalteten Apps. Gespeichert werden zusätzlich die ABGESCHALTETEN Apps
 * (kbs_organisationen.apps_aus, Apps::paketeSpeichern()); daran hängen die Sperren je App (Menü, Seiten, KI-Assistent).
 * Für einzelne Benutzer lassen sich Apps zusätzlich sperren (mitBenutzer()).
 */
final class Apps
{
    /** Schaltbare Apps: Schlüssel => [Name, kurze Beschreibung]. Reihenfolge wie in den Paketen. */
    public const SCHALTBAR = [
        'fibu' => ['FIBU', 'Buchhaltung: EÜR oder doppelte Buchführung'],
        'archiv' => ['Archiv', 'Revisionssichere Ablage aller Belege und Dateien (GoBD): Aufbewahrungsfristen, Protokoll, Integritätsprüfung, Prüfer-Export'],
        'rechnungen' => ['Rechnungen', 'Rechnungen stellen, PDF, Zahlungseingang'],
        'lieferanten' => ['Kreditoren', 'Einkauf: Kreditoren (Lieferanten) verwalten und nach Qualität, Liefertreue und Preis bewerten, mit Einstufung und Hinweisen'],
        'anfragen' => ['Anfragen', 'Einkauf: Angebote bei mehreren Lieferanten anfragen (Mailentwurf mit KI) und per Nutzwertanalyse vergleichen'],
        'ausschreibungen' => ['Ausschreibungen', 'Einkauf: Ausschreibung mit gewichteten Zuschlagskriterien, KI-Unterlagen, Bewertungsmatrix, begründetem Zuschlag und Bestellung'],
        'bestellungen' => ['Bestellungen', 'Einkauf: Bestellungen mit Freigabe nach Wertgrenze, Bestellmail (KI), Wareneingang, Lieferverzug und 3-Wege-Abgleich mit der Rechnung'],
        'eingangsrechnungen' => ['Eingangsrechnungen', 'Einkauf: Lieferantenrechnungen auslesen (KI), prüfen, freigeben, bezahlen und in die EÜR buchen'],
        'vertraege' => ['Verträge', 'Einkauf: Lieferverträge mit Fristenüberwachung, Klauselprüfung und KI-Analyse'],
        'ausgaben' => ['Ausgaben', 'Einkauf: Ausgabenanalyse aus der FIBU mit ABC-Klassen, Vorjahresvergleich und KI-Empfehlung'],
        'crm' => ['CRM', 'Verkaufschancen und Pipeline'],
        'kontakte' => ['Kontakte', 'Firmen und Personen mit Verlauf'],
        'marketing' => ['Marketing', 'E-Mail-Reachouts per KI-Agent (nur mit Kontakte)'],
        'projekte' => ['Projekte', 'Projekt- und Portfoliomanagement: Dashboard, Meilensteine, Risiken, Ressourcen, Aufgaben und Zeiten'],
        'agil' => ['Agile Projekte', 'Scrum, Nexus und Kanban (nur mit Projekte)'],
        'fahrtenbuch' => ['Fahrtenbuch', 'Fahrzeuge und Fahrer, Dienst- und Privatfahrten; Kilometergeld rechnet die App „Reisekosten“ ab'],
        'reisekosten' => ['Reisekosten', 'Reisekosten abrechnen, freigeben und erstatten – Kilometergeld, Verpflegungspauschalen und Belege'],
        'personal' => ['Personal', 'Mitarbeiter, Urlaub und Abwesenheiten mit Antrag und Freigabe, Lohnbuchung in die FIBU, Dokumente und Fristen'],
        'mitglieder' => ['Mitglieder', 'Mitgliederverwaltung für Vereine: Mitgliedsarten, Ein- und Austritt, Beiträge, SEPA (nur im Paket Vereinsverwaltung)'],
        'finanzcontrolling' => ['Finanzcontrolling', 'Budget mit Soll-Ist-Vergleich, Liquiditätsvorschau, Kennzahlen, offene Posten und Simulation (braucht die FIBU)'],
        'vertriebscontrolling' => ['Vertriebscontrolling', 'Umsatzziele, Prognose aus der Pipeline, Verkaufstrichter, Kundenanalyse und Simulation (braucht CRM und Rechnungen)'],
        'projektcontrolling' => ['Projektcontrolling', 'Nachkalkulation mit Deckungsbeitrag, Endkostenprognose, offene Leistungen, Auslastung und Simulation (braucht Projekte und Rechnungen)'],
        'wissen' => ['Wissensdatenbank', 'Wissen sammeln, prüfen und finden: Artikel mit Freigabe, Versionen und Prüf-Rhythmus, Anhänge im Archiv, Suche'],
    ];

    /** Immer enthalten, nicht schaltbar und nicht berechnet (fester Bestandteil der Suite). */
    public const IMMER = ['kommunikation' => ['Kommunikation', 'E-Mails lesen, schreiben und beantworten und Geschäftsbriefe verfassen – für jeden Benutzer freigeschaltet'],
        'webagent' => ['KI-Assistent', 'Assistent für die Daten der Organisation – in jeder Organisation freigeschaltet'],
        'taschenrechner' => ['Taschenrechner', 'Werkzeug zum Rechnen mit MwSt, Speicher und Verlauf – für jeden Benutzer freigeschaltet'],
        'tabellen' => ['Tabellenkalkulation', 'Tabellen mit Formeln, privat oder lesend für die Organisation freigegeben – für jeden Benutzer freigeschaltet'],
        'dokumente' => ['Dokumente', 'Texte schreiben und als TXT, DOCX oder ODF herunterladen, privat oder lesend für die Organisation freigegeben – für jeden Benutzer freigeschaltet'],
        'notizen' => ['Notizblock', 'Private Notizen mit Erinnerung und Anhängen – für jeden Benutzer freigeschaltet'],
        'todos' => ['To-Do-Liste', 'Eigene Aufgaben mit Eisenhower, ALPEN-Tagesplan und Pomodoro – für jeden Benutzer freigeschaltet'],
        'kalender' => ['Kalender', 'Eigene Termine mit Serien, Erinnerung und Freigabe für die Organisation – für jeden Benutzer freigeschaltet']];

    /** Lizenzpakete: Schlüssel => [Name, kurze Beschreibung, enthaltene Apps]. Preis je Paket (kbs_app_preise „paket_<schlüssel>“). */
    public const PAKETE = [
        'komplett' => ['Komplettes Paket', 'Alle Apps der KI Business Suite: Finanzen mit Einkauf, Vertrieb, Projekte, Fahrtenbuch, Reisekosten, Personal, Controlling, Archiv und Wissensdatenbank.',
            ['fibu', 'archiv', 'rechnungen', 'lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben',
                'crm', 'kontakte', 'marketing', 'projekte', 'agil', 'fahrtenbuch', 'reisekosten', 'personal', 'finanzcontrolling', 'vertriebscontrolling', 'projektcontrolling', 'wissen']],
        'verein' => ['Vereinsverwaltung', 'Mitgliederverwaltung, FIBU, Kontakte, Projekte, Rechnungen, Reisekosten, Personal, Archiv, Finanz- und Projektcontrolling und Wissensdatenbank – alles für Vereine in einem Paket.',
            ['mitglieder', 'fibu', 'archiv', 'kontakte', 'projekte', 'rechnungen', 'personal', 'reisekosten', 'finanzcontrolling', 'projektcontrolling', 'wissen']],
    ];

    /** Apps, die es nur in einem bestimmten Paket gibt (App => Paket). */
    public const NUR_IM_PAKET = ['mitglieder' => 'verein'];
    /** Rechtsform eingetragener Vereine: ihnen wird nur die Vereinsverwaltung angeboten, allen anderen das Komplette Paket. */
    public const VEREIN_RECHTSFORM = 'e. V.';

    /** Das Paket, das zu dieser Rechtsform gehört. */
    public static function paketFuer(string $rechtsform): string
    {
        return $rechtsform === self::VEREIN_RECHTSFORM ? 'verein' : 'komplett';
    }

    /** Apps, die zusätzlich eingeschaltet sein müssen (wirkt auch bei Sperren einzelner Benutzer). */
    public const BRAUCHT = ['agil' => ['projekte'], 'marketing' => ['kontakte'], 'ausgaben' => ['fibu'], 'finanzcontrolling' => ['fibu'],
        'vertriebscontrolling' => ['crm', 'rechnungen'], 'projektcontrolling' => ['projekte', 'rechnungen']];

    /** Apps mit sensiblen Zahlen: Mitglieder sehen sie nur, wenn ein Administrator sie freigibt (kbs_benutzer.apps_frei). */
    public const NUR_FREIGABE = ['finanzcontrolling', 'vertriebscontrolling', 'projektcontrolling'];

    /** Voraussetzungen einer App. @return list<string> */
    public static function braucht(string $app): array
    {
        return self::BRAUCHT[$app] ?? [];
    }

    // ---------- Pakete ----------

    /** Das Paket aus einer Eingabe bzw. der Spalte paket als Liste: leer oder genau ein gültiger Schlüssel. */
    public static function pakete(string|array|null $wert): array
    {
        $liste = is_array($wert) ? array_map('strval', $wert) : array_map('trim', explode(',', (string)$wert));
        return array_slice(array_values(array_filter(array_keys(self::PAKETE), fn($p) => in_array($p, $liste, true))), 0, 1);
    }

    /** Hat die Organisation (bzw. die Auswahl) das Paket gebucht? */
    public static function hatPaket(string|array|null $wert, string $paket): bool
    {
        return in_array($paket, self::pakete($wert), true);
    }

    /** Gültiger einzelner Paket-Schlüssel, sonst null. */
    public static function paket(?string $wert): ?string
    {
        return isset(self::PAKETE[(string)$wert]) ? (string)$wert : null;
    }

    /** Apps des Pakets (Reihenfolge wie SCHALTBAR). */
    public static function appsDerPakete(array $pakete): array
    {
        $apps = [];
        foreach (self::pakete($pakete) as $p) {
            $apps = array_merge($apps, self::PAKETE[$p][2]);
        }
        return array_values(array_filter(array_keys(self::SCHALTBAR), fn($k) => in_array($k, $apps, true)));
    }

    /**
     * Apps, die es mit diesem Paket nicht gibt: mit der Vereinsverwaltung alle außerhalb des Pakets (u. a. CRM, Marketing,
     * Fahrtenbuch, Einkauf) – auch nicht im Testzeitraum. Sonst keine.
     */
    public static function paketOhne(string|array|null $pakete): array
    {
        $pakete = self::pakete($pakete);
        return $pakete === ['verein'] ? array_values(array_diff(array_keys(self::SCHALTBAR), self::appsDerPakete($pakete))) : [];
    }

    /** Bezeichnung eines Pakets: „Komplettes Paket“ bzw. „Paket Vereinsverwaltung“. */
    public static function paketTitel(string $paket): string
    {
        return $paket === 'verein' ? 'Paket ' . self::PAKETE[$paket][0] : self::PAKETE[$paket][0];
    }

    /** Anzeigename eines Pakets mit seinen Apps, z. B. „Paket Vereinsverwaltung (Mitglieder, FIBU, …)“. */
    public static function paketText(string $paket): string
    {
        return self::paketTitel($paket) . ' (' . implode(', ', self::namen(self::PAKETE[$paket][2])) . ')';
    }

    /** Name des Pakets ('' ohne Paket). */
    public static function paketNamen(array $pakete): string
    {
        return implode(', ', array_map(fn($p) => self::PAKETE[$p][0], self::pakete($pakete)));
    }

    /**
     * Auswahl aus der Plattform-Verwaltung prüfen: genau ein Paket.
     * @return list<string>
     * @throws EingabeFehler
     */
    public static function auswahlPruefen(array $pakete): array
    {
        $roh = array_values(array_filter(array_keys(self::PAKETE), fn($p) => in_array($p, array_map('strval', $pakete), true)));
        if (count($roh) !== 1) {
            throw new EingabeFehler('Bitte genau ein Paket auswählen.');
        }
        return $roh;
    }

    /**
     * Speichert das Paket der Organisation und leitet daraus die abgeschalteten Apps ab.
     * Gibt [vorher an, nachher an] als App-Listen zurück (ohne Testzeitraum gerechnet).
     */
    public static function paketeSpeichern(PDO $pdo, int $orgId, array $pakete): array
    {
        $stmt = $pdo->prepare('SELECT apps_aus, paket FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$orgId]);
        $alt = $stmt->fetch();
        if ($alt === false) {
            throw new EingabeFehler('Die Organisation existiert nicht mehr.');
        }
        $pakete = self::pakete($pakete);
        $apps = self::appsDerPakete($pakete);
        $pdo->prepare('UPDATE kbs_organisationen SET paket = ?, apps_aus = ? WHERE id = ?')
            ->execute([$pakete[0] ?? null, self::wertAusAngehakt($apps), $orgId]);
        WorkflowVorlagen::nachlegen($pdo, $orgId);
        return [self::freigeschaltet(['apps_aus' => (string)$alt['apps_aus'], 'paket' => $alt['paket']]),
            self::freigeschaltet(['apps_aus' => self::wertAusAngehakt($apps), 'paket' => $pakete[0] ?? null])];
    }

    /** Umfang des Testzeitraums als Text: „alle Apps“ bzw. mit Vereinsverwaltung „die Apps des Pakets Vereinsverwaltung“. */
    public static function testUmfang(string|array|null $pakete): string
    {
        return self::pakete($pakete) === ['verein'] ? 'die Apps des Pakets ' . self::PAKETE['verein'][0] : 'alle Apps';
    }

    // ---------- Freischaltung ----------

    /** Abgeschaltete Apps aus der Datenbankspalte (unbekannte Schlüssel werden ignoriert). */
    public static function aus(?string $wert): array
    {
        $liste = array_map('trim', explode(',', (string)$wert));
        return array_values(array_filter(array_keys(self::SCHALTBAR), fn($k) => in_array($k, $liste, true)));
    }

    /**
     * Ist die App für die Organisation freigeschaltet? $org ist eine Zeile mit den Spalten apps_aus und paket.
     * Nicht schaltbare Schlüssel (start, einstellungen, kommunikation, webagent) sind immer an.
     */
    public static function an(array $org, string $app): bool
    {
        if (!isset(self::SCHALTBAR[$app])) {
            return true;
        }
        // Für den angemeldeten Benutzer gesperrte Apps (mitBenutzer()), samt Apps, die eine gesperrte App voraussetzen
        $fuerBenutzerAus = self::aus($org['benutzer_apps_aus'] ?? '');
        if (in_array($app, $fuerBenutzerAus, true) || array_intersect(self::braucht($app), $fuerBenutzerAus) !== []) {
            return false;
        }
        $pakete = self::pakete($org['paket'] ?? null);
        if (in_array($app, self::paketOhne($pakete), true)) {
            return false;
        }
        if (isset(self::NUR_IM_PAKET[$app]) && !in_array(self::NUR_IM_PAKET[$app], $pakete, true)) {
            return false;
        }
        if (self::imTestmodus($org)) {
            // Testzeitraum: alle Apps des Pakets (andere sind oben schon ausgeschlossen); nach Ablauf alle aus
            return !self::testAbgelaufen($org);
        }
        // Apps eines gebuchten Pakets sind immer an, übrige nur, wenn sie nicht abgeschaltet sind
        if (!in_array($app, self::appsDerPakete($pakete), true) && in_array($app, self::aus($org['apps_aus'] ?? ''), true)) {
            return false;
        }
        foreach (self::braucht($app) as $basis) {
            if (!self::an($org, $basis)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Organisation aus Sicht eines Benutzers: Für die Rolle „Mitglied“ kommen dessen gesperrte Apps
     * (kbs_benutzer.apps_gesperrt) als benutzer_apps_aus hinzu; Administratoren dürfen immer alle Apps der Organisation.
     */
    public static function mitBenutzer(array $org, array $benutzer): array
    {
        $org['benutzer_apps_aus'] = '';
        $org['benutzer_rolle'] = (string)($benutzer['rolle'] ?? 'mitglied');
        if (($benutzer['rolle'] ?? 'mitglied') !== 'admin') {
            $ohneFreigabe = array_diff(self::NUR_FREIGABE, self::aus($benutzer['apps_frei'] ?? ''));
            $org['benutzer_apps_aus'] = implode(',', array_unique([...self::aus($benutzer['apps_gesperrt'] ?? ''), ...$ohneFreigabe]));
        }
        return $org;
    }

    /** Schlüssel aller freigeschalteten Apps (Reihenfolge wie SCHALTBAR, ohne die immer enthaltenen). */
    public static function freigeschaltet(array $org): array
    {
        return array_values(array_filter(array_keys(self::SCHALTBAR), fn($k) => self::an($org, $k)));
    }

    /** Wert für apps_aus aus den angehakten Apps. */
    public static function wertAusAngehakt(array $angehakt): string
    {
        $angehakt = array_map('strval', $angehakt);
        return implode(',', array_values(array_filter(array_keys(self::SCHALTBAR), fn($k) => !in_array($k, $angehakt, true))));
    }

    /**
     * Zu welcher App gehört eine Seite? $pfad relativ zur Wurzel der Suite, z. B. „projekte/agil/api.php“.
     * Liefert null für Seiten, die zu keiner schaltbaren App gehören (auch KI-Assistent, Übersicht, Einstellungen).
     */
    public static function ausPfad(string $pfad): ?string
    {
        $pfad = ltrim(str_replace('\\', '/', $pfad), '/');
        if (str_starts_with($pfad, 'projekte/agil/')) {
            return 'agil';
        }
        $ordner = explode('/', $pfad, 2);
        return count($ordner) === 2 && isset(self::SCHALTBAR[$ordner[0]]) ? $ordner[0] : null;
    }

    /** Namen zu Schlüsseln (auch der immer enthaltenen). */
    public static function namen(array $schluessel): array
    {
        return array_map(fn($k) => self::SCHALTBAR[$k][0] ?? self::IMMER[$k][0] ?? $k, $schluessel);
    }

    /** Alle verfügbaren Apps einer Organisation als Text für Mails: Übersicht, …, KI-Assistent, Einstellungen. */
    public static function verfuegbarText(array $apps): string
    {
        return implode(', ', ['Übersicht', ...self::namen($apps), self::IMMER['kommunikation'][0], self::IMMER['webagent'][0], self::IMMER['taschenrechner'][0], self::IMMER['tabellen'][0], self::IMMER['dokumente'][0], self::IMMER['notizen'][0], self::IMMER['todos'][0], self::IMMER['kalender'][0], 'Einstellungen']);
    }

    // ---------- Kostenloser Testzeitraum (kbs_organisationen.testzeitraum) ----------

    public const TEST_TAGE = 30;

    /** Hat die Organisation den Testzeitraum gewählt (und wurde er noch nicht durch eine Auswahl beendet)? */
    public static function imTestmodus(array $org): bool
    {
        return (int)($org['testzeitraum'] ?? 0) === 1;
    }

    /** Ende des Testzeitraums als Zeitstempel: 30 Tage ab Freigabe; null, solange die Organisation nicht freigegeben ist. */
    public static function testBis(array $org): ?int
    {
        if (!self::imTestmodus($org) || empty($org['freigegeben_am'])) {
            return null;
        }
        return (int)strtotime((string)$org['freigegeben_am']) + self::TEST_TAGE * 86400;
    }

    public static function testAbgelaufen(array $org, ?int $jetzt = null): bool
    {
        $bis = self::testBis($org);
        return $bis !== null && ($jetzt ?? time()) >= $bis;
    }

    /** Verbleibende Tage im Testzeitraum (aufgerundet, mindestens 0); null ohne laufenden Testzeitraum. */
    public static function testTageRest(array $org, ?int $jetzt = null): ?int
    {
        $bis = self::testBis($org);
        return $bis === null ? null : max(0, (int)ceil(($bis - ($jetzt ?? time())) / 86400));
    }

    /** Ende als Text „TT.MM.JJJJ“; vor der Freigabe ab heute gerechnet (für Mails bei der Freigabe). */
    public static function testBisText(array $org, ?int $jetzt = null): string
    {
        return date('d.m.Y', self::testBis($org) ?? (($jetzt ?? time()) + self::TEST_TAGE * 86400));
    }

    /** Testzeitraum bei der Registrierung: vorgemerkt ist das Paket der Rechtsform; dessen Apps sind sofort frei. */
    public static function testStarten(PDO $pdo, int $orgId, array $pakete = []): void
    {
        $pdo->prepare("UPDATE kbs_organisationen SET testzeitraum = 1, apps_aus = '', paket = ? WHERE id = ?")
            ->execute([self::pakete($pakete)[0] ?? null, $orgId]);
        WorkflowVorlagen::nachlegen($pdo, $orgId);
    }

    /** Testzeitraum beenden (danach gelten die gebuchten Pakete); der Tag zählt als Vertragsbeginn, falls noch keiner steht. */
    public static function testBeenden(PDO $pdo, int $orgId): void
    {
        $pdo->prepare('UPDATE kbs_organisationen SET testzeitraum = 0, vertrag_beginn = COALESCE(vertrag_beginn, ?) WHERE id = ?')
            ->execute([date('Y-m-d'), $orgId]);
        WorkflowVorlagen::nachlegen($pdo, $orgId);
    }

    /** Angaben-Zeilen für Mails bei gewähltem Testzeitraum. */
    public static function testAngaben(string|array|null $pakete = null): array
    {
        $pakete = self::pakete($pakete);
        return [['Testzeitraum', self::TEST_TAGE . ' Tage kostenlos ab der Freischaltung, ' . self::testUmfang($pakete) . ' freigeschaltet'
            . ($pakete !== [] ? "\nvorgemerkt: " . implode(', ', array_map(self::paketText(...), $pakete)) : '')]];
    }

    // ---------- Preise (eine Preisliste für die ganze Plattform, monatlich netto) ----------

    public const UST_SATZ = 19;

    /** Preis-Schlüssel eines Pakets in kbs_app_preise bzw. in Apps::preise(). */
    public static function paketPreisSchluessel(string $paket): string
    {
        return 'paket_' . $paket;
    }

    /** Alles mit Preis: Preis-Schlüssel => Bezeichnung (die beiden Pakete). */
    public static function preisPositionen(): array
    {
        $liste = [];
        foreach (array_keys(self::PAKETE) as $p) {
            $liste[self::paketPreisSchluessel($p)] = self::paketTitel($p);
        }
        return $liste;
    }

    /** Preise je Paket in Cent (Tabelle kbs_app_preise); fehlende Einträge kosten 0. */
    public static function preise(PDO $pdo): array
    {
        $preise = array_fill_keys(array_keys(self::preisPositionen()), 0);
        foreach ($pdo->query('SELECT app, preis_cent FROM kbs_app_preise')->fetchAll() as $z) {
            if (isset($preise[$z['app']])) {
                $preise[$z['app']] = (int)$z['preis_cent'];
            }
        }
        return $preise;
    }

    /** Betrag aus einer Eingabe wie „49,00“ in Cent (leer = null). @throws EingabeFehler */
    private static function betrag(string $name, string $text): ?int
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        try {
            $cent = Geld::parse($text);
        } catch (EingabeFehler $ex) {
            throw new EingabeFehler($name . ': ' . $ex->getMessage());
        }
        if ($cent < 0 || $cent > 99999999) {
            throw new EingabeFehler($name . ': Der Preis muss zwischen 0 und 999.999,99 € liegen.');
        }
        return $cent;
    }

    /** Speichert die Preisliste aus Eingaben wie „49,00“ (leer = 0). Bei einem ungültigen Betrag wird nichts gespeichert. */
    public static function preiseSpeichern(PDO $pdo, array $eingaben): void
    {
        $cent = [];
        foreach (self::preisPositionen() as $k => $name) {
            $cent[$k] = self::betrag($name, (string)($eingaben[$k] ?? '')) ?? 0;
        }
        $stmt = $pdo->prepare('INSERT INTO kbs_app_preise (app, preis_cent) VALUES (?, ?) ON DUPLICATE KEY UPDATE preis_cent = VALUES(preis_cent)');
        foreach ($cent as $k => $c) {
            $stmt->execute([$k, $c]);
        }
    }

    // ---------- Eigene Preise je Organisation (kbs_organisationen.app_preise, JSON {Preis-Schlüssel: Cent}) ----------

    /** Eigene Preise der Organisation in Cent (nur Positionen mit eigenem Preis). */
    public static function orgPreise(array $org): array
    {
        $daten = json_decode((string)($org['app_preise'] ?? ''), true);
        $preise = [];
        foreach (self::preisPositionen() as $k => $_) {
            if (is_array($daten) && isset($daten[$k]) && is_int($daten[$k]) && $daten[$k] >= 0) {
                $preise[$k] = $daten[$k];
            }
        }
        return $preise;
    }

    /** Geltende Preise der Organisation: eigener Preis, sonst der aus der Preisliste ($preise = Apps::preise()). */
    public static function preiseFuer(array $preise, array $org): array
    {
        return array_replace($preise, self::orgPreise($org));
    }

    /**
     * Speichert die eigenen Preise einer Organisation aus Eingaben wie „49,00“; leer = Preis aus der Preisliste.
     * Wirft EingabeFehler bei ungültigen Beträgen (dann wird nichts gespeichert). Gibt [vorher, nachher] zurück.
     */
    public static function orgPreiseSpeichern(PDO $pdo, int $orgId, array $eingaben): array
    {
        $stmt = $pdo->prepare('SELECT app_preise FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$orgId]);
        $alt = $stmt->fetchColumn();
        if ($alt === false) {
            throw new EingabeFehler('Die Organisation existiert nicht mehr.');
        }
        $neu = [];
        foreach (self::preisPositionen() as $k => $name) {
            $cent = self::betrag($name, (string)($eingaben[$k] ?? ''));
            if ($cent !== null) {
                $neu[$k] = $cent;
            }
        }
        $pdo->prepare('UPDATE kbs_organisationen SET app_preise = ? WHERE id = ?')
            ->execute([$neu === [] ? null : json_encode($neu), $orgId]);
        return [self::orgPreise(['app_preise' => $alt]), $neu];
    }

    /** Preis als Text, z. B. „49,00 €“. */
    public static function preisText(int $cent): string
    {
        return Geld::format($cent, true);
    }

    /**
     * Monatliche Kosten des Pakets: Positionen ([Preis-Schlüssel, Bezeichnung, Cent]), netto, USt und brutto in Cent.
     * 'auswahl' sind die sich ergebenden Apps.
     * @return array{apps: list<array{0:string,1:string,2:int}>, netto:int, ust:int, brutto:int, pakete:list<string>, auswahl:list<string>}
     */
    public static function kosten(array $preise, array $pakete): array
    {
        $pakete = self::pakete($pakete);
        $liste = [];
        $netto = 0;
        foreach ($pakete as $p) {
            $preis = (int)($preise[self::paketPreisSchluessel($p)] ?? 0);
            $liste[] = [self::paketPreisSchluessel($p), self::paketText($p), $preis];
            $netto += $preis;
        }
        $ust = (int)round($netto * self::UST_SATZ / 100);
        return ['apps' => $liste, 'netto' => $netto, 'ust' => $ust, 'brutto' => $netto + $ust, 'pakete' => $pakete,
            'auswahl' => self::appsDerPakete($pakete)];
    }

    /** Kosten einer Organisation mit ihren geltenden Preisen und ihrem Paket. */
    public static function kostenFuerOrg(array $preise, array $org): array
    {
        return self::kosten(self::preiseFuer($preise, $org), self::pakete($org['paket'] ?? null));
    }

    /** Hinweis neben jedem Jahresbetrag. */
    public static function rabattHinweis(): string
    {
        return 'inkl. ' . AbrechnungPlan::RABATT_PROZENT . ' % Jahresrabatt';
    }

    /** Angaben-Zeilen für Mails: gebuchtes Paket mit Preis und monatliche Kosten. */
    public static function kostenAngaben(array $kosten): array
    {
        if (!empty($kosten['test'])) {
            return self::testAngaben($kosten['pakete'] ?? null);
        }
        $positionen = $kosten['apps'] === [] ? 'keine'
            : implode("\n", array_map(fn($a) => $a[1] . ': ' . self::preisText($a[2]), $kosten['apps']));
        $angaben = [
            ['Gebuchtes Paket', $positionen],
            ['Monatliche Kosten', self::preisText($kosten['netto']) . ' zzgl. ' . self::UST_SATZ . ' % USt (' . self::preisText($kosten['ust']) . ')'
                . "\n= " . self::preisText($kosten['brutto']) . ' brutto pro Monat'],
        ];
        if (isset($kosten['zahlungsweise'])) {
            $a = self::abrechnung($kosten);
            $angaben[] = ['Zahlungsweise', ($a['monate'] > 1 ? 'jährlich, 12 Monate im Voraus' : 'monatlich')
                . ($a['monate'] > 1 ? "\n" . self::preisText($a['netto']) . ' zzgl. USt = ' . self::preisText($a['brutto']) . ' brutto pro Jahr (' . self::rabattHinweis() . ')' : '')];
        }
        return $angaben;
    }

    // ---------- Zahlungsweise (kbs_organisationen.zahlungsweise) ----------

    public const ZAHLUNGSWEISEN = ['monatlich' => 'Monatliche Zahlungsweise', 'jaehrlich' => 'Jährliche Zahlungsweise'];

    /** Gültige Zahlungsweise aus einer Eingabe (Standard monatlich). */
    public static function zahlungsweise(?string $wert): string
    {
        return isset(self::ZAHLUNGSWEISEN[(string)$wert]) ? (string)$wert : 'monatlich';
    }

    public static function zahlungsweiseSpeichern(PDO $pdo, int $orgId, string $zahlungsweise): void
    {
        $pdo->prepare('UPDATE kbs_organisationen SET zahlungsweise = ? WHERE id = ?')->execute([self::zahlungsweise($zahlungsweise), $orgId]);
    }

    /**
     * Abrechnungsbetrag je Zahlungsweise aus Apps::kosten() (+ 'zahlungsweise'): monatlich 1 Monat, jährlich 12 Monate
     * abzüglich Jahresrabatt (AbrechnungPlan::RABATT_PROZENT, wie auf der Rechnung der Plattform-Abrechnung).
     * netto = Betrag nach Rabatt.
     * @return array{zahlungsweise:string, monate:int, rabatt:int, netto:int, ust:int, brutto:int}
     */
    public static function abrechnung(array $kosten): array
    {
        $zw = self::zahlungsweise($kosten['zahlungsweise'] ?? null);
        $monate = $zw === 'jaehrlich' ? 12 : 1;
        $betrag = AbrechnungPlan::betrag([[null, '', (int)$kosten['netto']]], $monate, $zw === 'jaehrlich');
        $netto = $betrag['netto'];
        $ust = (int)round($netto * self::UST_SATZ / 100);
        return ['zahlungsweise' => $zw, 'monate' => $monate, 'rabatt' => $betrag['rabatt'], 'netto' => $netto, 'ust' => $ust, 'brutto' => $netto + $ust];
    }

}
