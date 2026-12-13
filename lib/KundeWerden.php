<?php
declare(strict_types=1);

/**
 * Vom kostenlosen Testzeitraum zum Kunden: 31 Tage nach der Freigabe (der Testzeitraum ist dann einen Tag
 * abgelaufen) fragt eine Mail im Design der Suite den Administrator, ob die Organisation Kunde werden möchte
 * (bin/test-erinnerung.php, täglich per Cron). Auf der Seite einstellungen/kunde-werden.php wählt der Administrator
 * Pakete und Zahlungsweise; danach endet der Testzeitraum, die Apps sind freigeschaltet, der Administrator bekommt eine
 * Willkommensmail, der Betreiber eine Nachricht, und die Plattform-Abrechnung startet den Vertrag (jährlich und am 1.:
 * erste Rechnung sofort, sonst monatlich am 1. des Folgemonats).
 *
 * Jede Organisation wird nur einmal erinnert (kbs_organisationen.test_erinnert_am).
 */
final class KundeWerden
{
    /** Empfänger der Mail „App-Auswahl geändert“, überschreibbar mit AENDERUNG_AN in config.php. */
    public const AENDERUNG_EMPFAENGER = 'kbs-admin@hsc-sa.de';

    public static function aenderungEmpfaenger(): string
    {
        return defined('AENDERUNG_AN') && (string)AENDERUNG_AN !== '' ? (string)AENDERUNG_AN : self::AENDERUNG_EMPFAENGER;
    }

    /** Tage nach der Freigabe, nach denen die Erinnerung verschickt wird. */
    public const ERINNERUNG_NACH_TAGEN = 31;

