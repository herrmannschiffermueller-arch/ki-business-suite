<?php
// Vertriebscontrolling: Umsatzziele, Rechnungsumsatz, Auftragseingang, Prognose, Trichter, ABC-Analyse
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'ctlv', 'euer', ['steuernummer' => '203/111/33333']);
[$fremd, $fremdAdmin] = testOrg($pdo, 'ctlv-fremd', 'euer');
$vera = (new Benutzer($pdo, $org))->anlegen(['name' => 'Vera Verkauf', 'email' => 'v@ctlv.test', 'benutzername' => 'vera-ctlv',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$kontakte = new Kontakte($pdo, $org);
$kunde = fn(string $n) => $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => $n, 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'kunde' => '1']);
[$a, $b, $c, $alt] = [$kunde('Anker AG'), $kunde('Birke GmbH'), $kunde('Ceder KG'), $kunde('Damals OHG')];
$crm = new Crm($pdo, $org);
$chance = fn(string $titel, string $phase, string $wert, array $mehr = []) => $crm->speichern(null, ['titel' => $titel, 'phase' => $phase, 'wert' => $wert] + $mehr, $admin);
$gew = $chance('Gewonnen mit Rechnung', 'angebot', '8.000', ['verantwortlich_id' => $vera, 'erwartet_am' => '2026-02-20']);
$crm->setzePhase($gew, 'gewonnen', $admin);
$pdo->exec("UPDATE kbs_crm_phasen SET zeitpunkt = '2026-01-01 10:00:00' WHERE chance_id = $gew AND nach = 'angebot'");
$pdo->exec("UPDATE kbs_crm_phasen SET zeitpunkt = '2026-01-21 10:00:00' WHERE chance_id = $gew AND nach = 'gewonnen'");
$verl = $chance('Verloren', 'angebot', '2.000');
$crm->setzePhase($verl, 'verloren', $admin);
$pdo->exec("UPDATE kbs_crm_phasen SET zeitpunkt = '2026-02-01 10:00:00' WHERE chance_id = $verl AND nach = 'angebot'");
$pdo->exec("UPDATE kbs_crm_phasen SET zeitpunkt = '2026-02-11 10:00:00' WHERE chance_id = $verl AND nach = 'verloren'");
$offen = $chance('Offen im Juni', 'angebot', '10.000', ['verantwortlich_id' => $vera, 'erwartet_am' => '2026-06-15']);          // 50 %
$spaet = $chance('Überfällig', 'verhandlung', '4.000', ['erwartet_am' => '2026-02-01', 'naechster_schritt' => 'Anrufen', 'naechster_schritt_am' => '2026-02-15']); // 75 %
$ohne = $chance('Ohne Termin', 'neu', '1.000');
$naechstes = $chance('Nächstes Jahr', 'neu', '50.000', ['erwartet_am' => '2027-03-01']);
$pdo->exec("UPDATE kbs_crm_phasen SET zeitpunkt = '2026-01-10 09:00:00' WHERE chance_id = $offen");
$pdo->exec("UPDATE kbs_crm_phasen SET zeitpunkt = '2026-03-20 09:00:00' WHERE chance_id IN ($spaet, $ohne, $naechstes)");

$re = new Rechnungen($pdo, $org);
$rechnung = function (int $kontakt, string $datum, string $netto, array $mehr = [], bool $stellen = true) use ($re): int {
    $id = $re->entwurfSpeichern(null, ['kontakt_id' => $kontakt, 'datum' => $datum, 'faellig_am' => $datum, 'betreff' => 'R'] + $mehr, [['text' => 'L', 'menge' => '1', 'einzelpreis' => $netto, 'ust_satz' => 19]]);
    if ($stellen) {
        $re->stellen($id);
    }
    return $id;
};
$rechnung($a, '2026-01-25', '8.000', ['chance_id' => $gew]);
$rechnung($b, '2026-02-10', '1.500');
$rechnung($c, '2026-03-05', '500');
$rechnung($a, '2025-05-05', '4.000');
$rechnung($alt, '2025-06-05', '900');
$rechnung($b, '2026-03-06', '99.000', [], false); // Entwurf zählt nicht
$storno = $rechnung($b, '2026-03-07', '77.000');
$re->stornieren($storno);

$cv = new ControllingVertrieb($pdo, $org);
$u = $cv->umsatz(2026);
pruefe($u['firma'][1] === 800000 && $u['firma'][2] === 150000 && $u['firma'][3] === 50000 && array_sum($u['firma']) === 1000000, 'Netto-Rechnungsumsatz ohne Entwurf und Storno');
pruefe($u['je'][$vera][1] === 800000 && array_sum($u['je'][0] ?? []) === 200000, 'Je Person über die Chance, sonst nicht zugeordnet');
pruefe($cv->auftragseingang(2026)['firma'][1] === 800000 && $cv->auftragseingang(2026)['je'][$vera][1] === 800000, 'Auftragseingang im Monat des Gewinns');

