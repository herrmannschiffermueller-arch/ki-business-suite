<?php
// FIBU Doppik: Anlagenverzeichnis und Abschreibungen (linear, degressiv, GWG, Sammelposten, Abgang)
$pdo = Db::get();

$plan = fn(string $methode, int $cent, string $datum, int $nd, ?string $abgang = null) => Anlagen::plan($methode, $cent, $datum, $nd, $abgang);

// ---------- Rechnung ----------
pruefe($plan('linear', 1200000, '2026-04-10', 5) === [2026 => 180000, 2027 => 240000, 2028 => 240000, 2029 => 240000, 2030 => 240000, 2031 => 60000], 'Linear: monatsgenau ab April, Rest im letzten Jahr');
pruefe(array_sum($plan('linear', 100000, '2026-01-01', 3)) === 100000 && count($plan('linear', 100000, '2026-01-01', 3)) === 3, 'Linear: keine Rundungsreste');
$d = $plan('degressiv', 1200000, '2026-04-10', 5);
pruefe($d[2026] === 270000 && $d[2027] === 279000 && $d[2028] === 200308, 'Degressiv: 30 % anteilig, dann Wechsel zur linearen');
pruefe(array_sum($d) === 1200000 && array_key_last($d) === 2031, 'Degressiv: am Ende vollständig abgeschrieben');
pruefe($plan('degressiv', 1000000, '2026-01-01', 20)[2026] === 150000, 'Degressiv: höchstens das Dreifache der linearen AfA');
pruefe($plan('gwg', 70000, '2026-11-30', 1) === [2026 => 70000], 'GWG: voll im Anschaffungsjahr');
pruefe($plan('sammel', 90000, '2026-11-30', 5) === [2026 => 18000, 2027 => 18000, 2028 => 18000, 2029 => 18000, 2030 => 18000], 'Sammelposten: fünf gleiche Jahresbeträge');
pruefe($plan('linear', 1200000, '2026-04-10', 5, '2028-07-15') === [2026 => 180000, 2027 => 240000, 2028 => 120000], 'Abgang im Juli: AfA bis Juni');
pruefe($plan('linear', 1200000, '2026-04-10', 5, '2026-07-01') === [2026 => 60000], 'Abgang im Anschaffungsjahr: April bis Juni');
pruefe($plan('sammel', 90000, '2026-11-30', 5, '2027-03-01') === $plan('sammel', 90000, '2026-11-30', 5), 'Sammelposten bleibt beim Abgang unverändert');

// ---------- Anlegen ----------
[$o1] = testOrg($pdo, 'anlagen-1', 'doppik');
[$o2] = testOrg($pdo, 'anlagen-2', 'doppik');
$jahre = new DpJahre($pdo, $o1);
foreach ([2025, 2026, 2027, 2028] as $j) {
    if ($jahre->nachJahr($j) === null) {
        $jahre->anlegen($j);
    }
}
$an = new Anlagen($pdo, $o1);
$konten = new DpKonten($pdo, $o1);
$rahmen = Kontenrahmen::fuerOrgId($pdo, $o1);
$bga = $rahmen === 'skr03' ? '0420' : '0650';
$pkw = $rahmen === 'skr03' ? '0320' : '0520';
$basis = ['bezeichnung' => 'Schreibtisch', 'datum' => '2026-04-10', 'betrag' => 1200000, 'methode' => 'linear', 'nd' => 5, 'anlage_konto' => $bga, 'afa_konto' => ''];

$id = $an->anlegen($basis);
$a = $an->nachId($id);
pruefe($a['nummer'] === 'AN-0001' && $a['bezeichnung'] === 'Schreibtisch' && Geld::ausDb($a['betrag']) === 1200000, 'Anlage gespeichert und entschlüsselt lesbar');
pruefe($a['afa_konto'] === ($rahmen === 'skr03' ? '4830' : '6220'), 'AfA-Konto wird vorbelegt');
$roh = $pdo->query('SELECT HEX(bezeichnung) FROM kbs_dp_anlagen WHERE id = ' . $id)->fetchColumn();
pruefe(str_starts_with((string)hex2bin((string)$roh), Tresor::PRAEFIX), 'Bezeichnung liegt verschlüsselt in der Datenbank');
pruefe(Anlagen::afaKontoVorschlag('skr03', 'linear', '0320') === '4832' && Anlagen::afaKontoVorschlag('skr04', 'linear', '0240') === '6221'
    && Anlagen::afaKontoVorschlag('skr04', 'sammel', '0675') === '6264' && Anlagen::afaKontoVorschlag('skr03', 'gwg', '0480') === '4855', 'Passende AfA-Konten je Art');

erwarteFehler(fn() => $an->anlegen(['methode' => 'gwg', 'betrag' => 80001] + $basis), '800', 'GWG nur bis 800 €');
erwarteFehler(fn() => $an->anlegen(['methode' => 'sammel', 'betrag' => 25000] + $basis), 'Sammelposten', 'Sammelposten erst über 250 €');
erwarteFehler(fn() => $an->anlegen(['methode' => 'degressiv', 'datum' => '2025-06-30'] + $basis), 'Degressive', 'Degressiv nur im gesetzlichen Zeitraum');
erwarteFehler(fn() => $an->anlegen(['anlage_konto' => ($rahmen === 'skr03' ? '1200' : '1800')] + $basis), 'Anlagekonto', 'Nur Konten des Anlagevermögens');
erwarteFehler(fn() => $an->anlegen(['nd' => 0] + $basis), 'Nutzungsdauer', 'Nutzungsdauer nötig');

