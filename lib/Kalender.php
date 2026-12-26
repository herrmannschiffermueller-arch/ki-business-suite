<?php
declare(strict_types=1);

/**
 * Übersicht „Meine Woche“: Jeder Benutzer wählt seinen Kalender (Kalender-Adresse im iCal-Format, verbundener Google-
 * oder Outlook-Kalender); dazu kommen seine offenen To-Dos und Projektaufgaben. Alle Quellen werden nur gelesen.
 * Die Kalender-Adresse ist wie ein Passwort: Sie liegt verschlüsselt in der Datenbank und wird nicht wieder angezeigt.
 */
final class Kalender
{
    public const QUELLEN = ['google' => 'Google Kalender', 'outlook' => 'Outlook-Kalender', 'ical' => 'Kalender-Adresse (iCal)'];
    private const FRISCH_SEKUNDEN = 900;
    private const MAX_DATEI = 8388608;
    private const MAX_SEITEN = 4;
    private const KEIN_KALENDER = 'Unter dieser Adresse liegt kein Kalender im iCal-Format. Bitte die private Adresse im iCal-Format aus dem Kalenderprogramm kopieren.';

    public function __construct(private PDO $pdo, private array $org, private int $benutzerId, private bool $istAdmin, private bool $projekte = true)
    {
    }

    /** @return ?array{quelle:string, adresse:string, zwischenspeicher:?string, alter:?int} */
    public function einstellung(): ?array
    {
        $stmt = $this->pdo->prepare('SELECT quelle, adresse, zwischenspeicher, TIMESTAMPDIFF(SECOND, stand, NOW()) AS `alter` FROM kbs_kalender WHERE org_id = ? AND benutzer_id = ?');
        $stmt->execute([(int)$this->org['id'], $this->benutzerId]);
        $z = $stmt->fetch(PDO::FETCH_ASSOC);
        return $z ? ['adresse' => (string)$z['adresse']] + $z : null;
    }

    /** Die Quellen, die dieser Benutzer gerade nutzen kann. @return array<string,string> */
    public function angebot(): array
    {
        $verbunden = Konnektoren::verbunden($this->pdo, $this->org, $this->benutzerId, $this->istAdmin);
        return array_filter(self::QUELLEN, static fn(string $q): bool => match ($q) {
            'google' => in_array('calendar', $verbunden, true),
            'outlook' => in_array('outlookkalender', $verbunden, true),
            default => true,
        }, ARRAY_FILTER_USE_KEY);
    }

    /** Nur der Rechnername der gespeicherten Kalender-Adresse, für die Anzeige. */
    public function kurzadresse(): string
    {
        return (string)parse_url($this->einstellung()['adresse'] ?? '', PHP_URL_HOST);
    }

    /** Speichert die Wahl. Eine Kalender-Adresse wird dabei einmal abgerufen. @throws EingabeFehler */
    public function speichern(array $d): void
    {
        $quelle = is_string($d['quelle'] ?? null) ? $d['quelle'] : '';
        if (!isset($this->angebot()[$quelle])) {
            throw new EingabeFehler('Bitte einen verbundenen Kalender oder die Kalender-Adresse wählen.');
        }
        $adresse = '';
        if ($quelle === 'ical') {
            $adresse = trim(is_string($d['adresse'] ?? null) ? $d['adresse'] : '');
            $adresse = (string)preg_replace('#^webcals?://#i', 'https://', $adresse);
            if (!preg_match('#^https://#i', $adresse)) {
                throw new EingabeFehler('Bitte die Kalender-Adresse angeben (sie beginnt mit https:// oder webcal://).');
            }
            $this->ical($adresse);
        }
        $w = Tresor::werteZu((int)$this->org['id'], 'kbs_kalender', ['adresse' => $adresse]);
        $this->pdo->prepare('INSERT INTO kbs_kalender (org_id, benutzer_id, quelle, adresse) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE quelle = VALUES(quelle), adresse = VALUES(adresse), zwischenspeicher = NULL, stand = NULL')
            ->execute([(int)$this->org['id'], $this->benutzerId, $quelle, $w['adresse']]);
    }

