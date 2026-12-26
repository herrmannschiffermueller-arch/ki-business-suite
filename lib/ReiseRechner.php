<?php
declare(strict_types=1);

/** Reisekosten: reine Berechnungen ohne Datenbank. Beträge immer in ganzen Cent. */
final class ReiseRechner
{
    /** Kostenarten der Posten (Schlüssel => Bezeichnung). */
    public const ARTEN = [
        'km_pkw' => 'Kilometergeld Pkw',
        'km_motor' => 'Kilometergeld anderes Motorfahrzeug',
        'bahn' => 'Bahn und Nahverkehr',
        'flug' => 'Flug',
        'taxi' => 'Taxi',
        'parken' => 'Parken und Maut',
        'verpflegung' => 'Verpflegungspauschale',
        'uebernachtung' => 'Übernachtung nach Beleg',
        'uebernachtung_pauschale' => 'Übernachtungspauschale',
        'nebenkosten' => 'Reisenebenkosten',
    ];

    /** Wie im Fahrtenbuch; „ohne Übernachtung“ macht aus einer Fahrt über Mitternacht eine eintägige. */
    public static function verpflegung(string $beginn, string $ende, bool $ohneUebernachtung, int $fruehstueck, int $mittag, int $abend, int $vma8, int $vma24): int
    {
        return Fahrtenbuch::verpflegung($beginn, $ende, $ohneUebernachtung, $fruehstueck, $mittag, $abend, $vma8, $vma24);
    }

    /** Was ein Posten nach einer Kürzung noch zählt. */
    public static function betrag(array $posten): int
    {
        return (int)($posten['gekuerzt_cent'] ?? $posten['betrag_cent']);
    }

    /** @return array{gesamt:int, firma:int, erstattbar:int, auszahlung:int, rueckzahlung:int} */
    public static function summen(array $posten, int $vorschuss): array
    {
        $gesamt = 0;
        $firma = 0;
        foreach ($posten as $p) {
            $gesamt += self::betrag($p);
            $firma += empty($p['firma_bezahlt']) ? 0 : self::betrag($p);
        }
        $erstattbar = $gesamt - $firma;
        return ['gesamt' => $gesamt, 'firma' => $firma, 'erstattbar' => $erstattbar,
            'auszahlung' => max(0, $erstattbar - $vorschuss), 'rueckzahlung' => max(0, $vorschuss - $erstattbar)];
    }

    /** Steueranteile eines Postens nach einer Kürzung: überschrieben, sonst anteilig. @return array<int,int> */
    public static function steuer(array $posten): array
    {
        $steuer = is_array($posten['steuer']) ? $posten['steuer'] : Reisen::steuerAus((string)$posten['steuer']);
        if (($posten['gekuerzt_cent'] ?? null) === null) {
            return $steuer;
        }
        if (($posten['gekuerzt_steuer'] ?? null) !== null) {
            return array_filter(Reisen::steuerAus((string)$posten['gekuerzt_steuer']));
        }
        return self::steuerKuerzen($steuer, (int)$posten['betrag_cent'], (int)$posten['gekuerzt_cent']);
    }

    /**
     * Senkt die Bruttoanteile je Steuersatz im Verhältnis neu/alt. Gerundet wird über die laufende Summe, damit die
     * Anteile zusammen nie über den neuen Betrag steigen.
     *
     * @param array<int,int> $steuer Steuersatz => Bruttoanteil
     * @return array<int,int>
     */
    public static function steuerKuerzen(array $steuer, int $alt, int $neu): array
    {
        $summe = 0;
        $vorher = 0;
        $ergebnis = [];
        foreach ($steuer as $satz => $anteil) {
            $summe += $anteil;
            $bis = $alt > 0 ? (int)round($summe * $neu / $alt) : 0;
            if ($bis > $vorher) {
                $ergebnis[$satz] = $bis - $vorher;
            }
            $vorher = $bis;
        }
        return $ergebnis;
    }
}