// ---------- Ziele ----------
$leer = array_fill(1, 12, '');
$cv->zieleSpeichern(2026, [0 => ['jahr' => '60.000', 'monate' => $leer], $vera => ['jahr' => '24.000', 'monate' => $leer]]);
$ziele = $cv->ziele(2026);
pruefe($ziele[0][1] === 500000 && $ziele[$vera][12] === 200000, 'Ziele für Firma und Person, verteilt');
erwarteFehler(fn() => $cv->zieleSpeichern(2026, [$fremdAdmin => ['jahr' => '5', 'monate' => $leer]]), 'Benutzer', 'Fremder Benutzer abgelehnt');
$z = $cv->zielerreichung(2026, 3);
$je = array_column($z['zeilen'], null, 'benutzer_id');
pruefe($z['firma']['ziel_bis'] === 1500000 && $z['firma']['ist_bis'] === 1000000 && $z['firma']['quote'] === 66.7, 'Zielerreichung Firma');
pruefe($je[$vera]['name'] === 'Vera Verkauf' && $je[$vera]['ist_bis'] === 800000 && $je[$vera]['quote'] === 133.3 && $je[0]['ist_bis'] === 200000, 'Zielerreichung je Person');
pruefe($z['summe_personen'] === 2400000 && $z['firma']['ziel_jahr'] === 6000000, 'Summe der Personenziele zum Abgleich');
$cv->zieleSpeichern(2026, [$vera => ['jahr' => '', 'monate' => $leer]]);
pruefe(!isset($cv->ziele(2026)[$vera]), 'Ziel entfernt');

// ---------- Prognose ----------
$p = $cv->prognose(2026, '2026-04-01');
pruefe($p['ist'] === 1000000 && $p['pipeline'] === 800000 && $p['prognose'] === 1800000, 'Prognose = Ist plus gewichtete Pipeline des Jahres');
pruefe($p['monate'][6]['pipeline'] === 500000 && $p['monate'][4]['pipeline'] === 300000, 'Überfällige Chancen zählen im laufenden Monat');
pruefe(count($p['chancen']) === 2 && $p['ohne_datum']['anzahl'] === 1 && $p['ohne_datum']['gewichtet'] === 10000, 'Ohne Termin gesondert, nächstes Jahr nicht dabei');
pruefe($p['ziel'] === 6000000 && $p['deckung'] === 30.0, 'Deckung des Jahresziels');
pruefe($cv->prognose(2027, '2026-04-01')['pipeline'] === 500000 && $cv->prognose(2025, '2026-04-01')['pipeline'] === 0, 'Folgejahr nur eigene Termine, Vorjahr ohne Pipeline');
$rechnung($c, '2026-03-08', '100', ['chance_id' => $offen]);
pruefe($cv->prognose(2026, '2026-04-01')['pipeline'] === 300000, 'Abgerechnete Chance nicht doppelt');

// ---------- Trichter ----------
$t = $cv->trichter(2026, '2026-04-01');
$ph = array_column($t['phasen'], null, 'phase');
pruefe($ph['angebot']['anzahl'] === 1 && $ph['angebot']['wert'] === 1000000 && $ph['neu']['anzahl'] === 2 && $ph['verhandlung']['gewichtet'] === 300000, 'Offene Chancen je Phase');
pruefe($t['gewonnen'] === 1 && $t['verloren'] === 1 && $t['quote'] === 50.0 && $t['quote_wert'] === 80.0, 'Abschlussquote nach Anzahl und Wert');
pruefe($ph['angebot']['tage'] === 15, 'Mittlere Verweildauer aus dem Protokoll');
pruefe(array_column($t['liegen'], 'id') === [$offen] && $t['liegen'][0]['tage'] === 81, 'Seit über 30 Tagen unverändert');
pruefe(array_column($t['schritte'], 'id') === [$spaet], 'Überfällige nächste Schritte');

// ---------- Kunden ----------
$k = $cv->kunden(2026);
pruefe($k['summe'] === 1010000 && array_column($k['kunden'], 'name') === ['Anker AG', 'Birke GmbH', 'Ceder KG'] && array_column($k['kunden'], 'klasse') === ['A', 'A', 'B'], 'ABC-Klassen');
pruefe($k['kunden'][0]['veraenderung'] === 100.0 && $k['top1'] === 79.2 && $k['top3'] === 100.0, 'Vorjahresvergleich und Konzentration');
pruefe(array_column($k['verloren'], 'name') === ['Damals OHG'] && $k['verloren'][0]['vorjahr'] === 90000, 'Kunden ohne Umsatz in diesem Jahr');

$f = new ControllingVertrieb($pdo, $fremd);
pruefe($f->kunden(2026)['summe'] === 0 && $f->ziele(2026) === [] && $f->trichter(2026, '2026-04-01')['liegen'] === [], 'Mandantentrennung');
