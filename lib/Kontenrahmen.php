<?php
declare(strict_types=1);

/**
 * Kontenrahmen der FIBU je Organisation (kbs_organisationen.kontenrahmen): SKR03 (Prozessgliederung) oder SKR04
 * (Abschlussgliederung). Gewählt beim Start der FIBU bzw. bei der Registrierung; wechseln lässt er sich nur, solange
 * nichts gebucht ist. Alles, was von den Kontonummern abhängt, steht hier: Kontenplan, GuV- und Bilanzgliederung,
 * liquide Mittel, Konten für Rechnungsbuchungen, erlaubte Arten je Kontenklasse und Sachkonten der EÜR-Kategorien.
 *
 * Gliederungsbereiche: [[von, bis], …] (vierstellige Kontonummern), optional mit Kontoart als Filter – im SKR03
 * liegen z. B. Vermögen und Verbindlichkeiten gemeinsam in den Klassen 0 und 1.
 */
final class Kontenrahmen
{
    public const STANDARD = 'skr04';

    public const NAMEN = ['skr03' => 'SKR03', 'skr04' => 'SKR04'];

    public const BESCHREIBUNG = [
        'skr03' => 'Prozessgliederung – verbreitet bei Handwerk, Handel und Dienstleistern.',
        'skr04' => 'Abschlussgliederung nach Bilanz und GuV – verbreitet bei Kapitalgesellschaften.',
    ];

    /** [Titel, Bereiche, Kontoart (Filter), ertrag|aufwand] */
    private const GUV = [
        'skr04' => [
            ['Umsatzerlöse und sonstige Erträge', [['4000', '4999']], null, 'ertrag'],
            ['Materialaufwand', [['5000', '5999']], null, 'aufwand'],
            ['Betriebliche Aufwendungen', [['6000', '6999']], null, 'aufwand'],
            ['Erträge aus Beteiligungen und Zinsen', [['7000', '7299']], null, 'ertrag'],
            ['Zinsen und ähnliche Aufwendungen', [['7300', '7599']], null, 'aufwand'],
            ['Steuern vom Einkommen und Ertrag', [['7600', '7999']], null, 'aufwand'],
        ],
        'skr03' => [
            ['Umsatzerlöse und sonstige Erträge', [['8000', '8999'], ['2500', '2599'], ['2660', '2999']], 'ertrag', 'ertrag'],
            ['Materialaufwand', [['3000', '3999']], 'aufwand', 'aufwand'],
            ['Betriebliche Aufwendungen', [['4000', '4999'], ['2000', '2099'], ['2150', '2199'], ['2300', '2499']], 'aufwand', 'aufwand'],
            ['Erträge aus Beteiligungen und Zinsen', [['2600', '2659']], 'ertrag', 'ertrag'],
            ['Zinsen und ähnliche Aufwendungen', [['2100', '2149']], 'aufwand', 'aufwand'],
            ['Steuern vom Einkommen und Ertrag', [['2200', '2299']], 'aufwand', 'aufwand'],
        ],
    ];

    /** [Titel, Bereiche, Kontoart (Filter)] */
    private const AKTIVA = [
        'skr04' => [['A. Anlagevermögen', [['0000', '0999']], null], ['B. Umlaufvermögen', [['1000', '1999']], null]],
        'skr03' => [
            ['A. Anlagevermögen', [['0000', '0599']], 'aktiv'],
            ['B. Umlaufvermögen', [['1000', '1599'], ['3970', '3999'], ['7000', '7999']], 'aktiv'],
            ['C. Rechnungsabgrenzung', [['0980', '0989']], 'aktiv'],
        ],
    ];

    private const PASSIVA = [
        'skr04' => [['A. Eigenkapital', [['2000', '2999']], null], ['B. Rückstellungen', [['3000', '3099']], null], ['C. Verbindlichkeiten', [['3100', '3999']], null]],
        'skr03' => [
            ['A. Eigenkapital', [['0800', '0899'], ['1800', '1999']], 'passiv'],
            ['B. Rückstellungen', [['0950', '0979']], 'passiv'],
            ['C. Verbindlichkeiten', [['0600', '0799'], ['1600', '1799']], 'passiv'],
            ['D. Rechnungsabgrenzung', [['0990', '0999']], 'passiv'],
        ],
    ];

