<?php
// Finanzcontrolling: Budget (Verteilung, Vorjahr, Freigabe), Soll-Ist, Liquidität, Kennzahlen, offene Posten – EÜR und Doppik
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'ctlf', 'euer', ['steuernummer' => '203/111/22222']);
[$fremd] = testOrg($pdo, 'ctlf-fremd', 'euer');
$orgs = new Organisationen($pdo);
$orgZeile = $orgs->nachId($org);
$euer = new Euer($pdo, $org);
$konto = $euer->kontoSpeichern(null, 'Bank', 'bank', '10.000,00');
$erloes = $euer->kategorieNachName('Umsatzerlöse', 'einnahme');
$miete = $euer->kategorieAnlegen('Miete CTL', 'ausgabe');
$buche = fn(string $datum, string $typ, int $kat, int $netto) => $euer->buchen(['datum' => $datum, 'typ' => $typ, 'konto_id' => $konto, 'kategorie_id' => $kat, 'text' => 'x', 'brutto' => $netto, 'ust_satz' => 0]);
$buche('2025-01-10', 'einnahme', $erloes, 800000);
$buche('2025-02-10', 'ausgabe', $miete, 100000);
$buche('2026-01-10', 'einnahme', $erloes, 1000000);
$buche('2026-02-10', 'einnahme', $erloes, 500000);
$buche('2026-01-05', 'ausgabe', $miete, 150000);
$buche('2026-02-05', 'ausgabe', $miete, 150000);

$cf = new ControllingFinanz($pdo, $orgZeile);
$posten = array_column($cf->posten(2026), null, 'ref');
pruefe($posten["k:$erloes"]['typ'] === 'ertrag' && $posten["k:$erloes"]['ist'][1] === 1000000 && $posten["k:$miete"]['ist'][2] === 150000, 'Ist je Kategorie und Monat');

// ---------- Budget ----------
$leer = array_fill(1, 12, '');
$cf->budgetSpeichern(2026, ["k:$erloes" => ['jahr' => '120.000,05', 'monate' => $leer], "k:$miete" => ['jahr' => '', 'monate' => [1 => '1.000', 2 => '1.000', 3 => '2.000'] + $leer]]);
$b = $cf->budget(2026);
pruefe($b["k:$erloes"][1] === 1000000 && $b["k:$erloes"][12] === 1000005 && array_sum($b["k:$erloes"]) === 12000005, 'Jahreswert auf zwölf Monate verteilt, Rest im Dezember');
pruefe($b["k:$miete"][3] === 200000 && $b["k:$miete"][4] === 0 && array_sum($b["k:$miete"]) === 400000, 'Einzelne Monatswerte');
$alsEingabe = fn(array $m) => array_map(fn($c) => Geld::format($c), $m);
$cf->budgetSpeichern(2026, ["k:$miete" => ['jahr' => '4.000,00', 'monate' => [4 => '500'] + $alsEingabe($b["k:$miete"])]]);
pruefe($cf->budget(2026)["k:$miete"][4] === 50000 && array_sum($cf->budget(2026)["k:$miete"]) === 450000, 'Geänderter Monat zählt, unveränderter Jahreswert verteilt nicht neu');
$cf->budgetSpeichern(2026, ["k:$miete" => ['jahr' => '24.000', 'monate' => $alsEingabe($cf->budget(2026)["k:$miete"])]]);
pruefe($cf->budget(2026)["k:$miete"] === array_fill(1, 12, 200000), 'Geänderter Jahreswert wird neu verteilt');
erwarteFehler(fn() => $cf->budgetSpeichern(2026, ["k:$miete" => ['jahr' => '-5', 'monate' => $leer]]), 'negativ', 'Kein negatives Budget');
erwarteFehler(fn() => $cf->budgetSpeichern(2026, ['k:999999' => ['jahr' => '5', 'monate' => $leer]]), 'Posten', 'Unbekannter Posten abgelehnt');
erwarteFehler(fn() => $cf->budgetSpeichern(1900, []), 'Jahr', 'Unsinniges Jahr abgelehnt');
$roh = $pdo->query("SELECT HEX(betrag) FROM kbs_ctl_budget_werte WHERE org_id = $org LIMIT 1")->fetchColumn();
pruefe(str_starts_with((string)hex2bin((string)$roh), 'kbs1:'), 'Planwerte verschlüsselt gespeichert');

