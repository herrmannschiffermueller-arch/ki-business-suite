<?php
declare(strict_types=1);

/**
 * Sehr kleiner, abhängigkeitsfreier PDF-Generator für einfache Text-/Tabellen-
 * Reports (A4, Helvetica-Kernschrift, WinAnsiEncoding). Kein Composer nötig.
 *
 * Ursprünglich für den EÜR-Export gedacht -- kein Ersatz für eine vollwertige
 * PDF-Bibliothek. Für frei gestaltete Seiten (z. B. Rechnungen) gibt es
 * Text an beliebiger Position, Linien, JPEG-Bilder und einen einfachen
 * Zeilenumbruch (umbrechen()); Tabellenzellen brechen weiterhin nicht um.
 */
final class MinimalPdf
{
    /** A4 in PDF-Punkten (kurze und lange Seite). */
    private const A4_KURZ = 595.0;
    private const A4_LANG = 842.0;
    private const MARGIN_LEFT = 50.0;
    private const MARGIN_RIGHT = 50.0;
    private const MARGIN_TOP = 60.0;
    private const MARGIN_BOTTOM = 50.0;

    /**
     * Helvetica-Zeichenbreiten (in 1/1000 em, Normalschnitt) für rechtsbündige
     * Spalten und den Zeilenumbruch; unbekannte Zeichen zählen mit 556.
     */
    private const ZEICHENBREITEN = [
        '0' => 556, '1' => 556, '2' => 556, '3' => 556, '4' => 556,
        '5' => 556, '6' => 556, '7' => 556, '8' => 556, '9' => 556,
        ',' => 278, '.' => 278, ' ' => 278, '-' => 333, '€' => 556, '%' => 889,
        '!' => 278, '"' => 355, '#' => 556, '$' => 556, '&' => 667, "'" => 191, '(' => 333, ')' => 333,
        '*' => 389, '+' => 584, '/' => 278, ':' => 278, ';' => 278, '<' => 584, '=' => 584, '>' => 584,
        '?' => 556, '@' => 1015, '[' => 278, '\\' => 278, ']' => 278, '_' => 556, '|' => 260,
        'A' => 667, 'B' => 667, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778, 'H' => 722,
        'I' => 278, 'J' => 500, 'K' => 667, 'L' => 556, 'M' => 833, 'N' => 722, 'O' => 778, 'P' => 667,
        'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'W' => 944, 'X' => 667,
        'Y' => 667, 'Z' => 611,
        'a' => 556, 'b' => 556, 'c' => 500, 'd' => 556, 'e' => 556, 'f' => 278, 'g' => 556, 'h' => 556,
        'i' => 222, 'j' => 222, 'k' => 500, 'l' => 222, 'm' => 833, 'n' => 556, 'o' => 556, 'p' => 556,
        'q' => 556, 'r' => 333, 's' => 500, 't' => 278, 'u' => 556, 'v' => 500, 'w' => 722, 'x' => 500,
        'y' => 500, 'z' => 500,
        'Ä' => 667, 'Ö' => 778, 'Ü' => 722, 'ä' => 556, 'ö' => 556, 'ü' => 556, 'ß' => 611,
        '„' => 333, '“' => 333, '–' => 556, '—' => 1000, '·' => 278, '§' => 556,
    ];

    /** Zeichen, die in Helvetica-Bold breiter sind als im Normalschnitt. */
    private const BREITEN_FETT = [
        'A' => 722, 'B' => 722, 'J' => 556, 'K' => 722, 'L' => 611,
        'b' => 611, 'c' => 556, 'd' => 611, 'f' => 333, 'g' => 611, 'h' => 611, 'i' => 278, 'j' => 278, 'k' => 556, 'l' => 278,
        'm' => 889, 'n' => 611, 'o' => 611, 'p' => 611, 'q' => 611, 'r' => 389, 's' => 556, 't' => 333, 'u' => 611, 'v' => 556,
        'w' => 778, 'x' => 556, 'y' => 556, 'ö' => 611, 'ü' => 611, '!' => 333, '?' => 611, ':' => 333, ';' => 333,
    ];

    /** @var string[] */
    private array $pages = [];
    private float $y = 0.0;
    /** Index der Seite, auf die gerade geschrieben wird (siehe waehleSeite()). */
    private int $seite = 0;
    /** @var array<string, array{name:string,daten:string,breite:int,hoehe:int,farbraum:string}> JPEG-Bilder je Dateipfad */
    private array $bilder = [];

