<?php
declare(strict_types=1);

/**
 * Support der KI Business Suite: Telefonnummer und Formular (support.php, verlinkt in der Kopfzeile für alle
 * Benutzer und die Plattform-Administratoren). Eine Anfrage geht als Mail im Design der Suite an das Support-Postfach
 * (Antworten gehen direkt an den Absender), der Absender bekommt eine Eingangsbestätigung mit Vorgangsnummer.
 *
 * Empfänger überschreibbar mit SUPPORT_AN in config.php, Telefonnummer mit SUPPORT_TELEFON ('' = keine Anzeige).
 */
final class Support
{
    public const TELEFON = '0171 9467240';
    public const TELEFON_LINK = '+491719467240';
    public const EMAIL = 'kbs-support@hsc-sa.de';

    public const THEMEN = [
        'frage' => 'Frage zur Bedienung',
        'fehler' => 'Fehler melden',
        'abrechnung' => 'Vertrag und Abrechnung',
        'idee' => 'Wunsch oder Idee',
        'sonstiges' => 'Sonstiges',
    ];

    /** Höchstens so viele Anfragen je Sitzung und Stunde (gegen versehentliches Mehrfachsenden). */
    public const MAX_JE_STUNDE = 5;

    /** Angezeigte Telefonnummer; '' = diese Installation hat keine. */
    public static function telefon(): string
    {
        return defined('SUPPORT_TELEFON') ? trim((string)SUPPORT_TELEFON) : self::TELEFON;
    }

    /** Wählfolge für tel:-Links. */
    public static function telefonLink(): string
    {
        return defined('SUPPORT_TELEFON') ? (string)preg_replace('/[^0-9+]/', '', (string)SUPPORT_TELEFON) : self::TELEFON_LINK;
    }

    public static function empfaenger(): string
    {
        return defined('SUPPORT_AN') && (string)SUPPORT_AN !== '' ? (string)SUPPORT_AN : self::EMAIL;
    }

    /**
     * Prüft die Eingaben. $d: thema, betreff, nachricht, rueckruf (bool), telefon.
     * @return array{thema:string, betreff:string, nachricht:string, rueckruf:bool, telefon:string}
     */
    public static function pruefen(array $d): array
    {
        $thema = (string)($d['thema'] ?? '');
        if (!isset(self::THEMEN[$thema])) {
            throw new EingabeFehler('Bitte ein Thema wählen.');
        }
        $betreff = trim(preg_replace('/[\r\n\t]+/', ' ', (string)($d['betreff'] ?? '')) ?? '');
        if ($betreff === '' || mb_strlen($betreff) > 150) {
            throw new EingabeFehler('Bitte einen Betreff angeben (höchstens 150 Zeichen).');
        }
        $nachricht = trim((string)($d['nachricht'] ?? ''));
        if (mb_strlen($nachricht) < 10 || mb_strlen($nachricht) > 5000) {
            throw new EingabeFehler('Bitte beschreibe dein Anliegen (10 bis 5.000 Zeichen).');
        }
        $rueckruf = !empty($d['rueckruf']);
        $telefon = trim((string)($d['telefon'] ?? ''));
        if ($rueckruf && !preg_match('/^[0-9 +\/()-]{6,30}$/', $telefon)) {
            throw new EingabeFehler('Für einen Rückruf bitte eine gültige Telefonnummer angeben.');
        }
        return ['thema' => $thema, 'betreff' => $betreff, 'nachricht' => $nachricht, 'rueckruf' => $rueckruf, 'telefon' => $rueckruf ? $telefon : ''];
    }

    /** Vorgangsnummer wie „SUP-20261123-4F7A“. */
    public static function vorgangsnummer(?int $zeit = null): string
    {
        return 'SUP-' . date('Ymd', $zeit ?? time()) . '-' . strtoupper(bin2hex(random_bytes(2)));
    }

