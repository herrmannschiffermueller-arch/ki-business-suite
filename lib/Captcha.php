<?php
declare(strict_types=1);

/**
 * „Ich bin kein Roboter“ ohne Drittanbieter: Rechenaufgabe (Proof of Work).
 * Der Server wählt eine Zufallszahl n und schickt sha256(salt . n) samt HMAC-Signatur. Der Browser probiert
 * 0 … max durch, bis der Hash passt. Jede gelöste Aufgabe gilt nur einmal und 10 Minuten.
 * Dazu: Honigtopf-Feld (muss leer sein) und Mindestausfüllzeit (signierter Zeitstempel).
 */
final class Captcha
{
    public const GUELTIG_SEKUNDEN = 600;
    public const MINDESTZEIT_SEKUNDEN = 3;
    public const HONIGTOPF = 'firmen_webseite_2';

    public static function aufgabe(?int $max = null, ?int $jetzt = null): array
    {
        $max ??= CAPTCHA_MAX;
        $jetzt ??= time();
        $ablauf = $jetzt + self::GUELTIG_SEKUNDEN;
        $salt = bin2hex(random_bytes(12)) . '.' . $ablauf;
        $zahl = random_int(0, $max);
        $hash = hash('sha256', $salt . $zahl);
        return ['salt' => $salt, 'hash' => $hash, 'max' => $max, 'signatur' => Krypto::hmac($salt . '|' . $hash)];
    }

    /** Signierter Startzeitpunkt des Formulars (für die Mindestausfüllzeit). */
    public static function startMarke(?int $jetzt = null): string
    {
        $t = (string)($jetzt ?? time());
        return $t . '.' . Krypto::hmac('start|' . $t);
    }

    /**
     * Prüft Lösung, Honigtopf und Mindestzeit. Wirft EingabeFehler mit verständlicher Meldung.
     * $post['captcha'] ist Base64-JSON aus dem Browser: {salt, hash, zahl, signatur}.
     */
    public static function pruefen(PDO $pdo, array $post, ?int $jetzt = null): void
    {
        $jetzt ??= time();
        if (trim((string)($post[self::HONIGTOPF] ?? '')) !== '') {
            throw new EingabeFehler('Die Sicherheitsprüfung ist fehlgeschlagen.');
        }
        $marke = explode('.', (string)($post['formular_start'] ?? ''), 2);
        if (count($marke) !== 2 || !hash_equals(Krypto::hmac('start|' . $marke[0]), $marke[1])
            || $jetzt - (int)$marke[0] < self::MINDESTZEIT_SEKUNDEN || $jetzt - (int)$marke[0] > 3 * 3600) {
            throw new EingabeFehler('Das Formular wurde zu schnell oder nach zu langer Zeit abgeschickt. Bitte lade die Seite neu und versuche es noch einmal.');
        }
        $daten = json_decode((string)base64_decode((string)($post['captcha'] ?? ''), true), true);
        if (!is_array($daten) || !isset($daten['salt'], $daten['hash'], $daten['zahl'], $daten['signatur'])) {
            throw new EingabeFehler('Bitte bestätige „Ich bin kein Roboter“.');
        }
        [$salt, $hash, $signatur] = [(string)$daten['salt'], (string)$daten['hash'], (string)$daten['signatur']];
        if (!hash_equals(Krypto::hmac($salt . '|' . $hash), $signatur)) {
            throw new EingabeFehler('Die Sicherheitsprüfung ist ungültig. Bitte bestätige „Ich bin kein Roboter“ erneut.');
        }
        $ablauf = (int)(explode('.', $salt, 2)[1] ?? 0);
        if ($ablauf < $jetzt) {
            throw new EingabeFehler('Die Sicherheitsprüfung ist abgelaufen. Bitte bestätige „Ich bin kein Roboter“ erneut.');
        }
        if (!hash_equals($hash, hash('sha256', $salt . (int)$daten['zahl']))) {
            throw new EingabeFehler('Die Sicherheitsprüfung ist fehlgeschlagen.');
        }
        $pdo->prepare('DELETE FROM kbs_captcha_verbraucht WHERE ablauf < ?')->execute([date('Y-m-d H:i:s', $jetzt)]);
        try {
            $pdo->prepare('INSERT INTO kbs_captcha_verbraucht (signatur, ablauf) VALUES (?, ?)')
                ->execute([$signatur, date('Y-m-d H:i:s', $ablauf)]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new EingabeFehler('Diese Sicherheitsprüfung wurde schon verwendet. Bitte bestätige „Ich bin kein Roboter“ erneut.');
            }
            throw $e;
        }
    }

    /** Löst eine Aufgabe auf dem Server (nur für Tests). */
    public static function loesen(array $aufgabe): string
    {
        for ($n = 0; $n <= $aufgabe['max']; $n++) {
            if (hash('sha256', $aufgabe['salt'] . $n) === $aufgabe['hash']) {
                return base64_encode(json_encode(['salt' => $aufgabe['salt'], 'hash' => $aufgabe['hash'], 'zahl' => $n, 'signatur' => $aufgabe['signatur']]));
            }
        }
        throw new RuntimeException('Keine Lösung gefunden.');
    }
}