    private float $seitenBreite;
    private float $seitenHoehe;

    private bool $kursivGenutzt = false;

    /** Ordner mit den einzubettenden Schriften; null = Helvetica-Kernschrift ohne Einbettung. */
    private ?string $schriftOrdner = null;

    /** Liberation Sans hat dieselben Zeichenbreiten wie Helvetica: Umbruch und Ausrichtung bleiben gleich. */
    private const SCHRIFTDATEIEN = ['F1' => 'Regular', 'F2' => 'Bold', 'F3' => 'Italic', 'F4' => 'BoldItalic'];

    public function __construct(bool $querformat = false)
    {
        [$this->seitenBreite, $this->seitenHoehe] = $querformat ? [self::A4_LANG, self::A4_KURZ] : [self::A4_KURZ, self::A4_LANG];
    }

    /** Bettet die Schriften ins PDF ein (Briefdienste verlangen das). Ohne den Aufruf ändert sich nichts. */
    public function schriftenEinbetten(string $ordner): void
    {
        $this->schriftOrdner = $ordner;
    }

    /**
     * Zeichnet bis beschneidenEnde() nur innerhalb des ersten Rechtecks und außerhalb der weiteren.
     * @param list<array{0:float,1:float,2:float,3:float}> $rechtecke je x, y (linke untere Ecke), Breite, Höhe
     */
    public function beschneidenBeginn(array $rechtecke): void
    {
        if (empty($this->pages)) {
            $this->addPage();
        }
        $pfad = '';
        foreach ($rechtecke as $r) {
            $pfad .= implode(' ', array_map(static fn(float $w): string => number_format($w, 3, '.', ''), $r)) . ' re ';
        }
        $this->pages[$this->seite] .= 'q ' . $pfad . "W* n\n";
    }

    public function beschneidenEnde(): void
    {
        $this->pages[$this->seite] .= "Q\n";
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->seite = array_key_last($this->pages);
        $this->y = $this->seitenHoehe - self::MARGIN_TOP;
    }

    public function seitenAnzahl(): int
    {
        return count($this->pages);
    }

    /** Schreibt ab jetzt auf eine bereits angelegte Seite (0-basiert), z. B. für Fußzeilen. */
    public function waehleSeite(int $index): void
    {
        if (!isset($this->pages[$index])) {
            throw new OutOfRangeException('Seite ' . $index . ' gibt es nicht.');
        }
        $this->seite = $index;
    }

    /** Aktuelle Schreibhöhe in PDF-Punkten (0 = unterer Seitenrand). */
    public function y(): float
    {
        return $this->y;
    }

    public function setzeY(float $y): void
    {
        $this->y = $y;
    }

    /** Text an fester Position (x/y = linke Grundlinie in PDF-Punkten), ohne die Schreibhöhe zu ändern. */
    public function text(string $text, float $x, float $y, float $groesse = 10.0, bool $fett = false): void
    {
        if (empty($this->pages)) {
            $this->addPage();
        }
        $this->schreibeText($text, $x, $y, $groesse, $fett);
    }

    /** Breite eines Textes in PDF-Punkten (Helvetica, Normalschnitt). */
    public function breite(string $text, float $groesse = 10.0): float
    {
        return $this->textbreite($text, $groesse);
    }

    /** Breite eines fett gesetzten Textes in PDF-Punkten (Helvetica-Bold). */
    public function breiteFett(string $text, float $groesse = 10.0): float
    {
        $einheiten = 0;
        foreach (mb_str_split($text) as $zeichen) {
            $einheiten += self::BREITEN_FETT[$zeichen] ?? self::ZEICHENBREITEN[$zeichen] ?? 556;
        }
        return $einheiten * $groesse / 1000;
    }

    /** Text mit Schnitt (fett, kursiv) an fester Position. Die Schrägschnitte haben dieselben Breiten wie die geraden. */
    public function textStil(string $text, float $x, float $y, float $groesse, bool $fett, bool $kursiv): void
    {
        if (empty($this->pages)) {
            $this->addPage();
        }
        $this->schreibeText($text, $x, $y, $groesse, $fett, $kursiv);
    }

