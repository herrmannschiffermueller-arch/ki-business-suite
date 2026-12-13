<?php
declare(strict_types=1);

/**
 * Versand der Marketing-Mails über das Postfach der Organisation (kbs_organisationen.mkt_smtp, JSON mit Krypto
 * verschlüsselt). Absender ist die Organisation selbst, Antworten landen in ihrem Postfach. Jede Mail hat einen
 * Abmeldelink (auch als List-Unsubscribe-Kopf mit One-Click) und – nur bei Kampagnen mit Tracking – ein Zählpixel.
 * Gestaltung schlicht in der Primärfarbe der Organisation (nicht das Design der Suite: die Mail kommt von ihr).
 *
 * MAIL_MODUS = 'datei' (lokal): nichts wird gesendet, die Mail landet als HTML in daten/test-mails/ – dann ist auch
 * kein Postfach nötig.
 */
final class MarketingMail
{
    /** Für Tests: fängt jede Mail ab. fn(array $mail): void mit an, betreff, text, html, kopf */
    public static ?Closure $abfangen = null;

    public const PORTS = [587, 465, 993, 25, 2525];

    // ---------- Postfach der Organisation ----------

    /** Gespeicherte Angaben ohne Passwort (für das Formular), oder null. */
    public static function postfach(array $org): ?array
    {
        $roh = $org['mkt_smtp'] ?? null;
        $daten = $roh ? json_decode((string)Krypto::entschluesseln((string)$roh), true) : null;
        return is_array($daten) ? $daten : null;
    }

    /**
     * Prüft und speichert das Postfach. Leeres Passwort behält das bisherige. Interne Adressen und ungewöhnliche Ports
     * sind nicht erlaubt (der Server baut die Verbindung auf).
     */
    public static function postfachSpeichern(PDO $pdo, int $orgId, array $d): void
    {
        $org = (new Organisationen($pdo))->nachId($orgId) ?? throw new RuntimeException('Organisation fehlt.');
        $alt = self::postfach($org) ?? [];
        $w = [
            'host' => strtolower(trim((string)($d['host'] ?? ''))), 'port' => (int)($d['port'] ?? 587),
            'sicherheit' => (string)($d['sicherheit'] ?? 'tls'), 'user' => trim((string)($d['user'] ?? '')),
            'absender' => mb_strtolower(trim((string)($d['absender'] ?? ''))), 'absender_name' => trim(preg_replace('/[\r\n\t]+/', ' ', (string)($d['absender_name'] ?? ''))),
        ];
        if (!preg_match('/^[a-z0-9.-]{3,253}$/', $w['host'])) {
            throw new EingabeFehler('Bitte den SMTP-Server angeben, z. B. smtp.ihre-domain.de.');
        }
        $ips = filter_var($w['host'], FILTER_VALIDATE_IP) ? [$w['host']] : (gethostbynamel($w['host']) ?: []);
        if ($ips === []) {
            throw new EingabeFehler("Der SMTP-Server „{$w['host']}“ lässt sich nicht auflösen.");
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new EingabeFehler('Interne oder reservierte Adressen sind als SMTP-Server nicht erlaubt.');
            }
        }
        if (!in_array($w['port'], self::PORTS, true)) {
            throw new EingabeFehler('Erlaubte Ports: ' . implode(', ', self::PORTS) . '.');
        }
        if (!in_array($w['sicherheit'], ['tls', 'ssl'], true)) {
            throw new EingabeFehler('Bitte STARTTLS oder SSL/TLS wählen – ohne Verschlüsselung wird nicht gesendet.');
        }
        if (!filter_var($w['absender'], FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Bitte eine gültige Absenderadresse angeben.');
        }
        if ($w['user'] === '' || mb_strlen($w['user']) > 200 || mb_strlen($w['absender_name']) > 100) {
            throw new EingabeFehler('Bitte den Benutzernamen des Postfachs angeben.');
        }
        // Eingangsserver (nur für die App Kommunikation); ohne Feld im Formular bleibt der bisherige.
        $imap = strtolower(trim((string)($d['imap_host'] ?? $alt['imap_host'] ?? '')));
        if ($imap !== '') {
            AgentBausteine::serverPruefen($imap);
            $w['imap_host'] = $imap;
        }
        $pass = (string)($d['pass'] ?? '');
        $w['pass'] = $pass !== '' ? $pass : (string)($alt['pass'] ?? '');
        if ($w['pass'] === '') {
            throw new EingabeFehler('Bitte das Passwort des Postfachs angeben.');
        }
        $pdo->prepare('UPDATE kbs_organisationen SET mkt_smtp = ? WHERE id = ?')
            ->execute([Krypto::verschluesseln(json_encode($w, JSON_UNESCAPED_UNICODE)), $orgId]);
    }