    /** Kasse und Bank: [von, bis] */
    private const LIQUIDE = ['skr04' => ['1600', '1899'], 'skr03' => ['1000', '1299']];

    /** Privatkonten (Entnahmen, Einlagen, Privatsteuern): [von, bis] */
    private const PRIVAT = ['skr04' => ['2100', '2199'], 'skr03' => ['1800', '1899']];

    /** Konten für automatische Buchungen (Rechnung gestellt und bezahlt, Fahrtenbuch, Lohnbuchung der App Personal). */
    private const KONTEN = [
        'skr04' => ['bank' => '1800', 'forderungen' => '1200', 'erloese19' => '4400', 'erloese7' => '4300', 'erloese' => '4200', 'kasse' => '1600',
            'reise_unternehmer' => '6670', 'reise_arbeitnehmer' => '6650', 'privateinlage' => '2180', 'kapital' => '2010', 'gewinnvortrag' => '2970', 'verlustvortrag' => '2978', 'verb_lohn' => '3720', 'verb_reise' => '3500', 'forderung_personal' => '1340',
            'gehaelter' => '6020', 'soziale_abgaben' => '6110', 'verb_lohnsteuer' => '3730', 'verb_sv' => '3740'],
        'skr03' => ['bank' => '1200', 'forderungen' => '1400', 'erloese19' => '8400', 'erloese7' => '8300', 'erloese' => '8200', 'kasse' => '1000',
            'reise_unternehmer' => '4670', 'reise_arbeitnehmer' => '4660', 'privateinlage' => '1890', 'kapital' => '0880', 'gewinnvortrag' => '0860', 'verlustvortrag' => '0868', 'verb_lohn' => '1740', 'verb_reise' => '1700', 'forderung_personal' => '1530',
            'gehaelter' => '4120', 'soziale_abgaben' => '4130', 'verb_lohnsteuer' => '1741', 'verb_sv' => '1742'],
    ];

    /** Erlaubte Kontoarten je Kontenklasse (erste Ziffer). */
    private const ARTEN_JE_KLASSE = [
        'skr04' => [0 => ['aktiv'], 1 => ['aktiv'], 2 => ['passiv'], 3 => ['passiv'], 4 => ['ertrag'],
            5 => ['aufwand'], 6 => ['aufwand'], 7 => ['ertrag', 'aufwand'], 9 => ['neutral']],
        'skr03' => [0 => ['aktiv', 'passiv'], 1 => ['aktiv', 'passiv'], 2 => ['aufwand', 'ertrag'], 3 => ['aufwand', 'aktiv'],
            4 => ['aufwand'], 7 => ['aktiv'], 8 => ['ertrag'], 9 => ['neutral']],
    ];

    /** Sachkonten der Standard-Kategorien der EÜR (Fibu::EUER_KATEGORIEN): Name => [SKR03, SKR04]. */
    public const EUER_KONTEN = [
        'Umsatzerlöse' => ['8400', '4400'],
        'Umsatzsteuer-Erstattung' => ['1780', '3820'],
        'Umsatzsteuer-Zahlung ans Finanzamt' => ['1780', '3820'],
        'Sonstige Erlöse' => ['2700', '4830'],
        'Erlöse aus Anlagenverkäufen' => ['2720', '4900'],
        'Zinserträge' => ['2650', '7100'],
        'Wareneinkauf und Material' => ['3400', '5400'],
        'Fremdleistungen' => ['3100', '5900'],
        'Personalkosten' => ['4100', '6000'],
        'Raumkosten' => ['4210', '6310'],
        'Telefon und Internet' => ['4920', '6805'],
        'Software und IT' => ['4964', '6837'],
        'Bürobedarf' => ['4930', '6815'],
        'Reisekosten' => ['4670', '6670'],
        'Kfz-Kosten' => ['4500', '6500'],
        'Werbung und Marketing' => ['4600', '6600'],
        'Fortbildung' => ['4945', '6821'],
        'Versicherungen und Beiträge' => ['4360', '6400'],
        'Rechts- und Beratungskosten' => ['4950', '6825'],
        'Bankgebühren' => ['4970', '6855'],
        'Geringwertige Wirtschaftsgüter' => ['4855', '6260'],
        'Sonstige Ausgaben' => ['4900', '6300'],
    ];

