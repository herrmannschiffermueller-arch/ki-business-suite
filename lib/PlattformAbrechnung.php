<?php
declare(strict_types=1);

/**
 * Plattform-Abrechnung: Der Betreiber stellt seinen Kunden-Organisationen die gebuchten Pakete in Rechnung. Die
 * Rechnungen sind normale Rechnungen der App „Rechnungen“ der Betreiber-Organisation (KBS_EIGENE_ORG); das
 * Laufprotokoll steht in kbs_plattform_abrechnungen (je Organisation und Zeitraum genau eine Zeile, UNIQUE-Schlüssel).
 *
 * Ablauf: planen() legt fehlende Zeilen an (Positionen und Betrag eingefroren, 0 € = „entfaellt“), ausfuehren() erstellt
 * in EINER Transaktion Kontakt, Entwurf, gestellte Rechnung und Protokolleintrag und verschickt sie danach. Scheitert nur
 * der Versand, verschickt der nächste Versuch dieselbe Rechnung. Höchstens MAX_VERSUCHE automatische Versuche, beim
 * letzten eine Mail an den Betreiber; danach nur noch per Hand („Erneut versuchen“, $manuell). Nach der Kündigung eines
 * Jahresvertrags entstehen Gutschriften über die Restmonate (gutschriftenPlanen(), Rechnungen::gutschriftAnlegen()).
 * lauf() und ausfuehren() laufen unter einer Datenbank-Sperre (GET_LOCK), parallele Läufe tun nichts.
 * Startschalter: ABRECHNUNG_AB in der config.php (Datum); ohne ihn entsteht keine Rechnung.
 */
final class PlattformAbrechnung
{
    /** So viele automatische Versuche je Zeile; danach nur noch per Hand. */
    public const MAX_VERSUCHE = 3;

    /** Meldung, wenn ein anderer Vorgang (z. B. der tägliche Lauf) die Abrechnung gerade bearbeitet. */
    public const BESCHAEFTIGT = 'Die Plattform-Abrechnung läuft gerade (z. B. der tägliche Lauf) – bitte in einigen Minuten erneut versuchen.';

    /** Rabattzeile bei jährlicher Zahlung. */
    public const RABATT_TEXT = 'Rabatt jährliche Zahlung ' . AbrechnungPlan::RABATT_PROZENT . ' %';

    /** Für Tests statt ABRECHNUNG_AB (wie Mail::$abfangen): gilt, wenn dem Konstruktor kein Datum übergeben wird. */
    public static ?string $startFuerTests = null;

    private string $abrechnungAb;

    /** Organisationen, bei denen das letzte planen() über alle scheiterte. */
    private int $planFehler = 0;

    /** $abrechnungAb: Start der Abrechnung („JJJJ-MM-TT“); null = $startFuerTests, sonst startDatum(); leer = nicht aktiv. */
    public function __construct(private PDO $pdo, ?string $abrechnungAb = null)
    {
        $this->abrechnungAb = trim((string)($abrechnungAb ?? self::$startFuerTests ?? $this->startDatum()));
    }

    /** Start aus der config.php (ABRECHNUNG_AB, hat Vorrang), sonst wie in der Plattform-Verwaltung eingeschaltet; '' = keiner. */
    private function startDatum(): string
    {
        return self::startAusConfig() ?: (string)$this->pdo->query("SELECT wert FROM kbs_plattform_einstellungen WHERE schluessel = 'abrechnung_ab'")->fetchColumn();
    }

    public static function startAusConfig(): string
    {
        return trim((string)(defined('ABRECHNUNG_AB') ? constant('ABRECHNUNG_AB') : ''));
    }

    /** Start der Abrechnung („JJJJ-MM-TT“), '' wenn nicht eingeschaltet. */
    public function start(): string
    {
        return $this->aktiv() ? $this->abrechnungAb : '';
    }

    /** Schalter der Plattform-Verwaltung: Abrechnung ab heute (kein Datum in der Vergangenheit). Ein bestehender Start bleibt. */
    public function einschalten(?string $heute = null): void
    {
        if (self::startAusConfig() !== '') {
            throw new EingabeFehler('Der Start der Abrechnung ist in der config.php festgelegt (ABRECHNUNG_AB).');
        }
        if (($fehlt = $this->voraussetzungen()) !== []) {
            throw new EingabeFehler(implode(' ', $fehlt));
        }
        $this->pdo->prepare("INSERT IGNORE INTO kbs_plattform_einstellungen (schluessel, wert) VALUES ('abrechnung_ab', ?)")
            ->execute([$heute ?? date('Y-m-d')]);
        $this->abrechnungAb = $this->startDatum();
    }

    /** Ausschalten geht nur, solange noch keine Abrechnung entstanden ist (danach hängen Zeiträume am Startdatum). */
    public function ausschaltbar(): bool
    {
        return self::startAusConfig() === '' && $this->aktiv()
            && (int)$this->pdo->query('SELECT COUNT(*) FROM kbs_plattform_abrechnungen')->fetchColumn() === 0;
    }

    public function ausschalten(): void
    {
        if (!$this->ausschaltbar()) {
            throw new EingabeFehler('Die Abrechnung lässt sich nicht mehr ausschalten: Es gibt schon Abrechnungen oder der Start steht in der config.php.');
        }
        $this->pdo->exec("DELETE FROM kbs_plattform_einstellungen WHERE schluessel = 'abrechnung_ab'");
        $this->abrechnungAb = '';
    }

    /** Ist die Abrechnung eingeschaltet (gültiges Startdatum)? */
    public function aktiv(): bool
    {
        $tag = DateTimeImmutable::createFromFormat('!Y-m-d', $this->abrechnungAb);
        return $tag !== false && $tag->format('Y-m-d') === $this->abrechnungAb;
    }