// ---------- Soll-Ist ----------
$s = $cf->sollIst(2026, 2);
$z = array_column($s['zeilen'], null, 'ref');
pruefe($z["k:$erloes"]['plan_bis'] === 2000000 && $z["k:$erloes"]['ist_bis'] === 1500000 && $z["k:$erloes"]['abw'] === -500000 && $z["k:$erloes"]['gut'] === false, 'Erlöse unter Plan sind schlecht');
pruefe($z["k:$miete"]['abw'] === -100000 && $z["k:$miete"]['gut'] === true && $z["k:$miete"]['abw_prozent'] === -25.0, 'Aufwand unter Plan ist gut');
pruefe($z["k:$erloes"]['prognose'] === 1500000 + 12000005 - 2000000, 'Hochrechnung: Ist bisher plus Plan der restlichen Monate');
pruefe($s['summen']['ergebnis']['ist_bis'] === 1200000 && $s['summen']['ergebnis']['plan_bis'] === 1600000, 'Ergebnis Soll und Ist');

// ---------- Freigabe ----------
$cf->freigeben(2026, $admin);
pruefe($cf->status(2026)['freigegeben'] && $cf->status(2026)['von'] === 'Admin ctlf', 'Freigabe mit Name');
erwarteFehler(fn() => $cf->budgetSpeichern(2026, ["k:$miete" => ['jahr' => '1', 'monate' => $leer]]), 'freigegeben', 'Freigegebenes Budget ist gesperrt');
erwarteFehler(fn() => $cf->vorjahrUebernehmen(2026, '0'), 'freigegeben', 'Auch keine Übernahme');
$cf->freigabeAufheben(2026);
pruefe(!$cf->status(2026)['freigegeben'], 'Freigabe aufgehoben');
erwarteFehler(fn() => $cf->freigeben(2027, $admin), 'Planwerte', 'Leeres Budget nicht freigebbar');

// ---------- Vorjahr übernehmen ----------
$n = $cf->vorjahrUebernehmen(2027, '10');
$b27 = $cf->budget(2027);
pruefe($n === 2 && $b27["k:$erloes"][1] === 1100000 && $b27["k:$erloes"][2] === 550000 && $b27["k:$miete"][1] === 165000, 'Vorjahres-Ist mit Aufschlag');
pruefe($cf->vorjahrUebernehmen(2027, '50') === 0, 'Vorhandene Planwerte bleiben');

// ---------- Mandantentrennung ----------
$cfF = new ControllingFinanz($pdo, $orgs->nachId($fremd));
pruefe($cfF->budget(2026) === [] && $cfF->sollIst(2026, 12)['zeilen'] === [], 'Fremde Organisation sieht nichts');

// ---------- Einstellungen ----------
$ce = new ControllingEinstellungen($pdo, $org);
pruefe($ce->lesen() === ['zuschlag' => 21, 'mindestbestand' => 0], 'Vorgaben');
$ce->speichern(['zuschlag' => '25', 'mindestbestand' => '5.000']);
pruefe($ce->lesen() === ['zuschlag' => 25, 'mindestbestand' => 500000], 'Gespeichert');
erwarteFehler(fn() => $ce->speichern(['zuschlag' => '500', 'mindestbestand' => '0']), 'Zuschlag', 'Zuschlag begrenzt');