    /** Gültiger Schlüssel aus einer Eingabe; unbekannt = null. */
    public static function pruefen(?string $wert): ?string
    {
        $wert = strtolower(trim((string)$wert));
        return isset(self::NAMEN[$wert]) ? $wert : null;
    }

    /** Kontenrahmen einer Organisationszeile (Standard SKR04 für ältere Zeilen ohne Spalte). */
    public static function vonOrg(array $org): string
    {
        return self::pruefen($org['kontenrahmen'] ?? null) ?? self::STANDARD;
    }

    /** Kontenrahmen einer Organisation aus der Datenbank. */
    public static function fuerOrgId(PDO $pdo, int $orgId): string
    {
        $stmt = $pdo->prepare('SELECT kontenrahmen FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$orgId]);
        return self::pruefen((string)$stmt->fetchColumn()) ?? self::STANDARD;
    }

    public static function name(string $rahmen): string
    {
        return self::NAMEN[$rahmen] ?? self::NAMEN[self::STANDARD];
    }

    /** Kontenplan: Liste von [nummer, bezeichnung, art, ust_schluessel]. */
    public static function konten(string $rahmen): array
    {
        return require __DIR__ . '/' . ($rahmen === 'skr03' ? 'skr03.php' : 'skr04.php');
    }

    public static function guv(string $rahmen): array
    {
        return self::GUV[$rahmen] ?? self::GUV[self::STANDARD];
    }

    public static function aktiva(string $rahmen): array
    {
        return self::AKTIVA[$rahmen] ?? self::AKTIVA[self::STANDARD];
    }

    public static function passiva(string $rahmen): array
    {
        return self::PASSIVA[$rahmen] ?? self::PASSIVA[self::STANDARD];
    }

    /** Bereich der liquiden Mittel (Kasse und Bank) als [von, bis]. */
    public static function liquide(string $rahmen): array
    {
        return self::LIQUIDE[$rahmen] ?? self::LIQUIDE[self::STANDARD];
    }

    /** Privatkonten als [von, bis]. */
    public static function privat(string $rahmen): array
    {
        return self::PRIVAT[$rahmen] ?? self::PRIVAT[self::STANDARD];
    }

    /** Kassenkonten (Kasse und Nebenkassen) als [von, bis]. */
    public static function kassenBereich(string $rahmen): array
    {
        $kasse = self::konto($rahmen, 'kasse');
        return [$kasse, substr($kasse, 0, 2) . '99'];
    }

    /** Kontonummer für bank, kasse, erloese19, erloese7, erloese (ohne USt) sowie die Konten des Fahrtenbuchs. */
    public static function konto(string $rahmen, string $zweck): string
    {
        return (self::KONTEN[$rahmen] ?? self::KONTEN[self::STANDARD])[$zweck];
    }

    public static function artenJeKlasse(string $rahmen): array
    {
        return self::ARTEN_JE_KLASSE[$rahmen] ?? self::ARTEN_JE_KLASSE[self::STANDARD];
    }

    /** Sachkonto einer EÜR-Kategorie im Kontenrahmen oder null. */
    public static function euerKonto(string $rahmen, string $kategorie): ?string
    {
        return isset(self::EUER_KONTEN[$kategorie]) ? self::EUER_KONTEN[$kategorie][$rahmen === 'skr03' ? 0 : 1] : null;
    }
}
