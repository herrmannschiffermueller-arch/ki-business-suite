<?php
declare(strict_types=1);

/**
 * App „Marketing“: E-Mail-Reachouts einer Organisation.
 *
 * Ablauf einer Kampagne: anlegen (Name, Briefing für den KI-Agenten, optional Vorlage mit Platzhaltern, Follow-up,
 * Öffnungs-Tracking) → Empfänger aus den Kontakten wählen oder per CSV importieren → Entwürfe je Empfänger erstellen
 * (MarketingAgent, der Wrapper um den KI-Assistenten; im lokalen Modus aus der Vorlage) → prüfen, bearbeiten, einzelne
 * auslassen → „Kampagne senden“ (in Schritten über das Postfach der Organisation, MarketingMail).
 * Nach dem Versand: CRM-Verlauf beim Kontakt, Abmeldelink mit Sperrliste, optional Öffnungen, „Antwort erhalten“
 * (beendet Follow-ups, auf Wunsch Verkaufschance) und Follow-ups nach X Tagen (bin/marketing-followups.php, Cron).
 *
 * Alle Abfragen sind auf die Organisation beschränkt; Texte und Adressen stehen verschlüsselt in der Datenbank.
 */
final class Marketing
{
    public const MAX_EMPFAENGER = 500;
    public const SENDEN_JE_SCHRITT = 10;
    public const PLATZHALTER = [
        '{anrede}' => 'Briefanrede, z. B. „Sehr geehrte Frau Müller“',
        '{vorname}' => 'Vorname', '{nachname}' => 'Nachname', '{name}' => 'voller Name bzw. Firmenname',
        '{firma}' => 'Firma des Empfängers', '{position}' => 'Position', '{organisation}' => 'Name eurer Organisation',
    ];
    public const STATUS = ['neu' => 'ohne Entwurf', 'entwurf' => 'Entwurf', 'ausgelassen' => 'ausgelassen', 'gesendet' => 'gesendet',
        'fehler' => 'Fehler', 'gesperrt' => 'abgemeldet'];
    public const KAMPAGNEN_STATUS = ['entwurf' => 'in Vorbereitung', 'versand' => 'wird gesendet', 'versendet' => 'versendet'];

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    // ---------- Kampagnen ----------

