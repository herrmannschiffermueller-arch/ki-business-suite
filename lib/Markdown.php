<?php
declare(strict_types=1);

/**
 * Markdown für die Artikel der Wissensdatenbank. Der Text wird zuerst vollständig maskiert (htmlspecialchars); erst danach
 * entstehen die erlaubten Elemente: Überschriften 1 bis 3, Absätze, fett, kursiv, Inline-Code, Codeblöcke, Listen, Zitate,
 * Tabellen, Trennlinien, Links (nur http, https und mailto), Bilder ausschließlich aus Anhängen der Fassung
 * (![Beschreibung](anhang:ID)) und Verweise auf andere Artikel ([[W-0012]]). Rohes HTML erscheint als Text.
 */
final class Markdown
{
    /** Platzhalter-Begrenzer für bereits erzeugtes HTML (kommen im Eingabetext nie vor, siehe html()). */
    private const P_AUF = "\x01";
    private const P_ZU = "\x02";

    /** @var list<string> */
    private array $teile = [];

    /**
     * @param list<int> $anhangIds erlaubte Anhang-IDs der Fassung (Bilder)
     * @param ?callable(int): ?array{url:string, titel:string} $artikelLink löst [[W-0012]] auf; null = nicht sichtbar, bleibt Text
     * @param ?callable(int): string $bildUrl Adresse eines Anhangs
     */
    public static function html(string $text, array $anhangIds = [], ?callable $artikelLink = null, ?callable $bildUrl = null): string
    {
        $m = new self();
        $text = str_replace([self::P_AUF, self::P_ZU, "\r\n", "\r"], ['', '', "\n", "\n"], $text);
        return $m->bloecke(explode("\n", $text), array_map('intval', $anhangIds), $artikelLink, $bildUrl);
    }

    /** Nummern der Artikel, auf die der Text per [[W-0012]] verweist (eindeutig, in der Reihenfolge des Auftretens). @return list<int> */
    public static function artikelVerweise(string $text): array
    {
        preg_match_all('/\[\[W-(\d{1,9})\]\]/', $text, $m);
        return array_values(array_unique(array_map('intval', $m[1])));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // ---------------------------------------------------------------- Blöcke

    private function bloecke(array $zeilen, array $ids, ?callable $link, ?callable $bild): string
    {
        $aus = [];
        $n = count($zeilen);
        $i = 0;
        $in = fn(string $t) => $this->inline($t, $ids, $link, $bild);
        while ($i < $n) {
            $z = $zeilen[$i];
            if (trim($z) === '') {
                $i++;
                continue;
            }
            if (preg_match('/^\s*```/', $z)) {
                $code = [];
                $i++;
                while ($i < $n && !preg_match('/^\s*```\s*$/', $zeilen[$i])) {
                    $code[] = $zeilen[$i++];
                }
                $i++; // schließende Zeile (fehlt sie, endet der Block am Textende)
                $aus[] = '<pre><code>' . self::e(implode("\n", $code)) . '</code></pre>';
                continue;
            }
            if (preg_match('/^(#{1,3})\s+(.+?)\s*#*\s*$/', $z, $m)) {
                $h = strlen($m[1]);
                $aus[] = "<h$h>" . $in($m[2]) . "</h$h>";
                $i++;
                continue;
            }
            if (preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $z)) {
                $aus[] = '<hr>';
                $i++;
                continue;
            }
            if (preg_match('/^\s*>/', $z)) {
                $zitat = [];
                while ($i < $n && preg_match('/^\s*>\s?(.*)$/', $zeilen[$i], $m)) {
                    $zitat[] = $m[1];
                    $i++;
                }
                $aus[] = '<blockquote><p>' . $in(implode("\n", $zitat)) . '</p></blockquote>';
                continue;
            }
            if (preg_match('/^\s*([-*]|\d{1,9}[.)])\s+/', $z)) {
                $geordnet = (bool)preg_match('/^\s*\d/', $z);
                $items = [];
                while ($i < $n && preg_match($geordnet ? '/^\s*\d{1,9}[.)]\s+(.*)$/' : '/^\s*[-*]\s+(.*)$/', $zeilen[$i], $m)) {
                    $items[] = '<li>' . $in($m[1]) . '</li>';
                    $i++;
                }
                $tag = $geordnet ? 'ol' : 'ul';
                $aus[] = "<$tag>" . implode('', $items) . "</$tag>";
                continue;
            }
            if ($i + 1 < $n && str_contains($z, '|') && self::istTabellenTrenner($zeilen[$i + 1])) {
                $kopf = self::zellen($z);
                $i += 2;
                $html = '<table><thead><tr>' . implode('', array_map(fn($c) => '<th>' . $in($c) . '</th>', $kopf)) . '</tr></thead><tbody>';
                while ($i < $n && trim($zeilen[$i]) !== '' && str_contains($zeilen[$i], '|')) {
                    $html .= '<tr>' . implode('', array_map(fn($c) => '<td>' . $in($c) . '</td>', self::zellen($zeilen[$i]))) . '</tr>';
                    $i++;
                }
                $aus[] = $html . '</tbody></table>';
                continue;
            }
            // Absatz: bis zur Leerzeile oder zum nächsten Block
            $absatz = [];
            while ($i < $n && trim($zeilen[$i]) !== '' && !($absatz !== [] && self::beginntBlock($zeilen[$i], $zeilen[$i + 1] ?? null))) {
                $absatz[] = $zeilen[$i++];
            }
            $aus[] = '<p>' . $in(implode("\n", $absatz)) . '</p>';
        }
        return implode("\n", $aus);
    }