// ---------- Liquidität ----------
$kunde = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Zahler AG', 'strasse' => 'Gasse 2', 'plz' => '91541', 'ort' => 'Rothenburg']);
$lieferant = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Lieferant AG', 'lieferant' => 1]);
$re = new Rechnungen($pdo, $org);
$rechnung = function (string $datum, string $faellig, string $netto) use ($re, $kunde): int {
    $id = $re->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => $datum, 'faellig_am' => $faellig, 'betreff' => 'R'], [['text' => 'L', 'menge' => '1', 'einzelpreis' => $netto, 'ust_satz' => 0]]);
    $re->stellen($id);
    return $id;
};
$rechnung('2026-02-01', '2026-02-15', '2.000');  // am Stichtag überfällig (15 Tage)
$rechnung('2026-03-01', '2026-03-20', '3.000');  // fällig in Woche 3
$bez = $rechnung('2026-01-01', '2026-01-15', '1.000');
$re->bezahlt($bez, '2026-01-25', $konto);
$pdo->prepare('INSERT INTO kbs_einkauf_eingangsrechnungen (org_id, kontakt_id, rechnungsnummer, datum, faellig, netto_cent, ust_satz, brutto_cent, status) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)')
    ->execute([$org, $lieferant, 'E1', '2026-03-01', '2026-03-10', 150000000, 150000000, 'erfasst']);
(new Personal($pdo, $org))->mitarbeiterSpeichern(null, ['vorname' => 'Max', 'nachname' => 'Lohn', 'eintritt' => '2020-01-01', 'gehalt' => '2.000', 'arbeitstage' => [1, 2, 3, 4, 5], 'wochenstunden' => '40', 'urlaubstage' => '30']);
(new Vertraege($pdo, $org))->speichern(null, ['kontakt_id' => $lieferant, 'titel' => 'Wartung', 'beginn' => '2026-01-01', 'ende' => '', 'volumen' => '1.200', 'kuendigungsfrist' => '0', 'verlaengerung' => '0']);
$orgZeile = $orgs->nachId($org);
$bank = (new Euer($pdo, $org))->liquiditaet();
$l = (new ControllingFinanz($pdo, $orgZeile))->liquiditaet($orgZeile, '2026-03-02');
$arten = fn(string $art) => array_values(array_filter($l['posten'], fn($p) => $p['art'] === $art));
pruefe($l['start'] === $bank && count($l['wochen']) === 13 && $l['wochen'][0]['von'] === '2026-03-02' && $l['wochen'][12]['bis'] === '2026-05-31', 'Start beim Kontostand, 13 Wochen');
pruefe(count($arten('rechnung')) === 2 && $arten('rechnung')[0]['betrag'] === 200000 && $arten('rechnung')[0]['datum'] === '2026-03-02' && $arten('rechnung')[0]['ueberfaellig'], 'Offene Rechnungen; überfällige zählen sofort');
pruefe(count($arten('eingang')) === 1 && $arten('eingang')[0]['betrag'] === -150000000, 'Eingangsrechnung als Abfluss');
pruefe(array_column($arten('gehalt'), 'datum') === ['2026-03-31', '2026-04-30', '2026-05-31'] && $arten('gehalt')[0]['betrag'] === -250000, 'Gehälter am Monatsende mit Zuschlag');
pruefe(array_column($arten('vertrag'), 'datum') === ['2026-04-01', '2026-05-01'] && $arten('vertrag')[0]['betrag'] === -10000, 'Verträge monatlich ein Zwölftel');
$summe = $l['start'] + array_sum(array_column($l['posten'], 'betrag'));
pruefe($l['wochen'][12]['saldo'] === $summe && $l['wochen'][1]['warnung'] && !$l['wochen'][0]['warnung'], 'Fortgeschriebener Bestand mit Warnung unter dem Mindestbestand');
pruefe((new ControllingFinanz($pdo, $orgZeile))->liquiditaet($orgZeile, '2026-03-02', false)['posten'] !== $l['posten'], 'Verträge abwählbar');
$ohne = ['benutzer_apps_aus' => 'personal,eingangsrechnungen'] + $orgZeile;
$l2 = (new ControllingFinanz($pdo, $ohne))->liquiditaet($ohne, '2026-03-02');
pruefe(array_filter($l2['posten'], fn($p) => in_array($p['art'], ['gehalt', 'eingang'], true)) === [] && $l2['fehlt'] === ['Eingangsrechnungen', 'Personal (Gehälter)'], 'Ohne Recht auf die Quelle bleibt sie außen vor und wird genannt');

