<?php
declare(strict_types=1);

/**
 * Liest den Text aus Anhängen der Wissensdatenbank aus, damit er durchsuchbar wird: TXT, MD, CSV, DOCX, ODT, XLSX und PDF mit
 * Textebene (ohne PHP-Erweiterung zip, nur mit zlib). Wirft nie: Was sich nicht auslesen lässt (Scan, kaputte oder zu große
 * Datei, unbekanntes Format), ergibt null. Grenzen: höchstens 2 MB Text, entpackt höchstens 20 MB und 500 Einträge je
 * Datei, höchstens 10 Sekunden Laufzeit.
 */
final class WissenText
{
    public const MAX_TEXT = 2 * 1024 * 1024;
    public const MAX_ENTPACKT = 20 * 1024 * 1024;
    public const MAX_EINTRAEGE = 500;
    public const MAX_SEKUNDEN = 10;

    /** @param bool $seitenmarken PDF-Seiten durch einen Seitenvorschub (\f) trennen, damit sich Seitenzahlen angeben lassen */
    public static function auslesen(string $inhalt, string $mime, string $name, bool $seitenmarken = false): ?string
    {
        try {
            $ende = microtime(true) + self::MAX_SEKUNDEN;
            $endung = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $text = match (true) {
                $mime === 'application/pdf' || $endung === 'pdf' => WissenPdf::text($inhalt, $ende, $seitenmarken),
                str_contains($mime, 'wordprocessingml') || $endung === 'docx' => self::docx($inhalt),
                str_contains($mime, 'opendocument.text') || $endung === 'odt' => self::odt($inhalt),
                str_contains($mime, 'spreadsheetml') || $endung === 'xlsx' => self::xlsx($inhalt),
                // XML ohne Deklaration galt vor der Erkennung als application/xml als Text und bleibt durchsuchbar
                $mime === 'application/xml' && !preg_match('/^(\xEF\xBB\xBF)?\s*<\?xml/', substr($inhalt, 0, 1024)),
                in_array($mime, ['text/plain', 'text/csv', 'text/markdown'], true) || in_array($endung, ['txt', 'csv', 'md'], true) => self::klartext($inhalt),
                default => null,
            };
            if ($text === null) {
                return null;
            }
            $text = trim(str_replace("\0", '', $text));
            if ($text === '') {
                return null;
            }
            return strlen($text) > self::MAX_TEXT ? mb_strcut($text, 0, self::MAX_TEXT, 'UTF-8') : $text;
        } catch (Throwable) {
            return null;
        }
    }

    private static function klartext(string $inhalt): string
    {
        $inhalt = preg_replace('/^\xEF\xBB\xBF/', '', substr($inhalt, 0, self::MAX_TEXT + 4)) ?? '';
        return mb_check_encoding($inhalt, 'UTF-8') ? $inhalt : mb_convert_encoding($inhalt, 'UTF-8', 'Windows-1252');
    }

