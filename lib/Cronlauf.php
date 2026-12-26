<?php
declare(strict_types=1);

/**
 * Die neun Cron-Aufgaben der Suite und ihre vier Sammelaufrufe (bin/cron.php). Jede Aufgabe gibt ihre Meldung aus und
 * liefert die Zahl der Fehler. Die Einzelskripte in bin/ nutzen dieselben Funktionen.
 */
final class Cronlauf
{
    /** Gruppe => Aufgaben in Laufreihenfolge. Der Datenexport steht allein: Er kann lange dauern und viel Speicher brauchen. */
    public const GRUPPEN = [
        'laufend' => ['web-anfragen', 'workflow-posteingang', 'termin-erinnerungen'],
        'export' => ['kuendigungen'],
        'buchhaltung' => ['dauerbuchungen', 'plattform-abrechnung', 'workflow-ausloeser'],
        'mails' => ['personal-fristen', 'test-erinnerung', 'marketing-followups'],
    ];

    /**
     * Führt eine Gruppe aus. Eine gescheiterte Aufgabe hält die folgenden nicht auf. Ein Abbruch durch PHP selbst
     * (Zeit, Speicher) beendet dagegen den ganzen Aufruf.
     *
     * @param array<string,callable(PDO):int>|null $aufgaben nur für Tests
     * @return int Exit-Code: 0 ohne Fehler, sonst 1
     */
    public static function gruppe(string $gruppe, PDO $pdo, ?array $aufgaben = null): int
    {
        $aufgaben ??= self::aufgaben();
        $code = 0;
        foreach (self::GRUPPEN[$gruppe] as $name) {
            try {
                if ($aufgaben[$name]($pdo) > 0) {
                    $code = 1;
                }
            } catch (Throwable $ex) {
                $code = 1;
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[KBS] Cron ' . $name . ' abgebrochen: ' . $ex->getMessage());
                self::melde($name . ': abgebrochen (siehe Fehlerprotokoll)');
            }
        }
        return $code;
    }

    /** @return array<string,callable(PDO):int> in der Reihenfolge der Gruppen */
    public static function aufgaben(): array
    {
        return [
            'web-anfragen' => self::webAnfragen(...),
            'workflow-posteingang' => self::posteingang(...),
            'termin-erinnerungen' => self::terminErinnerungen(...),
            'kuendigungen' => self::kuendigungen(...),
            'dauerbuchungen' => self::dauerbuchungen(...),
            'plattform-abrechnung' => self::plattformAbrechnung(...),
            'workflow-ausloeser' => self::workflowAusloeser(...),
            'personal-fristen' => self::personalFristen(...),
            'test-erinnerung' => self::testErinnerung(...),
            'marketing-followups' => self::marketingFollowups(...),
        ];
    }

    private static function melde(string $text): void
    {
        echo date('Y-m-d H:i') . ' – ' . $text . "\n";
    }

    private static function webAnfragen(PDO $pdo): int
    {
        @set_time_limit(280);
        $erg = WebAnfragen::lauf($pdo);
        self::melde("Web-Anfragen: {$erg['webseiten']} Webseite(n) geprüft, {$erg['uebernommen']} Anfrage(n) eingetragen" . ($erg['fehler'] > 0 ? ", Fehler: {$erg['fehler']}" : ''));
        return $erg['fehler'];
    }

    private static function posteingang(PDO $pdo): int
    {
        @set_time_limit(540);
        $erg = PosteingangWorkflow::lauf($pdo);
        self::melde("Posteingang-Workflows: {$erg['regeln']} geprüft, {$erg['gesendet']} Nachricht(en) gesendet" . ($erg['fehler'] > 0 ? ", Fehler: {$erg['fehler']}" : ''));
        return $erg['fehler'];
    }

