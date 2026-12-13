<?php
declare(strict_types=1);

/** Geldbeträge: intern ganze Cent, Anzeige „1.234,56“, Datenbank „1234.56“. */
final class Geld
{
    public const MAX_CENT = 999999999999;

    /** Liest „1.234,56“, „12,5“, „12.50“, „7 €“, „-5“ als Cent. */
    public static function parse(string $text): int
    {
        $ungueltig = fn() => new EingabeFehler('„' . trim($text) . '“ ist kein gültiger Betrag (Beispiel: 1.234,56).');
        $s = preg_replace('/[\s€]/u', '', $text) ?? '';
        if ($s === '') {
            throw $ungueltig();
        }
        if (str_contains($s, ',')) {
            if (!preg_match('/^-?(?:\d+|\d{1,3}(?:\.\d{3})+)$/', explode(',', $s, 2)[0])) {
                throw $ungueltig();
            }
            $s = str_replace(',', '.', str_replace('.', '', $s));
        } elseif (preg_match('/^-?\d{1,3}(?:\.\d{3})+$/', $s)) {
            $s = str_replace('.', '', $s); // „5.000“ = fünftausend (deutscher Tausenderpunkt)
        }
        if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $s, $m)) {
            throw $ungueltig();
        }
        if (strlen(ltrim($m[2], '0')) > 10) {
            throw new EingabeFehler('Der Betrag „' . trim($text) . '“ ist zu groß (höchstens 9.999.999.999,99).');
        }
        $cent = (int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0');
        return $m[1] === '-' ? -$cent : $cent;
    }

    public static function format(int $cent, bool $euro = false): string
    {
        return ($cent < 0 ? '-' : '') . number_format(abs($cent) / 100, 2, ',', '.') . ($euro ? ' €' : '');
    }

    /** DECIMAL-Wert aus der Datenbank („12.34“) als Cent. */
    public static function ausDb(string|int|float|null $dezimal): int
    {
        return (int)round(((float)($dezimal ?? 0)) * 100);
    }

    public static function fuerDb(int $cent): string
    {
        return ($cent < 0 ? '-' : '') . intdiv(abs($cent), 100) . '.' . str_pad((string)(abs($cent) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Teilt Brutto in Netto und Steuer: Netto kaufmännisch gerundet, Steuer = Brutto − Netto. */
    public static function ausBrutto(int $brutto, int $satz): array
    {
        if ($satz === 0) {
            return [$brutto, 0];
        }
        $netto = (int)round($brutto * 100 / (100 + $satz), 0, PHP_ROUND_HALF_UP);
        return [$netto, $brutto - $netto];
    }
}
