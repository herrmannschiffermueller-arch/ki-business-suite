<?php
declare(strict_types=1);

/**
 * Kündigung aller Pakete: Vertragsende nach AGB § 10, später Datenexport und Löschung. Den Vorgang führt die Tabelle
 * kbs_kuendigungen – ohne Fremdschlüssel zur Organisation, damit sie als Löschprotokoll bestehen bleibt.
 * Alle Daten im Format „JJJJ-MM-TT“. Die Zeilen, die die Methoden liefern, haben alle Spalten der Tabelle, die
 * Personenangaben entschlüsselt.
 */
final class Kuendigung
{
    /** Monatsvertrag: so viele Tage müssen mindestens zwischen Eingang und Monatsende liegen. */
    private const FRIST_TAGE_MONATLICH = 14;

    /** Höchstlänge der Begründung zu einem angepassten Vertragsende. */
    private const BEGRUENDUNG_MAX = 1000;

    /**
     * Mit dem App-Schlüssel verschlüsselte Spalten (Krypto) – der Datenschlüssel der Organisation wird mitgelöscht.
     * Ältere Zeilen können die Begründung noch im Klartext enthalten; sie wird dann so gelesen.
     */
    private const VERSCHLUESSELT = ['org_name', 'admin_name', 'admin_email', 'link_schluessel', 'begruendung'];

    /** So viele Tage gilt der Download-Link ab seiner ersten Zustellung. */
    public const LINK_TAGE = 30;

    /** So viele Tage vor Ablauf des Links bekommen die Administratoren eine Erinnerung (einmal je Gültigkeitszeitraum). */
    public const ERINNERUNG_TAGE = 7;

    /** Gelöscht werden darf frühestens so viele Tage nach dem Vertragsende (und erst nach Ablauf des Links). */
    public const LOESCH_TAGE = 30;

    /** Ist die Löschung möglich, erinnert der Lauf den Betreiber in diesem Abstand (Tage), bis gelöscht oder gestoppt ist. */
    public const LOESCH_ERINNERUNG_TAGE = 7;

    /** So lange bleibt ein Eintrag im Löschprotokoll nach der Löschung bzw. Rücknahme. */
    public const PROTOKOLL_JAHRE = 3;

    /** Meldung, wenn ein anderer Vorgang (Lauf, Download, Plattform) die Kündigung gerade bearbeitet. */
    public const BESCHAEFTIGT = 'Der Vorgang wird gerade bearbeitet (z. B. vom täglichen Lauf) – bitte in einigen Minuten erneut versuchen.';

    /** Bestätigungen, die „Endgültig löschen“ zusätzlich verlangen kann (siehe bestaetigungen()). */
    public const FEHLENDE_DATEIEN = 'Fehlende Dateien: ';

    /**
     * Vermerk in export_fehler, bevor ein Export beginnt. Steht er beim nächsten Lauf noch da (export_datei leer), brach
     * der Lauf mitten im Export ab (fataler Fehler: Speicher- oder Zeitlimit, Verbindung) – siehe exportAbgebrochen().
     */
    public const EXPORT_BEGONNEN = 'Export begonnen am ';

    /** Teil des Fehlervermerks eines abgebrochenen Exports, gefolgt vom Tag, an dem der Lauf ihn feststellte (d.m.Y). */
    public const EXPORT_ABGEBROCHEN = 'abgebrochen, festgestellt am ';

    /** Beginn der Meldung, wenn das Vertragsende vor heute liegt und die Bestätigung fehlt (erfassen()). */
    public const ENDE_VERGANGEN = 'Das Vertragsende ';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Vertragsende = letzter nutzbarer Tag. Monatlich: das früheste Monatsende, das mindestens 14 Tage nach dem Eingang
     * liegt. Jährlich: der spätere Tag aus erstem Laufzeitende (Beginn + 12 Monate − 1 Tag) und Eingang + 1 Monat.
     * $beginn: Beginn der Laufzeit (laufzeitBeginn(), nach einem Wechsel auf jährlich der Beginn der neuen Laufzeit).
     */
    public static function vertragsende(string $zahlungsweise, string $eingang, string $beginn): string
    {
        if (!isset(Apps::ZAHLUNGSWEISEN[$zahlungsweise])) {
            throw new InvalidArgumentException('Unbekannte Zahlungsweise: ' . $zahlungsweise);
        }
        $eingangTag = self::tag($eingang);
        if ($zahlungsweise === 'monatlich') {
            return $eingangTag->modify('+' . self::FRIST_TAGE_MONATLICH . ' days')->format('Y-m-t');
        }
        $beginnTag = self::tag($beginn);
        $jahrestag = self::plusMonate($beginnTag, 12);
        // Gibt es den Jahrestag nicht (Beginn am 29.02.), ist der auf den Monatsletzten geklemmte Tag selbst das Laufzeitende.
        $laufzeitende = $jahrestag->format('d') === $beginnTag->format('d') ? $jahrestag->modify('-1 day') : $jahrestag;
        return max($laufzeitende, self::plusMonate($eingangTag, 1))->format('Y-m-d');
    }

    /** Vertragsbeginn der Organisation: vertrag_beginn, sonst der Tag der Freischaltung, sonst der Anlage. */
    public static function beginn(array $org): string
    {
        return substr((string)(($org['vertrag_beginn'] ?? null) ?: ($org['freigegeben_am'] ?? null) ?: ($org['erstellt_am'] ?? '')), 0, 10);
    }

    /**
     * Beginn der laufenden Jahreslaufzeit: laufzeit_beginn (gesetzt beim Wechsel von monatlich auf jährlich), sonst der
     * Vertragsbeginn. Davon rechnet vertragsende() bei jährlicher Zahlung.
     */
    public static function laufzeitBeginn(array $org): string
    {
        return (string)($org['laufzeit_beginn'] ?? '') ?: self::beginn($org);
    }

    /** „JJJJ-MM-TT“ als „TT.MM.JJJJ“. */
    public static function datumText(string $datum): string
    {
        return self::tag($datum)->format('d.m.Y');
    }

    /** Warum sich der Vertrag der Organisation (Zeile aus kbs_organisationen) nicht kündigen lässt; null = kündbar. */
    public function moeglich(array $org, bool $durchBetreiber = false): ?string
    {
        if (AgentBausteine::eigeneOrg($org)) {
            return 'Der Vertrag der Betreiber-Organisation lässt sich nicht kündigen.';
        }
        $laufende = $this->laufende((int)$org['id']);
        if ($laufende !== null) {
            return self::bereitsText($laufende['vertragsende']);
        }
        // Eine gesperrte Organisation kann nur der Betreiber kündigen (der Kunde kann sich nicht anmelden)
        $erlaubt = $durchBetreiber ? ['freigegeben', 'gesperrt'] : ['freigegeben'];
        if (!in_array($org['freigabe_status'] ?? '', $erlaubt, true)) {
            return 'Kündigen lässt sich nur der Vertrag einer freigeschalteten Organisation.';
        }
        if (Apps::imTestmodus($org)) {
            return 'Im Testzeitraum gibt es nichts zu kündigen – er kostet nichts und endet von selbst.';
        }
        if (Apps::pakete($org['paket'] ?? null) === []) {
            return 'Es sind keine Pakete gebucht – es gibt nichts zu kündigen.';
        }
        return null;
    }

    /**
     * Ein Administrator der Organisation kündigt alle Pakete und bestätigt das mit seinem Passwort und der
     * Organisations-ID. Gibt die neue Kündigung zurück (wie nachId()). @throws EingabeFehler
     */
    public function kuendigen(int $orgId, array $benutzer, string $passwort, string $kennung, ?int $jetzt = null): array
    {
        $jetzt ??= time();
        $admin = $this->administrator($orgId, $benutzer, $passwort, 'kündigen');
        $org = (new Organisationen($this->pdo))->nachId($orgId);
        $eingabe = Organisationen::kennungNormalisieren($kennung);
        if ($eingabe === '' || $eingabe !== (string)($org['kennung'] ?? '')) {
            throw new EingabeFehler('Die eingegebene Organisations-ID stimmt nicht.');
        }
        return $this->anlegen($orgId, 'kunde', $admin, date('Y-m-d', $jetzt), null, '', $jetzt);
    }

    /**
     * Der Betreiber erfasst eine Kündigung mit ihrem Eingangsdatum. Ohne $ende gilt das berechnete Vertragsende; ein
     * abweichendes braucht eine Begründung und liegt nicht vor dem Eingang. Das Vertragsende wird bei jedem Aufruf neu
     * aus dem Eingang berechnet; liegt es vor heute (der nächste Lauf sperrt die Organisation dann sofort), muss
     * $vergangenBestaetigt genau dieses Datum (Y-m-d) sein, sonst EingabeFehler, beginnend mit ENDE_VERGANGEN und dem
     * Datum (d.m.Y). Gibt die neue Kündigung zurück. @throws EingabeFehler
     */
    public function erfassen(int $orgId, string $eingang, ?string $ende, string $begruendung, ?int $jetzt = null, ?string $vergangenBestaetigt = null): array
    {
        $jetzt ??= time();
        self::tag($eingang);
        if ($eingang > date('Y-m-d', $jetzt)) {
            throw new EingabeFehler('Das Eingangsdatum darf nicht in der Zukunft liegen.');
        }
        return $this->anlegen($orgId, 'betreiber', KundeWerden::admin($this->pdo, $orgId), $eingang, $ende, $begruendung, $jetzt, $vergangenBestaetigt);
    }

