<?php
declare(strict_types=1);

/** Verschlüsselung kleiner Geheimnisse (z. B. KI-Schlüssel) mit AES-256-GCM; Schlüssel aus APP_SCHLUESSEL. */
final class Krypto
{
    private static function schluessel(): string
    {
        return hash('sha256', 'kbs-krypto|' . APP_SCHLUESSEL, true);
    }

    public static function verschluesseln(string $klartext): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $chiffre = openssl_encrypt($klartext, 'aes-256-gcm', self::schluessel(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($chiffre === false) {
            throw new RuntimeException('Verschlüsselung fehlgeschlagen.');
        }
        return 'v1:' . base64_encode($iv . $tag . $chiffre);
    }

    public static function entschluesseln(string $text): ?string
    {
        if (!str_starts_with($text, 'v1:')) {
            return null;
        }
        $roh = base64_decode(substr($text, 3), true);
        if ($roh === false || strlen($roh) < 29) {
            return null;
        }
        $klar = openssl_decrypt(substr($roh, 28), 'aes-256-gcm', self::schluessel(), OPENSSL_RAW_DATA, substr($roh, 0, 12), substr($roh, 12, 16));
        return $klar === false ? null : $klar;
    }

    /** HMAC mit dem App-Schlüssel (für Signaturen). */
    public static function hmac(string $daten): string
    {
        return hash_hmac('sha256', $daten, 'kbs-hmac|' . APP_SCHLUESSEL);
    }
}
