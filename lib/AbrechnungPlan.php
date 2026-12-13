<?php
declare(strict_types=1);

/**
 * Rechenregeln der Plattform-Abrechnung (Rechnungen des Betreibers an seine Klienten): Zeiträume und Beträge, ohne
 * Datenbank. Daten sind Zeichenketten „JJJJ-MM-TT“, Beträge Cent. Jahrestage und Monatsschritte werden wie bei der
 * Kündigung auf den Monatsletzten geklemmt (Kuendigung::plusMonate()), immer vom Ausgangstag aus gerechnet; ein
 * Laufzeitjahr ab dem 29.02. endet in Nicht-Schaltjahren am 28.02. (jahresAnfang()).
 */
final class AbrechnungPlan
{
    /** Rabatt auf den Nettobetrag jeder Jahres- und Zusatzrechnung. */
    public const RABATT_PROZENT = 5;

    /** Der 1. des Folgemonats, auch wenn $datum selbst ein 1. ist. */
    public static function naechsterErster(string $datum): string
    {
        return self::tag($datum)->modify('first day of next month')->format('Y-m-d');
    }

    /** $datum selbst, wenn es ein 1. ist, sonst der nächste 1. */
    public static function ersterAb(string $datum): string
    {
        return self::tag($datum)->format('d') === '01' ? $datum : self::naechsterErster($datum);
    }

    /** Anzahl ganzer Monate, gezählt ab $von, die bis einschließlich $bis abgelaufen sind. */
    public static function volleMonate(string $von, string $bis): int
    {
        $start = self::tag($von);
        $danach = self::tag($bis)->modify('+1 day');
        $monate = 0;
        while (Kuendigung::plusMonate($start, $monate + 1) <= $danach) {
            $monate++;
        }
        return $monate;
    }

    /**
     * Restmonate eines berechneten Zeitraums nach dem Vertragsende (Gutschrift bei Kündigung): gezählt auf dem Raster,
     * nach dem der Zeitraum berechnet wurde (Monat k beginnt am $von + k Monate, k < $monate). Ein Monat, der am oder
     * vor dem Vertragsende beginnt, gilt als genutzt (angebrochene Monate werden nicht erstattet); endet der Vertrag vor
     * dem Zeitraum, sind es alle $monate – nie mehr, auch wenn der Zeitraum gratis Resttage hat (Zusatzrechnung).
     */
    public static function restMonate(string $von, int $monate, string $vertragsende): int
    {
        $start = self::tag($von);
        self::tag($vertragsende);
        $genutzt = 0;
        while ($genutzt < $monate && Kuendigung::plusMonate($start, $genutzt)->format('Y-m-d') <= $vertragsende) {
            $genutzt++;
        }
        return max(0, $monate - $genutzt);
    }

    /**
     * Das Laufzeitjahr (12 Monate ab dem Anker), in dem $tag liegt; vor dem Anker das erste.
     *
     * @return array{von:string, bis:string}
     */
    public static function laufzeit(string $anker, string $tag): array
    {
        $start = self::tag($anker);
        $stichtag = self::tag($tag);
        $jahr = 0;
        while (self::jahresAnfang($start, $jahr + 1) <= $stichtag) {
            $jahr++;
        }
        return [
            'von' => self::jahresAnfang($start, $jahr)->format('Y-m-d'),
            'bis' => self::jahresAnfang($start, $jahr + 1)->modify('-1 day')->format('Y-m-d'),
        ];
    }

    /**
     * Erster Tag des Laufzeitjahres Nr. $jahr (0 = Anker). Gibt es den Jahrestag nicht (Anker am 29.02.), ist der
     * geklemmte 28.02. wie in Kuendigung::vertragsende() noch der letzte Tag des laufenden Jahres; das neue beginnt am 01.03.
     */
    private static function jahresAnfang(DateTimeImmutable $anker, int $jahr): DateTimeImmutable
    {
        $tag = Kuendigung::plusMonate($anker, 12 * $jahr);
        return $tag->format('d') === $anker->format('d') ? $tag : $tag->modify('+1 day');
    }

