<?php
declare(strict_types=1);

/**
 * Zugriff des KI-Assistenten auf ein Postfach (Gmail oder normaler IMAP/SMTP-Server), übernommen aus hsc-fbd-apps/mywebagent.
 * Konto: siehe AgentBausteine::konten(). Das Mail-Design gibt der Aufrufer vor (AgentMail).
 */
final class Postfachzugriff
{
    public const MAX_AUSSCHNITT = 200;
    public const STANDARD_TREFFER = 10;
    public const MAX_TREFFER = 25;
    public const QUELLE_MAX_BYTES = 30 * 1024;
    public const MAX_MAILTEXT = 4000;
    private const MAIL_MAX_BYTES = 400 * 1024;
    public const ANHANG_MAX_BYTES = 30 * 1024 * 1024; // Rohmail: 20 MB Anhänge samt Base64
    public const MAX_EMPFAENGER = 5;
    public const TAGE_NEUESTE = 7;
    private const UID_BASIS = 1_000_000_000;
    private const PAPIERKORB = '/^(inbox[.\/])?(trash|papierkorb|deleted( items| messages)?|gelöschte elemente)$/iu';
    public const GESENDET = '/^(inbox[.\/])?(sent( items| messages)?|gesendet(e elemente)?)$/iu';

    // Für Tests: ersetzt die Verbindung zum Server (Rückgabe: [host, port, transport]) und den Versand.
    public static ?Closure $imapFabrik = null;
    public static ?Closure $versandFunktion = null;

    public static function istGmail(array $konto): bool
    {
        return preg_match('/(^|\.)gmail\.com$/i', (string)$konto['imapHost']) === 1;
    }

    // ---- Eingaben prüfen ---------------------------------------------------------------

    /** @return array{ok: bool, grund?: string, adressen?: list<string>} */
    public static function pruefeEmpfaenger(mixed $an): array
    {
        $teile = is_array($an) ? $an : preg_split('/[,;]/', (string) $an);
        $teile = array_values(array_filter(array_map(static fn($a) => trim((string) $a), $teile), static fn($a) => $a !== ''));
        if ($teile === []) {
            return ['ok' => false, 'grund' => 'Es fehlt ein Empfänger.'];
        }
        if (count($teile) > self::MAX_EMPFAENGER) {
            return ['ok' => false, 'grund' => 'Höchstens ' . self::MAX_EMPFAENGER . ' Empfänger sind erlaubt.'];
        }
        foreach ($teile as $a) {
            if (!preg_match('/^[^\s@,;<>"]+@[^\s@,;<>"]+\.[^\s@,;<>"]+$/u', $a)) {
                return ['ok' => false, 'grund' => 'Ungültige E-Mail-Adresse: ' . mb_substr(preg_replace('/\s+/', ' ', $a), 0, 60)];
            }
        }
        return ['ok' => true, 'adressen' => $teile];
    }