    private static function xmlText(string $xml): string
    {
        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function docx(string $inhalt): ?string
    {
        $dateien = self::zipLesen($inhalt, ['word/document.xml']);
        $xml = $dateien['word/document.xml'] ?? null;
        if ($xml === null) {
            return null;
        }
        $xml = preg_replace('#<w:instrText[^>]*>.*?</w:instrText>#s', '', $xml) ?? $xml;
        $xml = preg_replace(['#</w:p>#', '#<w:tab\s*/>#', '#<w:br\s*/>#'], ["\n", "\t", "\n"], $xml) ?? $xml;
        return self::xmlText($xml);
    }

    private static function odt(string $inhalt): ?string
    {
        $dateien = self::zipLesen($inhalt, ['content.xml']);
        $xml = $dateien['content.xml'] ?? null;
        if ($xml === null) {
            return null;
        }
        $xml = preg_replace(['#</text:(?:p|h)>#', '#<text:tab\s*/>#', '#<text:line-break\s*/>#', '#<text:s\b[^>]*/>#'], ["\n", "\t", "\n", ' '], $xml) ?? $xml;
        return self::xmlText($xml);
    }

    private static function xlsx(string $inhalt): ?string
    {
        $dateien = self::zipLesen($inhalt, null, '#^xl/(sharedStrings\.xml|worksheets/[^/]+\.xml)$#');
        if ($dateien === null || $dateien === []) {
            return null;
        }
        $strings = [];
        if (isset($dateien['xl/sharedStrings.xml'])) {
            preg_match_all('#<si\b[^>]*>(.*?)</si>#s', $dateien['xl/sharedStrings.xml'], $m);
            foreach ($m[1] as $si) {
                $strings[] = self::xmlText(preg_replace('#<rPh\b.*?</rPh>#s', '', $si) ?? $si);
            }
        }
        $zeilen = [];
        ksort($dateien);
        foreach ($dateien as $pfad => $xml) {
            if ($pfad === 'xl/sharedStrings.xml') {
                continue;
            }
            preg_match_all('#<row\b[^>]*>(.*?)</row>#s', $xml, $reihen);
            foreach ($reihen[1] as $reihe) {
                preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $reihe, $zellen, PREG_SET_ORDER);
                $felder = [];
                foreach ($zellen as $z) {
                    $inner = $z[2] ?? '';
                    if (str_contains($z[1], 't="s"') && preg_match('#<v>(\d+)</v>#', $inner, $v)) {
                        $felder[] = $strings[(int)$v[1]] ?? '';
                    } elseif (str_contains($z[1], 't="inlineStr"')) {
                        $felder[] = self::xmlText($inner);
                    } elseif (preg_match('#<v>(.*?)</v>#s', $inner, $v)) {
                        $felder[] = self::xmlText($v[1]);
                    }
                }
                if ($felder !== []) {
                    $zeilen[] = implode("\t", $felder);
                }
            }
        }
        if ($zeilen === [] && $strings !== []) {
            return implode("\n", $strings);
        }
        return implode("\n", $zeilen);
    }

    /**
     * Liest ausgewählte Einträge aus einem ZIP (Zentralverzeichnis, Methoden „gespeichert“ und „Deflate“). null bei
     * Verstößen gegen die Grenzen (zu viele Einträge, zu groß entpackt) oder kaputtem ZIP.
     * @param list<string>|null $namen genau diese Einträge; $muster alternativ ein regulärer Ausdruck
     * @return array<string,string>|null
     */
    public static function zipLesen(string $zip, ?array $namen, ?string $muster = null): ?array
    {
        $laenge = strlen($zip);
        $pos = strrpos(substr($zip, max(0, $laenge - 66000)), "PK\x05\x06");
        if ($pos === false) {
            return null;
        }
        $pos += max(0, $laenge - 66000);
        $ende = unpack('vplatte/vzdPlatte/veintraegeHier/veintraege/Vgroesse/Vstart', substr($zip, $pos + 4, 16));
        if ($ende === false || $ende['eintraege'] > self::MAX_EINTRAEGE || $ende['eintraege'] !== $ende['eintraegeHier']) {
            return null;
        }
        $p = $ende['start'];
        $gesamt = 0;
        $aus = [];
        for ($i = 0; $i < $ende['eintraege']; $i++) {
            if (substr($zip, $p, 4) !== "PK\x01\x02") {
                return null;
            }
            $h = unpack('vmethode/vzeit/vdatum/Vcrc/Vgepackt/Vgross/vnamenLaenge/vextraLaenge/vkommentarLaenge', substr($zip, $p + 10, 28));
            $name = substr($zip, $p + 46, $h['namenLaenge']);
            $lokal = unpack('V', substr($zip, $p + 42, 4))[1];
            $p += 46 + $h['namenLaenge'] + $h['extraLaenge'] + $h['kommentarLaenge'];
            $gesamt += $h['gross'];
            if ($gesamt > self::MAX_ENTPACKT) {
                return null;
            }
            if (!($namen !== null ? in_array($name, $namen, true) : ($muster !== null && preg_match($muster, $name) === 1))) {
                continue;
            }
            if (substr($zip, $lokal, 4) !== "PK\x03\x04") {
                return null;
            }
            $l = unpack('vnamenLaenge/vextraLaenge', substr($zip, $lokal + 26, 4));
            $daten = substr($zip, $lokal + 30 + $l['namenLaenge'] + $l['extraLaenge'], $h['gepackt']);
            $roh = match ($h['methode']) {
                0 => $daten,
                8 => @gzinflate($daten, $h['gross'] + 1),
                default => false,
            };
            if (!is_string($roh) || strlen($roh) > $h['gross']) {
                return null;
            }
            $aus[$name] = $roh;
        }
        return $aus;
    }
}
