<?php
// Übersicht „Meine Woche“: iCal-Leser, Einrichtung je Benutzer, Google/Outlook (als Attrappen) und Suite-Aufgaben
$pdo = Db::get();
$berlin = new DateTimeZone('Europe/Berlin');
$montag = new DateTimeImmutable('2026-12-14 00:00', $berlin);
$naechste = $montag->modify('+7 days');

$ics = static function (array $ereignisse): string {
    $t = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n";
    foreach ($ereignisse as $e) {
        $t .= "BEGIN:VEVENT\r\n" . implode("\r\n", $e) . "\r\nEND:VEVENT\r\n";
    }
    return $t . "END:VCALENDAR\r\n";
};
$lesen = static function (array $ereignisse) use ($ics, $montag, $naechste, $berlin): array {
    $liste = [];
    foreach (IcalLeser::termine($ics($ereignisse), $montag, $naechste, $berlin) as $t) {
        $liste[] = $t['start']->format('m-d H:i') . ($t['ganztags'] ? ' G' : '') . ' ' . $t['titel'];
    }
    sort($liste);
    return $liste;
};

// ---------- Einzeltermine, Zeitzonen, Text ----------
pruefe($lesen([['UID:1', 'SUMMARY:Jour fixe\, Team', 'DTSTART:20261216T080000Z', 'DTEND:20261216T090000Z']]) === ['12-16 09:00 Jour fixe, Team'], 'UTC-Zeit in Ortszeit, Escapes aufgelöst');
pruefe($lesen([['UID:2', 'SUMMARY:Ein langer', '  Titel', 'DTSTART;TZID=W. Europe Standard Time:20261215T140000', 'DURATION:PT1H']]) === ['12-15 14:00 Ein langer Titel'], 'Zeilenfortsetzung, Windows-Zeitzone, DURATION');
pruefe($lesen([['UID:3', 'SUMMARY:New York', 'DTSTART;TZID=America/New_York:20261215T090000']]) === ['12-15 15:00 New York'], 'Fremde Zeitzone umgerechnet');
pruefe($lesen([['UID:4', 'SUMMARY:Messe', 'DTSTART;VALUE=DATE:20261219', 'DTEND;VALUE=DATE:20261221']]) === ['12-19 00:00 G Messe'], 'Ganztägig am Wochenende');
pruefe($lesen([['UID:5', 'SUMMARY:Davor', 'DTSTART;VALUE=DATE:20261213', 'DTEND;VALUE=DATE:20261214']]) === [], 'Ganztägig am Sonntag davor zählt nicht (Ende ist ausschließlich)');
pruefe($lesen([['UID:6', 'SUMMARY:Sonntagabend', 'DTSTART:20261220T220000', 'DTEND:20261220T230000']]) === ['12-20 22:00 Sonntagabend']
    && $lesen([['UID:7', 'SUMMARY:Danach', 'DTSTART:20261221T000000', 'DTEND:20261221T010000']]) === [], 'Wochengrenze Sonntag/Montag');
pruefe($lesen([['UID:8', 'SUMMARY:Abgesagt', 'STATUS:CANCELLED', 'DTSTART:20261216T100000']]) === [], 'Abgesagte Termine fehlen');
pruefe($lesen([['UID:9', 'SUMMARY:Mit Erinnerung', 'DTSTART:20261216T100000', 'BEGIN:VALARM', 'SUMMARY:Alarm', 'TRIGGER:-PT15M', 'END:VALARM']]) === ['12-16 10:00 Mit Erinnerung'], 'Erinnerungen im Termin stören nicht');

// ---------- Serien ----------
pruefe($lesen([['UID:s1', 'SUMMARY:Täglich', 'DTSTART:20260105T080000', 'RRULE:FREQ=DAILY;BYDAY=MO,TU,WE,TH,FR']])
    === ['12-14 08:00 Täglich', '12-15 08:00 Täglich', '12-16 08:00 Täglich', '12-17 08:00 Täglich', '12-18 08:00 Täglich'], 'Werktags seit Januar');
