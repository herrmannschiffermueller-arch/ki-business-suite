<?php
declare(strict_types=1);

/** CSV-Ausgabe der Controlling-Auswertungen (Excel: BOM und Semikolon). */
final class ControllingCsv
{
    /** @param list<string> $kopf @param list<list<string|int|float|null>> $zeilen */
    public static function text(array $kopf, array $zeilen): string
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF");
        // Formel-Einschleusung verhindern: Texte, die mit = + - @ beginnen und keine Zahl sind, bekommen ein Hochkomma
        $zelle = fn($w) => is_string($w) && preg_match('/^[=+\-@\t\r]/', $w) && !preg_match('/^-?[\d.]+(,\d+)?$/D', $w) ? "'" . $w : $w;
        foreach ([$kopf, ...$zeilen] as $z) {
            fputcsv($h, array_map($zelle, $z), ';', '"', '');
        }
        rewind($h);
        $csv = (string)stream_get_contents($h);
        fclose($h);
        return $csv;
    }
}