    /** Die Betreiber-Organisation (kennung = KBS_EIGENE_ORG) oder null. */
    private function betreiber(): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_organisationen WHERE kennung = ?');
        $stmt->execute([KBS_EIGENE_ORG]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Was fehlt, damit Rechnungen entstehen können (je ein Satz); leer = alles da. Verlangt die Betreiber-Organisation
     * mit vollständigen Absenderangaben (Rechnungen::fehlendeAngaben()), IBAN (für die Rechnungsmail), gewählter FIBU-Art
     * und den Apps FIBU und Rechnungen.
     *
     * @return list<string>
     */
    public function voraussetzungen(): array
    {
        $b = $this->betreiber();
        if ($b === null) {
            return ['Die Betreiber-Organisation (' . KBS_EIGENE_ORG . ') gibt es nicht.'];
        }
        $saetze = [];
        $fehlt = (new Rechnungen($this->pdo, (int)$b['id']))->fehlendeAngaben();
        if ($fehlt !== []) {
            $saetze[] = 'In der Betreiber-Organisation fehlen Angaben für Rechnungen: ' . implode(', ', $fehlt) . ' (Einstellungen → Organisation).';
        }
        if (trim((string)($b['iban'] ?? '')) === '') {
            $saetze[] = 'In der Betreiber-Organisation fehlt die IBAN (Einstellungen → Organisation); sie steht in der Rechnungsmail.';
        }
        if (!in_array($b['fibu_modus'], ['euer', 'doppik'], true)) {
            $saetze[] = 'In der Betreiber-Organisation ist die FIBU nicht eingerichtet (EÜR oder doppelte Buchführung wählen).';
        }
        foreach (['fibu', 'rechnungen'] as $app) {
            if (!Apps::an($b, $app)) {
                $saetze[] = 'In der Betreiber-Organisation ist die App „' . Apps::SCHALTBAR[$app][0] . '“ nicht freigeschaltet.';
            }
        }
        return $saetze;
    }

    // ---------------------------------------------------------------- Planen

    /**
     * Legt die fehlenden Zeilen bis einschließlich $heute an (alle Organisationen bzw. nur $orgId) und gibt ihre Anzahl
     * zurück. Berechnet werden freigeschaltete und gesperrte Organisationen mit Paket, nicht im Testzeitraum und nicht
     * der Betreiber. Monatlich: jeder Monatserste ab der Untergrenze, außer er liegt in einer vorhandenen Jahreszeile;
     * jährlich: Anker (laufzeit_beginn, sonst Vertragsbeginn) und seine Jahrestage. Kein Zeitraum beginnt nach dem
     * Vertragsende einer laufenden Kündigung. Betrag 0 → Zeile „entfaellt“ (wird nie nachberechnet).
     * Startet keine Transaktion und darf in einer laufenden stehen; INSERT IGNORE schützt vor doppelten Zeilen.
     * Beim Lauf über alle Organisationen hält ein Fehler bei einer die anderen nicht auf (protokolliert und in
     * $planFehler gezählt, lauf() meldet ihn unter „fehler“); mit $orgId wird er weitergereicht.
     */
    public function planen(?int $orgId = null, ?string $heute = null): int
    {
        $this->planFehler = 0;
        if (!$this->aktiv()) {
            return 0;
        }
        $heute ??= date('Y-m-d');
        $preise = Apps::preise($this->pdo);
        $stmt = $this->pdo->prepare("SELECT * FROM kbs_organisationen WHERE freigabe_status IN ('freigegeben', 'gesperrt') AND testzeitraum = 0
            AND kennung <> ?" . ($orgId !== null ? ' AND id = ?' : '') . ' ORDER BY id');
        $stmt->execute($orgId !== null ? [KBS_EIGENE_ORG, $orgId] : [KBS_EIGENE_ORG]);
        $neu = 0;
        foreach ($stmt->fetchAll() as $org) {
            if (Apps::pakete($org['paket'] ?? null) === []) {
                continue;
            }
            try {
                $neu += $this->planenFuer($org, $preise, $heute);
            } catch (Throwable $ex) {
                if ($orgId !== null) {
                    throw $ex;
                }
                $this->planFehler++;
                KundeWerden::protokoll('Plattform-Abrechnung: Planen für Organisation ' . $org['kennung'] . ' gescheitert: ' . $ex->getMessage());
            }
        }
        return $neu;
    }

    /**
     * Zeiträume einer Organisation. Pakete, Zahlungsweise, Anker und Abrechnungsbeginn gelten je Zeitraum mit dem Stand
     * an seinem ersten Tag (PaketWechsel::stand()); ein vorgemerkter Wechsel der Zahlungsweise teilt die Zeit in zwei
     * Abschnitte (bei offener Kündigung verfällt er).
     */
    private function planenFuer(array $org, array $preise, string $heute): int
    {
        $id = (int)$org['id'];
        $beginn = Kuendigung::beginn($org);
        if ($beginn === '') {
            return 0;
        }
        $ende = (new Kuendigung($this->pdo))->laufende($id)['vertragsende'] ?? null;
        $gekuendigt = $ende !== null;

        $vorhanden = $this->pdo->prepare('SELECT schluessel, art, zeitraum_von, zeitraum_bis FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ?');
        $vorhanden->execute([$id]);
        $zeilen = $vorhanden->fetchAll();
        $schluessel = array_flip(array_column($zeilen, 'schluessel'));
        $jahre = array_values(array_filter($zeilen, fn($z) => $z['art'] === 'jahr'));

        // Abschnitte [Stand, letzter Tag]: ohne Wechsel der Zahlungsweise einer bis heute, sonst davor und ab dem Wechsel
        $wechsel = (string)($org['zahlungsweise_ab'] ?? '');
        $alt = PaketWechsel::stand($org, '0001-01-01', $gekuendigt);
        if ($gekuendigt || $wechsel === '' || PaketWechsel::stand($org, $wechsel)['zahlungsweise_ab'] !== null) {
            $abschnitte = [[$alt, $heute]];
        } else {
            $abschnitte = [[$alt, min($heute, (new DateTimeImmutable($wechsel))->modify('-1 day')->format('Y-m-d'))], [PaketWechsel::stand($org, $wechsel), $heute]];
        }

        // Vor dem Start ohne Testzeitraum registriert (kein vertrag_beginn: den setzt erst das Ende eines Testzeitraums), aber
        // erst ab dem Start freigeschaltet: Die alte Erstrechnung der Registrierung hat den ersten Zeitraum schon berechnet.
        $erstellt = substr((string)($org['erstellt_am'] ?? ''), 0, 10);
        $ersterBezahlt = (string)($org['vertrag_beginn'] ?? '') === '' && $erstellt !== '' && $erstellt < $this->abrechnungAb;

        $zeitraeume = [];
        foreach ($abschnitte as [$st, $bis]) {
            $zahlungsweise = Apps::zahlungsweise($st['zahlungsweise'] ?? null);
            $untergrenze = AbrechnungPlan::untergrenze(max($this->abrechnungAb, (string)($st['abrechnung_ab'] ?? '')), $beginn, $zahlungsweise, $ersterBezahlt);
            if ($zahlungsweise === 'jaehrlich') {
                $anker = (string)($st['laufzeit_beginn'] ?? '') ?: $beginn;
                foreach (AbrechnungPlan::jahresBeginne($anker, $untergrenze, $bis) as $von) {
                    $zeitraeume[] = ['jahr', $von, AbrechnungPlan::laufzeit($anker, $von)['bis'], 12];
                }
            } else {
                foreach (AbrechnungPlan::monatsBeginne($untergrenze, $bis) as $von) {
                    foreach ($jahre as $j) {
                        if ($von >= $j['zeitraum_von'] && $von <= $j['zeitraum_bis']) {
                            continue 2;
                        }
                    }
                    $zeitraeume[] = ['monat', $von, (new DateTimeImmutable($von))->format('Y-m-t'), 1];
                }
            }
        }

        // Gestoppte Löschungen: Zwischen Vertragsende und Stopp-Tag war die Organisation gesperrt, diese Zeit kostet nichts
        $pausen = $this->pdo->prepare('SELECT vertragsende, pause_bis FROM kbs_kuendigungen WHERE organisation_id = ? AND pause_bis IS NOT NULL');
        $pausen->execute([$id]);
        $pausen = $pausen->fetchAll();

        $einfuegen = $this->pdo->prepare('INSERT IGNORE INTO kbs_plattform_abrechnungen (kunde_org_id, org_kennung, art, schluessel, zeitraum_von,
            zeitraum_bis, monate, positionen, netto_cent, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $neu = 0;
        foreach ($zeitraeume as [$art, $von, $bis, $monate]) {
            $s = $art . ':' . $von;
            if (isset($schluessel[$s]) || ($ende !== null && $von > $ende)) {
                continue;
            }
            foreach ($pausen as $p) {
                if ($von > $p['vertragsende'] && $von < $p['pause_bis']) {
                    // Monat: entfällt. Jahr: nur die vollen Monate ab dem 1. nach dem Stoppen (Schlüssel bleibt der Laufzeitbeginn)
                    $von = AbrechnungPlan::ersterAb($p['pause_bis']);
                    $monate = $art === 'jahr' ? AbrechnungPlan::volleMonate($von, $bis) : 0;
                    if ($monate < 1) {
                        continue 2;
                    }
                }
            }
            $positionen = Apps::kostenFuerOrg($preise, PaketWechsel::stand($org, $von, $gekuendigt))['apps'];
            $netto = AbrechnungPlan::betrag($positionen, $monate, $art === 'jahr')['netto'];
            $einfuegen->execute([$id, (string)$org['kennung'], $art, $s, $von, $bis, $monate,
                json_encode($positionen, JSON_UNESCAPED_UNICODE), $netto, $netto > 0 ? 'offen' : 'entfaellt']);
            $neu += $einfuegen->rowCount();
        }
        return $neu;
    }

    // ---------------------------------------------------------------- Gutschrift bei Kündigung

    /**
     * Gutschriften nach der Kündigung eines Jahresvertrags (alle Organisationen bzw. nur $orgId), ab dem Tag nach dem
     * Vertragsende: je Kündigung, die nicht zurückgenommen ist, und je Jahres- bzw. Zusatzzeile mit gestellter, nicht
     * stornierter Rechnung, deren Zeitraum nach dem Vertragsende endet, eine Zeile „gutschrift:<Zeilen-Id>:k<Kündigungs-Id>“
     * über die Restmonate (AbrechnungPlan::restMonate()) zum berechneten Preis: netto × Restmonate / Monate, kaufmännisch
     * gerundet. Positionen der Zeile: [['erstattung', Text der Gutschrift, Betrag]] (eingefroren für Wiederholungen).
     * Nicht, solange zu derselben Zeile eine Gutschrift-Zeile besteht, die noch nicht gestellt oder deren Gutschrift nicht
     * storniert ist (nie zwei gültige Gutschriften je Zeile; nach einem Storno bekommt eine spätere Kündigung ihre).
     * Prüft jeden Tag alle Kündigungen (eine Ursprungsrechnung, die erst später gestellt wird, bekommt ihre Gutschrift
     * beim nächsten Lauf). Gibt die Zahl der neuen Zeilen zurück; Fehler wie bei planen().
     */
    public function gutschriftenPlanen(?string $heute = null, ?int $orgId = null): int
    {
        $this->planFehler = 0;
        if (!$this->aktiv()) {
            return 0;
        }
        $heute ??= date('Y-m-d');
        // Gesperrt wird eine Zeile durch jede Gutschrift-Zeile zu ihr (gleiche Ursprungsrechnung), die noch nicht gestellt
        // ist oder deren Gutschrift nicht storniert ist – so gibt es nie zwei gültige Gutschriften zu einer Zeile.
        $stmt = $this->pdo->prepare("SELECT p.*, k.vertragsende, k.id AS kuendigung_id FROM kbs_kuendigungen k
            JOIN kbs_plattform_abrechnungen p ON p.kunde_org_id = k.organisation_id AND p.art IN ('jahr', 'zusatz') AND p.rechnung_id IS NOT NULL
                AND p.zeitraum_bis > k.vertragsende AND p.monate > 0
            JOIN kbs_rechnungen r ON r.id = p.rechnung_id AND r.status IN ('offen', 'bezahlt')
            WHERE k.status <> 'zurueckgenommen' AND k.vertragsende < ?" . ($orgId !== null ? ' AND k.organisation_id = ?' : '') . "
                AND NOT EXISTS (SELECT 1 FROM kbs_plattform_abrechnungen g WHERE g.kunde_org_id = p.kunde_org_id AND g.art = 'gutschrift'
                    AND g.bezug_rechnung_id = p.rechnung_id
                    AND (g.rechnung_id IS NULL OR NOT EXISTS (SELECT 1 FROM kbs_rechnungen gr WHERE gr.id = g.rechnung_id AND gr.status = 'storniert')))
            ORDER BY p.id");
        $stmt->execute($orgId !== null ? [$heute, $orgId] : [$heute]);
        $einfuegen = $this->pdo->prepare("INSERT IGNORE INTO kbs_plattform_abrechnungen (kunde_org_id, org_kennung, art, schluessel, zeitraum_von,
            zeitraum_bis, monate, positionen, netto_cent, bezug_rechnung_id, status) VALUES (?, ?, 'gutschrift', ?, ?, ?, ?, ?, ?, ?, ?)");
        $neu = 0;
        $erledigt = []; // Ursprungsrechnungen, die in diesem Lauf schon eine Gutschrift-Zeile bekommen haben
        foreach ($stmt->fetchAll() as $z) {
            if (isset($erledigt[(int)$z['rechnung_id']])) {
                continue;
            }
            try {
                $monate = (int)$z['monate'];
                $rest = AbrechnungPlan::restMonate((string)$z['zeitraum_von'], $monate, (string)$z['vertragsende']);
                if ($rest <= 0) {
                    continue;
                }
                // Erstatteter Zeitraum: die letzten $rest Monate des Rasters (bei Zusatzzeilen ohne die gratis Resttage)
                $start = new DateTimeImmutable((string)$z['zeitraum_von']);
                $von = Kuendigung::plusMonate($start, $monate - $rest)->format('Y-m-d');
                $bis = $z['art'] === 'jahr' ? (string)$z['zeitraum_bis'] : Kuendigung::plusMonate($start, $monate)->modify('-1 day')->format('Y-m-d');
                $netto = (int)round((int)$z['netto_cent'] * $rest / $monate);
                $text = 'Anteilige Erstattung, ' . $rest . ' von ' . $monate . ' Monaten (' . Kuendigung::datumText($von) . ' – ' . Kuendigung::datumText($bis) . ')';
                $einfuegen->execute([(int)$z['kunde_org_id'], (string)$z['org_kennung'], 'gutschrift:' . $z['id'] . ':k' . $z['kuendigung_id'], $von, $bis, $rest,
                    json_encode([['erstattung', $text, $netto]], JSON_UNESCAPED_UNICODE), $netto, (int)$z['rechnung_id'], $netto > 0 ? 'offen' : 'entfaellt']);
                $neu += $einfuegen->rowCount();
                $erledigt[(int)$z['rechnung_id']] = true;
            } catch (Throwable $ex) {
                if ($orgId !== null) {
                    throw $ex;
                }
                $this->planFehler++;
                KundeWerden::protokoll('Plattform-Abrechnung: Gutschrift zu Zeile ' . $z['id'] . ' (Organisation ' . $z['org_kennung'] . ') gescheitert: ' . $ex->getMessage());
            }
        }
        return $neu;
    }

    // ---------------------------------------------------------------- Zusatzrechnung

    /**
     * Zusatzrechnung eines Jahreskunden für sofort dazugebuchte Positionen ($schluessel = Preis-Schlüssel): je Schlüssel
     * eine Zeile „zusatz:<Schlüssel>:<von>“ über die vollen Monate vom nächsten 1. (am 1.: ab heute) bis zum
     * Laufzeitende, mit Jahresrabatt; 0 € → „entfaellt“. Nichts, wenn die Abrechnung nicht eingeschaltet ist, für
     * Monatskunden, den Betreiber, im Testzeitraum, bei 0 vollen Monaten und wenn der Zeitraum vor dem Start der
     * Abrechnung bzw. dem Vertragsbeginn läge. Außerhalb einer Transaktion werden die neuen Zeilen gleich ausgeführt
     * (Fehler protokolliert, der tägliche Lauf wiederholt sie); in einer Transaktion nur angelegt – dann nach dem Commit
     * nachholen() aufrufen.
     */
    public function zusatzPlanen(int $orgId, array $schluessel, ?string $heute = null): void
    {
        if (!$this->aktiv() || $schluessel === []) {
            return;
        }
        $heute ??= date('Y-m-d');
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$orgId]);
        $org = $stmt->fetch();
        if (!$org || $org['kennung'] === KBS_EIGENE_ORG || Apps::imTestmodus($org)) {
            return;
        }
        $st = PaketWechsel::stand($org, $heute);
        if (Apps::zahlungsweise($st['zahlungsweise'] ?? null) !== 'jaehrlich') {
            return;
        }
        $beginn = Kuendigung::beginn($org);
        $von = AbrechnungPlan::ersterAb($heute);
        $bis = AbrechnungPlan::laufzeit((string)($st['laufzeit_beginn'] ?? '') ?: $beginn, $heute)['bis'];
        $monate = AbrechnungPlan::volleMonate($von, $bis);
        if ($monate <= 0 || $von < max($this->abrechnungAb, (string)($st['abrechnung_ab'] ?? ''), $beginn)) {
            return;
        }
        $positionen = array_column(Apps::kostenFuerOrg(Apps::preise($this->pdo), $st)['apps'], null, 0);
        $einfuegen = $this->pdo->prepare("INSERT IGNORE INTO kbs_plattform_abrechnungen (kunde_org_id, org_kennung, art, schluessel, zeitraum_von,
            zeitraum_bis, monate, positionen, netto_cent, status) VALUES (?, ?, 'zusatz', ?, ?, ?, ?, ?, ?, ?)");
        $ausfuehren = [];
        foreach (array_unique($schluessel) as $s) {
            if (!isset($positionen[$s])) {
                continue;
            }
            $pos = [$positionen[$s]];
            $netto = AbrechnungPlan::betrag($pos, $monate, true)['netto'];
            $einfuegen->execute([$orgId, (string)$org['kennung'], 'zusatz:' . $s . ':' . $von, $von, $bis, $monate,
                json_encode($pos, JSON_UNESCAPED_UNICODE), $netto, $netto > 0 ? 'offen' : 'entfaellt']);
            if ($einfuegen->rowCount() > 0 && $netto > 0) {
                $ausfuehren[] = (int)$this->pdo->lastInsertId();
            }
        }
        if ($this->pdo->inTransaction()) {
            return;
        }
        foreach ($ausfuehren as $id) {
            try {
                $this->ausfuehren($id, false, $heute);
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Plattform-Abrechnung ' . $id . ' (Zusatzrechnung): ' . $ex->getMessage());
            }
        }
    }

    /**
     * Nach einer Änderung (z. B. PaketWechsel::aendern() in der Transaktion des Aufrufers): lauf() für diese
     * Organisation, damit eine Zusatzrechnung gleich entsteht. Wirft nie (Fehler protokolliert, der tägliche Lauf holt
     * nach); ohne eingeschaltete Abrechnung nichts. Nie in einer Transaktion aufrufen.
     */
    public static function nachholen(PDO $pdo, int $orgId, ?string $heute = null): void
    {
        try {
            $abrechnung = new self($pdo);
            if ($abrechnung->aktiv()) {
                $abrechnung->lauf($orgId, $heute);
            }
        } catch (Throwable $ex) {
            KundeWerden::protokoll('Plattform-Abrechnung: Nachholen für Organisation ' . $orgId . ' – ' . $ex->getMessage());
        }
    }

    // ---------------------------------------------------------------- Ausführen

    /**
     * Täglicher Lauf (bin/plattform-abrechnung.php) bzw. sofort für eine Organisation: planen und Gutschriften planen
     * (gutschriftenPlanen(), mitgezählt unter „geplant“), dann alle Zeilen
     * „offen“, „erstellt“ und „fehler“ mit weniger als MAX_VERSUCHE Versuchen ausführen. Hält ein anderer Vorgang die
     * Sperre, passiert nichts. Nie in einer Transaktion aufrufen.
     *
     * @return array{geplant:int, versendet:int, fehler:int} fehler = gescheiterte Zeilen und Organisationen, bei denen das Planen scheiterte
     */
    public function lauf(?int $orgId = null, ?string $heute = null): array
    {
        $ergebnis = ['geplant' => 0, 'versendet' => 0, 'fehler' => 0];
        if (!$this->aktiv()) {
            return $ergebnis;
        }
        $this->keineTransaktion('lauf');
        $heute ??= date('Y-m-d');
        try {
            return $this->sperren(function () use ($orgId, $heute, $ergebnis): array {
                $ergebnis['geplant'] = $this->planen($orgId, $heute);
                $fehler = $this->planFehler;
                $ergebnis['geplant'] += $this->gutschriftenPlanen($heute, $orgId);
                $ergebnis['fehler'] = $fehler + $this->planFehler;
                $stmt = $this->pdo->prepare("SELECT id FROM kbs_plattform_abrechnungen WHERE status IN ('offen', 'erstellt', 'fehler') AND versuche < ?"
                    . ($orgId !== null ? ' AND kunde_org_id = ?' : '') . ' ORDER BY id');
                $stmt->execute($orgId !== null ? [self::MAX_VERSUCHE, $orgId] : [self::MAX_VERSUCHE]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    try {
                        $ok = $this->ausfuehren((int)$id, false, $heute);
                        if ($ok !== null) {
                            $ergebnis[$ok ? 'versendet' : 'fehler']++;
                        }
                    } catch (Throwable $ex) {
                        $ergebnis['fehler']++;
                        KundeWerden::protokoll('Plattform-Abrechnung ' . $id . ': ' . $ex->getMessage());
                    }
                }
                return $ergebnis;
            });
        } catch (EingabeFehler $ex) {
            if ($ex->getMessage() !== self::BESCHAEFTIGT) {
                throw $ex;
            }
            KundeWerden::protokoll('Plattform-Abrechnung: Lauf übersprungen, ein anderer Vorgang hält die Sperre.');
            return $ergebnis;
        }
    }

    // ---------------------------------------------------------------- Vertragsstart

    /**
     * Sofort beim Vertragsstart (Freischaltung, Entsperren, „Kunde werden“, Ende des Testzeitraums in der
     * Plattform-Verwaltung): lauf() für diese Organisation, damit ein Jahreskunde seine erste Rechnung gleich bekommt.
     * Ist die Abrechnung nicht eingeschaltet, geht ein Hinweis an den Betreiber (nicht im Testzeitraum, nicht für die
     * Betreiber-Organisation, nicht bei 0,00 €, etwa ohne Paket). Wirft nie: Fehler werden protokolliert, die Freischaltung gilt trotzdem.
     * Erst nach dem Commit der Freischaltung aufrufen (lauf() lehnt eine laufende Transaktion ab).
     */
    public static function vertragsstart(PDO $pdo, int $orgId): void
    {
        try {
            $abrechnung = new self($pdo);
            if ($abrechnung->aktiv()) {
                $abrechnung->lauf($orgId);
                return;
            }
            $stmt = $pdo->prepare('SELECT * FROM kbs_organisationen WHERE id = ?');
            $stmt->execute([$orgId]);
            $org = $stmt->fetch();
            if (!$org || Apps::imTestmodus($org) || $org['kennung'] === KBS_EIGENE_ORG) {
                return;
            }
            $kosten = KundeWerden::aktuelleKosten($pdo, $org);
            if (Apps::abrechnung($kosten)['brutto'] <= 0) {
                return;
            }
            Mail::senden(Freigabe::empfaenger(), '', self::nichtEingeschaltetMail($org, $kosten));
        } catch (Throwable $ex) {
            KundeWerden::protokoll('Plattform-Abrechnung: Vertragsstart von Organisation ' . $orgId . ' – ' . $ex->getMessage());
        }
    }

    /** Hinweis an den Betreiber: Vertrag gestartet, aber ABRECHNUNG_AB fehlt – keine Rechnung erstellt. */
    public static function nichtEingeschaltetMail(array $org, array $kosten): array
    {
        return [
            'betreff' => 'Vertrag gestartet, Abrechnung nicht eingeschaltet: ' . $org['name'],
            'anrede' => 'Hallo Herrmann,',
            'text' => 'der Vertrag der Organisation „' . $org['name'] . '“ hat begonnen bzw. sie ist wieder freigeschaltet. Die Plattform-Abrechnung '
                . 'ist aber nicht eingeschaltet (Plattform-Verwaltung, Abschnitt „Abrechnung“), deshalb wurde keine Rechnung erstellt (jährlich: jetzt fällig; '
                . 'monatlich: ab dem nächsten 1., bei Beginn am 1. sofort). Bitte die Rechnungen selbst stellen oder die Abrechnung einschalten; '
                . 'Zeiträume vor dem Startdatum berechnet sie nie.',
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Organisations-ID', (string)$org['kennung']],
                ['Vertragsbeginn', ($beginn = Kuendigung::beginn($org)) !== '' ? Kuendigung::datumText($beginn) : '–'],
                ...Apps::kostenAngaben($kosten),
            ],
            'knopf' => ['text' => 'Zur Plattform-Verwaltung', 'url' => absoluteUrl('plattform/index.php')],
            'gruss' => 'Viele Grüße',
            'absender' => 'Deine KI Business Suite',
        ];
    }

    /**
     * Satz für Mails und Seiten, wann die erste Rechnung kommt ('' im Testzeitraum, ohne Kosten und bei 0,00 €).
     * Registrierung (Vertragsbeginn = noch unbekannter Tag der Freischaltung): jährlich mit der Freischaltung, monatlich je
     * nachdem, ob die Freischaltung auf einen 1. fällt. $kundeWerden: Vertragsbeginn ist $heute (Standard: heute) – jährlich
     * und monatlich am 1. kommt die Rechnung sofort, sonst ist der angebrochene Monat kostenfrei.
     */
    public static function ersteRechnungSatz(?array $kosten, bool $kundeWerden = false, ?string $heute = null): string
    {
        if ($kosten === null || !empty($kosten['test']) || Apps::abrechnung($kosten)['brutto'] <= 0) {
            return '';
        }
        $sofort = 'Die erste Rechnung erhalten Sie in wenigen Augenblicken per E-Mail.';
        if (Apps::abrechnung($kosten)['monate'] > 1) {
            return $kundeWerden ? $sofort : 'Die erste Rechnung erhalten Sie mit der Freischaltung per E-Mail.';
        }
        if (!$kundeWerden) {
            return 'Beginnt Ihr Vertrag am 1. eines Monats, erhalten Sie die erste Rechnung mit der Freischaltung; sonst ist der angebrochene Monat '
                . 'kostenfrei und die erste Rechnung kommt am 1. des Folgemonats.';
        }
        return self::amErsten($heute) ? $sofort : 'Der angebrochene Monat ist kostenfrei; die erste Rechnung erhalten Sie am 1. des Folgemonats.';
    }

    /** Ist $heute („JJJJ-MM-TT“, Standard: heute) ein Monatserster? Dann wird ein monatlicher Vertragsbeginn sofort berechnet. */
    public static function amErsten(?string $heute = null): bool
    {
        return substr($heute ?? date('Y-m-d'), 8, 2) === '01';
    }

    /**
     * Erstellt und verschickt die Rechnung zur Zeile $id; true = versendet, null = Zeile entfernt (Gutschrift ohne
     * wirksame Kündigung, nichts verschickt – zählt weder als versendet noch als Fehler). Prüft zuerst voraussetzungen(). Ist die
     * Rechnung schon gestellt (rechnung_id), wird sie nur verschickt. Fehler: Status „fehler“ mit Meldung, versuche + 1,
     * beim MAX_VERSUCHE-ten eine Mail an den Betreiber. Ohne $manuell passiert nach MAX_VERSUCHE nichts mehr.
     * Nie in einer Transaktion aufrufen. Hält ein anderer Vorgang die Sperre: EingabeFehler(BESCHAEFTIGT) (per Hand wird
     * bis zu 10 Sekunden gewartet).
     */
    public function ausfuehren(int $id, bool $manuell = false, ?string $heute = null): ?bool
    {
        $this->keineTransaktion('ausfuehren');
        $heute ??= date('Y-m-d');
        return $this->sperren(fn(): ?bool => $this->ausfuehrenGesperrt($id, $manuell, $heute), $manuell ? 10 : 0);
    }

    private function ausfuehrenGesperrt(int $id, bool $manuell, string $heute): ?bool
    {
        $z = $this->zeile($id) ?? throw new EingabeFehler('Diese Abrechnung gibt es nicht.');
        if (in_array($z['status'], ['versendet', 'entfaellt'], true)) {
            return $z['status'] === 'versendet';
        }
        if (!$manuell && (int)$z['versuche'] >= self::MAX_VERSUCHE) {
            return false;
        }
        $fehlt = $this->voraussetzungen();
        if ($fehlt !== []) {
            $this->fehlschlag($z, implode(' ', $fehlt));
            return false;
        }
        $betreiberId = (int)$this->betreiber()['id'];
        try {
            $rechnungId = $z['rechnung_id'] !== null ? (int)$z['rechnung_id'] : $this->rechnungErstellen($id, $betreiberId, $heute);
        } catch (Throwable $ex) {
            $this->fehlschlag($z, 'Rechnung nicht erstellt: ' . $ex->getMessage());
            return false;
        }
        if ($rechnungId === null) {
            KundeWerden::protokoll('Plattform-Abrechnung ' . $id . ' (Organisation ' . $z['org_kennung'] . ', ' . $z['schluessel'] . '): Gutschrift ohne wirksame Kündigung – Zeile entfernt.');
            return null;
        }
        try {
            $this->versenden($this->zeile($id), $betreiberId, $rechnungId);
        } catch (Throwable $ex) {
            $this->fehlschlag($this->zeile($id), 'Versand gescheitert: ' . $ex->getMessage());
            return false;
        }
        return true;
    }

    /**
     * In einer Transaktion: Kontakt beim Betreiber anlegen bzw. aktualisieren, Entwurf, stellen(), rechnung_id und
     * Status „erstellt“ eintragen. Scheitert etwas, bleibt nichts zurück (auch keine Rechnungsnummer). Eine Gutschrift
     * ohne wirksame Kündigung (zurückgenommen bzw. gestoppt) wird nicht gestellt: Die Zeile wird gelöscht (der Schlüssel
     * wird frei für eine spätere Kündigung), Rückgabe null.
     */
    private function rechnungErstellen(int $id, int $betreiberId, string $heute): ?int
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM kbs_plattform_abrechnungen WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $z = $stmt->fetch() ?: throw new RuntimeException('Die Abrechnung gibt es nicht mehr.');
            if ($z['rechnung_id'] !== null) {
                $this->pdo->commit();
                return (int)$z['rechnung_id'];
            }
            if (!in_array($z['status'], ['offen', 'erstellt', 'fehler'], true)) {
                throw new RuntimeException('Die Abrechnung hat den Status „' . $z['status'] . '“.');
            }
            if ($z['art'] === 'gutschrift') {
                // Gutschrift zur Ursprungsrechnung (deren Kontakt und Steuersatz), Text und Betrag wie beim Planen eingefroren
                $text = (string)(json_decode((string)$z['positionen'], true)[0][1] ?? '');
                if ($z['bezug_rechnung_id'] === null || $text === '' || (int)$z['netto_cent'] <= 0) {
                    throw new RuntimeException('Der Gutschrift fehlen Ursprungsrechnung, Text oder Betrag.');
                }
                // Nur zu einer Kündigung, die nicht zurückgenommen ist und vor dem erstatteten Zeitraum endet
                $kdg = $this->pdo->prepare("SELECT 1 FROM kbs_kuendigungen WHERE organisation_id = ? AND status <> 'zurueckgenommen' AND vertragsende < ? LIMIT 1");
                $kdg->execute([(int)$z['kunde_org_id'], (string)$z['zeitraum_von']]);
                if ($kdg->fetchColumn() === false) {
                    $this->pdo->prepare('DELETE FROM kbs_plattform_abrechnungen WHERE id = ? AND rechnung_id IS NULL')->execute([$id]);
                    $this->pdo->commit();
                    return null;
                }
                $rechnungen = new Rechnungen($this->pdo, $betreiberId);
                $rechnungId = $rechnungen->gutschriftAnlegen((int)$z['bezug_rechnung_id'], (int)$z['netto_cent'], $text, $heute);
                $this->pdo->prepare("UPDATE kbs_plattform_abrechnungen SET rechnung_id = ?, status = 'erstellt' WHERE id = ?")->execute([$rechnungId, $id]);
                $rechnungen->stellen($rechnungId);
                $this->pdo->commit();
                return $rechnungId;
            }
            $stmt = $this->pdo->prepare('SELECT * FROM kbs_organisationen WHERE id = ?');
            $stmt->execute([(int)$z['kunde_org_id']]);
            $org = $stmt->fetch() ?: throw new RuntimeException('Die Kunden-Organisation ' . $z['org_kennung'] . ' gibt es nicht mehr.');
            $kontaktId = $this->kontakt($org, KundeWerden::admin($this->pdo, (int)$org['id']), $betreiberId);

            $positionen = json_decode((string)$z['positionen'], true);
            $monate = (int)$z['monate'];
            $zusatz = $z['art'] === 'zusatz';
            $jaehrlich = $z['art'] === 'jahr' || $zusatz; // Jahresrabatt auch auf Zusatzrechnungen
            $betrag = is_array($positionen) ? AbrechnungPlan::betrag($positionen, $monate, $jaehrlich) : null;
            if ($betrag === null || $betrag['netto'] !== (int)$z['netto_cent'] || $betrag['netto'] <= 0) {
                throw new RuntimeException('Die gespeicherten Positionen passen nicht zum Betrag der Abrechnung.');
            }
            $zeilen = [];
            foreach ($positionen as [, $bezeichnung, $cent]) {
                $zeilen[] = ['text' => (string)$bezeichnung, 'menge' => (string)$monate, 'einheit' => $monate === 1 ? 'Monat' : 'Monate',
                    'einzelpreis' => (int)$cent, 'ust_satz' => Apps::UST_SATZ];
            }
            if ($betrag['rabatt'] > 0) {
                $zeilen[] = ['text' => self::RABATT_TEXT, 'menge' => '1', 'einheit' => 'pauschal', 'einzelpreis' => -$betrag['rabatt'], 'ust_satz' => Apps::UST_SATZ];
            }
            $zeitraum = Kuendigung::datumText((string)$z['zeitraum_von']) . ' – ' . Kuendigung::datumText((string)$z['zeitraum_bis']);
            $rechnungen = new Rechnungen($this->pdo, $betreiberId);
            $rechnungId = $rechnungen->entwurfSpeichern(null, [
                'kontakt_id' => $kontaktId,
                'datum' => $heute,
                'faellig_tage' => RegistrierungsRechnung::ZAHLUNGSZIEL_TAGE,
                'leistungsdatum' => $zeitraum,
                'betreff' => 'KI Business Suite – ' . ($zusatz ? 'Zusatzbuchung für ' . $monate . ($monate === 1 ? ' Monat' : ' Monate')
                    : ($jaehrlich ? 'Pakete für 12 Monate' : 'Pakete für einen Monat')),
                'einleitung' => $zusatz
                    ? 'für die zusätzlich gebuchten Leistungen der KI Business Suite (Organisations-ID ' . $org['kennung'] . ') berechnen wir Ihnen bei '
                        . 'jährlicher Zahlungsweise anteilig die vollen Monate bis zum Ende der laufenden Laufzeit, Leistungszeitraum ' . $zeitraum . ':'
                    : 'für die Nutzung der KI Business Suite (Organisations-ID ' . $org['kennung'] . ') berechnen wir Ihnen bei '
                        . ($jaehrlich ? 'jährlicher' : 'monatlicher') . ' Zahlungsweise für den Leistungszeitraum ' . $zeitraum . ':',
            ], $zeilen);
            $this->pdo->prepare("UPDATE kbs_plattform_abrechnungen SET rechnung_id = ?, status = 'erstellt' WHERE id = ?")->execute([$rechnungId, $id]);
            $rechnungen->stellen($rechnungId);
            $this->pdo->commit();
            return $rechnungId;
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
    }