    public function trennen(): void
    {
        $this->pdo->prepare('DELETE FROM kbs_kalender WHERE org_id = ? AND benutzer_id = ?')->execute([(int)$this->org['id'], $this->benutzerId]);
    }

    /**
     * Die Woche (Montag bis Sonntag), in der $datum liegt (ohne oder mit unlesbarem $datum die laufende).
     * Zwischengespeichert wird nur die laufende Woche; beim Blättern wird der Kalender jedes Mal gelesen.
     *
     * @return array{von:string, bis:string, quelle:?string, fehler:string, tage:array<string, array{termine:list<array>, aufgaben:list<array>}>}
     */
    public function woche(?string $datum = null, ?string $heute = null): array
    {
        $montag = static fn(DateTimeImmutable $t): DateTimeImmutable => $t->setTime(0, 0)->modify('-' . ((int)$t->format('N') - 1) . ' days');
        $jetzt = new DateTimeImmutable($heute ?? 'today');
        $von = $montag(self::datum($datum) ?? $jetzt);
        $laufend = $von == $montag($jetzt);
        $tage = [];
        for ($i = 0; $i < 7; $i++) {
            $tage[$von->modify("+$i days")->format('Y-m-d')] = ['termine' => [], 'aufgaben' => []];
        }
        $schluessel = array_keys($tage);
        $ergebnis = ['von' => $schluessel[0], 'bis' => $schluessel[6], 'quelle' => null, 'fehler' => '', 'tage' => $tage];

        if (($e = $this->einstellung()) !== null) {
            $ergebnis['quelle'] = $e['quelle'];
            $speicher = $laufend ? json_decode((string)($e['zwischenspeicher'] ?? ''), true) : null;
            $speicher = is_array($speicher) && ($speicher['von'] ?? '') === $ergebnis['von'] ? $speicher['termine'] : null;
            if ($speicher === null || $e['alter'] === null || (int)$e['alter'] >= self::FRISCH_SEKUNDEN) {
                try {
                    $speicher = self::verteilen($this->holen($e, $von, $von->modify('+7 days')), $schluessel);
                    if ($laufend) {
                        $this->merken($ergebnis['von'], $speicher);
                    }
                } catch (EingabeFehler $ex) {
                    $ergebnis['fehler'] = $ex->getMessage();
                } catch (Throwable $ex) {
                    error_log('Kalender: ' . $ex->getMessage());
                    $ergebnis['fehler'] = 'Der Kalender ist gerade nicht erreichbar.';
                }
            }
            foreach ($speicher ?? [] as $datum => $termine) {
                if (isset($ergebnis['tage'][$datum])) {
                    $ergebnis['tage'][$datum]['termine'] = $termine;
                }
            }
        }

        $this->lokaleVerteilen($ergebnis['tage']);
        $this->aufgabenVerteilen($ergebnis['tage']);
        return $ergebnis;
    }

