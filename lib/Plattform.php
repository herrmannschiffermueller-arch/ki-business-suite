<?php
declare(strict_types=1);

/**
 * Plattform-Verwaltung: Plattform-Administratoren (Tabelle kbs_plattform_admins) gehören zu keiner Organisation.
 * Sie sehen alle Organisationen und können sie freigeben, sperren und löschen (plattform/index.php).
 * Gesehen werden nur Stammdaten, Status und der erste Administrator – keine Fachdaten der Organisationen.
 *
 * Status einer Organisation (kbs_organisationen.freigabe_status):
 *   wartend     selbst registriert, noch nicht freigegeben
 *   freigegeben Anmeldung möglich
 *   gesperrt    Anmeldung nicht möglich, Daten bleiben erhalten; laufende Sitzungen enden bei der nächsten Anfrage
 *   beendet     Vertrag nach Kündigung beendet (Kuendigung::lauf): Anmeldung gesperrt, Export zum Download, danach
 *               Löschung; „Freigeben“ und „Sperren“ gelten hier nicht – zurück nur über Kuendigung::stoppen()
 */
final class Plattform
{
    public const STATUS = ['wartend' => 'Wartet auf Freigabe', 'freigegeben' => 'Freigegeben', 'gesperrt' => 'Gesperrt', 'beendet' => 'Vertrag beendet'];

    public function __construct(private PDO $pdo)
    {
    }

    // ---------------------------------------------------------------- Plattform-Administratoren

