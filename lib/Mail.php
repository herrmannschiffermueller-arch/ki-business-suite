<?php
declare(strict_types=1);

/**
 * Versand der Mails, die die KI Business Suite selbst verschickt (Freigabe, Bestätigung), im eigenen Design
 * der Suite (MailVorlage, Logo per CID). Für den Versand selbst wird Mailversand (PHPMailer) der hsc-fbd-apps genutzt.
 *
 * Konfiguration (config.php):
 *   MAIL_MODUS     'datei' (lokal: Mail als HTML nach daten/test-mails/, nichts wird gesendet),
 *                  'mail' (PHP mail() des Webspace), 'smtp' oder 'auto' (siehe hsc-fbd-apps/lib/Mailversand.php)
 *   HSC_APPS_PFAD  Ordner der hsc-fbd-apps (Mailversand und PHPMailer)
 *   SMTP_*         Absender und – nur für 'smtp'/'auto' – Zugang zum SMTP-Server
 */
final class Mail
{
    /** Für Tests: fängt jede Mail ab, statt sie zu senden. fn(string $an, array $m, array $anhaenge): void */
    public static ?Closure $abfangen = null;

    private static function konstante(string $name, mixed $standard): mixed
    {
        return defined($name) ? constant($name) : $standard;
    }

    public static function modus(): string
    {
        return strtolower(trim((string)self::konstante('MAIL_MODUS', 'datei')));
    }

    /**
     * Sendet $m (Aufbau siehe MailVorlage) an $an, optional mit Anhängen [['name' => …, 'mime' => …, 'inhalt' => …]].
     * Wirft RuntimeException, wenn der Versand scheitert.
     */
    public static function senden(string $an, string $anName, array $m, array $anhaenge = []): void
    {
        if (self::$abfangen !== null) {
            (self::$abfangen)($an, $m, $anhaenge);
            return;
        }
        $bilder = MailVorlage::bilder($m);

        if (self::modus() === 'datei') {
            $ordner = KBS_WURZEL . '/daten/test-mails';
            if (!is_dir($ordner) && !mkdir($ordner, 0775, true) && !is_dir($ordner)) {
                throw new RuntimeException('Ordner für Test-Mails lässt sich nicht anlegen.');
            }
            $quellen = array_map(static fn(string $p): string => 'data:' . (str_ends_with($p, '.png') ? 'image/png' : (str_ends_with($p, '.webp') ? 'image/webp' : 'image/jpeg')) . ';base64,' . base64_encode((string)file_get_contents($p)), $bilder);
            $basis = $ordner . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
            $liste = '';
            foreach ($anhaenge as $a) {
                $name = (string)preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$a['name']);
                file_put_contents($basis . '-' . $name, (string)$a['inhalt']);
                $liste .= '<!-- Anhang: ' . basename($basis) . '-' . $name . " -->\n";
            }
            $kopf = (isset($m['von']) && filter_var($m['von'], FILTER_VALIDATE_EMAIL) ? "<!-- Von: {$m['von']} -->\n" : '')
                . (self::cc($m) !== [] ? '<!-- Cc: ' . implode(', ', self::cc($m)) . " -->\n" : '');
            file_put_contents($basis . '.html', "<!-- An: $an -->\n" . $kopf . $liste . MailVorlage::html($m, $quellen));
            return;
        }

        self::versandLaden();
        $temp = [];
        try {
            (new Mailversand([
                'host' => (string)self::konstante('SMTP_HOST', ''), 'port' => (int)self::konstante('SMTP_PORT', 587),
                'sicherheit' => strtolower((string)self::konstante('SMTP_SICHERHEIT', 'tls')),
                'user' => (string)self::konstante('SMTP_USER', ''), 'pass' => (string)self::konstante('SMTP_PASS', ''),
                'absender' => isset($m['von']) && filter_var($m['von'], FILTER_VALIDATE_EMAIL) ? (string)$m['von'] : (string)self::konstante('SMTP_ABSENDER', ''), 'absender_name' => (string)self::konstante('SMTP_ABSENDER_NAME', 'KI Business Suite'),
                'modus' => self::modus(),
            ]))->senden([
                'an' => $an, 'an_name' => $anName, 'cc' => self::cc($m),'betreff' => (string)$m['betreff'],
                'text' => MailVorlage::text($m), 'html' => MailVorlage::html($m),
                'bilder' => $bilder, 'antwort' => isset($m['antwort']) && filter_var($m['antwort'], FILTER_VALIDATE_EMAIL) ? (string)$m['antwort'] : null,
            ], self::anhangDateien($anhaenge, $temp));
        } finally {
            foreach ($temp as $t) {
                @unlink($t);
            }
        }
    }

    /** Absender für automatische Mails, auf die niemand antworten soll (MAIL_ABSENDER_NOREPLY, sonst noreply@hsc-sa.de). */
    public static function noreply(): string
    {
        return defined('MAIL_ABSENDER_NOREPLY') && (string)MAIL_ABSENDER_NOREPLY !== '' ? (string)MAIL_ABSENDER_NOREPLY : 'noreply@hsc-sa.de';
    }

    /** Gültige Cc-Adressen aus $m['cc'] (Liste), ohne Doppelte. @return list<string> */
    public static function cc(array $m): array
    {
        return array_values(array_unique(array_filter(array_map('trim', array_map('strval', (array)($m['cc'] ?? []))),
            static fn(string $a): bool => filter_var($a, FILTER_VALIDATE_EMAIL) !== false)));
    }

    /** Schreibt die Anhänge in temporäre Dateien (Mailversand erwartet Pfade); $temp sammelt sie zum Aufräumen. */
    private static function anhangDateien(array $anhaenge, array &$temp): array
    {
        $liste = [];
        foreach ($anhaenge as $a) {
            $pfad = tempnam(sys_get_temp_dir(), 'kbs');
            if ($pfad === false) {
                throw new RuntimeException('Anhang „' . $a['name'] . '“ lässt sich nicht vorbereiten.');
            }
            $temp[] = $pfad;
            if (file_put_contents($pfad, (string)$a['inhalt']) === false) {
                throw new RuntimeException('Anhang „' . $a['name'] . '“ lässt sich nicht vorbereiten.');
            }
            $liste[] = ['pfad' => $pfad, 'name' => (string)$a['name'], 'mime' => (string)($a['mime'] ?? 'application/octet-stream')];
        }
        return $liste;
    }

    /** Bindet Mailversand (samt PHPMailer) aus den hsc-fbd-apps ein. */
    private static function versandLaden(): void
    {
        if (class_exists('Mailversand', false)) {
            return;
        }
        $datei = rtrim((string)self::konstante('HSC_APPS_PFAD', KBS_WURZEL . '/../hsc-fbd-apps'), '/\\') . '/lib/Mailversand.php';
        if (!is_file($datei)) {
            throw new RuntimeException('Mailversand nicht gefunden – HSC_APPS_PFAD prüfen: ' . $datei);
        }
        require_once $datei;
    }
}