    public static function kuerzeAusschnitt(string $text): string
    {
        $rein = trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));
        return mb_strlen($rein) > self::MAX_AUSSCHNITT ? mb_substr($rein, 0, self::MAX_AUSSCHNITT - 1) . '…' : $rein;
    }

    public static function gmailAbfrage(string $stichwort, ?string $absender, ?int $tage): string
    {
        $rein = static fn(string $t): string => str_replace(['"', '\\'], '', $t);
        $abfrage = trim($stichwort) !== '' ? '"' . $rein($stichwort) . '"' : '';
        if ($absender) {
            $abfrage .= ' from:"' . $rein($absender) . '"';
        }
        if ($tage !== null && $tage > 0) {
            $abfrage .= ' newer_than:' . $tage . 'd';
        }
        return trim($abfrage);
    }

    // ---- IMAP-Verbindung ----------------------------------------------------------------

    private static function verbinde(array $konto): Imap
    {
        $imap = self::$imapFabrik
            ? (self::$imapFabrik)($konto)
            : new Imap((string)$konto['imapHost'], (int)$konto['imapPort'], (string)$konto['benutzer'], (string)$konto['passwort']);
        $imap->verbinden();
        return $imap;
    }

    // Öffnet das Postfach und schließt es immer wieder. $arbeit erhält Imap, Ordnerliste und Standardordner.
    public static function mitPostfach(array $konto, callable $arbeit): mixed
    {
        $imap = self::verbinde($konto);
        try {
            $ordner = $imap->ordner();
            $standard = 'INBOX';
            if (self::istGmail($konto)) {
                foreach ($ordner as $o) {
                    if (in_array('\\All', $o['flags'], true)) {
                        $standard = $o['pfad'];
                    }
                }
            }
            return $arbeit($imap, $ordner, $standard);
        } finally {
            $imap->schliessen();
        }
    }

    public static function ordnerKennung(string $pfad): int
    {
        $hash = 2166136261;
        foreach (preg_split('//u', $pfad, -1, PREG_SPLIT_NO_EMPTY) as $zeichen) {
            $hash = (($hash ^ mb_ord($zeichen)) * 16777619) & 0xFFFFFFFF;
        }
        return ($hash & 0xFFFFF) + 1;
    }

    private static function kodiereId(array $konto, string $pfad, int $uid): int
    {
        return self::istGmail($konto) ? $uid : self::ordnerKennung($pfad) * self::UID_BASIS + $uid;
    }

    private static function dekodiereId(array $konto, array $ordner, string $standard, int $id): array
    {
        if (self::istGmail($konto)) {
            return [$standard, $id];
        }
        $kennung = intdiv($id, self::UID_BASIS);
        $treffer = array_values(array_filter($ordner, static fn($o) => self::ordnerKennung($o['pfad']) === $kennung));
        if (count($treffer) !== 1) {
            throw new RuntimeException('Mail mit dieser ID nicht gefunden.');
        }
        return [$treffer[0]['pfad'], $id - $kennung * self::UID_BASIS];
    }

    private static function suchOrdner(array $konto, array $ordner, string $standard): array
    {
        if (self::istGmail($konto)) {
            return [$standard];
        }
        $aus = ['\\Trash', '\\Junk', '\\Drafts', '\\Noselect', '\\NonExistent'];
        $pfade = [];
        foreach ($ordner as $o) {
            if (array_intersect($aus, $o['flags']) === [] && !preg_match(self::PAPIERKORB, $o['pfad'])) {
                $pfade[] = $o['pfad'];
            }
        }
        return $pfade;
    }

    /** Verbindungstest: anmelden und Ordner lesen. */
    public static function anmeldungPruefen(array $konto): void
    {
        self::mitPostfach($konto, static fn() => null);
    }

    /** Für Tests: ersetzt die SMTP-Anmeldung. fn(array $konto): bool */
    public static ?Closure $smtpPruefung = null;

    /**
     * Meldet sich am SMTP-Server an, ohne etwas zu senden. true = angemeldet, false = nicht erreichbar (manche
     * Webspaces sperren ausgehendes SMTP); eine abgelehnte Anmeldung wirft RuntimeException.
     */
    public static function smtpPruefen(array $konto): bool
    {
        if (self::$smtpPruefung !== null) {
            return (self::$smtpPruefung)($konto);
        }
        if (Mail::modus() === 'datei') {
            return true;
        }
        self::phpMailerLaden();
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        $m->isSMTP();
        $m->Host = (string)$konto['smtpHost'];
        $m->Port = (int)$konto['smtpPort'];
        $m->SMTPAuth = true;
        $m->Username = (string)$konto['benutzer'];
        $m->Password = (string)$konto['passwort'];
        $m->SMTPSecure = $konto['sicherheit'] === 'ssl' ? 'ssl' : 'tls';
        $m->Timeout = 15;
        try {
            $m->smtpConnect();
            $m->smtpClose();
            return true;
        } catch (PHPMailer\PHPMailer\Exception $e) {
            if (preg_match('/connect/i', $e->getMessage()) && !preg_match('/authenticat/i', $e->getMessage())) {
                return false;
            }
            throw new RuntimeException('Die SMTP-Anmeldung wurde abgelehnt.');
        }
    }

    /**
     * Darf nach einem SMTP-Fehler der Webspace selbst senden (MAIL_MODUS 'mail'/'auto', SMTP gesperrt)? Nie nach einer
     * abgelehnten Anmeldung. Beim eigenen Firmenpostfach ($eigen) prüft vorher die IMAP-Anmeldung, ob das Passwort noch
     * gilt: Sonst ginge nach einem Passwortwechsel beim Anbieter weiter Post unter diesem Namen raus.
     */
    public static function webspaceErlaubt(string $fehler, ?array $eigen, string $modus): bool
    {
        if (!in_array($modus, ['mail', 'auto'], true) || !preg_match('/connect/i', $fehler) || preg_match('/authenticat/i', $fehler)) {
            return false;
        }
        if ($eigen !== null) {
            try {
                self::anmeldungPruefen($eigen);
            } catch (RuntimeException) {
                throw new EingabeFehler('Nicht gesendet: Die Anmeldung an deinem Firmenpostfach ist gescheitert. Bitte prüfe unter Einstellungen → Mein Profil dein Postfach-Passwort.');
            }
        }
        return true;
    }

    // ---- Lesen ----------------------------------------------------------------------------

    /** Nur lesend (EXAMINE): es wird nichts markiert oder verschoben. */
    public static function sucheMails(array $konto, array $eingabe): array
    {
        $anzahl = min(max((int) ($eingabe['max'] ?? 0) ?: self::STANDARD_TREFFER, 1), self::MAX_TREFFER);
        $stichwort = (string) ($eingabe['stichwort'] ?? '');
        $absender = isset($eingabe['absender']) && $eingabe['absender'] !== '' ? (string) $eingabe['absender'] : null;
        $tage = isset($eingabe['tage']) ? (int) $eingabe['tage'] : null;

        if (trim($stichwort) === '' && ($tage === null || $tage <= 0)) {
            $tage = self::TAGE_NEUESTE;
        }

        return self::mitPostfach($konto, function (Imap $imap, array $ordner, string $standard) use ($konto, $anzahl, $stichwort, $absender, $tage) {
            if (self::istGmail($konto)) {
                $kriterien = ['X-GM-RAW', Imap::arg(self::gmailAbfrage($stichwort, $absender, $tage))];
            } else {
                $kriterien = trim($stichwort) !== '' ? ['CHARSET', 'UTF-8', 'TEXT', Imap::arg($stichwort)] : [];
                if ($absender) {
                    array_push($kriterien, 'FROM', Imap::arg($absender));
                }
                if ($tage !== null && $tage > 0) {
                    array_push($kriterien, 'SINCE', Imap::datum(time() - $tage * 86400));
                }
            }
            $treffer = [];
            foreach (self::suchOrdner($konto, $ordner, $standard) as $pfad) {
                $imap->waehle($pfad, true);
                $uids = $imap->uidSuche($kriterien);
                $neueste = array_reverse(array_slice($uids, -$anzahl));
                foreach ($imap->uidHole($neueste, self::QUELLE_MAX_BYTES) as $uid => $roh) {
                    $m = Mime::parse($roh);
                    $datum = strtotime($m['kopf']['date'] ?? '') ?: 0;
                    $treffer[] = [
                        'id' => self::kodiereId($konto, $pfad, $uid),
                        'von' => Mime::absenderName($m['kopf']['from'] ?? ''),
                        'betreff' => Mime::dekodiereKopf($m['kopf']['subject'] ?? ''),
                        'datum' => $datum ? gmdate('c', $datum) : '',
                        'ausschnitt' => self::kuerzeAusschnitt(Mime::lesbarerText($m)),
                    ] + (self::istGmail($konto) ? [] : ['ordner' => (string) preg_replace('/^INBOX\./', '', (string) (array_values(array_filter($ordner, static fn($o) => $o['pfad'] === $pfad))[0]['name'] ?? $pfad))]);
                }
            }
            usort($treffer, static fn($a, $b) => self::istGmail($konto) ? $b['id'] <=> $a['id'] : strcmp($b['datum'], $a['datum']));
            return array_slice($treffer, 0, $anzahl);
        });
    }

    /** Mit $mitAnhaengen wird die ganze Mail geladen; dazu kommen 'anhaenge' (Mime::anhaenge) und 'unvollstaendig'. */
    public static function holeMail(array $konto, int $id, bool $mitAnhaengen = false): array
    {
        return self::mitPostfach($konto, function (Imap $imap, array $ordner, string $standard) use ($konto, $id, $mitAnhaengen) {
            [$pfad, $uid] = self::dekodiereId($konto, $ordner, $standard, $id);
            $imap->waehle($pfad, true);
            $grenze = $mitAnhaengen ? self::ANHANG_MAX_BYTES : self::MAIL_MAX_BYTES;
            $roh = $imap->uidHole([$uid], $grenze)[$uid] ?? null;
            if ($roh === null) {
                throw new RuntimeException('Mail mit dieser ID nicht gefunden.');
            }
            // Für den Text genügt immer der Anfang; die ganze Mail wird nur nach Anhängen durchsucht
            $m = Mime::parse(substr($roh, 0, self::MAIL_MAX_BYTES));
            $text = trim((string) preg_replace('/[ \t]+\n/', "\n", Mime::lesbarerText($m)));
            $datum = strtotime($m['kopf']['date'] ?? '') ?: 0;
            return [
                'id' => $id,
                'von' => Mime::absenderName($m['kopf']['from'] ?? ''),
                'an' => Mime::dekodiereKopf($m['kopf']['to'] ?? ''),
                'betreff' => Mime::dekodiereKopf($m['kopf']['subject'] ?? ''),
                'datum' => $datum ? gmdate('c', $datum) : '',
                'text' => mb_strlen($text) > self::MAX_MAILTEXT ? mb_substr($text, 0, self::MAX_MAILTEXT - 1) . '…' : $text,
                'messageId' => $m['kopf']['message-id'] ?? '',
                'references' => $m['kopf']['references'] ?? '',
            ] + ($mitAnhaengen ? ['anhaenge' => Mime::anhaenge($roh), 'unvollstaendig' => strlen($roh) >= $grenze] : []);
        });
    }

    // ---- Verändern --------------------------------------------------------------------------

    /** Pfad des Papierkorbs: zuerst nach Kennzeichen des Servers, dann nach üblichen Namen; null, wenn es keinen gibt. */
    public static function papierkorb(array $ordner): ?string
    {
        foreach ($ordner as $o) {
            if (in_array('\\Trash', $o['flags'], true)) {
                return $o['pfad'];
            }
        }
        foreach ($ordner as $o) {
            if (preg_match(self::PAPIERKORB, $o['pfad'])) {
                return $o['pfad'];
            }
        }
        return null;
    }

    /** „Löschen“ ist ausschließlich das Verschieben in den Papierkorb des Postfachs. */
    public static function verschiebeInPapierkorb(array $konto, int $id): void
    {
        self::mitPostfach($konto, function (Imap $imap, array $ordner, string $standard) use ($konto, $id) {
            $papierkorb = self::papierkorb($ordner);
            if ($papierkorb === null) {
                throw new RuntimeException('Kein Papierkorb-Ordner im Postfach gefunden.');
            }
            [$pfad, $uid] = self::dekodiereId($konto, $ordner, $standard, $id);
            $imap->waehle($pfad, false);
            $imap->uidVerschiebe($uid, $papierkorb);
            return null;
        });
    }

    /**
     * Sendet eine Mail über den SMTP-Server des Kontos.
     * $mail: an (Liste), cc (Liste), betreff, bezug (messageId, references der beantworteten Mail), antwortAufId, antwortKonto, anhaenge (Liste mit name, inhalt, typ); $design: ['html' => …, 'text' => …, 'bilder' => [cid => Pfad], 'name' => Absendername]
     */
    public static function sendeMail(array $konto, array $mail, array $design): void
    {
        $original = isset($mail['antwortAufId']) ? self::holeMail($mail['antwortKonto'] ?? $konto, (int)$mail['antwortAufId']) : null;
        $betreff = (string)$mail['betreff'];
        if (preg_match('/[\r\n]/', $betreff)) {
            throw new RuntimeException('Der Betreff darf keinen Zeilenumbruch enthalten.');
        }
        self::phpMailerLaden();
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $m->CharSet = 'UTF-8';
            $m->Encoding = 'quoted-printable';
            $m->isSMTP();
            $m->Host = (string)$konto['smtpHost'];
            $m->Port = (int)$konto['smtpPort'];
            $m->SMTPAuth = true;
            $m->Username = (string)$konto['benutzer'];
            $m->Password = (string)$konto['passwort'];
            $m->SMTPSecure = $konto['sicherheit'] === 'ssl' ? 'ssl' : 'tls';
            $m->Timeout = 25;
            $m->setFrom((string)$konto['adresse'], (string)$design['name']);
            foreach ($mail['an'] as $a) {
                $m->addAddress($a);
            }
            foreach ($mail['cc'] ?? [] as $a) {
                $m->addCC($a);
            }
            if (($mail['bezug']['messageId'] ?? '') !== '') {
                $m->addCustomHeader('In-Reply-To', $mail['bezug']['messageId']);
                $m->addCustomHeader('References', trim($mail['bezug']['references'] . ' ' . $mail['bezug']['messageId']));
            }
            if ($original) {
                if (!preg_match('/^re:/i', $betreff)) {
                    $betreff = 'Re: ' . $betreff;
                }
                if ($original['messageId'] !== '') {
                    $m->addCustomHeader('In-Reply-To', $original['messageId']);
                    $m->addCustomHeader('References', trim($original['references'] . ' ' . $original['messageId']));
                }
            }
            if (!empty($mail['automatisch'])) {
                $m->addCustomHeader('Auto-Submitted', 'auto-generated'); // Workflows reagieren darauf nicht (keine Schleife)
            }
            $m->Subject = $betreff;
            $m->isHTML(true);
            $m->Body = $design['html'];
            $m->AltBody = $design['text'];
            foreach ($design['bilder'] as $cid => $pfad) {
                $m->addEmbeddedImage($pfad, $cid, basename($pfad));
            }
            foreach ($mail['anhaenge'] ?? [] as $a) {
                $m->addStringAttachment($a['inhalt'], $a['name'], 'base64', $a['typ']);
            }
            if (self::$versandFunktion) {
                $m->preSend();
                (self::$versandFunktion)($m->getSentMIMEMessage());
                return;
            }
            if (Mail::modus() === 'datei') {
                // Lokale Entwicklung: nichts wird gesendet
                $m->preSend();
                $ordner = KBS_WURZEL . '/daten/test-mails';
                if (!is_dir($ordner)) {
                    @mkdir($ordner, 0775, true);
                }
                file_put_contents($ordner . '/' . date('Ymd-His') . '-agent-' . bin2hex(random_bytes(3)) . '.eml', $m->getSentMIMEMessage());
                return;
            }
            try {
                $m->send();
            } catch (PHPMailer\PHPMailer\Exception $e) {
                // Nur beim Firmenpostfach und beim Postfach der Organisation in „Kommunikation“: Gmail und die übrigen
                // Zugänge des Besitzers gehen nie über den Webspace (SPF/DMARC).
                $eigen = !empty($konto['eigen']);
                if ((!$eigen && empty($konto['webspace'])) || !self::webspaceErlaubt($m->ErrorInfo . $e->getMessage(), $eigen ? $konto : null, Mail::modus())) {
                    throw $e;
                }
                $m->isMail();
                $m->Sender = (string)$konto['adresse'];
                $m->send();
            }
            $roh = $m->getSentMIMEMessage();
        } catch (PHPMailer\PHPMailer\Exception $e) {
            throw new RuntimeException('Versand fehlgeschlagen: ' . ($m->ErrorInfo !== '' ? $m->ErrorInfo : $e->getMessage()));
        }
        if (!self::istGmail($konto)) {
            self::legeInGesendetAb($konto, $roh);
        }
    }

    /** PHPMailer kommt aus den hsc-fbd-apps (wie beim übrigen Mailversand der Suite). */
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

    // Gmail legt gesendete Mails selbst ab, andere Postfächer bekommen die Kopie in „Gesendet“.
    // Schlägt das fehl, ist die Mail trotzdem raus.
    private static function legeInGesendetAb(array $konto, string $roh): void
    {
        try {
            self::mitPostfach($konto, function (Imap $imap, array $ordner) use ($roh) {
                foreach ($ordner as $o) {
                    if (in_array('\\Sent', $o['flags'], true) || preg_match(self::GESENDET, $o['pfad'])) {
                        $imap->anhaengen($o['pfad'], $roh);
                        return null;
                    }
                }
                return null;
            });
        } catch (Throwable) {
        }
    }
}
