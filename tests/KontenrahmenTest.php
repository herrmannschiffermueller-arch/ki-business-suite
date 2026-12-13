<?php
// Kontenrahmen SKR03 oder SKR04: Auswahl beim Start bzw. bei der Registrierung, Kontenplan, Auswertungen, EÜR-Sachkonten
$pdo = Db::get();
$orgs = new Organisationen($pdo);

// Beide Kontenpläne: eindeutige vierstellige Nummern, passende Arten je Klasse, genau ein Konto je Steuerschlüssel
foreach (['skr03', 'skr04'] as $rahmen) {
    $konten = Kontenrahmen::konten($rahmen);
    $nummern = array_column($konten, 0);
    pruefe(count($nummern) === count(array_unique($nummern)) && count($konten) > 150, "$rahmen: Kontonummern eindeutig");
    $arten = Kontenrahmen::artenJeKlasse($rahmen);
    $falsch = array_filter($konten, fn($k) => !in_array($k[2], $arten[(int)$k[0][0]] ?? [], true));
    pruefe($falsch === [], "$rahmen: Kontoart passt zur Kontenklasse");
    $ust = array_filter(array_column($konten, 3));
    sort($ust);
    pruefe($ust === ['ust19', 'ust7', 'vst19', 'vst7'], "$rahmen: je ein Konto für USt/VSt 7 und 19 %");
    foreach (['bank', 'kasse', 'erloese19', 'erloese7', 'erloese', 'reise_unternehmer', 'reise_arbeitnehmer', 'privateinlage', 'verb_lohn',
        'gehaelter', 'soziale_abgaben', 'verb_lohnsteuer', 'verb_sv'] as $zweck) {
        pruefe(in_array(Kontenrahmen::konto($rahmen, $zweck), $nummern, true), "$rahmen: Konto für $zweck ist im Kontenplan");
    }
    foreach ([Kontenrahmen::aktiva($rahmen), Kontenrahmen::passiva($rahmen)] as $teil) {
        // Jedes aktive bzw. passive Konto gehört genau einer Bilanzgruppe an
        $art = $teil === Kontenrahmen::aktiva($rahmen) ? 'aktiv' : 'passiv';
        $ohne = [];
        foreach (array_filter($konten, fn($k) => $k[2] === $art) as $k) {
            $treffer = 0;
            foreach ($teil as [, $bereiche, $artFilter]) {
                foreach ($bereiche as [$von, $bis]) {
                    $treffer += ($k[0] >= $von && $k[0] <= $bis && ($artFilter === null || $artFilter === $art)) ? 1 : 0;
                }
            }
            if ($treffer !== 1) {
                $ohne[] = $k[0];
            }
        }
        pruefe($ohne === [], "$rahmen: jedes $art-Konto genau einmal in der Bilanz" . ($ohne ? ' (' . implode(', ', $ohne) . ')' : ''));
    }
    $ohne = [];
    foreach (array_filter($konten, fn($k) => in_array($k[2], ['ertrag', 'aufwand'], true)) as $k) {
        $treffer = 0;
        foreach (Kontenrahmen::guv($rahmen) as [, $bereiche, $artFilter]) {
            foreach ($bereiche as [$von, $bis]) {
                $treffer += ($k[0] >= $von && $k[0] <= $bis && ($artFilter === null || $artFilter === $k[2])) ? 1 : 0;
            }
        }
        if ($treffer !== 1) {
            $ohne[] = $k[0];
        }
    }
    pruefe($ohne === [], "$rahmen: jedes Erfolgskonto genau einmal in der GuV" . ($ohne ? ' (' . implode(', ', $ohne) . ')' : ''));
}
pruefe(Kontenrahmen::pruefen('SKR03') === 'skr03' && Kontenrahmen::pruefen('skr05') === null && Kontenrahmen::vonOrg([]) === 'skr04', 'Eingaben prüfen, Standard SKR04');

// Registrierung mit SKR03 und Doppik: Kontenplan SKR03
[$d3] = testOrg($pdo, 'skr03-dp', 'doppik', ['kontenrahmen' => 'skr03']);
pruefe(Kontenrahmen::fuerOrgId($pdo, $d3) === 'skr03', 'Kontenrahmen aus der Registrierung gespeichert');
$konten = new DpKonten($pdo, $d3);
pruefe(count($konten->liste()) === count(Kontenrahmen::konten('skr03')) && $konten->nachNummer('8400')['bezeichnung'] === 'Erlöse 19 % USt' && $konten->nachNummer('3806') === null, 'SKR03-Kontenplan angelegt');
pruefe($konten->nachUstSchluessel('ust19')['nummer'] === '1776' && $konten->nachUstSchluessel('vst19')['nummer'] === '1576', 'USt 1776 und VSt 1576 im SKR03');
erwarteFehler(fn() => $konten->anlegen('5000', 'Frei', 'aufwand'), 'Kontenklasse 5 gibt es im SKR03 nicht', 'Klasse 5 im SKR03 nicht belegt');
pruefe($konten->anlegen('0310', 'Pkw 2', 'aktiv') > 0 && $konten->anlegen('1720', 'Verbindlichkeit X', 'passiv') > 0, 'SKR03: aktive und passive Konten in den Klassen 0 und 1');

