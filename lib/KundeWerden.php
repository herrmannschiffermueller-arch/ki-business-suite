<?php
declare(strict_types=1);

/**
 * Vom kostenlosen Testzeitraum zum Kunden: 31 Tage nach der Freigabe (der Testzeitraum ist dann einen Tag
 * abgelaufen) fragt eine Mail im Design der Suite den Administrator, ob die Organisation Kunde werden möchte
 * (bin/test-erinnerung.php, täglich per Cron). Auf der Seite einstellungen/kunde-werden.php wählt der Administrator
 * die Zahlungsweise (das Paket ergibt sich aus der Rechtsform); danach endet der Testzeitraum, die Apps sind freigeschaltet, der Administrator bekommt eine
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
                . "\n\nMöchten Sie weiter damit arbeiten und Kunde werden? Dann melden Sie sich an und wählen unter „Kunde werden“ die "
                . 'Zahlungsweise (monatlich oder jährlich). Die Apps sind sofort wieder freigeschaltet, '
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
     * Schließt den Testzeitraum ab: Paket der Rechtsform und Zahlungsweise speichern, Testzeitraum beenden, Willkommensmail
     * an den Administrator, Nachricht an den Betreiber, danach Vertragsstart der Plattform-Abrechnung
     * (PlattformAbrechnung::vertragsstart(), wirft nie). Wirft EingabeFehler, wenn die Organisation nicht (mehr) im
     * Testzeitraum ist (dann ändert sich nichts). Gibt die Kosten (Apps::kosten() + zahlungsweise) zurück.
     */
    public static function abschliessen(PDO $pdo, int $orgId, string $zahlungsweise): array
    {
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
            Apps::paketeSpeichern($pdo, $orgId, [Apps::paketFuer((string)$org['rechtsform'])]);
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
                . 'Der Testzeitraum ist beendet, die Apps Ihres Pakets sind ab sofort freigeschaltet.'
                . ($ersteRechnung !== '' ? "\n\n" . $ersteRechnung : ''),
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Organisations-ID', (string)$org['kennung']],
                ...Apps::kostenAngaben($kosten),
            ],
            'knopf' => ['text' => 'Zur KI Business Suite', 'url' => absoluteUrl('anmelden.php')],
            'nachsatz' => 'Eine andere Zahlungsweise? Das können Sie jederzeit selbst unter Einstellungen → „Apps & Kosten“ ändern.',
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
            'text' => 'die Organisation „' . $org['name'] . '“ hat nach dem Testzeitraum die Zahlungsweise gewählt und ist jetzt Kunde. '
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
            'nachsatz' => 'Paket und Preise kannst du in der Plattform-Verwaltung jederzeit ändern.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Deine KI Business Suite',
        ];
    }

    // ---------- Kunden: Zahlungsweise selbst ändern (einstellungen/apps.php) ----------

    /** Monatliche Kosten der Organisation mit ihren geltenden Preisen und ihrem Paket (+ zahlungsweise). */
    public static function aktuelleKosten(PDO $pdo, array $org): array
    {
        return Apps::kostenFuerOrg(Apps::preise($pdo), $org) + ['zahlungsweise' => Apps::zahlungsweise($org['zahlungsweise'] ?? null)];
    }

    /**
     * Der Administrator einer Kunden-Organisation (nicht im Testzeitraum) ändert die Zahlungsweise
     * (PaketWechsel::aendern()): Der Wechsel wird zum Ende des Monats bzw. der Laufzeit vorgemerkt. Der Betreiber bekommt
     * eine Mail im Erscheinungsbild der Organisation mit den Daten. Wirft EingabeFehler bei unveränderter Wahl
     * (verglichen mit dem geplanten Stand) und solange eine Kündigung läuft (dann ändert sich nichts).
     * Gibt ['vorher' => Kosten, 'nachher' => Kosten, 'wechsel' => Ergebnis von PaketWechsel::aendern()] zurück.
     * $heute: Tag der Änderung (Standard: heute; für Tests).
     */
    public static function zahlungsweiseAendern(PDO $pdo, int $orgId, string $zahlungsweise, array $geaendertVon, ?string $heute = null): array
    {
        $zahlungsweise = Apps::zahlungsweise($zahlungsweise);
        $orgs = new Organisationen($pdo);
        $org = $orgs->nachId($orgId);
        if ($org === null || Apps::imTestmodus($org)) {
            throw new EingabeFehler('Im Testzeitraum wählt ihr die Zahlungsweise unter „Kunde werden“.');
        }
        $pdo->beginTransaction();
        try {
            // Mit gesperrter Organisation, damit nicht gleichzeitig eine Kündigung entsteht.
            $kuendigungen = new Kuendigung($pdo);
            $org = $kuendigungen->orgSperren($orgId);
            $laufende = $kuendigungen->laufende($orgId);
            if ($laufende !== null) {
                throw new EingabeFehler('Der Vertrag ist zum ' . Kuendigung::datumText($laufende['vertragsende'])
                    . ' gekündigt. Solange die Kündigung läuft, lässt sich die Zahlungsweise nicht ändern.');
            }
            $vorher = self::aktuelleKosten($pdo, PaketWechsel::geplant($org));
            if ($vorher['zahlungsweise'] === $zahlungsweise) {
                throw new EingabeFehler('Die Auswahl ist unverändert – es gibt nichts zu speichern.');
            }
            $wechsel = PaketWechsel::aendern($pdo, $orgId, $zahlungsweise, $heute);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
        $org = $orgs->nachId($orgId);
        $nachher = self::aktuelleKosten($pdo, PaketWechsel::geplant($org));
        try {
            Mail::senden(self::aenderungEmpfaenger(), '', self::aenderungMail($org, $geaendertVon, $vorher, $nachher, $wechsel));
        } catch (Throwable $ex) {
            self::protokoll('Nachricht an den Betreiber zur Zahlungsweise von Organisation ' . $org['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
        }
        return ['vorher' => $vorher, 'nachher' => $nachher, 'wechsel' => $wechsel];
    }

    /** Satz für die Rückmeldung nach dem Speichern (einstellungen/apps.php). $wechsel = Ergebnis von PaketWechsel::aendern(). */
    public static function wechselText(array $wechsel): string
    {
        if (($wechsel['zahlungsweiseAb'] ?? null) !== null) {
            return 'Die Zahlungsweise wechselt zum ' . Kuendigung::datumText($wechsel['zahlungsweiseAb']) . '.';
        }
        if (!empty($wechsel['entfaellt'])) {
            return 'Die vorgemerkte Änderung entfällt.';
        }
        return 'Die Änderung gilt ab sofort.';
    }

    /**
     * Mail an den Betreiber im Erscheinungsbild der Organisation: Die Zahlungsweise wurde geändert. $vorher/$nachher:
     * Kosten des geplanten Stands, $org: Organisation nach der Änderung, $wechsel: Ergebnis von PaketWechsel::aendern().
     */
    public static function aenderungMail(array $org, array $geaendertVon, array $vorher, array $nachher, array $wechsel): array
    {
        $zwAb = isset($wechsel['zahlungsweiseAb']) ? Kuendigung::datumText($wechsel['zahlungsweiseAb']) : null;
        $angaben = [
            ['Organisation', (string)$org['name']],
            ['Organisations-ID', (string)$org['kennung']],
            ['Geändert von', $geaendertVon['name'] . ' <' . $geaendertVon['email'] . '>'],
            ['Geändert am', date('d.m.Y, H:i') . ' Uhr'],
            [$zwAb !== null ? 'Zahlungsweise ab ' . $zwAb : 'Zahlungsweise', Apps::ZAHLUNGSWEISEN[$vorher['zahlungsweise']] . ' → ' . Apps::ZAHLUNGSWEISEN[$nachher['zahlungsweise']]
                . ($zwAb === null ? ' (vorgemerkter Wechsel zurückgenommen)' : '')],
            ...Apps::kostenAngaben($nachher),
        ];
        return [
            'betreff' => 'Die Zahlungsweise in der KI Business Suite wurde geändert: ' . $geaendertVon['name'] . ' – ' . $org['name'],
            'anrede' => 'Hallo Herrmann,',
            'text' => $geaendertVon['name'] . ' hat für die Organisation „' . $org['name'] . '“ die Zahlungsweise in der KI Business Suite geändert. '
                . ($zwAb !== null ? 'Die Zahlungsweise wechselt zum ' . $zwAb . '.' : 'Der vorgemerkte Wechsel der Zahlungsweise ist zurückgenommen.')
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