    /** Organisationen im Testzeitraum, deren Erinnerung fällig ist, jeweils mit erstem Administrator unter 'admin'. */
    public static function faellige(PDO $pdo, ?int $jetzt = null): array
    {
        $grenze = date('Y-m-d H:i:s', ($jetzt ?? time()) - self::ERINNERUNG_NACH_TAGEN * 86400);
        $stmt = $pdo->prepare("SELECT * FROM kbs_organisationen WHERE testzeitraum = 1 AND freigabe_status = 'freigegeben'
            AND freigegeben_am IS NOT NULL AND freigegeben_am <= ? AND test_erinnert_am IS NULL ORDER BY id");
        $stmt->execute([$grenze]);
        $liste = [];
        foreach ($stmt->fetchAll() as $org) {
            $org['admin'] = self::admin($pdo, (int)$org['id']);
            if ($org['admin'] !== null) {
                $liste[] = $org;
            }
        }
        return $liste;
    }

    /** Erster aktiver Administrator der Organisation (id, name, email, benutzername) oder null. */
    public static function admin(PDO $pdo, int $orgId): ?array
    {
        $a = $pdo->prepare("SELECT id, name, email, benutzername FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id LIMIT 1");
        $a->execute([$orgId]);
        return $a->fetch() ?: null;
    }

    /**
     * Verschickt alle fälligen Erinnerungen und merkt sie vor. Ein gescheiterter Versand wird protokolliert und beim
     * nächsten Lauf wiederholt. Gibt [verschickt, gescheitert] zurück.
     */
    public static function erinnern(PDO $pdo, string $link, ?int $jetzt = null): array
    {
        $ok = 0;
        $fehler = 0;
        foreach (self::faellige($pdo, $jetzt) as $org) {
            try {
                Mail::senden((string)$org['admin']['email'], (string)$org['admin']['name'], self::erinnerungMail($org, $org['admin'], $link));
                $pdo->prepare('UPDATE kbs_organisationen SET test_erinnert_am = ? WHERE id = ?')
                    ->execute([date('Y-m-d H:i:s', $jetzt ?? time()), (int)$org['id']]);
                $ok++;
            } catch (Throwable $ex) {
                $fehler++;
                self::protokoll('Erinnerung an Organisation ' . $org['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
        return [$ok, $fehler];
    }

    /** Mail an den Administrator: Testzeitraum vorbei – Kunde werden? */
    public static function erinnerungMail(array $org, array $admin, string $link): array
    {
        return [
            'betreff' => 'Ihr Testzeitraum ist vorbei – möchten Sie Kunde der KI Business Suite werden?',
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => 'der kostenlose Testzeitraum Ihrer Organisation „' . $org['name'] . '“ in der KI Business Suite ist am '
                . Apps::testBisText($org) . ' zu Ende gegangen. Wir hoffen, die Suite hat Ihnen gefallen.'
                . "\n\nMöchten Sie weiter damit arbeiten und Kunde werden? Dann melden Sie sich an und wählen unter „Kunde werden“ die Pakete, "
                . 'die Sie nutzen möchten (Finanzen, Vertrieb, Arbeit oder die Vereinsverwaltung), sowie die Zahlungsweise (monatlich oder jährlich). Die Apps sind sofort wieder freigeschaltet, '
                . 'die erste Rechnung bekommen Sie per E-Mail.'
                . "\n\nIhre Daten aus dem Testzeitraum sind vollständig erhalten.",
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Organisations-ID', (string)$org['kennung']],
                ['Testzeitraum', 'bis ' . Apps::testBisText($org)],
            ],
            'knopf' => ['text' => 'Jetzt Kunde werden', 'url' => $link],
            'nachsatz' => 'Zur Anmeldung brauchen Sie die Organisations-ID, Ihren Benutzernamen und Ihr Passwort. Möchten Sie nicht weitermachen, '
                . 'müssen Sie nichts tun – es entstehen keine Kosten.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    /**
     * Schließt den Testzeitraum mit der Auswahl des Administrators ab: Pakete, Zusatz und Zahlungsweise speichern,
     * Testzeitraum beenden, Willkommensmail an den Administrator, Nachricht an den Betreiber, danach Vertragsstart der
     * Plattform-Abrechnung (PlattformAbrechnung::vertragsstart(), wirft nie). Wirft EingabeFehler bei ungültiger Auswahl
     * (dann ändert sich nichts). Gibt die Kosten (Apps::kosten() + zahlungsweise) zurück.
     */
    public static function abschliessen(PDO $pdo, int $orgId, array $pakete, array $zusatz, string $zahlungsweise): array
    {
        [$pakete, $zusatz] = Apps::auswahlPruefen($pakete, $zusatz);
        $orgs = new Organisationen($pdo);
        $org = $orgs->nachId($orgId);
        if ($org === null || !Apps::imTestmodus($org)) {
            throw new EingabeFehler('Ihre Organisation ist nicht (mehr) im Testzeitraum – die Apps sind bereits festgelegt.');
        }
        $admin = self::admin($pdo, $orgId);
        if ($admin === null) {
            throw new EingabeFehler('Für die Organisation ist kein aktiver Administrator hinterlegt.');
        }
        $zahlungsweise = Apps::zahlungsweise($zahlungsweise);
        $pdo->beginTransaction();
        try {
            Apps::testBeenden($pdo, $orgId);
            Apps::paketeSpeichern($pdo, $orgId, $pakete, $zusatz);
            Apps::zahlungsweiseSpeichern($pdo, $orgId, $zahlungsweise);
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        $org = $orgs->nachId($orgId);
        $kosten = self::aktuelleKosten($pdo, $org);

        // Mails: ein gescheiterter Versand macht die Umstellung nicht rückgängig, wird aber protokolliert.
        try {
            Mail::senden((string)$admin['email'], (string)$admin['name'], self::willkommenMail($org, $admin, $kosten));
        } catch (Throwable $ex) {
            self::protokoll('Willkommensmail an Organisation ' . $org['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
        }
        try {
            Mail::senden(Freigabe::empfaenger(), '', self::betreiberMail($org, $admin, $kosten));
        } catch (Throwable $ex) {
            self::protokoll('Nachricht an den Betreiber zu Organisation ' . $org['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
        }
        // Nach dem Commit und nach der Willkommensmail: die erste Jahresrechnung folgt „in wenigen Augenblicken“
        PlattformAbrechnung::vertragsstart($pdo, $orgId);
        return $kosten;
    }

    /**
     * Willkommensmail an den Administrator nach der Auswahl: Apps freigeschaltet, wann die erste Rechnung kommt (ohne Anhang).
     * $heute: Tag des Vertragsbeginns (Standard: heute; für Tests).
     */
    public static function willkommenMail(array $org, array $admin, array $kosten, ?string $heute = null): array
    {
        $ersteRechnung = PlattformAbrechnung::ersteRechnungSatz($kosten, true, $heute);
        return [
            'betreff' => 'Willkommen als Kunde der KI Business Suite',
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => 'vielen Dank, dass sich Ihre Organisation „' . $org['name'] . '“ für die KI Business Suite entschieden hat. '
                . 'Der Testzeitraum ist beendet, die Apps der gewählten Pakete sind ab sofort freigeschaltet.'
                . ($ersteRechnung !== '' ? "\n\n" . $ersteRechnung : ''),
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Organisations-ID', (string)$org['kennung']],
                ...Apps::kostenAngaben($kosten),
            ],
            'knopf' => ['text' => 'Zur KI Business Suite', 'url' => absoluteUrl('anmelden.php')],
            'nachsatz' => 'Weitere Pakete oder eine andere Zahlungsweise? Das können Sie jederzeit selbst unter Einstellungen → „Apps & Kosten“ ändern.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    /** Nachricht an den Betreiber: eine Organisation aus dem Testzeitraum ist Kunde geworden ($heute: Vertragsbeginn, Standard heute). */
    public static function betreiberMail(array $org, array $admin, array $kosten, ?string $heute = null): array
    {
        $ab = Apps::abrechnung($kosten);
        $sofort = $ab['monate'] > 1 || PlattformAbrechnung::amErsten($heute);
        return [
            'betreff' => 'Neuer Kunde nach dem Testzeitraum: ' . $org['name'],
            'anrede' => 'Hallo Herrmann,',
            'text' => 'die Organisation „' . $org['name'] . '“ hat nach dem Testzeitraum Pakete und Zahlungsweise gewählt und ist jetzt Kunde. '
                . 'Die Apps sind freigeschaltet'
                . ($ab['brutto'] <= 0 ? '; eine Rechnung ist nicht nötig (0,00 €).'
                    : ($sofort ? '; die erste ' . ($ab['monate'] > 1 ? 'Jahresrechnung' : 'Monatsrechnung') . ' erstellt die Plattform-Abrechnung sofort.'
                        : '; die erste Monatsrechnung folgt am 1. des Folgemonats.')),
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Organisations-ID', (string)$org['kennung']],
                ['Administrator', $admin['name'] . ' <' . $admin['email'] . '>'],
                ...Apps::kostenAngaben($kosten),
            ],
            'knopf' => ['text' => 'Zur Plattform-Verwaltung', 'url' => absoluteUrl('plattform/index.php')],
            'nachsatz' => 'Pakete und Preise kannst du in der Plattform-Verwaltung jederzeit ändern.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Deine KI Business Suite',
        ];
    }

    // ---------- Kunden: Apps und Zahlungsweise selbst ändern (einstellungen/apps.php) ----------

    /** Monatliche Kosten der Organisation mit ihren geltenden Preisen, Paketen und Zusatz (+ zahlungsweise). */
    public static function aktuelleKosten(PDO $pdo, array $org): array
    {
        return Apps::kostenFuerOrg(Apps::preise($pdo), $org) + ['zahlungsweise' => Apps::zahlungsweise($org['zahlungsweise'] ?? null)];
    }

    /**
     * Der Administrator einer Kunden-Organisation (nicht im Testzeitraum) ändert Apps und Zahlungsweise
     * (PaketWechsel::aendern()): Neues gilt sofort (Jahreskunden bekommen eine anteilige Zusatzrechnung), Abbestelltes
     * und ein Wechsel der Zahlungsweise werden zum Ende des Monats bzw. der Laufzeit vorgemerkt. Der Betreiber bekommt
     * eine Mail im Erscheinungsbild der Organisation mit den Kosten vorher/nachher und den Daten.
     * Wirft EingabeFehler bei ungültiger oder unveränderter Auswahl (verglichen mit dem geplanten Stand samt
     * Vormerkungen) und solange eine Kündigung läuft (dann ändert sich nichts).
     * Gibt ['vorher' => Kosten, 'nachher' => Kosten, 'wechsel' => Ergebnis von PaketWechsel::aendern()] zurück; die
     * Kosten (je Apps::kosten() + zahlungsweise) gelten für den geplanten Stand vor bzw. nach der Änderung.
     * $heute: Tag der Änderung (Standard: heute; für Tests).
     */
    public static function appsAendern(PDO $pdo, int $orgId, array $pakete, array $zusatz, string $zahlungsweise, array $geaendertVon, ?string $heute = null): array
    {
        [$pakete, $zusatz] = Apps::auswahlPruefen($pakete, $zusatz);
        $zahlungsweise = Apps::zahlungsweise($zahlungsweise);
        $orgs = new Organisationen($pdo);
        $org = $orgs->nachId($orgId);
        if ($org === null || Apps::imTestmodus($org)) {
            throw new EingabeFehler('Im Testzeitraum wählt ihr Pakete und Zahlungsweise unter „Kunde werden“.');
        }
        $pdo->beginTransaction();
        try {
            // Mit gesperrter Organisation, damit nicht gleichzeitig eine Kündigung entsteht.
            $kuendigungen = new Kuendigung($pdo);
            $org = $kuendigungen->orgSperren($orgId);
            $laufende = $kuendigungen->laufende($orgId);
            if ($laufende !== null) {
                throw new EingabeFehler('Der Vertrag ist zum ' . Kuendigung::datumText($laufende['vertragsende'])
                    . ' gekündigt. Solange die Kündigung läuft, lassen sich Pakete und Zahlungsweise nicht ändern.');
            }
            $vorher = self::aktuelleKosten($pdo, PaketWechsel::geplant($org));
            if ($vorher['pakete'] === $pakete && $vorher['zusatz'] === $zusatz && $vorher['zahlungsweise'] === $zahlungsweise) {
                throw new EingabeFehler('Die Auswahl ist unverändert – es gibt nichts zu speichern.');
            }
            $wechsel = PaketWechsel::aendern($pdo, $orgId, $pakete, $zusatz, $zahlungsweise, $heute);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
        if ($wechsel['neu'] !== []) {
            PlattformAbrechnung::nachholen($pdo, $orgId, $heute); // Zusatzrechnung eines Jahreskunden; wirft nie
        }
        $org = $orgs->nachId($orgId);
        $nachher = self::aktuelleKosten($pdo, PaketWechsel::geplant($org));
        try {
            Mail::senden(self::aenderungEmpfaenger(), '', self::aenderungMail($org, $geaendertVon, $vorher, $nachher, $wechsel));
        } catch (Throwable $ex) {
            self::protokoll('Nachricht an den Betreiber zur App-Änderung von Organisation ' . $org['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
        }
        return ['vorher' => $vorher, 'nachher' => $nachher, 'wechsel' => $wechsel];
    }

    /**
     * Sätze für die Rückmeldung nach dem Speichern (einstellungen/apps.php): was sofort gilt und was vorgemerkt ist.
     * $wechsel = Ergebnis von PaketWechsel::aendern(). Leer, wenn sich bei laufendem Vertrag an Auswahl und Vormerkung
     * nichts geändert hat (der Betreiber ändert nur Preise).
     */
    public static function wechselText(array $wechsel): string
    {
        $saetze = [];
        if ($wechsel['neu'] !== []) {
            $saetze[] = 'Neu gebuchte Pakete gelten ab sofort.';
        }
        if ($wechsel['ab'] !== null) {
            $saetze[] = 'Abbestelltes bleibt bis zum ' . Kuendigung::datumText((new DateTimeImmutable($wechsel['ab']))->modify('-1 day')->format('Y-m-d'))
                . ' nutzbar; die geänderte Auswahl gilt ab dem ' . Kuendigung::datumText($wechsel['ab']) . '.';
        }
        if ($wechsel['zahlungsweiseAb'] !== null) {
            $saetze[] = 'Die Zahlungsweise wechselt zum ' . Kuendigung::datumText($wechsel['zahlungsweiseAb']) . '.';
        }
        if (!empty($wechsel['entfaellt'])) {
            $saetze[] = 'Die vorgemerkte Änderung entfällt.';
        } else {
            // Nur ein Teil der Vormerkung zurückgenommen: benennen, was entfällt
            if (!empty($wechsel['zurueck'])) {
                $saetze[] = 'Die Vormerkung für ' . implode(', ', $wechsel['zurueck']) . ' entfällt.';
            }
            if (!empty($wechsel['zahlungsweiseEntfaellt'])) {
                $saetze[] = 'Der vorgemerkte Wechsel der Zahlungsweise entfällt.';
            }
        }
        if ($saetze !== []) {
            return implode(' ', $saetze);
        }
        return ($wechsel['sofort'] ?? true) ? 'Die Änderung gilt ab sofort.' : '';
    }

    /** Differenz der monatlichen Nettokosten als Text, z. B. „+ 20,00 € pro Monat (Mehrkosten)“. */
    public static function differenzText(int $centVorher, int $centNachher): string
    {
        $d = $centNachher - $centVorher;
        if ($d === 0) {
            return 'unverändert';
        }
        return ($d > 0 ? '+ ' : '− ') . Apps::preisText(abs($d)) . ' pro Monat netto (' . ($d > 0 ? 'Mehrkosten' : 'Ersparnis') . ')';
    }

    /**
     * Mail an den Betreiber im Erscheinungsbild der Organisation: Pakete bzw. Zahlungsweise wurden geändert, mit den
     * tatsächlichen Daten („Neu: ab sofort“, „Abbestellt zum …“, „Zahlungsweise ab …“). $vorher/$nachher: Kosten des
     * geplanten Stands, $org: Organisation nach der Änderung, $wechsel: Ergebnis von PaketWechsel::aendern()
     * (null = alles ab sofort).
     */
    public static function aenderungMail(array $org, array $geaendertVon, array $vorher, array $nachher, ?array $wechsel = null): array
    {
        // Positionen (Pakete und Zusatz) vorher und nachher: Preis-Schlüssel => Bezeichnung
        $vorherPos = array_column($vorher['apps'], 1, 0);
        $nachherPos = array_column($nachher['apps'], 1, 0);
        $neu = array_diff_key($nachherPos, $vorherPos);
        $weg = array_values(array_diff_key($vorherPos, $nachherPos));
        $sofortSchluessel = $wechsel['neu'] ?? array_keys($neu);
        $jetzt = array_column(Apps::kosten([], Apps::pakete($org['paket'] ?? null), Apps::gebuchterZusatz($org))['apps'], 0);
        $ab = isset($wechsel['ab']) ? Kuendigung::datumText($wechsel['ab']) : null;
        $zwAb = isset($wechsel['zahlungsweiseAb']) ? Kuendigung::datumText($wechsel['zahlungsweiseAb']) : null;
        $sofort = $spaeter = $zurueck = [];
        foreach ($neu as $schluessel => $name) {
            if (in_array($schluessel, $sofortSchluessel, true)) {
                $sofort[] = $name;
            } elseif (in_array($schluessel, $jetzt, true)) {
                $zurueck[] = $name; // war abbestellt, die Abbestellung ist zurückgenommen
            } else {
                $spaeter[] = $name; // Wechsel von oder zur Vereinsverwaltung: als Ganzes zum Ende
            }
        }
        // Abbestellt wird nur, was jetzt gebucht ist; eine vorgemerkte, nie gebuchte Position ist nur verworfen
        $verworfen = array_values(array_intersect_key(array_diff_key($vorherPos, $nachherPos), array_flip(array_diff(array_keys($vorherPos), $jetzt))));
        $weg = array_values(array_diff($weg, $verworfen));
        $zwGeaendert = $vorher['zahlungsweise'] !== $nachher['zahlungsweise'];
        $angaben = [
            ['Organisation', (string)$org['name']],
            ['Organisations-ID', (string)$org['kennung']],
            ['Geändert von', $geaendertVon['name'] . ' <' . $geaendertVon['email'] . '>'],
            ['Geändert am', date('d.m.Y, H:i') . ' Uhr'],
        ];
        if ($sofort !== []) {
            $angaben[] = ['Neu: ab sofort', implode("\n", $sofort)];
        }
        if ($spaeter !== []) {
            $angaben[] = ['Neu ' . ($ab !== null ? 'zum ' . $ab : 'ab sofort'), implode("\n", $spaeter)];
        }
        if ($zurueck !== []) {
            $angaben[] = ['Abbestellung zurückgenommen', implode("\n", $zurueck)];
        }
        if ($weg !== []) {
            $angaben[] = [$ab !== null ? 'Abbestellt zum ' . $ab : 'Abbestellt', implode("\n", $weg)];
        }
        if ($verworfen !== []) {
            $angaben[] = ['Vormerkung zurückgenommen', implode("\n", $verworfen)];
        }
        if ($zwGeaendert) {
            $angaben[] = [$zwAb !== null ? 'Zahlungsweise ab ' . $zwAb : 'Zahlungsweise', Apps::ZAHLUNGSWEISEN[$vorher['zahlungsweise']] . ' → ' . Apps::ZAHLUNGSWEISEN[$nachher['zahlungsweise']]
                . ($zwAb === null && $wechsel !== null ? ' (vorgemerkter Wechsel zurückgenommen)' : '')];
        }
        $angaben[] = ['Bisher', Apps::preisText($vorher['netto']) . ' netto / ' . Apps::preisText($vorher['brutto']) . ' brutto pro Monat'];
        $angaben[] = ['Differenz', self::differenzText($vorher['netto'], $nachher['netto'])];
        $angaben = array_merge($angaben, Apps::kostenAngaben($nachher));

        $saetze = [];
        if ($sofort !== []) {
            $saetze[] = 'Neu gebuchte Pakete gelten ab sofort' . (Apps::zahlungsweise($org['zahlungsweise'] ?? null) === 'jaehrlich'
                ? '; bei jährlicher Zahlungsweise werden sie anteilig nachberechnet (Zusatzrechnung), sofern volle Monate bis zum Laufzeitende verbleiben.' : '.');
        }
        if ($ab !== null && ($weg !== [] || $spaeter !== [])) {
            $saetze[] = 'Die geänderte Auswahl gilt ab dem ' . $ab . ($weg !== [] ? '; Abbestelltes bleibt bis dahin nutzbar.' : '.');
        }
        if ($zwGeaendert) {
            $saetze[] = $zwAb !== null ? 'Die Zahlungsweise wechselt zum ' . $zwAb . '.' : 'Der vorgemerkte Wechsel der Zahlungsweise ist zurückgenommen.';
        }
        return [
            'betreff' => 'Die Auswahl von Paketen in der KI Business Suite wurde geändert: ' . $geaendertVon['name'] . ' – ' . $org['name'],
            'anrede' => 'Hallo Herrmann,',
            'text' => $geaendertVon['name'] . ' hat für die Organisation „' . $org['name'] . '“ '
                . ($neu === [] && $weg === [] && $verworfen === [] ? 'die Zahlungsweise' : 'die gebuchten Pakete') . ' in der KI Business Suite geändert. '
                . ($saetze !== [] ? implode(' ', $saetze) . ' ' : '')
                . 'Die monatlichen Kosten '
                . ($nachher['netto'] === $vorher['netto'] ? 'bleiben gleich.' : ($nachher['netto'] > $vorher['netto'] ? 'steigen' : 'sinken')
                    . ' von ' . Apps::preisText($vorher['netto']) . ' auf ' . Apps::preisText($nachher['netto']) . ' netto.')
                . "\n\nDie Plattform-Abrechnung berücksichtigt die Änderung automatisch.",
            'angaben' => $angaben,
            'gruss' => 'Viele Grüße',
            'absender' => 'Administrator - KI Business Suite',
            'von' => Mail::noreply(),
            'cc' => [(string)$geaendertVon['email']],
            'stil' => MailVorlage::stilFuerOrg($org),
        ];
    }

    /** Schreibt in das Fehlerprotokoll (auch für Kuendigung). */
    public static function protokoll(string $text): void
    {
        error_log('[KBS] ' . $text);
        $log = KBS_WURZEL . '/daten/fehler.log';
        if (!is_file($log) || filesize($log) < 1048576) {
            @file_put_contents($log, date('c') . ' ' . $text . "\n", FILE_APPEND);
        }
    }
}