// Buchungen im SKR03: GuV, Bilanz, UStVA und liquide Mittel
$jahr = (int)date('Y');
$bu = new DpBuchungen($pdo, $d3);
$bu->buchen("$jahr-01-02", 'Eröffnung Bank', [['konto' => '1200', 'soll' => 1000000], ['konto' => '9000', 'haben' => 1000000]]);
$bu->buchen("$jahr-01-02", 'Eröffnung Kapital', [['konto' => '9000', 'soll' => 1000000], ['konto' => '0880', 'haben' => 1000000]]);
$bu->buchen("$jahr-02-10", 'Ausgangsrechnung', [['konto' => '1400', 'soll' => 119000], ['konto' => '8400', 'haben' => 119000, 'ust' => 'ust19']]);
$bu->buchen("$jahr-02-20", 'Zahlung Kunde', [['konto' => '1200', 'soll' => 119000], ['konto' => '1400', 'haben' => 119000]]);
$bu->buchen("$jahr-03-01", 'Bürobedarf', [['konto' => '4930', 'soll' => 11900, 'ust' => 'vst19'], ['konto' => '1600', 'haben' => 11900]]);
$bu->buchen("$jahr-03-05", 'Zinsen', [['konto' => '2100', 'soll' => 5000], ['konto' => '1200', 'haben' => 5000]]);
$bu->buchen("$jahr-03-06", 'Zinsertrag', [['konto' => '1200', 'soll' => 1000], ['konto' => '2650', 'haben' => 1000]]);
$jahrId = (int)(new DpJahre($pdo, $d3))->nachJahr($jahr)['id'];
$aus = new DpAuswertung($pdo, $d3);
$guv = $aus->guv($jahrId);
$titel = array_column($guv['gruppen'], 'summe', 'titel');
pruefe($titel['Umsatzerlöse und sonstige Erträge'] === 100000 && $titel['Betriebliche Aufwendungen'] === 10000
    && $titel['Zinsen und ähnliche Aufwendungen'] === 5000 && $titel['Erträge aus Beteiligungen und Zinsen'] === 1000, 'SKR03-GuV ordnet die Konten richtig zu');
pruefe($guv['ergebnis'] === 86000, 'SKR03-GuV-Ergebnis 860 €');
$bil = $aus->bilanz($jahrId);
pruefe($bil['differenz'] === 0, 'SKR03-Bilanz ausgeglichen');
$aktiva = array_column($bil['aktiva'], 'summe', 'titel');
$passiva = array_column($bil['passiva'], 'summe', 'titel');
pruefe($aktiva['B. Umlaufvermögen'] === 1000000 + 119000 - 5000 + 1000 + 1900, 'Umlaufvermögen mit Bank und Vorsteuer');
pruefe($passiva['C. Verbindlichkeiten'] === 11900 + 19000 && $passiva['A. Eigenkapital'] === 1000000 + 86000, 'Verbindlichkeiten (inkl. USt) und Eigenkapital (inkl. Ergebnis)');
pruefe($aus->ustva($jahrId, "$jahr-01-01", "$jahr-12-31")['zahllast'] === 19000 - 1900, 'SKR03-UStVA-Zahllast');
pruefe($aus->liquiditaet() === 1000000 + 119000 - 5000 + 1000 && $aus->liquideText() === '1000–1299', 'Liquide Mittel aus 1000–1299');

// Rechnung gestellt: Forderungen 1400 an Erlöse 8400 und USt 1776; bezahlt: Bank 1200 an Forderungen 1400
$kunde = (new Kontakte($pdo, $d3))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde GmbH', 'strasse' => 'Weg 2', 'plz' => '91541', 'ort' => 'Rothenburg']);
$pdo->prepare("UPDATE kbs_organisationen SET steuernummer = ? WHERE id = ?")->execute([Tresor::zu($d3, '203/999/00000'), $d3]);
$r = new Rechnungen($pdo, $d3);
$rid = $r->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => "$jahr-04-01"], [['text' => 'Beratung', 'menge' => '1', 'einzelpreis' => '100', 'ust_satz' => 19]]);
try {
    $r->stellen($rid);
    $nummern = array_column($bu->journal($jahrId, 1)[0]['zeilen'], 'nummer');
    sort($nummern);
    pruefe($nummern === ['1400', '1776', '8400'], 'Rechnung stellen: Forderungen 1400 an 8400 und 1776');
    $r->bezahlt($rid, "$jahr-04-10");
    $journal = $bu->journal($jahrId, 1);
    $nummern = array_column($journal[0]['zeilen'], 'nummer');
    sort($nummern);
    pruefe($nummern === ['1200', '1400'], 'Zahlungseingang einer Rechnung: Bank 1200 an Forderungen 1400');
} catch (Throwable $ex) {
    pruefe(false, 'Rechnung im SKR03 buchen: ' . $ex->getMessage());
}