    private static function kuendigungen(PDO $pdo): int
    {
        // Große Exporte brauchen Zeit, aber ein hängender Lauf soll nicht ewig laufen (der nächste Tag versucht es erneut).
        @set_time_limit(3600);
        // Große Exporte brauchen Speicher: memory_limit auf mindestens 1024M anheben (nie senken; -1 = unbegrenzt bleibt).
        // Bricht ein Export trotzdem ab, meldet das der nächste Lauf (Kuendigung::EXPORT_BEGONNEN).
        $grenze = trim((string)ini_get('memory_limit'));
        if ($grenze !== '-1') {
            $bytes = (int)$grenze;
            $bytes *= match (strtolower(substr($grenze, -1))) {
                'g' => 1024 ** 3,
                'm' => 1024 ** 2,
                'k' => 1024,
                default => 1,
            };
            if ($bytes < 1024 ** 3) {
                ini_set('memory_limit', '1024M');
            }
        }
        if (!defined('OEFFENTLICHE_URL') || (string)OEFFENTLICHE_URL === '') {
            fwrite(STDERR, "Hinweis: OEFFENTLICHE_URL ist nicht gesetzt – die Download-Links zeigen auf https://hsc-sa.de.\n");
        }
        $erg = (new Kuendigung($pdo))->lauf();
        self::melde("Kündigungen: {$erg['exporte']} Export(e) erstellt, {$erg['erinnert']} Erinnerung(en) vor Linkablauf, "
            . "{$erg['faellig']} fällige Löschung(en) gemeldet, {$erg['entfernt']} Datei(en) und {$erg['protokoll']} alte(r) Protokolleintrag/-einträge entfernt"
            . ($erg['fehler'] > 0 ? ", gescheitert: {$erg['fehler']} (siehe daten/fehler.log)" : ''));
        return $erg['fehler'];
    }

    private static function dauerbuchungen(PDO $pdo): int
    {
        @set_time_limit(0);
        $erg = Dauerbuchungen::alleNachholen($pdo);
        self::melde("Dauerbuchungen: {$erg['gebucht']} gebucht in {$erg['orgs']} Organisation(en)" . ($erg['fehler'] > 0 ? ", {$erg['fehler']} Fehler (siehe Dauerbuchungen in der FIBU)" : ''));
        return $erg['fehler'];
    }

    private static function plattformAbrechnung(PDO $pdo): int
    {
        @set_time_limit(0);
        $gewechselt = PaketWechsel::anwenden($pdo);
        if ($gewechselt > 0) {
            self::melde("Vorgemerkte Wechsel: {$gewechselt} Organisation(en) umgestellt.");
        }
        $abrechnung = new PlattformAbrechnung($pdo);
        if (!$abrechnung->aktiv()) {
            self::melde('Plattform-Abrechnung: nicht eingeschaltet (Plattform-Verwaltung, Abschnitt „Abrechnung“).');
            return 0;
        }
        foreach ($abrechnung->voraussetzungen() as $satz) {
            fwrite(STDERR, 'Hinweis: ' . $satz . "\n");
        }
        $erg = $abrechnung->lauf();
        self::melde("Plattform-Abrechnung: {$erg['geplant']} Zeitraum/Zeiträume neu geplant, {$erg['versendet']} Rechnung(en) versendet"
            . ($erg['fehler'] > 0 ? ", gescheitert: {$erg['fehler']} (siehe Plattform-Verwaltung und daten/fehler.log)" : ''));
        return $erg['fehler'];
    }

    private static function terminErinnerungen(PDO $pdo): int
    {
        @set_time_limit(0);
        [$ok, $fehler] = TerminErinnerung::senden($pdo);
        self::melde("Terminerinnerungen verschickt: $ok" . ($fehler > 0 ? ", gescheitert: $fehler (siehe daten/fehler.log)" : ''));
        return $fehler;
    }

    private static function workflowAusloeser(PDO $pdo): int
    {
        @set_time_limit(0);
        $erg = WorkflowAusloeser::zeit($pdo);
        self::melde("Workflow-Auslöser: {$erg['laeufe']} neue(r) Lauf/Läufe in {$erg['organisationen']} Organisation(en)" . ($erg['fehler'] > 0 ? ", gescheitert: {$erg['fehler']} (siehe Fehlerprotokoll)" : ''));
        return $erg['fehler'];
    }

    private static function personalFristen(PDO $pdo): int
    {
        @set_time_limit(0);
        [$ok, $fehler] = Personal::fristenErinnern($pdo);
        self::melde("Fristerinnerungen Personal verschickt: $ok Organisation(en)" . ($fehler > 0 ? ", gescheitert: $fehler (siehe Fehlerprotokoll)" : ''));
        return $fehler;
    }

    private static function testErinnerung(PDO $pdo): int
    {
        @set_time_limit(0);
        [$ok, $fehler] = KundeWerden::erinnern($pdo, absoluteUrl('einstellungen/kunde-werden.php'));
        self::melde("Erinnerungen verschickt: $ok" . ($fehler > 0 ? ", gescheitert: $fehler (siehe daten/fehler.log)" : ''));
        return $fehler;
    }

    private static function marketingFollowups(PDO $pdo): int
    {
        @set_time_limit(0);
        [$anzahl, $fehler] = Marketing::followupsSenden($pdo);
        self::melde("Follow-ups gesendet: $anzahl" . ($fehler > 0 ? ", gescheitert: $fehler (siehe daten/fehler.log)" : ''));
        return $fehler;
    }
}
