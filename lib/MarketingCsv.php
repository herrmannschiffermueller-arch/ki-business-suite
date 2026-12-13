<?php
declare(strict_types=1);

/**
 * Liest eine CSV-Liste für den Marketing-Import: Trennzeichen Semikolon, Komma oder Tabulator (aus der Kopfzeile
 * erkannt), UTF-8 (mit oder ohne BOM) oder Windows-1252 (Excel). Spalten werden über die Kopfzeile zugeordnet,
 * Pflicht ist eine Spalte für die E-Mail-Adresse.
 */
final class MarketingCsv
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ZEILEN = 2000;

    /** Erkannte Spaltennamen (klein, ohne Leer- und Sonderzeichen) => Feld */
    private const SPALTEN = [
        'email' => 'email', 'emailadresse' => 'email', 'mail' => 'email', 'emailaddress' => 'email',
        'vorname' => 'vorname', 'firstname' => 'vorname',
        'nachname' => 'nachname', 'name' => 'nachname', 'lastname' => 'nachname', 'familienname' => 'nachname',
        'firma' => 'firma', 'unternehmen' => 'firma', 'company' => 'firma', 'organisation' => 'firma', 'firmenname' => 'firma',
        'position' => 'position', 'funktion' => 'position', 'titel' => 'position', 'jobtitle' => 'position',
        'anrede' => 'anrede', 'salutation' => 'anrede',
        'telefon' => 'telefon', 'phone' => 'telefon', 'tel' => 'telefon',
    ];

    /** @return list<array<string,string>> Zeilen mit den Feldern email, vorname, nachname, firma, position, anrede, telefon */
    public static function lesen(string $inhalt): array
    {
        if (strlen($inhalt) > self::MAX_BYTES) {
            throw new EingabeFehler('Die CSV-Datei ist zu groß (höchstens 2 MB).');
        }
        $inhalt = preg_replace('/^\xEF\xBB\xBF/', '', $inhalt);
        if (!mb_check_encoding($inhalt, 'UTF-8')) {
            $inhalt = mb_convert_encoding($inhalt, 'UTF-8', 'Windows-1252');
        }
        $inhalt = str_replace(["\r\n", "\r"], "\n", trim($inhalt));
        if ($inhalt === '') {
            throw new EingabeFehler('Die CSV-Datei ist leer.');
        }
        $kopfzeile = strtok($inhalt, "\n");
        $trenner = ';';
        $max = -1;
        foreach ([';', ',', "\t"] as $t) {
            if (substr_count($kopfzeile, $t) > $max) {
                $max = substr_count($kopfzeile, $t);
                $trenner = $t;
            }
        }
        $h = fopen('php://memory', 'r+');
        fwrite($h, $inhalt);
        rewind($h);
        $kopf = fgetcsv($h, null, $trenner, '"', '');
        $zuordnung = [];
        foreach ((array)$kopf as $i => $name) {
            $schluessel = preg_replace('/[^a-z]/', '', strtr(mb_strtolower((string)$name), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']));
            if (isset(self::SPALTEN[$schluessel]) && !in_array(self::SPALTEN[$schluessel], $zuordnung, true)) {
                $zuordnung[$i] = self::SPALTEN[$schluessel];
            }
        }
        if (!in_array('email', $zuordnung, true)) {
            fclose($h);
            throw new EingabeFehler('In der Kopfzeile fehlt eine Spalte „E-Mail“ (erkannt werden außerdem Vorname, Nachname, Firma, Position, Anrede, Telefon).');
        }
        $zeilen = [];
        while (($z = fgetcsv($h, null, $trenner, '"', '')) !== false) {
            if ($z === [null] || implode('', $z) === '') {
                continue;
            }
            if (count($zeilen) >= self::MAX_ZEILEN) {
                fclose($h);
                throw new EingabeFehler('Höchstens ' . self::MAX_ZEILEN . ' Zeilen je Import.');
            }
            $zeile = array_fill_keys(array_unique(array_values(self::SPALTEN)), '');
            foreach ($zuordnung as $i => $feld) {
                $zeile[$feld] = trim((string)($z[$i] ?? ''));
            }
            $zeilen[] = $zeile;
        }
        fclose($h);
        return $zeilen;
    }
}
