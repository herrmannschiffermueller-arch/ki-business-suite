<?php
declare(strict_types=1);

/** Schreibt Termine des Suite-Kalenders (Stammdatensätze aus Termine::sichtbare()) als iCalendar-Datei (RFC 5545). */
final class IcalSchreiber
{
    private const ZONE = [
        'BEGIN:VTIMEZONE', 'TZID:Europe/Berlin',
        'BEGIN:DAYLIGHT', 'TZOFFSETFROM:+0100', 'TZOFFSETTO:+0200', 'TZNAME:CEST', 'DTSTART:19700329T020000', 'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU', 'END:DAYLIGHT',
        'BEGIN:STANDARD', 'TZOFFSETFROM:+0200', 'TZOFFSETTO:+0100', 'TZNAME:CET', 'DTSTART:19701025T030000', 'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU', 'END:STANDARD',
        'END:VTIMEZONE',
    ];

    public static function datei(array $termine, string $host = 'ki-business-suite'): string
    {
        $zeilen = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//HSC-SA//KI Business Suite//DE', 'CALSCALE:GREGORIAN', ...self::ZONE];
        $stempel = gmdate('Ymd\THis\Z');
        foreach ($termine as $t) {
            $start = new DateTimeImmutable($t['start_am']);
            $ende = new DateTimeImmutable($t['ende_am']);
            $ganz = (int)$t['ganztags'] === 1;
            $zeit = static fn(string $name, DateTimeImmutable $z): string => $ganz ? "$name;VALUE=DATE:" . $z->format('Ymd') : "$name;TZID=Europe/Berlin:" . $z->format('Ymd\THis');
            array_push($zeilen, 'BEGIN:VEVENT', 'UID:termin-' . (int)$t['id'] . '@' . $host, 'DTSTAMP:' . $stempel, $zeit('DTSTART', $start));
            if ($ende > $start) {
                $zeilen[] = $zeit('DTEND', $ende);
            }
            if ($t['serie'] !== '') {
                $zeilen[] = 'RRULE:' . self::regel((string)$t['serie'], $start, $t['serie_bis'], $ganz);
                foreach (array_filter(explode(',', (string)$t['ausfall'])) as $tag) {
                    $zeilen[] = $zeit('EXDATE', new DateTimeImmutable($tag . ' ' . $start->format('H:i:s')));
                }
            }
            $zeilen[] = 'SUMMARY:' . self::text($t['titel']);
            foreach (['LOCATION' => $t['ort'], 'DESCRIPTION' => $t['notiz']] as $name => $wert) {
                if ((string)$wert !== '') {
                    $zeilen[] = "$name:" . self::text((string)$wert);
                }
            }
            $zeilen[] = 'END:VEVENT';
        }
        $zeilen[] = 'END:VCALENDAR';
        return implode('', array_map(self::falten(...), $zeilen));
    }

    private static function regel(string $serie, DateTimeImmutable $start, ?string $bis, bool $ganz): string
    {
        $regel = match ($serie) {
            'taeglich' => 'FREQ=DAILY',
            'woechentlich' => 'FREQ=WEEKLY',
            'zweiwoechentlich' => 'FREQ=WEEKLY;INTERVAL=2',
            'monatlich' => 'FREQ=MONTHLY',
            'jaehrlich' => 'FREQ=YEARLY',
        };
        // Fehlt der Tag (31. im April, 29.02.), gilt wie in der Suite der letzte vorhandene Tag des Monats
        $tag = (int)$start->format('j');
        if (($serie === 'monatlich' && $tag > 28) || ($serie === 'jaehrlich' && $start->format('md') === '0229')) {
            $regel .= ($serie === 'jaehrlich' ? ';BYMONTH=2' : '') . ';BYMONTHDAY=' . implode(',', range(28, $tag)) . ';BYSETPOS=-1';
        }
        if ($bis !== null && $bis !== '') {
            $ende = new DateTimeImmutable("$bis 23:59:59");
            // Mit Zeitzone verlangt der Standard das Ende in UTC
            $regel .= ';UNTIL=' . ($ganz ? $ende->format('Ymd') : $ende->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z'));
        }
        return $regel;
    }

    private static function text(string $wert): string
    {
        return strtr($wert, ['\\' => '\\\\', ';' => '\;', ',' => '\,', "\r\n" => '\n', "\n" => '\n', "\r" => '\n']);
    }

    /** Zeilen nach höchstens 75 Oktetten umbrechen, ohne ein Zeichen zu teilen; Fortsetzungen beginnen mit einem Leerzeichen. */
    private static function falten(string $zeile): string
    {
        $aus = '';
        $platz = 75;
        while (strlen($zeile) > $platz) {
            $teil = mb_strcut($zeile, 0, $platz, 'UTF-8');
            $aus .= $teil . "\r\n ";
            $zeile = substr($zeile, strlen($teil));
            $platz = 74;
        }
        return $aus . $zeile . "\r\n";
    }
}
