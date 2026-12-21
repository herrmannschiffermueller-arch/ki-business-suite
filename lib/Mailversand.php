<?php
declare(strict_types=1);

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * E-Mail-Versand über das feste SMTP-Konto aus config.php (SMTP_*-Konstanten)
 * mit PHPMailer. senden() liefert die gesendete Nachricht als MIME-Text für das
 * Archiv. Mit $testSender wird nichts verschickt: Der Rückruf erhält die fertige
 * Nachricht (für Tests ohne SMTP-Server).
 */
final class Mailversand
{
    /**
     * @param array{host: string, port: int, sicherheit: string, user: string, pass: string, absender: string, absender_name: string, modus?: string} $konfig
     *        modus: 'smtp' (Standard), 'mail' (PHP mail() über den Mailserver des Webspace, ohne ausgehende
     *        Verbindung) oder 'auto' (erst SMTP, bei fehlender Verbindung mail())
     */
    public function __construct(private array $konfig, private ?Closure $testSender = null)
    {
    }

    /** Ist der Versand in config.php eingerichtet (Absender und – außer im Modus „mail“ – SMTP-Server)? */
    public static function konfiguriert(): bool
    {
        $modus = defined('SMTP_MODUS') ? strtolower(trim((string) SMTP_MODUS)) : 'smtp';
        foreach ($modus === 'mail' ? ['SMTP_ABSENDER'] : ['SMTP_HOST', 'SMTP_ABSENDER'] as $konstante) {
            if (!defined($konstante) || trim((string) constant($konstante)) === '') {
                return false;
            }
        }
        return true;
    }

    public static function ausKonfiguration(): self
    {
        if (!self::konfiguriert()) {
            throw new RuntimeException('Der E-Mail-Versand ist noch nicht eingerichtet (SMTP-Angaben in config.php fehlen).');
        }
        $wert = static fn(string $konstante, mixed $vorgabe): mixed => defined($konstante) ? constant($konstante) : $vorgabe;
        return new self([
            'host'          => (string) $wert('SMTP_HOST', ''),
            'port'          => (int) $wert('SMTP_PORT', 587),
            'sicherheit'    => strtolower((string) $wert('SMTP_SICHERHEIT', 'tls')),
            'user'          => (string) $wert('SMTP_USER', ''),
            'pass'          => (string) $wert('SMTP_PASS', ''),
            'absender'      => (string) SMTP_ABSENDER,
            'absender_name' => (string) $wert('SMTP_ABSENDER_NAME', ''),
            'modus'         => strtolower(trim((string) $wert('SMTP_MODUS', 'smtp'))),
        ]);
    }

    /** Absenderadresse des SMTP-Kontos (für die Anzeige). */
    public function absender(): string
    {
        return $this->konfig['absender'];
    }

    /**
     * Sendet eine Mail: mit 'html' als HTML-Mail und 'text' als Textfassung daneben,
     * sonst als reine Textmail. 'bilder' (Content-ID => Datei) werden eingebettet.
     *
     * @param array{an: string, an_name: string, cc: list<string>, betreff: string, text: string, html?: string, bilder?: array<string, string>, antwort: ?string} $mail
     * @param list<array{pfad: string, name: string, mime: string}> $anhaenge
     * @return string die gesendete Nachricht (MIME)
     * @throws RuntimeException mit der Meldung des SMTP-Servers
     */
    public function senden(array $mail, array $anhaenge): string
    {
        $m = new PHPMailer(true);
        try {
            $m->CharSet = PHPMailer::CHARSET_UTF8;
            $m->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
            // Immer SMTP: Nur dann stehen To und Subject auch im Kopf der archivierten Nachricht.
            $m->isSMTP();
            $m->setFrom($this->konfig['absender'], self::zeile($this->konfig['absender_name']));
            $m->addAddress($mail['an'], self::zeile($mail['an_name']));
            foreach ($mail['cc'] as $cc) {
                $m->addCC($cc);
            }
            if (($mail['antwort'] ?? null) !== null && strcasecmp($mail['antwort'], $this->konfig['absender']) !== 0) {
                $m->addReplyTo($mail['antwort']);
            }
            $m->Subject = self::zeile($mail['betreff']);
            if (($mail['html'] ?? '') !== '') {
                $m->isHTML(true);
                $m->Body = $mail['html'];
                $m->AltBody = $mail['text'];
                foreach ($mail['bilder'] ?? [] as $cid => $pfad) {
                    if (str_contains($mail['html'], 'cid:' . $cid)) {
                        $m->addEmbeddedImage($pfad, $cid, basename($pfad));
                    }
                }
            } else {
                $m->isHTML(false);
                $m->Body = $mail['text'];
            }
            foreach ($anhaenge as $a) {
                $m->addAttachment($a['pfad'], $a['name'], PHPMailer::ENCODING_BASE64, $a['mime']);
            }

            if ($this->testSender !== null) {
                $m->preSend();
                $mime = $m->getSentMIMEMessage();
                ($this->testSender)($mime);
                return $mime;
            }

            $modus = $this->konfig['modus'] ?? 'smtp';
            if ($modus !== 'mail') {
                $m->Host = $this->konfig['host'];
                $m->Port = $this->konfig['port'];
                $m->SMTPAuth = $this->konfig['user'] !== '';
                $m->Username = $this->konfig['user'];
                $m->Password = $this->konfig['pass'];
                // Zugangsdaten nie unverschlüsselt übertragen: ohne tls/ssl kein SMTP-Login.
                if ($m->SMTPAuth && !in_array($this->konfig['sicherheit'], ['ssl', 'tls'], true)) {
                    throw new RuntimeException('SMTP_SICHERHEIT muss „tls“ oder „ssl“ sein, sonst würde das Passwort unverschlüsselt gesendet.');
                }
                $m->SMTPSecure = match ($this->konfig['sicherheit']) {
                    'ssl'   => PHPMailer::ENCRYPTION_SMTPS,
                    'tls'   => PHPMailer::ENCRYPTION_STARTTLS,
                    default => '',
                };
                $m->SMTPAutoTLS = $this->konfig['sicherheit'] === 'tls';
                $m->Timeout = 20;
                try {
                    $m->send();
                    return $m->getSentMIMEMessage();
                } catch (PHPMailerException $e) {
                    // Kein Verbindungsaufbau (z. B. SMTP auf dem Webspace gesperrt): im Modus „auto“ über mail() senden.
                    if ($modus !== 'auto' || !preg_match('/connect/i', $m->ErrorInfo . ' ' . $e->getMessage())) {
                        throw $e;
                    }
                }
            }
            $m->isMail();
            $m->Sender = $this->konfig['absender'];
            $m->send();
            // Bei mail() fehlen To und Subject im Kopf der Nachricht: für die Archivkopie ergänzen.
            return 'To: ' . $m->addrFormat([$mail['an'], self::zeile($mail['an_name'])]) . "\r\n"
                . 'Subject: ' . $m->encodeHeader(self::zeile($mail['betreff'])) . "\r\n"
                . $m->getSentMIMEMessage();
        } catch (PHPMailerException $e) {
            $meldung = $m->ErrorInfo !== '' ? $m->ErrorInfo : $e->getMessage();
            if (($this->konfig['modus'] ?? 'smtp') !== 'mail') {
                $meldung .= ' [Server ' . $this->konfig['host'] . ':' . $this->konfig['port'] . ', ' . $this->konfig['sicherheit'] . ']';
            }
            throw new RuntimeException($meldung, 0, $e);
        }
    }

    private static function zeile(string $text): string
    {
        return trim((string) preg_replace('/[\r\n\t]+/', ' ', $text));
    }
}
