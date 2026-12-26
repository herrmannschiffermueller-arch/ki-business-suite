<?php
declare(strict_types=1);

/**
 * Auswahl für das Feld „Branche“ der Organisation: Handwerk mit Gewerken, danach die übrigen Branchen. Gespeichert wird
 * der Wert im vorhandenen Feld, ein Gewerk als „Handwerk – Gewerk“.
 */
final class Branchen
{
    public const HANDWERK = ['Bäcker', 'Elektro', 'Kfz', 'Maler', 'Metzger', 'Sanitär/Heizung', 'Schreiner', 'Sonstiges Handwerk'];

    /** Alphabetisch; die Gruppe „Handwerk“ reiht die Auswahl unter H ein. */
    public const WEITERE = ['Anwaltskanzlei', 'Einzelhandel', 'Förderverein', 'Gastronomie', 'Großhandel', 'Heilpraktiker', 'Hotelbetrieb',
        'Personal Coaching', 'Physiotherapie', 'Sonstige', 'Sportverein', 'Steuerberater', 'Unternehmensberater', 'Versicherungsmakler'];

    private const VORSATZ = 'Handwerk – ';

    /** Alle wählbaren Werte. */
    public static function werte(): array
    {
        return [...array_map(fn(string $g): string => self::VORSATZ . $g, self::HANDWERK), ...self::WEITERE];
    }

    /** Auswahlfeld ohne Vorbelegung; ein früher frei eingetragener Wert bleibt als eigener Eintrag erhalten. */
    public static function auswahl(string $aktuell, string $leer = '– bitte wählen –'): string
    {
        $option = fn(string $wert, string $text): string => '<option value="' . e($wert) . '"' . ($wert === $aktuell ? ' selected' : '') . '>' . e($text) . '</option>';
        $html = '<select class="select" id="f-branche" name="branche">' . $option('', $leer);
        if ($aktuell !== '' && !in_array($aktuell, self::werte(), true)) {
            $html .= $option($aktuell, $aktuell);
        }
        $handwerk = '<optgroup label="Handwerk">';
        foreach (self::HANDWERK as $gewerk) {
            $handwerk .= $option(self::VORSATZ . $gewerk, $gewerk);
        }
        $handwerk .= '</optgroup>';
        foreach (self::WEITERE as $branche) {
            // „Handwerk“ steht vor dem ersten Eintrag, der alphabetisch danach kommt
            if ($handwerk !== '' && strcmp($branche, 'Handwerk') > 0) {
                $html .= $handwerk;
                $handwerk = '';
            }
            $html .= $option($branche, $branche);
        }
        return $html . '</select>';
    }
}