    /**
     * Kontakt der Kunden-Organisation beim Betreiber (Firma mit Anschrift, E-Mail des Administrators): vorhandenen
     * aktualisieren (übrige Felder bleiben), sonst neu anlegen und an der Organisation vermerken.
     */
    private function kontakt(array $org, ?array $admin, int $betreiberId): int
    {
        $kontakte = new Kontakte($this->pdo, $betreiberId);
        $daten = [
            'typ' => 'firma',
            // Rechtsform nur anhängen, wenn der Name sie nicht schon enthält („… GmbH GmbH“)
            'firmenname' => mb_substr(preg_match('/(?<![\p{L}\d])' . preg_quote(trim((string)$org['rechtsform']), '/') . '(?![\p{L}\d])/iu', (string)$org['name'])
                ? trim($org['name']) : trim($org['name'] . ' ' . $org['rechtsform']), 0, 150),
            'strasse' => (string)$org['strasse'],
            'plz' => (string)$org['plz'],
            'ort' => (string)$org['ort'],
            'land' => (string)$org['land'],
            'ust_id' => (string)$org['ust_id'],
            'email' => (string)($admin['email'] ?? ''),
            'kunde' => 1,
        ];
        $altId = (int)($org['abrechnung_kontakt_id'] ?? 0);
        $alt = $altId > 0 ? $kontakte->nachId($altId) : null;
        if ($alt !== null) {
            return $kontakte->speichern($altId, array_merge($alt, $daten));
        }
        $id = $kontakte->speichern(null, $daten + ['kontakt_rolle' => 'kunde']);
        $this->pdo->prepare('UPDATE kbs_organisationen SET abrechnung_kontakt_id = ? WHERE id = ?')->execute([$id, (int)$org['id']]);
        return $id;
    }

