<?php
declare(strict_types=1);

/**
 * Liest Termine eines Zeitraums aus einer iCalendar-Datei (RFC 5545), wie sie Google, Outlook, iCloud oder Nextcloud als
 * Kalender-Adresse anbieten. Unterstützt Zeitzonen (auch die Windows-Namen von Outlook), ganztägige und mehrtägige
 * Termine, Serien (täglich, wöchentlich, monatlich, jährlich) mit Ausnahmen und abgesagte Termine.
 */
final class IcalLeser
{
    public const MAX_TERMINE = 500;
    private const MAX_PERIODEN = 20000;
    private const TAGE = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];
    private const WINDOWS_ZONEN = [
        'W. Europe Standard Time' => 'Europe/Berlin', 'Romance Standard Time' => 'Europe/Paris', 'GMT Standard Time' => 'Europe/London',
        'Central Europe Standard Time' => 'Europe/Budapest', 'Central European Standard Time' => 'Europe/Warsaw', 'GTB Standard Time' => 'Europe/Bucharest',
        'FLE Standard Time' => 'Europe/Kyiv', 'Turkey Standard Time' => 'Europe/Istanbul', 'Russian Standard Time' => 'Europe/Moscow',
        'Eastern Standard Time' => 'America/New_York', 'Central Standard Time' => 'America/Chicago', 'Mountain Standard Time' => 'America/Denver',
        'Pacific Standard Time' => 'America/Los_Angeles', 'India Standard Time' => 'Asia/Kolkata', 'China Standard Time' => 'Asia/Shanghai',
        'Tokyo Standard Time' => 'Asia/Tokyo', 'Arabian Standard Time' => 'Asia/Dubai', 'UTC' => 'UTC',
    ];

    /**
     * Termine, die den Zeitraum [$von, $bis) berühren, in der Zeitzone $zone.
     *
     * @return list<array{titel:string, ort:string, start:DateTimeImmutable, ende:DateTimeImmutable, ganztags:bool}>
     */
    public static function termine(string $ics, DateTimeImmutable $von, DateTimeImmutable $bis, DateTimeZone $zone): array
    {
        $reihen = [];
        foreach (self::ereignisse($ics) as $i => $e) {
            $uid = $e['UID'][0]['wert'] ?? "ohne-$i";
            $art = isset($e['RECURRENCE-ID']) ? 'ausnahmen' : 'haupt';
            $reihen[$uid][$art][] = $e;
        }
        $ergebnis = [];
        $nimm = static function (array $e, DateTimeImmutable $start, int $sekunden, int $tage, bool $ganztags) use (&$ergebnis, $von, $bis, $zone): void {
            $ende = $ganztags ? $start->modify("+$tage days") : (new DateTimeImmutable('@' . ($start->getTimestamp() + $sekunden)))->setTimezone($start->getTimezone());
            if ($start >= $bis || !($ende > $von || $start >= $von) || count($ergebnis) >= self::MAX_TERMINE) {
                return;
            }
            $ergebnis[] = ['titel' => self::text($e['SUMMARY'][0]['wert'] ?? '') ?: '(ohne Titel)', 'ort' => self::text($e['LOCATION'][0]['wert'] ?? ''),
                'start' => $ganztags ? $start : $start->setTimezone($zone), 'ende' => $ganztags ? $ende : $ende->setTimezone($zone), 'ganztags' => $ganztags];
        };
        foreach ($reihen as $reihe) {
            $ersetzt = [];
            foreach ($reihe['ausnahmen'] ?? [] as $e) {
                $alt = self::zeitpunkt($e['RECURRENCE-ID'][0], $zone);
                if ($alt !== null) {
                    $ersetzt[$alt[0]->getTimestamp()] = true;
                }
                if (($zeit = self::dauer($e, $zone)) !== null && !self::abgesagt($e)) {
                    $nimm($e, ...$zeit);
                }
            }
            foreach ($reihe['haupt'] ?? [] as $e) {
                if (self::abgesagt($e) || ($zeit = self::dauer($e, $zone)) === null) {
                    continue;
                }
                [$start, $sekunden, $tage, $ganztags] = $zeit;
                foreach ($e['EXDATE'] ?? [] as $ex) {
                    foreach (explode(',', $ex['wert']) as $wert) {
                        if (($z = self::zeitpunkt(['wert' => $wert] + $ex, $zone)) !== null) {
                            $ersetzt[$z[0]->getTimestamp()] = true;
                        }
                    }
                }
                $anfaenge = isset($e['RRULE'])
                    ? self::serie($e['RRULE'][0]['wert'], $start, $von->modify('-' . ($ganztags ? $tage : intdiv($sekunden, 86400) + 1) . ' days'), $bis, $zone)
                    : [$start];
                foreach ($anfaenge as $anfang) {
                    if (!isset($ersetzt[$anfang->getTimestamp()])) {
                        $nimm($e, $anfang, $sekunden, $tage, $ganztags);
                    }
                }
            }
        }
        usort($ergebnis, static fn(array $a, array $b): int => [$a['start']->getTimestamp(), $a['titel']] <=> [$b['start']->getTimestamp(), $b['titel']]);
        return $ergebnis;
    }

    /** @return list<array<string, list<array{wert:string, param:array<string,string>}>>> die VEVENT-Blöcke mit ihren Eigenschaften */
    private static function ereignisse(string $ics): array
    {
        $ics = (string)preg_replace('/\r?\n[ \t]/', '', mb_scrub($ics, 'UTF-8'));
        $alle = [];
        $aktuell = null;
        $tiefe = 0; // Unterblöcke im Termin (VALARM) überspringen
        foreach (preg_split('/\r?\n/', $ics) ?: [] as $zeile) {
            if ($zeile === 'BEGIN:VEVENT') {
                $aktuell = [];
                $tiefe = 0;
            } elseif ($aktuell === null) {
                continue;
            } elseif (str_starts_with($zeile, 'BEGIN:')) {
                $tiefe++;
            } elseif (str_starts_with($zeile, 'END:')) {
                if ($zeile === 'END:VEVENT') {
                    $alle[] = $aktuell;
                    $aktuell = null;
                } else {
                    $tiefe--;
                }
            } elseif ($tiefe === 0 && preg_match('/^([A-Za-z0-9-]+)((?:;[^;:=]+=(?:"[^"]*"|[^;:"]*))*):(.*)$/s', $zeile, $m)) {
                preg_match_all('/;([^;:=]+)=("[^"]*"|[^;:"]*)/', $m[2], $p, PREG_SET_ORDER);
                $param = [];
                foreach ($p as $x) {
                    $param[strtoupper($x[1])] = trim($x[2], '"');
                }
                $aktuell[strtoupper($m[1])][] = ['wert' => $m[3], 'param' => $param];
            }
        }
        return $alle;
    }

    private static function text(string $wert): string
    {
        $t = strtr($wert, ['\\\\' => '\\', '\\n' => ' ', '\\N' => ' ', '\\,' => ',', '\\;' => ';']);
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $t)), 0, 200);
    }

    private static function abgesagt(array $e): bool
    {
        return strtoupper($e['STATUS'][0]['wert'] ?? '') === 'CANCELLED';
    }

    private static function zone(string $name, DateTimeZone $sonst): DateTimeZone
    {
        $name = self::WINDOWS_ZONEN[$name] ?? $name;
        // Manche Programme setzen einen Pfad davor: /mozilla.org/20070129_1/Europe/Berlin
        if (preg_match('#([A-Za-z_]+/[A-Za-z_+\-]+)$#', $name, $m)) {
            $name = $m[1];
        }
        try {
            return new DateTimeZone($name);
        } catch (Exception) {
            return $sonst;
        }
    }

    /** @return ?array{0:DateTimeImmutable, 1:bool} Zeitpunkt und ob es ein ganzer Tag ist */
    private static function zeitpunkt(array $eigenschaft, DateTimeZone $zone): ?array
    {
        if (!preg_match('/^(\d{8})(?:T(\d{6})(Z)?)?$/D', trim($eigenschaft['wert']), $m)) {
            return null;
        }
        if (!isset($m[2])) {
            $d = DateTimeImmutable::createFromFormat('!Ymd', $m[1], $zone);
            return $d ? [$d, true] : null;
        }
        $z = isset($m[3]) ? new DateTimeZone('UTC') : (isset($eigenschaft['param']['TZID']) ? self::zone($eigenschaft['param']['TZID'], $zone) : $zone);
        $d = DateTimeImmutable::createFromFormat('!Ymd His', $m[1] . ' ' . $m[2], $z);
        return $d ? [$d, false] : null;
    }

    /** @return ?array{0:DateTimeImmutable, 1:int, 2:int, 3:bool} Anfang, Länge in Sekunden, Länge in Tagen, ganztägig */
    private static function dauer(array $e, DateTimeZone $zone): ?array
    {
        if (!isset($e['DTSTART']) || ($von = self::zeitpunkt($e['DTSTART'][0], $zone)) === null) {
            return null;
        }
        [$start, $ganztags] = $von;
        $ende = isset($e['DTEND']) ? self::zeitpunkt($e['DTEND'][0], $zone) : null;
        $sekunden = $ende !== null ? max(0, $ende[0]->getTimestamp() - $start->getTimestamp()) : null;
        if ($sekunden === null && preg_match('/^\+?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/D', $e['DURATION'][0]['wert'] ?? '', $d)) {
            $sekunden = (int)($d[1] ?? 0) * 604800 + (int)($d[2] ?? 0) * 86400 + (int)($d[3] ?? 0) * 3600 + (int)($d[4] ?? 0) * 60 + (int)($d[5] ?? 0);
        }
        $sekunden ??= $ganztags ? 86400 : 0;
        return [$start, $sekunden, max(1, (int)round($sekunden / 86400)), $ganztags];
    }

    /**
     * Anfänge einer Serie von $ab (einschließlich) bis $bis (ausschließlich). Die Uhrzeit bleibt in der Zeitzone des
     * Termins, auch über die Zeitumstellung.
     *
     * @return list<DateTimeImmutable>
     */
    private static function serie(string $regel, DateTimeImmutable $start, DateTimeImmutable $ab, DateTimeImmutable $bis, DateTimeZone $zone): array
    {
        $r = [];
        foreach (explode(';', strtoupper($regel)) as $teil) {
            [$k, $v] = explode('=', $teil, 2) + [1 => ''];
            $r[$k] = $v;
        }
        $art = $r['FREQ'] ?? '';
        if (!in_array($art, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            return [$start];
        }
        $takt = max(1, (int)($r['INTERVAL'] ?? 1));
        $anzahl = isset($r['COUNT']) ? (int)$r['COUNT'] : null;
        $letzter = null;
        if (isset($r['UNTIL']) && ($u = self::zeitpunkt(['wert' => $r['UNTIL'], 'param' => []], $start->getTimezone())) !== null) {
            $letzter = $u[1] ? $u[0]->setTime(23, 59, 59) : $u[0];
        }
        $zahlen = static fn(string $k): array => ($r[$k] ?? '') === '' ? [] : array_map('intval', explode(',', $r[$k]));
        $monatstage = $zahlen('BYMONTHDAY');
        $monate = $zahlen('BYMONTH');
        $positionen = $zahlen('BYSETPOS');
        $wochentage = [];
        foreach (($r['BYDAY'] ?? '') === '' ? [] : explode(',', $r['BYDAY']) as $w) {
            if (preg_match('/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/D', $w, $m)) {
                $wochentage[] = [(int)$m[1], self::TAGE[$m[2]]];
            }
        }
        $wochenbeginn = self::TAGE[$r['WKST'] ?? 'MO'] ?? 1;
        $tag = $start->setTime(0, 0);
        $basis = match ($art) {
            'DAILY' => $tag,
            'WEEKLY' => $tag->modify('-' . (((int)$tag->format('N') - $wochenbeginn + 7) % 7) . ' days'),
            'MONTHLY' => $tag->modify('first day of this month'),
            'YEARLY' => $tag->setDate((int)$tag->format('Y'), 1, 1),
        };
        // Ohne COUNT müssen die Perioden vor dem gesuchten Zeitraum nicht durchlaufen werden
        $k = 0;
        if ($anzahl === null && $ab > $start) {
            $abstand = $basis->diff($ab);
            $einheiten = match ($art) {
                'DAILY' => (int)$abstand->days,
                'WEEKLY' => intdiv((int)$abstand->days, 7),
                'MONTHLY' => $abstand->y * 12 + $abstand->m,
                'YEARLY' => $abstand->y,
            };
            $k = max(0, intdiv($einheiten, $takt) - 1);
        }
        // Tage eines Monats, die zur Regel passen
        $imMonat = static function (DateTimeImmutable $erster) use ($monatstage, $wochentage, $start): array {
            $laenge = (int)$erster->format('t');
            $tage = [];
            foreach ($monatstage as $n) {
                $t = $n < 0 ? $laenge + 1 + $n : $n;
                if ($t >= 1 && $t <= $laenge) {
                    $tage[$t] = true;
                }
            }
            if ($wochentage !== []) {
                $passend = [];
                foreach ($wochentage as [$nummer, $wt]) {
                    $erste = 1 + (($wt - (int)$erster->format('N') + 7) % 7);
                    $alle = range($erste, $laenge, 7);
                    foreach ($nummer === 0 ? $alle : array_slice($alle, $nummer > 0 ? $nummer - 1 : $nummer, 1) as $t) {
                        $passend[$t] = true;
                    }
                }
                $tage = $monatstage === [] ? $passend : array_intersect_key($tage, $passend);
            } elseif ($monatstage === [] && (int)$start->format('j') <= $laenge) {
                $tage[(int)$start->format('j')] = true;
            }
            ksort($tage);
            return array_map(static fn(int $t): DateTimeImmutable => $erster->setDate((int)$erster->format('Y'), (int)$erster->format('n'), $t), array_keys($tage));
        };

        $anfaenge = [];
        $gezaehlt = 0;
        for ($runde = 0; $runde < self::MAX_PERIODEN; $runde++, $k++) {
            $schritt = $k * $takt;
            $periode = $basis->modify('+' . $schritt . ' ' . ['DAILY' => 'days', 'WEEKLY' => 'weeks', 'MONTHLY' => 'months', 'YEARLY' => 'years'][$art]);
            if ($periode >= $bis || ($letzter !== null && $periode > $letzter)) {
                break;
            }
            $tage = [];
            if ($art === 'DAILY') {
                $t = (int)$periode->format('j');
                if (($wochentage === [] || in_array((int)$periode->format('N'), array_column($wochentage, 1), true))
                    && ($monatstage === [] || in_array($t, $monatstage, true) || in_array($t - (int)$periode->format('t') - 1, $monatstage, true))) {
                    $tage = [$periode];
                }
            } elseif ($art === 'WEEKLY') {
                foreach ($wochentage === [] ? [(int)$start->format('N')] : array_column($wochentage, 1) as $wt) {
                    $tage[] = $periode->modify('+' . (($wt - $wochenbeginn + 7) % 7) . ' days');
                }
                sort($tage);
            } elseif ($art === 'MONTHLY') {
                $tage = $imMonat($periode);
            } else {
                foreach ($monate === [] ? [(int)$start->format('n')] : $monate as $m) {
                    array_push($tage, ...$imMonat($periode->setDate((int)$periode->format('Y'), $m, 1)));
                }
                sort($tage);
            }
            if ($monate !== [] && $art !== 'YEARLY') {
                $tage = array_values(array_filter($tage, static fn(DateTimeImmutable $d): bool => in_array((int)$d->format('n'), $monate, true)));
            }
            if ($positionen !== [] && $tage !== []) {
                $wahl = [];
                foreach ($positionen as $p) {
                    $i = $p > 0 ? $p - 1 : count($tage) + $p;
                    if (isset($tage[$i])) {
                        $wahl[$i] = $tage[$i];
                    }
                }
                ksort($wahl);
                $tage = array_values($wahl);
            }
            foreach ($tage as $d) {
                $anfang = $d->setTime((int)$start->format('H'), (int)$start->format('i'), (int)$start->format('s'));
                if ($anfang < $start) {
                    continue;
                }
                if (($letzter !== null && $anfang > $letzter) || ($anzahl !== null && $gezaehlt >= $anzahl) || $anfang >= $bis) {
                    return $anfaenge;
                }
                $gezaehlt++;
                if ($anfang >= $ab) {
                    $anfaenge[] = $anfang;
                }
            }
        }
        return $anfaenge;
    }
}
