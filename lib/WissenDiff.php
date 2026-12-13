<?php
declare(strict_types=1);

/** Zeilenvergleich zweier Texte (längste gemeinsame Teilfolge) für die Historie der Wissensdatenbank. */
final class WissenDiff
{
    /** Obergrenze für die Zellen der Vergleichstabelle; darüber werden alle alten Zeilen als entfernt und alle neuen als hinzugefügt gezeigt. */
    private const MAX_ZELLEN = 4000000;

    /**
     * @return list<array{0:string, 1:string}> Paare aus Zeichen („=“ gleich, „-“ entfernt, „+“ hinzugefügt) und Zeile; bei einer
     *         Ersetzung steht „-“ vor „+“
     */
    public static function zeilen(string $alt, string $neu): array
    {
        $a = $alt === '' ? [] : explode("\n", str_replace("\r\n", "\n", $alt));
        $b = $neu === '' ? [] : explode("\n", str_replace("\r\n", "\n", $neu));
        $na = count($a);
        $nb = count($b);
        $vorn = 0;
        while ($vorn < $na && $vorn < $nb && $a[$vorn] === $b[$vorn]) {
            $vorn++;
        }
        $hinten = 0;
        while ($hinten < $na - $vorn && $hinten < $nb - $vorn && $a[$na - 1 - $hinten] === $b[$nb - 1 - $hinten]) {
            $hinten++;
        }
        $aus = [];
        for ($i = 0; $i < $vorn; $i++) {
            $aus[] = ['=', $a[$i]];
        }
        $ma = array_slice($a, $vorn, $na - $vorn - $hinten);
        $mb = array_slice($b, $vorn, $nb - $vorn - $hinten);
        array_push($aus, ...self::mitte($ma, $mb));
        for ($i = $na - $hinten; $i < $na; $i++) {
            $aus[] = ['=', $a[$i]];
        }
        return $aus;
    }

    private static function mitte(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0 || $m === 0 || ($n + 1) * ($m + 1) > self::MAX_ZELLEN) {
            return [...array_map(fn($z) => ['-', $z], $a), ...array_map(fn($z) => ['+', $z], $b)];
        }
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = 1; $i <= $n; $i++) {
            for ($j = 1; $j <= $m; $j++) {
                $dp[$i][$j] = $a[$i - 1] === $b[$j - 1] ? $dp[$i - 1][$j - 1] + 1 : max($dp[$i - 1][$j], $dp[$i][$j - 1]);
            }
        }
        $rueck = [];
        $i = $n;
        $j = $m;
        while ($i > 0 || $j > 0) {
            if ($i > 0 && $j > 0 && $a[$i - 1] === $b[$j - 1]) {
                $rueck[] = ['=', $a[$i - 1]];
                $i--;
                $j--;
            } elseif ($j > 0 && ($i === 0 || $dp[$i][$j - 1] >= $dp[$i - 1][$j])) {
                $rueck[] = ['+', $b[$j - 1]];
                $j--;
            } else {
                $rueck[] = ['-', $a[$i - 1]];
                $i--;
            }
        }
        return array_reverse($rueck);
    }
}
