<?php
declare(strict_types=1);

/**
 * Kleine SVG-Diagramme ohne Bibliothek. Die Reihenfarben sind fest (geprüfte Palette, unabhängig vom
 * Organisationsthema, weil dunkle Markenfarben als Balken grau wirken): Einnahmen Blau, Ausgaben Orange.
 * Jede Grafik hat Legende, Hover-Hinweis je Monat (title) und eine Tabellenansicht.
 */
final class Diagramm
{
    public const FARBE_EIN = '#2a78d6';
    public const FARBE_AUS = '#eb6834';
    public const MONATE = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

    private static function rundesMaximum(int $wert): int
    {
        if ($wert <= 0) {
            return 100000;
        }
        $stelle = 10 ** (strlen((string)$wert) - 1);
        foreach ([1, 2, 2.5, 5, 10] as $f) {
            if ($f * $stelle >= $wert) {
                return (int)($f * $stelle);
            }
        }
        return 10 * $stelle;
    }

    private static function kurzEuro(int $cent): string
    {
        $euro = $cent / 100;
        if (abs($euro) >= 1000000) {
            return number_format($euro / 1000000, 1, ',', '.') . ' Mio.';
        }
        if (abs($euro) >= 100000) {
            return number_format($euro / 1000, 0, ',', '.') . ' Tsd.';
        }
        return number_format($euro, 0, ',', '.');
    }

    /** Gruppierte Monatsbalken Einnahmen/Ausgaben. $monate: [1..12 => ['einnahmen'=>Cent,'ausgaben'=>Cent]] */
    public static function monatsBalken(array $monate, string $titel = 'Einnahmen und Ausgaben je Monat (netto)', string $ein = 'Einnahmen', string $aus = 'Ausgaben'): string
    {
        $b = 720;
        $h = 230;
        $links = 52;
        $unten = 26;
        $oben = 10;
        $max = self::rundesMaximum(max(1, ...array_map(fn($m) => max($m['einnahmen'], $m['ausgaben']), $monate)));
        $plotH = $h - $unten - $oben;
        $spalte = ($b - $links) / 12;
        $balken = min(16, ($spalte - 14) / 2);
        $y = fn(int $c) => $oben + $plotH - max(0, $c) / $max * $plotH;

        $svg = '<svg viewBox="0 0 ' . $b . ' ' . $h . '" class="h-auto w-full" role="img" aria-label="' . e($titel) . '">';
        for ($i = 0; $i <= 4; $i++) {
            $wert = (int)($max * $i / 4);
            $yy = round($y($wert), 1);
            $svg .= '<line x1="' . $links . '" x2="' . $b . '" y1="' . $yy . '" y2="' . $yy . '" stroke="var(--kbs-linie)" stroke-width="1"' . ($i === 0 ? '' : ' stroke-dasharray="2 4"') . '/>';
            $svg .= '<text x="' . ($links - 8) . '" y="' . ($yy + 4) . '" text-anchor="end" font-size="11" fill="var(--kbs-leise)">' . e(self::kurzEuro($wert)) . '</text>';
        }
        foreach ($monate as $m => $werte) {
            $x0 = $links + ($m - 1) * $spalte + ($spalte - 2 * $balken - 2) / 2;
            foreach ([['einnahmen', self::FARBE_EIN, 0], ['ausgaben', self::FARBE_AUS, $balken + 2]] as [$k, $farbe, $versatz]) {
                $wert = (int)$werte[$k];
                if ($wert <= 0) {
                    continue;
                }
                $top = $y($wert);
                $hoehe = max(1, $oben + $plotH - $top);
                $x = round($x0 + $versatz, 1);
                $r = min(4, $balken / 2, $hoehe);
                // Oben abgerundet, unten gerade auf der Grundlinie
                $svg .= '<path fill="' . $farbe . '" d="M' . $x . ' ' . round($oben + $plotH, 1) . 'V' . round($top + $r, 1)
                    . 'q0 -' . $r . ' ' . $r . ' -' . $r . 'h' . round($balken - 2 * $r, 1) . 'q' . $r . ' 0 ' . $r . ' ' . $r
                    . 'V' . round($oben + $plotH, 1) . 'Z"/>';
            }
            $svg .= '<text x="' . round($links + ($m - 0.5) * $spalte, 1) . '" y="' . ($h - 8) . '" text-anchor="middle" font-size="11" fill="var(--kbs-leise)">' . self::MONATE[$m - 1] . '</text>';
            $svg .= '<rect x="' . round($links + ($m - 1) * $spalte, 1) . '" y="0" width="' . round($spalte, 1) . '" height="' . $h . '" fill="transparent" class="hover:fill-black/[0.03]"><title>'
                . e(self::MONATE[$m - 1] . ': ' . $ein . ' ' . Geld::format((int)$werte['einnahmen'], true) . ', ' . $aus . ' ' . Geld::format((int)$werte['ausgaben'], true)) . '</title></rect>';
        }
        $svg .= '</svg>';

        $legende = '<div class="mb-2 flex flex-wrap gap-4 text-xs text-leise">'
            . '<span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm" style="background:' . self::FARBE_EIN . '"></span>' . e($ein) . '</span>'
            . '<span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm" style="background:' . self::FARBE_AUS . '"></span>' . e($aus) . '</span></div>';

        $tabelle = '<details class="mt-2 text-sm"><summary class="cursor-pointer text-xs text-leise hover:text-tinte">Als Tabelle zeigen</summary>'
            . '<table class="tabelle mt-2"><thead><tr><th>Monat</th><th class="zahl">' . e($ein) . '</th><th class="zahl">' . e($aus) . '</th><th class="zahl">Ergebnis</th></tr></thead><tbody>';
        foreach ($monate as $m => $werte) {
            $tabelle .= '<tr><td>' . self::MONATE[$m - 1] . '</td><td class="zahl">' . Geld::format((int)$werte['einnahmen'], true) . '</td><td class="zahl">'
                . Geld::format((int)$werte['ausgaben'], true) . '</td><td class="zahl">' . Geld::format((int)$werte['einnahmen'] - (int)$werte['ausgaben'], true) . '</td></tr>';
        }
        $tabelle .= '</tbody></table></details>';
        return $legende . $svg . $tabelle;
    }