    /** Verschickt die Rechnung mit PDF an den ersten aktiven Administrator (Kopie an den Betreiber) und vermerkt den Versand. */
    private function versenden(array $z, int $betreiberId, int $rechnungId): void
    {
        $rechnungen = new Rechnungen($this->pdo, $betreiberId);
        $r = $rechnungen->nachId($rechnungId) ?? throw new RuntimeException('Die Rechnung gibt es nicht mehr.');
        if (!in_array($r['status'], ['offen', 'bezahlt'], true)) {
            throw new RuntimeException('Die Rechnung ' . ($r['nummer'] ?? '') . ' ist ' . (Rechnungen::STATUS[$r['status']] ?? $r['status']) . '.');
        }
        $admin = KundeWerden::admin($this->pdo, (int)$z['kunde_org_id'])
            ?? throw new RuntimeException('Die Organisation ' . $z['org_kennung'] . ' hat keinen aktiven Administrator.');
        $stmt = $this->pdo->prepare('SELECT name FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([(int)$z['kunde_org_id']]);
        $name = (string)($stmt->fetchColumn() ?: $z['org_kennung']);
        $mail = $r['art'] === 'gutschrift' ? $this->gutschriftMail($r, $z, $rechnungen, $name, (string)$admin['name'])
            : $this->rechnungsMail($r, $name, (string)$admin['name']);
        Mail::senden((string)$admin['email'], (string)$admin['name'], $mail,
            [['name' => $r['nummer'] . '.pdf', 'mime' => 'application/pdf', 'inhalt' => $rechnungen->pdf($rechnungId)]]);
        $jetzt = date('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE kbs_rechnungen SET versendet_am = ?, versendet_an = ? WHERE id = ? AND org_id = ?')
            ->execute([$jetzt, Tresor::zu($betreiberId, (string)$admin['email']), $rechnungId, $betreiberId]);
        $this->pdo->prepare("UPDATE kbs_plattform_abrechnungen SET status = 'versendet', versendet_am = ?, fehlermeldung = NULL WHERE id = ?")
            ->execute([$jetzt, (int)$z['id']]);
    }

    private function rechnungsMail(array $r, string $orgName, string $adminName): array
    {
        $betreiber = $this->betreiber() ?? [];
        $brutto = Apps::preisText(Geld::ausDb($r['brutto']));
        $iban = trim((string)($betreiber['iban'] ?? ''));
        return [
            'betreff' => 'Rechnung ' . $r['nummer'] . ' – KI Business Suite',
            'anrede' => 'Guten Tag ' . $adminName . ',',
            'text' => 'anbei erhalten Sie die Rechnung ' . $r['nummer'] . ' vom ' . datumDe($r['datum']) . ' für die Nutzung der KI Business Suite durch Ihre Organisation „'
                . $orgName . '“.' . "\n\n" . 'Bitte überweisen Sie ' . $brutto . ' bis zum ' . datumDe($r['faellig_am']) . ' unter Angabe der Rechnungsnummer'
                . ($iban !== '' ? ' auf das Konto mit der IBAN ' . RegistrierungsRechnung::ibanText($iban) : '') . '.',
            'angaben' => [
                ['Rechnung', $r['nummer'] . ' (PDF im Anhang)'],
                ['Leistungszeitraum', (string)$r['leistungsdatum']],
                ['Betrag', $brutto . ' brutto'],
                ['Fällig am', datumDe($r['faellig_am'])],
            ],
            'nachsatz' => 'Bei Fragen zur Rechnung erreichen Sie uns unter ' . Freigabe::empfaenger() . '.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
            'cc' => [Freigabe::empfaenger()],
        ];
    }

    /** Mail zur Gutschrift nach Kündigung: ohne Zahlungsaufforderung, mit Hinweis auf Auszahlung bzw. Verrechnung. */
    private function gutschriftMail(array $r, array $z, Rechnungen $rechnungen, string $orgName, string $adminName): array
    {
        $betrag = Apps::preisText(-Geld::ausDb($r['brutto']));
        $bezug = (string)($rechnungen->bezug($r)['nummer'] ?? '');
        return [
            'betreff' => 'Gutschrift ' . $r['nummer'] . ' – KI Business Suite',
            'anrede' => 'Guten Tag ' . $adminName . ',',
            'text' => 'nach der Kündigung des Jahresvertrags Ihrer Organisation „' . $orgName . '“ erstatten wir Ihnen anteilig die vollen Monate nach dem '
                . 'Vertragsende. Anbei erhalten Sie die Gutschrift ' . $r['nummer'] . ' vom ' . datumDe($r['datum']) . ' über ' . $betrag
                . ' zur Rechnung ' . $bezug . '.' . "\n\n" . $rechnungen->gutschriftSchluss($r),
            'angaben' => [
                ['Gutschrift', $r['nummer'] . ' (PDF im Anhang)'],
                ['Zur Rechnung', $bezug],
                ['Erstattungszeitraum', Kuendigung::datumText((string)$z['zeitraum_von']) . ' – ' . Kuendigung::datumText((string)$z['zeitraum_bis'])],
                ['Betrag', $betrag . ' brutto'],
            ],
            'nachsatz' => 'Bei Fragen zur Gutschrift erreichen Sie uns unter ' . Freigabe::empfaenger() . '.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
            'cc' => [Freigabe::empfaenger()],
        ];
    }

    /** Vermerkt einen Fehlschlag (Status „fehler“, Meldung, versuche + 1); beim MAX_VERSUCHE-ten Versuch Mail an den Betreiber. */
    private function fehlschlag(array $z, string $meldung): void
    {
        $meldung = mb_substr($meldung, 0, 500);
        $this->pdo->prepare("UPDATE kbs_plattform_abrechnungen SET status = 'fehler', fehlermeldung = ?, versuche = LEAST(versuche + 1, 100) WHERE id = ?")
            ->execute([$meldung, (int)$z['id']]);
        KundeWerden::protokoll('Plattform-Abrechnung ' . $z['id'] . ' (Organisation ' . $z['org_kennung'] . ', ' . $z['schluessel'] . '): ' . $meldung);
        if ((int)($this->zeile((int)$z['id'])['versuche'] ?? 0) !== self::MAX_VERSUCHE) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT name FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([(int)$z['kunde_org_id']]);
        $name = (string)($stmt->fetchColumn() ?: $z['org_kennung']);
        try {
            Mail::senden(Freigabe::empfaenger(), '', [
                'betreff' => 'Plattform-Abrechnung gescheitert: ' . $name,
                'anrede' => 'Guten Tag,',
                'text' => 'die Abrechnung für die Organisation „' . $name . '“ ist ' . self::MAX_VERSUCHE . '-mal gescheitert. Der tägliche Lauf versucht '
                    . 'es nicht mehr; bitte die Ursache beheben und in der Plattform-Verwaltung „Erneut versuchen“ wählen.'
                    . ($z['rechnung_id'] !== null ? ' Die Rechnung ist bereits gestellt, es fehlt nur der Versand.' : ''),
                'angaben' => [
                    ['Organisation', $name . ' (' . $z['org_kennung'] . ')'],
                    ['Zeitraum', Kuendigung::datumText((string)$z['zeitraum_von']) . ' – ' . Kuendigung::datumText((string)$z['zeitraum_bis'])],
                    ['Fehler', $meldung],
                ],
                'knopf' => ['text' => 'Zur Plattform-Verwaltung', 'url' => absoluteUrl('plattform/index.php')],
                'gruss' => 'Viele Grüße',
                'absender' => 'Ihre KI Business Suite',
                'von' => Mail::noreply(),
            ]);
        } catch (Throwable $ex) {
            KundeWerden::protokoll('Plattform-Abrechnung ' . $z['id'] . ': Meldung an den Betreiber nicht verschickt: ' . $ex->getMessage());
        }
    }

    // ---------------------------------------------------------------- Liste

    /** Beschriftung der Zahlstatus aus liste(). */
    public const ZAHLSTATUS = ['offen' => 'offen', 'ueberfaellig' => 'überfällig', 'bezahlt' => 'bezahlt', 'auszuzahlen' => 'auszuzahlen',
        'ausgezahlt' => 'ausgezahlt', 'verrechnet' => 'verrechnet', 'storniert' => 'storniert', 'entwurf' => 'Entwurf'];

    /**
     * Zeilen für die Plattform-Verwaltung: Fehlerzeilen zuerst, sonst neueste zuerst, höchstens $max (0 = alle), ohne
     * „entfaellt“ (außer mit $entfallene). Je mit org_name (gelöschte Organisation: ihre Kennung), nummer, brutto,
     * offen_betrag und faellig_am der Rechnung (ohne Rechnung null) sowie zahlstatus (Schlüssel von ZAHLSTATUS, ohne
     * Rechnung ''): Rechnungen 'offen', 'ueberfaellig' (nach faellig_am, Stichtag $heute), 'bezahlt'; Gutschriften
     * 'auszuzahlen' (offen, nie überfällig), 'ausgezahlt' bzw. 'verrechnet'; beide auch 'storniert'.
     *
     * @return list<array>
     */
    public function liste(int $max = 100, bool $entfallene = false, ?string $heute = null): array
    {
        $b = $this->betreiber();
        $rechnungen = $b !== null ? array_column((new Rechnungen($this->pdo, (int)$b['id']))->liste(), null, 'id') : [];
        $heute ??= date('Y-m-d');
        $aus = [];
        $stmt = $this->pdo->query('SELECT p.*, o.name AS org_name FROM kbs_plattform_abrechnungen p LEFT JOIN kbs_organisationen o ON o.id = p.kunde_org_id'
            . ($entfallene ? '' : " WHERE p.status <> 'entfaellt'")
            . " ORDER BY p.status = 'fehler' DESC, p.zeitraum_von DESC, p.id DESC" . ($max > 0 ? ' LIMIT ' . $max : ''));
        foreach ($stmt->fetchAll() as $z) {
            $r = $z['rechnung_id'] !== null ? ($rechnungen[(int)$z['rechnung_id']] ?? null) : null;
            $z['org_name'] = (string)($z['org_name'] ?? '') !== '' ? (string)$z['org_name'] : (string)$z['org_kennung'];
            $z['nummer'] = $r['nummer'] ?? null;
            $z['brutto'] = $r !== null ? Geld::ausDb($r['brutto']) : null;
            $z['offen_betrag'] = $r['offen_betrag'] ?? null;
            $z['faellig_am'] = $r['faellig_am'] ?? null;
            if ($r === null) {
                $z['zahlstatus'] = '';
            } elseif (($r['art'] ?? 'rechnung') === 'gutschrift') {
                // Eine offene Gutschrift (Auszahlung steht aus) ist nie überfällig
                $z['zahlstatus'] = match ($r['status']) {
                    'offen' => 'auszuzahlen',
                    'bezahlt' => (int)$r['verrechnet'] === 1 ? 'verrechnet' : 'ausgezahlt',
                    default => (string)$r['status'],
                };
            } else {
                $z['zahlstatus'] = $r['status'] === 'offen' && $r['faellig_am'] < $heute ? 'ueberfaellig' : (string)$r['status'];
            }
            $aus[] = $z;
        }
        return $aus;
    }

    /**
     * „Alle erneut versuchen“ (Plattform-Verwaltung): führt jede Zeile im Status „fehler“ einmal per Hand aus (wie
     * „Erneut versuchen“, auch nach MAX_VERSUCHE), unter einer Sperre. Hält ein anderer Vorgang sie länger als $warten
     * Sekunden: EingabeFehler(BESCHAEFTIGT). Nie in einer Transaktion aufrufen.
     *
     * @return array{versendet:int, fehler:int}
     */
    public function alleErneut(?string $heute = null, int $warten = 10): array
    {
        $this->keineTransaktion('alleErneut');
        $heute ??= date('Y-m-d');
        return $this->sperren(function () use ($heute): array {
            $ergebnis = ['versendet' => 0, 'fehler' => 0];
            $ids = $this->pdo->query("SELECT id FROM kbs_plattform_abrechnungen WHERE status = 'fehler' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                try {
                    $ok = $this->ausfuehrenGesperrt((int)$id, true, $heute);
                    if ($ok !== null) {
                        $ergebnis[$ok ? 'versendet' : 'fehler']++;
                    }
                } catch (Throwable $ex) {
                    $ergebnis['fehler']++;
                    KundeWerden::protokoll('Plattform-Abrechnung ' . $id . ' (alle erneut): ' . $ex->getMessage());
                }
            }
            return $ergebnis;
        }, $warten);
    }