    public static function postfachEntfernen(PDO $pdo, int $orgId): void
    {
        $pdo->prepare('UPDATE kbs_organisationen SET mkt_smtp = NULL WHERE id = ?')->execute([$orgId]);
    }

    public static function dateiModus(): bool
    {
        return Mail::modus() === 'datei';
    }

    /** Versandangaben der Organisation; wirft EingabeFehler, wenn kein Postfach eingerichtet ist (außer im Dateimodus). */
    public static function konfig(array $org): array
    {
        $p = self::postfach($org);
        if ($p === null) {
            if (self::$abfangen !== null || self::dateiModus()) {
                return ['absender' => (string)$org['email'], 'absender_name' => (string)$org['name']];
            }
            throw new EingabeFehler('Bitte zuerst unter Einstellungen → Postfach (oder Marketing → Postfach) das E-Mail-Konto eurer Organisation einrichten.');
        }
        return $p;
    }

    // ---------- Mail ----------

    /**
     * Sendet eine Marketing-Mail an $empfaenger (Zeile aus kbs_mkt_empfaenger: email, name, token).
     * $text ist reiner Text (Absätze durch Leerzeile); Gruß, Signatur und Abmeldehinweis hängt die Mail selbst an.
     */
    public static function senden(array $konfig, array $org, string $absenderName, array $empfaenger, string $betreff, string $text, bool $tracking): void
    {
        $abmelden = absoluteUrl('mkt-abmelden.php', ['t' => $empfaenger['token']]);
        $pixel = $tracking ? absoluteUrl('mkt-pixel.php', ['t' => $empfaenger['token']]) : null;
        $mail = [
            'an' => (string)$empfaenger['email'], 'an_name' => (string)$empfaenger['name'], 'betreff' => $betreff,
            'text' => self::text($org, $absenderName, $text, $abmelden),
            'html' => self::html($org, $absenderName, $betreff, $text, $abmelden, $pixel),
            'kopf' => ['List-Unsubscribe' => '<' . $abmelden . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'],
        ];
        self::postfachSenden($konfig, $org, $mail);
    }

    /**
     * Rechnung (oder anderes Geschäftsschreiben): vom Firmenpostfach des Benutzers $benutzerId, sonst vom Postfach der
     * Organisation; ohne Abmeldelink und Zählpixel, mit Anhängen [['name' => …, 'inhalt' => …]]. $text ist reiner Text;
     * Logo, Gruß und Signatur hängt die Mail an (GeschaeftsMail). Scheitert das eigene Postfach, wird nicht gewechselt.
     */
    public static function geschaeftlichSenden(array $org, string $absenderName, string $an, string $anName, string $betreff, string $text, array $anhaenge = [], int $benutzerId = 0): void
    {
        $eigen = self::eigenesKonto($org, $benutzerId);
        $konfig = $eigen !== null ? [
            'host' => $eigen['smtpHost'], 'port' => $eigen['smtpPort'], 'sicherheit' => $eigen['sicherheit'], 'user' => $eigen['benutzer'],
            'pass' => $eigen['passwort'], 'absender' => $eigen['adresse'], 'absender_name' => $eigen['name'], 'eigen' => $eigen,
        ] : self::konfig($org);
        $design = GeschaeftsMail::bauen($org, $benutzerId, $absenderName, $betreff, $text, Db::get(), $eigen['adresse'] ?? '');
        self::postfachSenden($konfig, $org, [
            'an' => $an, 'an_name' => $anName, 'betreff' => $betreff, 'von' => (string)$konfig['absender'],
            'text' => $design['text'], 'html' => $design['html'], 'bilder' => $design['bilder'], 'kopf' => [],
        ], $anhaenge, 'rechnung');
    }

    private static function eigenesKonto(array $org, int $benutzerId): ?array
    {
        return $benutzerId > 0 ? (new BenutzerPostfach(Db::get(), (int)$org['id']))->konto($benutzerId) : null;
    }

    /**
     * Von welcher Adresse ein Geschäftsschreiben dieses Benutzers ginge, oder null ohne jedes Postfach.
     * @return ?array{adresse:string, name:string, eigen:bool}
     */
    public static function absenderFuer(array $org, int $benutzerId): ?array
    {
        $eigen = self::eigenesKonto($org, $benutzerId);
        if ($eigen !== null) {
            return ['adresse' => $eigen['adresse'], 'name' => $eigen['name'], 'eigen' => true];
        }
        $p = self::postfach($org);
        return $p !== null ? ['adresse' => (string)$p['absender'], 'name' => (string)($p['absender_name'] ?: $org['name']), 'eigen' => false] : null;
    }

    /**
     * Versand über das Postfach der Organisation. $mail: an, an_name, betreff, text, html, kopf (zusätzliche Kopfzeilen).
     * Im Dateimodus landen Mail und Anhänge in daten/test-mails/; $abfangen bekommt die Mail samt 'anhaenge'.
     */
    private static function postfachSenden(array $konfig, array $org, array $mail, array $anhaenge = [], string $art = 'mkt'): void
    {
        $betreff = (string)$mail['betreff'];
        if (self::$abfangen !== null) {
            (self::$abfangen)($mail + ['anhaenge' => $anhaenge]);
            return;
        }
        if (self::dateiModus()) {
            $ordner = KBS_WURZEL . '/daten/test-mails';
            if (!is_dir($ordner)) {
                @mkdir($ordner, 0775, true);
            }
            $basis = $ordner . '/' . date('Ymd-His') . '-' . $art . '-' . bin2hex(random_bytes(3));
            $liste = '';
            foreach ($anhaenge as $a) {
                $name = (string)preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$a['name']);
                file_put_contents($basis . '-' . $name, (string)$a['inhalt']);
                $liste .= '<!-- Anhang: ' . basename($basis) . '-' . $name . " -->\n";
            }
            file_put_contents($basis . '.html',
                '<!-- An: ' . htmlspecialchars($mail['an']) . ' | Von: ' . htmlspecialchars((string)$konfig['absender']) . ' | Betreff: ' . htmlspecialchars($betreff) . " -->\n" . $liste . $mail['html']);
            return;
        }
        self::phpMailerLaden();
        try {
            self::phpMailerSenden($konfig, $org, $mail, $anhaenge, false);
        } catch (RuntimeException $ex) {
            // Kein Verbindungsaufbau zum SMTP-Server (z. B. sperrt der Webspace ausgehende SMTP-Verbindungen, wie bei
            // Hetzner): Ist der Server dafür eingerichtet (MAIL_MODUS 'mail' oder 'auto'), über mail() des Webspace
            // mit der Absenderadresse der Organisation senden.
            if (!Postfachzugriff::webspaceErlaubt($ex->getMessage(), $konfig['eigen'] ?? null, Mail::modus())) {
                throw $ex;
            }
            self::phpMailerSenden($konfig, $org, $mail, $anhaenge, true);
        }
    }