    /**
     * Frühester erster Tag eines Zeitraums, der berechnet wird: nicht vor dem Vertragsbeginn und nicht vor dem Start der
     * Abrechnung. Monatliche Bestandskunden (Beginn vor dem Start) haben mit der alten Erstrechnung schon den ersten
     * Vertragsmonat bezahlt. $ersterBezahlt: Registrierung vor dem Start ohne Testzeitraum, freigeschaltet erst ab dem
     * Start – die alte Erstrechnung bei der Registrierung hat den ersten Zeitraum schon berechnet (jährlich 12 Monate,
     * monatlich einen Monat ab Vertragsbeginn; monatsBeginne() rundet auf den folgenden 1. auf). Gilt nur, solange noch
     * kein Wechsel der Zahlungsweise wirkt (danach liegt $abrechnungAb nach dem Beginn).
     */
    public static function untergrenze(string $abrechnungAb, string $beginn, string $zahlungsweise, bool $ersterBezahlt = false): string
    {
        if ($beginn >= $abrechnungAb) {
            if (!$ersterBezahlt) {
                return $beginn;
            }
            return $zahlungsweise === 'monatlich'
                ? Kuendigung::plusMonate(self::tag($beginn), 1)->format('Y-m-d')
                : self::jahresAnfang(self::tag($beginn), 1)->format('Y-m-d');
        }
        if ($zahlungsweise !== 'monatlich') {
            return $abrechnungAb;
        }
        return max($abrechnungAb, Kuendigung::plusMonate(self::tag($beginn), 1)->format('Y-m-d'));
    }

    /**
     * Die Monatsersten von der Untergrenze bis heute (beide einschließlich).
     *
     * @return list<string>
     */
    public static function monatsBeginne(string $untergrenze, string $heute): array
    {
        $beginne = [];
        for ($tag = self::ersterAb($untergrenze); $tag <= $heute; $tag = self::naechsterErster($tag)) {
            $beginne[] = $tag;
        }
        return $beginne;
    }

    /**
     * Der Anker und seine Jahrestage, soweit sie zwischen Untergrenze und heute liegen (beide einschließlich).
     *
     * @return list<string>
     */
    public static function jahresBeginne(string $anker, string $untergrenze, string $heute): array
    {
        $start = self::tag($anker);
        $beginne = [];
        for ($jahr = 0; ($tag = self::jahresAnfang($start, $jahr)->format('Y-m-d')) <= $heute; $jahr++) {
            if ($tag >= $untergrenze) {
                $beginne[] = $tag;
            }
        }
        return $beginne;
    }

    /**
     * Betrag eines Zeitraums aus den Positionen [Preis-Schlüssel, Bezeichnung, Cent je Monat]; bei jährlicher Zahlung
     * mit Rabatt, kaufmännisch gerundet.
     *
     * @return array{summe:int, rabatt:int, netto:int}
     */
    public static function betrag(array $positionen, int $monate, bool $jaehrlich): array
    {
        $summe = 0;
        foreach ($positionen as [, , $cent]) {
            $summe += (int)$cent * $monate;
        }
        $rabatt = $jaehrlich ? (int)round($summe * self::RABATT_PROZENT / 100) : 0;
        return ['summe' => $summe, 'rabatt' => $rabatt, 'netto' => $summe - $rabatt];
    }

    private static function tag(string $datum): DateTimeImmutable
    {
        $tag = DateTimeImmutable::createFromFormat('!Y-m-d', $datum, new DateTimeZone('UTC'));
        if ($tag === false || $tag->format('Y-m-d') !== $datum) {
            throw new InvalidArgumentException('Ungültiges Datum: ' . $datum);
        }
        return $tag;
    }
}
