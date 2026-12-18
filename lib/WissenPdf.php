<?php
declare(strict_types=1);

/**
 * Einfacher Textauszug aus PDF-Dateien mit Textebene, ohne Bibliothek. Liest Objekte (auch aus Objektströmen), entpackt
 * Flate-Ströme, wertet die Textoperatoren (Tj, TJ, ', ", Td, TD, T*, Tm) der Seiteninhalte aus und übersetzt Zeichencodes
 * über die ToUnicode-Tabelle der Schrift, sonst als Windows-1252. Scans (nur Bilder) und verschlüsselte PDFs ergeben null.
 * Nicht ausgewertet: Verschlüsselung, Schriften ohne ToUnicode mit eigener Kodierung, Spalten- und Leserichtung.
 */
final class WissenPdf
{
    /** @var array<int, array{dict:string, strom:?string}> */
    private array $objekte = [];
    /** @var array<int, ?array{laenge:int, karte:array<string,string>}> */
    private array $cmaps = [];
    private int $entpackt = 0;
    /** Zwischen den Seiten: Leerzeile, mit $seitenmarken ein Seitenvorschub (\f), an dem sich Seiten zählen lassen. */
    private string $seitenTrenner = "\n\n";

    private function __construct(private float $ende)
    {
    }

    public static function text(string $pdf, float $ende, bool $seitenmarken = false): ?string
    {
        if (!str_contains(substr($pdf, 0, 1024), '%PDF')) {
            return null;
        }
        $p = new self($ende);
        $p->seitenTrenner = $seitenmarken ? "\f" : "\n\n";
        $p->lesen($pdf);
        if ($p->objekte === [] || preg_match('#/Encrypt\b#', substr($pdf, -4096)) === 1) {
            return null;
        }
        $text = trim($p->auslesen());
        // Mindestens ein paar Buchstaben und überwiegend lesbare Zeichen, sonst war es kein brauchbarer Text
        $buchstaben = preg_match_all('/\p{L}/u', $text);
        if ($buchstaben < 3 || $buchstaben / max(1, mb_strlen($text)) < 0.3) {
            return null;
        }
        return $text;
    }

    // ---------------------------------------------------------------- Objekte

