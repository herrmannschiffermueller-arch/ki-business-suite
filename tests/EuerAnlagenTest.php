<?php
// FIBU EÜR: Anlagenverzeichnis nach § 4 Abs. 3 EStG – Anschaffung neutral, AfA gerechnet, Abgang, Festschreiben, PDF, Nachrüsten.
$pdo = Db::get();
$sumMonate = fn(Euer $e, int $j) => array_sum(array_column($e->monatsergebnisse($j), 'ausgaben'));
$text = static function (string $pdf): string {
    preg_match_all('/\((?:\\\\.|[^\\\\)])*\) Tj/s', $pdf, $m);
    $teile = array_map(fn($t) => stripcslashes(substr($t, 1, -4)), $m[0]);
    return (string)iconv('Windows-1252', 'UTF-8//IGNORE', implode("\n", $teile));
};
$helfer = function (int $org) use ($pdo): array {
    $euer = new Euer($pdo, $org);
    $konto = (int)$euer->konten()[0]['id'];
    $buche = fn(string $datum, string $typ, string $name, int $brutto, int $satz) => $euer->buchen(['datum' => $datum, 'typ' => $typ, 'konto_id' => $konto,
        'kategorie_id' => $euer->kategorieNachName($name, $typ), 'text' => 'Test', 'brutto' => $brutto, 'ust_satz' => $satz]);
    return [$euer, new Anlagen($pdo, $org), $konto, $buche];
};
$basis = ['bezeichnung' => 'Maschine', 'datum' => '2026-04-10', 'betrag' => 1000000, 'methode' => 'linear', 'nd' => 5];

// ---------- Kategorie und Auswertung ----------
[$o] = testOrg($pdo, 'ea-1', 'euer');
[$euer, $an, $konto, $buche] = $helfer($o);
$namen = array_column($euer->kategorien(), 'name');
pruefe(in_array(Fibu::ANLAGE_KATEGORIE, $namen, true) && in_array(Fibu::ANLAGE_ERLOES, $namen, true), 'Neue EÜR hat die Anlagen-Kategorien');
pruefe($euer->kategorien('ausgabe')[0]['name'] !== Fibu::ANLAGE_KATEGORIE && $euer->kategorien('einnahme')[0]['name'] !== Fibu::ANLAGE_ERLOES, 'Anlagen-Kategorien sind nicht vorausgewählt');

$kauf = $buche('2026-04-10', 'ausgabe', Fibu::ANLAGE_KATEGORIE, 1190000, 19);
$id = $an->anlegen($basis);
$a = $euer->auswertung(2026);
pruefe($a['anschaffungen'] === 1000000 && $a['afa'] === 150000 && $a['summe_ausgaben'] === 150000 && $a['gewinn'] === -150000, 'Ausgabe ist nur die AfA, nicht der Kauf');
pruefe($a['vorsteuer'] === 190000 && $euer->liquiditaet() === -1190000, 'Vorsteuer und Kontostand wie beim Bezahlen');
pruefe($a['gewinn_brutto'] === -1190000, 'Überleitung entspricht dem Zahlungsfluss');
pruefe(array_column($a['ausgaben'], 'name') === ['Absetzung für Abnutzung (AfA)'], 'AfA als eigener Posten');
pruefe($euer->monatsergebnisse(2026)[12]['ausgaben'] === 150000 && $sumMonate($euer, 2026) === 150000, 'Monatswerte: AfA im Dezember');
pruefe($euer->auswertung(2027)['summe_ausgaben'] === 200000, 'Folgejahr: nur AfA');
pruefe(Fibu::ustZahllast($pdo, $o, 'euer', '2026-01-01', '2026-12-31') === -190000, 'Vorsteuer zählt in der Zahllast');

$orgDaten = (new Organisationen($pdo))->nachId($o);
$ctl = array_column((new ControllingFinanz($pdo, $orgDaten))->posten(2026), null, 'ref');
pruefe(($ctl['a:afa']['ist'][12] ?? 0) === 150000 && !in_array(Fibu::ANLAGE_KATEGORIE, array_column($ctl, 'name'), true), 'Controlling: AfA statt Anschaffung');