// Beim Start der FIBU wählen; Wechsel nur ohne Buchungen, dann neuer Kontenplan
[$o] = testOrg($pdo, 'skr-start', null);
pruefe($orgs->nachId($o)['fibu_modus'] === null && Kontenrahmen::fuerOrgId($pdo, $o) === 'skr04', 'Ohne Wahl: kein Modus, Standard SKR04');
Fibu::einrichten($pdo, $o, 'doppik', 'skr03');
pruefe(Kontenrahmen::fuerOrgId($pdo, $o) === 'skr03' && (new DpKonten($pdo, $o))->nachNummer('1776') !== null, 'Start mit Doppik und SKR03');
Fibu::einrichten($pdo, $o, 'doppik', 'skr04');
$k4 = new DpKonten($pdo, $o);
pruefe(count($k4->liste()) === count(Kontenrahmen::konten('skr04')) && $k4->nachNummer('3806') !== null && $k4->nachNummer('1776') === null, 'Wechsel auf SKR04 ersetzt den Kontenplan');
Fibu::einrichten($pdo, $o, 'euer');
pruefe(Kontenrahmen::fuerOrgId($pdo, $o) === 'skr04', 'Ohne Angabe bleibt der Kontenrahmen');
erwarteFehler(fn() => Fibu::einrichten($pdo, $o, 'euer', 'skr99'), 'SKR03 oder SKR04', 'Unbekannter Kontenrahmen abgelehnt');
pruefe(Fibu::modusText($orgs->nachId($o)) === 'Einnahmen-Überschuss-Rechnung (EÜR) – SKR04', 'Modus mit Kontenrahmen als Text');

// EÜR: Sachkonten der Kategorien je Kontenrahmen
$euer = new Euer($pdo, $o);
$konto = fn(string $name) => array_column($euer->kategorien(), 'konto', 'name')[$name] ?? null;
pruefe($konto('Umsatzerlöse') === '4400' && $konto('Bürobedarf') === '6815', 'EÜR mit SKR04: Umsatzerlöse 4400, Bürobedarf 6815');
Fibu::einrichten($pdo, $o, 'euer', 'skr03');
pruefe($konto('Umsatzerlöse') === '8400' && $konto('Bürobedarf') === '4930', 'EÜR mit SKR03: Umsatzerlöse 8400, Bürobedarf 4930');
$euer->kategorieAnlegen('Hosting', 'ausgabe', '4964');
pruefe($konto('Hosting') === '4964', 'Eigene Kategorie mit Sachkonto');
erwarteFehler(fn() => $euer->kategorieAnlegen('Falsch', 'ausgabe', '12ab'), '4 oder 5 Ziffern', 'Ungültiges Sachkonto abgelehnt');
$bank = (int)$euer->konten(true)[0]['id'];
$katId = (int)array_column($euer->kategorien(), 'id', 'name')['Umsatzerlöse'];
$euer->buchen(['datum' => "$jahr-05-01", 'typ' => 'einnahme', 'konto_id' => $bank, 'kategorie_id' => $katId, 'text' => 'Verkauf', 'brutto' => 11900, 'ust_satz' => 19]);
pruefe(($euer->liste($jahr)[0]['sachkonto'] ?? null) === '8400' && ($euer->auswertung($jahr)['einnahmen'][0]['konto'] ?? null) === '8400', 'Buchungsliste und Auswertung zeigen das Sachkonto');
erwarteFehler(fn() => Fibu::einrichten($pdo, $o, 'euer', 'skr04'), 'keine Buchungen', 'Kontenrahmen nach der ersten Buchung fest');

// Nachrüsten: bestehende Kategorien ohne Sachkonto bekommen das ihres Kontenrahmens
$pdo->prepare('UPDATE kbs_euer_kategorien SET konto = NULL WHERE org_id = ?')->execute([$o]);
Db::nachruesten($pdo);
pruefe($konto('Umsatzerlöse') === '8400' && $konto('Hosting') === null, 'Nachrüsten setzt Sachkonten der Standard-Kategorien');
