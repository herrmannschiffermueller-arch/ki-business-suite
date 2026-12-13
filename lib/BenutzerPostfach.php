<?php
declare(strict_types=1);

/**
 * Firmenpostfach je Benutzer. Immer verfügbar (App „Kommunikation“); ob auch der KI-Assistent hineinsehen darf,
 * regelt der Baustein „Postfächer“ (AgentBausteine).
 *
 * - Der Administrator hinterlegt einmal Mail-Domain und Server (kbs_organisationen.mail_server) sowie Schreibstil und
 *   Grußformel. Je Benutzer gilt die gespeicherte Adresse, sonst der Vorschlag vorname.nachname@domain.
 * - Jeder Benutzer speichert selbst sein Passwort (kbs_mail_zugaenge, mit Krypto verschlüsselt). Es verlässt den Server
 *   nur Richtung IMAP und SMTP, steht in keinem Export und wird gelöscht, sobald sich Server oder Konto ändern.
 */
final class BenutzerPostfach
{
    public const GRUSS = 'Mit freundlichen Grüßen';
    public const MAX_STIL = 500;

    /** Für Tests: überschreibt Mail::modus() bei der Frage, ob der Webspace selbst senden darf. */
    public static ?string $mailModus = null;

    public function __construct(private PDO $pdo, private int $orgId)
    {
    }

    /** vorname.nachname@domain aus dem Namen, '' wenn sich daraus keine brauchbare Adresse ergibt. */
    public static function adressvorschlag(string $name, string $domain): string
    {
        $teile = [];
        foreach (preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $wort) {
            // Titel und Abkürzungen (Dr., Prof., Dipl.-Ing., J.)
            if (str_ends_with($wort, '.') || preg_match('/^(dr|prof|mag|dipl-ing)$/i', $wort)) {
                continue;
            }
            $w = strtr(mb_strtolower($wort), [
                'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'æ' => 'ae', 'ø' => 'oe', 'å' => 'a', 'œ' => 'oe',
                'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ą' => 'a', 'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ď' => 'd', 'đ' => 'd',
                'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'ę' => 'e', 'ě' => 'e', 'ğ' => 'g', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ı' => 'i',
                'ł' => 'l', 'ľ' => 'l', 'ñ' => 'n', 'ń' => 'n', 'ň' => 'n', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ő' => 'o',
                'ř' => 'r', 'ś' => 's', 'š' => 's', 'ş' => 's', 'ť' => 't', 'ţ' => 't', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ů' => 'u', 'ű' => 'u',
                'ý' => 'y', 'ÿ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z', "'" => '', '’' => '',
            ]);
            if (!preg_match('/^[a-z0-9-]*$/', $w)) {
                return ''; // andere Schrift: lieber keinen halben Vorschlag
            }
            if (($w = trim($w, '-')) !== '') {
                $teile[] = $w;
            }
        }
        if ($teile === []) {
            return '';
        }
        $lokal = count($teile) === 1 ? $teile[0] : $teile[0] . '.' . $teile[count($teile) - 1];
        return strlen($lokal) <= 64 ? $lokal . '@' . $domain : '';
    }

    private function organisation(): array
    {
        return (new Organisationen($this->pdo))->nachId($this->orgId) ?? throw new RuntimeException('Organisation fehlt.');
    }

    /** @return ?array{domain:string,imap_host:string,smtp_host:string,smtp_port:int,sicherheit:string} */
    public function server(): ?array
    {
        $roh = $this->organisation()['mail_server'] ?? null;
        $d = $roh ? json_decode((string)$roh, true) : null;
        return is_array($d) ? $d : null;
    }