    /**
     * Sendet die Anfrage an den Support und die Bestätigung an den Absender. $absender: name, email, rolle
     * (z. B. „Administrator“, „Plattform-Administrator“), optional organisation und kennung.
     * Wirft EingabeFehler bei ungültiger Eingabe, RuntimeException wenn die Mail an den Support scheitert.
     * Gibt die Vorgangsnummer zurück.
     */
    public static function senden(array $absender, array $eingabe): string
    {
        $w = self::pruefen($eingabe);
        $nummer = self::vorgangsnummer();
        Mail::senden(self::empfaenger(), 'KBS-Support', self::anfrageMail($absender, $w, $nummer));
        // Bestätigung: ein Fehler hier macht die Anfrage nicht ungültig
        if (trim((string)$absender['email']) !== '') {
            try {
                Mail::senden((string)$absender['email'], (string)$absender['name'], self::bestaetigungMail($absender, $w, $nummer));
            } catch (Throwable $ex) {
                error_log('[KBS] Support-Bestätigung an ' . $absender['email'] . ' nicht verschickt: ' . $ex->getMessage());
            }
        }
        return $nummer;
    }

    /** Mail an das Support-Postfach; „Antworten“ geht direkt an den Absender. */
    public static function anfrageMail(array $absender, array $w, string $nummer): array
    {
        $angaben = [
            ['Vorgang', $nummer],
            ['Thema', self::THEMEN[$w['thema']]],
            ['Von', $absender['name'] . ' <' . $absender['email'] . '>'],
            ['Rolle', (string)($absender['rolle'] ?? '')],
        ];
        if (!empty($absender['organisation'])) {
            $angaben[] = ['Organisation', $absender['organisation'] . (!empty($absender['kennung']) ? ' (' . $absender['kennung'] . ')' : '')];
        }
        if ($w['rueckruf']) {
            $angaben[] = ['Rückruf erbeten', $w['telefon']];
        }
        $angaben[] = ['Eingegangen', date('d.m.Y, H:i') . ' Uhr'];
        return [
            'betreff' => '[' . $nummer . '] ' . self::THEMEN[$w['thema']] . ': ' . $w['betreff'],
            'anrede' => 'Neue Support-Anfrage aus der KI Business Suite:',
            'text' => $w['nachricht'],
            'angaben' => $angaben,
            'nachsatz' => 'Mit „Antworten“ geht die Antwort direkt an ' . $absender['name'] . '.',
            'gruss' => '',
            'absender' => 'KI Business Suite',
            'antwort' => (string)$absender['email'],
        ];
    }

    /** Eingangsbestätigung an den Absender. */
    public static function bestaetigungMail(array $absender, array $w, string $nummer): array
    {
        return [
            'betreff' => 'Ihre Support-Anfrage ' . $nummer . ' ist eingegangen – KI Business Suite',
            'anrede' => 'Guten Tag ' . $absender['name'] . ',',
            'text' => 'vielen Dank für Ihre Nachricht an den Support der KI Business Suite. Wir kümmern uns darum und melden uns '
                . ($w['rueckruf'] ? 'telefonisch unter ' . $w['telefon'] . ' oder ' : '') . 'per E-Mail bei Ihnen.'
                . "\n\nIhre Nachricht:\n" . $w['nachricht'],
            'angaben' => [
                ['Vorgang', $nummer],
                ['Thema', self::THEMEN[$w['thema']]],
                ['Betreff', $w['betreff']],
            ],
            'nachsatz' => self::telefon() !== '' ? 'Eilt es? Sie erreichen uns auch telefonisch unter ' . self::telefon() . '. Bitte nennen Sie dabei die Vorgangsnummer.' : '',
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihr Support der KI Business Suite',
            'von' => Mail::noreply(),
            'antwort' => self::empfaenger(),
        ];
    }

    /** Darf diese Sitzung noch eine Anfrage senden? Merkt sich den Zeitpunkt bei $merken. */
    public static function erlaubt(array &$sitzung, bool $merken = false, ?int $jetzt = null): bool
    {
        $jetzt ??= time();
        $liste = array_values(array_filter((array)($sitzung['support_gesendet'] ?? []), fn($t) => (int)$t > $jetzt - 3600));
        $ok = count($liste) < self::MAX_JE_STUNDE;
        if ($ok && $merken) {
            $liste[] = $jetzt;
        }
        $sitzung['support_gesendet'] = $liste;
        return $ok;
    }
}