    public const FARBE_WARNUNG = '#d03b3b';

    /**
     * Verlaufslinie eines Bestands (eine Reihe) mit gestricheltem Mindestbestand; Punkte darunter sind rot und im
     * Hinweis beschriftet. $punkte: [['kurz' => Achsentext, 'lang' => Hinweis, 'wert' => Cent, 'warnung' => bool], …]
     */
    public static function verlauf(array $punkte, int $mindest, string $titel): string
    {
        $b = 720;
        $h = 240;
        $links = 60;
        $unten = 26;
        $oben = 14;
        $werte = array_column($punkte, 'wert');
        $oberes = max(0, $mindest, ...$werte);
        $unteres = min(0, ...$werte);
        $max = $oberes > 0 ? self::rundesMaximum($oberes) : 0;
        $min = $unteres < 0 ? -self::rundesMaximum(-$unteres) : 0;
        $spanne = max(1, $max - $min);
        $plotH = $h - $unten - $oben;
        $spalte = ($b - $links) / max(1, count($punkte));
        $x = fn(int $i) => round($links + ($i + 0.5) * $spalte, 1);
        $y = fn(int $c) => round($oben + ($max - $c) / $spanne * $plotH, 1);

        $svg = '<svg viewBox="0 0 ' . $b . ' ' . $h . '" class="h-auto w-full" role="img" aria-label="' . e($titel) . '">';
        for ($i = 0; $i <= 4; $i++) {
            $wert = (int)($min + $spanne * $i / 4);
            $svg .= '<line x1="' . $links . '" x2="' . $b . '" y1="' . $y($wert) . '" y2="' . $y($wert) . '" stroke="var(--kbs-linie)" stroke-width="1" stroke-dasharray="2 4"/>';
            $svg .= '<text x="' . ($links - 8) . '" y="' . ($y($wert) + 4) . '" text-anchor="end" font-size="11" fill="var(--kbs-leise)">' . e(self::kurzEuro($wert)) . '</text>';
        }
        $svg .= '<line x1="' . $links . '" x2="' . $b . '" y1="' . $y(0) . '" y2="' . $y(0) . '" stroke="var(--kbs-leise)" stroke-width="1"/>';
        if ($mindest > 0) {
            $svg .= '<line x1="' . $links . '" x2="' . $b . '" y1="' . $y($mindest) . '" y2="' . $y($mindest) . '" stroke="' . self::FARBE_WARNUNG . '" stroke-width="1.5" stroke-dasharray="6 4"/>';
            $svg .= '<text x="' . ($b - 2) . '" y="' . ($y($mindest) - 5) . '" text-anchor="end" font-size="11" fill="var(--kbs-leise)">Mindestbestand ' . e(self::kurzEuro($mindest)) . '</text>';
        }
        $linie = implode(' ', array_map(fn($i) => $x($i) . ',' . $y($punkte[$i]['wert']), array_keys($punkte)));
        $svg .= '<polyline points="' . $linie . '" fill="none" stroke="' . self::FARBE_EIN . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
        foreach ($punkte as $i => $p) {
            $svg .= '<circle cx="' . $x($i) . '" cy="' . $y($p['wert']) . '" r="4.5" fill="' . ($p['warnung'] ? self::FARBE_WARNUNG : self::FARBE_EIN) . '" stroke="var(--kbs-flaeche, #fff)" stroke-width="2"/>';
            $svg .= '<text x="' . $x($i) . '" y="' . ($h - 8) . '" text-anchor="middle" font-size="11" fill="var(--kbs-leise)">' . e($p['kurz']) . '</text>';
            $svg .= '<rect x="' . round($links + $i * $spalte, 1) . '" y="0" width="' . round($spalte, 1) . '" height="' . $h . '" fill="transparent" class="hover:fill-black/[0.03]"><title>'
                . e($p['lang'] . ': ' . Geld::format((int)$p['wert'], true) . ($p['warnung'] ? ' – unter dem Mindestbestand' : '')) . '</title></rect>';
        }
        return $svg . '</svg>';
    }