    /** Baut die Mail mit PHPMailer und sendet sie per SMTP oder ($perMail) über mail() des Webspace. */
    private static function phpMailerSenden(array $konfig, array $org, array $mail, array $anhaenge, bool $perMail): void
    {
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $m->CharSet = 'UTF-8';
            $m->Encoding = 'quoted-printable';
            if ($perMail) {
                $m->isMail();
                $m->Sender = (string)$konfig['absender'];
            } else {
                $m->isSMTP();
                $m->Host = (string)$konfig['host'];
                $m->Port = (int)$konfig['port'];
                $m->SMTPAuth = true;
                $m->Username = (string)$konfig['user'];
                $m->Password = (string)$konfig['pass'];
                $m->SMTPSecure = $konfig['sicherheit'] === 'ssl' ? 'ssl' : 'tls';
                $m->Timeout = 20;
            }
            $m->setFrom((string)$konfig['absender'], (string)($konfig['absender_name'] ?: $org['name']));
            $m->addAddress($mail['an'], $mail['an_name']);
            $m->Subject = (string)$mail['betreff'];
            $m->isHTML(true);
            $m->Body = $mail['html'];
            $m->AltBody = $mail['text'];
            foreach ($mail['bilder'] ?? [] as $cid => $pfad) {
                $m->addEmbeddedImage($pfad, $cid, basename($pfad));
            }
            foreach ($mail['kopf'] ?? [] as $name => $wert) {
                $m->addCustomHeader($name, $wert);
            }
            foreach ($anhaenge as $a) {
                $m->addStringAttachment((string)$a['inhalt'], (string)$a['name'], PHPMailer\PHPMailer\PHPMailer::ENCODING_BASE64, (string)($a['mime'] ?? 'application/pdf'));
            }
            $m->send();
        } catch (PHPMailer\PHPMailer\Exception $ex) {
            throw new RuntimeException($m->ErrorInfo !== '' ? $m->ErrorInfo : $ex->getMessage(), 0, $ex);
        }
    }

    /** Testmail an eine Adresse (z. B. die eigene), um das Postfach zu prüfen. */
    public static function testSenden(array $org, string $an, string $absenderName): void
    {
        self::senden(self::konfig($org), $org, $absenderName, ['email' => $an, 'name' => $absenderName, 'token' => str_repeat('0', 32)],
            'Testnachricht aus der KI Business Suite (Marketing)', "Hallo,\n\ndiese Testnachricht zeigt, dass das Postfach für Marketing-Mails funktioniert.", false);
    }

    private static function signatur(array $org, string $absenderName): array
    {
        return array_values(array_filter([
            $absenderName, (string)$org['name'],
            trim($org['strasse'] . ', ' . trim($org['plz'] . ' ' . $org['ort']), ', '),
            trim(implode(' · ', array_filter([$org['telefon'] ? 'Tel. ' . $org['telefon'] : '', $org['website']]))),
        ], fn($z) => trim((string)$z) !== ''));
    }

    /** Textfassung; ohne $abmelden (Geschäftsschreiben wie Rechnungen) fehlt der Abmeldehinweis. */
    public static function text(array $org, string $absenderName, string $text, ?string $abmelden): string
    {
        return trim($text) . "\n\nMit freundlichen Grüßen\n" . implode("\n", self::signatur($org, $absenderName))
            . ($abmelden !== null ? "\n\n--\nSie erhalten diese E-Mail von " . $org['name'] . ". Keine weiteren E-Mails erhalten: " . $abmelden : '');
    }

    public static function html(array $org, string $absenderName, string $betreff, string $text, ?string $abmelden, ?string $pixel): string
    {
        $farbe = Themen::werte((string)($org['thema'] ?? 'hanse'), $org['thema_primaer'] ?? null, $org['thema_akzent'] ?? null)['primaer'];
        $absaetze = '';
        foreach (preg_split('/\n{2,}/', trim($text)) as $a) {
            $absaetze .= '<p style="margin:0 0 14px">' . nl2br(htmlspecialchars($a, ENT_QUOTES)) . '</p>';
        }
        $sig = self::signatur($org, $absenderName);
        $sigHtml = implode('<br>', array_map(fn($z, $i) => $i < 2 ? '<strong>' . htmlspecialchars($z) . '</strong>' : htmlspecialchars($z), $sig, array_keys($sig)));
        return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . htmlspecialchars($betreff) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f5f7"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f4f5f7"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;border-top:4px solid ' . $farbe . '">'
            . '<tr><td style="padding:28px 32px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.55;color:#1f2430">' . $absaetze
            . '<p style="margin:22px 0 4px">Mit freundlichen Grüßen</p><p style="margin:0;color:#1f2430">' . $sigHtml . '</p></td></tr></table>'
            . ($abmelden !== null ? '<p style="max-width:600px;margin:14px auto 0;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:1.5;color:#7a808c">Sie erhalten diese E-Mail von '
            . htmlspecialchars((string)$org['name']) . '. <a href="' . htmlspecialchars($abmelden) . '" style="color:#7a808c">Keine weiteren E-Mails erhalten (abmelden)</a></p>' : '')
            . ($pixel !== null ? '<img src="' . htmlspecialchars($pixel) . '" width="1" height="1" alt="" style="display:block;border:0">' : '')
            . '</td></tr></table></body></html>';
    }

    private static function phpMailerLaden(): void
    {
        if (class_exists('PHPMailer\\PHPMailer\\PHPMailer', false)) {
            return;
        }
        $ordner = rtrim((string)(defined('HSC_APPS_PFAD') ? HSC_APPS_PFAD : KBS_WURZEL . '/../hsc-fbd-apps'), '/\\') . '/lib/PHPMailer';
        foreach (['Exception', 'PHPMailer', 'SMTP'] as $datei) {
            if (!is_file("$ordner/$datei.php")) {
                throw new RuntimeException('PHPMailer nicht gefunden – HSC_APPS_PFAD prüfen.');
            }
            require_once "$ordner/$datei.php";
        }
    }
}