    public function kampagnen(): array
    {
        $stmt = $this->pdo->prepare("SELECT k.*,
                (SELECT COUNT(*) FROM kbs_mkt_empfaenger e WHERE e.kampagne_id = k.id) AS empfaenger,
                (SELECT COUNT(*) FROM kbs_mkt_empfaenger e WHERE e.kampagne_id = k.id AND e.status = 'gesendet') AS gesendet,
                (SELECT COUNT(*) FROM kbs_mkt_empfaenger e WHERE e.kampagne_id = k.id AND e.geoeffnet_am IS NOT NULL) AS geoeffnet,
                (SELECT COUNT(*) FROM kbs_mkt_empfaenger e WHERE e.kampagne_id = k.id AND e.geantwortet_am IS NOT NULL) AS geantwortet
            FROM kbs_mkt_kampagnen k WHERE k.org_id = ? ORDER BY k.erstellt_am DESC, k.id DESC");
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    public function kampagne(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mkt_kampagnen WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Legt eine Kampagne an oder ändert sie (nur in Vorbereitung). Gibt die ID zurück. */
    public function kampagneSpeichern(?int $id, array $d, int $benutzerId): int
    {
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw new EingabeFehler('Bitte einen Namen für die Kampagne angeben (höchstens 150 Zeichen).');
        }
        $w = ['name' => $name];
        foreach (['briefing' => 4000, 'betreff_vorlage' => 200, 'text_vorlage' => 8000, 'followup_betreff' => 200, 'followup_text' => 8000] as $feld => $max) {
            $w[$feld] = trim(str_replace("\r\n", "\n", (string)($d[$feld] ?? '')));
            if (mb_strlen($w[$feld]) > $max) {
                throw new EingabeFehler("Das Feld „{$feld}“ ist zu lang (höchstens {$max} Zeichen).");
            }
        }
        // Kampagnen mit Anlass (Bestandskunden): nie ein Follow-up oder Zählpixel, statt dessen die Anrufliste
        if ($id !== null && ($this->kampagne($id)['anlass'] ?? '') !== '') {
            unset($d['followup'], $d['tracking']);
            if ($w['betreff_vorlage'] === '' || $w['text_vorlage'] === '') {
                throw new EingabeFehler('Bitte Betreff und Text der Mail nicht leeren. Die Entwürfe entstehen daraus.');
            }
        }
        $tage = trim((string)($d['followup_tage'] ?? ''));
        $w['followup_tage'] = !empty($d['followup']) ? (int)$tage : null;
        if ($w['followup_tage'] !== null) {
            if ($w['followup_tage'] < 1 || $w['followup_tage'] > 60) {
                throw new EingabeFehler('Das Follow-up kann nach 1 bis 60 Tagen verschickt werden.');
            }
            if ($w['followup_text'] === '') {
                throw new EingabeFehler('Bitte den Text des Follow-ups angeben (Platzhalter wie {anrede} sind möglich).');
            }
        }
        $w['tracking'] = !empty($d['tracking']) ? 1 : 0;
        $w = Tresor::werteZu($this->orgId, 'kbs_mkt_kampagnen', $w);
        if ($id === null) {
            $w['erstellt_von'] = $benutzerId;
            $w['erstellt_am'] = date('Y-m-d H:i:s');
            $spalten = array_keys($w);
            $this->pdo->prepare('INSERT INTO kbs_mkt_kampagnen (org_id, ' . implode(', ', $spalten) . ') VALUES (?, ' . implode(', ', array_fill(0, count($spalten), '?')) . ')')
                ->execute([$this->orgId, ...array_values($w)]);
            return (int)$this->pdo->lastInsertId();
        }
        $this->bearbeitbar($id);
        $setze = implode(', ', array_map(fn($s) => "$s = ?", array_keys($w)));
        $this->pdo->prepare("UPDATE kbs_mkt_kampagnen SET $setze WHERE id = ? AND org_id = ?")->execute([...array_values($w), $id, $this->orgId]);
        return $id;
    }

    public function kampagneLoeschen(int $id): void
    {
        $this->bearbeitbar($id);
        $this->pdo->prepare('DELETE FROM kbs_mkt_kampagnen WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /** Die Kampagne, wenn sie noch in Vorbereitung ist – sonst EingabeFehler. */
    public function bearbeitbar(int $id): array
    {
        $k = $this->kampagne($id) ?? throw new EingabeFehler('Kampagne nicht gefunden.');
        if ($k['status'] !== 'entwurf') {
            throw new EingabeFehler('Die Kampagne wurde schon gesendet und lässt sich nicht mehr ändern.');
        }
        return $k;
    }

    // ---------- Empfänger ----------

    public function empfaenger(int $kampagneId, ?string $status = null): array
    {
        $sql = 'SELECT * FROM kbs_mkt_empfaenger WHERE org_id = ? AND kampagne_id = ?';
        $p = [$this->orgId, $kampagneId];
        if ($status !== null) {
            $sql .= ' AND status = ?';
            $p[] = $status;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY id');
        $stmt->execute($p);
        return $stmt->fetchAll();
    }

    public function empfaengerNachId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mkt_empfaenger WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Fügt Kontakte als Empfänger hinzu. Ohne E-Mail-Adresse, doppelt oder über dem Höchstwert wird übersprungen;
     * Adressen auf der Sperrliste kommen mit Status „gesperrt“ dazu. Gibt [hinzugefügt, übersprungen] zurück.
     */
    public function kontakteHinzufuegen(int $kampagneId, array $kontaktIds): array
    {
        $this->bearbeitbar($kampagneId);
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $vorhanden = array_map(fn($e) => mb_strtolower($e['email']), $this->empfaenger($kampagneId));
        $neu = 0;
        $weg = 0;
        foreach (array_unique(array_map('intval', $kontaktIds)) as $kid) {
            $k = $kontakte->nachId($kid);
            $email = $k ? mb_strtolower(trim((string)$k['email'])) : '';
            if ($k === null || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || in_array($email, $vorhanden, true)
                || count($vorhanden) >= self::MAX_EMPFAENGER) {
                $weg++;
                continue;
            }
            $this->pdo->prepare('INSERT INTO kbs_mkt_empfaenger (org_id, kampagne_id, kontakt_id, email, name, betreff, text, status, token) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $kampagneId, $kid, Tresor::zu($this->orgId, $email), Tresor::zu($this->orgId, Kontakte::name($k)),
                    Tresor::zu($this->orgId, ''), Tresor::zu($this->orgId, ''), $this->gesperrt($email) ? 'gesperrt' : 'neu', bin2hex(random_bytes(16))]);
            $vorhanden[] = $email;
            $neu++;
        }
        return [$neu, $weg];
    }

    /**
     * CSV-Zeilen (MarketingCsv::lesen) importieren: vorhandene Kontakte (gleiche E-Mail) werden genutzt, neue Personen
     * samt Firma angelegt, alle als Empfänger hinzugefügt. Gibt ['angelegt', 'vorhanden', 'empfaenger', 'fehler' => [...]] zurück.
     */
    public function csvImportieren(int $kampagneId, array $zeilen): array
    {
        $this->bearbeitbar($kampagneId);
        $kontakte = new Kontakte($this->pdo, $this->orgId);
        $nachMail = [];
        $firmen = [];
        foreach ($kontakte->liste('', '', '', 100000) as $k) {
            if ($k['email'] !== '') {
                $nachMail[mb_strtolower($k['email'])] ??= (int)$k['id'];
            }
            if ($k['typ'] === 'firma') {
                $firmen[mb_strtolower($k['firmenname'])] ??= (int)$k['id'];
            }
        }
        $ergebnis = ['angelegt' => 0, 'vorhanden' => 0, 'empfaenger' => 0, 'fehler' => []];
        $ids = [];
        foreach ($zeilen as $nr => $z) {
            $email = mb_strtolower(trim((string)($z['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $ergebnis['fehler'][] = 'Zeile ' . ($nr + 2) . ': keine gültige E-Mail-Adresse';
                continue;
            }
            if (isset($nachMail[$email])) {
                $ergebnis['vorhanden']++;
                $ids[] = $nachMail[$email];
                continue;
            }
            try {
                $firmaId = null;
                $firma = trim((string)($z['firma'] ?? ''));
                if ($firma !== '') {
                    $firmaId = $firmen[mb_strtolower($firma)] ?? null;
                    if ($firmaId === null) {
                        $firmaId = $firmen[mb_strtolower($firma)] = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => $firma]);
                    }
                }
                $nachname = trim((string)($z['nachname'] ?? ''));
                $id = $kontakte->speichern(null, [
                    'typ' => 'person', 'firma_id' => $firmaId, 'anrede' => (string)($z['anrede'] ?? ''), 'vorname' => (string)($z['vorname'] ?? ''),
                    'nachname' => $nachname !== '' ? $nachname : strstr($email, '@', true), 'position' => (string)($z['position'] ?? ''),
                    'email' => $email, 'telefon' => (string)($z['telefon'] ?? ''), 'notiz' => 'Aus CSV-Import (Marketing)',
                ]);
                $nachMail[$email] = $id;
                $ids[] = $id;
                $ergebnis['angelegt']++;
            } catch (EingabeFehler $ex) {
                $ergebnis['fehler'][] = 'Zeile ' . ($nr + 2) . ': ' . $ex->getMessage();
            }
        }
        [$ergebnis['empfaenger']] = $this->kontakteHinzufuegen($kampagneId, $ids);
        return $ergebnis;
    }

    public function empfaengerEntfernen(int $id): void
    {
        $e = $this->empfaengerNachId($id) ?? throw new EingabeFehler('Empfänger nicht gefunden.');
        $this->bearbeitbar((int)$e['kampagne_id']);
        $this->pdo->prepare('DELETE FROM kbs_mkt_empfaenger WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    /** Entwurf eines Empfängers speichern (bearbeitet oder vom Agenten erstellt); $auslassen nimmt ihn vom Versand aus. */
    public function entwurfSpeichern(int $id, string $betreff, string $text, bool $auslassen = false): void
    {
        $e = $this->empfaengerNachId($id) ?? throw new EingabeFehler('Empfänger nicht gefunden.');
        $this->bearbeitbar((int)$e['kampagne_id']);
        if ($e['status'] === 'gesperrt') {
            throw new EingabeFehler('Diese Adresse hat sich abgemeldet und wird nicht angeschrieben.');
        }
        $betreff = trim(preg_replace('/[\r\n\t]+/', ' ', $betreff));
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($betreff === '' || mb_strlen($betreff) > 200 || $text === '' || mb_strlen($text) > 10000) {
            throw new EingabeFehler('Bitte Betreff (höchstens 200 Zeichen) und Text (höchstens 10.000 Zeichen) angeben.');
        }
        $this->pdo->prepare('UPDATE kbs_mkt_empfaenger SET betreff = ?, text = ?, status = ? WHERE id = ? AND org_id = ?')
            ->execute([Tresor::zu($this->orgId, $betreff), Tresor::zu($this->orgId, $text), $auslassen ? 'ausgelassen' : 'entwurf', $id, $this->orgId]);
    }

    /** Entwurf eines Empfängers aus der Vorlage der Kampagne (lokaler Modus ohne KI). */
    public function entwurfAusVorlage(array $kampagne, array $empfaenger): array
    {
        if (trim($kampagne['betreff_vorlage']) === '' || trim($kampagne['text_vorlage']) === '') {
            throw new EingabeFehler('Ohne KI-Modell entstehen die Entwürfe aus der Vorlage – bitte Betreff und Text der Vorlage ausfüllen.');
        }
        return ['betreff' => $this->einsetzen($kampagne['betreff_vorlage'], $empfaenger), 'text' => $this->einsetzen($kampagne['text_vorlage'], $empfaenger)];
    }

    /** Werte der Platzhalter für einen Empfänger (aus dem Kontakt, sonst aus dem gespeicherten Namen). */
    public function platzhalterWerte(array $empfaenger): array
    {
        $k = $empfaenger['kontakt_id'] ? (new Kontakte($this->pdo, $this->orgId))->nachId((int)$empfaenger['kontakt_id']) : null;
        $org = (new Organisationen($this->pdo))->nachId($this->orgId);
        $firma = '';
        if ($k !== null) {
            $firma = $k['typ'] === 'firma' ? $k['firmenname'] : (string)(($k['firma_id'] ? (new Kontakte($this->pdo, $this->orgId))->nachId((int)$k['firma_id'])['firmenname'] ?? '' : ''));
        }
        $vorname = $k['vorname'] ?? '';
        $nachname = $k['nachname'] ?? '';
        $anrede = match ($k['anrede'] ?? '') {
            'Frau' => 'Sehr geehrte Frau ' . $nachname,
            'Herr' => 'Sehr geehrter Herr ' . $nachname,
            default => ($k !== null && $k['typ'] === 'person' && trim($vorname . $nachname) !== '') ? 'Guten Tag ' . trim($vorname . ' ' . $nachname) : 'Sehr geehrte Damen und Herren',
        };
        return ['{anrede}' => $anrede, '{vorname}' => $vorname, '{nachname}' => $nachname, '{name}' => (string)$empfaenger['name'],
            '{firma}' => $firma, '{position}' => $k['position'] ?? '', '{organisation}' => (string)($org['name'] ?? '')];
    }

    public function einsetzen(string $vorlage, array $empfaenger): string
    {
        return strtr($vorlage, $this->platzhalterWerte($empfaenger));
    }

    // ---------- Sperrliste ----------

    private function emailHash(string $email): string
    {
        return Krypto::hmac('mkt-sperre|' . $this->orgId . '|' . mb_strtolower(trim($email)));
    }

    public function gesperrt(string $email): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM kbs_mkt_sperrliste WHERE org_id = ? AND email_hash = ?');
        $stmt->execute([$this->orgId, $this->emailHash($email)]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Welche dieser Adressen stehen auf der Sperrliste?
     * @param list<string> $emails
     * @return list<string>
     */
    public function gesperrteAus(array $emails): array
    {
        $treffer = [];
        foreach (array_chunk($emails, 500) as $teil) {
            $hashes = [];
            foreach ($teil as $email) {
                $hashes[$this->emailHash($email)][] = $email;
            }
            $stmt = $this->pdo->prepare('SELECT email_hash FROM kbs_mkt_sperrliste WHERE org_id = ? AND email_hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')');
            $stmt->execute([$this->orgId, ...array_keys($hashes)]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $h) {
                array_push($treffer, ...$hashes[$h]);
            }
        }
        return $treffer;
    }

    /** Adresse sperren; offene Empfänger mit dieser Adresse werden ebenfalls gesperrt. */
    public function sperren(string $email, string $grund = 'abgemeldet'): void
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Bitte eine gültige E-Mail-Adresse angeben.');
        }
        $this->pdo->prepare('INSERT IGNORE INTO kbs_mkt_sperrliste (org_id, email_hash, email, grund, erstellt_am) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $this->emailHash($email), Tresor::zu($this->orgId, $email), $grund === 'manuell' ? 'manuell' : 'abgemeldet', date('Y-m-d H:i:s')]);
        (new Werbestatus($this->pdo, $this->orgId))->ausSperrliste($email, 'widersprochen', $grund === 'manuell' ? 'Von Hand auf die Sperrliste gesetzt' : 'Abmeldelink in einer Mail');
        $stmt = $this->pdo->prepare("SELECT id, email FROM kbs_mkt_empfaenger WHERE org_id = ? AND status IN ('neu','entwurf','ausgelassen','fehler')");
        $stmt->execute([$this->orgId]);
        foreach ($stmt->fetchAll() as $e) {
            if (mb_strtolower($e['email']) === $email) {
                $this->pdo->prepare("UPDATE kbs_mkt_empfaenger SET status = 'gesperrt' WHERE id = ?")->execute([(int)$e['id']]);
            }
        }
    }

    public function sperrliste(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM kbs_mkt_sperrliste WHERE org_id = ? ORDER BY erstellt_am DESC');
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll();
    }

    /** Sperre aufheben: Der Werbestatus ist danach ungeklärt, eine frühere Einwilligung lebt nicht wieder auf. */
    public function entsperren(int $id): void
    {
        $stmt = $this->pdo->prepare('SELECT email FROM kbs_mkt_sperrliste WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $email = $stmt->fetchColumn();
        if ($email === false) {
            return;
        }
        (new Werbestatus($this->pdo, $this->orgId))->ausSperrliste((string)$email, 'ungeklaert', 'Sperre aufgehoben');
        $this->pdo->prepare('DELETE FROM kbs_mkt_sperrliste WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
    }

    // ---------- Versand ----------

    /**
     * Startet den Versand: verlangt die Bestätigung der Einwilligungen, mindestens einen Entwurf und ein Postfach.
     * Danach ist die Kampagne nicht mehr änderbar.
     */
    public function versandStarten(int $kampagneId, bool $einwilligung): void
    {
        $this->bearbeitbar($kampagneId);
        if (!$einwilligung) {
            throw new EingabeFehler('Bitte bestätige, dass für alle Empfänger eine Einwilligung vorliegt oder eine bestehende Kundenbeziehung (§ 7 UWG).');
        }
        if ($this->empfaenger($kampagneId, 'entwurf') === []) {
            throw new EingabeFehler('Es gibt keinen Entwurf zum Senden.');
        }
        if ($this->empfaenger($kampagneId, 'neu') !== []) {
            throw new EingabeFehler('Für einige Empfänger fehlt noch ein Entwurf – bitte erstellen oder die Empfänger entfernen.');
        }
        MarketingMail::konfig($this->org());
        $this->pdo->prepare("UPDATE kbs_mkt_kampagnen SET status = 'versand' WHERE id = ? AND org_id = ? AND status = 'entwurf'")->execute([$kampagneId, $this->orgId]);
    }

    /**
     * Sendet die nächsten Entwürfe der Kampagne (höchstens SENDEN_JE_SCHRITT). Gibt ['gesendet', 'fehler', 'offen'] zurück;
     * sind keine Entwürfe mehr offen, ist die Kampagne „versendet“.
     */
    public function sendenSchritt(int $kampagneId, ?int $jetzt = null): array
    {
        $k = $this->kampagne($kampagneId) ?? throw new EingabeFehler('Kampagne nicht gefunden.');
        if ($k['status'] !== 'versand') {
            throw new EingabeFehler('Die Kampagne wird gerade nicht gesendet.');
        }
        if (Datensicherung::pausiert($this->orgId)) {
            throw new EingabeFehler('Der Versand ist nach einer Datensicherung angehalten. Ein Administrator schaltet ihn unter Einstellungen → Datensicherung wieder ein.');
        }
        $org = $this->org();
        $konfig = MarketingMail::konfig($org);
        $absender = $this->absenderName($k);
        $gesendet = 0;
        $fehler = 0;
        foreach (array_slice($this->empfaenger($kampagneId, 'entwurf'), 0, self::SENDEN_JE_SCHRITT) as $e) {
            // Sofort umstellen, damit ein zweiter Aufruf dieselbe Mail nicht noch einmal sendet.
            $upd = $this->pdo->prepare("UPDATE kbs_mkt_empfaenger SET status = 'fehler' WHERE id = ? AND status = 'entwurf'");
            $upd->execute([(int)$e['id']]);
            if ($upd->rowCount() !== 1) {
                continue;
            }
            $verbot = $this->versandVerbot($k, $org, $e['email']);
            if ($verbot !== null) {
                $this->pdo->prepare('UPDATE kbs_mkt_empfaenger SET status = ?, fehler = ? WHERE id = ?')
                    ->execute([$verbot, $verbot === 'ausgelassen' ? Tresor::zu($this->orgId, 'Nicht gesendet: Werbestatus ungeklärt') : null, (int)$e['id']]);
                continue;
            }
            try {
                MarketingMail::senden($konfig, $org, $absender, $e, $e['betreff'], $e['text'], (bool)$k['tracking'], (int)$k['erstellt_von']);
                $this->pdo->prepare("UPDATE kbs_mkt_empfaenger SET status = 'gesendet', gesendet_am = ?, fehler = NULL WHERE id = ?")
                    ->execute([date('Y-m-d H:i:s', $jetzt ?? time()), (int)$e['id']]);
                $this->verlauf($e, 'Marketing-Mail „' . $e['betreff'] . '“ (Kampagne „' . $k['name'] . '“) gesendet.', (int)$k['erstellt_von']);
                $gesendet++;
                $this->pauseMerken($k, $org, $e, $jetzt ?? time());
            } catch (Throwable $ex) {
                $this->pdo->prepare('UPDATE kbs_mkt_empfaenger SET fehler = ? WHERE id = ?')->execute([Tresor::zu($this->orgId, mb_substr($ex->getMessage(), 0, 500)), (int)$e['id']]);
                $fehler++;
            }
        }
        $offen = count($this->empfaenger($kampagneId, 'entwurf'));
        if ($offen === 0) {
            $this->pdo->prepare("UPDATE kbs_mkt_kampagnen SET status = 'versendet', gesendet_am = ? WHERE id = ? AND org_id = ?")
                ->execute([date('Y-m-d H:i:s', $jetzt ?? time()), $kampagneId, $this->orgId]);
        }
        return ['gesendet' => $gesendet, 'fehler' => $fehler, 'offen' => $offen];
    }

    /**
     * Letzte Prüfung unmittelbar vor jeder Mail; gibt den Status zurück, den der Empfänger statt der Mail bekommt, oder null.
     * Bestandskunden-Kampagnen brauchen eine Einwilligung oder die Bestandskunden-Ausnahme, auch wenn der Pilot inzwischen aus ist.
     */
    private function versandVerbot(array $kampagne, array $org, string $email): ?string
    {
        if ($this->gesperrt($email)) {
            return 'gesperrt';
        }
        if ($kampagne['anlass'] === '' && !Bestandskunden::pilot($org)) {
            return null;
        }
        $status = (new Werbestatus($this->pdo, $this->orgId))->status('mail', $email);
        return match (true) {
            $status === 'widersprochen' => 'gesperrt',
            $status === 'ungeklaert' && $kampagne['anlass'] !== '' => 'ausgelassen',
            default => null,
        };
    }

    /** Für die Bestandskunden-Vorschläge: Der Kunde wurde gerade angeschrieben. */
    private function pauseMerken(array $kampagne, array $org, array $empfaenger, int $jetzt): void
    {
        if ($empfaenger['kontakt_id'] && ($kampagne['anlass'] !== '' || Bestandskunden::pilot($org))) {
            (new Bestandskunden($this->pdo, $this->orgId))->angeschrieben((int)$empfaenger['kontakt_id'], date('Y-m-d H:i:s', $jetzt));
        }
    }

    /** Gescheiterte Mails einer laufenden oder versendeten Kampagne erneut einreihen. */
    public function fehlerWiederholen(int $kampagneId): int
    {
        $k = $this->kampagne($kampagneId) ?? throw new EingabeFehler('Kampagne nicht gefunden.');
        if ($k['status'] === 'entwurf') {
            return 0;
        }
        $stmt = $this->pdo->prepare("UPDATE kbs_mkt_empfaenger SET status = 'entwurf' WHERE org_id = ? AND kampagne_id = ? AND status = 'fehler'");
        $stmt->execute([$this->orgId, $kampagneId]);
        if ($stmt->rowCount() > 0) {
            $this->pdo->prepare("UPDATE kbs_mkt_kampagnen SET status = 'versand' WHERE id = ? AND org_id = ?")->execute([$kampagneId, $this->orgId]);
        }
        return $stmt->rowCount();
    }

    /** Antwort erhalten: beendet das Follow-up für diesen Empfänger und vermerkt es im CRM-Verlauf. */
    public function antwortErhalten(int $empfaengerId, int $benutzerId): bool
    {
        $e = $this->empfaengerNachId($empfaengerId) ?? throw new EingabeFehler('Empfänger nicht gefunden.');
        if ($e['status'] !== 'gesendet' || $e['geantwortet_am'] !== null) {
            return false;
        }
        $k = $this->kampagne((int)$e['kampagne_id']);
        $this->pdo->prepare('UPDATE kbs_mkt_empfaenger SET geantwortet_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $empfaengerId]);
        $this->verlauf($e, 'Antwort auf die Marketing-Kampagne „' . ($k['name'] ?? '') . '“ erhalten.', $benutzerId);
        return true;
    }

    /** Verkaufschance zum Empfänger anlegen (App CRM). Gibt ihre ID zurück. */
    public function chanceAnlegen(int $empfaengerId, int $benutzerId): int
    {
        $e = $this->empfaengerNachId($empfaengerId) ?? throw new EingabeFehler('Empfänger nicht gefunden.');
        if (!$e['kontakt_id']) {
            throw new EingabeFehler('Der Empfänger ist kein Kontakt mehr – bitte die Verkaufschance im CRM anlegen.');
        }
        $k = $this->kampagne((int)$e['kampagne_id']);
        $id = (new Crm($this->pdo, $this->orgId))->speichern(null, ['titel' => mb_substr(($k['name'] ?? 'Marketing') . ' – ' . $e['name'], 0, 190),
            'kontakt_id' => (int)$e['kontakt_id'], 'phase' => 'neu', 'verantwortlich_id' => $benutzerId,
            'notiz' => 'Aus der Marketing-Kampagne „' . ($k['name'] ?? '') . '“.']);
        $this->pdo->prepare('UPDATE kbs_mkt_empfaenger SET chance_id = ? WHERE id = ? AND org_id = ?')->execute([$id, $empfaengerId, $this->orgId]);
        $this->antwortErhalten($empfaengerId, $benutzerId);
        return $id;
    }

    /** Öffnung über das Zählpixel (öffentlich, ohne Anmeldung): nur die erste zählt, nur bei Kampagnen mit Tracking. */
    public static function oeffnungMerken(PDO $pdo, string $token): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return;
        }
        // Nach dem Vertragsende (Organisation „beendet“) ändert das Zählpixel nichts mehr.
        $pdo->prepare("UPDATE kbs_mkt_empfaenger e JOIN kbs_mkt_kampagnen k ON k.id = e.kampagne_id
            JOIN kbs_organisationen o ON o.id = e.org_id AND o.freigabe_status <> 'beendet' SET e.geoeffnet_am = ?
            WHERE e.token = ? AND e.geoeffnet_am IS NULL AND k.tracking = 1")->execute([date('Y-m-d H:i:s'), $token]);
    }

    /** Empfänger zum Token des Abmeldelinks (öffentlich) mit org_id, oder null. */
    public static function nachToken(PDO $pdo, string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT e.*, o.name AS org_name FROM kbs_mkt_empfaenger e JOIN kbs_organisationen o ON o.id = e.org_id WHERE e.token = ?');
        $stmt->execute([$token]);
        return $stmt->fetch() ?: null;
    }

    /** Abmelden über den Link in der Mail: Adresse auf die Sperrliste der Organisation, Verlauf beim Kontakt. */
    public static function abmelden(PDO $pdo, string $token): ?array
    {
        $e = self::nachToken($pdo, $token);
        if ($e === null) {
            return null;
        }
        $m = new self($pdo, (int)$e['org_id']);
        if (!$m->gesperrt($e['email'])) {
            $m->sperren($e['email']);
            $m->verlauf($e, 'Hat sich von Marketing-Mails abgemeldet.', null);
            try { // eigene Workflows (öffentlich, ohne Benutzer); ein Fehler darf die Abmeldung nie stören
                WorkflowAusloeser::ereignis($pdo, (int)$e['org_id'], 'marketing_abmeldung', (int)$e['id'], null);
            } catch (Throwable $ex) {
                error_log('[KBS] Eigene Workflows (Abmeldung) gescheitert: ' . $ex->getMessage());
            }
        }
        return $e;
    }

    /**
     * Auswertung einer Kampagne als ein Satz, z. B. „42 gesendet, 5 Antworten (12 %), 2 Abmeldungen, 1 Versandfehler, 18 Öffnungen (nur erste Öffnung)“.
     * Abmeldungen: gesendete Empfänger, deren Adresse sich abgemeldet hat. Öffnungen zählen nur bei Kampagnen mit Tracking.
     */
    public function auswertung(array $k): string
    {
        $abgemeldet = [];
        foreach ($this->sperrliste() as $s) {
            if ($s['grund'] === 'abgemeldet') {
                $abgemeldet[mb_strtolower(trim((string)$s['email']))] = true;
            }
        }
        $g = $a = $ab = $f = $o = 0;
        foreach ($this->empfaenger((int)$k['id']) as $e) {
            if ($e['status'] === 'fehler') {
                $f++;
            }
            if ($e['status'] !== 'gesendet') {
                continue;
            }
            $g++;
            $a += $e['geantwortet_am'] !== null ? 1 : 0;
            $o += $e['geoeffnet_am'] !== null ? 1 : 0;
            $ab += isset($abgemeldet[mb_strtolower(trim((string)$e['email']))]) ? 1 : 0;
        }
        $n = fn(int $z, string $eins, string $mehr) => $z . ' ' . ($z === 1 ? $eins : $mehr);
        $teile = [$g . ' gesendet', $n($a, 'Antwort', 'Antworten') . ($g > 0 ? ' (' . (int)round($a / $g * 100) . ' %)' : ''),
            $n($ab, 'Abmeldung', 'Abmeldungen'), $n($f, 'Versandfehler', 'Versandfehler'),
            (int)$k['tracking'] === 1 ? $n($o, 'Öffnung', 'Öffnungen') . ' (nur erste Öffnung)' : 'Öffnungen werden nicht gezählt'];
        return implode(', ', $teile);
    }

    // ---------- Follow-ups ----------

    /**
     * Verschickt fällige Follow-ups aller Organisationen (Cron): an gesendete Empfänger ohne Antwort und ohne Abmeldung,
     * deren Mail mindestens followup_tage alt ist. Der Text kommt aus der beim Versand freigegebenen Vorlage.
     * Gibt [gesendet, gescheitert] zurück.
     */
    public static function followupsSenden(PDO $pdo, ?int $jetzt = null): array
    {
        $jetzt ??= time();
        // Nur freigegebene Organisationen (nicht wartend, gesperrt oder nach dem Vertragsende beendet).
        $stmt = $pdo->query("SELECT e.id, e.org_id, k.followup_tage, e.gesendet_am FROM kbs_mkt_empfaenger e JOIN kbs_mkt_kampagnen k ON k.id = e.kampagne_id
            JOIN kbs_organisationen o ON o.id = e.org_id AND o.freigabe_status = 'freigegeben'
            WHERE k.status = 'versendet' AND k.followup_tage IS NOT NULL AND e.status = 'gesendet' AND e.geantwortet_am IS NULL AND e.followup_am IS NULL");
        $ok = 0;
        $fehler = 0;
        foreach ($stmt->fetchAll() as $z) {
            if (strtotime((string)$z['gesendet_am']) + (int)$z['followup_tage'] * 86400 > $jetzt) {
                continue;
            }
            if (Datensicherung::pausiert((int)$z['org_id'])) {
                continue;
            }
            $m = new self($pdo, (int)$z['org_id']);
            try {
                $m->followupSenden((int)$z['id'], $jetzt) && $ok++;
            } catch (Throwable $ex) {
                $fehler++;
                error_log('[KBS] Follow-up für Empfänger ' . $z['id'] . ' nicht gesendet: ' . $ex->getMessage());
                @file_put_contents(KBS_WURZEL . '/daten/fehler.log', date('c') . ' Follow-up für Empfänger ' . $z['id'] . ' nicht gesendet: ' . $ex->getMessage() . "\n", FILE_APPEND);
            }
        }
        return [$ok, $fehler];
    }

    private function followupSenden(int $empfaengerId, int $jetzt): bool
    {
        $e = $this->empfaengerNachId($empfaengerId);
        $k = $e ? $this->kampagne((int)$e['kampagne_id']) : null;
        $org = $this->org();
        if ($e === null || $k === null || !Apps::an($org, 'marketing')) {
            return false;
        }
        // Zuerst vormerken: kein zweites Follow-up, auch wenn der Versand scheitert (Fehler steht im Protokoll).
        $upd = $this->pdo->prepare('UPDATE kbs_mkt_empfaenger SET followup_am = ? WHERE id = ? AND followup_am IS NULL');
        $upd->execute([date('Y-m-d H:i:s', $jetzt), $empfaengerId]);
        if ($upd->rowCount() !== 1 || $this->versandVerbot($k, $org, $e['email']) !== null) {
            return false;
        }
        $betreff = trim($k['followup_betreff']) !== '' ? $this->einsetzen($k['followup_betreff'], $e) : 'Re: ' . $e['betreff'];
        MarketingMail::senden(MarketingMail::konfig($org), $org, $this->absenderName($k), $e, $betreff, $this->einsetzen($k['followup_text'], $e), (bool)$k['tracking'], (int)$k['erstellt_von']);
        $this->pauseMerken($k, $org, $e, $jetzt);
        $this->verlauf($e, 'Follow-up „' . $betreff . '“ (Kampagne „' . $k['name'] . '“) gesendet.', (int)$k['erstellt_von']);
        return true;
    }

    // ---------- Hilfen ----------

    public function org(): array
    {
        return (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
    }

    /** Name für den Gruß: wer die Kampagne angelegt hat, sonst leer (dann nur die Organisation). */
    private function absenderName(array $kampagne): string
    {
        $b = $kampagne['erstellt_von'] ? (new Benutzer($this->pdo, $this->orgId))->nachId((int)$kampagne['erstellt_von']) : null;
        return (string)($b['name'] ?? '');
    }

    /** Eintrag im CRM-Verlauf des Kontakts (falls der Empfänger ein Kontakt ist). */
    private function verlauf(array $empfaenger, string $text, ?int $benutzerId): void
    {
        if (!$empfaenger['kontakt_id']) {
            return;
        }
        try {
            $this->pdo->prepare('INSERT INTO kbs_crm_aktivitaeten (org_id, chance_id, kontakt_id, art, `text`, zeitpunkt, benutzer_id) VALUES (?, NULL, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, (int)$empfaenger['kontakt_id'], 'mail', Tresor::zu($this->orgId, $text), date('Y-m-d H:i:s'), $benutzerId ?: null]);
        } catch (PDOException) {
            // Kontakt inzwischen gelöscht – der Versand zählt trotzdem.
        }
    }
}