pruefe($an->abstimmung(2026) === null && $an->abstimmung(2027) === null, 'Abstimmung passt; Jahr ohne Buchungen ohne Hinweis');
$euer->stornieren($kauf, '2026-04-11');
$a = $euer->auswertung(2026);
pruefe($a['anschaffungen'] === 0 && $a['vorsteuer'] === 0 && $a['summe_ausgaben'] === 150000, 'Storno des Kaufs hebt Vorsteuer auf');
pruefe($an->abstimmung(2026) === ['gebucht' => 0, 'erfasst' => 1000000], 'Abstimm-Differenz wird gemeldet');

// ---------- GWG: zwei Wege, je einmal ----------
[$g] = testOrg($pdo, 'ea-gwg', 'euer');
[$eg, $ag, , $bg] = $helfer($g);
$bg('2026-02-01', 'ausgabe', 'Geringwertige Wirtschaftsgüter', 59500, 19);
$bg('2026-03-01', 'ausgabe', Fibu::ANLAGE_KATEGORIE, 83300, 19);
$ag->anlegen(['bezeichnung' => 'Monitor', 'datum' => '2026-03-01', 'betrag' => 70000, 'methode' => 'gwg', 'nd' => 1]);
pruefe($eg->auswertung(2026)['summe_ausgaben'] === 120000, 'GWG je Weg genau einmal');
pruefe($ag->liste()[0]['anlage_konto'] === '' && $ag->liste()[0]['afa_konto'] === '', 'EÜR braucht keine Sachkonten');

// ---------- Kleinunternehmer ----------
[$k] = testOrg($pdo, 'ea-klein', 'euer', ['kleinunternehmer' => 1]);
[$ek, $ak] = $helfer($k);
$ek->buchen(['datum' => '2026-04-10', 'typ' => 'ausgabe', 'konto_id' => (int)$ek->konten()[0]['id'],
    'kategorie_id' => $ek->kategorieNachName(Fibu::ANLAGE_KATEGORIE, 'ausgabe'), 'text' => 'Kauf', 'brutto' => 1190000, 'ust_satz' => 19], true);
$ak->anlegen(['betrag' => 1190000] + $basis);
$x = $ek->auswertung(2026);
pruefe($x['anschaffungen'] === 1190000 && $x['summe_ausgaben'] === 178500 && $x['vorsteuer'] === 0 && $ak->abstimmung(2026) === null, 'Kleinunternehmer: brutto als Anschaffungskosten');

// ---------- Abgang ----------
erwarteFehler(fn() => $an->abgang($id, '2028-07-15', 952000, '999999'), 'Konto', 'Erlös braucht ein Geldkonto der EÜR');
pruefe($an->nachId($id)['abgang_am'] === null, 'Abgelehnter Abgang ändert nichts');
$an->abgang($id, '2028-07-15', 952000, (string)$konto);
$a = $euer->auswertung(2028);
pruefe($a['afa'] === 100000 && $a['restbuchwert'] === 550000, 'AfA bis Juni, Restbuchwert als Ausgabe');
pruefe($a['summe_einnahmen'] === 800000 && $a['umsatzsteuer'] === 152000, 'Erlös als Einnahme mit 19 %');
pruefe($euer->monatsergebnisse(2028)[7]['ausgaben'] === 550000 && $sumMonate($euer, 2028) === 650000, 'Restbuchwert im Abgangsmonat');
pruefe($euer->auswertung(2029)['summe_ausgaben'] === 0, 'Nach dem Abgang keine AfA');
$an->abgangZuruecknehmen($id);
$a = $euer->auswertung(2028);
pruefe($a['restbuchwert'] === 0 && $a['afa'] === 200000 && $a['summe_einnahmen'] === 0 && $an->nachId($id)['abgang_am'] === null, 'Rücknahme storniert den Erlös zum Abgangsdatum');

$sid = $an->anlegen(['bezeichnung' => 'Pool', 'datum' => '2027-01-15', 'betrag' => 90000, 'methode' => 'sammel', 'nd' => 5]);
$an->abgang($sid, '2028-01-01');
pruefe($euer->auswertung(2029)['afa'] === 218000 && $euer->auswertung(2028)['restbuchwert'] === 0, 'Sammelposten läuft nach dem Abgang weiter');
$an->abgangZuruecknehmen($sid);
$an->loeschen($sid);