    /**
     * Warnung für Rücknahme bzw. „Löschung stoppen“ der Kündigung $kuendigungId mit Vertragsende $vertragsende: Gibt es
     * zu dieser Kündigung (Schlüssel „gutschrift:<Zeile>:k<Kündigungs-Id>“) schon eine gestellte, nicht stornierte
     * Gutschrift über die Zeit nach dem Vertragsende, der Satz mit ihrer Nummer, sonst ''. Rückgängig gemacht wird nichts
     * (das entscheidet der Betreiber).
     */
    public static function gutschriftHinweis(PDO $pdo, int $orgId, string $vertragsende, int $kuendigungId): string
    {
        $stmt = $pdo->prepare("SELECT r.nummer FROM kbs_plattform_abrechnungen p JOIN kbs_rechnungen r ON r.id = p.rechnung_id
            WHERE p.kunde_org_id = ? AND p.art = 'gutschrift' AND p.schluessel LIKE ? AND p.zeitraum_von > ? AND r.art = 'gutschrift'
                AND r.status IN ('offen', 'bezahlt')
            ORDER BY p.id");
        $stmt->execute([$orgId, 'gutschrift:%:k' . $kuendigungId, $vertragsende]);
        $nummern = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($nummern === []) {
            return '';
        }
        return count($nummern) === 1
            ? 'Zu dieser Kündigung wurde bereits eine Gutschrift (' . $nummern[0] . ') erstellt. Bitte stornieren oder den Betrag nachberechnen.'
            : 'Zu dieser Kündigung wurden bereits Gutschriften (' . implode(', ', $nummern) . ') erstellt. Bitte stornieren oder die Beträge nachberechnen.';
    }

    /** Zahl aller Zeilen im Status „fehler“ (unabhängig von der Grenze der Liste). */
    public function anzahlFehler(): int
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM kbs_plattform_abrechnungen WHERE status = 'fehler'")->fetchColumn();
    }

