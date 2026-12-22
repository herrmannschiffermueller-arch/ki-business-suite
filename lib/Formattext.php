<?php
declare(strict_types=1);

/**
 * Formatierter Text für E-Mails und Geschäftsbriefe (Editor mit Formatierleiste). Gespeichert wird ein kleiner, bereinigter
 * HTML-Ausschnitt: <p>, <h2> (Überschrift), <blockquote> (Zitat), <br>, <strong>, <em> und align="center|right" an den
 * Blöcken – sonst nichts. Alles andere, was ein Browser beim Bearbeiten oder Einfügen erzeugt (div, span, style, Skripte,
 * Links …), wird auf diese Auswahl zurückgeführt oder entfernt. Texte ohne diese Blöcke am Anfang gelten als einfacher
 * Text (frühere Briefe, KI-Entwürfe, Mails anderer Bausteine) und werden wie bisher behandelt.
 *
 * Ein Block ist ['art' => 'p'|'h2'|'zitat', 'a' => 'l'|'m'|'r', 'runs' => list<['t' => string, 'b' => bool, 'i' => bool] | ['br' => true]>].
 */
final class Formattext
{
    /** Obergrenze der Eingabe, die überhaupt gelesen wird (Schutz vor sehr großen Texten). */
    public const MAX_EINGABE = 200000;

