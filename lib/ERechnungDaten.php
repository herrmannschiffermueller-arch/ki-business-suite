<?php
declare(strict_types=1);

/** Stammdatenstand einer E-Rechnung und ihre Pflichtangaben. Reine Funktionen ohne Datenbank. */
final class ERechnungDaten
{
    private const ORG = '(Einstellungen → Organisation)';
    private const KONTAKT = '(Kontakte → Empfänger)';
    private const RECHNUNG = '(Rechnung)';

    /** Erhält der Empfänger E-Rechnungen? Bei Personen mit Firma zählt die Firma; eine Leitweg-ID schaltet ein. */
    public static function erhaelt(?array $kontakt, ?array $firma): bool
    {
        $traeger = $firma ?? $kontakt;
        return $traeger !== null && (!empty($traeger['erechnung']) || trim((string)($traeger['leitweg_id'] ?? '')) !== '');
    }

    /** Absender- und Empfängerdaten, wie sie an der Rechnung festgehalten werden. $firma: Firma einer Person, sonst null. */
    public static function stand(array $org, ?array $kontakt, ?array $firma, string $mail): array
    {
        $w = static fn(?array $a, string $k): string => trim((string)($a[$k] ?? ''));
        $verkaeufer = [];
        foreach (['name', 'strasse', 'plz', 'ort', 'ust_id', 'steuernummer', 'telefon', 'email', 'iban', 'bic', 'handelsregister', 'bank', 'website', 'geschaeftsfuehrung'] as $k) {
            $verkaeufer[$k] = $w($org, $k);
        }
        $verkaeufer['land'] = Laender::iso($w($org, 'land')) ?? '';
        $verkaeufer['kontakt'] = $verkaeufer['geschaeftsfuehrung'] ?: $verkaeufer['name'];

        $person = $kontakt !== null && $kontakt['typ'] === 'person' ? trim(implode(' ', array_filter([$w($kontakt, 'anrede'), $w($kontakt, 'vorname'), $w($kontakt, 'nachname')]))) : '';
        $ort = static fn(string $k): string => $w($kontakt, $k) ?: $w($firma, $k);
        $kaeufer = [
            'name' => $firma !== null ? $w($firma, 'firmenname') : ($person !== '' ? $person : $w($kontakt, 'firmenname')),
            'zusatz' => $firma !== null ? $person : '',
            'strasse' => $ort('strasse'), 'plz' => $ort('plz'), 'ort' => $ort('ort'),
            'land' => $kontakt === null ? '' : (Laender::iso($ort('land')) ?? ''),
            'ust_id' => $w($firma, 'ust_id') ?: $w($kontakt, 'ust_id'),
            'email' => trim($mail),
        ];
        return ['verkaeufer' => $verkaeufer, 'kaeufer' => $kaeufer, 'leitweg_id' => $w($firma ?? $kontakt, 'leitweg_id'),
            'kleinunternehmer' => (int)($org['kleinunternehmer'] ?? 0) === 1];
    }

    /**
     * Fehlende Pflichtangaben eines Belegs (Aufbau wie ERechnungXml::erzeugen(), zusätzlich leistungsdatum).
     * @return list<string>
     */
    public static function fehlt(array $beleg): array
    {
        $v = $beleg['verkaeufer'];
        $k = $beleg['kaeufer'];
        $fehlt = [];
        foreach (['name' => 'Name', 'strasse' => 'Straße', 'plz' => 'PLZ', 'ort' => 'Ort', 'land' => 'Land', 'telefon' => 'Telefon', 'email' => 'E-Mail', 'iban' => 'IBAN'] as $f => $n) {
            if ($v[$f] === '') {
                $fehlt[] = $n . ' ' . self::ORG;
            }
        }
        if ($v['ust_id'] === '' && $v['steuernummer'] === '') {
            $fehlt[] = 'Steuernummer oder USt-IdNr. ' . self::ORG;
        }
        foreach (['name' => 'Name', 'strasse' => 'Straße', 'plz' => 'PLZ', 'ort' => 'Ort', 'land' => 'Land', 'email' => 'E-Mail-Adresse'] as $f => $n) {
            if ($k[$f] === '') {
                $fehlt[] = $n . ' des Empfängers ' . self::KONTAKT;
            }
        }
        $mitNull = in_array(0, array_map(static fn($p) => (int)$p['ust_satz'], $beleg['positionen']), true);
        if ($mitNull && !$beleg['kleinunternehmer']) {
            $grund = $beleg['ust0']['grund'];
            if ($grund === '') {
                $fehlt[] = 'Grund für 0 % Umsatzsteuer ' . self::RECHNUNG;
            } elseif ($grund === 'par4' && trim((string)$beleg['ust0']['paragraf']) === '') {
                $fehlt[] = 'Nummer zu § 4 UStG ' . self::RECHNUNG;
            } elseif (($grund === 'reverse' || $grund === 'ig') && $k['ust_id'] === '') {
                $fehlt[] = 'USt-IdNr. des Empfängers ' . self::KONTAKT;
            }
            if (in_array($grund, ['ig', 'ausfuhr'], true) && $v['ust_id'] === '') {
                $fehlt[] = 'USt-IdNr. ' . self::ORG;
            }
            if ($grund === 'nicht_steuerbar' && $v['steuernummer'] === '') {
                $fehlt[] = 'Steuernummer ' . self::ORG;
            }
        }
        if (trim((string)($beleg['leistungsdatum'] ?? '')) !== '' && empty($beleg['leistung_von'])) {
            $fehlt[] = 'Leistungszeitraum „' . $beleg['leistungsdatum'] . '“ als Datum ' . self::RECHNUNG;
        }
        return $fehlt;
    }

    /** Füllt in $alt nur leere Angaben aus $neu; Vorhandenes bleibt. */
    public static function ergaenzen(array $alt, array $neu): array
    {
        foreach ($neu as $k => $wert) {
            if (is_array($wert)) {
                $alt[$k] = self::ergaenzen((array)($alt[$k] ?? []), $wert);
            } elseif (!array_key_exists($k, $alt) || $alt[$k] === '') {
                $alt[$k] = $wert;
            }
        }
        return $alt;
    }
}
