<?php
// Einkauf, strategisch: App „Verträge“ (Fristen, Prüfkatalog, KI-Analyse) und App „Ausgaben“ (Ausgabenanalyse aus der FIBU)
$pdo = Db::get();

pruefe(isset(Apps::SCHALTBAR['vertraege'], Apps::SCHALTBAR['ausgaben']) && Apps::ausPfad('vertraege/ansehen.php') === 'vertraege' && Apps::ausPfad('ausgaben/index.php') === 'ausgaben'
    && in_array('vertraege', Apps::PAKETE['finanzen'][2], true) && in_array('ausgaben', Apps::PAKETE['finanzen'][2], true), 'Verträge und Ausgaben sind Apps im Paket Finanzen');
$einkaufMenue = array_column(menueGruppen(['paket' => 'finanzen', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column(array_slice($einkaufMenue['finanzen'], 4), 0) === ['Lieferanten', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Verträge', 'Ausgaben'], 'Menügruppe Einkauf mit allen vier Apps');

// ---------- Prüfkatalog ----------
$text = "§ 1 Der Vertrag läuft 24 Monate und verlängert sich stillschweigend um 12 Monate.\n§ 2 Die Haftung des Lieferanten ist auf 10.000 € begrenzt.\n§ 3 Bei Verzug fällt eine Vertragsstrafe an.\n§ 4 Zahlungsziel 30 Tage.";
$p = Vertraege::pruefen($text);
$namen = array_column($p['gefunden'], 'name');
pruefe(in_array('Automatische Verlängerung', $namen, true) && in_array('Haftung', $namen, true) && in_array('Vertragsstrafe', $namen, true) && in_array('Zahlungsbedingungen', $namen, true), 'Prüfkatalog erkennt Klauseln');
pruefe(in_array('Kündigung', $p['fehlend'], true) && in_array('Gewährleistung', $p['fehlend'], true) && in_array('Gerichtsstand / anwendbares Recht', $p['fehlend'], true) && !in_array('Haftung', $p['fehlend'], true), 'Fehlende wichtige Klauseln werden genannt');
pruefe(str_contains($p['gefunden'][0]['fundstelle'], 'stillschweigend') && count(array_filter($p['hinweise'], fn($h) => str_contains($h, 'Keine Preisanpassungsklausel'))) === 1, 'Fundstelle und Hinweis auf fehlende Preisanpassung');
pruefe(Vertraege::pruefen('')['hinweise'] === [] && count(Vertraege::pruefen('')['fehlend']) === 5, 'Ohne Text: nur fehlende wichtige Klauseln');

// ---------- Fristen ----------
$v = ['ende' => '2026-12-31', 'kuendigungsfrist_tage' => 90, 'verlaengerung_monate' => 0];
$f = Vertraege::fristen($v, '2026-12-10');
pruefe($f['tage'] === 21 && $f['stufe'] === 'kritisch' && $f['kuendigen_bis'] === null, 'Ohne Verlängerung: bis 30 Tage vor Ende kritisch, keine Kündigung nötig');
pruefe(Vertraege::fristen($v, '2026-10-15')['stufe'] === 'bald' && Vertraege::fristen($v, '2026-03-01')['stufe'] === 'ok', 'Bald (bis 90 Tage) und ok');
pruefe(Vertraege::fristen($v, '2027-02-01')['stufe'] === 'abgelaufen', 'Nach dem Ende ohne Verlängerung: abgelaufen');
$vv = ['ende' => '2026-12-31', 'kuendigungsfrist_tage' => 90, 'verlaengerung_monate' => 12];
$f = Vertraege::fristen($vv, '2026-11-29');
pruefe($f['ende'] === '2027-12-31' && $f['kuendigen_bis'] === '2027-10-02', 'Automatische Verlängerung: Frist verpasst, nächstes Laufzeitende');
pruefe(Vertraege::fristen(['ende' => null, 'kuendigungsfrist_tage' => 30, 'verlaengerung_monate' => 0])['stufe'] === 'unbefristet', 'Unbefristet');

// ---------- Verträge speichern ----------
[$org] = testOrg($pdo, 'str-a', 'euer');
[$fremd] = testOrg($pdo, 'str-b', 'euer');
$l = new Lieferanten($pdo, $org);
$lid = $l->anlegen(['firmenname' => 'Stahlwerk Nord GmbH']);
$vt = new Vertraege($pdo, $org);
erwarteFehler(fn() => $vt->speichern(null, ['kontakt_id' => 999999, 'titel' => 'X', 'beginn' => '2026-01-01']), 'Lieferanten', 'Lieferant ist Pflicht');
erwarteFehler(fn() => $vt->speichern(null, ['kontakt_id' => $lid, 'titel' => '', 'beginn' => '2026-01-01']), 'Titel', 'Titel ist Pflicht');
erwarteFehler(fn() => $vt->speichern(null, ['kontakt_id' => $lid, 'titel' => 'X', 'beginn' => '2026-05-01', 'ende' => '2026-04-01']), 'vor dem Beginn', 'Ende vor Beginn abgelehnt');
erwarteFehler(fn() => $vt->speichern(null, ['kontakt_id' => $lid, 'titel' => 'X', 'beginn' => '2026-01-01', 'kuendigungsfrist' => 'abc']), 'Kündigungsfrist', 'Frist muss eine Zahl sein');
$vid = $vt->speichern(null, ['kontakt_id' => $lid, 'titel' => 'Rahmenvertrag Band', 'beginn' => '2025-01-01', 'ende' => '2026-12-31', 'kuendigungsfrist' => '90', 'verlaengerung' => '12', 'volumen' => '120.000,00', 'text' => $text]);
$bei = $vt->nachId($vid);
pruefe($bei['titel'] === 'Rahmenvertrag Band' && (int)$bei['volumen_cent'] === 12000000 && $bei['firmenname'] === 'Stahlwerk Nord GmbH', 'Vertrag gespeichert und gelesen');
pruefe($vt->liste('2026-11-29')[0]['fristen']['stufe'] === 'ok', 'Liste mit Fristen (verlängert, daher ok)');
$vid2 = $vt->speichern(null, ['kontakt_id' => $lid, 'titel' => 'Lieferung Blech', 'beginn' => '2025-01-01', 'ende' => '2026-12-20', 'kuendigungsfrist' => '30']);
pruefe($vt->liste('2026-11-29')[0]['id'] === $vid2 && $vt->liste('2026-11-29')[0]['fristen']['stufe'] === 'kritisch', 'Dringendster Vertrag steht oben');
$vt->speichern($vid2, ['kontakt_id' => $lid, 'titel' => 'Lieferung Blech neu', 'beginn' => '2025-01-01', 'ende' => '2026-12-20', 'kuendigungsfrist' => '30']);
pruefe($vt->nachId($vid2)['titel'] === 'Lieferung Blech neu', 'Vertrag ändern');
$vf = new Vertraege($pdo, $fremd);
pruefe($vf->nachId($vid) === null && $vf->liste() === [], 'Andere Organisation sieht keine Verträge');
erwarteFehler(fn() => $vf->analyseSpeichern($vid, 'x'), 'nicht gefunden', 'Fremder Vertrag nicht änderbar');
$vf->loeschen($vid2);
pruefe($vt->nachId($vid2) !== null, 'Fremde Organisation kann nicht löschen');
$vt->loeschen($vid2);
pruefe($vt->nachId($vid2) === null, 'Vertrag löschen');

// ---------- KI-Analyse (Attrappe) ----------
$antworten = [];
$anfragen = [];
$attrappe = new class ($antworten, $anfragen) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$ki = new EinkaufAgent($pdo, $org, $attrappe);
Agent::schluesselSpeichern($pdo, $org, 'mistral', 'test-schluessel-123', 'mistral-large-latest');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
erwarteFehler(fn() => $ki->vertragsAnalyse('X', 'Y', '  '), 'Vertragstext', 'Ohne Text keine Analyse');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'a1', 'name' => 'analyse_speichern', 'input' => ['zusammenfassung' => 'Rahmenvertrag über 24 Monate.', 'risiken' => '- Haftung begrenzt', 'verhandlungspunkte' => '- Preisgleitklausel']]], 'stop_reason' => 'tool_use']];
$analyse = $ki->vertragsAnalyse('Rahmenvertrag Band', 'Stahlwerk Nord GmbH', $text);
pruefe(str_contains($analyse, "Zusammenfassung:\nRahmenvertrag") && str_contains($analyse, 'Risiken:') && str_contains($analyse, 'Verhandlungspunkte:'), 'KI-Analyse mit drei Abschnitten');
pruefe(array_column($anfragen[0]['tools'], 'name') === ['analyse_speichern'] && str_contains($anfragen[0]['messages'][0]['content'][0]['text'], 'verlängert sich stillschweigend'), 'KI bekommt nur das Analysewerkzeug und den Vertragstext');
$vt->analyseSpeichern($vid, $analyse);
pruefe($vt->nachId($vid)['analyse'] === $analyse, 'Analyse gespeichert (verschlüsselt, lesbar)');