    /**
     * Nimmt die laufende Kündigung zurück, solange der Vertrag noch nicht beendet ist. Ein Administrator ($benutzer,
     * mit Passwort) kann das bis einschließlich Vertragsende, der Betreiber ($benutzer = null) auch danach.
     * Gibt die Warnung zu einer schon erstellten Gutschrift zurück (PlattformAbrechnung::gutschriftHinweis(), sonst ''); sie
     * steht auch in der Nachricht an den Betreiber. @throws EingabeFehler
     */
    public function zuruecknehmen(int $orgId, ?array $benutzer, string $passwort = '', ?int $jetzt = null): string
    {
        $jetzt ??= time();
        if ($benutzer !== null) {
            $this->administrator($orgId, $benutzer, $passwort, 'die Kündigung zurücknehmen');
        }
        $gesperrt = false;
        $id = $this->inTransaktion(function () use ($orgId, $benutzer, $jetzt, &$gesperrt): int {
            $gesperrt = $this->orgSperren($orgId)['freigabe_status'] === 'gesperrt';
            $k = $this->laufende($orgId) ?? throw new EingabeFehler('Es gibt keine laufende Kündigung.');
            $beendet = 'Der Vertrag ist bereits beendet – die Kündigung lässt sich nicht mehr zurücknehmen.';
            if ($k['status'] !== 'gekuendigt') {
                throw new EingabeFehler($beendet);
            }
            if ($benutzer !== null && date('Y-m-d', $jetzt) > $k['vertragsende']) {
                throw new EingabeFehler('Die Kündigung ließ sich nur bis einschließlich ' . self::datumText($k['vertragsende'])
                    . ' zurücknehmen. Bitte wendet euch an ' . Freigabe::empfaenger() . '.');
            }
            $stmt = $this->pdo->prepare("UPDATE kbs_kuendigungen SET status = 'zurueckgenommen', offen = NULL, zurueckgenommen_am = ?
                WHERE id = ? AND status = 'gekuendigt'");
            $stmt->execute([date('Y-m-d H:i:s', $jetzt), $k['id']]);
            if ($stmt->rowCount() !== 1) {
                throw new EingabeFehler($beendet);
            }
            $this->offeneGutschriftenEntfernen($orgId);
            return (int)$k['id'];
        });
        $k = $this->nachId($id);
        $hinweis = $this->gutschriftHinweis($k);
        $this->melden($k, 'ruecknahme', fn() => KuendigungMail::ruecknahme($k, $gesperrt), $hinweis);
        return $hinweis;
    }

    /**
     * Täglicher Lauf (bin/kuendigungen.php). Für jede laufende Kündigung, deren Vertragsende vor dem heutigen Tag liegt:
     *  1. Sperre: Kündigung und Organisation auf „beendet“ – nur, solange die Kündigung „gekuendigt“ und offen ist
     *     (eine gleichzeitige Rücknahme wird nie überschrieben). Gilt auch, wenn der Export danach scheitert.
     *  2. Export: ZIP erzeugen, vollständig prüfen (zipPruefen), verschlüsselt ablegen, Ablage prüfen; dazu der
     *     Download-Link (30 Tage). Scheitert das, bleibt export_datei leer, keine Datei bleibt liegen, export_fehler
     *     beginnt mit „Export gescheitert“ und der Betreiber bekommt eine Mail; der nächste Lauf versucht es erneut.
     *     Fehlen nur hochgeladene Dateien, gilt der Export (export_datei gesetzt) und export_fehler beginnt mit
     *     „Fehlende Dateien: “. Kurz: export_datei gesetzt = Export liegt vor; leer = (noch) kein Export.
     *  3. Link-Mail an alle aktiven Administratoren, danach die Nachricht an den Betreiber. link_gesendet_am erst nach
     *     erfolgreichem Versand; sonst versucht es der nächste Lauf erneut (ohne neuen Export). Ohne aktiven
     *     Administrator erfährt es der Betreiber. Bei der ersten erfolgreichen Zustellung gilt der Link ab dann
     *     30 Tage (link_bis neu) – so bekommt niemand einen schon abgelaufenen Link.
     *  4. Erinnerung (erinnern): ERINNERUNG_TAGE vor link_bis einmal an alle aktiven Administratoren – nur für
     *     zugestellte, noch gültige Links, deren link_erinnert_am leer ist. Gescheitert → nächster Lauf erneut.
     *     Wird eine Verlängerung zugestellt, wird link_erinnert_am NULL; dann gibt es im neuen Zeitraum wieder eine.
     *     Eine noch nicht zugestellte Verlängerung (link_verlaengert_am) stellt der Lauf wie in 3. zu.
     *  5. Löschung fällig: Ist die Löschung möglich (loeschbar()), bekommt der Betreiber eine Erinnerung – am ersten
     *     möglichen Tag und danach alle LOESCH_ERINNERUNG_TAGE Tage (loeschung_erinnert_am, nach Kalendertagen).
     *     Gescheitert → nächster Lauf erneut.
     * Reihenfolge: erst Sperre und Link-Mails (1., 3.), Erinnerungen (4., 5.) und das Aufräumen (unten), zum Schluss
     * die Exporte (2.) – bricht ein Export den ganzen Lauf ab (fataler Fehler, z. B. Speicher- oder Zeitlimit), ist das
     * übrige erledigt. Vor jedem Export steht EXPORT_BEGONNEN in export_fehler; findet der nächste Lauf den Vermerk noch,
     * meldet er den Abbruch einmal dem Betreiber und überspringt den Export an diesem Tag (die anderen laufen weiter);
     * am Tag darauf wird er erneut versucht.
     * Je Kündigung gilt eine Datenbank-Sperre (GET_LOCK, dieselbe wie bei Download, Löschen, Verlängern und Stoppen):
     * Parallele Läufe überspringen sie. Ein Fehler bei einer Organisation wird protokolliert und hält die anderen nicht
     * auf. Aufräumen: Exportdateien abgeschlossener Vorgänge, die beim Löschen oder Stoppen liegen blieben, werden
     * entfernt; Einträge des Löschprotokolls PROTOKOLL_JAHRE nach Löschung bzw. Rücknahme gelöscht (nur ohne
     * Exportdatei, damit nie ein ZIP ohne Eintrag zurückbleibt); liegengebliebene Teildateien entfernt – unverschlüsselte
     * ZIPs (*.zip.teil) nach zwei Stunden, verschlüsselte (*.bin.teil) nach einem Tag.
     *
     * $basisUrl: öffentliche Adresse der Suite für den Link (ohne „/“ am Ende); ohne Angabe absoluteUrl(), also
     * OEFFENTLICHE_URL aus der Konfiguration.
     *
     * @return array{exporte:int,fehler:int,erinnert:int,entfernt:int,faellig:int,protokoll:int} exporte = neu abgelegte
     *         Exporte; fehler = gescheiterte Exporte, Link-Mails, Erinnerungen und Organisationen; erinnert = verschickte
     *         Erinnerungen vor Linkablauf; entfernt = gelöschte Teildateien und liegengebliebene Exportdateien;
     *         faellig = Erinnerungen an den Betreiber zur fälligen Löschung; protokoll = entfernte Protokolleinträge
     */
    public function lauf(?int $jetzt = null, ?string $basisUrl = null): array
    {
        $jetzt ??= time();
        $ergebnis = ['exporte' => 0, 'fehler' => 0, 'erinnert' => 0, 'entfernt' => 0, 'faellig' => 0, 'protokoll' => 0];
        // Erst alles ohne Export (Sperre, Link-Mails, Erinnerungen, Aufräumen), zum Schluss die Exporte: Bricht ein Export
        // den Lauf ab (Speicher- oder Zeitlimit), ist alles andere schon erledigt.
        $this->vertragsendeLauf($jetzt, $basisUrl, $ergebnis, false);
        $stmt = $this->pdo->prepare("SELECT id FROM kbs_kuendigungen WHERE " . self::ERINNERUNG_FAELLIG . ' ORDER BY id');
        $stmt->execute(self::erinnerungWerte($jetzt));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $this->unterSperre((int)$id, function () use ($id, $jetzt, $basisUrl, &$ergebnis): void {
                    $this->erinnern((int)$id, $jetzt, $basisUrl, $ergebnis);
                });
            } catch (Throwable $ex) {
                $ergebnis['fehler']++;
                KundeWerden::protokoll('Kündigung ' . $id . ': Erinnerung vor Linkablauf gescheitert: ' . $ex->getMessage());
            }
        }
        $stmt = $this->pdo->prepare('SELECT id FROM kbs_kuendigungen WHERE ' . self::LOESCHUNG_FAELLIG . ' ORDER BY id');
        $stmt->execute(self::loeschungWerte($jetzt));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $this->unterSperre((int)$id, function () use ($id, $jetzt, &$ergebnis): void {
                    $this->loeschungMelden((int)$id, $jetzt, $ergebnis);
                });
            } catch (Throwable $ex) {
                $ergebnis['fehler']++;
                KundeWerden::protokoll('Kündigung ' . $id . ': Erinnerung an die fällige Löschung gescheitert: ' . $ex->getMessage());
            }
        }
        $ergebnis['entfernt'] = $this->restExporteEntfernen() + self::teildateienEntfernen($jetzt);
        $ergebnis['protokoll'] = $this->protokollBereinigen($jetzt) + (new Loeschprotokoll($this->pdo))->bereinigen($jetzt);
        $this->vertragsendeLauf($jetzt, $basisUrl, $ergebnis, true);
        return $ergebnis;
    }

    /**
     * Alle laufenden Kündigungen nach dem Vertragsende, die noch etwas brauchen (vertragsendeVerarbeiten), je unter ihrer
     * Sperre; Fehler werden protokolliert und halten die anderen nicht auf. $exporte: false = nur Sperre und
     * Link-Mails, true = nur fehlende Exporte (samt erster Link-Mail).
     */
    private function vertragsendeLauf(int $jetzt, ?string $basisUrl, array &$ergebnis, bool $exporte): void
    {
        $stmt = $this->pdo->prepare($exporte
            ? "SELECT id FROM kbs_kuendigungen WHERE offen = 1 AND vertragsende < ? AND status = 'beendet' AND export_datei IS NULL ORDER BY id"
            : "SELECT id FROM kbs_kuendigungen WHERE offen = 1 AND vertragsende < ? AND (status = 'gekuendigt' OR (status = 'beendet'
                AND export_datei IS NOT NULL AND (link_gesendet_am IS NULL OR link_verlaengert_am IS NOT NULL))) ORDER BY id");
        $stmt->execute([date('Y-m-d', $jetzt)]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $this->unterSperre((int)$id, function () use ($id, $jetzt, $basisUrl, &$ergebnis, $exporte): void {
                    $this->vertragsendeVerarbeiten((int)$id, $jetzt, $basisUrl, $ergebnis, $exporte);
                });
            } catch (Throwable $ex) {
                $ergebnis['fehler']++;
                KundeWerden::protokoll('Kündigung ' . $id . ': Lauf zum Vertragsende gescheitert: ' . $ex->getMessage());
            }
        }
    }

    /**
     * Bedingung für eine fällige Erinnerung an den Betreiber (Platzhalter: letzter Tag des Vertragsendes, ab dem
     * gelöscht werden darf; jetzt; letzter Tag der vorigen Erinnerung, der eine neue erlaubt). Entspricht loeschbar().
     */
    private const LOESCHUNG_FAELLIG = "offen = 1 AND status = 'beendet' AND export_datei IS NOT NULL AND vertragsende <= ?
        AND link_bis IS NOT NULL AND link_bis < ? AND (loeschung_erinnert_am IS NULL OR DATE(loeschung_erinnert_am) <= ?)";

    private static function loeschungWerte(int $jetzt): array
    {
        $heute = new DateTimeImmutable(date('Y-m-d', $jetzt));
        return [$heute->modify('-' . self::LOESCH_TAGE . ' days')->format('Y-m-d'), date('Y-m-d H:i:s', $jetzt),
            $heute->modify('-' . self::LOESCH_ERINNERUNG_TAGE . ' days')->format('Y-m-d')];
    }

    /** Erinnert den Betreiber an eine fällige Löschung und vermerkt das; läuft unter der Sperre der Kündigung. */
    private function loeschungMelden(int $id, int $jetzt, array &$ergebnis): void
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_kuendigungen WHERE id = ? AND ' . self::LOESCHUNG_FAELLIG);
        $stmt->execute(array_merge([$id], self::loeschungWerte($jetzt)));
        $k = (int)$stmt->fetchColumn() === 1 ? $this->nachId($id) : null;
        if ($k === null || self::loeschbar($k, $jetzt) !== null) {
            return;
        }
        try {
            Mail::senden(Freigabe::empfaenger(), '', KuendigungMail::loeschungFaellig($k, $jetzt));
        } catch (Throwable $ex) {
            $ergebnis['fehler']++;
            KundeWerden::protokoll('Erinnerung an die fällige Löschung von Organisation ' . $k['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
            return;
        }
        $this->pdo->prepare('UPDATE kbs_kuendigungen SET loeschung_erinnert_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', $jetzt), $id]);
        $ergebnis['faellig']++;
    }

    /** Entfernt Exportdateien abgeschlossener Vorgänge (gelöscht, zurückgenommen), die dabei liegen blieben. */
    private function restExporteEntfernen(): int
    {
        $n = 0;
        foreach ($this->pdo->query('SELECT id FROM kbs_kuendigungen WHERE offen IS NULL AND export_datei IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($this->exportEntfernen((int)$id)) {
                $n++;
            }
        }
        return $n;
    }

    /** Löscht Einträge des Löschprotokolls PROTOKOLL_JAHRE nach Löschung bzw. Rücknahme – nur ohne Exportdatei. */
    private function protokollBereinigen(int $jetzt): int
    {
        $grenze = date('Y-m-d H:i:s', (int)strtotime('-' . self::PROTOKOLL_JAHRE . ' years', $jetzt));
        $stmt = $this->pdo->prepare("DELETE FROM kbs_kuendigungen WHERE offen IS NULL AND export_datei IS NULL
            AND ((status = 'geloescht' AND geloescht_am < ?) OR (status = 'zurueckgenommen' AND zurueckgenommen_am < ?))");
        $stmt->execute([$grenze, $grenze]);
        return $stmt->rowCount();
    }

    /**
     * Entfernt die Exportdatei der Kündigung und leert export_datei. Scheitert das (z. B. Datei gerade geöffnet), bleibt
     * der Name stehen, es wird protokolliert und der nächste Lauf versucht es erneut. @return bool entfernt
     */
    private function exportEntfernen(int $id): bool
    {
        $datei = $this->pdo->query('SELECT export_datei FROM kbs_kuendigungen WHERE id = ' . $id)->fetchColumn();
        if ($datei === false || $datei === null) {
            return false;
        }
        try {
            ExportAblage::entfernen((string)$datei);
        } catch (Throwable $ex) {
            KundeWerden::protokoll('Kündigung ' . $id . ': Exportdatei nicht entfernt, der nächste Lauf versucht es erneut: ' . $ex->getMessage());
            return false;
        }
        $this->pdo->prepare('UPDATE kbs_kuendigungen SET export_datei = NULL WHERE id = ? AND export_datei = ?')->execute([$id, $datei]);
        return true;
    }

    /** Bedingung für eine fällige Erinnerung (Platzhalter: jetzt, jetzt + ERINNERUNG_TAGE). */
    private const ERINNERUNG_FAELLIG = "offen = 1 AND status = 'beendet' AND export_datei IS NOT NULL AND link_hash IS NOT NULL
        AND link_gesendet_am IS NOT NULL AND link_erinnert_am IS NULL AND link_bis >= ? AND link_bis <= ?";

    private static function erinnerungWerte(int $jetzt): array
    {
        return [date('Y-m-d H:i:s', $jetzt), date('Y-m-d H:i:s', $jetzt + self::ERINNERUNG_TAGE * 86400)];
    }

    /** Führt $tun unter der Datenbank-Sperre der Kündigung aus; hält ein anderer Vorgang sie, passiert nichts (Lauf). */
    private function unterSperre(int $id, callable $tun): void
    {
        try {
            $this->sperren($id, $tun);
        } catch (EingabeFehler $ex) {
            if ($ex->getMessage() !== self::BESCHAEFTIGT) {
                throw $ex;
            }
        }
    }

    /**
     * Führt $tun unter der Datenbank-Sperre der Kündigung aus (GET_LOCK; dieselbe Sperre nutzen Lauf, Download, Löschen,
     * Verlängern, Stoppen und der Löschknopf der Plattform-Verwaltung) und gibt sein Ergebnis zurück. Hält ein anderer
     * Vorgang die Sperre länger als $warten Sekunden: EingabeFehler(BESCHAEFTIGT). Innerhalb derselben Verbindung
     * darf die Sperre verschachtelt geholt werden.
     */
    public function sperren(int $id, callable $tun, int $warten = 0): mixed
    {
        $name = self::sperrName($this->pdo, $id);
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

    /** Erinnerung vor Linkablauf an alle aktiven Administratoren; vermerkt, sobald mindestens einer sie bekam. */
    private function erinnern(int $id, int $jetzt, ?string $basisUrl, array &$ergebnis): void
    {
        // Unter der Sperre erneut prüfen: ein paralleler Lauf kann schon erinnert haben.
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_kuendigungen WHERE id = ? AND ' . self::ERINNERUNG_FAELLIG);
        $stmt->execute(array_merge([$id], self::erinnerungWerte($jetzt)));
        if ((int)$stmt->fetchColumn() !== 1) {
            return;
        }
        $k = $this->nachId($id);
        $url = self::linkUrl((string)$k['link_schluessel'], $basisUrl);
        $ok = $this->anAdministratoren($k, 'Erinnerung vor Linkablauf', fn(array $kk) => KuendigungMail::erinnerung($kk, $url));
        if ($ok === []) {
            $ergebnis['fehler']++;
            return;
        }
        $this->pdo->prepare('UPDATE kbs_kuendigungen SET link_erinnert_am = ? WHERE id = ? AND link_erinnert_am IS NULL')
            ->execute([date('Y-m-d H:i:s', $jetzt), $id]);
        $ergebnis['erinnert']++;
    }

    /**
     * Download des Datenexports (export-abholen.php). Verlangt den Link-Schlüssel und Benutzername und Passwort eines
     * aktiven Administrators der Organisation (Auth::downloadPruefen); die Organisation ist „beendet“, der Export
     * liegt vor, der Link ist zugestellt und nicht abgelaufen. Alles andere ergibt dieselbe Meldung
     * (Auth::DOWNLOAD_FEHLER), zu viele Fehlversuche Auth::DOWNLOAD_GESPERRT.
     *
     * Reihenfolge der Sperren: zuerst die IP-Adresse; ein unbekannter oder ungültiger Link zählt nur gegen die
     * IP-Adresse (wer den Link nicht hat, kann keine Zugänge sperren). Erst mit gültigem Link zählen Fehlversuche auch
     * gegen einen eigenen Zähler des Links (alle Benutzernamen zusammen, wechselnde Namen helfen also nicht) – nicht
     * gegen den Zähler der Anmeldung (Auth::downloadPruefen).
     *
     * Danach, unter der Sperre der Kündigung (wie Lauf, Löschen, Verlängern, Stoppen; wartet bis zu 10 Sekunden, sonst
     * EingabeFehler(BESCHAEFTIGT)), wird der Link erneut geprüft und die abgelegte Datei vollständig geprüft (Prüfsumme); eine beschädigte Datei ergibt eine
     * RuntimeException, nichts wird protokolliert. Erst dann wird der Download vermerkt (downloads, unter einer
     * Zeilensperre, damit parallele Downloads keinen Eintrag verlieren) und die Hinweise verschickt: an alle aktiven
     * Administratoren bei jedem Download, an den Betreiber beim ersten. Mailfehler halten den Download nicht auf.
     *
     * @return array{datei:string,name:string,groesse:int} Datei für ExportAblage::ausgeben, Dateiname für den Browser,
     *         Größe des entschlüsselten ZIPs in Bytes @throws EingabeFehler @throws RuntimeException
     */
    public function abholen(string $schluessel, string $benutzername, string $passwort, string $ip, ?int $jetzt = null): array
    {
        $jetzt ??= time();
        $auth = new Auth($this->pdo);
        if ($auth->ipGesperrt($ip, $jetzt)) {
            throw new EingabeFehler(Auth::DOWNLOAD_GESPERRT);
        }
        $k = $this->gueltigerLink($schluessel, $jetzt);
        if ($k === null) {
            $auth->ipFehlversuch($ip, $jetzt);
            throw new EingabeFehler(Auth::DOWNLOAD_FEHLER);
        }
        $admin = $auth->downloadPruefen((int)$k['organisation_id'], $benutzername, $passwort, $ip, $jetzt, (string)$k['id']);
        // Unter der Sperre der Kündigung (wartet kurz auf einen laufenden Vorgang): Link noch gültig, Datei heil, vermerken
        [$k, $laenge, $erster] = $this->sperren((int)$k['id'], function () use ($k, $schluessel, $jetzt): array {
            return $this->abholenVermerken($k, $schluessel, $jetzt);
        }, 10);

        $k = $this->nachId((int)$k['id']);
        $wer = (string)$admin['name'] . ' (' . $admin['benutzername'] . ')';
        $this->anAdministratoren($k, 'Hinweis zum Download', fn(array $kk) => KuendigungMail::download($kk, $wer, $jetzt));
        if ($erster) {
            $this->betreiberMail($k, 'erster Download', fn() => KuendigungMail::ersterDownload($k, $wer, $jetzt));
        }
        return [
            'datei' => (string)$k['export_datei'],
            'name' => 'kbs-export-' . preg_replace('/[^A-Za-z0-9-]/', '', (string)$k['kennung']) . '-' . date('Y-m-d', strtotime((string)$k['export_am'])) . '.zip',
            'groesse' => $laenge,
        ];
    }

    /** Teil von abholen() unter der Sperre. @return array{0:array,1:int,2:bool} Kündigung, Größe, erster Download */
    private function abholenVermerken(array $k, string $schluessel, int $jetzt): array
    {
        $neu = $this->gueltigerLink($schluessel, $jetzt);
        if ($neu === null || (int)$neu['id'] !== (int)$k['id']) {
            throw new EingabeFehler(Auth::DOWNLOAD_FEHLER); // inzwischen gestoppt, gelöscht oder erneut in Zustellung
        }
        $k = $neu;
        $laenge = 0;
        $summe = hash_init('sha256');
        try {
            ExportAblage::ausgeben((string)$k['export_datei'], static function (string $block) use ($summe, &$laenge): void {
                hash_update($summe, $block);
                $laenge += strlen($block);
            });
            $heil = hash_equals((string)$k['export_sha256'], hash_final($summe));
        } catch (RuntimeException $ex) {
            KundeWerden::protokoll('Kündigung ' . $k['id'] . ' (Organisation ' . $k['kennung'] . '): Exportdatei nicht lesbar: ' . $ex->getMessage());
            $heil = false;
        }
        if (!$heil) {
            KundeWerden::protokoll('Kündigung ' . $k['id'] . ' (Organisation ' . $k['kennung'] . '): Exportdatei beschädigt, Download abgelehnt.');
            throw new RuntimeException('Die Exportdatei ist beschädigt.');
        }

        $erster = $this->inTransaktion(function () use ($k, $jetzt): bool {
            $stmt = $this->pdo->prepare("SELECT downloads FROM kbs_kuendigungen WHERE id = ? AND offen = 1 AND status = 'beendet' FOR UPDATE");
            $stmt->execute([$k['id']]);
            $roh = $stmt->fetchColumn();
            if ($roh === false) {
                throw new EingabeFehler(Auth::DOWNLOAD_FEHLER); // inzwischen gestoppt oder gelöscht
            }
            $liste = json_decode((string)$roh, true);
            $liste = is_array($liste) ? $liste : [];
            $liste[] = date('Y-m-d H:i:s', $jetzt);
            $this->pdo->prepare('UPDATE kbs_kuendigungen SET downloads = ? WHERE id = ?')->execute([json_encode($liste), $k['id']]);
            return count($liste) === 1;
        });
        return [$k, $laenge, $erster];
    }

    /** Kündigung zum Link-Schlüssel, wenn der Link gilt (beendet, Export vorhanden, zugestellt, nicht abgelaufen), sonst null. */
    private function gueltigerLink(string $schluessel, int $jetzt): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $schluessel) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT id FROM kbs_kuendigungen WHERE link_hash = ? AND offen = 1 AND status = 'beendet'
            AND export_datei IS NOT NULL AND export_sha256 IS NOT NULL AND link_gesendet_am IS NOT NULL AND link_bis >= ?");
        $stmt->execute([hash('sha256', $schluessel), date('Y-m-d H:i:s', $jetzt)]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : $this->nachId((int)$id);
    }

    /** Adresse der Download-Seite mit dem Schlüssel; ohne $basisUrl über absoluteUrl() (OEFFENTLICHE_URL). */
    private static function linkUrl(string $token, ?string $basisUrl): string
    {
        return $basisUrl !== null ? rtrim($basisUrl, '/') . '/export-abholen.php?t=' . $token : absoluteUrl('export-abholen.php', ['t' => $token]);
    }

    /**
     * Schickt $mail(Kündigung mit admin_name des Empfängers) an alle aktiven Administratoren der Organisation.
     * Gescheiterte Empfänger werden protokolliert. @return list<string> Adressen, an die der Versand klappte
     */
    private function anAdministratoren(array $k, string $anlass, callable $mail): array
    {
        $stmt = $this->pdo->prepare("SELECT name, email FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id");
        $stmt->execute([$k['organisation_id']]);
        $ok = [];
        foreach ($stmt->fetchAll() as $a) {
            try {
                Mail::senden((string)$a['email'], (string)$a['name'], $mail(array_merge($k, ['admin_name' => (string)$a['name']])));
                $ok[] = (string)$a['email'];
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Kündigung ' . $k['id'] . ': ' . $anlass . ' an ' . $a['email'] . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
        return $ok;
    }

    /**
     * Name der Datenbank-Sperre (GET_LOCK), unter der eine Kündigung bearbeitet wird. GET_LOCK gilt für den ganzen
     * Datenbankserver, deshalb steht die Datenbank im Namen (höchstens 64 Zeichen, sonst ihr Hash).
     */
    public static function sperrName(PDO $pdo, int $id): string
    {
        $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $name = 'kbs_kuendigung_' . $id . '@' . $db;
        return strlen($name) <= 64 ? $name : 'kbs_kuendigung_' . $id . '@' . substr(hash('sha256', $db), 0, 32);
    }

    /**
     * Läuft unter der Sperre der Kündigung (unterSperre). $exporte = false: Sperre („beendet“) und Link-Mails für
     * vorhandene Exporte (auch eine noch nicht zugestellte Verlängerung); true: fehlender Export samt erster Link-Mail
     * und Nachricht an den Betreiber. Steht noch der Vermerk EXPORT_BEGONNEN, brach ein früherer Lauf mitten im Export
     * ab: Das wird vermerkt und dem Betreiber gemeldet, an diesem Tag gibt es keinen neuen Versuch (exportAbgebrochen()),
     * am nächsten Tag wieder.
     */
    private function vertragsendeVerarbeiten(int $id, int $jetzt, ?string $basisUrl, array &$ergebnis, bool $exporte): void
    {
        // Erst unter der Sperre lesen: ein Lauf direkt davor kann schon alles erledigt haben.
        $k = $this->nachId($id);
        if ($k === null || (int)$k['offen'] !== 1 || $k['vertragsende'] >= date('Y-m-d', $jetzt)) {
            return;
        }
        if ($k['status'] === 'gekuendigt') {
            if (!$this->beenden($k, $jetzt)) {
                return; // inzwischen zurückgenommen
            }
            $k = $this->nachId($id);
        }
        if ($k['status'] !== 'beendet') {
            return;
        }
        $neu = false;
        if ($k['export_datei'] === null) {
            if (!$exporte) {
                return;
            }
            if (str_starts_with((string)$k['export_fehler'], self::EXPORT_BEGONNEN)) {
                $this->exportAbgebrochen($k, $jetzt);
                $ergebnis['fehler']++;
                return;
            }
            if (str_contains((string)$k['export_fehler'], self::EXPORT_ABGEBROCHEN . date('d.m.Y', $jetzt))) {
                return; // heute schon als abgebrochen gemeldet: erst morgen wieder versuchen
            }
            if (!$this->exportieren($k, $jetzt)) {
                $ergebnis['fehler']++;
                return;
            }
            $ergebnis['exporte']++;
            $neu = true;
            $k = $this->nachId($id);
        } elseif ($exporte) {
            return;
        }
        if ($k['link_gesendet_am'] === null || $k['link_verlaengert_am'] !== null) {
            $zustellung = $this->linkSenden($k, $jetzt, $basisUrl);
            if ($zustellung['fehler']) {
                $ergebnis['fehler']++;
            }
            if ($neu) {
                $this->betreiberMail($k, 'export', fn() => KuendigungMail::exportFertig($this->nachId($id), $zustellung['text']));
            }
        }
    }

    /** Setzt Kündigung und Organisation auf „beendet“ – nur, wenn die Kündigung noch „gekuendigt“ und offen ist. */
    private function beenden(array $k, int $jetzt): bool
    {
        return $this->inTransaktion(function () use ($k, $jetzt): bool {
            $org = $this->orgSperren((int)$k['organisation_id']); // dieselbe Sperre wie die Rücknahme
            $stmt = $this->pdo->prepare("UPDATE kbs_kuendigungen SET status = 'beendet' WHERE id = ? AND status = 'gekuendigt' AND offen = 1 AND vertragsende < ?");
            $stmt->execute([$k['id'], date('Y-m-d', $jetzt)]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            // Merken, ob gesperrt war: „Löschung stoppen“ stellt diesen Zustand wieder her
            $this->pdo->prepare('UPDATE kbs_kuendigungen SET vorher_gesperrt = ? WHERE id = ?')
                ->execute([$org['freigabe_status'] === 'gesperrt' ? 1 : 0, $k['id']]);
            $this->pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'beendet' WHERE id = ?")->execute([$k['organisation_id']]);
            return true;
        });
    }

    /**
     * Ein früherer Lauf brach mitten im Export ab (Vermerk EXPORT_BEGONNEN steht noch): als gescheitert vermerken (mit
     * EXPORT_ABGEBROCHEN und dem heutigen Tag) und dem Betreiber einmal melden.
     */
    private function exportAbgebrochen(array $k, int $jetzt): void
    {
        $begonnen = substr((string)$k['export_fehler'], strlen(self::EXPORT_BEGONNEN));
        $grund = 'Der Export wurde am ' . $begonnen . ' begonnen, aber nie abgeschlossen – der Lauf brach dabei ab, vermutlich am Speicher- oder '
            . 'Zeitlimit von PHP (memory_limit, max_execution_time) oder an einer getrennten Datenbankverbindung (wait_timeout). Bitte die Grenzen '
            . 'prüfen. Heute gibt es keinen neuen Versuch; der Lauf am nächsten Tag versucht den Export erneut.';
        $text = 'Export gescheitert am ' . $begonnen . ' (' . self::EXPORT_ABGEBROCHEN . date('d.m.Y', $jetzt) . '): Lauf abgebrochen, vermutlich Speicher- oder Zeitlimit.';
        KundeWerden::protokoll('Kündigung ' . $k['id'] . ' (Organisation ' . $k['kennung'] . '): ' . $text);
        $this->pdo->prepare('UPDATE kbs_kuendigungen SET export_fehler = ? WHERE id = ? AND offen = 1 AND export_datei IS NULL')->execute([$text, $k['id']]);
        $this->betreiberMail($k, 'export_fehler', fn() => KuendigungMail::exportGescheitert($this->nachId((int)$k['id']) ?? $k, $grund));
    }

    /**
     * Erzeugt, prüft und legt den Export ab und setzt den Link. Vorher steht EXPORT_BEGONNEN in export_fehler (bricht der
     * Lauf ab, erkennt das der nächste); ein gelungener Export ersetzt den Vermerk. false = gescheitert (vermerkt,
     * Betreiber informiert).
     */
    private function exportieren(array $k, int $jetzt): bool
    {
        $temp = null;
        $abgelegt = null;
        try {
            $this->pdo->prepare('UPDATE kbs_kuendigungen SET export_fehler = ? WHERE id = ? AND offen = 1 AND export_datei IS NULL')
                ->execute([self::EXPORT_BEGONNEN . date('d.m.Y, H:i', $jetzt) . ' Uhr', $k['id']]);
            $ordner = ExportAblage::ordner();
            $temp = $ordner . '/' . bin2hex(random_bytes(16)) . '.zip.teil';
            self::offenesZipMerken($temp);
            $uebersicht = (new OrgExport($this->pdo, (int)$k['organisation_id'], OrgExport::NIEMAND))->zipSchreiben($temp);
            self::zipPruefen($temp, $uebersicht);
            $sha = hash_file('sha256', $temp);
            $abgelegt = ExportAblage::ablegen($temp);
            if (!hash_equals((string)$sha, $abgelegt['sha256']) || !ExportAblage::pruefen($abgelegt['datei'], $abgelegt['sha256'])) {
                throw new RuntimeException('Die abgelegte Exportdatei stimmt nicht mit dem geprüften ZIP überein.');
            }
            $token = bin2hex(random_bytes(32));
            $fehlend = $uebersicht['fehlend'] === [] ? null : 'Fehlende Dateien: ' . implode('; ', $uebersicht['fehlend']);
            $stmt = $this->pdo->prepare("UPDATE kbs_kuendigungen SET export_am = ?, export_datei = ?, export_sha256 = ?, export_fehler = ?,
                link_hash = ?, link_schluessel = ?, link_bis = ?, link_gesendet_am = NULL, link_verlaengert_am = NULL
                WHERE id = ? AND offen = 1 AND status = 'beendet' AND export_datei IS NULL");
            $stmt->execute([date('Y-m-d H:i:s', $jetzt), $abgelegt['datei'], $abgelegt['sha256'], $fehlend, hash('sha256', $token),
                Krypto::verschluesseln($token), date('Y-m-d H:i:s', $jetzt + self::LINK_TAGE * 86400), $k['id']]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Die Kündigung wurde während des Exports geändert.');
            }
            return true;
        } catch (Throwable $ex) {
            try {
                ExportAblage::entfernen($abgelegt['datei'] ?? null);
            } catch (Throwable $ex2) {
                KundeWerden::protokoll('Kündigung ' . $k['id'] . ': Exportdatei nicht entfernt: ' . $ex2->getMessage());
            }
            $text = 'Export gescheitert am ' . date('d.m.Y, H:i', $jetzt) . ' Uhr: ' . $ex->getMessage();
            KundeWerden::protokoll('Kündigung ' . $k['id'] . ' (Organisation ' . $k['kennung'] . '): ' . $text);
            $this->pdo->prepare('UPDATE kbs_kuendigungen SET export_fehler = ? WHERE id = ? AND offen = 1 AND export_datei IS NULL')->execute([$text, $k['id']]);
            $this->betreiberMail($k, 'export_fehler', fn() => KuendigungMail::exportGescheitert($this->nachId((int)$k['id']) ?? $k, $ex->getMessage()));
            return false;
        } finally {
            if ($temp !== null && is_file($temp)) {
                @unlink($temp);
            }
            self::$offenesZip = null;
        }
    }

    /**
     * Prüft das unverschlüsselte ZIP gegen die Übersicht aus OrgExport::zipSchreiben(): lesbar (Verzeichnis, Köpfe,
     * Prüfsummen, Größen; ZipSchreiber::eintraege) und genau die vorgesehenen Einträge – je Tabelle SQL und CSV, alle
     * Rechnungs-PDFs, alle Dateien und LIESMICH.txt. @throws RuntimeException
     */
    private static function zipPruefen(string $pfad, array $uebersicht): void
    {
        $erwartet = ['LIESMICH.txt'];
        foreach (array_keys($uebersicht['tabellen']) as $i => $tabelle) {
            $nr = sprintf('%02d_%s', $i + 1, $tabelle);
            array_push($erwartet, "sql/$nr.sql", "csv/$nr.csv");
        }
        $erwartet = array_merge($erwartet, $uebersicht['rechnungen'], $uebersicht['dateien']);
        $vorhanden = ZipSchreiber::eintraege($pfad);
        sort($erwartet);
        sort($vorhanden);
        if ($uebersicht['tabellen'] === [] || $vorhanden !== $erwartet) {
            $fehlt = array_diff($erwartet, $vorhanden);
            throw new RuntimeException('Das ZIP enthält nicht die vorgesehenen Einträge' . ($fehlt !== [] ? ' (es fehlt u. a. ' . reset($fehlt) . ')' : '') . '.');
        }
    }

    /**
     * Schickt den Download-Link an alle aktiven Administratoren. Gilt als zugestellt, sobald mindestens einer ihn
     * bekommen hat (sonst bekämen die anderen ihn bei jeder Wiederholung erneut). Der Link gilt ab dieser ersten
     * Zustellung LINK_TAGE Tage (link_bis wird neu gesetzt, die Mail nennt dieses Datum) – auch wenn sie erst ein
     * späterer Lauf schafft. Genauso bei einer Verlängerung (link_verlaengert_am gesetzt): Bis zur Zustellung bleiben
     * link_gesendet_am und link_bis unverändert, der bisherige Link gilt also weiter; erst die Zustellung setzt den neuen
     * Ablauf und leert link_verlaengert_am. Gibt für die Betreiber-Mail einen Satz zur Zustellung zurück und ob es ein Problem gab.
     * @return array{text:string,fehler:bool}
     */
    private function linkSenden(array $k, int $jetzt, ?string $basisUrl): array
    {
        $url = self::linkUrl((string)$k['link_schluessel'], $basisUrl);
        $k['link_bis'] = date('Y-m-d H:i:s', $jetzt + self::LINK_TAGE * 86400);
        $stmt = $this->pdo->prepare("SELECT name, email FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id");
        $stmt->execute([$k['organisation_id']]);
        $admins = $stmt->fetchAll();
        if ($admins === []) {
            KundeWerden::protokoll('Kündigung ' . $k['id'] . ' (Organisation ' . $k['kennung'] . '): kein aktiver Administrator, Download-Link nicht verschickt.');
            return ['text' => 'Der Download-Link wurde nicht zugestellt: Bei der Organisation ist kein aktiver Administrator mehr vorhanden, '
                . 'und nur aktive Administratoren können die Daten herunterladen. In der Plattform-Verwaltung lässt sich kein Administrator '
                . 'aktivieren; bitte die Organisation direkt kontaktieren. Möglich sind dort „Löschung stoppen“ (Anmeldung wieder frei, '
                . 'ein Administrator kann dann reaktiviert werden und neu kündigen) oder nach Ablauf der Frist „Endgültig löschen“ mit der '
                . 'ausdrücklichen Bestätigung, dass der Link nie zugestellt wurde. Der tägliche Lauf versucht den Versand weiter.', 'fehler' => true];
        }
        $ok = [];
        $gescheitert = [];
        foreach ($admins as $a) {
            try {
                Mail::senden((string)$a['email'], (string)$a['name'], KuendigungMail::link(array_merge($k, ['admin_name' => (string)$a['name']]), $url));
                $ok[] = (string)$a['email'];
            } catch (Throwable $ex) {
                $gescheitert[] = (string)$a['email'];
                KundeWerden::protokoll('Kündigung ' . $k['id'] . ': Download-Link an ' . $a['email'] . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
        if ($ok === []) {
            return ['text' => 'Der Download-Link wurde nicht zugestellt (Versand an ' . implode(', ', $gescheitert)
                . ' gescheitert, siehe Fehlerprotokoll). Der nächste Lauf versucht es erneut.', 'fehler' => true];
        }
        $this->pdo->prepare('UPDATE kbs_kuendigungen SET link_gesendet_am = ?, link_bis = ?, link_erinnert_am = NULL, link_verlaengert_am = NULL
            WHERE id = ? AND (link_gesendet_am IS NULL OR link_verlaengert_am IS NOT NULL)')
            ->execute([date('Y-m-d H:i:s', $jetzt), $k['link_bis'], $k['id']]);
        return ['text' => 'Der Download-Link ging an ' . implode(', ', $ok) . '.'
            . ($gescheitert !== [] ? ' Nicht zugestellt an ' . implode(', ', $gescheitert) . ' (siehe Fehlerprotokoll).' : ''), 'fehler' => $gescheitert !== []];
    }

    private function betreiberMail(array $k, string $anlass, callable $mail): void
    {
        try {
            Mail::senden(Freigabe::empfaenger(), '', $mail());
        } catch (Throwable $ex) {
            KundeWerden::protokoll('Nachricht an den Betreiber zur Kündigung (' . $anlass . ') von Organisation ' . $k['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
        }
    }

    /**
     * Entfernt Teildateien der Ablage – Reste abgebrochener Läufe: unverschlüsselte ZIPs (*.zip.teil) nach zwei Stunden
     * (länger als das Zeitlimit des Laufs, bin/kuendigungen.php), verschlüsselte (*.bin.teil) nach einem Tag.
     */
    private static function teildateienEntfernen(int $jetzt): int
    {
        $n = 0;
        foreach (glob(ExportAblage::basis() . '/*.teil') ?: [] as $datei) {
            $zeit = @filemtime($datei);
            $frist = str_ends_with($datei, '.zip.teil') ? 7200 : 86400;
            if ($zeit !== false && $zeit < $jetzt - $frist && @unlink($datei)) {
                $n++;
            }
        }
        return $n;
    }

    /** Unverschlüsseltes ZIP, das gerade entsteht – wird auch bei einem fatalen Abbruch (Zeitlimit, Speicher) gelöscht. */
    private static ?string $offenesZip = null;

    private static function offenesZipMerken(string $pfad): void
    {
        static $angemeldet = false;
        if (!$angemeldet) {
            $angemeldet = true;
            register_shutdown_function(static function (): void {
                if (self::$offenesZip !== null && is_file(self::$offenesZip)) {
                    @unlink(self::$offenesZip);
                }
            });
        }
        self::$offenesZip = $pfad;
    }

    // ---------------------------------------------------------------- Löschung (Plattform-Verwaltung)

    /** Erster Tag, an dem gelöscht werden darf: Vertragsende + LOESCH_TAGE („JJJJ-MM-TT“). */
    public static function loeschAb(array $k): string
    {
        return self::tag((string)$k['vertragsende'])->modify('+' . self::LOESCH_TAGE . ' days')->format('Y-m-d');
    }

    /**
     * Warum sich der Vorgang $k (Zeile wie nachId()) jetzt nicht löschen lässt; null = löschbar. Löschbar ist nur eine
     * laufende Kündigung im Status „beendet“ mit geprüftem Export (export_datei gesetzt), frühestens LOESCH_TAGE Tage
     * nach dem Vertragsende und erst nach Ablauf des (auch verlängerten) Links. Zusätzliche Bestätigungen: bestaetigungen().
     */
    public static function loeschbar(array $k, ?int $jetzt = null): ?string
    {
        $jetzt ??= time();
        if ((int)($k['offen'] ?? 0) !== 1) {
            return 'Der Vorgang ist abgeschlossen.';
        }
        if ($k['status'] !== 'beendet') {
            return 'Der Vertrag läuft noch bis ' . self::datumText((string)$k['vertragsende']) . '; gelöscht werden kann erst nach dem Export.';
        }
        if ($k['export_datei'] === null) {
            return 'Es liegt kein geprüfter Export vor' . (str_starts_with((string)$k['export_fehler'], 'Export gescheitert') ? ' (' . $k['export_fehler'] . ')' : '')
                . ' – ohne Export wird nicht gelöscht. Der tägliche Lauf versucht den Export erneut.';
        }
        $ab = self::loeschAb($k);
        if (date('Y-m-d', $jetzt) < $ab) {
            return 'Gelöscht werden kann frühestens am ' . self::datumText($ab) . ' (' . self::LOESCH_TAGE . ' Tage nach dem Vertragsende).';
        }
        if (($k['link_verlaengert_am'] ?? null) !== null) {
            // Wie ein zugestellter verlängerter Link: frühestens LINK_TAGE Tage nach dem Verlängern
            $bis = (int)strtotime((string)$k['link_verlaengert_am']) + self::LINK_TAGE * 86400;
            if ($bis >= $jetzt) {
                return 'Die Verlängerung des Download-Links ist noch nicht zugestellt (der tägliche Lauf versucht es weiter); gelöscht werden kann '
                    . 'frühestens am ' . date('d.m.Y', $bis) . '.';
            }
            return null;
        }
        if ($k['link_bis'] === null || strtotime((string)$k['link_bis']) >= $jetzt) {
            return 'Der Download-Link gilt noch bis ' . ($k['link_bis'] === null ? '–' : date('d.m.Y, H:i', strtotime((string)$k['link_bis'])) . ' Uhr')
                . ($k['link_gesendet_am'] === null ? ' (Zustellung läuft noch)' : '') . '; erst danach kann gelöscht werden.';
        }
        return null;
    }

    /**
     * Ausdrückliche Bestätigungen, die das Löschen dieses Vorgangs zusätzlich verlangt: Schlüssel => Text.
     *   fehlende_dateien  der Export ist unvollständig (export_fehler beginnt mit FEHLENDE_DATEIEN)
     *   nicht_zugestellt  der Download-Link wurde nie zugestellt (link_gesendet_am leer) bzw. die Verlängerung nicht
     *                     (link_verlaengert_am gesetzt)
     */
    public static function bestaetigungen(array $k): array
    {
        $aus = [];
        if (str_starts_with((string)$k['export_fehler'], self::FEHLENDE_DATEIEN)) {
            $aus['fehlende_dateien'] = 'Im Export fehlen diese Dateien: ' . substr((string)$k['export_fehler'], strlen(self::FEHLENDE_DATEIEN))
                . '. Trotzdem löschen.';
        }
        if ($k['link_gesendet_am'] === null) {
            $aus['nicht_zugestellt'] = 'Der Download-Link wurde dem Kunden nie zugestellt; er hat seine Daten nicht bekommen. Trotzdem löschen.';
        } elseif (($k['link_verlaengert_am'] ?? null) !== null) {
            $aus['nicht_zugestellt'] = 'Die Verlängerung des Download-Links wurde dem Kunden nie zugestellt. Trotzdem löschen.';
        }
        return $aus;
    }

    /**
     * Anstehende Löschungen: alle laufenden Kündigungen im Status „beendet“, nach Vertragsende. Je Zeile zusätzlich
     * 'grund' (loeschbar()), 'ueberfaellig' (löschbar, also seit Fälligkeit nicht gelöscht), 'loesch_ab' und 'bestaetigungen'.
     */
    public function anstehende(?int $jetzt = null): array
    {
        $jetzt ??= time();
        $aus = [];
        foreach ($this->pdo->query("SELECT id FROM kbs_kuendigungen WHERE offen = 1 AND status = 'beendet' ORDER BY vertragsende, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $k = $this->nachId((int)$id);
            $k['grund'] = self::loeschbar($k, $jetzt);
            $k['ueberfaellig'] = $k['grund'] === null;
            $k['loesch_ab'] = self::loeschAb($k);
            $k['bestaetigungen'] = self::bestaetigungen($k);
            $aus[] = $k;
        }
        return $aus;
    }

    /**
     * „Endgültig löschen“ (Plattform-Verwaltung): löscht die Organisation mit allen Daten und Dateien und das ZIP und
     * schließt den Protokolleintrag ab (Status „geloescht“, Freigabe und Löschung mit Zeitpunkt). Verlangt, dass der
     * Vorgang löschbar ist (loeschbar()), die eingetippte Organisations-ID ($kennung) und für jede Bestätigung aus
     * bestaetigungen() ihren Schlüssel in $bestaetigt. Vorher wird die abgelegte Datei gegen export_sha256 geprüft.
     *
     * Läuft unter der Sperre der Kündigung (kein gleichzeitiger Lauf, Download, Doppelklick oder Stopp). Reihenfolge:
     * Organisation löschen (Plattform::loeschen) – scheitert das, bleiben Kündigung und ZIP unverändert und der Fehler
     * wird weitergereicht; danach Eintrag abschließen und ZIP entfernen (scheitert das, holt es ein erneuter Aufruf
     * nach, auch wenn die Organisation schon weg ist); nur wenn der Eintrag danach „geloescht“ ist, die Bestätigungen an die aktiven
     * Administratoren (sonst den gespeicherten) und an den Betreiber. Mailfehler ändern nichts mehr. @throws EingabeFehler
     */
    public function loeschen(int $id, string $kennung, ?int $jetzt = null, array $bestaetigt = []): void
    {
        $jetzt ??= time();
        [$k, $empfaenger] = $this->sperren($id, function () use ($id, $kennung, $jetzt, $bestaetigt): array {
            $k = $this->nachId($id) ?? throw new EingabeFehler('Diese Kündigung gibt es nicht (mehr).');
            if ($k['status'] === 'geloescht') {
                throw new EingabeFehler('Die Organisation „' . $k['org_name'] . '“ ist bereits gelöscht.');
            }
            $grund = self::loeschbar($k, $jetzt);
            if ($grund !== null) {
                throw new EingabeFehler($grund);
            }
            $eingabe = Organisationen::kennungNormalisieren($kennung);
            if ($eingabe === '' || $eingabe !== (string)$k['kennung']) {
                throw new EingabeFehler('Die eingegebene Organisations-ID stimmt nicht – es wurde nichts gelöscht.');
            }
            foreach (self::bestaetigungen($k) as $schluessel => $text) {
                if (!in_array($schluessel, $bestaetigt, true)) {
                    throw new EingabeFehler('Bitte ausdrücklich bestätigen: ' . $text);
                }
            }
            if (!ExportAblage::pruefen((string)$k['export_datei'], (string)$k['export_sha256'])) {
                KundeWerden::protokoll('Kündigung ' . $id . ' (Organisation ' . $k['kennung'] . '): Exportdatei vor der Löschung beschädigt oder fehlend, nichts gelöscht.');
                throw new EingabeFehler('Die abgelegte Exportdatei ist beschädigt oder fehlt (Prüfsumme stimmt nicht) – es wurde nichts gelöscht. '
                    . 'Details in daten/fehler.log.');
            }
            $stmt = $this->pdo->prepare("SELECT name, email FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id");
            $stmt->execute([$k['organisation_id']]);
            $empfaenger = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($empfaenger === [] && $k['admin_email'] !== '') {
                $empfaenger = [['name' => $k['admin_name'], 'email' => $k['admin_email']]];
            }
            // Gibt es die Organisation schon nicht mehr (ein früherer Versuch scheiterte nach dem Löschen der Daten),
            // schließt Plattform::loeschen nur noch den Eintrag ab.
            (new Plattform($this->pdo))->loeschen((int)$k['organisation_id'], $jetzt);
            $k = $this->nachId($id);
            if ($k === null || $k['status'] !== 'geloescht') {
                throw new RuntimeException('Die Daten der Organisation sind gelöscht, der Eintrag im Löschprotokoll ist aber nicht abgeschlossen.');
            }
            return [$k, $empfaenger];
        });
        foreach ($empfaenger as $a) {
            try {
                Mail::senden((string)$a['email'], (string)$a['name'], KuendigungMail::geloescht(array_merge($k, ['admin_name' => (string)$a['name']])));
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Kündigung ' . $id . ': Löschbestätigung an ' . $a['email'] . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
        if ($empfaenger === []) {
            KundeWerden::protokoll('Kündigung ' . $id . ' (Organisation ' . $k['kennung'] . '): kein Administrator bekannt, keine Löschbestätigung an den Kunden.');
        }
        $this->betreiberMail($k, 'geloescht', fn() => KuendigungMail::geloeschtBetreiber($k, $empfaenger === []));
    }

    /**
     * Schließt nach dem Löschen der Organisation die laufende Kündigung ab (Plattform::loeschen, auch über den alten
     * Löschknopf): Status „geloescht“, freigegeben_am und geloescht_am = jetzt, Link vernichtet, danach das ZIP entfernt
     * (scheitert das, holt es der Lauf nach). Nur aufrufen, wenn die Organisation schon gelöscht ist.
     */
    public function abschliessen(int $orgId, ?int $jetzt = null): void
    {
        $jetzt ??= time();
        $k = $this->laufende($orgId);
        if ($k === null) {
            return;
        }
        $zeit = date('Y-m-d H:i:s', $jetzt);
        $this->pdo->prepare("UPDATE kbs_kuendigungen SET status = 'geloescht', offen = NULL, freigegeben_am = ?, geloescht_am = ?,
            link_hash = NULL, link_schluessel = NULL WHERE id = ? AND offen = 1")->execute([$zeit, $zeit, $k['id']]);
        $this->exportEntfernen((int)$k['id']);
    }

    /**
     * Verlängert den Download-Link (Plattform-Verwaltung) und schickt ihn erneut an alle aktiven Administratoren –
     * derselbe Link. Er gilt LINK_TAGE Tage ab der Zustellung. Scheitert sie, bleibt link_verlaengert_am gesetzt, der
     * bisherige Link gilt unverändert weiter (link_bis, link_gesendet_am bleiben), und der tägliche Lauf versucht die
     * Zustellung erneut. Die Erinnerung an den Betreiber beginnt von vorn, die vor Linkablauf mit der Zustellung.
     * Gibt den Satz zur Zustellung zurück.
     * @throws EingabeFehler
     */
    public function verlaengern(int $id, ?int $jetzt = null, ?string $basisUrl = null): string
    {
        $jetzt ??= time();
        return $this->sperren($id, function () use ($id, $jetzt, $basisUrl): string {
            $k = $this->nachId($id);
            if ($k === null || (int)$k['offen'] !== 1 || $k['status'] !== 'beendet' || $k['export_datei'] === null || $k['link_hash'] === null) {
                throw new EingabeFehler('Verlängern lässt sich nur der Download-Link einer beendeten Organisation mit vorliegendem Export.');
            }
            $this->pdo->prepare("UPDATE kbs_kuendigungen SET link_verlaengert_am = ?, loeschung_erinnert_am = NULL
                WHERE id = ? AND offen = 1 AND status = 'beendet'")->execute([date('Y-m-d H:i:s', $jetzt), $id]);
            $zustellung = $this->linkSenden($this->nachId($id), $jetzt, $basisUrl);
            $k = $this->nachId($id);
            if ($k['link_verlaengert_am'] !== null) {
                $alt = $k['link_gesendet_am'] !== null && $k['link_bis'] !== null && strtotime((string)$k['link_bis']) >= $jetzt;
                return $zustellung['text'] . ($alt
                    ? ' Bis zur Zustellung gilt der bisherige Link weiter (bis ' . date('d.m.Y, H:i', strtotime((string)$k['link_bis'])) . ' Uhr).'
                    : ' Der bisherige Link ist bereits abgelaufen.');
            }
            return $zustellung['text'];
        });
    }

    /**
     * „Löschung stoppen“ (Plattform-Verwaltung, nach dem Vertragsende): Organisation wieder „freigegeben“ bzw.
     * „gesperrt“, wenn sie beim Vertragsende gesperrt war (vorher_gesperrt), Kündigung „zurueckgenommen“ (abgeschlossen), Link und Export vernichtet. Danach die Rücknahme-Mail an
     * den Administrator und die Nachricht an den Betreiber. Vor dem Vertragsende gilt zuruecknehmen(). Gibt wie
     * zuruecknehmen() die Warnung zu einer schon erstellten Gutschrift zurück (sonst ''). @throws EingabeFehler
     */
    public function stoppen(int $id, ?int $jetzt = null): string
    {
        $jetzt ??= time();
        $k = $this->sperren($id, function () use ($id, $jetzt): array {
            $k = $this->nachId($id);
            if ($k === null || (int)$k['offen'] !== 1 || $k['status'] !== 'beendet') {
                throw new EingabeFehler('Stoppen lässt sich nur die anstehende Löschung einer beendeten Organisation; vor dem Vertragsende „Kündigung zurücknehmen“.');
            }
            $this->inTransaktion(function () use ($k, $jetzt): void {
                $this->orgSperren((int)$k['organisation_id']);
                $stmt = $this->pdo->prepare("UPDATE kbs_kuendigungen SET status = 'zurueckgenommen', offen = NULL, zurueckgenommen_am = ?, pause_bis = ?,
                    link_hash = NULL, link_schluessel = NULL WHERE id = ? AND offen = 1 AND status = 'beendet'");
                $stmt->execute([date('Y-m-d H:i:s', $jetzt), date('Y-m-d', $jetzt), $k['id']]);
                if ($stmt->rowCount() !== 1) {
                    throw new EingabeFehler('Die Kündigung wurde inzwischen geändert.');
                }
                $this->offeneGutschriftenEntfernen((int)$k['organisation_id']);
                $this->pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = ? WHERE id = ? AND freigabe_status = 'beendet'")
                    ->execute([(int)$k['vorher_gesperrt'] === 1 ? 'gesperrt' : 'freigegeben', $k['organisation_id']]);
            });
            $this->exportEntfernen($id);
            return $this->nachId($id);
        });
        $hinweis = $this->gutschriftHinweis($k);
        $this->melden($k, 'gestoppt', fn() => KuendigungMail::ruecknahme($k, (int)$k['vorher_gesperrt'] === 1), $hinweis);
        return $hinweis;
    }

    /**
     * Rücknahme bzw. Stoppen (in deren Transaktion): geplante Gutschrift-Zeilen der Plattform-Abrechnung ohne gestellte
     * Gutschrift löschen, damit sie nicht mehr erstellt und verschickt werden. Gelöscht statt „entfaellt“, damit eine
     * spätere Kündigung ihre Gutschrift wieder bekommt (eindeutiger Schlüssel). Gestellte bleiben (Warnung).
     */
    private function offeneGutschriftenEntfernen(int $orgId): void
    {
        $this->pdo->prepare("DELETE FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ? AND art = 'gutschrift' AND rechnung_id IS NULL")->execute([$orgId]);
    }

    /** Warnung zu einer Gutschrift, die zu dieser Kündigung schon erstellt wurde (''; wirft nie, ein Fehler wird protokolliert). */
    private function gutschriftHinweis(array $k): string
    {
        try {
            return PlattformAbrechnung::gutschriftHinweis($this->pdo, (int)$k['organisation_id'], (string)$k['vertragsende'], (int)$k['id']);
        } catch (Throwable $ex) {
            KundeWerden::protokoll('Kündigung der Organisation ' . $k['kennung'] . ': Prüfung auf Gutschriften gescheitert: ' . $ex->getMessage());
            return '';
        }
    }

    /** Löschprotokoll: alle Kündigungen (laufende und abgeschlossene), neueste zuerst, Personenangaben entschlüsselt. */
    public function protokoll(): array
    {
        $aus = [];
        foreach ($this->pdo->query('SELECT id FROM kbs_kuendigungen ORDER BY gekuendigt_am DESC, id DESC')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $aus[] = $this->nachId((int)$id);
        }
        return $aus;
    }

    /** Die laufende Kündigung der Organisation (offen = 1: gekündigt oder beendet, noch nicht gelöscht) oder null. */
    public function laufende(int $orgId): ?array
    {
        return $this->zeile('SELECT * FROM kbs_kuendigungen WHERE organisation_id = ? AND offen = 1', $orgId);
    }

    /** Kündigung bzw. Eintrag im Löschprotokoll mit entschlüsselten Personenangaben oder null. */
    public function nachId(int $id): ?array
    {
        return $this->zeile('SELECT * FROM kbs_kuendigungen WHERE id = ?', $id);
    }

    /**
     * Sperrt die Zeile der Organisation bis zum Ende der laufenden Transaktion und gibt sie zurück. Alles, was die
     * Kündigung oder die gebuchten Pakete ändert, geht hier durch – so kommen sich zwei Vorgänge nicht in die Quere.
     */
    public function orgSperren(int $orgId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_organisationen WHERE id = ? FOR UPDATE');
        $stmt->execute([$orgId]);
        return $stmt->fetch() ?: throw new EingabeFehler('Die Organisation existiert nicht mehr.');
    }

    private function zeile(string $sql, int $wert): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$wert]);
        $k = $stmt->fetch();
        if (!$k) {
            return null;
        }
        foreach (self::VERSCHLUESSELT as $spalte) {
            if ($k[$spalte] !== null) {
                $wert = (string)$k[$spalte];
                // Nicht verschlüsselt (ältere Zeile): Klartext; verschlüsselt, aber nicht lesbar: leer
                $k[$spalte] = str_starts_with($wert, 'v1:') ? (string)Krypto::entschluesseln($wert) : $wert;
            }
        }
        return $k;
    }

    /** Aktiver Administrator der Organisation, dessen Passwort stimmt (maßgeblich ist die Datenbank, nicht $benutzer). */
    private function administrator(int $orgId, array $benutzer, string $passwort, string $wozu): array
    {
        $stmt = $this->pdo->prepare("SELECT id, name, email, passwort_hash FROM kbs_benutzer WHERE id = ? AND org_id = ? AND rolle = 'admin' AND aktiv = 1");
        $stmt->execute([(int)($benutzer['id'] ?? 0), $orgId]);
        $admin = $stmt->fetch() ?: throw new EingabeFehler('Nur ein Administrator der Organisation kann ' . $wozu . '.');
        if (!password_verify($passwort, (string)$admin['passwort_hash'])) {
            throw new EingabeFehler('Das Passwort ist falsch.');
        }
        unset($admin['passwort_hash']);
        return $admin;
    }

    private function anlegen(int $orgId, string $durch, ?array $admin, string $eingang, ?string $ende, string $begruendung, int $jetzt,
        ?string $vergangenBestaetigt = null): array
    {
        $gesperrt = false;
        $id = $this->inTransaktion(function () use ($orgId, $durch, $admin, $eingang, $ende, $begruendung, $jetzt, $vergangenBestaetigt, &$gesperrt): int {
            $org = $this->orgSperren($orgId);
            $gesperrt = $org['freigabe_status'] === 'gesperrt';
            $grund = $this->moeglich($org, $durch === 'betreiber');
            if ($grund !== null) {
                throw new EingabeFehler($grund);
            }
            $kosten = KundeWerden::aktuelleKosten($this->pdo, $org);
            $berechnet = self::vertragsende($kosten['zahlungsweise'], $eingang, self::laufzeitBeginn($org));
            $vertragsende = (string)$ende !== '' ? (string)$ende : $berechnet;
            $notiz = null;
            if ($vertragsende !== $berechnet) {
                self::tag($vertragsende);
                if ($vertragsende < $eingang) {
                    throw new EingabeFehler('Das Vertragsende darf nicht vor dem Eingang der Kündigung liegen.');
                }
                $notiz = trim($begruendung);
                if ($notiz === '') {
                    throw new EingabeFehler('Bitte eine Begründung angeben, warum das Vertragsende vom berechneten ('
                        . self::datumText($berechnet) . ') abweicht.');
                }
                if (mb_strlen($notiz) > self::BEGRUENDUNG_MAX) {
                    throw new EingabeFehler('Die Begründung darf höchstens ' . self::BEGRUENDUNG_MAX . ' Zeichen lang sein.');
                }
            }
            if ($vertragsende < date('Y-m-d', $jetzt) && $vergangenBestaetigt !== $vertragsende) {
                throw new EingabeFehler(self::ENDE_VERGANGEN . self::datumText($vertragsende) . ' liegt vor dem heutigen Tag: Der nächste tägliche Lauf '
                    . 'sperrt die Organisation sofort und startet Export und Löschfrist. Bitte ausdrücklich bestätigen – es wurde nichts erfasst.');
            }
            $wechselNeu = (string)($org['zahlungsweise_ab'] ?? '') !== '' && isset(Apps::ZAHLUNGSWEISEN[(string)($org['zahlungsweise_neu'] ?? '')])
                ? (string)$org['zahlungsweise_neu'] : null;
            $werte = [
                'organisation_id' => $orgId,
                'kennung' => (string)$org['kennung'],
                'org_name' => Krypto::verschluesseln((string)$org['name']),
                'admin_name' => Krypto::verschluesseln((string)($admin['name'] ?? '')),
                'admin_email' => Krypto::verschluesseln((string)($admin['email'] ?? '')),
                'pakete' => implode(',', $kosten['pakete']),
                'preis_cent' => $kosten['netto'],
                'zahlungsweise' => $kosten['zahlungsweise'],
                // Der vorgemerkte Wechsel der Zahlungsweise verfällt unten; gemerkt für Bestätigung und Rücknahme
                'wechsel_entfallen' => $wechselNeu,
                'wechsel_entfallen_ab' => $wechselNeu !== null ? (string)$org['zahlungsweise_ab'] : null,
                'erfasst_durch' => $durch,
                'eingang' => $eingang,
                'vertragsende' => $vertragsende,
                'begruendung' => $notiz === null ? null : Krypto::verschluesseln($notiz),
                'gekuendigt_am' => date('Y-m-d H:i:s', $jetzt),
            ];
            try {
                $this->pdo->prepare('INSERT INTO kbs_kuendigungen (' . implode(', ', array_keys($werte)) . ') VALUES ('
                    . implode(', ', array_fill(0, count($werte), '?')) . ')')->execute(array_values($werte));
            } catch (PDOException $ex) {
                // 1062: eindeutiger Schlüssel (organisation_id, offen) – ein anderer Vorgang war schneller.
                if (($ex->errorInfo[1] ?? null) === 1062) {
                    throw new EingabeFehler('Der Vertrag ist bereits gekündigt.');
                }
                throw $ex;
            }
            $id = (int)$this->pdo->lastInsertId();
            // Ein vorgemerkter Wechsel der Zahlungsweise verfällt mit der Kündigung, auch wenn sie zurückgenommen wird
            $this->pdo->prepare('UPDATE kbs_organisationen SET zahlungsweise_neu = NULL, zahlungsweise_ab = NULL WHERE id = ?')->execute([$orgId]);
            return $id;
        });
        $k = $this->nachId($id);
        $this->melden($k, 'kuendigung', fn() => KuendigungMail::bestaetigung($k, $gesperrt));
        return $k;
    }

    private static function bereitsText(string $vertragsende): string
    {
        return 'Der Vertrag ist bereits zum ' . self::datumText($vertragsende) . ' gekündigt.';
    }

    private function inTransaktion(callable $tun): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $ergebnis = $tun();
            $this->pdo->commit();
            return $ergebnis;
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
    }

    /**
     * Mail an den Administrator des Kunden ($kundenMail) und Nachricht an den Betreiber. Ein gescheiterter Versand
     * wird protokolliert, macht nichts rückgängig und hält die andere Mail nicht auf. $hinweis steht nur in der
     * Nachricht an den Betreiber.
     */
    private function melden(array $k, string $anlass, callable $kundenMail, string $hinweis = ''): void
    {
        if ($k['admin_email'] === '') {
            KundeWerden::protokoll('Kündigung der Organisation ' . $k['kennung'] . ': kein aktiver Administrator, keine Mail an den Kunden.');
        } else {
            try {
                Mail::senden($k['admin_email'], $k['admin_name'], $kundenMail());
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Mail zur Kündigung (' . $anlass . ') an Organisation ' . $k['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
        try {
            Mail::senden(Freigabe::empfaenger(), '', KuendigungMail::betreiber($anlass, $k, $hinweis));
        } catch (Throwable $ex) {
            KundeWerden::protokoll('Nachricht an den Betreiber zur Kündigung (' . $anlass . ') von Organisation ' . $k['kennung'] . ' nicht verschickt: ' . $ex->getMessage());
        }
    }

    /** Gleicher Tag n Monate später; gibt es ihn dort nicht, der Monatsletzte (anders als „+1 month“). */
    public static function plusMonate(DateTimeImmutable $tag, int $monate): DateTimeImmutable
    {
        $ziel = $tag->modify('first day of this month')->modify("+$monate months");
        return $ziel->setDate((int)$ziel->format('Y'), (int)$ziel->format('m'), min((int)$tag->format('d'), (int)$ziel->format('t')));
    }

    private static function tag(string $datum): DateTimeImmutable
    {
        $tag = DateTimeImmutable::createFromFormat('!Y-m-d', $datum, new DateTimeZone('UTC'));
        if ($tag === false || $tag->format('Y-m-d') !== $datum) {
            throw new EingabeFehler('Ungültiges Datum: ' . $datum);
        }
        return $tag;
    }
}