// Je Anschaffungsjahr entweder GWG (über 250 €) oder Sammelposten
$sid = $an->anlegen(['bezeichnung' => 'Monitor', 'methode' => 'sammel', 'betrag' => 90000, 'datum' => '2027-02-01'] + $basis);
erwarteFehler(fn() => $an->anlegen(['methode' => 'gwg', 'betrag' => 70000, 'datum' => '2027-03-01'] + $basis), 'Sammelposten', 'GWG und Sammelposten nicht im selben Jahr');
$an->loeschen($sid);
pruefe($an->nachId($sid) === null, 'Anlage ohne Buchung lässt sich löschen');
$konto = $konten->nachNummer($rahmen === 'skr03' ? '4862' : '6264');
pruefe($konto !== null && $konto['art'] === 'aufwand', 'Konto für den Sammelposten ist da');

// ---------- Buchen ----------
$v = $an->vorschau(2026);
pruefe(count($v) === 1 && $v[0]['betrag'] === 180000, 'Vorschau 2026');
pruefe($an->buchen(2026) === 1 && $an->buchen(2026) === 0, 'Einmal gebucht, kein zweites Mal');
$journal = (new DpBuchungen($pdo, $o1))->journal((int)$jahre->nachJahr(2026)['id']);
pruefe(count($journal) === 1 && $journal[0]['datum'] === '2026-12-31' && str_starts_with($journal[0]['text'], 'AfA 2026: Schreibtisch'), 'Buchung zum 31.12. mit Text');
$guv = (new DpAuswertung($pdo, $o1))->guv((int)$jahre->nachJahr(2026)['id']);
pruefe($guv['aufwand'] === 180000, 'AfA steht in der GuV');
erwarteFehler(fn() => $an->aendern($id, $basis), 'gebucht', 'Nach der Buchung nicht mehr änderbar');
erwarteFehler(fn() => $an->loeschen($id), 'gebucht', 'Nach der Buchung nicht mehr löschbar');

(new DpBuchungen($pdo, $o1))->stornieren((int)$journal[0]['id']);
pruefe(count($an->vorschau(2026)) === 1 && $an->buchen(2026) === 1, 'Nach Storno ist das Jahr wieder offen');
pruefe($an->offeneJahreVor(2028) === [2027], 'Fehlende Vorjahre werden gemeldet');

$jahre->setzeSperre((int)$jahre->nachJahr(2027)['id'], true);
erwarteFehler(fn() => $an->buchen(2027), 'gesperrt', 'Gesperrtes Jahr');
$jahre->setzeSperre((int)$jahre->nachJahr(2027)['id'], false);
$an->buchen(2027);

$s = $an->spiegel(2027)[0];
pruefe($s['ak'] === 1200000 && $s['afa_vorher'] === 180000 && $s['afa'] === 240000 && $s['rest'] === 780000, 'Anlagenspiegel 2027');

// ---------- Abgang ----------
erwarteFehler(fn() => $an->abgang($id, '2027-08-01'), 'bereits gebucht', 'Kein Abgang in ein schon abgeschriebenes Jahr');
$bank = $rahmen === 'skr03' ? '1200' : '1800';
$an->abgang($id, '2028-07-15', 952000, $bank);
$j28 = (int)$jahre->nachJahr(2028)['id'];
$aw = new DpAuswertung($pdo, $o1);
$salden = array_column($aw->susa($j28)['zeilen'], 'saldo', 'nummer');
pruefe($salden[$bga] === -780000, 'Anlagekonto: AfA und Restbuchwert ausgebucht');
pruefe($salden[$rahmen === 'skr03' ? '2320' : '6900'] === 660000, 'Restbuchwert als Verlust aus Abgang');
pruefe($salden[$rahmen === 'skr03' ? '2720' : '4900'] === -800000 && $salden[$bank] === 952000, 'Verkaufserlös mit 19 % Umsatzsteuer');
$s = $an->spiegel(2028)[0];
pruefe($s['afa'] === 120000 && $s['abgang'] === 660000 && $s['rest'] === 0, 'Anlagenspiegel mit Abgang');
pruefe($an->vorschau(2028) === [], 'Nach dem Abgang nichts mehr zu buchen');
$an->abgangZuruecknehmen($id);
$salden = array_column($aw->susa($j28)['zeilen'], 'saldo', 'nummer');
pruefe(array_filter($salden) === [] && $an->nachId($id)['abgang_am'] === null && count($an->vorschau(2028)) === 1, 'Abgang zurückgenommen');

// ---------- Trennung und Schutz ----------
pruefe((new Anlagen($pdo, $o2))->liste() === [] && (new Anlagen($pdo, $o2))->nachId($id) === null, 'Fremde Organisation sieht nichts');
[$o3] = testOrg($pdo, 'anlagen-3', 'doppik');
$a3 = new Anlagen($pdo, $o3);
$a3->anlegen(['anlage_konto' => Kontenrahmen::fuerOrgId($pdo, $o3) === 'skr03' ? '0320' : '0520'] + $basis);
erwarteFehler(fn() => Fibu::einrichten($pdo, $o3, 'euer'), 'Anlagen', 'Kein Wechsel der Buchführung mit erfassten Anlagen');

// ---------- Datenexport ----------
$zip = (string)tempnam(sys_get_temp_dir(), 'kbs-anlagen-');
(new OrgExport($pdo, $o1))->zipSchreiben($zip);
unlink($zip);
$ex = new OrgExport($pdo, $o1);
pruefe(in_array('kbs_dp_anlagen', $ex->tabellen(), true) && $ex->sql('kbs_dp_anlagen')['zeilen'] === 1 && $ex->sql('kbs_dp_anlagen_buchungen')['zeilen'] > 0, 'Anlagen stehen im Datenexport');