// ---------- Ausgabenanalyse (EÜR) ----------
$e = new Euer($pdo, $org);
$konto = (int)$e->konten()[0]['id'];
$kats = $e->kategorien('ausgabe');
$katA = (int)$kats[0]['id'];
$katB = (int)$kats[1]['id'];
$katC = (int)$kats[2]['id'];
$buche = fn(string $datum, int $kat, int $netto) => $e->buchen(['datum' => $datum, 'typ' => 'ausgabe', 'konto_id' => $konto, 'kategorie_id' => $kat, 'text' => 'Test', 'brutto' => $netto, 'ust_satz' => 0]);
foreach (['2025-02-10' => [$katA, 40000], '2025-03-10' => [$katB, 10000], '2026-01-10' => [$katA, 70000], '2026-02-10' => [$katA, 20000], '2026-03-10' => [$katB, 15000],
    '2026-04-10' => [$katC, 5000], '2026-05-10' => [$katB, 5000], '2026-06-10' => [$katA, 5000], '2026-07-10' => [$katC, 5000]] as $d => [$k, $n]) {
    $buche($d, $k, $n);
}
$ausg = new Ausgaben($pdo, $org, 'euer');
pruefe($ausg->jahre() === [2026, 2025], 'Jahre mit Ausgaben, neuestes zuerst');
$a = $ausg->analyse(2026);
pruefe($a['summe'] === 125000 && $a['vorjahr'] === 50000, 'Summe 2026 und Vorjahr');
pruefe($a['posten'][0]['betrag'] === 95000 && $a['posten'][0]['anteil'] === 76.0 && $a['posten'][0]['klasse'] === 'A', 'Größter Posten: Anteil und Klasse A');
pruefe($a['posten'][0]['veraenderung'] === 137.5 && $a['posten'][1]['veraenderung'] === 100.0, 'Veränderung zum Vorjahr (95.000 gegen 40.000 = +137,5 %)');
$klassen = array_column($a['posten'], 'klasse');
pruefe($klassen === ['A', 'A', 'B'], 'ABC-Klassen nach kumuliertem Anteil (76 % | 92 % | 100 %)');
pruefe($a['monate'][1] === 70000 && $a['auffaellig'] === [1], 'Auffälliger Monat: Januar über 150 % des Durchschnitts');
pruefe(count(array_filter($a['hinweise'], fn($h) => str_contains($h, 'gestiegen'))) >= 1 && count(array_filter($a['hinweise'], fn($h) => str_contains($h, 'Januar'))) === 1, 'Hinweise: Preisanstieg und auffälliger Monat');
pruefe(str_contains(Ausgaben::zusammenfassung(2026, $a), 'Ausgaben 2026 gesamt: 1.250,00 €') && !str_contains(Ausgaben::zusammenfassung(2026, $a), 'Test'), 'Zusammenfassung für die KI nur mit Summen, ohne Buchungstexte');
pruefe((new Ausgaben($pdo, $fremd, 'euer'))->analyse(2026)['summe'] === 0 && (new Ausgaben($pdo, $fremd, 'euer'))->jahre() === [], 'Andere Organisation: keine Ausgaben');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'k1', 'name' => 'kommentar_speichern', 'input' => ['text' => '- Posten bündeln']]], 'stop_reason' => 'tool_use']];
pruefe($ki->ausgabenKommentar(Ausgaben::zusammenfassung(2026, $a)) === '- Posten bündeln', 'KI-Kommentar zur Ausgabenanalyse');
