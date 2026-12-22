<?php
declare(strict_types=1);

/** Leistungszeitraum einer Rechnung: aus dem früheren Freitext lesen und aus den Datumsfeldern schreiben. */
final class Leistungszeitraum
{
    private const MONATE = ['januar' => 1, 'februar' => 2, 'märz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7, 'august' => 8,
        'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12];

    /** „15.03.2026“, „01.03.2026 – 31.03.2026“ oder „März 2026“ → [von, bis|null]; alles andere → null. */
    public static function lesen(string $text): ?array
    {
        $text = trim($text);
        $tag = '(\d{1,2}\.\d{1,2}\.\d{4})';
        if (preg_match('/^' . $tag . '$/u', $text, $m)) {
            $von = self::datum($m[1]);
            return $von === null ? null : [$von, null];
        }
        if (preg_match('/^' . $tag . '\s*[-–]\s*' . $tag . '$/u', $text, $m)) {
            $von = self::datum($m[1]);
            $bis = self::datum($m[2]);
            return $von === null || $bis === null || $bis < $von ? null : [$von, $bis];
        }
        if (preg_match('/^(\p{L}+)\s+(\d{4})$/u', $text, $m) && isset(self::MONATE[mb_strtolower($m[1])])) {
            $von = sprintf('%04d-%02d-01', (int)$m[2], self::MONATE[mb_strtolower($m[1])]);
            return [$von, (new DateTimeImmutable($von))->format('Y-m-t')];
        }
        return null;
    }

    public static function text(?string $von, ?string $bis): string
    {
        if ($von === null || $von === '') {
            return '';
        }
        return datumDe($von) . ($bis === null || $bis === '' || $bis === $von ? '' : ' – ' . datumDe($bis));
    }

    private static function datum(string $deutsch): ?string
    {
        [$t, $m, $j] = array_map('intval', explode('.', $deutsch));
        return checkdate($m, $t, $j) ? sprintf('%04d-%02d-%02d', $j, $m, $t) : null;
    }
}