    /**
     * Monatsansicht: das Raster beginnt am Montag der Woche mit dem Ersten und endet am Sonntag der Woche mit dem Letzten
     * (4 bis 6 Wochen). Der Kalender wird jedes Mal frisch gelesen (kein Zwischenspeicher).
     *
     * @return array{monat:string, von:string, bis:string, quelle:?string, fehler:string, tage:array<string, array{termine:list<array>, aufgaben:list<array>}>}
     */
    public function monat(?string $datum = null, ?string $heute = null): array
    {
        $jetzt = new DateTimeImmutable($heute ?? 'today');
        $erster = (self::datum($datum) ?? $jetzt)->modify('first day of this month')->setTime(0, 0);
        $letzter = $erster->modify('last day of this month');
        $von = $erster->modify('-' . ((int)$erster->format('N') - 1) . ' days');
        $bis = $letzter->modify('+' . (7 - (int)$letzter->format('N')) . ' days');
        $tage = [];
        for ($t = $von; $t <= $bis; $t = $t->modify('+1 day')) {
            $tage[$t->format('Y-m-d')] = ['termine' => [], 'aufgaben' => []];
        }
        $ergebnis = ['monat' => $erster->format('Y-m'), 'von' => $von->format('Y-m-d'), 'bis' => $bis->format('Y-m-d'), 'quelle' => null, 'fehler' => '', 'tage' => $tage];
        if (($e = $this->einstellung()) !== null) {
            $ergebnis['quelle'] = $e['quelle'];
            try {
                $verteilt = self::verteilen($this->holen($e, $von, $bis->modify('+1 day')), array_keys($tage));
                foreach ($verteilt as $tag => $termine) {
                    $ergebnis['tage'][$tag]['termine'] = $termine;
                }
            } catch (EingabeFehler $ex) {
                $ergebnis['fehler'] = $ex->getMessage();
            } catch (Throwable $ex) {
                error_log('Kalender: ' . $ex->getMessage());
                $ergebnis['fehler'] = 'Der Kalender ist gerade nicht erreichbar.';
            }
        }
        $this->lokaleVerteilen($ergebnis['tage']);
        $this->aufgabenVerteilen($ergebnis['tage']);
        return $ergebnis;
    }

    /**
     * Die Termine der Suite (lib/Termine.php) zwischen die des externen Kalenders mischen. Sie kommen immer frisch aus der
     * Datenbank und stehen nie im Zwischenspeicher. Danach fällt der Sortierschlüssel weg.
     */
    private function lokaleVerteilen(array &$tage): void
    {
        $daten = array_keys($tage);
        $termine = new Termine($this->pdo, (int)$this->org['id'], $this->benutzerId, $this->istAdmin);
        $lokal = self::verteilen(array_map(static fn(array $v): array => ['titel' => $v['titel'], 'ort' => $v['ort'], 'start' => $v['start'], 'ende' => $v['ende'], 'ganztags' => (int)$v['ganztags'] === 1],
            $termine->zeitraum(new DateTimeImmutable($daten[0]), (new DateTimeImmutable(end($daten)))->modify('+1 day'))), $daten);
        foreach ($tage as $datum => $tag) {
            $liste = [...$tag['termine'], ...$lokal[$datum]];
            usort($liste, static fn(array $a, array $b): int => ($a['sort'] ?? 1) <=> ($b['sort'] ?? 1));
            $tage[$datum]['termine'] = array_map(static function (array $t): array {
                unset($t['sort']);
                return $t;
            }, $liste);
        }
    }

    /** Offene To-Dos und eigene Projektaufgaben: am geplanten Tag, sonst am Fälligkeitstag (nur Tage, die im Raster stehen). */
    private function aufgabenVerteilen(array &$tage): void
    {
        foreach ((new Todos($this->pdo, (int)$this->org['id'], $this->benutzerId, $this->projekte))->liste() as $a) {
            $datum = isset($tage[$a['geplant_am'] ?? '']) ? $a['geplant_am'] : ($a['faellig_am'] ?? '');
            if (isset($tage[$datum])) {
                $tage[$datum]['aufgaben'][] = ['titel' => $a['titel'], 'projekt' => $a['projekt'], 'projekt_id' => $a['projekt_id'], 'ref' => $a['ref']];
            }
        }
    }

    /** Ein Datum JJJJ-MM-TT zwischen 2000 und 2099, sonst null. */
    private static function datum(?string $wert): ?DateTimeImmutable
    {
        $d = $wert !== null && preg_match('/^20\d\d-\d\d-\d\d$/D', $wert) ? DateTimeImmutable::createFromFormat('!Y-m-d', $wert) : false;
        return $d !== false && $d->format('Y-m-d') === $wert ? $d : null;
    }