pruefe($lesen([['UID:s2', 'SUMMARY:Alle zwei Wochen', 'DTSTART;TZID=Europe/Berlin:20261117T100000', 'RRULE:FREQ=WEEKLY;INTERVAL=2']]) === ['12-15 10:00 Alle zwei Wochen']
    && $lesen([['UID:s3', 'SUMMARY:Andere Woche', 'DTSTART:20261124T100000', 'RRULE:FREQ=WEEKLY;INTERVAL=2']]) === [], 'Jede zweite Woche trifft nur die richtige');
pruefe($lesen([['UID:s4', 'SUMMARY:Mo und Do', 'DTSTART:20260302T180000', 'RRULE:FREQ=WEEKLY;BYDAY=MO,TH']]) === ['12-14 18:00 Mo und Do', '12-17 18:00 Mo und Do'], 'Mehrere Wochentage');
pruefe($lesen([['UID:s5', 'SUMMARY:Sommerzeit', 'DTSTART;TZID=Europe/Berlin:20260715T090000', 'RRULE:FREQ=WEEKLY']]) === ['12-16 09:00 Sommerzeit'], 'Uhrzeit bleibt über die Zeitumstellung');
pruefe($lesen([['UID:s6', 'SUMMARY:Dritter Mittwoch', 'DTSTART:20260121T150000', 'RRULE:FREQ=MONTHLY;BYDAY=3WE']]) === ['12-16 15:00 Dritter Mittwoch']
    && $lesen([['UID:s7', 'SUMMARY:Letzter Freitag', 'DTSTART:20260130T150000', 'RRULE:FREQ=MONTHLY;BYDAY=-1FR']]) === [], 'Monatlich nach Wochentag');
pruefe($lesen([['UID:s8', 'SUMMARY:Am 18.', 'DTSTART:20260118T070000', 'RRULE:FREQ=MONTHLY']]) === ['12-18 07:00 Am 18.'], 'Monatlich nach Datum');
pruefe($lesen([['UID:s9', 'SUMMARY:Geburtstag', 'DTSTART;VALUE=DATE:19801217', 'RRULE:FREQ=YEARLY']]) === ['12-17 00:00 G Geburtstag'], 'Jährlich seit Jahrzehnten');
pruefe($lesen([['UID:s10', 'SUMMARY:Fünfmal', 'DTSTART:20261201T100000', 'RRULE:FREQ=WEEKLY;COUNT=2']]) === []
    && $lesen([['UID:s11', 'SUMMARY:Dreimal', 'DTSTART:20261201T100000', 'RRULE:FREQ=WEEKLY;COUNT=3']]) === ['12-15 10:00 Dreimal'], 'COUNT begrenzt die Serie');
pruefe($lesen([['UID:s12', 'SUMMARY:Beendet', 'DTSTART:20261001T100000', 'RRULE:FREQ=DAILY;UNTIL=20261213T235959Z']]) === []
    && count($lesen([['UID:s13', 'SUMMARY:Bis Mittwoch', 'DTSTART:20261001T100000', 'RRULE:FREQ=DAILY;UNTIL=20261216']])) === 3, 'UNTIL begrenzt die Serie');
pruefe($lesen([
    ['UID:s14', 'SUMMARY:Serie', 'DTSTART;TZID=Europe/Berlin:20261207T090000', 'RRULE:FREQ=DAILY;COUNT=12', 'EXDATE;TZID=Europe/Berlin:20261215T090000'],
    ['UID:s14', 'SUMMARY:Verschoben', 'RECURRENCE-ID;TZID=Europe/Berlin:20261216T090000', 'DTSTART;TZID=Europe/Berlin:20261216T130000'],
    ['UID:s14', 'SUMMARY:Abgesagt', 'RECURRENCE-ID;TZID=Europe/Berlin:20261217T090000', 'STATUS:CANCELLED', 'DTSTART;TZID=Europe/Berlin:20261217T090000'],
]) === ['12-14 09:00 Serie', '12-16 13:00 Verschoben', '12-18 09:00 Serie'], 'Ausnahmen: gestrichen, verschoben, abgesagt');
pruefe(IcalLeser::termine('<html>Anmeldung</html>', $montag, $naechste, $berlin) === [], 'Kein Kalender ergibt keine Termine');

