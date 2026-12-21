<?php
// Gemeinsame Helfer der Rechnungs-PDF-Tests (kein eigener Test): Texte aus einem MinimalPdf-Dokument lesen
/** Textelemente je Seite (Seite = Inhaltsstrom): [['t' => Text, 'x', 'y', 'g' => Größe]]. */
function vorlagePdfTexte(string $pdf): array
{
    preg_match_all('/<< \/Length \d+ >>\nstream\n(.*?)endstream/s', $pdf, $stroeme);
    return array_map(function (string $strom): array {
        preg_match_all('/BT \/F\d ([\d.]+) Tf 1 0 0 1 (-?[\d.]+) (-?[\d.]+) Tm \(((?:\\\\.|[^\\\\)])*)\) Tj ET/s', $strom, $t, PREG_SET_ORDER);
        return array_map(fn(array $m) => ['t' => (string)iconv('Windows-1252', 'UTF-8', preg_replace('/\\\\(.)/s', '$1', $m[4])),
            'x' => (float)$m[2], 'y' => (float)$m[3], 'g' => (float)$m[1]], $t);
    }, $stroeme[1]);
}
/** Alle Texte des PDFs hintereinander, durch | getrennt. */
function vorlagePdfText(string $pdf): string
{
    return '|' . implode('|', array_column(array_merge(...vorlagePdfTexte($pdf)), 't')) . '|';
}
/** Das erste Textelement mit genau diesem Text. */
function vorlagePdfElement(string $pdf, string $text): ?array
{
    foreach (array_merge(...vorlagePdfTexte($pdf)) as $e) {
        if ($e['t'] === $text) {
            return $e;
        }
    }
    return null;
}