    private function merken(string $von, array $termine): void
    {
        $w = Tresor::werteZu((int)$this->org['id'], 'kbs_kalender', ['zwischenspeicher' => (string)json_encode(['von' => $von, 'termine' => $termine], JSON_UNESCAPED_UNICODE)]);
        $this->pdo->prepare('UPDATE kbs_kalender SET zwischenspeicher = ?, stand = NOW() WHERE org_id = ? AND benutzer_id = ?')
            ->execute([$w['zwischenspeicher'], (int)$this->org['id'], $this->benutzerId]);
    }

    /** @return list<array{titel:string, ort:string, start:DateTimeImmutable, ende:DateTimeImmutable, ganztags:bool}> */
    private function holen(array $e, DateTimeImmutable $von, DateTimeImmutable $bis): array
    {
        if ($e['quelle'] !== 'ical' && !isset($this->angebot()[$e['quelle']])) {
            throw new EingabeFehler(self::QUELLEN[$e['quelle']] . ' ist nicht mehr verbunden. Bitte unter Kommunikation → Konnektoren neu verbinden oder den Kalender ändern.');
        }
        return match ($e['quelle']) {
            'google' => $this->google($von, $bis),
            'outlook' => $this->outlook($von, $bis),
            default => IcalLeser::termine($this->ical($e['adresse']), $von, $bis, $von->getTimezone()),
        };
    }

    private function ical(string $adresse): string
    {
        $text = AgentWeb::datei($adresse, self::MAX_DATEI);
        if (!str_contains(substr($text, 0, 2000), 'BEGIN:VCALENDAR')) {
            throw new EingabeFehler(self::KEIN_KALENDER);
        }
        return $text;
    }

    private static function json(string $url, array $kopf): array
    {
        [$status, , $body] = Konnektor::senden('GET', $url, $kopf, null);
        $daten = json_decode($body, true);
        if ($status >= 400 || !is_array($daten)) {
            throw new EingabeFehler("Der Kalenderdienst meldet einen Fehler ({$status}). Bitte unter Kommunikation → Konnektoren prüfen.");
        }
        return $daten;
    }

    private function google(DateTimeImmutable $von, DateTimeImmutable $bis): array
    {
        $g = AgentBausteine::google($this->org, $this->pdo);
        try {
            $token = (new GoogleApi((string)$g['client_id'], (string)$g['client_secret'], (string)($g['refresh_token'] ?? '')))->zugriffstoken();
        } catch (RuntimeException $ex) {
            throw new EingabeFehler($ex->getMessage());
        }
        $angaben = ['singleEvents' => 'true', 'orderBy' => 'startTime', 'maxResults' => 250,
            'timeMin' => $von->format(DATE_RFC3339), 'timeMax' => $bis->format(DATE_RFC3339)];
        $termine = [];
        for ($seite = 0; $seite < self::MAX_SEITEN; $seite++) {
            $daten = self::json('https://www.googleapis.com/calendar/v3/calendars/primary/events?' . http_build_query($angaben), ['authorization: Bearer ' . $token]);
            foreach ($daten['items'] ?? [] as $t) {
                if (($t['status'] ?? '') === 'cancelled') {
                    continue;
                }
                $ganztags = isset($t['start']['date']);
                $termine[] = self::termin($t['summary'] ?? '', $t['location'] ?? '', $t['start']['date'] ?? $t['start']['dateTime'] ?? '',
                    $t['end']['date'] ?? $t['end']['dateTime'] ?? '', $ganztags, $von->getTimezone());
            }
            if (empty($daten['nextPageToken'])) {
                break;
            }
            $angaben['pageToken'] = (string)$daten['nextPageToken'];
        }
        return array_values(array_filter($termine));
    }