    /** Breite eines Textes im gewählten Schnitt. */
    public function breiteStil(string $text, float $groesse, bool $fett): float
    {
        return $fett ? $this->breiteFett($text, $groesse) : $this->textbreite($text, $groesse);
    }

    /**
     * Bricht Läufe (['t','b','i'] oder ['br'=>true]) in Zeilen um; jede Zeile ist eine Liste von Stücken ['t','b','i'].
     * @param list<array> $runs
     * @return list<list<array{t:string,b:bool,i:bool}>>
     */
    public function umbrechenLaeufe(array $runs, float $breite, float $groesse, bool $grundFett = false): array
    {
        $zeilen = [];
        $zeile = [];
        $w = 0.0;
        $schluss = static function (array &$zeile) {
            while ($zeile !== [] && trim($zeile[count($zeile) - 1]['t']) === '') {
                array_pop($zeile);
            }
            if ($zeile !== []) {
                $zeile[count($zeile) - 1]['t'] = rtrim($zeile[count($zeile) - 1]['t']);
            }
        };
        $anfuegen = static function (array &$zeile, string $t, bool $b, bool $i) {
            $n = count($zeile);
            if ($n > 0 && $zeile[$n - 1]['b'] === $b && $zeile[$n - 1]['i'] === $i) {
                $zeile[$n - 1]['t'] .= $t;
            } else {
                $zeile[] = ['t' => $t, 'b' => $b, 'i' => $i];
            }
        };
        foreach ($runs as $r) {
            if (isset($r['br'])) {
                $schluss($zeile);
                $zeilen[] = $zeile;
                $zeile = [];
                $w = 0.0;
                continue;
            }
            $fett = $grundFett || $r['b'];
            foreach (preg_split('/( +)/', (string)$r['t'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $teil) {
                $tw = $this->breiteStil($teil, $groesse, $fett);
                if (trim($teil) === '') {
                    if ($zeile !== []) {
                        $anfuegen($zeile, $teil, $fett, $r['i']);
                        $w += $tw;
                    }
                    continue;
                }
                if ($w + $tw > $breite && $zeile !== []) {
                    $schluss($zeile);
                    $zeilen[] = $zeile;
                    $zeile = [];
                    $w = 0.0;
                }
                while ($tw > $breite && mb_strlen($teil) > 1) {
                    $stueck = '';
                    foreach (mb_str_split($teil) as $zeichen) {
                        if ($stueck !== '' && $this->breiteStil($stueck . $zeichen, $groesse, $fett) > $breite) {
                            break;
                        }
                        $stueck .= $zeichen;
                    }
                    $anfuegen($zeile, $stueck, $fett, $r['i']);
                    $zeilen[] = $zeile;
                    $zeile = [];
                    $teil = mb_substr($teil, mb_strlen($stueck));
                    $tw = $this->breiteStil($teil, $groesse, $fett);
                }
                $anfuegen($zeile, $teil, $fett, $r['i']);
                $w += $tw;
            }
        }
        $schluss($zeile);
        $zeilen[] = $zeile;
        return $zeilen;
    }

    /**
     * Eine umgebrochene Zeile (Stücke) zeichnen. $ausr: 'l', 'm' (zentriert) oder 'r'; $links und $breite begrenzen die Spalte.
     * @param list<array{t:string,b:bool,i:bool}> $stuecke
     */
    public function zeichneStuecke(array $stuecke, float $links, float $breite, float $y, float $groesse, string $ausr = 'l'): void
    {
        $gesamt = 0.0;
        foreach ($stuecke as $s) {
            $gesamt += $this->breiteStil($s['t'], $groesse, $s['b']);
        }
        $x = $ausr === 'm' ? $links + ($breite - $gesamt) / 2 : ($ausr === 'r' ? $links + $breite - $gesamt : $links);
        foreach ($stuecke as $s) {
            $this->textStil($s['t'], $x, $y, $groesse, $s['b'], $s['i']);
            $x += $this->breiteStil($s['t'], $groesse, $s['b']);
        }
    }

    /** Text rechtsbündig mit der rechten Kante bei $xRechts. */
    public function textRechts(string $text, float $xRechts, float $y, float $groesse = 10.0, bool $fett = false): void
    {
        $this->text($text, $xRechts - $this->textbreite($text, $groesse), $y, $groesse, $fett);
    }

    public function linie(float $x1, float $y1, float $x2, float $y2): void
    {
        if (empty($this->pages)) {
            $this->addPage();
        }
        $this->zeichneLinie($x1, $y1, $x2, $y2);
    }

    /**
     * Gefüllte graue Fläche (x/y = linke untere Ecke) unter allem, was schon auf der
     * aktuellen Seite steht; $grau von 0 (schwarz) bis 1 (weiß).
     */
    public function hintergrund(float $x, float $y, float $breite, float $hoehe, float $grau = 0.95): void
    {
        if (empty($this->pages)) {
            $this->addPage();
        }
        $f = static fn(float $wert): string => number_format($wert, 2, '.', '');
        $this->pages[$this->seite] = 'q ' . $f($grau) . ' g ' . $f($x) . ' ' . $f($y) . ' ' . $f($breite) . ' ' . $f($hoehe) . " re f Q
"
            . $this->pages[$this->seite];
    }

    /**
     * Zeichnet ein JPEG-Bild; x/y ist die linke untere Ecke in PDF-Punkten.
     * Jede Datei wird nur einmal eingebettet, auch wenn sie mehrfach vorkommt.
     */
    public function bild(string $jpegPfad, float $x, float $y, float $breite, float $hoehe): void
    {
        if (!isset($this->bilder[$jpegPfad])) {
            $info = @getimagesize($jpegPfad);
            if ($info !== false && $info[2] === IMAGETYPE_PNG) {
                $this->bilder[$jpegPfad] = ['name' => 'Im' . (count($this->bilder) + 1)] + self::pngLesen((string)file_get_contents($jpegPfad));
            } else {
                if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
                    throw new InvalidArgumentException('Kein JPEG- oder PNG-Bild: ' . $jpegPfad);
                }
                $kanaele = $info['channels'] ?? 3;
                $this->bilder[$jpegPfad] = [
                    'name'     => 'Im' . (count($this->bilder) + 1),
                    'daten'    => (string) file_get_contents($jpegPfad),
                    'breite'   => $info[0],
                    'hoehe'    => $info[1],
                    'farbraum' => $kanaele === 1 ? '/DeviceGray' : ($kanaele === 4 ? '/DeviceCMYK' : '/DeviceRGB'),
                    'filter'   => '/DCTDecode',
                    'maske'    => null,
                ];
            }
        }
        if (empty($this->pages)) {
            $this->addPage();
        }
        $f = static fn(float $wert): string => number_format($wert, 2, '.', '');
        $this->pages[$this->seite] .= 'q ' . $f($breite) . ' 0 0 ' . $f($hoehe) . ' ' . $f($x) . ' ' . $f($y)
            . ' cm /' . $this->bilder[$jpegPfad]['name'] . " Do Q\n";
    }

    /**
     * Bricht einen Text an Wortgrenzen so um, dass jede Zeile höchstens $breite
     * Punkte breit ist. Vorhandene Zeilenumbrüche bleiben erhalten, zu lange
     * Einzelwörter werden hart getrennt.
     *
     * @return string[]
     */
    public function umbrechen(string $text, float $breite, float $groesse = 10.0): array
    {
        $zeilen = [];
        foreach (preg_split('/\R/u', $text) ?: [''] as $absatz) {
            $aktuell = '';
            foreach (preg_split('/\s+/u', trim($absatz), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $wort) {
                $kandidat = $aktuell === '' ? $wort : $aktuell . ' ' . $wort;
                if ($this->textbreite($kandidat, $groesse) <= $breite) {
                    $aktuell = $kandidat;
                    continue;
                }
                if ($aktuell !== '') {
                    $zeilen[] = $aktuell;
                }
                while ($this->textbreite($wort, $groesse) > $breite && mb_strlen($wort) > 1) {
                    $teil = '';
                    foreach (mb_str_split($wort) as $zeichen) {
                        if ($teil !== '' && $this->textbreite($teil . $zeichen, $groesse) > $breite) {
                            break;
                        }
                        $teil .= $zeichen;
                    }
                    $zeilen[] = $teil;
                    $wort = mb_substr($wort, mb_strlen($teil));
                }
                $aktuell = $wort;
            }
            $zeilen[] = $aktuell;
        }
        return $zeilen;
    }

    /**
     * Wie umbrechen(), trennt überlange E-Mail- und Internetadressen aber bevorzugt nach „@“, „/“, „-“ oder „www.“.
     * @return string[]
     */
    public function umbrechenAdresse(string $text, float $breite, float $groesse = 10.0): array
    {
        $zeilen = [];
        $aktuell = '';
        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $wort) {
            $teile = $this->textbreite($wort, $groesse) <= $breite ? [$wort]
                : (preg_split('~(?<=[@/-])(?!/)|(?<=www\.)~u', $wort, -1, PREG_SPLIT_NO_EMPTY) ?: [$wort]);
            foreach ($teile as $i => $teil) {
                $kandidat = $aktuell === '' ? $teil : $aktuell . ($i === 0 ? ' ' : '') . $teil;
                if ($this->textbreite($kandidat, $groesse) <= $breite) {
                    $aktuell = $kandidat;
                    continue;
                }
                if ($aktuell !== '') {
                    $zeilen[] = $aktuell;
                }
                $rest = $this->umbrechen($teil, $breite, $groesse);
                $aktuell = (string)array_pop($rest);
                array_push($zeilen, ...$rest);
            }
        }
        $zeilen[] = $aktuell;
        return $zeilen;
    }

    public function contentWidth(): float
    {
        return $this->seitenBreite - self::MARGIN_LEFT - self::MARGIN_RIGHT;
    }

    public function ensureSpace(float $benoetigterPlatz): void
    {
        if (empty($this->pages) || $this->y - $benoetigterPlatz < self::MARGIN_BOTTOM) {
            $this->addPage();
        }
    }

    public function heading(string $text, float $size = 16): void
    {
        $this->ensureSpace($size + 10);
        $this->schreibeText($text, self::MARGIN_LEFT, $this->y, $size, true);
        $this->y -= $size + 10;
    }

    public function moveDown(float $betrag): void
    {
        $this->y -= $betrag;
    }

    public function hr(): void
    {
        $this->ensureSpace(10);
        $this->zeichneLinie(self::MARGIN_LEFT, $this->y, $this->seitenBreite - self::MARGIN_RIGHT, $this->y);
        $this->y -= 10;
    }

    /**
     * Schreibt eine Tabellenzeile aus mehreren Spalten auf gleicher Hoehe.
     *
     * @param array<int, array{text:string,x:float,breite:float,align:string,groesse?:float,fett?:bool}> $zellen
     */
    public function zeile(array $zellen, float $zeilenhoehe = 16): void
    {
        $this->ensureSpace($zeilenhoehe);
        foreach ($zellen as $zelle) {
            $groesse = $zelle['groesse'] ?? 10.0;
            $fett = $zelle['fett'] ?? false;
            $text = $zelle['text'];
            $x = $zelle['x'];

            if ($zelle['align'] === 'right') {
                $x = $zelle['x'] + $zelle['breite'] - $this->textbreite($text, $groesse);
            }

            $this->schreibeText($text, $x, $this->y, $groesse, $fett);
        }
        $this->y -= $zeilenhoehe;
    }

    private function textbreite(string $text, float $groesse): float
    {
        $einheiten = 0;
        $laenge = mb_strlen($text, 'UTF-8');
        for ($i = 0; $i < $laenge; $i++) {
            $zeichen = mb_substr($text, $i, 1, 'UTF-8');
            $einheiten += self::ZEICHENBREITEN[$zeichen] ?? 556;
        }
        return $einheiten * $groesse / 1000;
    }

    private function schreibeText(string $text, float $x, float $y, float $groesse, bool $fett, bool $kursiv = false): void
    {
        $font = $fett ? ($kursiv ? '/F4' : '/F2') : ($kursiv ? '/F3' : '/F1');
        $this->kursivGenutzt = $this->kursivGenutzt || $kursiv;
        $kodiert = $this->kodiereFuerPdf($text);
        $x = number_format($x, 2, '.', '');
        $y = number_format($y, 2, '.', '');
        $this->pages[$this->seite] .= "BT {$font} {$groesse} Tf 1 0 0 1 {$x} {$y} Tm ({$kodiert}) Tj ET\n";
    }

    private function zeichneLinie(float $x1, float $y1, float $x2, float $y2): void
    {
        $x1 = number_format($x1, 2, '.', '');
        $y1 = number_format($y1, 2, '.', '');
        $x2 = number_format($x2, 2, '.', '');
        $y2 = number_format($y2, 2, '.', '');
        $this->pages[$this->seite] .= "0.7 w {$x1} {$y1} m {$x2} {$y2} l S\n";
    }

    /**
     * UTF-8 -> Windows-1252 (WinAnsiEncoding-kompatibel) + PDF-String-Escaping.
     * Helvetica-Kernschriften sind nicht UTF-8-fähig, daher dieser Schritt.
     */
    private function kodiereFuerPdf(string $utf8Text): string
    {
        $cp1252 = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $utf8Text);
        if ($cp1252 === false) {
            $cp1252 = $utf8Text;
        }
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $cp1252);
    }

    public function output(string $dateiname): void
    {
        $pdf = $this->alsString();

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $dateiname . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
    }

    /** Gefüllte Fläche in einer Farbe (#rrggbb); x/y = linke untere Ecke. */
    public function farbFlaeche(float $x, float $y, float $breite, float $hoehe, string $hex): void
    {
        if (empty($this->pages)) {
            $this->addPage();
        }
        $f = static fn(float $wert): string => number_format($wert, 3, '.', '');
        [$r, $g, $b] = self::rgb($hex);
        $this->pages[$this->seite] .= 'q ' . $f($r) . ' ' . $f($g) . ' ' . $f($b) . ' rg ' . $f($x) . ' ' . $f($y) . ' ' . $f($breite) . ' ' . $f($hoehe) . " re f Q\n";
    }

    /** Textfarbe für alle folgenden Texte (#rrggbb). */
    public function textFarbe(string $hex): void
    {
        if (empty($this->pages)) {
            $this->addPage();
        }
        [$r, $g, $b] = self::rgb($hex);
        $this->pages[$this->seite] .= sprintf("%.3F %.3F %.3F rg\n", $r, $g, $b);
    }

    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];
    }

    /**
     * Liest ein PNG (8 Bit, nicht interlaced; Graustufen, RGB, mit oder ohne Alphakanal, Palette) für die Einbettung.
     * Der Alphakanal wird als weiche Maske (SMask) mitgegeben.
     */
    private static function pngLesen(string $daten): array
    {
        if (substr($daten, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new InvalidArgumentException('Kein PNG.');
        }
        $pos = 8;
        $idat = '';
        $palette = '';
        $breite = $hoehe = $tiefe = $farbtyp = $interlace = 0;
        while ($pos < strlen($daten)) {
            $laenge = unpack('N', substr($daten, $pos, 4))[1];
            $typ = substr($daten, $pos + 4, 4);
            $inhalt = substr($daten, $pos + 8, $laenge);
            if ($typ === 'IHDR') {
                $k = unpack('Nbreite/Nhoehe/Ctiefe/Cfarbtyp/Ckomp/Cfilter/Cinterlace', $inhalt);
                [$breite, $hoehe, $tiefe, $farbtyp, $interlace] = [$k['breite'], $k['hoehe'], $k['tiefe'], $k['farbtyp'], $k['interlace']];
            } elseif ($typ === 'PLTE') {
                $palette = $inhalt;
            } elseif ($typ === 'IDAT') {
                $idat .= $inhalt;
            } elseif ($typ === 'IEND') {
                break;
            }
            $pos += 12 + $laenge;
        }
        if ($tiefe !== 8 || $interlace !== 0) {
            throw new InvalidArgumentException('Nur 8-Bit-PNG ohne Interlacing.');
        }
        $kanaele = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$farbtyp] ?? throw new InvalidArgumentException('PNG-Farbtyp nicht unterstützt.');
        $farbraum = match ($farbtyp) {
            0, 4 => '/DeviceGray',
            3 => '[/Indexed /DeviceRGB ' . (intdiv(strlen($palette), 3) - 1) . ' <' . bin2hex($palette) . '>]',
            default => '/DeviceRGB',
        };
        if ($farbtyp === 0 || $farbtyp === 2 || $farbtyp === 3) {
            // Ohne Alpha: PNG-Daten direkt mit Prädiktor einbetten.
            return ['daten' => $idat, 'breite' => $breite, 'hoehe' => $hoehe, 'farbraum' => $farbraum, 'maske' => null,
                'filter' => '/FlateDecode /DecodeParms << /Predictor 15 /Colors ' . $kanaele . ' /BitsPerComponent 8 /Columns ' . $breite . ' >>'];
        }
        // Mit Alpha: entpacken, Zeilenfilter auflösen, Farbe und Alpha trennen.
        $roh = gzuncompress($idat);
        if ($roh === false) {
            throw new InvalidArgumentException('PNG-Daten beschädigt.');
        }
        $zeile = $breite * $kanaele;
        $vorher = str_repeat("\0", $zeile);
        $farbe = $alpha = '';
        for ($y = 0; $y < $hoehe; $y++) {
            $filter = ord($roh[$y * ($zeile + 1)]);
            $akt = substr($roh, $y * ($zeile + 1) + 1, $zeile);
            $neu = '';
            for ($i = 0; $i < $zeile; $i++) {
                $a = $i >= $kanaele ? ord($neu[$i - $kanaele]) : 0;
                $b = ord($vorher[$i]);
                $c = $i >= $kanaele ? ord($vorher[$i - $kanaele]) : 0;
                $x = ord($akt[$i]);
                $wert = match ($filter) {
                    1 => $x + $a,
                    2 => $x + $b,
                    3 => $x + intdiv($a + $b, 2),
                    4 => $x + (function () use ($a, $b, $c) {
                        $p = $a + $b - $c;
                        $pa = abs($p - $a);
                        $pb = abs($p - $b);
                        $pc = abs($p - $c);
                        return ($pa <= $pb && $pa <= $pc) ? $a : ($pb <= $pc ? $b : $c);
                    })(),
                    default => $x,
                };
                $neu .= chr($wert & 0xFF);
            }
            $vorher = $neu;
            for ($i = 0; $i < $zeile; $i += $kanaele) {
                $farbe .= substr($neu, $i, $kanaele - 1);
                $alpha .= $neu[$i + $kanaele - 1];
            }
        }
        return ['daten' => gzcompress($farbe), 'breite' => $breite, 'hoehe' => $hoehe, 'farbraum' => $farbraum,
            'maske' => gzcompress($alpha), 'filter' => '/FlateDecode'];
    }

    /** Das fertige PDF als Zeichenkette, z. B. zum Speichern als Datei. */
    public function alsString(): string
    {
        if (empty($this->pages)) {
            $this->addPage();
        }

        $pageObjNums = [];
        $contentObjNums = [];
        // 1=Catalog, 2=Pages, 3=Helvetica, 4=Helvetica-Bold; nur mit Kursivtext auch 5=Helvetica-Oblique, 6=Helvetica-BoldOblique
        // (ohne bleibt die Ausgabe byte-gleich wie vor den Schrägschnitten)
        $nextObjNum = $this->kursivGenutzt ? 7 : 5;
        foreach ($this->pages as $i => $inhalt) {
            $pageObjNums[$i] = $nextObjNum++;
            $contentObjNums[$i] = $nextObjNum++;
        }
        $bildObjNums = [];
        $xObjects = '';
        foreach ($this->bilder as $pfad => $bild) {
            $bildObjNums[$pfad] = $nextObjNum++;
            $xObjects .= ' /' . $bild['name'] . ' ' . $bildObjNums[$pfad] . ' 0 R';
        }
        $ressourcen = '/Font << /F1 3 0 R /F2 4 0 R' . ($this->kursivGenutzt ? ' /F3 5 0 R /F4 6 0 R' : '') . ' >>' . ($xObjects !== '' ? ' /XObject <<' . $xObjects . ' >>' : '');

        $objects = [];
        $kids = implode(' ', array_map(static fn(int $n): string => "{$n} 0 R", $pageObjNums));
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . $kids . '] /Count ' . count($this->pages) . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        if ($this->kursivGenutzt) {
            $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';
            $objects[6] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-BoldOblique /Encoding /WinAnsiEncoding >>';
        }

        foreach ($this->pages as $i => $inhalt) {
            $pageNum = $pageObjNums[$i];
            $contentNum = $contentObjNums[$i];
            $objects[$pageNum] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $this->seitenBreite . ' ' . $this->seitenHoehe . ']'
                . ' /Resources << ' . $ressourcen . ' >> /Contents ' . $contentNum . ' 0 R >>';
            $objects[$contentNum] = '<< /Length ' . strlen($inhalt) . " >>\nstream\n{$inhalt}endstream";
        }
        foreach ($this->bilder as $pfad => $bild) {
            $maske = '';
            if ($bild['maske'] !== null) {
                $maskenNum = $nextObjNum++;
                $objects[$maskenNum] = '<< /Type /XObject /Subtype /Image /Width ' . $bild['breite'] . ' /Height ' . $bild['hoehe']
                    . ' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length ' . strlen($bild['maske'])
                    . " >>\nstream\n" . $bild['maske'] . "\nendstream";
                $maske = ' /SMask ' . $maskenNum . ' 0 R';
            }
            $objects[$bildObjNums[$pfad]] = '<< /Type /XObject /Subtype /Image /Width ' . $bild['breite']
                . ' /Height ' . $bild['hoehe'] . ' /ColorSpace ' . $bild['farbraum']
                . ' /BitsPerComponent 8 /Filter ' . $bild['filter'] . $maske . ' /Length ' . strlen($bild['daten'])
                . " >>\nstream\n" . $bild['daten'] . "\nendstream";
        }

        if ($this->schriftOrdner !== null) {
            $this->eingebetteteSchriften($objects, $pageObjNums, $ressourcen, $nextObjNum);
        }

        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefStart = strlen($pdf);
        $maxNum = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($maxNum + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($n = 1; $n <= $maxNum; $n++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$n] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . ($maxNum + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefStart}\n%%EOF";

        return $pdf;
    }

    /**
     * Ersetzt die Kernschriften durch eingebettete TrueType-Schriften (WinAnsi, vollständig, ohne Teilmenge).
     * Nur benutzte Schnitte kommen ins PDF.
     */
    private function eingebetteteSchriften(array &$objects, array $seiten, string $ressourcen, int &$nummer): void
    {
        $inhalte = implode('', $this->pages);
        $verweise = '';
        foreach (self::SCHRIFTDATEIEN as $kennung => $schnitt) {
            $objekt = 3 + (int)substr($kennung, 1) - 1;
            if (!str_contains($inhalte, '/' . $kennung . ' ')) {
                // Die Nummern 5 und 6 gehören ohne Kursivtext schon zur ersten Seite; sonst leer lassen (keine Lücke in der Querverweistabelle)
                if ($objekt < 5 || $this->kursivGenutzt) {
                    $objects[$objekt] = '<< >>';
                }
                continue;
            }
            $f = TrueType::lesen($this->schriftOrdner . '/LiberationSans-' . $schnitt . '.ttf');
            $name = 'LiberationSans-' . $schnitt;
            $beschreibung = $nummer++;
            $datei = $nummer++;
            $gepackt = gzcompress($f['daten'], 9);
            $objects[$objekt] = '<< /Type /Font /Subtype /TrueType /BaseFont /' . $name . ' /FirstChar 32 /LastChar 255 /Widths ['
                . implode(' ', $f['breiten']) . '] /FontDescriptor ' . $beschreibung . ' 0 R /Encoding /WinAnsiEncoding >>';
            $objects[$beschreibung] = '<< /Type /FontDescriptor /FontName /' . $name . ' /Flags ' . (str_contains($schnitt, 'Italic') ? 96 : 32)
                . ' /FontBBox [' . implode(' ', $f['kasten']) . '] /ItalicAngle ' . round($f['neigung'], 1) . ' /Ascent ' . $f['oberlaenge']
                . ' /Descent ' . $f['unterlaenge'] . ' /CapHeight ' . $f['versalhoehe'] . ' /StemV ' . (str_contains($schnitt, 'Bold') ? 120 : 80)
                . ' /FontFile2 ' . $datei . ' 0 R >>';
            $objects[$datei] = '<< /Length ' . strlen($gepackt) . ' /Length1 ' . strlen($f['daten']) . " /Filter /FlateDecode >>\nstream\n" . $gepackt . "\nendstream";
            $verweise .= ' /' . $kennung . ' ' . $objekt . ' 0 R';
        }
        $neu = preg_replace('~/Font << [^>]*>>~', '/Font <<' . $verweise . ' >>', $ressourcen, 1);
        foreach ($seiten as $n) {
            $objects[$n] = str_replace($ressourcen, (string)$neu, $objects[$n]);
        }
    }
}