    private const BLOCK = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'ul', 'ol', 'li', 'pre', 'section', 'article', 'table', 'tbody', 'tr', 'td', 'th'];
    private const BEHAELTER = ['div', 'ul', 'ol', 'li', 'section', 'article', 'table', 'tbody', 'tr', 'td', 'th'];
    private const VERWORFEN = ['script', 'style', 'head', 'title', 'template', 'noscript', 'iframe', 'object', 'embed'];

    /** Ist das ein formatierter Text (fängt mit einem unserer Blöcke an)? */
    public static function istFormat(string $text): bool
    {
        return (bool)preg_match('/^\s*<(p|h2|blockquote)(\s[^>]*)?>/i', $text);
    }

    /** Bereinigte Fassung zum Speichern: formatierter Text auf die erlaubten Blöcke gebracht, einfacher Text bleibt unverändert. */
    public static function bereinigen(string $text): string
    {
        return self::istFormat($text) ? self::bloeckeZuHtml(self::bloecke($text)) : $text;
    }

    /** Für den Editor: formatierter Text bereinigt, einfacher Text als Absätze (Leerzeile = neuer Absatz, Zeilenumbruch = <br>). */
    public static function fuerEditor(string $text): string
    {
        return self::bloeckeZuHtml(self::istFormat($text) ? self::bloecke($text) : self::bloeckeAusText($text));
    }

    /** Der reine Text: Absätze durch Leerzeilen getrennt. Einfacher Text kommt unverändert zurück. */
    public static function zuText(string $text): string
    {
        if (!self::istFormat($text)) {
            return $text;
        }
        return implode("\n\n", array_map([self::class, 'blockText'], self::bloecke($text)));
    }

    /** Zeichen des reinen Textes (für Grenzen und Prüfung „leer“). */
    public static function laenge(string $text): int
    {
        return mb_strlen(trim(self::zuText($text)));
    }

    public static function blockText(array $block): string
    {
        $s = '';
        foreach ($block['runs'] as $r) {
            $s .= isset($r['br']) ? "\n" : $r['t'];
        }
        return $s;
    }

    /**
     * Zerlegt formatierten Text in Blöcke (siehe Klassenkommentar). Einfacher Text wird nach Leerzeilen in Absätze zerlegt.
     * @return list<array{art:string, a:string, runs:list<array>}>
     */
    public static function bloecke(string $text): array
    {
        if (!self::istFormat($text)) {
            return self::bloeckeAusText($text);
        }
        $text = mb_substr($text, 0, self::MAX_EINGABE);
        $dom = new DOMDocument();
        $vorher = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><body>' . $text . '</body>', LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);
        $body = $dom->getElementsByTagName('body')->item(0);
        $bloecke = [];
        if ($body !== null) {
            $lose = null;
            self::sammeln($body, $bloecke, $lose, 'p', 'l');
            self::abschliessen($bloecke, $lose);
        }
        return $bloecke;
    }

    /** @return list<array{art:string, a:string, runs:list<array>}> */
    public static function bloeckeAusText(string $text): array
    {
        $bloecke = [];
        foreach (preg_split('/\n\s*\n/', str_replace(["\r\n", "\r"], "\n", $text)) ?: [] as $absatz) {
            $absatz = trim($absatz);
            if ($absatz === '') {
                continue;
            }
            $runs = [];
            foreach (explode("\n", $absatz) as $i => $zeile) {
                if ($i > 0) {
                    $runs[] = ['br' => true];
                }
                $zeile = trim($zeile);
                if ($zeile !== '') {
                    $runs[] = ['t' => $zeile, 'b' => false, 'i' => false];
                }
            }
            $bloecke[] = ['art' => 'p', 'a' => 'l', 'runs' => $runs];
        }
        return $bloecke;
    }

    /** @param list<array{art:string, a:string, runs:list<array>}> $bloecke */
    public static function bloeckeZuHtml(array $bloecke): string
    {
        $html = '';
        foreach ($bloecke as $b) {
            $tag = ['p' => 'p', 'h2' => 'h2', 'zitat' => 'blockquote'][$b['art']] ?? 'p';
            $html .= '<' . $tag . ($b['a'] === 'm' ? ' align="center"' : ($b['a'] === 'r' ? ' align="right"' : '')) . '>' . self::runsZuHtml($b['runs'], static fn(string $s): string => $s) . '</' . $tag . '>';
        }
        return $html;
    }

    /**
     * Die Blöcke als Mail-HTML mit Inline-Styles (Mailprogramme kennen keine Stylesheets).
     * @param array{p:string, h2:string, zitat:string} $stile Inhalt des style-Attributs je Art (ohne text-align)
     */
    public static function zuMailHtml(array $bloecke, array $stile): string
    {
        $html = '';
        foreach ($bloecke as $b) {
            $stil = ($stile[$b['art']] ?? $stile['p']) . ($b['a'] === 'm' ? 'text-align:center;' : ($b['a'] === 'r' ? 'text-align:right;' : ''));
            $inhalt = self::runsZuHtml($b['runs'], static fn(string $s): string => $s);
            $html .= $b['art'] === 'zitat' ? '<div style="' . $stil . '">' . $inhalt . '</div>' : '<p style="' . $stil . '">' . $inhalt . '</p>';
        }
        return $html;
    }

    /** @param list<array> $runs */
    private static function runsZuHtml(array $runs, callable $nachbearbeiten): string
    {
        $html = '';
        foreach ($runs as $r) {
            if (isset($r['br'])) {
                $html .= '<br>';
                continue;
            }
            $t = $nachbearbeiten(htmlspecialchars($r['t'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            if ($r['i']) {
                $t = '<em>' . $t . '</em>';
            }
            if ($r['b']) {
                $t = '<strong>' . $t . '</strong>';
            }
            $html .= $t;
        }
        return $html;
    }

    // ---------- Zerlegen ----------

    private static function istBlock(DOMNode $n): bool
    {
        return $n instanceof DOMElement && in_array(strtolower($n->tagName), self::BLOCK, true);
    }

    private static function hatBlockKind(DOMNode $n): bool
    {
        foreach ($n->childNodes as $k) {
            if (self::istBlock($k) || ($k instanceof DOMElement && self::hatBlockKind($k))) {
                return true;
            }
        }
        return false;
    }

    private static function ausrichtung(DOMElement $e, string $vererbt): string
    {
        $a = strtolower(trim($e->getAttribute('align')));
        if (preg_match('/text-align\s*:\s*(center|right|left|start|end|justify)/i', $e->getAttribute('style'), $m)) {
            $a = strtolower($m[1]);
        }
        return match ($a) {
            'center' => 'm',
            'right', 'end' => 'r',
            'left', 'start', 'justify' => 'l',
            default => $vererbt,
        };
    }

    private static function art(string $tag): string
    {
        return preg_match('/^h[1-6]$/', $tag) ? 'h2' : ($tag === 'blockquote' ? 'zitat' : 'p');
    }

    /**
     * @param list<array> $bloecke
     * @param ?array{art:string, a:string, runs:list<array>} $lose Inline-Inhalt, der noch zu keinem Block gehört
     */
    private static function sammeln(DOMNode $eltern, array &$bloecke, ?array &$lose, string $art, string $ausr): void
    {
        foreach ($eltern->childNodes as $k) {
            if ($k instanceof DOMElement && in_array(strtolower($k->tagName), self::VERWORFEN, true)) {
                continue;
            }
            if (!self::istBlock($k)) {
                $lose ??= ['art' => $art, 'a' => $ausr, 'runs' => []];
                self::inline($k, false, false, $lose['runs']);
                continue;
            }
            self::abschliessen($bloecke, $lose);
            $tag = strtolower($k->tagName);
            $a = self::ausrichtung($k, $ausr);
            if (in_array($tag, self::BEHAELTER, true) && self::hatBlockKind($k)) {
                self::sammeln($k, $bloecke, $lose, $art, $a);
                self::abschliessen($bloecke, $lose);
                continue;
            }
            $block = ['art' => self::art($tag), 'a' => $a, 'runs' => []];
            self::inline($k, false, false, $block['runs']);
            self::fertig($bloecke, $block);
        }
    }

    private static function abschliessen(array &$bloecke, ?array &$lose): void
    {
        if ($lose !== null) {
            self::fertig($bloecke, $lose);
            $lose = null;
        }
    }

    /** Räumt die Läufe eines Blocks auf und nimmt ihn auf, wenn Text darin steht. */
    private static function fertig(array &$bloecke, array $block): void
    {
        $runs = [];
        foreach ($block['runs'] as $r) {
            if (isset($r['br'])) {
                if ($runs !== [] && !isset($runs[count($runs) - 1]['br'])) {
                    $runs[] = $r;
                }
                continue;
            }
            $n = count($runs);
            if ($n > 0 && !isset($runs[$n - 1]['br']) && $runs[$n - 1]['b'] === $r['b'] && $runs[$n - 1]['i'] === $r['i']) {
                $runs[$n - 1]['t'] .= $r['t'];
            } elseif ($r['t'] !== '') {
                $runs[] = $r;
            }
        }
        // Leerzeichen am Rand, vor und nach Umbrüchen und doppelte Leerzeichen entfernen
        $vorher = null;
        foreach ($runs as $i => &$r) {
            if (isset($r['br'])) {
                if ($vorher !== null) {
                    $runs[$vorher]['t'] = rtrim($runs[$vorher]['t']);
                }
                $vorher = null;
                continue;
            }
            $r['t'] = (string)preg_replace('/ {2,}/', ' ', $r['t']);
            if ($vorher === null) {
                $r['t'] = ltrim($r['t']);
            } elseif (str_ends_with($runs[$vorher]['t'], ' ')) {
                $r['t'] = ltrim($r['t']);
            }
            $vorher = $i;
        }
        unset($r);
        if ($vorher !== null) {
            $runs[$vorher]['t'] = rtrim($runs[$vorher]['t']);
        }
        $runs = array_values(array_filter($runs, static fn(array $r): bool => isset($r['br']) || $r['t'] !== ''));
        while ($runs !== [] && isset($runs[count($runs) - 1]['br'])) {
            array_pop($runs);
        }
        while ($runs !== [] && isset($runs[0]['br'])) {
            array_shift($runs);
        }
        if ($runs === []) {
            return;
        }
        $block['runs'] = $runs;
        $bloecke[] = $block;
    }

    /** @param list<array> $runs */
    private static function inline(DOMNode $n, bool $fett, bool $kursiv, array &$runs): void
    {
        if ($n instanceof DOMText) {
            $t = (string)preg_replace('/[ \t\r\n\x{00A0}]+/u', ' ', $n->nodeValue ?? '');
            if ($t !== '') {
                $runs[] = ['t' => $t, 'b' => $fett, 'i' => $kursiv];
            }
            return;
        }
        if (!$n instanceof DOMElement) {
            return;
        }
        $tag = strtolower($n->tagName);
        if (in_array($tag, self::VERWORFEN, true)) {
            return;
        }
        if ($tag === 'br') {
            $runs[] = ['br' => true];
            return;
        }
        if (in_array($tag, ['strong', 'b'], true)) {
            $fett = true;
        } elseif (in_array($tag, ['em', 'i'], true)) {
            $kursiv = true;
        }
        $stil = strtolower($n->getAttribute('style'));
        if (preg_match('/font-weight\s*:\s*(bold|bolder|[6-9]00)/', $stil)) {
            $fett = true;
        }
        if (preg_match('/font-style\s*:\s*italic/', $stil)) {
            $kursiv = true;
        }
        $block = self::istBlock($n);
        if ($block && $runs !== [] && !isset($runs[count($runs) - 1]['br'])) {
            $runs[] = ['br' => true];
        }
        foreach ($n->childNodes as $k) {
            self::inline($k, $fett, $kursiv, $runs);
        }
        if ($block) {
            $runs[] = ['br' => true];
        }
    }
}