// ---------- Festschreiben ----------
erwarteFehler(fn() => $an->festschreiben(2026, '2026-12-23'), 'abgelaufen', 'Laufendes Jahr nicht festschreibbar');
$an->festschreiben(2027, '2028-02-01');
pruefe($an->festgeschrieben() === [2027], 'Jahr festgeschrieben');
erwarteFehler(fn() => $an->anlegen(['datum' => '2025-03-01'] + $basis), '2027', 'Nacherfassen, das ein festes Jahr ändert, wird abgelehnt');
erwarteFehler(fn() => $an->aendern($id, ['betrag' => 500000] + $basis), 'festgeschrieben', 'Ändern abgelehnt');
erwarteFehler(fn() => $an->loeschen($id), 'festgeschrieben', 'Löschen abgelehnt');
erwarteFehler(fn() => $an->abgang($id, '2027-05-01'), 'festgeschrieben', 'Abgang abgelehnt');
$spaet = $an->anlegen(['datum' => '2028-03-01'] + $basis);
pruefe($spaet > 0, 'Spätere Anschaffung bleibt möglich');
$an->abgang($id, '2028-07-15');
$an->festschreiben(2028, '2029-01-05');
erwarteFehler(fn() => $an->abgangZuruecknehmen($id), 'festgeschrieben', 'Rücknahme abgelehnt');
$an->festschreibungAufheben(2028);
$an->abgangZuruecknehmen($id);
$an->festschreibungAufheben(2027);
$an->loeschen($spaet);
pruefe($an->festgeschrieben() === [] && count($an->liste()) === 1, 'Nach dem Aufheben wieder änderbar');

// ---------- Modus ----------
erwarteFehler(fn() => Fibu::einrichten($pdo, $o, 'doppik'), 'Buchungen', 'Mit Buchungen kein Wechsel');
[$m] = testOrg($pdo, 'ea-modus', 'euer');
(new Anlagen($pdo, $m))->anlegen($basis);
Fibu::einrichten($pdo, $m, 'euer');
pruefe(true, 'Unveränderter Modus lässt sich mit Anlagen speichern');
erwarteFehler(fn() => Fibu::einrichten($pdo, $m, 'doppik'), 'Anlagen', 'Wechsel mit Anlagen abgelehnt');

// ---------- PDF ----------
[$p] = testOrg($pdo, 'ea-pdf', 'euer');
[, $ap] = $helfer($p);
$ap->anlegen(['datum' => '2023-04-10'] + $basis);
$fp = new FibuPdf($pdo, (new Organisationen($pdo))->nachId($p));
pruefe($fp->jahre('2026-12-23') === [2026, 2025, 2024, 2023], 'Jahre mit AfA sind wählbar');
foreach (['finanzamt', 'steuerberater'] as $v) {
    $t = $text($fp->pdf(2024, $v, '2026-12-23'));
    pruefe(str_contains($t, 'Anlagenspiegel') && str_contains($t, 'Absetzung für Abnutzung') && str_contains($t, 'Maschine')
        && !str_contains($t, 'nicht enthalten') && !str_contains($t, 'noch nicht gebucht'), "PDF $v mit Anlagenspiegel");
}
pruefe(str_contains(implode(' ', $fp->hinweise(2024, '2026-12-23')), 'festgeschrieben'), 'Hinweis: AfA nicht festgeschrieben');
$ap->festschreiben(2024, '2026-12-23');
pruefe(!str_contains(implode(' ', $fp->hinweise(2024, '2026-12-23')), 'festgeschrieben'), 'Nach dem Festschreiben kein Hinweis');

// ---------- Export und Nachrüsten ----------
$ex = new OrgExport($pdo, $p);
pruefe(in_array('kbs_euer_anlagen_jahre', $ex->tabellen(), true) && $ex->sql('kbs_euer_anlagen_jahre')['zeilen'] === 1, 'Festschreibung steht im Datenexport');
$pdo->prepare('DELETE FROM kbs_euer_kategorien WHERE org_id = ? AND name IN (?, ?)')->execute([$p, Fibu::ANLAGE_KATEGORIE, Fibu::ANLAGE_ERLOES]);
Db::nachruesten($pdo);
$namen = array_column((new Euer($pdo, $p))->kategorien(), 'name');
pruefe(in_array(Fibu::ANLAGE_KATEGORIE, $namen, true) && in_array(Fibu::ANLAGE_ERLOES, $namen, true), 'Bestehende EÜR bekommt die Kategorien');
pruefe(array_column((new Euer($pdo, $p))->kategorien('einnahme'), 'konto', 'name')[Fibu::ANLAGE_ERLOES] === '4900', 'Erlös-Kategorie hat ihr Sachkonto (SKR04)');
