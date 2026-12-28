<?php
declare(strict_types=1);

/**
 * Feste Anlässe der Kampagne „Bestandskunden ansprechen“ je Gewerk. Bewusst ohne Preise, Rabatte, Fristen und Pflichten; der
 * KI-Agent darf die Kernaussage nicht ändern (MarketingAgent::entwurf()). Andere Branchen bekommen nur die neutrale Fassung.
 */
final class MarketingAnlaesse
{
    /** Platz für den eigenen Anlass in der neutralen Fassung */
    public const LUECKE = '[Anlass]';

    /** Schlüssel => Name, Branche (Branchen::werte()), passende Monate, Betreff, Text */
    public const ANLAESSE = [
        'heizung_wartung' => ['name' => 'Heizungswartung vor dem Winter', 'branche' => 'Handwerk – Sanitär/Heizung', 'monate' => [8, 9, 10],
            'betreff' => 'Heizung vor dem Winter warten lassen?',
            'text' => "{anrede},\n\nbevor die Heizsaison beginnt, ist ein guter Zeitpunkt für eine Wartung. Wir prüfen und reinigen Ihre Anlage und sagen Ihnen, ob uns etwas auffällt. Sollen wir Ihnen einen Termin vorschlagen?"],
        'bad' => ['name' => 'Badmodernisierung', 'branche' => 'Handwerk – Sanitär/Heizung', 'monate' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
            'betreff' => 'Denken Sie über ein neues Bad nach?',
            'text' => "{anrede},\n\nvielleicht steht bei Ihnen eine Änderung im Bad an, etwa eine bodengleiche Dusche oder neue Armaturen. Wir sehen uns den Raum gern an und besprechen mit Ihnen, was möglich ist. Passt Ihnen ein kurzer Termin?"],
        'winterreifen' => ['name' => 'Winterreifen', 'branche' => 'Handwerk – Kfz', 'monate' => [9, 10, 11],
            'betreff' => 'Termin für den Reifenwechsel',
            'text' => "{anrede},\n\ndie kalte Jahreszeit rückt näher. Gern wechseln wir Ihre Reifen und sehen dabei nach Profil und Luftdruck. Welcher Tag passt Ihnen?"],
        'sommerreifen' => ['name' => 'Sommerreifen', 'branche' => 'Handwerk – Kfz', 'monate' => [3, 4],
            'betreff' => 'Zeit für die Sommerreifen?',
            'text' => "{anrede},\n\ndas Frühjahr ist da, und viele Kunden lassen jetzt ihre Reifen wechseln. Sollen wir einen Termin für Sie vormerken?"],
        'urlaubscheck' => ['name' => 'Urlaubscheck', 'branche' => 'Handwerk – Kfz', 'monate' => [5, 6, 7],
            'betreff' => 'Mit gutem Gefühl in den Urlaub fahren',
            'text' => "{anrede},\n\nplanen Sie eine längere Fahrt? Wir sehen vorher nach Bremsen, Reifen, Beleuchtung und Flüssigkeiten. Melden Sie sich einfach, dann finden wir einen Termin."],
        'elektroanlage' => ['name' => 'Ältere Elektroanlage prüfen', 'branche' => 'Handwerk – Elektro', 'monate' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
            'betreff' => 'Wie alt ist Ihre Elektroanlage?',
            'text' => "{anrede},\n\nwenn Ihre Elektroanlage schon älter ist oder neue Geräte dazugekommen sind, sehen wir sie uns gern an. Sie erfahren, in welchem Zustand sie ist und ob wir etwas empfehlen. Möchten Sie einen Termin vereinbaren?"],
        'beleuchtung' => ['name' => 'Beleuchtung', 'branche' => 'Handwerk – Elektro', 'monate' => [9, 10, 11],
            'betreff' => 'Besseres Licht für die dunkle Jahreszeit',
            'text' => "{anrede},\n\ndie Tage werden kürzer. Wir beraten Sie gern zu Beleuchtung innen und außen, auch mit Bewegungsmelder. Gibt es bei Ihnen eine Stelle, die besser beleuchtet sein sollte?"],
        'wallbox' => ['name' => 'Wallbox', 'branche' => 'Handwerk – Elektro', 'monate' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
            'betreff' => 'Laden zu Hause oder im Betrieb',
            'text' => "{anrede},\n\ndenken Sie über ein Elektroauto nach oder haben Sie schon eines? Wir prüfen, ob Ihr Anschluss für eine Wallbox geeignet ist, und besprechen die nächsten Schritte. Haben Sie Interesse?"],
        'fassade' => ['name' => 'Fassade', 'branche' => 'Handwerk – Maler', 'monate' => [2, 3, 4],
            'betreff' => 'Fassade in diesem Jahr streichen?',
            'text' => "{anrede},\n\nim Frühjahr planen wir die Außenarbeiten für die warmen Monate. Wenn Ihre Fassade einen neuen Anstrich gebrauchen kann, sehen wir sie uns gern an. Sollen wir vorbeikommen?"],
        'innenraeume' => ['name' => 'Innenräume', 'branche' => 'Handwerk – Maler', 'monate' => [10, 11, 12, 1],
            'betreff' => 'Frische Farbe für Ihre Räume',
            'text' => "{anrede},\n\nder Winter eignet sich gut für Arbeiten in Innenräumen. Ob ein einzelnes Zimmer oder das ganze Büro: Wir beraten Sie zu Farben und Ablauf. Welche Räume haben Sie im Blick?"],
        'fenster_tueren' => ['name' => 'Fenster und Türen einstellen', 'branche' => 'Handwerk – Schreiner', 'monate' => [9, 10, 11],
            'betreff' => 'Schließen Ihre Fenster und Türen noch gut?',
            'text' => "{anrede},\n\nvor der kalten Jahreszeit lohnt sich ein Blick auf Fenster und Türen. Wir stellen Beschläge nach und prüfen die Dichtungen. Klemmt oder zieht es bei Ihnen irgendwo?"],
        'holz_aussen' => ['name' => 'Holz im Außenbereich', 'branche' => 'Handwerk – Schreiner', 'monate' => [3, 4, 5],
            'betreff' => 'Holz im Freien auffrischen',
            'text' => "{anrede},\n\nTerrasse, Zaun oder Haustür haben den Winter hinter sich. Wir sehen uns das Holz gern an und sagen Ihnen, ob Pflege genügt oder etwas auszubessern ist. Sollen wir einen Termin vereinbaren?"],
        'neutral' => ['name' => 'Eigener Anlass', 'branche' => '', 'monate' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
            'betreff' => 'Können wir Sie wieder unterstützen?',
            'text' => "{anrede},\n\nwir haben schon für Sie gearbeitet und möchten uns wieder melden. " . self::LUECKE . ' Wenn das für Sie interessant ist, antworten Sie einfach auf diese Mail.'],
    ];

    /**
     * Anlässe für die Branche: erst die der Jahreszeit, dann ganzjährige, dann unpassende, zuletzt der eigene Anlass.
     * @return array<string, array{name:string, branche:string, monate:list<int>, betreff:string, text:string, passend:bool}>
     */
    public static function fuer(string $branche, int $monat): array
    {
        $rang = [];
        $erg = [];
        foreach (self::ANLAESSE as $schluessel => $a) {
            if ($schluessel === 'neutral' || $a['branche'] === $branche) {
                $passend = in_array($monat, $a['monate'], true);
                $rang[$schluessel] = match (true) { $schluessel === 'neutral' => 3, !$passend => 2, count($a['monate']) === 12 => 1, default => 0 };
                $erg[$schluessel] = $a + ['passend' => $passend];
            }
        }
        uksort($erg, fn(string $a, string $b) => $rang[$a] <=> $rang[$b]);
        return $erg;
    }

    public static function nach(string $schluessel): ?array
    {
        return self::ANLAESSE[$schluessel] ?? null;
    }
}
