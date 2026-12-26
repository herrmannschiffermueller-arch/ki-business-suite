<?php
declare(strict_types=1);

/**
 * Angaben zum Rechnungssteller der KI Business Suite (Betreiber) für AGB und Plattform-Abrechnung: Name, Anschrift,
 * Bankverbindung und Zahlungsziel. Früher ging hier eine Rechnung als PDF mit der Registrierungsmail hinaus; seit der
 * Plattform-Abrechnung kommt die erste Rechnung mit dem Vertragsstart (PlattformAbrechnung::vertragsstart()).
 *
 * Die Angaben kommen aus config.php (RECHNUNG_BETREIBER, siehe config.example.php). Ist die Konstante definiert,
 * gelten für Name, Kontoinhaber und IBAN keine Vorgaben; sonst gelten die Angaben unten.
 */
final class RegistrierungsRechnung
{
    public const ZAHLUNGSZIEL_TAGE = 14;

    /** Vorgaben für den Rechnungssteller, solange RECHNUNG_BETREIBER nicht definiert ist. */
    public const BETREIBER = [
        'name' => 'Herrmann Schiffermüller',
        'zusatz' => 'KI Business Suite',
        'strasse' => '',
        'plz_ort' => '',
        'email' => '',
        'steuernummer' => '',
        'ust_id' => '',
        'kontoinhaber' => 'Herrmann Schiffermüller',
        'iban' => 'DE03765600600008940649',
        'bic' => '',
        'bank' => '',
    ];

    /** Rechnungssteller: Vorgaben, ergänzt um RECHNUNG_BETREIBER aus config.php. */
    public static function betreiber(): array
    {
        $konfig = defined('RECHNUNG_BETREIBER') && is_array(constant('RECHNUNG_BETREIBER')) ? constant('RECHNUNG_BETREIBER') : [];
        $b = self::BETREIBER;
        // Eine eigene Angabe des Betreibers ersetzt die Person vollständig: nichts aus den Vorgaben auffüllen.
        if (defined('RECHNUNG_BETREIBER')) {
            $b = array_merge($b, ['name' => '', 'kontoinhaber' => '', 'iban' => '']);
        }
        foreach ($konfig as $k => $v) {
            if (array_key_exists($k, $b) && is_string($v) && trim($v) !== '') {
                $b[$k] = trim($v);
            }
        }
        $b['iban'] = strtoupper(str_replace(' ', '', $b['iban']));
        return $b;
    }

    /** IBAN in Vierergruppen. */
    public static function ibanText(string $iban): string
    {
        return trim(chunk_split(strtoupper(str_replace(' ', '', $iban)), 4, ' '));
    }
}
