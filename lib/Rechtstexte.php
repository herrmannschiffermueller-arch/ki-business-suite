<?php
declare(strict_types=1);

/**
 * AGB und AVV als Wissensquelle des KI-Assistenten: durchsucht die Paragraphen aus Agb::paragraphen() und
 * Avv::abschnitte() – dieselben Texte, aus denen AGB-KBS-2026.pdf und AVV-KBS-2026.pdf erzeugt werden.
 * Genutzt vom lokalen Modus (AgentLokal) und vom Werkzeug „rechtstexte“ des Agents mit KI-Modell.
 */
final class Rechtstexte
{
    /** Woran eine Frage zu AGB oder AVV erkannt wird (Wortanfänge, klein). */
    private const SIGNALE_AGB = ['agb', 'geschäftsbedingung', 'geschaeftsbedingung', 'nutzungsvertrag', 'vertragsbedingung'];
    private const SIGNALE_AVV = ['avv', 'auftragsverarbeitung', 'auftragsverarbeiter', 'unterauftrag', 'art. 28', 'toms', 'technische und organisatorische'];

    /** Mindestwertung, ab der ein Treffer auch ohne Nennung von AGB/AVV gezeigt wird (Suchwort in der Überschrift oder mehrfach im Text). */
    public const DEUTLICH = 9;

    /** Wörter, die nur das Dokument benennen oder keinen Suchwert haben. */
    private const OHNE = ['agb', 'avv', 'allgemeinen', 'allgemeine', 'geschäftsbedingungen', 'geschaeftsbedingungen', 'auftragsverarbeitung', 'auftragsverarbeitungsvereinbarung',
        'vereinbarung', 'steht', 'stehen', 'regeln', 'regelt', 'geregelt', 'darin', 'dazu', 'drin', 'was', 'wie', 'wer', 'wann', 'welche', 'welcher', 'welches', 'gibt',
        'den', 'die', 'der', 'das', 'dem', 'des', 'ein', 'eine', 'einen', 'und', 'oder', 'mit', 'für', 'fuer', 'von', 'bei', 'zur', 'zum', 'ist', 'sind', 'wird', 'werden',
        'kann', 'können', 'koennen', 'mir', 'uns', 'unsere', 'unser', 'ich', 'wir', 'bitte', 'zeige', 'zeig', 'sagen', 'sag', 'finde', 'finden', 'suche', 'nach', 'über', 'ueber',
        'laut', 'gemäß', 'gemaess', 'informationen', 'infos', 'info', 'etwas', 'alles', 'hilfe'];

    /** Geht es in der Frage um AGB oder AVV? */
    public static function istFrage(string $frage): bool
    {
        return self::dokumente($frage, false) !== [];
    }

    /**
     * Welche Dokumente nennt die Frage? Ohne Nennung beide (wenn $sonstBeide).
     *
     * @return list<'AGB'|'AVV'>
     */
    public static function dokumente(string $frage, bool $sonstBeide = true): array
    {
        $f = ' ' . mb_strtolower($frage);
        $treffer = fn(array $signale) => array_filter($signale, fn($s) => preg_match('/[^\p{L}]' . preg_quote($s, '/') . '/u', $f) === 1) !== [];
        $docs = [];
        if ($treffer(self::SIGNALE_AGB)) {
            $docs[] = 'AGB';
        }
        if ($treffer(self::SIGNALE_AVV)) {
            $docs[] = 'AVV';
        }
        return $docs === [] && $sonstBeide ? ['AGB', 'AVV'] : $docs;
    }

    /** Alle Paragraphen: list<[dokument, überschrift, absätze]> */
    public static function alle(array $dokumente = ['AGB', 'AVV']): array
    {
        $aus = [];
        if (in_array('AGB', $dokumente, true)) {
            foreach (Agb::paragraphen() as $titel => $absaetze) {
                $aus[] = ['AGB', $titel, $absaetze];
            }
        }
        if (in_array('AVV', $dokumente, true)) {
            foreach (Avv::abschnitte() as $titel => $absaetze) {
                $aus[] = ['AVV', $titel, $absaetze];
            }
        }
        return $aus;
    }

