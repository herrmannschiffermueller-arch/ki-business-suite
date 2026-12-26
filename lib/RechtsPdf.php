<?php
declare(strict_types=1);

/**
 * Gemeinsamer PDF-Satz für Vertragstexte (AGB, AVV): Kopfband, Titelblock, Abschnitte mit Absätzen,
 * Fußzeile mit Seitenzahlen. Absätze, die mit „• “ beginnen, werden als eingerückte Aufzählung gesetzt,
 * Absätze mit „## “ als fette Zwischenzeile (bleibt mit der folgenden Zeile auf einer Seite).
 */
final class RechtsPdf
{
    private const NAVY = '#14213d';
    private const WEINROT = '#8c1c22';
    private const TEXT = '#1f2430';
    private const LEISE = '#6b7280';

    /**
     * @param array<string, string[]> $abschnitte Überschrift => Absätze
     * @param array{ueberschrift: string, zeilen: string[], name: string, datum: string, bild: string}|null $unterschrift
     *        Unterschriftsblock am Ende (bild = Pfad zur PNG mit der Unterschrift, 206 × 52 Pixel)
     */
    public static function erzeugen(string $kopf, string $titel, string $untertitel, string $stand, string $fuss, array $abschnitte, ?array $unterschrift = null): string
    {
        $pdf = new MinimalPdf();
        $links = 56.0;
        $rechts = 539.0;
        $unten = 70.0;
        $y = 0.0;

        $neueSeite = function (bool $erste = false) use ($pdf, $links, $rechts, $kopf, &$y): void {
            $pdf->addPage();
            $pdf->farbFlaeche(0, 806, 595, 36, self::NAVY);
            $pdf->farbFlaeche(0, 803, 595, 3, self::WEINROT);
            $pdf->textFarbe('#ffffff');
            $pdf->text('KI Business Suite', $links, 819, 12, true);
            $pdf->textRechts($kopf, $rechts, 819, 9);
            $pdf->textFarbe(self::TEXT);
            $y = $erste ? 760.0 : 775.0;
        };
        $platz = function (float $hoehe) use (&$y, $unten, $neueSeite): void {
            if ($y - $hoehe < $unten) {
                $neueSeite();
            }
        };

        $neueSeite(true);
        $pdf->textFarbe(self::NAVY);
        foreach ($pdf->umbrechen($titel, $rechts - $links, 20) as $zeile) {
            $pdf->text($zeile, $links, $y, 20, true);
            $y -= 24;
        }
        $y += 2;
        foreach ($pdf->umbrechen($untertitel, $rechts - $links, 12) as $zeile) {
            $pdf->text($zeile, $links, $y, 12);
            $y -= 16;
        }
        $y -= 2;
        $pdf->textFarbe(self::LEISE);
        $pdf->text('Stand: ' . $stand, $links, $y, 9);
        $y -= 10;
        $pdf->farbFlaeche($links, $y, 60, 2, self::WEINROT);
        $y -= 24;
        $pdf->textFarbe(self::TEXT);

        foreach ($abschnitte as $ueberschrift => $absaetze) {
            $platz(14 + 18 + 13 * 3);
            $y -= 4;
            $pdf->textFarbe(self::NAVY);
            $pdf->text($ueberschrift, $links, $y, 11.5, true);
            $pdf->textFarbe(self::TEXT);
            $y -= 17;
            foreach ($absaetze as $absatz) {
                $punkt = str_starts_with($absatz, '• ');
                $fett = str_starts_with($absatz, '## ');
                $x = $punkt ? $links + 12 : $links;
                $text = $punkt ? mb_substr($absatz, 2) : ($fett ? mb_substr($absatz, 3) : $absatz);
                $zeilen = $pdf->umbrechen($text, $rechts - $x, 9.5);
                foreach ($zeilen as $i => $zeile) {
                    // Absatz nicht mit einer einzelnen Zeile am Seitenende beginnen
                    $platz($fett ? 40 : ($i === 0 && count($zeilen) > 1 ? 26 : 13));
                    if ($punkt && $i === 0) {
                        $pdf->text('•', $links + 2, $y, 9.5);
                    }
                    $pdf->text($zeile, $x, $y, 9.5, $fett);
                    $y -= 13;
                }
                $y -= $punkt || $fett ? 2 : 5;
            }
            $y -= 6;
        }

        if ($unterschrift !== null) {
            // Der Block bleibt zusammen auf einer Seite
            $platz(105 + 13 * count($unterschrift['zeilen']));
            $y -= 10;
            $pdf->textFarbe(self::NAVY);
            $pdf->text($unterschrift['ueberschrift'], $links, $y, 11.5, true);
            $pdf->textFarbe(self::TEXT);
            $y -= 17;
            foreach ($unterschrift['zeilen'] as $zeile) {
                $pdf->text($zeile, $links, $y, 9.5);
                $y -= 13;
            }
            $y -= 8;
            $pdf->text('Datum: ' . $unterschrift['datum'], $links, $y, 9.5);
            $y -= 52;
            if ($unterschrift['bild'] !== '') {
                $pdf->bild($unterschrift['bild'], $links, $y, 165, 165 * 52 / 206);
            }
            $y -= 4;
            $pdf->linie($links, $y, $links + 220, $y);
            $y -= 13;
            $pdf->text($unterschrift['name'], $links, $y, 9.5);
        }

        $anzahl = $pdf->seitenAnzahl();
        for ($s = 0; $s < $anzahl; $s++) {
            $pdf->waehleSeite($s);
            $pdf->textFarbe(self::LEISE);
            $pdf->linie($links, 50, $rechts, 50);
            $pdf->text($fuss . ' · Stand ' . $stand, $links, 38, 7.5);
            $pdf->textRechts('Seite ' . ($s + 1) . ' von ' . $anzahl, $rechts, 38, 7.5);
        }
        return $pdf->alsString();
    }
}