    /**
     * Legt einen Plattform-Administrator an. Mit $passwortRegeln = false wird nur eine Mindestlänge von 8 Zeichen
     * verlangt (für ein vom Betreiber ausdrücklich vorgegebenes Passwort, siehe bin/plattform-admin.php).
     */
    public function adminAnlegen(string $benutzername, string $name, string $passwort, bool $passwortRegeln = true): int
    {
        $bn = Benutzer::normalisiereName($benutzername);
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,59}$/', $bn)) {
            throw new EingabeFehler('Der Benutzername muss 3 bis 60 Zeichen lang sein und darf nur Kleinbuchstaben, Ziffern, Punkt, Binde- und Unterstrich enthalten.');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new EingabeFehler('Bitte einen Namen angeben (höchstens 120 Zeichen).');
        }
        if ($passwortRegeln) {
            Benutzer::pruefePasswort($passwort, $passwort);
        } elseif (mb_strlen($passwort) < 8) {
            throw new EingabeFehler('Das Passwort muss mindestens 8 Zeichen lang sein.');
        }
        if (self::nameVergeben($this->pdo, $bn)) {
            throw new EingabeFehler("Der Benutzername „{$bn}“ ist schon vergeben.");
        }
        $this->pdo->prepare('INSERT INTO kbs_plattform_admins (benutzername, name, passwort_hash) VALUES (?, ?, ?)')
            ->execute([$bn, $name, Benutzer::hash($passwort)]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Setzt das Passwort eines bestehenden Plattform-Administrators neu (ohne das alte zu kennen; nur für die Kommandozeile). */
    public function adminPasswortSetzen(string $benutzername, string $passwort, bool $passwortRegeln = true): bool
    {
        if ($passwortRegeln) {
            Benutzer::pruefePasswort($passwort, $passwort);
        } elseif (mb_strlen($passwort) < 8) {
            throw new EingabeFehler('Das Passwort muss mindestens 8 Zeichen lang sein.');
        }
        $stmt = $this->pdo->prepare('UPDATE kbs_plattform_admins SET passwort_hash = ?, aktiv = 1 WHERE benutzername = ?');
        $stmt->execute([Benutzer::hash($passwort), Benutzer::normalisiereName($benutzername)]);
        return $stmt->rowCount() > 0;
    }

    public function adminNachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, benutzername, name, aktiv, letzte_anmeldung FROM kbs_plattform_admins WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /** Passwort ändern auf der Plattform-Seite (altes Passwort nötig, volle Passwortregeln). */
    public function adminPasswortAendern(int $id, string $alt, string $neu, string $neu2): void
    {
        $stmt = $this->pdo->prepare('SELECT passwort_hash FROM kbs_plattform_admins WHERE id = ?');
        $stmt->execute([$id]);
        $hash = $stmt->fetchColumn();
        if ($hash === false || !password_verify($alt, (string)$hash)) {
            throw new EingabeFehler('Das bisherige Passwort stimmt nicht.');
        }
        Benutzer::pruefePasswort($neu, $neu2);
        $this->pdo->prepare('UPDATE kbs_plattform_admins SET passwort_hash = ? WHERE id = ?')->execute([Benutzer::hash($neu), $id]);
    }

    /**
     * Ist der Benutzername schon an einen Plattform-Administrator vergeben? Benutzer der Organisationen dürfen denselben
     * Namen tragen: Sie melden sich mit ihrer Organisations-ID an, Plattform-Administratoren ohne.
     */
    public static function nameVergeben(PDO $pdo, string $benutzername): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM kbs_plattform_admins WHERE benutzername = ?');
        $stmt->execute([$benutzername]);
        return (int)$stmt->fetchColumn() > 0;
    }

    // ---------------------------------------------------------------- Organisationen

    /** Alle Organisationen mit Status, erstem Administrator und Zahl der Benutzer; wartende zuerst, dann nach Name. */
    public function organisationen(): array
    {
        $orgs = $this->pdo->query('SELECT id, kennung, name, rechtsform, branche, plz, ort, email, website, logo_datei, freigabe_status, freigabe_schluessel,
            freigegeben_am, vertrag_beginn, apps_aus, app_preise, testzeitraum, zahlungsweise, paket, laufzeit_beginn, abrechnung_ab, zahlungsweise_neu, zahlungsweise_ab,
            paket_neu, apps_aus_neu, pakete_ab, max_benutzer, agent_bausteine, erstellt_am, (SELECT COUNT(*) FROM kbs_benutzer b WHERE b.org_id = o.id) AS benutzer_anzahl,
            (SELECT COUNT(*) FROM kbs_benutzer b WHERE b.org_id = o.id AND b.aktiv = 1) AS benutzer_aktiv,
            (SELECT MAX(letzte_anmeldung) FROM kbs_benutzer b WHERE b.org_id = o.id) AS letzte_anmeldung
            FROM kbs_organisationen o')->fetchAll();
        foreach ($orgs as &$o) {
            $o['admin'] = $this->ersterAdmin((int)$o['id']);
        }
        unset($o);
        $rang = ['wartend' => 0, 'gesperrt' => 1, 'beendet' => 2, 'freigegeben' => 3];
        usort($orgs, fn(array $a, array $b) => [$rang[$a['freigabe_status']] ?? 3, mb_strtolower((string)$a['name'])]
            <=> [$rang[$b['freigabe_status']] ?? 3, mb_strtolower((string)$b['name'])]);
        return $orgs;
    }

    /** Anzahl der Organisationen je Status. */
    public function zaehlen(): array
    {
        $z = array_fill_keys(array_keys(self::STATUS), 0);
        foreach ($this->pdo->query('SELECT freigabe_status, COUNT(*) AS n FROM kbs_organisationen GROUP BY freigabe_status')->fetchAll() as $r) {
            $z[$r['freigabe_status']] = (int)$r['n'];
        }
        return $z;
    }

    public function organisation(int $orgId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$orgId]);
        $org = $stmt->fetch();
        if (!$org) {
            return null;
        }
        $org['admin'] = $this->ersterAdmin($orgId);
        return $org;
    }

    private function ersterAdmin(int $orgId): array
    {
        $a = $this->pdo->prepare("SELECT id, org_id, name, email, benutzername FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1 ORDER BY id LIMIT 1");
        $a->execute([$orgId]);
        return $a->fetch() ?: ['id' => 0, 'name' => '', 'email' => '', 'benutzername' => ''];
    }

    /**
     * Gibt eine wartende oder gesperrte Organisation frei. Gibt die Organisation samt vorherigem Status
     * ('vorher') zurück oder null, wenn sie nicht existiert, schon freigegeben oder beendet ist (beendet: nur über
     * Kuendigung::stoppen()).
     */
    public function freigeben(int $orgId): ?array
    {
        $org = $this->organisation($orgId);
        if ($org === null || !in_array($org['freigabe_status'], ['wartend', 'gesperrt'], true)) {
            return null;
        }
        $stmt = $this->pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben', freigabe_schluessel = NULL,
            freigegeben_am = COALESCE(freigegeben_am, ?) WHERE id = ? AND freigabe_status = ?");
        $stmt->execute([date('Y-m-d H:i:s'), $orgId, $org['freigabe_status']]);
        if ($stmt->rowCount() !== 1) {
            return null; // inzwischen geändert
        }
        $org['vorher'] = $org['freigabe_status'];
        $org['freigabe_status'] = 'freigegeben';
        return $org;
    }

    /** Sperrt eine freigegebene Organisation. Gibt sie zurück oder null, wenn das nicht möglich ist (auch bei „beendet“). */
    public function sperren(int $orgId): ?array
    {
        $org = $this->organisation($orgId);
        if ($org === null || $org['freigabe_status'] !== 'freigegeben') {
            return null;
        }
        $stmt = $this->pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'gesperrt' WHERE id = ? AND freigabe_status = 'freigegeben'");
        $stmt->execute([$orgId]);
        if ($stmt->rowCount() !== 1) {
            return null; // inzwischen geändert (z. B. Vertrag beendet)
        }
        $org['vorher'] = 'freigegeben';
        $org['freigabe_status'] = 'gesperrt';
        return $org;
    }

    /**
     * Pakete und Preise einer Organisation ändern (Aktion „Pakete und Preise speichern“): führt $tun mit gesperrter
     * Organisationszeile in einer Transaktion aus und gibt sein Ergebnis zurück – nicht, solange eine Kündigung läuft
     * (gekündigt oder beendet; dann EingabeFehler, nichts geändert). Dieselbe Sperre wie beim Kündigen.
     */
    public function ohneLaufendeKuendigung(int $orgId, callable $tun): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $kuendigungen = new Kuendigung($this->pdo);
            $kuendigungen->orgSperren($orgId);
            $laufende = $kuendigungen->laufende($orgId);
            if ($laufende !== null) {
                throw new EingabeFehler($laufende['status'] === 'beendet'
                    ? 'Der Vertrag ist nach der Kündigung beendet – Pakete und Preise lassen sich nicht mehr ändern.'
                    : 'Der Vertrag ist zum ' . Kuendigung::datumText($laufende['vertragsende']) . ' gekündigt. Solange die Kündigung läuft, lassen sich Pakete und Preise nicht ändern.');
            }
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
     * Löscht eine Organisation endgültig: alle Daten (über ON DELETE CASCADE), Logo, Profilbilder, Personaldokumente und Archivdateien.
     * Mit dem Datenschlüssel der Organisation verschwindet auch die Lesbarkeit von Resten in Sicherungen.
     * Läuft eine Kündigung, geschieht das unter deren Sperre (sonst EingabeFehler Kuendigung::BESCHAEFTIGT); danach wird
     * der Protokolleintrag abgeschlossen und das ZIP entfernt (Kuendigung::abschliessen) – erst, wenn die Daten weg sind.
     * Gibt die Organisation (vor dem Löschen) zurück oder null (gab es nicht mehr; eine offene Kündigung wird dann
     * trotzdem abgeschlossen).
     *
     * Ungeprüfter Unterbau (Ende einer Kündigung, Kuendigung::loeschen). Der Löschknopf der Plattform-Verwaltung geht
     * über sofortLoeschen(), das die Regeln prüft.
     */
    public function loeschen(int $orgId, ?int $jetzt = null): ?array
    {
        $kuendigungen = new Kuendigung($this->pdo);
        $laufende = $kuendigungen->laufende($orgId);
        $tun = function () use ($orgId, $jetzt, $kuendigungen): ?array {
            $org = $this->organisation($orgId);
            if ($org === null) {
                // Schon gelöscht (Doppelklick oder ein früherer Versuch scheiterte nach dem Löschen der Daten):
                // eine noch offene Kündigung trotzdem abschließen, damit kein offener Eintrag und kein ZIP bleibt
                $kuendigungen->abschliessen($orgId, $jetzt);
                return null;
            }
            $this->dateienLoeschen($orgId, $org, $this->datenbankLoeschen($orgId));
            // Auch eine Kündigung, die erst während des Löschens entstand: die Organisation gibt es jetzt nicht mehr
            $kuendigungen->abschliessen($orgId, $jetzt);
            return $org;
        };
        return $laufende === null ? $tun() : $kuendigungen->sperren((int)$laufende['id'], $tun);
    }

    /**
     * Darf die Organisation ohne Kündigung sofort gelöscht werden? $laufende = laufende Kündigung oder null.
     * Genau eines ist null: 'art' (registrierung, testkonto, altbestand) oder 'grund' (Ablehnung).
     * @return array{art:?string,grund:?string}
     */
    public static function sofortLoeschbar(array $org, ?array $laufende, ?int $jetzt = null): array
    {
        $ja = static fn(string $art): array => ['art' => $art, 'grund' => null];
        $nein = static fn(string $grund): array => ['art' => null, 'grund' => $grund];
        if (AgentBausteine::eigeneOrg($org)) {
            return $nein('Die Betreiber-Organisation lässt sich nicht löschen.');
        }
        if ($laufende !== null || ($org['freigabe_status'] ?? '') === 'beendet') {
            return $nein('Es läuft eine Kündigung – gelöscht wird am Ende unter „Anstehende Löschungen“.');
        }
        if (($org['freigabe_status'] ?? '') === 'wartend') {
            return $ja('registrierung');
        }
        if (Apps::imTestmodus($org)) {
            return Apps::testAbgelaufen($org, $jetzt) ? $ja('testkonto')
                : $nein('Der Testzeitraum läuft bis ' . Apps::testBisText($org, $jetzt) . ' – bis dahin nur sperren, danach löschen.');
        }
        if (Apps::pakete($org['paket'] ?? null) === []) {
            return $ja('altbestand');
        }
        return $nein('Vertragskunden werden nur über „Kündigung erfassen“ gelöscht.');
    }

    /**
     * Löschknopf der Plattform-Verwaltung: prüft die Regeln (sofortLoeschbar) unter der Zeilensperre der Organisation,
     * schreibt bei Testkonten und Konten ohne Pakete den Protokolleintrag und löscht in derselben Transaktion – ohne
     * Eintrag keine Löschung. Dateien erst nach dem Commit, danach die Nachricht an den Betreiber (nicht bei abgelehnten
     * Registrierungen). Die Mail an den Kunden verschickt die Seite. $durch = Benutzername des Plattform-Administrators.
     *
     * @return array{org:array,art:string}|null null = die Organisation gab es nicht mehr @throws EingabeFehler
     */
    public function sofortLoeschen(int $orgId, string $bestaetigung, string $durch, ?int $jetzt = null): ?array
    {
        $jetzt ??= time();
        if ($this->organisation($orgId) === null) {
            return null;
        }
        if (trim($bestaetigung) !== 'LÖSCHEN') {
            throw new EingabeFehler('Zum Löschen bitte LÖSCHEN in das Feld schreiben. Es wurde nichts gelöscht.');
        }
        $kuendigungen = new Kuendigung($this->pdo);
        $this->pdo->beginTransaction();
        try {
            $kuendigungen->orgSperren($orgId);
            $org = $this->organisation($orgId);
            ['art' => $art, 'grund' => $grund] = self::sofortLoeschbar($org, $kuendigungen->laufende($orgId), $jetzt);
            if ($art === null) {
                throw new EingabeFehler($grund);
            }
            if ($art !== 'registrierung') {
                (new Loeschprotokoll($this->pdo))->eintragen($org, $art, $durch, $jetzt);
            }
            $dateien = $this->datenbankLoeschen($orgId);
            $this->pdo->commit();
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
        $this->dateienLoeschen($orgId, $org, $dateien);
        if ($art !== 'registrierung') {
            try {
                Mail::senden(Freigabe::empfaenger(), '', self::geloeschtBetreiberMail($org, $art, $durch, $jetzt));
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Organisation ' . $org['kennung'] . ' gelöscht, Nachricht an den Betreiber nicht verschickt: ' . $ex->getMessage());
            }
        }
        return ['org' => $org, 'art' => $art];
    }

    /**
     * Erst die Datenbank, dann die Dateien: Die Namen der Dateien, die nur über Datenbankzeilen zu finden sind
     * (Profilbilder, Personaldokumente), werden vorher gemerkt; dann löscht ein einziges DELETE die Organisation samt
     * allen Zeilen (ON DELETE CASCADE, atomar). Scheitert es, ist nichts gelöscht – auch keine Datei.
     * @return array{bilder:array,dokumente:array} die gemerkten Dateinamen für dateienLoeschen()
     */
    private function datenbankLoeschen(int $orgId): array
    {
        $stmt = $this->pdo->prepare('SELECT profilbild FROM kbs_benutzer WHERE org_id = ? AND profilbild IS NOT NULL');
        $stmt->execute([$orgId]);
        $bilder = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt = $this->pdo->prepare('SELECT datei FROM kbs_personal_dokumente WHERE org_id = ?');
        $stmt->execute([$orgId]);
        $dokumente = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->pdo->prepare('DELETE FROM kbs_organisationen WHERE id = ?')->execute([$orgId]);
        return ['bilder' => $bilder, 'dokumente' => $dokumente];
    }

    /**
     * Nach datenbankLoeschen(): entfernt die Dateien. Scheitert dabei etwas, bleiben verwaiste Dateien zurück
     * (protokolliert), die Löschung der Daten gilt trotzdem.
     */
    private function dateienLoeschen(int $orgId, array $org, array $dateien): void
    {
        ['bilder' => $bilder, 'dokumente' => $dokumente] = $dateien;
        $schritte = [
            'Profilbilder' => fn() => Profilbild::dateienLoeschen($bilder),
            'Personaldokumente' => fn() => PersonalDokument::dateienLoeschen($dokumente),
            'Archiv' => fn() => Archiv::dateienDerOrganisationLoeschen($orgId),
            'KI-Assistent-Anhänge' => fn() => AgentUpload::dateienDerOrganisationLoeschen($orgId),
            'KI-Assistent-Medien' => fn() => AgentMedien::dateienDerOrganisationLoeschen($orgId),
            'Rechnungsanhänge' => fn() => RechnungAnhaenge::dateienDerOrganisationLoeschen($orgId),
            'Notiz-Anhänge' => fn() => Notizen::dateienDerOrganisationLoeschen($orgId),
            'Eingangsrechnungs-Dateien' => fn() => EingangsrechnungDateien::dateienDerOrganisationLoeschen($orgId),
            'Logo' => fn() => Logo::loeschen($org['logo_datei'] ?: null),
        ];
        foreach ($schritte as $was => $schritt) {
            try {
                $schritt();
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Organisation ' . $orgId . ' gelöscht, ' . $was . ' aber nicht vollständig entfernt (verwaiste Dateien): ' . $ex->getMessage());
            }
        }
    }

    // ---------------------------------------------------------------- Mails (Design: MailVorlage)

    /** An den Betreiber: Testkonto oder Konto ohne Pakete sofort gelöscht – ohne Angaben zum Kunden-Administrator. */
    public static function geloeschtBetreiberMail(array $org, string $art, string $durch, int $jetzt): array
    {
        return [
            'betreff' => 'Organisation gelöscht: ' . $org['name'],
            'anrede' => 'Guten Tag,',
            'text' => 'die Organisation „' . $org['name'] . '“ wurde in der Plattform-Verwaltung sofort gelöscht, mit allen Benutzern, '
                . 'Daten und Dateien und ohne Datenübergabe.',
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Organisations-ID', (string)$org['kennung']],
                ['Art', Loeschprotokoll::ARTEN[$art]],
                ['Gelöscht am', date('d.m.Y, H:i', $jetzt) . ' Uhr'],
                ['Gelöscht durch', $durch],
            ],
            'nachsatz' => 'Der Eintrag bleibt ' . Kuendigung::PROTOKOLL_JAHRE . ' Jahre im Löschprotokoll.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    private static function kontaktSatz(): string
    {
        return 'Bei Fragen erreichen Sie uns unter ' . Freigabe::empfaenger() . '.';
    }

    /** Mail an den Administrator, wenn eine gesperrte Organisation wieder freigegeben ist. */
    public static function entsperrtMail(array $org, array $admin, string $anmeldeLink): array
    {
        return [
            'betreff' => 'Ihre Organisation ist wieder freigeschaltet – KI Business Suite',
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => 'die Sperre Ihrer Organisation „' . $org['name'] . '“ in der KI Business Suite ist aufgehoben. '
                . 'Sie und alle Benutzer Ihrer Organisation können sich wieder anmelden; alle Daten sind unverändert vorhanden.',
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Organisations-ID', (string)$org['kennung']],
                ['Benutzername', (string)$admin['benutzername']],
            ],
            'knopf' => ['text' => 'Jetzt anmelden', 'url' => $anmeldeLink],
            'nachsatz' => self::kontaktSatz(),
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    /** Mail an den Administrator, wenn die Organisation gesperrt wurde. */
    public static function gesperrtMail(array $org, array $admin): array
    {
        return [
            'betreff' => 'Ihre Organisation wurde gesperrt – KI Business Suite',
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => 'Ihre Organisation „' . $org['name'] . '“ wurde in der KI Business Suite gesperrt. '
                . 'Bis die Sperre aufgehoben ist, kann sich niemand aus Ihrer Organisation anmelden.'
                . "\n\nIhre Daten bleiben vollständig und verschlüsselt erhalten und stehen nach der Freigabe wieder zur Verfügung.",
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Gesperrt am', date('d.m.Y, H:i') . ' Uhr'],
            ],
            'nachsatz' => 'Wenn Sie nicht wissen, warum Ihre Organisation gesperrt wurde, oder die Sperre aufheben lassen möchten, '
                . 'schreiben Sie bitte an ' . Freigabe::empfaenger() . '.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    /**
     * Mail an den Administrator, wenn der Plattform-Administrator die freigeschalteten Apps geändert hat.
     * $vorher und $nachher sind Listen von App-Schlüsseln (Apps::freigeschaltet()); $preise sind die geltenden Preise
     * der Organisation (Apps::preiseFuer()). Sind die Apps gleich geblieben, wurden nur die Preise geändert.
     * $kosten: Apps::kosten() der neuen Auswahl (Pakete mit Preisen) oder null. $abbestelltZum/$abbestellt: vorgemerkte
     * Abbestellung (PaketWechsel) – Tag und Apps, die bis zum Vortag nutzbar bleiben. $kommend: Apps, die erst ab diesem
     * Tag dazukommen (Wechsel zur bzw. von der Vereinsverwaltung). $zurueck: Apps, deren Vormerkung zurückgenommen ist.
     * $preiseGeaendert: Wurden auch die Preise geändert? (wird bei Vormerkungen und Rücknahmen mit genannt).
     */
    public static function appsMail(array $org, array $admin, array $vorher, array $nachher, string $anmeldeUrl, ?array $kosten = null,
        ?string $abbestelltZum = null, array $abbestellt = [], array $zurueck = [], array $kommend = [], bool $preiseGeaendert = false): array
    {
        $vorgemerkt = $abbestelltZum !== null && ($abbestellt !== [] || $kommend !== []);
        $neu = array_values(array_diff($nachher, $vorher));
        $weg = array_values(array_diff($vorher, $nachher));
        $angaben = [['Organisation', (string)$org['name']]];
        $angaben[] = ['Verfügbare Apps', Apps::verfuegbarText($nachher)];
        if ($neu !== []) {
            $angaben[] = ['Neu freigeschaltet', implode(', ', Apps::namen($neu))];
        }
        if ($weg !== []) {
            $angaben[] = ['Nicht mehr verfügbar', implode(', ', Apps::namen($weg))];
        }
        if ($vorgemerkt && $kommend !== []) {
            $angaben[] = ['Neu ab dem ' . Kuendigung::datumText($abbestelltZum), implode(', ', Apps::namen($kommend))];
        }
        if ($vorgemerkt && $abbestellt !== []) {
            $angaben[] = ['Abbestellt zum ' . Kuendigung::datumText($abbestelltZum), implode(', ', Apps::namen($abbestellt))];
        }
        if ($zurueck !== []) {
            $zeilen = [];
            if (($bleibt = array_values(array_intersect($zurueck, $nachher))) !== []) {
                $zeilen[] = implode(', ', Apps::namen($bleibt)) . (count($bleibt) > 1 ? ' bleiben gebucht' : ' bleibt gebucht');
            }
            if (($doch = array_values(array_diff($zurueck, $nachher))) !== []) {
                $zeilen[] = implode(', ', Apps::namen($doch)) . (count($doch) > 1 ? ' werden' : ' wird') . ' nicht freigeschaltet';
            }
            $angaben[] = ['Vorgemerkte Änderung zurückgenommen', implode("\n", $zeilen)];
        }
        if ($kosten !== null) {
            $angaben = array_merge($angaben, Apps::kostenAngaben($kosten));
        }
        $angaben[] = ['Geändert am', date('d.m.Y, H:i') . ' Uhr'];
        $anfang = 'für Ihre Organisation „' . $org['name'] . '“ ';
        $datenSatz = "\n\nDie Daten nicht mehr verfügbarer Apps bleiben vollständig und verschlüsselt erhalten und sind nach einer erneuten Freischaltung wieder sichtbar.";
        if ($neu === [] && $weg === [] && !$vorgemerkt) {
            $text = $zurueck !== []
                ? $anfang . 'wurde eine vorgemerkte Änderung der Pakete und Apps der KI Business Suite zurückgenommen. Die vorgemerkte Änderung entfällt.'
                    . ($preiseGeaendert ? ' Geänderte Preise gelten ab sofort.' : '')
                : $anfang . 'wurden die monatlichen Preise Ihrer Apps der KI Business Suite geändert. Die Änderung gilt ab sofort für alle Benutzer Ihrer Organisation.';
        } else {
            $text = $anfang . 'wurden die freigeschalteten Apps der KI Business Suite geändert. ';
            if (!$vorgemerkt) {
                $text .= 'Die Änderung gilt ab sofort für alle Benutzer Ihrer Organisation.';
            } else {
                $ab = Kuendigung::datumText($abbestelltZum);
                $saetze = [];
                if ($neu !== []) {
                    $saetze[] = 'Neu freigeschaltete Apps gelten ab sofort für alle Benutzer Ihrer Organisation.';
                }
                if ($kommend !== []) {
                    $saetze[] = 'Die neuen Apps der geänderten Auswahl stehen ab dem ' . $ab . ' zur Verfügung.';
                }
                if ($abbestellt !== []) {
                    $saetze[] = 'Abbestellte Apps bleiben bis zum ' . Kuendigung::datumText((new DateTimeImmutable($abbestelltZum))->modify('-1 day')->format('Y-m-d'))
                        . ' nutzbar und entfallen ab dem ' . $ab . '.';
                }
                $text .= implode(' ', $saetze);
            }
            if ($preiseGeaendert) {
                $text .= ' Geänderte Preise gelten ab sofort.';
            }
            if ($zurueck !== []) {
                $text .= ' Eine frühere Vormerkung ist zurückgenommen.';
            }
            if ($weg !== [] || ($vorgemerkt && $abbestellt !== [])) {
                $text .= $datenSatz;
            }
        }
        return [
            'betreff' => 'Ihre Pakete und Apps wurden geändert – KI Business Suite',
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => $text,
            'angaben' => $angaben,
            'knopf' => ['text' => 'Zur KI Business Suite', 'url' => $anmeldeUrl],
            'nachsatz' => self::kontaktSatz(),
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    /** Mail an den Administrator, wenn die Organisation (oder ihre Registrierung) gelöscht wurde. */
    public static function geloeschtMail(array $org, array $admin): array
    {
        $wartend = ($org['freigabe_status'] ?? '') === 'wartend';
        return [
            'betreff' => $wartend ? 'Ihre Registrierung wurde nicht freigegeben – KI Business Suite' : 'Ihre Organisation wurde gelöscht – KI Business Suite',
            'anrede' => 'Guten Tag ' . $admin['name'] . ',',
            'text' => $wartend
                ? 'Ihre Registrierung der Organisation „' . $org['name'] . '“ in der KI Business Suite wurde nicht freigegeben. '
                    . 'Alle Angaben aus der Registrierung sind gelöscht.'
                : 'Ihre Organisation „' . $org['name'] . '“ wurde aus der KI Business Suite gelöscht. '
                    . 'Alle Benutzer und Daten der Organisation sind endgültig entfernt; eine Anmeldung ist nicht mehr möglich.',
            'angaben' => [
                ['Organisation', (string)$org['name']],
                ['Gelöscht am', date('d.m.Y, H:i') . ' Uhr'],
            ],
            'nachsatz' => self::kontaktSatz(),
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }
}