    /** Ändert sich etwas, werden alle gespeicherten Passwörter gelöscht: Sie dürfen nie an einen anderen Server gehen. */
    public function serverSpeichern(array $d): void
    {
        $domain = mb_strtolower(trim((string)($d['domain'] ?? '')));
        if (!preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $domain) || strlen($domain) > 190) {
            throw new EingabeFehler('Bitte die Mail-Domain angeben, z. B. ihre-firma.de.');
        }
        $w = ['domain' => $domain];
        foreach (['imap_host' => 'IMAP', 'smtp_host' => 'SMTP'] as $feld => $art) {
            $host = strtolower(trim((string)($d[$feld] ?? '')));
            if (preg_match('/(^|\.)(office365|outlook)\.com$/', $host)) {
                throw new EingabeFehler('Microsoft 365 wird noch nicht unterstützt: Microsoft lässt die Anmeldung mit Passwort nicht mehr zu.');
            }
            AgentBausteine::serverPruefen($host, $art);
            $w[$feld] = $host;
        }
        $w['smtp_port'] = (int)($d['smtp_port'] ?? 0);
        if (!in_array($w['smtp_port'], MarketingMail::PORTS, true)) {
            throw new EingabeFehler('Erlaubte Ports: ' . implode(', ', MarketingMail::PORTS) . '.');
        }
        $w['sicherheit'] = (string)($d['sicherheit'] ?? '');
        if (!in_array($w['sicherheit'], ['tls', 'ssl'], true)) {
            throw new EingabeFehler('Bitte eine Verschlüsselung wählen: STARTTLS oder SSL/TLS.');
        }
        $alt = $this->server();
        if ($alt === $w) {
            return;
        }
        $this->alleEntfernen();
        if ($alt !== null && $alt['domain'] !== $w['domain']) {
            $this->pdo->prepare('UPDATE kbs_benutzer SET mail_adresse = NULL WHERE org_id = ?')->execute([$this->orgId]);
        }
        $this->pdo->prepare('UPDATE kbs_organisationen SET mail_server = ? WHERE id = ?')->execute([json_encode($w), $this->orgId]);
    }

    /** @return array{stil:string,gruss:string} */
    public function stil(): array
    {
        $org = $this->organisation();
        return ['stil' => (string)($org['mail_stil'] ?? ''), 'gruss' => (string)($org['mail_gruss'] ?? '') ?: self::GRUSS];
    }

    public function stilSpeichern(string $stil, string $gruss): void
    {
        $stil = trim(str_replace("\r\n", "\n", $stil));
        $gruss = trim((string)preg_replace('/\s+/u', ' ', $gruss));
        if (mb_strlen($stil) > self::MAX_STIL) {
            throw new EingabeFehler('Der Schreibstil darf höchstens ' . self::MAX_STIL . ' Zeichen haben.');
        }
        if (mb_strlen($gruss) > 100) {
            throw new EingabeFehler('Die Grußformel darf höchstens 100 Zeichen haben.');
        }
        $this->pdo->prepare('UPDATE kbs_organisationen SET mail_stil = ?, mail_gruss = ? WHERE id = ?')
            ->execute([$stil !== '' ? $stil : null, $gruss !== '' ? $gruss : null, $this->orgId]);
    }

    /** @return array<int, array{id:int,name:string,adresse:string,fest:bool,aktiv:bool}> alle Benutzer der Organisation, je ID */
    private function adressen(): array
    {
        $domain = $this->server()['domain'] ?? '';
        $stmt = $this->pdo->prepare('SELECT id, name, mail_adresse, aktiv FROM kbs_benutzer WHERE org_id = ? ORDER BY id');
        $stmt->execute([$this->orgId]);
        $liste = [];
        foreach ($stmt->fetchAll() as $z) {
            $fest = (string)($z['mail_adresse'] ?? '');
            $liste[(int)$z['id']] = ['id' => (int)$z['id'], 'name' => (string)$z['name'], 'aktiv' => (int)$z['aktiv'] === 1, 'fest' => $fest !== '',
                'adresse' => $fest !== '' ? $fest : ($domain !== '' ? self::adressvorschlag((string)$z['name'], $domain) : '')];
        }
        return $liste;
    }

    /** Gespeicherte Adresse, sonst der Vorschlag ('' ohne Servereinstellungen oder brauchbaren Namen). */
    public function adresse(int $benutzerId): string
    {
        return $this->adressen()[$benutzerId]['adresse'] ?? '';
    }

    private function doppelt(array $alle, int $benutzerId): bool
    {
        $ich = $alle[$benutzerId];
        return !$ich['fest'] && $ich['adresse'] !== '' && count(array_keys(array_column($alle, 'adresse'), $ich['adresse'], true)) > 1;
    }

    /** @return list<array{id:int,name:string,adresse:string,eingerichtet:bool,doppelt:bool,aktiv:bool}> */
    public function uebersicht(): array
    {
        $stmt = $this->pdo->prepare('SELECT benutzer_id FROM kbs_mail_zugaenge WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        $mit = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $alle = $this->adressen();
        return array_values(array_map(fn(array $b): array => ['id' => $b['id'], 'name' => $b['name'], 'adresse' => $b['adresse'], 'aktiv' => $b['aktiv'],
            'eingerichtet' => in_array($b['id'], $mit, true), 'doppelt' => $this->doppelt($alle, $b['id'])], $alle));
    }

    /** Der Administrator legt die Adresse fest. Eine andere Adresse löscht das gespeicherte Passwort. */
    public function adresseSetzen(int $benutzerId, string $adresse): void
    {
        $domain = $this->server()['domain'] ?? throw new EingabeFehler('Bitte zuerst die Mailserver eintragen.');
        $alle = $this->adressen();
        $ich = $alle[$benutzerId] ?? throw new EingabeFehler('Benutzer nicht gefunden.');
        $adresse = mb_strtolower(trim($adresse));
        if (!filter_var($adresse, FILTER_VALIDATE_EMAIL) || !str_ends_with($adresse, '@' . $domain)) {
            throw new EingabeFehler("Die Adresse muss gültig sein und auf @{$domain} enden.");
        }
        foreach ($alle as $andere) {
            if ($andere['id'] !== $benutzerId && $andere['adresse'] === $adresse) {
                throw new EingabeFehler("Die Adresse {$adresse} hat schon „{$andere['name']}“.");
            }
        }
        if ($ich['adresse'] !== $adresse) {
            $this->entfernen($benutzerId);
        }
        $this->pdo->prepare('UPDATE kbs_benutzer SET mail_adresse = ? WHERE id = ? AND org_id = ?')
            ->execute([Tresor::zu($this->orgId, $adresse), $benutzerId, $this->orgId]);
    }

    /** @return array{funktion:string,telefon:string} die gespeicherten Angaben für die Signatur */
    public function angaben(int $benutzerId): array
    {
        $stmt = $this->pdo->prepare('SELECT funktion, telefon FROM kbs_benutzer WHERE id = ? AND org_id = ?');
        $stmt->execute([$benutzerId, $this->orgId]);
        $z = $stmt->fetch() ?: [];
        return ['funktion' => (string)($z['funktion'] ?? ''), 'telefon' => (string)($z['telefon'] ?? '')];
    }

    private function passwort(int $benutzerId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT passwort FROM kbs_mail_zugaenge WHERE benutzer_id = ? AND org_id = ?');
        $stmt->execute([$benutzerId, $this->orgId]);
        $roh = $stmt->fetchColumn();
        return $roh === false ? null : (string)Krypto::entschluesseln((string)$roh);
    }

    /**
     * Der Benutzer speichert Passwort, Funktion und Telefon. Ein neues Passwort wird nur gespeichert, wenn die Anmeldung
     * gelingt (leer = das gespeicherte behalten). @return string Hinweis oder ''
     */
    public function speichern(int $benutzerId, array $d): string
    {
        $server = $this->server() ?? throw new EingabeFehler('Euer Administrator hat noch keine Mailserver eingetragen.');
        $alle = $this->adressen();
        $ich = $alle[$benutzerId] ?? null;
        if ($ich === null || !$ich['aktiv']) {
            throw new EingabeFehler('Benutzer nicht gefunden.');
        }
        if ($ich['adresse'] === '' || $this->doppelt($alle, $benutzerId)) {
            throw new EingabeFehler('Deine Postfachadresse steht noch nicht fest. Bitte den Administrator, sie unter Einstellungen → „Benutzer-Postfächer“ einzutragen.');
        }
        $zeile = static fn(string $feld, int $max): string => mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($d[$feld] ?? ''))), 0, $max);
        $neu = trim((string)($d['passwort'] ?? ''));
        $hinweis = '';
        if ($neu === '') {
            if ($this->passwort($benutzerId) === null) {
                throw new EingabeFehler('Bitte das Passwort deines Postfachs angeben.');
            }
        } else {
            if (mb_strlen($neu) > 200) {
                throw new EingabeFehler('Das Passwort ist zu lang.');
            }
            $hinweis = $this->anmeldenPruefen($this->kontoAus($server, $ich, $neu));
            $this->pdo->prepare('INSERT INTO kbs_mail_zugaenge (benutzer_id, org_id, passwort, geprueft_am) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE passwort = VALUES(passwort), geprueft_am = VALUES(geprueft_am)')
                ->execute([$benutzerId, $this->orgId, Krypto::verschluesseln($neu), date('Y-m-d H:i:s')]);
        }
        $funktion = $zeile('funktion', 100);
        $telefon = $zeile('telefon', 50);
        $this->pdo->prepare('UPDATE kbs_benutzer SET mail_adresse = ?, funktion = ?, telefon = ? WHERE id = ? AND org_id = ?')
            ->execute([Tresor::zu($this->orgId, $ich['adresse']), $funktion !== '' ? Tresor::zu($this->orgId, $funktion) : null,
                $telefon !== '' ? Tresor::zu($this->orgId, $telefon) : null, $benutzerId, $this->orgId]);
        return $hinweis;
    }

    /** Meldungen ohne den Text des Servers: Er könnte Zugangsdaten wiederholen. */
    private function anmeldenPruefen(array $konto): string
    {
        try {
            Postfachzugriff::anmeldungPruefen($konto);
        } catch (RuntimeException) {
            throw new EingabeFehler('Die Anmeldung am IMAP-Server ist gescheitert. Bitte prüfe das Passwort deines Postfachs.');
        }
        try {
            $erreicht = Postfachzugriff::smtpPruefen($konto);
        } catch (RuntimeException) {
            throw new EingabeFehler('Die Anmeldung am SMTP-Server ist gescheitert. Bitte prüfe das Passwort deines Postfachs.');
        }
        if ($erreicht) {
            return '';
        }
        if (!in_array(self::$mailModus ?? Mail::modus(), ['mail', 'auto'], true)) {
            throw new EingabeFehler('Der SMTP-Server ist nicht erreichbar. Bitte den Administrator, die Mailserver zu prüfen.');
        }
        return 'Der SMTP-Server ist von hier aus nicht erreichbar; gesendet wird über den Webserver der Suite. Der SPF-Eintrag eurer Domain muss ihn erlauben, sonst landen Mails leicht im Spam.';
    }

    private function kontoAus(array $server, array $benutzer, string $passwort): array
    {
        return [
            'eigen' => true, 'adresse' => $benutzer['adresse'], 'benutzer' => $benutzer['adresse'], 'passwort' => $passwort, 'name' => $benutzer['name'],
            'imapHost' => $server['imap_host'], 'imapPort' => AgentBausteine::IMAP_PORT,
            'smtpHost' => $server['smtp_host'], 'smtpPort' => (int)$server['smtp_port'], 'sicherheit' => $server['sicherheit'],
        ];
    }

    /**
     * Nutzbares Postfach des Benutzers (Form wie AgentBausteine::konten()) oder null: Benutzer inaktiv,
     * Server oder Passwort fehlt oder die Adresse gehört nicht zur Domain.
     */
    public function konto(int $benutzerId): ?array
    {
        $server = $this->server();
        if ($server === null) {
            return null;
        }
        $ich = $this->adressen()[$benutzerId] ?? null;
        if ($ich === null || !$ich['aktiv'] || !$ich['fest'] || !str_ends_with($ich['adresse'], '@' . $server['domain'])) {
            return null;
        }
        $passwort = $this->passwort($benutzerId);
        return $passwort === null ? null : $this->kontoAus($server, $ich, $passwort);
    }

    public function entfernen(int $benutzerId): void
    {
        $this->pdo->prepare('DELETE FROM kbs_mail_zugaenge WHERE benutzer_id = ? AND org_id = ?')->execute([$benutzerId, $this->orgId]);
    }

    public function alleEntfernen(): void
    {
        $this->pdo->prepare('DELETE FROM kbs_mail_zugaenge WHERE org_id = ?')->execute([$this->orgId]);
    }
}