    private function outlook(DateTimeImmutable $von, DateTimeImmutable $bis): array
    {
        try {
            $token = Konnektor::zugriffstoken($this->pdo, (int)$this->org['id'], $this->benutzerId, 'microsoft');
        } catch (RuntimeException $ex) {
            throw new EingabeFehler($ex->getMessage());
        }
        $zone = $von->getTimezone();
        $url = 'https://graph.microsoft.com/v1.0/me/calendarView?startDateTime=' . rawurlencode($von->format(DATE_RFC3339))
            . '&endDateTime=' . rawurlencode($bis->format(DATE_RFC3339)) . '&$select=subject,start,end,isAllDay,isCancelled,location&$orderby=start/dateTime&$top=100';
        $termine = [];
        for ($seite = 0; $seite < self::MAX_SEITEN && $url !== ''; $seite++) {
            $daten = self::json($url, ['authorization: Bearer ' . $token, 'prefer: outlook.timezone="' . $zone->getName() . '"']);
            foreach ($daten['value'] ?? [] as $t) {
                if (!empty($t['isCancelled'])) {
                    continue;
                }
                $ganztags = !empty($t['isAllDay']);
                $zeit = static fn(string $wert): string => substr($wert, 0, $ganztags ? 10 : 19);
                $termine[] = self::termin($t['subject'] ?? '', $t['location']['displayName'] ?? '', $zeit((string)($t['start']['dateTime'] ?? '')),
                    $zeit((string)($t['end']['dateTime'] ?? '')), $ganztags, $zone);
            }
            $url = (string)($daten['@odata.nextLink'] ?? '');
            if ($url !== '') {
                Konnektor::pruefeUrl($url, ['graph.microsoft.com']);
            }
        }
        return array_values(array_filter($termine));
    }

    /** Einheitlicher Termin aus den Angaben von Google oder Microsoft; ohne lesbare Zeit null. */
    private static function termin(string $titel, string $ort, string $start, string $ende, bool $ganztags, DateTimeZone $zone): ?array
    {
        if ($start === '' || $ende === '') {
            return null;
        }
        try {
            $s = (new DateTimeImmutable($start, $zone))->setTimezone($zone);
            $e = (new DateTimeImmutable($ende, $zone))->setTimezone($zone);
        } catch (Exception) {
            return null;
        }
        $kurz = static fn(string $t): string => mb_substr(trim((string)preg_replace('/\s+/u', ' ', $t)), 0, 200);
        return ['titel' => $kurz($titel) ?: '(ohne Titel)', 'ort' => $kurz($ort), 'start' => $s, 'ende' => $e, 'ganztags' => $ganztags];
    }

    /**
     * Ordnet die Termine den Tagen zu: mehrtägige stehen an jedem Tag; ganztägige zuerst, dann nach Uhrzeit.
     *
     * @param list<string> $tage
     * @return array<string, list<array{titel:string, ort:string, zeit:string, sort:int}>>
     */
    private static function verteilen(array $termine, array $tage): array
    {
        $ergebnis = [];
        foreach ($tage as $datum) {
            $anfang = new DateTimeImmutable($datum);
            $schluss = $anfang->modify('+1 day');
            $liste = [];
            foreach ($termine as $t) {
                if ($t['start'] >= $schluss || !($t['ende'] > $anfang || $t['start'] >= $anfang)) {
                    continue;
                }
                $heuteAb = $t['start'] >= $anfang;
                $heuteBis = $t['ende'] <= $schluss;
                $zeit = match (true) {
                    $t['ganztags'], !$heuteAb && !$heuteBis => '',
                    !$heuteAb => 'bis ' . $t['ende']->format('H:i'),
                    !$heuteBis => 'ab ' . $t['start']->format('H:i'),
                    $t['ende'] <= $t['start'] => $t['start']->format('H:i'),
                    default => $t['start']->format('H:i') . '–' . ($t['ende'] == $schluss ? '24:00' : $t['ende']->format('H:i')),
                };
                $liste[] = ['titel' => $t['titel'], 'ort' => $t['ort'], 'zeit' => $zeit, 'sort' => $zeit === '' ? 0 : 1 + max(0, $t['start']->getTimestamp() - $anfang->getTimestamp())];
            }
            usort($liste, static fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);
            $ergebnis[$datum] = $liste;
        }
        return $ergebnis;
    }
}