    private static function beginntBlock(string $z, ?string $naechste): bool
    {
        return (bool)preg_match('/^\s*```/', $z) || (bool)preg_match('/^#{1,3}\s+\S/', $z) || (bool)preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $z)
            || (bool)preg_match('/^\s*>/', $z) || (bool)preg_match('/^\s*([-*]|\d{1,9}[.)])\s+/', $z)
            || ($naechste !== null && str_contains($z, '|') && self::istTabellenTrenner($naechste));
    }

    private static function istTabellenTrenner(string $z): bool
    {
        return (bool)preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$/', $z);
    }

    /** @return list<string> */
    private static function zellen(string $z): array
    {
        $z = trim($z);
        $z = preg_replace('/^\|/', '', $z) ?? $z;
        $z = preg_replace('/\|$/', '', $z) ?? $z;
        return array_map('trim', explode('|', $z));
    }

    // ---------------------------------------------------------------- Inline

    /** Bereits erzeugtes HTML wird als Platzhalter geparkt, damit spätere Muster es nicht verändern. */
    private function parken(string $html): string
    {
        $this->teile[] = $html;
        return self::P_AUF . (count($this->teile) - 1) . self::P_ZU;
    }

    private function inline(string $text, array $ids, ?callable $link, ?callable $bild): string
    {
        $t = self::e($text);
        // Code zuerst: sein Inhalt wird nicht weiter ausgewertet
        $t = preg_replace_callback('/`([^`\n]+)`/', fn($m) => $this->parken('<code>' . $m[1] . '</code>'), $t) ?? $t;
        // Bilder nur aus erlaubten Anhängen
        $t = preg_replace_callback('/!\[([^\]\n]*)\]\(anhang:(\d{1,9})\)/', function ($m) use ($ids, $bild) {
            $id = (int)$m[2];
            if ($bild === null || !in_array($id, $ids, true)) {
                return $m[0];
            }
            return $this->parken('<img src="' . self::e((string)$bild($id)) . '" alt="' . $m[1] . '" loading="lazy">');
        }, $t) ?? $t;
        // Links: nur http, https und mailto (die Adresse ist bereits maskiert, Anführungszeichen können nicht ausbrechen)
        $t = preg_replace_callback('~\[([^\]\n]+)\]\(((?:https?://|mailto:)[^)\s]+)\)~i', fn($m) => $this->parken('<a href="' . $m[2] . '" rel="noopener noreferrer">' . $m[1] . '</a>'), $t) ?? $t;
        // Verweise auf Artikel
        $t = preg_replace_callback('/\[\[W-(\d{1,9})\]\]/', function ($m) use ($link) {
            $ziel = $link !== null ? $link((int)$m[1]) : null;
            if (!is_array($ziel) || !isset($ziel['url'], $ziel['titel'])) {
                return $m[0];
            }
            return $this->parken('<a href="' . self::e((string)$ziel['url']) . '">' . self::e((string)$ziel['titel']) . '</a>');
        }, $t) ?? $t;
        $t = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $t) ?? $t;
        $t = preg_replace('/(?<![*\w])\*([^*\s][^*\n]*?)\*(?!\*)/', '<em>$1</em>', $t) ?? $t;
        // Platzhalter zurücksetzen (Links können Code enthalten, daher wiederholt)
        for ($runde = 0; $runde < 3 && str_contains($t, self::P_AUF); $runde++) {
            $t = preg_replace_callback('/' . self::P_AUF . '(\d+)' . self::P_ZU . '/', fn($m) => $this->teile[(int)$m[1]] ?? '', $t) ?? $t;
        }
        return $t;
    }
}
