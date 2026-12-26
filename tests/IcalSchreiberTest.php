<?php
// Export des Suite-Kalenders als iCalendar-Datei: Der eigene Leser muss dieselben Termine wieder herauslesen.
$pdo = Db::get();
[$o, $chef] = testOrg($pdo, 'ical-export');
$org = (new Organisationen($pdo))->nachId($o);
$mia = (new Benutzer($pdo, $o))->einladen(['name' => 'Mia', 'email' => 'mia@ical-export.test', 'benutzername' => 'mia-ical'], 'mitglied', $org, 'u', fn() => null);
$t = new Termine($pdo, $o, $chef, true);
$neu = static fn(string $titel, string $datum, array $mehr = []): int => $t->speichern(null, $mehr + ['titel' => $titel, 'beginn_datum' => $datum, 'beginn_zeit' => '09:15', 'ende_datum' => $datum, 'ende_zeit' => '10:45']);

$neu('Sonder; Zeichen, mit \\ und \\n', '2027-03-22', ['ort' => 'Raum 1, 2. OG', 'notiz' => "Erste Zeile\nZweite; Zeile " . str_repeat('ärgerlich lang ', 12)]);
$neu('Täglich', '2027-03-26', ['serie' => 'taeglich', 'serie_bis' => '2027-04-02']);
$woche = $neu('Wöchentlich', '2027-03-22', ['serie' => 'woechentlich']);
$t->ausfallen($woche, '2027-03-29');
$neu('Zweiwöchentlich', '2027-03-23', ['serie' => 'zweiwoechentlich']);
$neu('Monatsende', '2027-01-31', ['serie' => 'monatlich']);
$neu('Am 29.', '2027-01-29', ['serie' => 'monatlich']);
$neu('Schalttag', '2028-02-29', ['serie' => 'jaehrlich']);
$ganz = $neu('Messe', '2027-04-05', ['ganztags' => '1', 'ende_datum' => '2027-04-07', 'serie' => 'jaehrlich', 'serie_bis' => '2029-12-31']);
$neu('Punkt', '2027-05-05', ['ende_zeit' => '09:15']);
(new Termine($pdo, $o, $mia, false))->speichern(null, ['titel' => 'Privat von Mia', 'beginn_datum' => '2027-03-22', 'beginn_zeit' => '12:00', 'ende_datum' => '2027-03-22', 'ende_zeit' => '13:00']);

$ics = IcalSchreiber::datei($t->sichtbare(), 'suite.test');
$berlin = new DateTimeZone('Europe/Berlin');
$liste = static function (array $termine): array {
    $l = array_map(static fn(array $v): string => $v['start']->format('Y-m-d H:i') . ' ' . $v['ende']->format('Y-m-d H:i') . ' ' . $v['titel'], $termine);
    sort($l);
    return $l;
};
foreach ([['2027-01-01', '2027-07-01'], ['2028-01-01', '2029-05-01'], ['2029-03-01', '2030-05-01']] as [$von, $bis]) {
    $a = new DateTimeImmutable($von, $berlin);
    $b = new DateTimeImmutable($bis, $berlin);
    $soll = $liste($t->zeitraum($a, $b));
    $ist = $liste(IcalLeser::termine($ics, $a, $b, $berlin));
    pruefe($ist === $soll, "Rundlauf $von bis $bis: dieselben Termine" . ($ist === $soll ? '' : ' – fehlt: ' . implode(' | ', array_slice(array_diff($soll, $ist), 0, 3)) . ' – zu viel: ' . implode(' | ', array_slice(array_diff($ist, $soll), 0, 3))));
}
pruefe(!str_contains($ics, 'Privat von Mia'), 'Fremde private Termine fehlen');
pruefe(str_contains($ics, "UID:termin-$ganz@suite.test") && str_contains($ics, 'DTSTART;VALUE=DATE:20270405') && str_contains($ics, 'DTEND;VALUE=DATE:20270408'), 'Kennung und ganztägig mit ausschließlichem Ende');
pruefe(str_starts_with($ics, "BEGIN:VCALENDAR\r\n") && str_ends_with($ics, "END:VCALENDAR\r\n") && str_contains($ics, "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\n"), 'Rahmen und Zeitzone');
$zeilen = explode("\r\n", $ics);
pruefe(max(array_map('strlen', $zeilen)) <= 75 && !str_contains(implode('', $zeilen), "\n") && mb_check_encoding($ics, 'UTF-8')
    && array_filter($zeilen, static fn(string $z): bool => !mb_check_encoding($z, 'UTF-8')) === [], 'Zeilen höchstens 75 Oktette, Umlaute nicht zerschnitten');
pruefe(str_contains(str_replace("\r\n ", '', $ics), 'DESCRIPTION:Erste Zeile\nZweite\; Zeile'), 'Notiz mit Zeilenumbruch maskiert');

// ---------- Stabile Kennung ----------
// Der Export darf nicht vom aufgerufenen Host abhängen, sonst entstehen beim erneuten Import Dubletten
pruefe(!str_contains((string)file_get_contents(KBS_WURZEL . '/kalender/export.php'), 'HTTP_HOST'), 'Export nutzt keine Kennung aus dem aufgerufenen Host');
$probe = [['id' => 7, 'titel' => 'x', 'ort' => '', 'notiz' => '', 'start_am' => '2027-03-22 09:00:00', 'ende_am' => '2027-03-22 10:00:00', 'ganztags' => 0, 'serie' => '', 'serie_bis' => null, 'ausfall' => '']];
pruefe(str_contains(IcalSchreiber::datei($probe), "UID:termin-7@ki-business-suite\r\n"), 'Feste Kennung je Termin');
