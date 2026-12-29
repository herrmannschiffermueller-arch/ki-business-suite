<?php
declare(strict_types=1);

/**
 * Benutzer einer Organisation. Benutzernamen sind je Organisation eindeutig (Anmeldung mit Organisations-ID).
 * Höchstens maxBenutzer() aktive Benutzer je Organisation (kbs_organisationen.max_benutzer, Standard STANDARD_MAX, änderbar in der Plattform-Verwaltung). Neue Benutzer legt der Administrator ohne Passwort an
 * (einladen()): Sie bekommen ein zufälliges Erstpasswort per E-Mail und müssen nach der ersten Anmeldung ein eigenes wählen.
 */
final class Benutzer
{
    public const MIN_PASSWORT = 10;
    public const STANDARD_MAX = 20;
    public const GRENZE_MAX = 999;
    public const ERSTPASSWORT_LAENGE = 16;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    public static function normalisiereName(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    public static function pruefePasswort(string $passwort, string $wiederholung): void
    {
        if (mb_strlen($passwort) < self::MIN_PASSWORT) {
            throw new EingabeFehler('Das Passwort muss mindestens ' . self::MIN_PASSWORT . ' Zeichen lang sein.');
        }
        if (strlen($passwort) > 200) {
            throw new EingabeFehler('Das Passwort ist zu lang (höchstens 200 Zeichen).');
        }
        if ($passwort !== $wiederholung) {
            throw new EingabeFehler('Die beiden Passwörter stimmen nicht überein.');
        }
        if (!preg_match('/\p{L}/u', $passwort) || !preg_match('/[^\p{L}]/u', $passwort)) {
            throw new EingabeFehler('Das Passwort muss Buchstaben und mindestens eine Ziffer oder ein Sonderzeichen enthalten.');
        }
    }

    /** Prüft die Angaben für einen neuen Benutzer: name, email, benutzername, passwort, passwort2. */
    public static function pruefeNeu(array $d): void
    {
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new EingabeFehler('Bitte Ihren Namen angeben (höchstens 120 Zeichen).');
        }
        if (!filter_var(trim((string)($d['email'] ?? '')), FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Bitte eine gültige persönliche E-Mail-Adresse angeben.');
        }
        $bn = self::normalisiereName((string)($d['benutzername'] ?? ''));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,59}$/', $bn)) {
            throw new EingabeFehler('Der Benutzername muss 3 bis 60 Zeichen lang sein und darf nur Kleinbuchstaben, Ziffern, Punkt, Binde- und Unterstrich enthalten.');
        }
        self::pruefePasswort((string)($d['passwort'] ?? ''), (string)($d['passwort2'] ?? ''));
    }

    /** Ist der Benutzername in dieser Organisation schon vergeben? Andere Organisationen dürfen ihn ebenfalls nutzen. */
    public static function nameVergeben(PDO $pdo, int $orgId, string $benutzername): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM kbs_benutzer WHERE org_id = ? AND benutzername = ?');
        $stmt->execute([$orgId, $benutzername]);
        return (int)$stmt->fetchColumn() > 0;
    }

    public static function hash(string $passwort): string
    {
        return password_hash($passwort, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }

    /** Höchstzahl aktiver Benutzer dieser Organisation (kbs_organisationen.max_benutzer). */
    public function maxBenutzer(): int
    {
        $stmt = $this->pdo->prepare('SELECT max_benutzer FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$this->orgId]);
        $max = $stmt->fetchColumn();
        return $max === false ? self::STANDARD_MAX : (int)$max;
    }

    /** Plattform-Verwaltung: Höchstzahl aktiver Benutzer einer Organisation setzen (1 bis GRENZE_MAX). */
    public static function maxBenutzerSetzen(PDO $pdo, int $orgId, string|int $max): int
    {
        $text = trim((string)$max);
        if (!preg_match('/^\d{1,4}$/', $text) || (int)$text < 1 || (int)$text > self::GRENZE_MAX) {
            throw new EingabeFehler('Die Höchstzahl der Benutzer muss eine ganze Zahl von 1 bis ' . self::GRENZE_MAX . ' sein.');
        }
        $pdo->prepare('UPDATE kbs_organisationen SET max_benutzer = ? WHERE id = ?')->execute([(int)$text, $orgId]);
        return (int)$text;
    }

    /** Anzahl der aktiven Benutzer der Organisation (zählt gegen maxBenutzer()). */
    public function anzahlAktiv(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_benutzer WHERE org_id = ? AND aktiv = 1');
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn();
    }

    private function grenzePruefen(): void
    {
        $max = $this->maxBenutzer();
        if ($this->anzahlAktiv() >= $max) {
            throw new EingabeFehler('Eure Organisation hat bereits ' . $max . ' aktive Benutzer – mehr sind nicht möglich. '
                . 'Setzt einen Benutzer, der nicht mehr gebraucht wird, auf „inaktiv“.');
        }
    }

    /** Legt einen Benutzer mit Passwort an ($d mit passwort/passwort2), z. B. den ersten Administrator bei der Registrierung. */
    public function anlegen(array $d, string $rolle = 'mitglied', bool $passwortWechseln = false): int
    {
        self::pruefeNeu($d);
        if (!in_array($rolle, ['admin', 'mitglied'], true)) {
            throw new EingabeFehler('Unbekannte Rolle.');
        }
        $this->grenzePruefen();
        $bn = self::normalisiereName((string)$d['benutzername']);
        if (self::nameVergeben($this->pdo, $this->orgId, $bn)) {
            throw new EingabeFehler("Der Benutzername „{$bn}“ ist schon vergeben. Bitte einen anderen wählen.");
        }
        try {
            $this->pdo->prepare('INSERT INTO kbs_benutzer (org_id, benutzername, name, email, passwort_hash, passwort_wechseln, rolle) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $bn, Tresor::zu($this->orgId, trim((string)$d['name'])), Tresor::zu($this->orgId, trim((string)$d['email'])),
                    self::hash((string)$d['passwort']), $passwortWechseln ? 1 : 0, $rolle]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new EingabeFehler("Der Benutzername „{$bn}“ ist schon vergeben. Bitte einen anderen wählen.");
            }
            throw $e;
        }
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Administrator legt einen Benutzer an (name, email, benutzername; ohne Passwort): zufälliges Erstpasswort, Willkommensmail
     * mit den Zugangsdaten im Design der Suite. Scheitert der Versand, wird der Benutzer nicht angelegt (RuntimeException).
     * $senden bekommt (E-Mail, Name, Mail-Array) – in Tests eine Attrappe. Gibt die ID zurück.
     */
    public function einladen(array $d, string $rolle, array $org, string $anmeldeUrl, ?callable $senden = null): int
    {
        $passwort = PasswortNeu::erzeugen(self::ERSTPASSWORT_LAENGE);
        $d = array_merge($d, ['passwort' => $passwort, 'passwort2' => $passwort]);
        $senden ??= static fn(string $an, string $name, array $mail) => Mail::senden($an, $name, $mail);
        $this->pdo->beginTransaction();
        try {
            $id = $this->anlegen($d, $rolle, true);
            $b = ['name' => trim((string)$d['name']), 'benutzername' => self::normalisiereName((string)$d['benutzername']), 'rolle' => $rolle];
            $senden(trim((string)$d['email']), $b['name'], self::willkommensMail($b, $org, $passwort, $anmeldeUrl));
            $this->pdo->commit();
            return $id;
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
    }

    /** Willkommensmail für neue Benutzer mit Organisations-ID, Benutzername und Erstpasswort (MailVorlage, Design der Suite). */
    public static function willkommensMail(array $b, array $org, string $passwort, string $anmeldeUrl): array
    {
        return [
            'betreff' => 'Ihr Zugang zur KI Business Suite – ' . $org['name'],
            'anrede' => 'Guten Tag ' . $b['name'] . ',',
            'text' => 'für Sie wurde ein Zugang zur KI Business Suite der Organisation „' . $org['name'] . '“ eingerichtet'
                . ($b['rolle'] === 'admin' ? ' – mit den Rechten eines Administrators' : '') . '. '
                . 'Mit den folgenden Angaben melden Sie sich an:',
            'angaben' => [
                ['Organisations-ID', (string)$org['kennung']],
                ['Benutzername', (string)$b['benutzername']],
                ['Erstpasswort', $passwort],
            ],
            'knopf' => ['text' => 'Jetzt anmelden', 'url' => $anmeldeUrl],
            'nachsatz' => 'Das Erstpasswort gilt nur für die erste Anmeldung: Danach werden Sie gebeten, ein eigenes Passwort festzulegen '
                . '(mindestens ' . self::MIN_PASSWORT . ' Zeichen, mit Ziffer oder Sonderzeichen). Geben Sie das Erstpasswort an niemanden weiter.' . "\n\n"
                . 'Haben Sie keinen Zugang erwartet? Dann wenden Sie sich bitte an die Administratoren Ihrer Organisation.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    /** Nach der Anmeldung mit dem Erstpasswort: eigenes Passwort festlegen (muss sich vom Erstpasswort unterscheiden). */
    public function erstesPasswortSetzen(int $id, string $neu, string $neu2): void
    {
        $stmt = $this->pdo->prepare('SELECT passwort_hash FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $hash = $stmt->fetchColumn();
        if ($hash === false) {
            throw new EingabeFehler('Benutzer nicht gefunden.');
        }
        self::pruefePasswort($neu, $neu2);
        if (password_verify($neu, (string)$hash)) {
            throw new EingabeFehler('Bitte ein neues Passwort wählen – nicht das Erstpasswort aus der E-Mail.');
        }
        $this->pdo->prepare('UPDATE kbs_benutzer SET passwort_hash = ?, passwort_wechseln = 0, neues_passwort_hash = NULL, neues_passwort_bis = NULL WHERE id = ? AND org_id = ?')
            ->execute([self::hash($neu), $id, $this->orgId]);
    }

    public function liste(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, benutzername, name, email, rolle, aktiv, letzte_anmeldung, profilbild, passwort_wechseln, apps_gesperrt, apps_frei, postfach_org, brief_online FROM kbs_benutzer WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        return Tresor::sortieren($stmt->fetchAll(), fn($b) => $b['name']);
    }

    public function nachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, org_id, benutzername, name, email, rolle, aktiv, letzte_anmeldung, profilbild, passwort_wechseln, apps_gesperrt, apps_frei, postfach_org, brief_online FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    private function aktiveAdmins(): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM kbs_benutzer WHERE org_id = ? AND rolle = 'admin' AND aktiv = 1");
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn();
    }

    /** Rolle und Aktiv-Status ändern; der letzte aktive Admin bleibt erhalten. */
    public function setzeRolleUndStatus(int $id, string $rolle, bool $aktiv): void
    {
        $b = $this->nachId($id) ?? throw new EingabeFehler('Benutzer nicht gefunden.');
        if (!in_array($rolle, ['admin', 'mitglied'], true)) {
            throw new EingabeFehler('Unbekannte Rolle.');
        }
        $verliertAdmin = $b['rolle'] === 'admin' && (int)$b['aktiv'] === 1 && ($rolle !== 'admin' || !$aktiv);
        if ($verliertAdmin && $this->aktiveAdmins() <= 1) {
            throw new EingabeFehler('Die Organisation braucht mindestens einen aktiven Administrator.');
        }
        if ($aktiv && (int)$b['aktiv'] !== 1) {
            $this->grenzePruefen();
        }
        $this->pdo->prepare('UPDATE kbs_benutzer SET rolle = ?, aktiv = ? WHERE id = ? AND org_id = ?')
            ->execute([$rolle, $aktiv ? 1 : 0, $id, $this->orgId]);
        if (!$aktiv) {
            (new BenutzerPostfach($this->pdo, $this->orgId))->entfernen($id); // kein Postfachpasswort für Deaktivierte
        }
    }

    /**
     * Administrator ändert die Angaben eines Benutzers (nicht das Passwort): name, email, benutzername, rolle, aktiv und
     * apps (Liste der erlaubten App-Schlüssel). Gesperrt werden die für die Organisation freigeschalteten Apps
     * ($orgApps, Apps::freigeschaltet()), die nicht angehakt sind; für Administratoren gilt die Sperre nicht.
     * Regeln: Benutzername eindeutig, mindestens ein aktiver Administrator, Höchstzahl aktiver Benutzer.
     */
    public function aendern(int $id, array $d, array $orgApps): void
    {
        $b = $this->nachId($id) ?? throw new EingabeFehler('Benutzer nicht gefunden.');
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new EingabeFehler('Bitte einen Namen angeben (höchstens 120 Zeichen).');
        }
        $email = trim((string)($d['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Bitte eine gültige E-Mail-Adresse angeben.');
        }
        $bn = self::normalisiereName((string)($d['benutzername'] ?? ''));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,59}$/', $bn)) {
            throw new EingabeFehler('Der Benutzername muss 3 bis 60 Zeichen lang sein und darf nur Kleinbuchstaben, Ziffern, Punkt, Binde- und Unterstrich enthalten.');
        }
        if ($bn !== $b['benutzername'] && self::nameVergeben($this->pdo, $this->orgId, $bn)) {
            throw new EingabeFehler("Der Benutzername „{$bn}“ ist schon vergeben. Bitte einen anderen wählen.");
        }
        $erlaubt = array_map('strval', (array)($d['apps'] ?? []));
        $gesperrt = implode(',', array_values(array_filter($orgApps, fn($a) => isset(Apps::SCHALTBAR[$a]) && !in_array($a, Apps::NUR_FREIGABE, true) && !in_array($a, $erlaubt, true))));
        // Freigaben für Apps, die der Organisation gerade fehlen, bleiben bestehen
        $frei = implode(',', array_values(array_filter(Apps::NUR_FREIGABE, fn($a) => in_array($a, $orgApps, true) ? in_array($a, $erlaubt, true) : in_array($a, Apps::aus($b['apps_frei'] ?? ''), true))));
        $this->pdo->beginTransaction();
        try {
            $this->setzeRolleUndStatus($id, (string)($d['rolle'] ?? $b['rolle']), !empty($d['aktiv']));
            $this->pdo->prepare('UPDATE kbs_benutzer SET name = ?, email = ?, benutzername = ?, apps_gesperrt = ?, apps_frei = ? WHERE id = ? AND org_id = ?')
                ->execute([Tresor::zu($this->orgId, $name), Tresor::zu($this->orgId, $email), $bn, $gesperrt, $frei, $id, $this->orgId]);
            // Neue Anmeldedaten kommen vom Administrator (über „Passwort vergessen“ könnte er das Konto übernehmen):
            // Das Postfach gibt der Benutzer dann selbst neu frei.
            if ($bn !== $b['benutzername'] || mb_strtolower($email) !== mb_strtolower((string)$b['email'])) {
                (new BenutzerPostfach($this->pdo, $this->orgId))->entfernen($id);
            }
            $this->pdo->commit();
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            if ($ex instanceof PDOException && $ex->getCode() === '23000') {
                throw new EingabeFehler("Der Benutzername „{$bn}“ ist schon vergeben. Bitte einen anderen wählen.");
            }
            throw $ex;
        }
    }

    /** @return array{funktion:string,telefon:string,termin_url:string,bild_in_mail:int} die Angaben für die Mailsignatur */
    public function signatur(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT funktion, telefon, termin_url, bild_in_mail FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $z = $stmt->fetch() ?: [];
        return ['funktion' => (string)($z['funktion'] ?? ''), 'telefon' => (string)($z['telefon'] ?? ''),
            'termin_url' => (string)($z['termin_url'] ?? ''), 'bild_in_mail' => (int)($z['bild_in_mail'] ?? 0)];
    }

    /** Eigene Angaben für die Mailsignatur; nur die Person selbst ändert sie (auch, ob ihr Profilbild in Mails erscheint). */
    public function signaturSpeichern(int $id, array $d): void
    {
        $zeile = static fn(string $feld, int $max): string => mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($d[$feld] ?? ''))), 0, $max);
        $termin = GeschaeftsMail::linkPruefen((string)($d['termin_url'] ?? ''), 'Terminlink');
        $werte = array_map(fn(string $w) => $w === '' ? null : Tresor::zu($this->orgId, $w), [$zeile('funktion', 100), $zeile('telefon', 50), $termin]);
        $this->pdo->prepare('UPDATE kbs_benutzer SET funktion = ?, telefon = ?, termin_url = ?, bild_in_mail = ? WHERE id = ? AND org_id = ?')
            ->execute([...$werte, (int)!empty($d['bild_in_mail']), $id, $this->orgId]);
    }

    /** Freigabe zum kostenpflichtigen Versand von Geschäftsbriefen über einen Briefdienst. */
    public function briefOnlineSetzen(int $id, bool $an): void
    {
        $this->pdo->prepare('UPDATE kbs_benutzer SET brief_online = ? WHERE id = ? AND org_id = ?')->execute([(int)$an, $id, $this->orgId]);
    }

    /** Freigabe des Org-Postfachs in der App Kommunikation (Administratoren haben es immer). */
    public function postfachOrgSetzen(int $id, bool $an): void
    {
        $this->pdo->prepare('UPDATE kbs_benutzer SET postfach_org = ? WHERE id = ? AND org_id = ?')->execute([(int)$an, $id, $this->orgId]);
    }

    /**
     * Administrator löscht einen Benutzer endgültig ($ichId = der angemeldete Administrator, der sich nicht selbst löschen kann;
     * der letzte aktive Administrator bleibt). Verweise in Fachdaten (verantwortlich, zuständig, Zeiten, Projektleitung …)
     * werden geleert, die Daten selbst bleiben; KI-Assistent-Verlauf, offene Freigaben und Profilbild entfallen.
     * Danach geht eine Abschiedsmail an die Person; scheitert nur der Versand, bleibt der Benutzer gelöscht und
     * die Methode gibt false zurück. $senden bekommt (E-Mail, Name, Mail-Array) – in Tests eine Attrappe.
     */
    public function loeschen(int $id, int $ichId, array $org, ?callable $senden = null): bool
    {
        $b = $this->nachId($id) ?? throw new EingabeFehler('Benutzer nicht gefunden.');
        if ($id === $ichId) {
            throw new EingabeFehler('Du kannst dich nicht selbst löschen. Das kann ein anderer Administrator eurer Organisation tun.');
        }
        if ($b['rolle'] === 'admin' && (int)$b['aktiv'] === 1 && $this->aktiveAdmins() <= 1) {
            throw new EingabeFehler('Die Organisation braucht mindestens einen aktiven Administrator.');
        }
        Profilbild::entfernen($this->pdo, $this->orgId, $id);
        Unterschrift::entfernen($this->pdo, $this->orgId, $id);
        AgentUpload::benutzerLoeschen($this->pdo, $this->orgId, $id);
        AgentMedien::benutzerLoeschen($this->pdo, $this->orgId, $id);
        Notizen::benutzerLoeschen($this->pdo, $this->orgId, $id);
        Tabellen::benutzerLoeschen($this->pdo, $this->orgId, $id);
        Dokumente::benutzerLoeschen($this->pdo, $this->orgId, $id);
        $this->pdo->beginTransaction();
        try {
            // Verweise ohne Fremdschlüssel (bzw. in älteren Datenbanken) selbst leeren
            $leeren = ['kbs_crm_chancen' => ['verantwortlich_id'], 'kbs_crm_aktivitaeten' => ['benutzer_id'], 'kbs_crm_historie' => ['benutzer_id'], 'kbs_aufgaben' => ['zustaendig_id'],
                'kbs_zeiten' => ['benutzer_id'], 'kbs_projekte' => ['leitung_id'], 'kbs_agil_projekte' => ['erstellt_von', 'geaendert_von'],
                'kbs_mkt_kampagnen' => ['erstellt_von'], 'kbs_fahrer' => ['benutzer_id'], 'kbs_fahrten' => ['erstellt_von'],
                'kbs_mitarbeiter' => ['benutzer_id'], 'kbs_abwesenheiten' => ['beantragt_von', 'entschieden_von'], 'kbs_lohnlaeufe' => ['erstellt_von'],
                'kbs_personal_dokumente' => ['hochgeladen_von'],
                'kbs_reisen' => ['benutzer_id', 'freigegeben_von', 'erstellt_von']];
            foreach ($leeren as $tabelle => $spalten) {
                foreach ($spalten as $spalte) {
                    $this->pdo->prepare("UPDATE $tabelle SET $spalte = NULL WHERE org_id = ? AND $spalte = ?")->execute([$this->orgId, $id]);
                }
            }
            foreach (['kbs_agent_nachrichten', 'kbs_agent_freigaben'] as $tabelle) {
                $this->pdo->prepare("DELETE FROM $tabelle WHERE org_id = ? AND benutzer_id = ?")->execute([$this->orgId, $id]);
            }
            Termine::benutzerLoeschen($this->pdo, $this->orgId, $id, $ichId);
            $this->pdo->prepare('DELETE FROM kbs_benutzer WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
            $this->pdo->commit();
        } catch (Throwable $ex) {
            $this->pdo->rollBack();
            throw $ex;
        }
        if (!filter_var(trim((string)$b['email']), FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $senden ??= static fn(string $an, string $name, array $mail) => Mail::senden($an, $name, $mail);
        try {
            $senden(trim((string)$b['email']), (string)$b['name'], self::abschiedsMail($b, $org));
            return true;
        } catch (Throwable $ex) {
            error_log('[KBS] Abschiedsmail nicht gesendet: ' . $ex->getMessage());
            return false;
        }
    }

    /** Abschiedsmail an einen gelöschten Benutzer (MailVorlage, Design der Suite). */
    public static function abschiedsMail(array $b, array $org): array
    {
        return [
            'betreff' => 'Ihr Zugang zur KI Business Suite wurde beendet – ' . $org['name'],
            'anrede' => 'Guten Tag ' . $b['name'] . ',',
            'text' => 'die Administratoren der Organisation „' . $org['name'] . '“ haben Ihren Zugang zur KI Business Suite beendet. '
                . 'Ihr Benutzerkonto „' . $b['benutzername'] . '“ wurde gelöscht; eine Anmeldung ist nicht mehr möglich.' . "\n\n"
                . 'Ihr persönliches Profil mit Profilbild und Ihr Gesprächsverlauf im KI-Assistenten wurden ebenfalls gelöscht. '
                . 'Die Geschäftsdaten der Organisation, an denen Sie mitgearbeitet haben, bleiben dort erhalten.',
            'nachsatz' => 'Vielen Dank für Ihre Mitarbeit und alles Gute für Ihren weiteren Weg!' . "\n\n"
                . 'Haben Sie Fragen dazu oder ist das ein Versehen? Dann wenden Sie sich bitte an die Administratoren Ihrer Organisation.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }

    public function passwortAendern(int $id, string $alt, string $neu, string $neu2): void
    {
        $stmt = $this->pdo->prepare('SELECT passwort_hash FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $hash = $stmt->fetchColumn();
        if ($hash === false || !password_verify($alt, (string)$hash)) {
            throw new EingabeFehler('Das bisherige Passwort ist falsch.');
        }
        self::pruefePasswort($neu, $neu2);
        $this->pdo->prepare('UPDATE kbs_benutzer SET passwort_hash = ?, passwort_wechseln = 0, neues_passwort_hash = NULL, neues_passwort_bis = NULL WHERE id = ? AND org_id = ?')
            ->execute([self::hash($neu), $id, $this->orgId]);
    }
}