    // ---------- Simulation ----------

    /** Wertebereich mit Luft nach beiden Seiten; ein einziger Wert bekommt eine Spanne von ±1. @return array{0:float,1:float} */
    private static function bereich(float $min, float $max): array
    {
        if ($max <= $min) {
            return [$min - 1, $max + 1];
        }
        return [$min, $max];
    }

    /** Aufklappbare Tabellenansicht zu einer Grafik. $kopf: Spaltentitel, $zeilen: bereits maskierte Zellen. */
    private static function tabellenansicht(array $kopf, array $zeilen): string
    {
        $t = '<details class="mt-2 text-sm"><summary class="cursor-pointer text-xs text-leise hover:text-tinte">Als Tabelle zeigen</summary><table class="tabelle mt-2"><thead><tr>';
        foreach ($kopf as $i => $k) {
            $t .= '<th' . ($i > 0 ? ' class="zahl"' : '') . '>' . e($k) . '</th>';
        }
        $t .= '</tr></thead><tbody>';
        foreach ($zeilen as $z) {
            $t .= '<tr>';
            foreach ($z as $i => $zelle) {
                $t .= '<td' . ($i > 0 ? ' class="zahl"' : '') . '>' . $zelle . '</td>';
            }
            $t .= '</tr>';
        }
        return $t . '</tbody></table></details>';
    }

    /**
     * Wertebereich eines Histogramms: die Klassen, erweitert um Marken, die höchstens eine Verteilungsbreite entfernt liegen.
     * Weiter entfernte Marken (z. B. ein unerreichbares Ziel) ziehen die Achse nicht auseinander, sondern stehen am Rand.
     * @return array{0:float,1:float}
     */
    public static function histogrammBereich(array $klassen, array $marken): array
    {
        $von = (float)min(array_column($klassen, 'von'));
        $bis = (float)max(array_column($klassen, 'bis'));
        $breite = max($bis - $von, 1.0);
        $naheMin = $von;
        $naheMax = $bis;
        foreach ($marken as $m) {
            $w = (float)$m['wert'];
            if ($w >= $von - $breite && $w <= $bis + $breite) {
                $naheMin = min($naheMin, $w);
                $naheMax = max($naheMax, $w);
            }
        }
        return self::bereich($naheMin, $naheMax);
    }