    /** Eine Zeile mit org_name (gelöschte Organisation: ihre Kennung) oder null – für die Rückmeldungen der Verwaltung. */
    public function eintrag(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT p.*, o.name AS org_name FROM kbs_plattform_abrechnungen p LEFT JOIN kbs_organisationen o ON o.id = p.kunde_org_id WHERE p.id = ?');
        $stmt->execute([$id]);
        $z = $stmt->fetch();
        if (!$z) {
            return null;
        }
        $z['org_name'] = (string)($z['org_name'] ?? '') !== '' ? (string)$z['org_name'] : (string)$z['org_kennung'];
        return $z;
    }

    // ---------------------------------------------------------------- Hilfen

    private function zeile(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_plattform_abrechnungen WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    private function keineTransaktion(string $methode): void
    {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('PlattformAbrechnung::' . $methode . '() darf nicht in einer Transaktion aufgerufen werden.');
        }
    }

    /**
     * Name der Datenbank-Sperre (GET_LOCK) der Plattform-Abrechnung. GET_LOCK gilt für den ganzen Datenbankserver,
     * deshalb steht die Datenbank im Namen (höchstens 64 Zeichen, sonst ihr Hash) – wie Kuendigung::sperrName().
     */
    public static function sperrName(PDO $pdo): string
    {
        $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $name = 'kbs_plattform_abrechnung@' . $db;
        return strlen($name) <= 64 ? $name : 'kbs_plattform_abrechnung@' . substr(hash('sha256', $db), 0, 32);
    }

    /**
     * Führt $tun unter der Sperre aus (innerhalb derselben Verbindung verschachtelt möglich: lauf() → ausfuehren()).
     * Hält ein anderer Vorgang sie länger als $warten Sekunden: EingabeFehler(BESCHAEFTIGT).
     */
    private function sperren(callable $tun, int $warten = 0): mixed
    {
        $name = self::sperrName($this->pdo);
        $sperre = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $sperre->execute([$name, $warten]);
        if ((int)$sperre->fetchColumn() !== 1) {
            throw new EingabeFehler(self::BESCHAEFTIGT);
        }
        try {
            return $tun();
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }
}