// ---------- Kennzahlen ----------
$k = (new ControllingFinanz($pdo, $orgZeile))->kennzahlen(2026, 2);
pruefe($k['ertrag'] === 1500000 + 100000 && $k['aufwand'] === 300000 && $k['ergebnis'] === 1300000 && $k['vorjahr']['ertrag'] === 800000 && $k['vorjahr']['aufwand'] === 100000, 'Kennzahlen mit Vorjahresvergleich');
pruefe($k['rendite'] === 81.3 && $k['top'][0]['name'] === 'Miete CTL' && $k['top'][0]['anteil'] === 18.8, 'Rendite und größte Kosten');

// ---------- Offene Posten ----------
$o = (new ControllingFinanz($pdo, $orgZeile))->offenePosten('2026-05-01');
pruefe($o['summe'] === 500000 && $o['stufen']['31–60 Tage'] === 300000 && $o['stufen']['61–90 Tage'] === 200000 && $o['stufen']['nicht fällig'] === 0, 'Altersstruktur');
pruefe($o['kunden'][0]['name'] === 'Zahler AG' && $o['kunden'][0]['offen'] === 500000 && $o['kunden'][0]['anzahl'] === 2 && $o['kunden'][0]['max_tage'] === 75, 'Je Kunde');
pruefe($o['zahlungsdauer'] === 24 && $o['verzug'] === 10, 'Zahlungsdauer und Verzug der bezahlten Rechnungen');

// ---------- Doppelte Buchführung ----------
[$dorg] = testOrg($pdo, 'ctlf-dp', 'doppik');
$d = $orgs->nachId($dorg);
$rahmen = Kontenrahmen::fuerOrgId($pdo, $dorg);
$dj = new DpJahre($pdo, $dorg);
if ($dj->nachJahr(2026) === null) {
    $dj->anlegen(2026);
}
$bankNr = Kontenrahmen::liquide($rahmen)[1] === '1299' ? '1200' : '1800';
$erloesNr = Kontenrahmen::konto($rahmen, 'erloese');
(new DpBuchungen($pdo, $dorg))->buchen('2026-01-15', 'Erlös', [['konto' => $bankNr, 'soll' => 500000], ['konto' => $erloesNr, 'haben' => 500000]]);
$cd = new ControllingFinanz($pdo, $d);
$dp = array_column($cd->posten(2026), null, 'ref');
pruefe(isset($dp["d:$erloesNr"]) && $dp["d:$erloesNr"]['ist'][1] === 500000 && $dp["d:$erloesNr"]['typ'] === 'ertrag', 'Doppik: Ist je Erlöskonto');
$aufwand = array_values(array_filter($cd->planbar(), fn($p) => $p['typ'] === 'aufwand'))[0]['ref'];
$cd->budgetSpeichern(2026, [$aufwand => ['jahr' => '1.200', 'monate' => $leer]]);
pruefe(array_column($cd->sollIst(2026, 12)['zeilen'], null, 'ref')[$aufwand]['plan_jahr'] === 120000, 'Doppik: Aufwandskonto planbar');
pruefe($cd->liquiditaet($d, '2026-03-02')['start'] === 500000 && $cd->kennzahlen(2026, 12)['ertrag'] === 500000, 'Doppik: Liquidität und Kennzahlen');
