<?php
declare(strict_types=1);

// Schlanker MIME-Leser: Kopfzeilen decodieren und den lesbaren Text aus einer Rohmail holen.

class Mime
{
    public static function trenneKopfUndKoerper(string $roh): array
    {
        $roh = str_replace("\r\n", "\n", $roh);
        $pos = strpos($roh, "\n\n");
        if ($pos === false) {
            return [$roh, ''];
        }
        return [substr($roh, 0, $pos), substr($roh, $pos + 2)];
    }

    // Liefert die Kopfzeilen als [kleingeschriebener Name => decodierter Wert]; mehrzeilige Werte sind entfaltet.
    public static function kopfzeilen(string $kopf): array
    {
        $kopf = preg_replace("/\n[ \t]+/", ' ', str_replace("\r\n", "\n", $kopf));
        $ergebnis = [];
        foreach (explode("\n", $kopf) as $zeile) {
            if (!str_contains($zeile, ':')) {
                continue;
            }
            [$name, $wert] = explode(':', $zeile, 2);
            $name = strtolower(trim($name));
            if (!isset($ergebnis[$name])) {
                $ergebnis[$name] = trim($wert);
            }
        }
        return $ergebnis;
    }

    public static function dekodiereKopf(string $wert): string
    {
        if (!str_contains($wert, '=?')) {
            return trim(self::alsUtf8($wert));
        }
        $text = function_exists('iconv_mime_decode')
            ? @iconv_mime_decode($wert, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8')
            : false;
        if ($text === false || $text === '') {
            $text = function_exists('mb_decode_mimeheader') ? mb_decode_mimeheader($wert) : $wert;
        }
        return trim(self::alsUtf8((string) $text));
    }

    // Alte Mailprogramme schreiben Umlaute ohne Kodierung in den Kopf, dann meist in Windows-1252.
    private static function alsUtf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }

    // „Name <adresse>“ → Name, sonst die Adresse.
    public static function absenderName(string $von): string
    {
        $von = self::dekodiereKopf($von);
        if (preg_match('/^\s*"?([^"<]*?)"?\s*<([^>]+)>/', $von, $m)) {
            return trim($m[1]) !== '' ? trim($m[1]) : trim($m[2]);
        }
        return trim($von, " <>\"") ?: 'unbekannt';
    }

    public static function parameter(string $wert, string $name): ?string
    {
        if (preg_match('/(?:^|;)\s*' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|([^;\s]*))/i', $wert, $m)) {
            return $m[1] !== '' ? $m[1] : ($m[2] ?? null);
        }
        return null;
    }

    private static function dekodiereKoerper(string $koerper, string $kodierung, ?string $zeichensatz): string
    {
        $kodierung = strtolower(trim($kodierung));
        if ($kodierung === 'base64') {
            $koerper = (string) base64_decode(preg_replace('/\s+/', '', $koerper), false);
        } elseif ($kodierung === 'quoted-printable') {
            $koerper = quoted_printable_decode($koerper);
        }
        $zeichensatz = strtoupper(trim((string) $zeichensatz, " \"'"));
        if ($zeichensatz !== '' && $zeichensatz !== 'UTF-8' && $zeichensatz !== 'US-ASCII') {
            $umgewandelt = @mb_convert_encoding($koerper, 'UTF-8', $zeichensatz);
            if (is_string($umgewandelt)) {
                return $umgewandelt;
            }
        }
        return mb_check_encoding($koerper, 'UTF-8') ? $koerper : (string) mb_convert_encoding($koerper, 'UTF-8', 'ISO-8859-1');
    }