    /** Suchwörter einer Frage, auf einen Wortanfang gekürzt (fängt Beugungen: „kündigen“ findet „Kündigung“). */
    public static function suchwoerter(string $frage): array
    {
        $woerter = preg_split('/[^\p{L}\p{N}§]+/u', mb_strtolower($frage)) ?: [];
        $aus = [];
        foreach ($woerter as $w) {
            if ((mb_strlen($w) < 3 && !preg_match('/^\d+$/', $w)) || in_array($w, self::OHNE, true)) {
                continue;
            }
            // lange Wörter auf sechs Zeichen („kündigungsfrist“ → „kündig“ findet „gekündigt“), kurze ohne Endung („haftet“ → „haft“)
            $kurz = preg_replace('/(?:en|et|er|e|t|n|s)$/u', '', $w);
            $aus[] = mb_strlen($w) > 6 ? mb_substr($w, 0, 6) : (mb_strlen((string)$kurz) >= 4 ? $kurz : $w);
        }
        return array_values(array_unique($aus));
    }

    /**
     * Passende Paragraphen, beste zuerst. Ohne Suchwörter (z. B. „Was steht in den AGB?“) leer – dann inhalt() nutzen.
     *
     * @return list<array{dokument:string, datei:string, paragraph:string, text:string, punkte:int}>
     */
    public static function suchen(string $frage, int $max = 3): array
    {
        $woerter = self::suchwoerter($frage);
        if ($woerter === []) {
            return [];
        }
        $wertung = [];
        foreach (self::alle(self::dokumente($frage)) as $i => [$dok, $titel, $absaetze]) {
            $kopf = mb_strtolower($titel);
            $rumpf = mb_strtolower(implode(' ', $absaetze));
            $punkte = 0;
            $gefunden = 0;
            foreach ($woerter as $w) {
                // Zahlen („§ 9“ bzw. „9“) zählen nur als Paragraphennummer, nicht als Text („19 %“)
                if (preg_match('/^§?(\d+)$/u', $w, $m) === 1) {
                    if (preg_match('/^§[\s\x{00A0}]*' . $m[1] . '\b/u', $titel) === 1) {
                        $punkte += 20;
                        $gefunden++;
                    }
                    continue;
                }
                $imKopf = str_contains($kopf, $w);
                $anzahl = mb_substr_count($rumpf, $w);
                if ($imKopf || $anzahl > 0) {
                    $gefunden++;
                }
                $punkte += ($imKopf ? 5 : 0) + min($anzahl, 3);
            }
            if ($punkte > 0) {
                $wertung[$i] = $punkte + 4 * $gefunden;
            }
        }
        arsort($wertung);
        $bester = $wertung === [] ? 0 : reset($wertung);
        $wertung = array_filter($wertung, fn($p) => $p * 2 >= $bester); // nur Treffer, die mit dem besten mithalten
        $alle = self::alle(self::dokumente($frage));
        $aus = [];
        foreach (array_slice(array_keys($wertung), 0, $max) as $i) {
            [$dok, $titel, $absaetze] = $alle[$i];
            $aus[] = ['dokument' => $dok, 'datei' => $dok === 'AGB' ? Agb::DATEI : Avv::DATEI, 'paragraph' => $titel, 'text' => self::text($absaetze), 'punkte' => $wertung[$i]];
        }
        return $aus;
    }

    /** Inhaltsverzeichnis eines Dokuments (Überschriften). */
    public static function inhalt(string $dokument): array
    {
        return array_map(fn($p) => $p[1], self::alle([$dokument]));
    }

    /** Name, Stand und Fundort eines Dokuments in einem Satz. */
    public static function fundort(string $dokument): string
    {
        return $dokument === 'AGB'
            ? 'Allgemeine Geschäftsbedingungen (Stand ' . Agb::STAND . ', ' . Agb::DATEI . ')'
            : 'Auftragsverarbeitungsvereinbarung nach Art. 28 DSGVO (Stand ' . Avv::STAND . ', ' . Avv::DATEI . ')';
    }

    /** Absätze als lesbarer Text (Marken „## “ der AVV entfernt). */
    private static function text(array $absaetze): string
    {
        return implode("\n", array_map(fn($a) => preg_replace('/^##\s*/u', '', (string)$a), $absaetze));
    }
}