// ---------- Einrichtung je Benutzer (iCal) ----------
[$o, $admin] = testOrg($pdo, 'woche', 'euer');
$mia = (new Benutzer($pdo, $o))->anlegen(['name' => 'Mia', 'email' => 'mia@woche.test', 'benutzername' => 'mia-woche', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$org = (new Organisationen($pdo))->nachId($o);
$abrufe = 0;
$feed = $ics([['UID:w1', 'SUMMARY:Kundentermin', 'LOCATION:Rothenburg', 'DTSTART:20261216T090000', 'DTEND:20261216T100000'],
    ['UID:w2', 'SUMMARY:Seminar', 'DTSTART;VALUE=DATE:20261219', 'DTEND;VALUE=DATE:20261221']]);
AgentWeb::$dns = static fn(string $h): array => $h === 'intern.example.com' ? ['192.168.1.10'] : ['93.184.216.34'];
AgentWeb::$http = static function (string $url) use (&$abrufe, &$feed): array {
    $abrufe++;
    return str_contains($url, 'weiter') ? ['status' => 302, 'ziel' => 'https://intern.example.com/k.ics', 'typ' => '', 'body' => '']
        : ['status' => 200, 'ziel' => '', 'typ' => 'text/calendar', 'body' => $feed];
};
$k = new Kalender($pdo, $org, $admin, true);
pruefe($k->einstellung() === null && array_keys($k->angebot()) === ['ical'], 'Ohne verbundene Konten wird nur die Kalender-Adresse angeboten');
erwarteFehler(fn() => $k->speichern(['quelle' => 'google']), 'Kalender', 'Nicht verbundene Quelle abgelehnt');
erwarteFehler(fn() => $k->speichern(['quelle' => 'ical', 'adresse' => '']), 'Adresse', 'Leere Adresse abgelehnt');
erwarteFehler(fn() => $k->speichern(['quelle' => 'ical', 'adresse' => 'https://192.168.0.1/k.ics']), 'nicht erlaubt', 'Private Adresse abgelehnt');
erwarteFehler(fn() => $k->speichern(['quelle' => 'ical', 'adresse' => 'https://cal.example.com/weiter']), 'nicht erlaubt', 'Weiterleitung ins eigene Netz abgelehnt');
$feed = '<html>Anmeldung</html>';
erwarteFehler(fn() => $k->speichern(['quelle' => 'ical', 'adresse' => 'https://cal.example.com/seite']), 'kein Kalender', 'Webseite statt Kalender abgelehnt');
$feed = $ics([['UID:w1', 'SUMMARY:Kundentermin', 'LOCATION:Rothenburg', 'DTSTART:20261216T090000', 'DTEND:20261216T100000'],
    ['UID:w2', 'SUMMARY:Seminar', 'DTSTART;VALUE=DATE:20261219', 'DTEND;VALUE=DATE:20261221']]);
$k->speichern(['quelle' => 'ical', 'adresse' => 'webcal://cal.example.com/private-GEHEIM123/basic.ics']);
pruefe(($k->einstellung()['quelle'] ?? '') === 'ical' && str_starts_with($k->einstellung()['adresse'], 'https://'), 'Gespeichert, webcal wird https');
$roh = (string)$pdo->query("SELECT CONCAT('roh ', adresse, ' ', COALESCE(zwischenspeicher, '')) FROM kbs_kalender WHERE benutzer_id = $admin")->fetchColumn();
pruefe(str_contains($roh, 'kbs1:') && !str_contains($roh, 'GEHEIM123') && !str_contains($roh, 'example.com'), 'Adresse liegt verschlüsselt in der Datenbank');
pruefe(!str_contains($k->kurzadresse(), 'GEHEIM123') && str_contains($k->kurzadresse(), 'cal.example.com'), 'Angezeigt wird nur der Server, nicht die geheime Adresse');

$w = $k->woche('2026-12-20', '2026-12-16');   // Sonntag: die laufende Woche bleibt
pruefe($w['von'] === '2026-12-14' && $w['bis'] === '2026-12-20' && array_keys($w['tage'])[0] === '2026-12-14' && count($w['tage']) === 7, 'Am Sonntag zeigt die Woche Montag bis Sonntag');
pruefe($w['tage']['2026-12-16']['termine'][0] === ['titel' => 'Kundentermin', 'ort' => 'Rothenburg', 'zeit' => '09:00–10:00'], 'Termin mit Zeit und Ort');
pruefe($w['tage']['2026-12-19']['termine'][0]['zeit'] === '' && $w['tage']['2026-12-20']['termine'][0]['titel'] === 'Seminar', 'Mehrtägiger Termin steht an jedem Tag');
$vorher = $abrufe;
$k->woche('2026-12-17', '2026-12-16');
pruefe($abrufe === $vorher, 'Innerhalb von 15 Minuten kein neuer Abruf');
$pdo->exec("UPDATE kbs_kalender SET stand = NOW() - INTERVAL 1 HOUR WHERE benutzer_id = $admin");
$alt = $feed;
$feed = '';
$w = $k->woche('2026-12-17', '2026-12-16');
pruefe($abrufe > $vorher && $w['fehler'] !== '' && $w['tage']['2026-12-16']['termine'] !== [], 'Kalender nicht lesbar: Hinweis, letzter Stand bleibt');
$feed = $alt;

// ---------- Blättern ----------
$k->woche('2026-12-16', '2026-12-16'); // Zwischenspeicher der laufenden Woche wieder frisch
$vorher = $abrufe;
$v = $k->woche('2026-12-23', '2026-12-16');
pruefe($v['von'] === '2026-12-21' && $v['bis'] === '2026-12-27' && $abrufe > $vorher, 'Andere Woche: Montag bis Sonntag, frisch gelesen');
$vorher = $abrufe;
$z = $k->woche('2026-12-16', '2026-12-16');
pruefe($abrufe === $vorher && $z['tage']['2026-12-16']['termine'] !== [], 'Blättern überschreibt den Zwischenspeicher der laufenden Woche nicht');
pruefe($k->woche('2026-13-45', '2026-12-16')['von'] === '2026-12-14' && $k->woche('unfug', '2026-12-16')['von'] === '2026-12-14', 'Unlesbares Datum zeigt die laufende Woche');

$km = new Kalender($pdo, $org, $mia, false);
pruefe($km->einstellung() === null && $km->woche('2026-12-16', '2026-12-16')['tage']['2026-12-16']['termine'] === [], 'Andere Benutzer sehen den Kalender nicht');

// ---------- Suite-Aufgaben ----------
$p = new Projekte($pdo, $o);
$pid = $p->speichern(null, ['name' => 'Umbau']);
$p->aufgabeSpeichern(null, ['projekt_id' => $pid, 'titel' => 'Plan prüfen', 'faellig_am' => '2026-12-18', 'zustaendig_id' => (string)$admin]);
(new Todos($pdo, $o, $admin, true))->anlegen(['titel' => 'Angebot schreiben', 'faellig_am' => '2026-12-14']);
(new Todos($pdo, $o, $admin, true))->anlegen(['titel' => 'Nächste Woche', 'faellig_am' => '2026-12-22']);
(new Todos($pdo, $o, $mia, true))->anlegen(['titel' => 'Von Mia', 'faellig_am' => '2026-12-14']);
$w = $k->woche('2026-12-16', '2026-12-16');
$titel = fn(string $tag) => array_column($w['tage'][$tag]['aufgaben'], 'titel');
pruefe($titel('2026-12-14') === ['Angebot schreiben'] && $titel('2026-12-18') === ['Plan prüfen'], 'Eigene To-Dos und Projektaufgaben am Fälligkeitstag, je einmal');
pruefe(array_sum(array_map(fn($t) => count($t['aufgaben']), $w['tage'])) === 2, 'Fremde und spätere Aufgaben fehlen');

// ---------- Monatsansicht ----------
$feed = $ics([['UID:m1', 'SUMMARY:Monatsanfang', 'DTSTART:20261201T080000', 'DTEND:20261201T090000'],
    ['UID:m2', 'SUMMARY:Silvester', 'DTSTART;VALUE=DATE:20261231', 'DTEND;VALUE=DATE:20270101'],
    ['UID:m3', 'SUMMARY:Nachbarmonat', 'DTSTART:20261130T100000', 'DTEND:20261130T110000'],
    ['UID:m4', 'SUMMARY:Zu spät', 'DTSTART:20270105T100000', 'DTEND:20270105T110000']]);
$vorher = $abrufe;
$m = $k->monat('2026-12-16', '2026-12-16');
pruefe($m['monat'] === '2026-12' && $m['von'] === '2026-11-30' && $m['bis'] === '2027-01-03' && count($m['tage']) === 35, 'Dezember 2026: Raster Montag 30.11. bis Sonntag 03.01. (5 Wochen)');
pruefe(array_column($m['tage']['2026-12-01']['termine'], 'titel') === ['Monatsanfang'] && array_column($m['tage']['2026-11-30']['termine'], 'titel') === ['Nachbarmonat']
    && array_column($m['tage']['2026-12-31']['termine'], 'titel') === ['Silvester'] && $m['tage']['2026-12-31']['termine'][0]['zeit'] === '', 'Termine stehen am richtigen Tag, auch aus den Nachbarmonaten im Raster; ganztägig ohne Zeit');
pruefe(array_sum(array_map(fn($t) => count($t['termine']), $m['tage'])) === 3 && $abrufe === $vorher + 1, 'Termine außerhalb des Rasters fehlen; der Kalender wird frisch gelesen');
pruefe(array_column($m['tage']['2026-12-14']['aufgaben'], 'titel') === ['Angebot schreiben'] && array_column($m['tage']['2026-12-22']['aufgaben'], 'titel') === ['Nächste Woche'], 'Eigene Aufgaben stehen im Monat, fremde nicht');
$feb = $k->monat('2027-02-10', '2026-12-16');
pruefe($feb['von'] === '2027-02-01' && $feb['bis'] === '2027-02-28' && count($feb['tage']) === 28, 'Februar 2027 beginnt am Montag und endet am Sonntag: genau 4 Wochen');
pruefe(count($k->monat('2026-08-01', '2026-12-16')['tage']) === 42, 'August 2026 braucht 6 Wochen');
pruefe($k->monat(null, '2026-12-16')['monat'] === '2026-12' && $k->monat('unfug', '2026-12-16')['monat'] === '2026-12', 'Ohne oder mit unlesbarem Datum der laufende Monat');
pruefe($km->monat('2026-12-16', '2026-12-16')['quelle'] === null && $km->monat('2026-12-16', '2026-12-16')['tage']['2026-12-01']['termine'] === [], 'Andere Benutzer sehen den Kalender auch im Monat nicht');

// ---------- Datenexport ----------
$sql = (new OrgExport($pdo, $o, $admin))->sql('kbs_kalender');
pruefe($sql['zeilen'] === 1 && !str_contains($sql['inhalt'], 'GEHEIM123') && !str_contains($sql['inhalt'], 'Kundentermin'), 'Export ohne Kalender-Adresse und Termine');
pruefe((new OrgExport($pdo, $o, $mia))->sql('kbs_kalender')['zeilen'] === 0, 'Selbst-Export enthält keine fremden Kalender');

$k->trennen();
pruefe($k->einstellung() === null, 'Trennen entfernt die Einrichtung');

// ---------- Outlook (Attrappe) ----------
Konnektor::appSpeichern($pdo, $o, $admin, 'microsoft', ['client_id' => '11111111-2222-3333-4444-555555555555', 'client_secret' => 'abc~geheim-geheim-geheim-geheim',
    'tenant' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee']);
$anfragen = [];
Konnektor::$http = static function (string $methode, string $url, array $kopf, ?string $body) use (&$anfragen): array {
    $anfragen[] = [$url, $kopf];
    if (str_contains($url, '/oauth2/v2.0/token')) {
        return [200, 'application/json', json_encode(['access_token' => 'm1', 'refresh_token' => 'r1', 'expires_in' => 3600,
            'scope' => 'Calendars.ReadWrite User.Read offline_access'])];
    }
    if (str_contains($url, 'calendarView')) {
        return [200, 'application/json', json_encode(['value' => [
            ['subject' => 'Outlook-Termin', 'isAllDay' => false, 'isCancelled' => false, 'location' => ['displayName' => 'Teams'],
                'start' => ['dateTime' => '2026-12-15T11:00:00.0000000'], 'end' => ['dateTime' => '2026-12-15T12:00:00.0000000']],
            ['subject' => 'Frei', 'isAllDay' => true, 'isCancelled' => false, 'start' => ['dateTime' => '2026-12-18T00:00:00.0000000'], 'end' => ['dateTime' => '2026-12-19T00:00:00.0000000']],
        ]])];
    }
    return [200, 'application/json', '{"userPrincipalName":"admin@firma.test","mail":"admin@firma.test"}'];
};
$sitzung = [];
$zurueck = 'https://suite.test/kommunikation/konnektoren.php';
Konnektor::anmeldungStarten($pdo, $org, $admin, 'microsoft', $sitzung, $zurueck);
Konnektor::anmeldungAbschliessen($pdo, $org, $admin, $sitzung, ['state' => $sitzung['konnektor_anmeldung']['state'], 'code' => 'c1'], $zurueck);
pruefe(array_keys($k->angebot()) === ['outlook', 'ical'], 'Verbundenes Outlook wird angeboten');
$k->speichern(['quelle' => 'outlook']);
$w = $k->woche('2026-12-16', '2026-12-16');
pruefe(($w['tage']['2026-12-15']['termine'][0] ?? []) === ['titel' => 'Outlook-Termin', 'ort' => 'Teams', 'zeit' => '11:00–12:00']
    && ($w['tage']['2026-12-18']['termine'][0]['titel'] ?? '') === 'Frei' && $w['tage']['2026-12-19']['termine'] === [], 'Outlook-Termine, ganztägig endet ausschließlich');
$kalenderAbruf = array_values(array_filter($anfragen, fn($a) => str_contains($a[0], 'calendarView')))[0] ?? ['', []];
pruefe(str_contains($kalenderAbruf[0], 'startDateTime=2026-12-14') && in_array('prefer: outlook.timezone="Europe/Berlin"', $kalenderAbruf[1], true), 'Woche und Zeitzone angefragt');

// ---------- Google (Attrappe) ----------
testSchalter($pdo, $o, ['google']);
AgentBausteine::googleSpeichern($pdo, $o, $admin, ['google_client_id' => '123456-abcdef.apps.googleusercontent.com', 'google_client_secret' => 'GOCSPX-test-geheim']);
AgentBausteine::googleVerbinden($pdo, $o, $admin, 'erneuerung-1');
$org = (new Organisationen($pdo))->nachId($o);
GoogleApi::$http = static fn(): array => [200, 'application/json', '{"access_token":"g1","expires_in":3600}'];
Konnektor::$http = static function (string $methode, string $url): array {
    return [200, 'application/json', json_encode(['items' => [
        ['status' => 'confirmed', 'summary' => 'Google-Termin', 'start' => ['dateTime' => '2026-12-17T08:00:00Z'], 'end' => ['dateTime' => '2026-12-17T09:30:00Z']],
        ['status' => 'confirmed', 'summary' => 'Urlaub', 'start' => ['date' => '2026-12-14'], 'end' => ['date' => '2026-12-16']],
        ['status' => 'cancelled'],
    ]])];
};
$k = new Kalender($pdo, $org, $admin, true);
pruefe(isset($k->angebot()['google']), 'Verbundenes Google wird angeboten');
pruefe(!isset((new Kalender($pdo, $org, $mia, false))->angebot()['google']), 'Google nur für den Besitzer der Zugänge');
$k->speichern(['quelle' => 'google']);
$w = $k->woche('2026-12-16', '2026-12-16');
pruefe($w['tage']['2026-12-17']['termine'][0]['zeit'] === '09:00–10:30' && $w['tage']['2026-12-14']['termine'][0]['titel'] === 'Urlaub'
    && $w['tage']['2026-12-15']['termine'][0]['titel'] === 'Urlaub' && $w['tage']['2026-12-16']['termine'] === [], 'Google-Termine in Ortszeit, ganztägig über zwei Tage');

// ---------- Kalender der Suite in „Meine Woche“ ----------
[$s, $chefS] = testOrg($pdo, 'suitekal', 'euer');
$orgS = (new Organisationen($pdo))->nachId($s);
$annaS = (new Benutzer($pdo, $s))->einladen(['name' => 'Anna', 'email' => 'anna@suitekal.test', 'benutzername' => 'anna-suitekal'], 'mitglied', $orgS, 'u', fn() => null);
$eintrag = static fn(string $titel, string $zeit, array $mehr = []): array => $mehr + ['titel' => $titel, 'beginn_datum' => '2026-12-16', 'beginn_zeit' => $zeit, 'ende_datum' => '2026-12-16', 'ende_zeit' => substr($zeit, 0, 2) . ':45'];
(new Termine($pdo, $s, $chefS, true))->speichern(null, $eintrag('Suite früh', '08:00', ['ort' => 'Büro']));
(new Termine($pdo, $s, $chefS, true))->speichern(null, $eintrag('Suite spät', '15:00'));
(new Termine($pdo, $s, $annaS, false))->speichern(null, $eintrag('Privat von Anna', '12:00'));
$ks = new Kalender($pdo, $orgS, $chefS, true);
$titelAm16 = static fn(array $w): array => array_column($w['tage']['2026-12-16']['termine'], 'titel');
$w = $ks->woche('2026-12-16', '2026-12-16');
pruefe($titelAm16($w) === ['Suite früh', 'Suite spät'] && $w['quelle'] === null && $w['tage']['2026-12-16']['termine'][0] === ['titel' => 'Suite früh', 'ort' => 'Büro', 'zeit' => '08:00–08:45'],
    'Ohne externen Kalender erscheinen die Termine der Suite, fremde private nicht');
pruefe($titelAm16($ks->monat('2026-12-16', '2026-12-16')) === ['Suite früh', 'Suite spät'], 'Auch im Monat');
$feedDa = true;
AgentWeb::$dns = static fn(): array => ['93.184.216.34'];
AgentWeb::$http = static function () use (&$feedDa, $ics): array {
    return ['status' => $feedDa ? 200 : 500, 'ziel' => '', 'typ' => 'text/calendar', 'body' => $feedDa ? $ics([['UID:x', 'SUMMARY:Extern mittags', 'DTSTART:20261216T120000', 'DTEND:20261216T130000']]) : ''];
};
$ks->speichern(['quelle' => 'ical', 'adresse' => 'https://cal.example.com/s.ics']);
pruefe($titelAm16($ks->woche('2026-12-16', '2026-12-16')) === ['Suite früh', 'Extern mittags', 'Suite spät'], 'Mit externem Kalender nach Uhrzeit gemischt');
pruefe(!str_contains((string)$ks->einstellung()['zwischenspeicher'], 'Suite'), 'Termine der Suite stehen nicht im Zwischenspeicher');
$feedDa = false;
$w = $ks->woche('2026-12-23', '2026-12-16');
pruefe($w['fehler'] !== '' && $titelAm16($ks->woche('2026-12-16', '2026-12-23')) === ['Suite früh', 'Suite spät'], 'Externer Kalender fällt aus: Hinweis, Termine der Suite bleiben');

(new Benutzer($pdo, $o))->anlegen(['name' => 'Zwei', 'email' => 'zwei@woche.test', 'benutzername' => 'zwei-woche', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
AgentWeb::$http = null;
AgentWeb::$dns = null;
Konnektor::$http = null;
GoogleApi::$http = null;
