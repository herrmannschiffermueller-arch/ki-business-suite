<?php
declare(strict_types=1);

/**
 * „Passwort ändern?“ auf der Anmeldeseite: Mit Organisations-ID und Benutzername fordert ein Benutzer ein neues,
 * zufälliges Passwort (10 Zeichen) an; es kommt per E-Mail an die hinterlegte Adresse.
 *
 * Damit niemand fremde Zugänge sperren kann, gilt das bisherige Passwort weiter: Das neue steht nur als Hash in
 * kbs_benutzer.neues_passwort_hash, ist NEUES_GUELTIG_STUNDEN gültig und wird erst bei der ersten Anmeldung damit zum
 * eigentlichen Passwort (Auth::pruefen). Eine Anmeldung mit dem bisherigen Passwort verwirft es.
 * Die Rückmeldung ist immer gleich – sie verrät nicht, ob es den Benutzer gibt.
 *
 * Berechtigt sind aktive Benutzer freigegebener Organisationen und – nach dem Vertragsende (Status „beendet“) –
 * nur noch aktive Administratoren, für den Download des Datenexports (Kuendigung::abholen).
 */
final class PasswortNeu
{
    public const LAENGE = 10;
    public const NEUES_GUELTIG_STUNDEN = 24;
    public const MAX_JE_NAME = 3;   // Anforderungen je Benutzername …
    public const MAX_JE_IP = 10;    // … bzw. je IP-Adresse innerhalb einer Stunde

    public const RUECKMELDUNG = 'Wenn Organisations-ID und Benutzername stimmen, ist ein neues Passwort an die hinterlegte E-Mail-Adresse unterwegs. '
        . 'Dein bisheriges Passwort gilt weiter, bis du dich mit dem neuen anmeldest.';

    /** Zeichenvorrat ohne leicht verwechselbare Zeichen (0/O, 1/l/I). */
    private const GROSS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const KLEIN = 'abcdefghijkmnpqrstuvwxyz';
    private const ZIFFERN = '23456789';
    private const SONDER = '!#$%&*+-=?@';

    public function __construct(private PDO $pdo)
    {
    }

    /** Zufälliges Passwort (Standard 10 Zeichen), mindestens je ein Groß-, Kleinbuchstabe, eine Ziffer und ein Sonderzeichen. */
    public static function erzeugen(int $laenge = self::LAENGE): string
    {
        $alle = self::GROSS . self::KLEIN . self::ZIFFERN . self::SONDER;
        $zeichen = [];
        foreach ([self::GROSS, self::KLEIN, self::ZIFFERN, self::SONDER] as $gruppe) {
            $zeichen[] = $gruppe[random_int(0, strlen($gruppe) - 1)];
        }
        while (count($zeichen) < max(4, $laenge)) {
            $zeichen[] = $alle[random_int(0, strlen($alle) - 1)];
        }
        for ($i = count($zeichen) - 1; $i > 0; $i--) { // Fisher-Yates mit kryptografischem Zufall
            $j = random_int(0, $i);
            [$zeichen[$i], $zeichen[$j]] = [$zeichen[$j], $zeichen[$i]];
        }
        return implode('', $zeichen);
    }