    /**
     * Histogramm der Ergebnisverteilung mit senkrechten Marken (P10/P50/P90, Schwelle).
     * $klassen aus Simulation::klassen(); $marken: [['wert' => float, 'name' => string, 'warnung' => bool], …];
     * $beschriftung formatiert einen Wert der Rechtsachse (Euro, Datum …).
     * @param callable(float):string $beschriftung
     */
    public static function histogramm(array $klassen, array $marken, string $titel, callable $beschriftung): string
    {
        if ($klassen === []) {
            return '';
        }
        $b = 720;
        $h = 250;
        $links = 40;
        $unten = 34;
        $oben = 22;
        [$von, $bis] = self::histogrammBereich($klassen, $marken);
        $maxAnzahl = self::rundesMaximum(max(1, ...array_column($klassen, 'anzahl')));
        $plotB = $b - $links - 8;
        $plotH = $h - $unten - $oben;
        $x = fn(float $w): float => round($links + ($w - $von) / ($bis - $von) * $plotB, 1);
        $y = fn(float $n): float => round($oben + $plotH - $n / $maxAnzahl * $plotH, 1);

        $svg = '<svg viewBox="0 0 ' . $b . ' ' . $h . '" class="h-auto w-full" role="img" aria-label="' . e($titel) . '">';
        $svg .= '<line x1="' . $links . '" x2="' . ($b - 8) . '" y1="' . $y(0) . '" y2="' . $y(0) . '" stroke="var(--kbs-leise)" stroke-width="1"/>';
        for ($i = 0; $i <= 4; $i++) {
            $wert = $von + ($bis - $von) * $i / 4;
            $svg .= '<text x="' . $x($wert) . '" y="' . ($h - 14) . '" text-anchor="' . ($i === 0 ? 'start' : ($i === 4 ? 'end' : 'middle')) . '" font-size="11" fill="var(--kbs-leise)">' . e($beschriftung($wert)) . '</text>';
        }
        foreach ($klassen as $k) {
            $x0 = $x((float)$k['von']);
            $breite = max(1.0, round($x((float)$k['bis']) - $x0 - 1, 1));
            if ($k['bis'] <= $k['von']) {
                $x0 = round($x((float)$k['von']) - 12, 1);
                $breite = 24.0;
            }
            $hoehe = max($k['anzahl'] > 0 ? 1.0 : 0.0, round($y(0) - $y((float)$k['anzahl']), 1));
            $svg .= '<rect x="' . $x0 . '" y="' . round($y(0) - $hoehe, 1) . '" width="' . $breite . '" height="' . $hoehe . '" rx="2" fill="' . self::FARBE_EIN . '" fill-opacity="0.75"><title>'
                . e($beschriftung((float)$k['von']) . ' bis ' . $beschriftung((float)$k['bis']) . ': ' . $k['anzahl'] . ' Läufe') . '</title></rect>';
        }
        foreach (array_values($marken) as $i => $m) {
            $farbe = !empty($m['warnung']) ? self::FARBE_WARNUNG : 'var(--kbs-tinte, #1d2433)';
            $wertM = (float)$m['wert'];
            $pfeil = $wertM < $von ? ' ←' : ($wertM > $bis ? ' →' : '');
            $mx = $x(max($von, min($bis, $wertM)));
            $svg .= '<line x1="' . $mx . '" x2="' . $mx . '" y1="' . ($oben - 4) . '" y2="' . $y(0) . '" stroke="' . $farbe . '" stroke-width="1.5"' . (!empty($m['warnung']) ? ' stroke-dasharray="6 4"' : '') . '/>';
            $ausrichtung = $mx > $b - 80 ? 'end' : 'start';
            $svg .= '<text x="' . ($ausrichtung === 'end' ? $mx - 4 : $mx + 4) . '" y="' . ($oben + 6 + ($i % 2) * 12) . '" text-anchor="' . $ausrichtung . '" font-size="11" fill="' . $farbe . '">'
                . e($m['name'] . $pfeil) . '</text>';
        }
        $svg .= '</svg>';
        $zeilen = array_map(fn($k) => [e($beschriftung((float)$k['von']) . ' bis ' . $beschriftung((float)$k['bis'])), (string)$k['anzahl']], $klassen);
        return $svg . self::tabellenansicht(['Bereich', 'Läufe'], $zeilen);
    }

