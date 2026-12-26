<?php
// Eigene Nummern der Eingangsrechnungen (ER-00001-Jahr) und Belegnummern der Buchungen zu Rechnungen (RE-…, ER-…)
$pdo = Db::get();
$anlegen = function (string $kuerzel, string $fibu) use ($pdo): array {
    [$o] = testOrg($pdo, $kuerzel, $fibu);
    $pdo->prepare('UPDATE kbs_organisationen SET steuernummer = ? WHERE id = ?')->execute([Tresor::zu($o, '203/999/00000'), $o]);
    return [$o, new Eingangsrechnungen($pdo, $o), (new Lieferanten($pdo, $o))->anlegen(['firmenname' => 'Super Farben GmbH'])];
};
$belege = function (int $o, string $tabelle) use ($pdo): array {
    return $pdo->query("SELECT belegnummer FROM $tabelle WHERE org_id = $o ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
};

// ---------- Vergabe ----------
[$o, $er, $l] = $anlegen('ern-a', 'euer');
[, $er2, $l2] = $anlegen('ern-b', 'euer');
$basis = ['kontakt_id' => $l, 'rechnungsnummer' => 'L-1', 'datum' => '2026-12-25', 'netto' => '100,00', 'ust_satz' => '19'];
$nr = fn(int $id): string => (string)$er->nachId($id)['er_nummer'];
$a = $er->speichern(null, $basis);
pruefe($nr($a) === 'ER-00001-2026', 'Erste Nummer ER-00001-2026');
erwarteFehler(fn() => $er->speichern(null, ['netto' => ''] + $basis), 'Bruttobetrag', 'Fehlerhafte Eingabe abgelehnt');
$pdo->beginTransaction();
$er->speichern(null, ['rechnungsnummer' => 'L-weg'] + $basis);
$pdo->rollBack();
$b = $er->speichern(null, ['rechnungsnummer' => ''] + $basis);
pruefe($nr($b) === 'ER-00002-2026', 'Zählt weiter; nach Fehler und Rücknahme ist keine Nummer verbraucht');
pruefe($nr($er->speichern(null, ['datum' => '2027-01-02', 'rechnungsnummer' => 'L-3'] + $basis)) === 'ER-00001-2027', 'Neues Jahr beginnt bei 00001');
pruefe($er2->nachId($er2->speichern(null, ['kontakt_id' => $l2] + $basis))['er_nummer'] === 'ER-00001-2026', 'Jede Organisation zählt für sich');
$er->speichern($a, ['datum' => '2027-01-05', 'er_nummer' => 'ER-99999-2026'] + $basis);
pruefe($nr($a) === 'ER-00001-2026', 'Bearbeiten ändert die Nummer nicht');
$weg = $er->speichern(null, ['rechnungsnummer' => 'L-4'] + $basis);
$er->loeschen($weg);
pruefe($nr($er->speichern(null, ['rechnungsnummer' => 'L-5', 'netto' => '7,00'] + $basis)) === 'ER-00004-2026', 'Die Nummer einer gelöschten Rechnung wird nicht neu vergeben');

// ---------- Ohne Nummer des Lieferanten ----------
$c = $er->speichern(null, ['rechnungsnummer' => '', 'netto' => '55,00'] + $basis);
$texte = implode(' | ', array_column($er->pruefung($c), 'text'));
pruefe(!str_contains($texte, 'Dublette') && str_contains($texte, 'Ohne Rechnungsnummer des Lieferanten'), 'Zwei leere Nummern sind keine Dublette, die Prüfung weist darauf hin');
$d = $er->speichern(null, ['rechnungsnummer' => ''] + $basis);
pruefe(str_contains(implode(' | ', array_column($er->pruefung($d), 'text')), 'Möglicherweise doppelt: gleicher Betrag und gleiches Datum wie Rechnung ER-00002-2026.'), 'Gleicher Betrag und gleiches Datum warnt weiter und nennt die ER-Nummer');

// ---------- EÜR: Zahlung mit ER-Nummer als Beleg ----------
$euer = new Euer($pdo, $o);
$konto = (int)$euer->konten()[0]['id'];
$kat = (int)$euer->kategorien('ausgabe')[0]['id'];
$er->bezahlen($b, '2026-12-28', $konto, $kat, true, true);
$zwei = $er->speichern(null, ['kontakt_id' => $l, 'rechnungsnummer' => 'L-6', 'datum' => '2026-12-26', 'netto_19' => '100,00', 'netto_7' => '50,00']);
$er->bezahlen($zwei, '2026-12-28', $konto, $kat, true, true);
$n = $nr($zwei);
pruefe($belege($o, 'kbs_euer_buchungen') === ['ER-00002-2026', $n, "$n-2"], 'EÜR: Beleg ist die ER-Nummer, je weiterem Steuersatz mit -2');
$frei = $euer->buchen(['datum' => '2026-12-28', 'typ' => 'ausgabe', 'konto_id' => $konto, 'kategorie_id' => $kat, 'text' => 'Porto', 'brutto' => 100, 'ust_satz' => 0]);
pruefe($euer->buchung($frei)['belegnummer'] === 'EB-0001-2026', 'EÜR: freie Buchungen zählen ohne Lücke als EB-…');
$storno = $euer->buchung($euer->stornieren((int)$er->nachId($b)['euer_buchung_id'], '2026-12-29'));
pruefe($storno['belegnummer'] === 'EB-0002-2026' && $storno['text'] === 'Storno zu ER-00002-2026', 'EÜR: Storno mit eigener Nummer nennt den ER-Beleg');

// ---------- Kundenrechnungen: RE-Nummer fünfstellig und als Beleg ----------
$positionen = [['text' => 'Anstrich', 'menge' => '1', 'einzelpreis' => '100,00', 'ust_satz' => 19]];
$rech = function (int $org) use ($pdo, $positionen): array {
    $k = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Weg 1', 'plz' => '12345', 'ort' => 'Ort']);
    $r = new Rechnungen($pdo, $org);
    return [$r, $r->entwurfSpeichern(null, ['kontakt_id' => $k, 'datum' => '2026-12-10', 'faellig_tage' => 14], $positionen)];
};
$pdo->exec("INSERT INTO kbs_zaehler (org_id, bereich, jahr, letzte_nummer) VALUES ($o, 'rechnung', 2026, 7)");
[$r, $id] = $rech($o);
pruefe($r->stellen($id) === 'RE-00008-2026', 'Nach RE-0007-2026 folgt RE-00008-2026');
$r->bezahlt($id, '2026-12-20');
pruefe(in_array('RE-00008-2026', $belege($o, 'kbs_euer_buchungen'), true), 'EÜR: Zahlungseingang mit der RE-Nummer als Beleg');

[$dp, $erD, $lD] = $anlegen('ern-d', 'doppik');
[$r, $id] = $rech($dp);
$r->stellen($id);
$r->bezahlt($id, '2026-12-20');
pruefe($belege($dp, 'kbs_dp_buchungen') === ['RE-00001-2026', 'RE-00001-2026-2'], 'Doppik: Forderung RE-…, Zahlung RE-…-2');
[$r, $id2] = $rech($dp);
$r->stellen($id2);
$r->stornieren($id2);
pruefe(array_slice($belege($dp, 'kbs_dp_buchungen'), 2) === ['RE-00002-2026', 'BU-0001-2026'], 'Doppik: Storno bekommt eine eigene Nummer BU-…');
$g = $r->gutschriftAnlegen($id, 1000, 'Nachlass', '2026-12-22');
$gNr = $r->stellen($g);
pruefe(preg_match('/^RE-00003-2026$/', $gNr) === 1 && in_array($gNr, $belege($dp, 'kbs_dp_buchungen'), true), 'Doppik: Gutschrift mit ihrer Nummer als Beleg');
$x = $erD->speichern(null, ['kontakt_id' => $lD] + $basis);
$zk = $erD->zahlungsKonten();
$erD->bezahlen($x, '2026-12-28', null, null, false, true, ['aufwand' => $zk['aufwand'][0]['nummer'], 'geld' => $zk['geld'][0]['nummer']]);
pruefe(in_array('ER-00001-2026', $belege($dp, 'kbs_dp_buchungen'), true), 'Doppik: Eingangsrechnung mit der ER-Nummer als Beleg');

// ---------- Bestand: vorhandene Nummern übernehmen, übrige vergeben ----------
[$alt, $erA, $lA] = $anlegen('ern-alt', 'euer');
$ids = [];
foreach (['X-1', 'ER-00001-2026', 'er-7', 'ER-00005-2026', 'ER-00005-2026'] as $i => $lnr) {
    $ids[] = $erA->speichern(null, ['kontakt_id' => $lA, 'rechnungsnummer' => $lnr, 'netto' => (string)(10 + $i)] + $basis);
}
$pdo->exec("UPDATE kbs_einkauf_eingangsrechnungen SET er_nummer = NULL WHERE org_id = $alt");
$pdo->exec("DELETE FROM kbs_zaehler WHERE org_id = $alt AND bereich = 'eingangsrechnung'");
Db::schemaAnlegen($pdo);
$nummern = array_map(fn($i) => $erA->nachId($i)['er_nummer'], $ids);
pruefe($nummern === ['ER-00006-2026', 'ER-00001-2026', 'ER-00007-2026', 'ER-00005-2026', 'ER-00008-2026'], 'Bestand: eigene ER-Nummern übernommen, übrige dahinter: ' . implode(', ', $nummern));
Db::schemaAnlegen($pdo);
pruefe(array_map(fn($i) => $erA->nachId($i)['er_nummer'], $ids) === $nummern, 'Nachrüsten ist wiederholbar');
pruefe($erA->nachId($erA->speichern(null, ['kontakt_id' => $lA] + $basis))['er_nummer'] === 'ER-00009-2026', 'Danach zählt es weiter');