    private function anfragen(string $schluessel, int $jetzt): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_anmeldeversuche WHERE schluessel = ? AND zeit > ?');
        $stmt->execute([$schluessel, date('Y-m-d H:i:s', $jetzt - 3600)]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Fordert ein neues Passwort an. Wirft EingabeFehler nur bei zu vielen Anforderungen; sonst still, auch wenn es
     * den Benutzer nicht gibt. $senden bekommt (E-Mail, Name, Mail-Array) – in Tests eine Attrappe.
     * Gibt true zurück, wenn eine Mail versendet wurde (nur für Tests und das Protokoll).
     */
    public function anfordern(string $kennung, string $benutzername, string $ip, string $anmeldeUrl, ?callable $senden = null, ?int $jetzt = null): bool
    {
        $jetzt ??= time();
        $bn = Benutzer::normalisiereName($benutzername);
        $kennung = Organisationen::kennungNormalisieren($kennung);
        $kName = 'pw:' . ($kennung !== '' ? $kennung . ':' : '') . $bn;
        $kIp = 'pwip:' . $ip;
        if ($this->anfragen($kName, $jetzt) >= self::MAX_JE_NAME || $this->anfragen($kIp, $jetzt) >= self::MAX_JE_IP) {
            throw new EingabeFehler('Zu viele Anforderungen. Bitte versuche es in einer Stunde noch einmal.');
        }
        $merken = $this->pdo->prepare('INSERT INTO kbs_anmeldeversuche (schluessel, zeit) VALUES (?, ?)');
        $merken->execute([$kName, date('Y-m-d H:i:s', $jetzt)]);
        $merken->execute([$kIp, date('Y-m-d H:i:s', $jetzt)]);

        if ($bn === '' || $kennung === '') {
            return false;
        }
        $stmt = $this->pdo->prepare("SELECT b.id, b.org_id, b.benutzername, b.name, b.email, b.aktiv, b.rolle, o.kennung, o.name AS org_name, o.freigabe_status
            FROM kbs_benutzer b JOIN kbs_organisationen o ON o.id = b.org_id WHERE o.kennung = ? AND b.benutzername = ?");
        $stmt->execute([$kennung, $bn]);
        $b = $stmt->fetch();
        // Nach dem Vertragsende („beendet“) brauchen nur noch Administratoren ein Passwort – für den Download des
        // Datenexports (Kuendigung::abholen); die Anmeldung bleibt gesperrt (Auth::pruefen).
        $berechtigt = $b && ($b['freigabe_status'] === 'freigegeben' || ($b['freigabe_status'] === 'beendet' && $b['rolle'] === 'admin'));
        if (!$berechtigt || !hash_equals((string)$b['kennung'], $kennung) || (int)$b['aktiv'] !== 1
            || !filter_var(trim((string)$b['email']), FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $passwort = self::erzeugen();
        $bis = $jetzt + self::NEUES_GUELTIG_STUNDEN * 3600;
        $this->pdo->prepare('UPDATE kbs_benutzer SET neues_passwort_hash = ?, neues_passwort_bis = ? WHERE id = ?')
            ->execute([Benutzer::hash($passwort), date('Y-m-d H:i:s', $bis), $b['id']]);
        $senden ??= static fn(string $an, string $name, array $mail) => Mail::senden($an, $name, $mail);
        $senden(trim((string)$b['email']), (string)$b['name'], self::mail($b, $passwort, $bis, $anmeldeUrl));
        return true;
    }

    /**
     * Mail mit dem neuen Passwort (Design der Suite, MailVorlage). Für eine beendete Organisation ($b['freigabe_status'])
     * ohne Anmeldelink: Das Passwort dient dann nur noch dem Download des Datenexports.
     */
    public static function mail(array $b, string $passwort, int $bis, string $anmeldeUrl): array
    {
        if (($b['freigabe_status'] ?? '') === 'beendet') {
            return [
                'betreff' => 'Ihr neues Passwort für den Download – KI Business Suite',
                'anrede' => 'Guten Tag ' . $b['name'] . ',',
                'text' => 'für Ihren Zugang zur KI Business Suite („' . $b['org_name'] . '“) wurde ein neues Passwort angefordert. '
                    . 'Der Vertrag Ihrer Organisation ist beendet; mit dem Passwort können Sie Ihre Daten herunterladen. '
                    . 'Öffnen Sie dazu den Link aus unserer E-Mail „Ihre Daten aus der KI Business Suite zum Herunterladen“ und geben Sie '
                    . 'Benutzername und neues Passwort bis ' . date('d.m.Y, H:i', $bis) . ' Uhr ein; danach verfällt es.',
                'angaben' => [
                    ['Organisations-ID', (string)$b['kennung']],
                    ['Benutzername', (string)$b['benutzername']],
                    ['Neues Passwort', $passwort],
                    ['Gültig bis', date('d.m.Y, H:i', $bis) . ' Uhr'],
                ],
                'nachsatz' => 'Ihr bisheriges Passwort gilt weiter, bis Sie zum ersten Mal mit dem neuen herunterladen.' . "\n\n"
                    . 'Haben Sie kein neues Passwort angefordert? Dann können Sie diese Nachricht ignorieren – Ihr Zugang bleibt unverändert.',
                'gruss' => 'Viele Grüße',
                'absender' => 'Ihre KI Business Suite',
                'von' => Mail::noreply(),
            ];
        }
        return [
            'betreff' => 'Ihr neues Passwort – KI Business Suite',
            'anrede' => 'Guten Tag ' . $b['name'] . ',',
            'text' => 'für Ihren Zugang zur KI Business Suite („' . $b['org_name'] . '“) wurde ein neues Passwort angefordert. '
                . 'Melden Sie sich damit bis ' . date('d.m.Y, H:i', $bis) . ' Uhr an; danach verfällt es.',
            'angaben' => [
                ['Organisations-ID', (string)$b['kennung']],
                ['Benutzername', (string)$b['benutzername']],
                ['Neues Passwort', $passwort],
                ['Gültig bis', date('d.m.Y, H:i', $bis) . ' Uhr'],
            ],
            'knopf' => ['text' => 'Jetzt anmelden', 'url' => $anmeldeUrl],
            'nachsatz' => 'Ihr bisheriges Passwort gilt weiter, bis Sie sich mit dem neuen anmelden. Wählen Sie danach unter '
                . 'Einstellungen → Mein Profil ein eigenes Passwort.' . "\n\n"
                . 'Haben Sie kein neues Passwort angefordert? Dann können Sie diese Nachricht ignorieren – Ihr Zugang bleibt unverändert.',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }
}
