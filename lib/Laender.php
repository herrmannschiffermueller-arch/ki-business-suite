<?php
declare(strict_types=1);

/**
 * Auswahl für das Feld „Land“: Deutschland, Schweiz und Österreich mit ihren Bundesländern bzw. Kantonen. Gespeichert
 * wird der Wert im vorhandenen Feld als „Land“ oder „Land – Region“; in Anschriften zählt nur das Land (land()).
 */
final class Laender
{
    private const TRENNER = ' – ';

    public const REGIONEN = [
        'Deutschland' => ['Baden-Württemberg', 'Bayern', 'Berlin', 'Brandenburg', 'Bremen', 'Hamburg', 'Hessen', 'Mecklenburg-Vorpommern',
            'Niedersachsen', 'Nordrhein-Westfalen', 'Rheinland-Pfalz', 'Saarland', 'Sachsen', 'Sachsen-Anhalt', 'Schleswig-Holstein', 'Thüringen'],
        'Schweiz' => ['Aargau', 'Appenzell Ausserrhoden', 'Appenzell Innerrhoden', 'Basel-Landschaft', 'Basel-Stadt', 'Bern', 'Freiburg', 'Genf',
            'Glarus', 'Graubünden', 'Jura', 'Luzern', 'Neuenburg', 'Nidwalden', 'Obwalden', 'Schaffhausen', 'Schwyz', 'Solothurn', 'St. Gallen',
            'Tessin', 'Thurgau', 'Uri', 'Waadt', 'Wallis', 'Zug', 'Zürich'],
        'Österreich' => ['Burgenland', 'Kärnten', 'Niederösterreich', 'Oberösterreich', 'Salzburg', 'Steiermark', 'Tirol', 'Vorarlberg', 'Wien'],
    ];

    /** Länder außerhalb der drei, ohne Regionen. */
    public const WEITERE = ['Belgien', 'China', 'Dänemark', 'Frankreich', 'Großbritannien', 'Irland', 'Italien', 'Liechtenstein', 'Luxemburg',
        'Niederlande', 'Polen', 'Schweden', 'Spanien', 'Tschechien', 'USA'];

    /** Alle wählbaren Werte. */
    public static function werte(): array
    {
        $werte = [];
        foreach (self::REGIONEN as $land => $regionen) {
            $werte[] = $land;
            foreach ($regionen as $region) {
                $werte[] = $land . self::TRENNER . $region;
            }
        }
        return [...$werte, ...self::WEITERE];
    }

    /** Das Land ohne Bundesland bzw. Kanton. */
    public static function land(string $wert): string
    {
        return explode(self::TRENNER, $wert)[0];
    }

    /** Auswahlfeld; ein anderer gespeicherter Wert bleibt als eigener Eintrag erhalten. */
    public static function auswahl(string $aktuell, string $name = 'land'): string
    {
        $aktuell = $aktuell === '' ? 'Deutschland' : $aktuell;
        $option = fn(string $wert): string => '<option value="' . e($wert) . '"' . ($wert === $aktuell ? ' selected' : '') . '>' . e($wert) . '</option>';
        $html = '<select class="select" id="f-' . e($name) . '" name="' . e($name) . '">';
        if (!in_array($aktuell, self::werte(), true)) {
            $html .= $option($aktuell);
        }
        foreach (self::REGIONEN as $land => $regionen) {
            $html .= '<optgroup label="' . e($land) . '">' . $option($land);
            foreach ($regionen as $region) {
                $html .= $option($land . self::TRENNER . $region);
            }
            $html .= '</optgroup>';
        }
        return $html . '<optgroup label="Weitere Länder">' . implode('', array_map($option, self::WEITERE)) . '</optgroup></select>';
    }

    /**
     * ISO-Code zum gespeicherten Wert („Deutschland – Bayern“ → DE); leer → DE, unbekannt → null. Importierte Kontakte
     * tragen oft schon das Kürzel („DE“) oder eine andere Schreibweise.
     */
    public static function iso(string $wert): ?string
    {
        $land = trim(self::land($wert));
        if ($land === '') {
            return 'DE';
        }
        $gross = mb_strtoupper($land);
        foreach (self::ISO as $name => $code) {
            if ($gross === mb_strtoupper($name) || $gross === $code) {
                return $code;
            }
        }
        return match ($gross) {
            'D', 'GERMANY' => 'DE',
            default => null,
        };
    }

    private const ISO = ['Deutschland' => 'DE', 'Schweiz' => 'CH', 'Österreich' => 'AT', 'Belgien' => 'BE', 'China' => 'CN', 'Dänemark' => 'DK',
        'Frankreich' => 'FR', 'Großbritannien' => 'GB', 'Irland' => 'IE', 'Italien' => 'IT', 'Liechtenstein' => 'LI', 'Luxemburg' => 'LU',
        'Niederlande' => 'NL', 'Polen' => 'PL', 'Schweden' => 'SE', 'Spanien' => 'ES', 'Tschechien' => 'CZ', 'USA' => 'US'];
}