    private function lesen(string $pdf): void
    {
        if (preg_match_all('/(?<![0-9])(\d+)\s+\d+\s+obj\b(.*?)endobj/s', $pdf, $m, PREG_SET_ORDER) === false) {
            return;
        }
        foreach ($m as [, $nr, $rumpf]) {
            if (count($this->objekte) > 50000) {
                break;
            }
            $s = strpos($rumpf, 'stream');
            if ($s === false) {
                $this->objekte[(int)$nr] = ['dict' => $rumpf, 'strom' => null];
                continue;
            }
            $dict = substr($rumpf, 0, $s);
            $start = $s + 6;
            if (substr($rumpf, $start, 2) === "\r\n") {
                $start += 2;
            } elseif (($rumpf[$start] ?? '') === "\n" || ($rumpf[$start] ?? '') === "\r") {
                $start++;
            }
            $stop = strrpos($rumpf, 'endstream');
            $this->objekte[(int)$nr] = ['dict' => $dict, 'strom' => substr($rumpf, $start, ($stop === false ? strlen($rumpf) : $stop) - $start)];
        }
        // Objektströme auspacken
        foreach ($this->objekte as $nr => $o) {
            if ($o['strom'] !== null && preg_match('#/Type\s*/ObjStm#', $o['dict']) && preg_match('#/First\s+(\d+)#', $o['dict'], $f)
                && preg_match('#/N\s+(\d+)#', $o['dict'], $n)) {
                $daten = $this->entpacken($o);
                if ($daten === null) {
                    continue;
                }
                $kopf = preg_split('/\s+/', trim(substr($daten, 0, (int)$f[1])), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $anzahl = min((int)$n[1], intdiv(count($kopf), 2), 20000);
                for ($i = 0; $i < $anzahl; $i++) {
                    $von = (int)$f[1] + (int)$kopf[2 * $i + 1];
                    $bis = $i + 1 < $anzahl ? (int)$f[1] + (int)$kopf[2 * $i + 3] : strlen($daten);
                    $this->objekte[(int)$kopf[2 * $i]] ??= ['dict' => substr($daten, $von, max(0, $bis - $von)), 'strom' => null];
                }
            }
        }
    }

    /** Entpackter Inhalt eines Stroms (nur ohne oder mit Flate), sonst null. */
    private function entpacken(array $objekt): ?string
    {
        $daten = $objekt['strom'];
        if ($daten === null) {
            return null;
        }
        if (preg_match('#/Filter\s*(\[[^\]]*\]|/\w+)#', $objekt['dict'], $f)) {
            $filter = preg_replace('/[\s\[\]]/', '', $f[1]);
            if ($filter !== '/FlateDecode' && $filter !== '/Fl') {
                return null;
            }
            $rest = max(0, WissenText::MAX_ENTPACKT - $this->entpackt);
            $roh = @gzuncompress($daten, $rest + 1);
            if ($roh === false) {
                $roh = @gzinflate(substr($daten, 2), $rest + 1);
            }
            if (!is_string($roh) || strlen($roh) > $rest) {
                return null;
            }
            $this->entpackt += strlen($roh);
            return $roh;
        }
        return $daten;
    }

    private function dict(int $nr): string
    {
        return $this->objekte[$nr]['dict'] ?? '';
    }

    // ---------------------------------------------------------------- Seiten und Schriften

    private function auslesen(): string
    {
        $seiten = [];
        foreach ($this->objekte as $nr => $o) {
            if (preg_match('#/Type\s*/Page\b(?!s)#', $o['dict'])) {
                $seiten[$nr] = $o['dict'];
            }
        }
        ksort($seiten);
        $global = $this->schriftenIn(implode(' ', array_map(fn($o) => $o['dict'], $this->objekte)));
        $aus = [];
        if ($seiten === []) {
            foreach ($this->objekte as $nr => $o) {
                $inhalt = $this->entpacken($o);
                if ($inhalt !== null && preg_match('/\bBT\b/', $inhalt) && preg_match('/\bET\b/', $inhalt)) {
                    $aus[] = $this->inhalt($inhalt, $global);
                }
            }
            return implode("\n\n", $aus);
        }
        foreach ($seiten as $dict) {
            if (microtime(true) > $this->ende) {
                break;
            }
            $schriften = $global;
            if (preg_match('#/Resources\s*(\d+)\s+\d+\s+R#', $dict, $r)) {
                $schriften = $this->schriftenIn($this->dict((int)$r[1])) + $schriften;
            } elseif (($pos = strpos($dict, '/Resources')) !== false) {
                $schriften = $this->schriftenIn((string)self::klammer($dict, $pos)) + $schriften;
            }
            $inhalt = '';
            if (preg_match('#/Contents\s*(\[[^\]]*\]|\d+\s+\d+\s+R)#', $dict, $c)) {
                preg_match_all('/(\d+)\s+\d+\s+R/', $c[1], $refs);
                foreach ($refs[1] as $ref) {
                    $inhalt .= ($this->entpacken($this->objekte[(int)$ref] ?? ['dict' => '', 'strom' => null]) ?? '') . "\n";
                }
            }
            if ($inhalt !== '') {
                $aus[] = $this->inhalt($inhalt, $schriften);
            }
        }
        return implode($this->seitenTrenner, $aus);
    }

    /** Erste geschachtelte Wörterbuch-Klammer „<< … >>“ nach $pos. */
    private static function klammer(string $s, int $pos): ?string
    {
        $start = strpos($s, '<<', $pos);
        if ($start === false) {
            return null;
        }
        $tiefe = 0;
        for ($i = $start, $n = strlen($s); $i < $n - 1; $i++) {
            $zwei = substr($s, $i, 2);
            if ($zwei === '<<') {
                $tiefe++;
                $i++;
            } elseif ($zwei === '>>') {
                $tiefe--;
                $i++;
                if ($tiefe === 0) {
                    return substr($s, $start, $i - $start + 1);
                }
            }
        }
        return null;
    }

    /** @return array<string,int> Schriftname => Objektnummer aus allen „/Font << … >>“ im Text */
    private function schriftenIn(string $dict): array
    {
        $aus = [];
        $pos = 0;
        while (($pos = strpos($dict, '/Font', $pos)) !== false) {
            $pos += 5;
            $rest = ltrim(substr($dict, $pos, 40));
            if (preg_match('/^(\d+)\s+\d+\s+R/', $rest, $r)) {
                $fenster = $this->dict((int)$r[1]);
            } else {
                $fenster = self::klammer($dict, $pos) ?? '';
            }
            if (preg_match_all('#/([^\s/<>\[\]()]+)\s+(\d+)\s+\d+\s+R#', $fenster, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $aus[$x[1]] ??= (int)$x[2];
                }
            }
        }
        return $aus;
    }

    /** @return ?array{laenge:int, karte:array<string,string>} Zeichenzuordnung der Schrift (Objektnummer) oder null */
    private function cmap(int $schrift): ?array
    {
        if (array_key_exists($schrift, $this->cmaps)) {
            return $this->cmaps[$schrift];
        }
        $this->cmaps[$schrift] = null;
        if (!preg_match('#/ToUnicode\s+(\d+)\s+\d+\s+R#', $this->dict($schrift), $m)) {
            return null;
        }
        $daten = $this->entpacken($this->objekte[(int)$m[1]] ?? ['dict' => '', 'strom' => null]);
        if ($daten === null) {
            return null;
        }
        $karte = [];
        $laenge = 0;
        $hex = static fn(string $h): string => (string)mb_convert_encoding((string)hex2bin(strlen($h) % 2 ? '0' . $h : $h), 'UTF-8', 'UTF-16BE');
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $daten, $bloecke)) {
            foreach ($bloecke[1] as $b) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>/', $b, $paare, PREG_SET_ORDER);
                foreach ($paare as [, $von, $nach]) {
                    $karte[strtoupper($von)] = $hex($nach);
                    $laenge = max($laenge, intdiv(strlen($von), 2));
                }
            }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $daten, $bloecke)) {
            foreach ($bloecke[1] as $b) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]*>|\[[^\]]*\])/', $b, $reihen, PREG_SET_ORDER);
                foreach ($reihen as [, $von, $bis, $ziel]) {
                    $l = strlen($von);
                    $laenge = max($laenge, intdiv($l, 2));
                    $a = hexdec($von);
                    $z = min(hexdec($bis), $a + 65535);
                    if ($ziel[0] === '[') {
                        preg_match_all('/<([0-9A-Fa-f]*)>/', $ziel, $liste);
                        foreach ($liste[1] as $i => $h) {
                            if ($a + $i <= $z) {
                                $karte[strtoupper(str_pad(dechex($a + $i), $l, '0', STR_PAD_LEFT))] = $hex($h);
                            }
                        }
                    } else {
                        $basis = hexdec(trim($ziel, '<>'));
                        $stellen = strlen(trim($ziel, '<>'));
                        for ($c = $a; $c <= $z; $c++) {
                            $karte[strtoupper(str_pad(dechex($c), $l, '0', STR_PAD_LEFT))] = $hex(str_pad(dechex($basis + $c - $a), $stellen, '0', STR_PAD_LEFT));
                        }
                    }
                }
            }
        }
        if (preg_match('/begincodespacerange\s*<([0-9A-Fa-f]+)>/', $daten, $cs)) {
            $laenge = intdiv(strlen($cs[1]), 2);
        }
        return $this->cmaps[$schrift] = $karte === [] ? null : ['laenge' => max(1, $laenge), 'karte' => $karte];
    }

    // ---------------------------------------------------------------- Seiteninhalt

    /** @param array<string,int> $schriften */
    private function inhalt(string $s, array $schriften): string
    {
        $aus = '';
        $stapel = [];
        $cmap = null;
        $n = strlen($s);
        $i = 0;
        $zaehler = 0;
        while ($i < $n) {
            if ((++$zaehler & 0xFFF) === 0 && microtime(true) > $this->ende) {
                break;
            }
            $c = $s[$i];
            if (ctype_space($c) || $c === "\0") {
                $i++;
            } elseif ($c === '%') {
                $i = strpos($s, "\n", $i) ?: $n;
            } elseif ($c === '(') {
                [$wert, $i] = self::literal($s, $i);
                $stapel[] = ['s', $wert];
            } elseif ($c === '<' && ($s[$i + 1] ?? '') !== '<') {
                $e = strpos($s, '>', $i);
                $h = preg_replace('/[^0-9A-Fa-f]/', '', substr($s, $i + 1, ($e === false ? $n : $e) - $i - 1)) ?? '';
                $stapel[] = ['s', (string)hex2bin(strlen($h) % 2 ? $h . '0' : $h)];
                $i = $e === false ? $n : $e + 1;
            } elseif ($c === '[') {
                $stapel[] = ['[', null];
                $i++;
            } elseif ($c === ']') {
                $feld = [];
                while ($stapel !== [] && ($x = array_pop($stapel))[0] !== '[') {
                    array_unshift($feld, $x);
                }
                $stapel[] = ['a', $feld];
                $i++;
            } elseif ($c === '/') {
                preg_match('#\G/([^\s/<>\[\]()]*)#', $s, $m, 0, $i);
                $stapel[] = ['n', $m[1]];
                $i += strlen($m[0]);
            } elseif ($c === '<' || $c === '>') {
                $i += ($s[$i + 1] ?? '') === $c ? 2 : 1;
            } elseif (preg_match('#\G[+-]?(?:\d+\.?\d*|\.\d+)#', $s, $m, 0, $i)) {
                $stapel[] = ['z', (float)$m[0]];
                $i += strlen($m[0]);
            } elseif (preg_match('#\G[^\s/<>\[\]()%]+#', $s, $m, 0, $i)) {
                $i += strlen($m[0]);
                $op = $m[0];
                $letzte = $stapel[count($stapel) - 1] ?? null;
                switch ($op) {
                    case 'Tf':
                        $name = $stapel[count($stapel) - 2] ?? null;
                        $cmap = $name !== null && $name[0] === 'n' && isset($schriften[$name[1]]) ? $this->cmap($schriften[$name[1]]) : null;
                        break;
                    case 'Tj':
                        $aus .= $letzte !== null && $letzte[0] === 's' ? $this->zeichen($letzte[1], $cmap) : '';
                        break;
                    case "'":
                    case '"':
                        $aus .= "\n" . ($letzte !== null && $letzte[0] === 's' ? $this->zeichen($letzte[1], $cmap) : '');
                        break;
                    case 'TJ':
                        foreach ($letzte !== null && $letzte[0] === 'a' ? $letzte[1] : [] as $e) {
                            if ($e[0] === 's') {
                                $aus .= $this->zeichen($e[1], $cmap);
                            } elseif ($e[0] === 'z' && $e[1] < -200 && !str_ends_with($aus, ' ')) {
                                $aus .= ' ';
                            }
                        }
                        break;
                    case 'Td':
                    case 'TD':
                        $ty = $stapel[count($stapel) - 1] ?? null;
                        $aus .= $ty !== null && $ty[0] === 'z' && abs($ty[1]) > 0.01 ? "\n" : ' ';
                        break;
                    case 'T*':
                        $aus .= "\n";
                        break;
                    case 'Tm':
                        $aus .= count($stapel) >= 2 && ($stapel[count($stapel) - 1][1] ?? 0) !== ($this->letztesY ?? null) ? "\n" : ' ';
                        $this->letztesY = $stapel[count($stapel) - 1][1] ?? null;
                        break;
                    case 'ET':
                        $aus .= "\n";
                        break;
                }
                $stapel = [];
            } else {
                $i++;
            }
            if (count($stapel) > 5000) {
                $stapel = [];
            }
        }
        return preg_replace(['/[ \t]+\n/', '/\n{3,}/', '/ {2,}/'], ["\n", "\n\n", ' '], $aus) ?? $aus;
    }

    private mixed $letztesY = null;

    /** @param ?array{laenge:int, karte:array<string,string>} $cmap */
    private function zeichen(string $bytes, ?array $cmap): string
    {
        if ($cmap === null) {
            return mb_check_encoding($bytes, 'UTF-8') && preg_match('/[\x80-\xFF]/', $bytes) ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        $aus = '';
        $l = $cmap['laenge'];
        for ($k = 0; $k + $l <= strlen($bytes); $k += $l) {
            $aus .= $cmap['karte'][strtoupper(bin2hex(substr($bytes, $k, $l)))] ?? '';
        }
        return $aus;
    }

    /** @return array{0:string,1:int} Inhalt der Literal-Zeichenkette und Position dahinter */
    private static function literal(string $s, int $i): array
    {
        $n = strlen($s);
        $tiefe = 0;
        $aus = '';
        for ($i++, $tiefe = 1; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                $i++;
                $d = $s[$i] ?? '';
                if ($d >= '0' && $d <= '7') {
                    $o = $d;
                    for ($k = 0; $k < 2 && ($s[$i + 1] ?? '') >= '0' && ($s[$i + 1] ?? '') <= '7'; $k++) {
                        $o .= $s[++$i];
                    }
                    $aus .= chr(octdec($o) & 0xFF);
                } else {
                    $aus .= match ($d) {
                        'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0C", "\r" => (($s[$i + 1] ?? '') === "\n" ? (function () use (&$i) { $i++; return ''; })() : ''), "\n" => '', default => $d,
                    };
                }
            } elseif ($c === '(') {
                $tiefe++;
                $aus .= $c;
            } elseif ($c === ')') {
                if (--$tiefe === 0) {
                    return [$aus, $i + 1];
                }
                $aus .= $c;
            } else {
                $aus .= $c;
            }
        }
        return [$aus, $n];
    }
}