    /**
     * Fächerdiagramm über die Zeit: Mittellinie (P50), Bänder P25–P75 und P10–P90, optional eine Schwellenlinie.
     * $zeitreihe aus Simulation::faecher() in Cent, $achse eine Beschriftung je Zeitpunkt.
     */
    public static function faecher(array $zeitreihe, array $achse, ?int $linie, string $titel, string $linieName = ''): string
    {
        $n = count($zeitreihe);
        if ($n === 0) {
            return '';
        }
        $b = 720;
        $h = 250;
        $links = 60;
        $unten = 26;
        $oben = 14;
        $alle = [...array_column($zeitreihe, 'p10'), ...array_column($zeitreihe, 'p90'), 0.0];
        if ($linie !== null) {
            $alle[] = (float)$linie;
        }
        $oberes = max($alle);
        $unteres = min($alle);
        $max = $oberes > 0 ? self::rundesMaximum((int)ceil($oberes)) : 0;
        $min = $unteres < 0 ? -self::rundesMaximum((int)ceil(-$unteres)) : 0;
        $spanne = max(1, $max - $min);
        $plotH = $h - $unten - $oben;
        $spalte = ($b - $links) / $n;
        $x = fn(int $i): float => round($links + ($i + 0.5) * $spalte, 1);
        $y = fn(float $c): float => round($oben + ($max - $c) / $spanne * $plotH, 1);

        $svg = '<svg viewBox="0 0 ' . $b . ' ' . $h . '" class="h-auto w-full" role="img" aria-label="' . e($titel) . '">';
        for ($i = 0; $i <= 4; $i++) {
            $wert = $min + $spanne * $i / 4;
            $svg .= '<line x1="' . $links . '" x2="' . $b . '" y1="' . $y($wert) . '" y2="' . $y($wert) . '" stroke="var(--kbs-linie)" stroke-width="1" stroke-dasharray="2 4"/>';
            $svg .= '<text x="' . ($links - 8) . '" y="' . ($y($wert) + 4) . '" text-anchor="end" font-size="11" fill="var(--kbs-leise)">' . e(self::kurzEuro((int)round($wert))) . '</text>';
        }
        $svg .= '<line x1="' . $links . '" x2="' . $b . '" y1="' . $y(0.0) . '" y2="' . $y(0.0) . '" stroke="var(--kbs-leise)" stroke-width="1"/>';
        foreach ([['p10', 'p90', '0.15'], ['p25', 'p75', '0.3']] as [$unterKey, $oberKey, $deckung]) {
            $punkte = [];
            for ($i = 0; $i < $n; $i++) {
                $punkte[] = $x($i) . ',' . $y((float)$zeitreihe[$i][$oberKey]);
            }
            for ($i = $n - 1; $i >= 0; $i--) {
                $punkte[] = $x($i) . ',' . $y((float)$zeitreihe[$i][$unterKey]);
            }
            $svg .= '<polygon points="' . implode(' ', $punkte) . '" fill="' . self::FARBE_EIN . '" fill-opacity="' . $deckung . '"/>';
        }
        if ($linie !== null) {
            $svg .= '<line x1="' . $links . '" x2="' . $b . '" y1="' . $y((float)$linie) . '" y2="' . $y((float)$linie) . '" stroke="' . self::FARBE_WARNUNG . '" stroke-width="1.5" stroke-dasharray="6 4"/>';
            if ($linieName !== '') {
                $svg .= '<text x="' . ($b - 2) . '" y="' . ($y((float)$linie) - 5) . '" text-anchor="end" font-size="11" fill="var(--kbs-leise)">' . e($linieName . ' ' . self::kurzEuro($linie)) . '</text>';
            }
        }
        $mitte = implode(' ', array_map(fn($i) => $x($i) . ',' . $y((float)$zeitreihe[$i]['p50']), range(0, $n - 1)));
        $svg .= '<polyline points="' . $mitte . '" fill="none" stroke="' . self::FARBE_EIN . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
        foreach ($zeitreihe as $i => $p) {
            $name = (string)($achse[$i] ?? (string)($i + 1));
            $svg .= '<text x="' . $x($i) . '" y="' . ($h - 8) . '" text-anchor="middle" font-size="11" fill="var(--kbs-leise)">' . e($name) . '</text>';
            $svg .= '<rect x="' . round($links + $i * $spalte, 1) . '" y="0" width="' . round($spalte, 1) . '" height="' . $h . '" fill="transparent" class="hover:fill-black/[0.03]"><title>'
                . e($name . ': Mitte ' . Geld::format((int)round($p['p50']), true) . ', 80 % der Fälle zwischen ' . Geld::format((int)round($p['p10']), true) . ' und ' . Geld::format((int)round($p['p90']), true)) . '</title></rect>';
        }
        $svg .= '</svg>';
        $legende = '<div class="mb-2 flex flex-wrap gap-4 text-xs text-leise">'
            . '<span class="inline-flex items-center gap-1.5"><span class="inline-block" style="width:1rem;height:2px;background:' . self::FARBE_EIN . '"></span>Mitte (P50)</span>'
            . '<span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm" style="background:' . self::FARBE_EIN . ';opacity:.3"></span>50 % der Fälle (P25–P75)</span>'
            . '<span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm" style="background:' . self::FARBE_EIN . ';opacity:.15"></span>80 % der Fälle (P10–P90)</span></div>';
        $zeilen = [];
        foreach ($zeitreihe as $i => $p) {
            $zeilen[] = [e((string)($achse[$i] ?? (string)($i + 1))), e(Geld::format((int)round($p['p10']), true)), e(Geld::format((int)round($p['p50']), true)), e(Geld::format((int)round($p['p90']), true))];
        }
        return $legende . $svg . self::tabellenansicht(['Zeitpunkt', 'P10', 'P50', 'P90'], $zeilen);
    }

