<?php
declare(strict_types=1);

/**
 * Liest aus einer TrueType-Datei, was ein PDF zum Einbetten braucht: die Zeichenbreiten für WinAnsi (32–255) und die
 * Angaben des FontDescriptor. Alle Maße in 1/1000 em.
 */
final class TrueType
{
    /**
     * @return array{daten:string, breiten:list<int>, kasten:list<int>, oberlaenge:int, unterlaenge:int, versalhoehe:int, neigung:float}
     * @throws RuntimeException Datei fehlt oder ist keine lesbare TrueType-Schrift.
     */
    public static function lesen(string $pfad): array
    {
        $d = is_file($pfad) ? (string)file_get_contents($pfad) : '';
        if (strlen($d) < 12 || substr($d, 0, 4) !== "\x00\x01\x00\x00") {
            throw new RuntimeException('Schriftdatei fehlt oder ist beschädigt: ' . basename($pfad));
        }
        $u = static fn(int $p): int => (ord($d[$p]) << 8) | ord($d[$p + 1]);
        $s = static fn(int $p): int => $u($p) >= 0x8000 ? $u($p) - 0x10000 : $u($p);
        $lang = static fn(int $p): int => ($u($p) << 16) | $u($p + 2);
        $t = [];
        for ($i = 0, $n = $u(4); $i < $n; $i++) {
            $t[substr($d, 12 + 16 * $i, 4)] = $lang(12 + 16 * $i + 8);
        }
        foreach (['head', 'hhea', 'hmtx', 'cmap', 'OS/2', 'post'] as $name) {
            if (!isset($t[$name])) {
                throw new RuntimeException('Schriftdatei ohne Tabelle ' . $name . ': ' . basename($pfad));
            }
        }
        $em = $u($t['head'] + 18);
        $mass = static fn(int $w): int => (int)round($w * 1000 / $em);

        // Zeichen → Glyphe aus der Unicode-Tabelle (Windows, Format 4)
        $sub = null;
        for ($i = 0, $n = $u($t['cmap'] + 2); $i < $n; $i++) {
            $e = $t['cmap'] + 4 + 8 * $i;
            if ($u($e) === 3 && $u($e + 2) === 1 && $u($t['cmap'] + $lang($e + 4)) === 4) {
                $sub = $t['cmap'] + $lang($e + 4);
            }
        }
        if ($sub === null) {
            throw new RuntimeException('Schriftdatei ohne Unicode-Zeichentabelle: ' . basename($pfad));
        }
        $segmente = intdiv($u($sub + 6), 2);
        $enden = $sub + 14;
        $starts = $enden + 2 * $segmente + 2;
        $deltas = $starts + 2 * $segmente;
        $versaetze = $deltas + 2 * $segmente;
        $glyphe = static function (int $code) use ($u, $segmente, $enden, $starts, $deltas, $versaetze): int {
            for ($i = 0; $i < $segmente; $i++) {
                if ($code <= $u($enden + 2 * $i)) {
                    $start = $u($starts + 2 * $i);
                    if ($code < $start) {
                        return 0;
                    }
                    $versatz = $u($versaetze + 2 * $i);
                    if ($versatz === 0) {
                        return ($code + $u($deltas + 2 * $i)) & 0xFFFF;
                    }
                    $g = $u($versaetze + 2 * $i + $versatz + 2 * ($code - $start));
                    return $g === 0 ? 0 : ($g + $u($deltas + 2 * $i)) & 0xFFFF;
                }
            }
            return 0;
        };
        $anzahl = $u($t['hhea'] + 34);
        $breiten = [];
        for ($byte = 32; $byte <= 255; $byte++) {
            $zeichen = @iconv('Windows-1252', 'UTF-8', chr($byte));
            $g = is_string($zeichen) && $zeichen !== '' ? $glyphe((int)mb_ord($zeichen, 'UTF-8')) : 0;
            $breiten[] = $mass($u($t['hmtx'] + 4 * min($g, $anzahl - 1)));
        }
        return [
            'daten' => $d,
            'breiten' => $breiten,
            'kasten' => [$mass($s($t['head'] + 36)), $mass($s($t['head'] + 38)), $mass($s($t['head'] + 40)), $mass($s($t['head'] + 42))],
            'oberlaenge' => $mass($s($t['hhea'] + 4)),
            'unterlaenge' => $mass($s($t['hhea'] + 6)),
            'versalhoehe' => $mass($u($t['OS/2']) >= 2 ? $s($t['OS/2'] + 88) : $s($t['hhea'] + 4)),
            'neigung' => $s($t['post'] + 4) + $u($t['post'] + 6) / 65536,
        ];
    }
}