    public static function htmlZuText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)\b.*?</\1>#is', ' ', $html);
        $html = preg_replace('#</p>#i', "\n\n", (string) $html);
        $html = preg_replace('#<br\s*/?>|</div>|</tr>|</li>#i', "\n", (string) $html);
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\xC2\xA0]+/", ' ', $text);
        return trim((string) preg_replace("/\n\s*\n\s*\n+/", "\n\n", (string) $text));
    }

    /**
     * Zerlegt eine Rohmail. Rückgabe: ['kopf' => [...], 'text' => string, 'html' => string].
     * Tolerant gegenüber abgeschnittenen Mails (fehlende End-Grenze).
     */
    public static function parse(string $roh): array
    {
        [$kopfRoh, $koerper] = self::trenneKopfUndKoerper($roh);
        $kopf = self::kopfzeilen($kopfRoh);
        $teile = ['text' => '', 'html' => ''];
        self::sammle($kopf, $koerper, $teile, 0);
        return ['kopf' => $kopf, 'text' => trim($teile['text']), 'html' => trim($teile['html'])];
    }

    private static function sammle(array $kopf, string $koerper, array &$teile, int $tiefe): void
    {
        $typ = $kopf['content-type'] ?? 'text/plain';
        $art = strtolower(trim(explode(';', $typ)[0]));
        if (str_starts_with($art, 'multipart/')) {
            $grenze = self::parameter($typ, 'boundary');
            if ($grenze === null || $grenze === '' || $tiefe >= self::MAX_TIEFE) {
                return;
            }
            $stuecke = explode('--' . $grenze, $koerper);
            array_shift($stuecke);
            foreach ($stuecke as $stueck) {
                if (str_starts_with($stueck, '--')) {
                    break;
                }
                [$k, $b] = self::trenneKopfUndKoerper(ltrim($stueck, "\r\n"));
                self::sammle(self::kopfzeilen($k), $b, $teile, $tiefe + 1);
            }
            return;
        }
        if (stripos($kopf['content-disposition'] ?? '', 'attachment') === 0) {
            return;
        }
        if ($art === 'text/plain' || $art === 'text/html') {
            $text = self::dekodiereKoerper($koerper, $kopf['content-transfer-encoding'] ?? '7bit', self::parameter($typ, 'charset'));
            $schluessel = $art === 'text/html' ? 'html' : 'text';
            $teile[$schluessel] .= ($teile[$schluessel] !== '' ? "\n\n" : '') . $text;
        }
    }

    private const MAX_TIEFE = 10;
    private const MAX_ANHAENGE = 30;

    /**
     * Die Anhänge einer Rohmail (eingebettete Bilder mit Content-ID zählen nicht).
     *
     * @return list<array{name:string, typ:string, inhalt:string}>
     */
    public static function anhaenge(string $roh): array
    {
        $crlf = str_contains($roh, "\r\n"); // trenneKopfUndKoerper() vereinheitlicht die Zeilenenden
        [$kopf, $koerper] = self::trenneKopfUndKoerper($roh);
        $liste = [];
        self::sammleAnhaenge(self::kopfzeilen($kopf), $koerper, $crlf, 0, $liste);
        return $liste;
    }

    private static function sammleAnhaenge(array $kopf, string $koerper, bool $crlf, int $tiefe, array &$liste): void
    {
        $typ = $kopf['content-type'] ?? 'text/plain';
        $art = strtolower(trim(explode(';', $typ)[0]));
        if (str_starts_with($art, 'multipart/')) {
            $grenze = self::parameter($typ, 'boundary');
            if ($grenze === null || $grenze === '' || $tiefe >= self::MAX_TIEFE) {
                return;
            }
            $stuecke = explode('--' . $grenze, $koerper);
            array_shift($stuecke);
            foreach ($stuecke as $stueck) {
                if (str_starts_with($stueck, '--')) {
                    break;
                }
                [$k, $b] = self::trenneKopfUndKoerper(ltrim($stueck, "\r\n"));
                // Der Zeilenumbruch vor der nächsten Grenze gehört nicht zum Inhalt
                self::sammleAnhaenge(self::kopfzeilen($k), str_ends_with($b, "\n") ? substr($b, 0, -1) : $b, $crlf, $tiefe + 1, $liste);
            }
            return;
        }
        $verteilung = $kopf['content-disposition'] ?? '';
        $name = self::dateiParameter($verteilung, 'filename') ?? self::dateiParameter($typ, 'name');
        $ist = stripos($verteilung, 'attachment') === 0
            || ($name !== null && !isset($kopf['content-id']) && $art !== 'text/plain' && $art !== 'text/html');
        if (!$ist || count($liste) >= self::MAX_ANHAENGE) {
            return;
        }
        $kodierung = strtolower(trim($kopf['content-transfer-encoding'] ?? '7bit'));
        if ($kodierung === 'base64') {
            $inhalt = (string)base64_decode((string)preg_replace('/\s+/', '', $koerper), false);
        } else {
            $inhalt = $crlf ? str_replace("\n", "\r\n", $koerper) : $koerper;
            if ($kodierung === 'quoted-printable') {
                $inhalt = quoted_printable_decode($inhalt);
            }
        }
        $name ??= 'anhang-' . (count($liste) + 1) . ($art === 'message/rfc822' ? '.eml' : '');
        $liste[] = [
            'name' => self::reinerName($name),
            'typ' => preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#D', $art) ? $art : 'application/octet-stream',
            'inhalt' => $inhalt,
        ];
    }

    private const MAX_EINGEBETTET = 3 * 1024 * 1024;

    /** Eingebettete Bilder (Content-ID) als data-Adressen, damit die Anzeige nichts nachladen muss. @return array<string,string> */
    public static function eingebettet(string $roh): array
    {
        $bilder = [];
        $rest = self::MAX_EINGEBETTET;
        self::sammleEingebettet($roh, 0, $bilder, $rest);
        return $bilder;
    }

    private static function sammleEingebettet(string $teil, int $tiefe, array &$bilder, int &$rest): void
    {
        [$kopfRoh, $koerper] = self::trenneKopfUndKoerper($teil);
        $kopf = self::kopfzeilen($kopfRoh);
        $typ = $kopf['content-type'] ?? 'text/plain';
        $art = strtolower(trim(explode(';', $typ)[0]));
        if (str_starts_with($art, 'multipart/')) {
            $grenze = self::parameter($typ, 'boundary');
            if ($grenze === null || $grenze === '' || $tiefe >= self::MAX_TIEFE) {
                return;
            }
            $stuecke = explode('--' . $grenze, $koerper);
            array_shift($stuecke);
            foreach ($stuecke as $stueck) {
                if (str_starts_with($stueck, '--')) {
                    break;
                }
                self::sammleEingebettet(ltrim($stueck, "\r\n"), $tiefe + 1, $bilder, $rest);
            }
            return;
        }
        $id = trim($kopf['content-id'] ?? '', " <>");
        if ($id === '' || !preg_match('#^image/(png|jpe?g|gif|webp)$#D', $art)
            || strtolower(trim($kopf['content-transfer-encoding'] ?? '')) !== 'base64') {
            return;
        }
        $daten = (string)preg_replace('/[^A-Za-z0-9+\/=]/', '', $koerper);
        if (strlen($daten) <= $rest) {
            $rest -= strlen($daten);
            $bilder[$id] = "data:$art;base64,$daten";
        }
    }

    /** Sicherer Dateiname ohne Steuer-, Richtungs- und Zeilenzeichen, die eine Anzeige (etwa die Freigabe) verfälschen. */
    public static function reinerName(string $name): string
    {
        return Archiv::sichererDateiname((string)preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', mb_scrub($name, 'UTF-8')));
    }

    /** Dateiname aus einem Kopfparameter, auch kodiert oder auf mehrere Teile verteilt (RFC 2231). */
    private static function dateiParameter(string $wert, string $name): ?string
    {
        if (preg_match_all('/(?:^|;)\s*' . $name . '\*(?:(\d{1,2})(\*)?)?\s*=\s*(?:"([^"]*)"|([^;]*))/i', $wert, $treffer, PREG_SET_ORDER)) {
            $teile = [];
            $zeichensatz = 'UTF-8';
            foreach ($treffer as $t) {
                $nr = ($t[1] ?? '') === '' ? 0 : (int)$t[1];
                $kodiert = ($t[1] ?? '') === '' || ($t[2] ?? '') === '*';
                $stueck = ($t[3] ?? '') !== '' ? $t[3] : trim($t[4] ?? '');
                if ($kodiert) {
                    if ($nr === 0 && preg_match("/^([A-Za-z0-9._-]*)'[^']*'(.*)$/s", $stueck, $m)) {
                        $zeichensatz = $m[1] !== '' ? strtoupper($m[1]) : $zeichensatz;
                        $stueck = $m[2];
                    }
                    $stueck = rawurldecode($stueck);
                }
                $teile[$nr] = $stueck;
            }
            ksort($teile);
            $text = implode('', $teile);
            if ($zeichensatz !== 'UTF-8' && in_array($zeichensatz, ['ISO-8859-1', 'ISO-8859-15', 'WINDOWS-1252'], true)) {
                $text = (string)mb_convert_encoding($text, 'UTF-8', $zeichensatz === 'WINDOWS-1252' ? 'Windows-1252' : $zeichensatz);
            }
            return mb_scrub($text, 'UTF-8');
        }
        $einfach = self::parameter($wert, $name);
        return $einfach === null || $einfach === '' ? null : mb_scrub(self::dekodiereKopf($einfach), 'UTF-8');
    }

    // Lesbarer Text: bevorzugt Klartext, sonst aus HTML gewonnen.
    public static function lesbarerText(array $geparst): string
    {
        return $geparst['text'] !== '' ? $geparst['text'] : self::htmlZuText($geparst['html']);
    }
}