    /**
     * Tornado-Diagramm: waagerechte Balken, die zeigen, welche Eingaben das Ergebnis am stärksten bewegen.
     * $treiber: [['name' => string, 'wirkung' => Cent als float], …] absteigend sortiert.
     */
    public static function tornado(array $treiber, string $titel): string
    {
        if ($treiber === []) {
            return '';
        }
        $b = 720;
        $zeile = 28;
        $oben = 6;
        $links = 230;
        $h = $oben * 2 + $zeile * count($treiber);
        $max = max(1.0, ...array_map(fn($t) => (float)$t['wirkung'], $treiber));
        $svg = '<svg viewBox="0 0 ' . $b . ' ' . $h . '" class="h-auto w-full" role="img" aria-label="' . e($titel) . '">';
        foreach (array_values($treiber) as $i => $t) {
            $yy = $oben + $i * $zeile;
            $breite = max(2.0, round((float)$t['wirkung'] / $max * ($b - $links - 80), 1));
            $name = mb_strimwidth((string)$t['name'], 0, 34, '…');
            $svg .= '<text x="' . ($links - 8) . '" y="' . ($yy + 18) . '" text-anchor="end" font-size="12" fill="var(--kbs-tinte, #1d2433)">' . e($name) . '</text>';
            $svg .= '<rect x="' . $links . '" y="' . ($yy + 5) . '" width="' . $breite . '" height="16" rx="3" fill="' . self::FARBE_AUS . '"><title>'
                . e((string)$t['name'] . ': senkt die Unsicherheit um ' . Geld::format((int)round($t['wirkung']), true)) . '</title></rect>';
            $svg .= '<text x="' . ($links + $breite + 6) . '" y="' . ($yy + 18) . '" font-size="11" fill="var(--kbs-leise)">' . e(self::kurzEuro((int)round($t['wirkung']))) . '</text>';
        }
        $svg .= '</svg>';
        $zeilen = array_map(fn($t) => [e((string)$t['name']), e(Geld::format((int)round($t['wirkung']), true))], $treiber);
        return $svg . self::tabellenansicht(['Eingabe', 'Wirkung auf die Streuung'], $zeilen);
    }
}
