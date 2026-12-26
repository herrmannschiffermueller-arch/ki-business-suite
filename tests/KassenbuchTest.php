<?php
// Kassenbuch: Bargeld-Bewegungen aus der FIBU (EÜR und Doppik) mit laufendem Bestand, Monatsübertrag, Storno,
// negativem Bestand, fehlender Eröffnungsbuchung, Mandantentrennung und Menüeintrag.
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$lade = fn(int $id) => $orgs->nachId($id);

// ---------- EÜR ----------
[$eId] = testOrg($pdo, 'kb-euer', 'euer');
$euer = new Euer($pdo, $eId);
$konten = array_column($euer->konten(), 'id', 'name');
$kasse = (int)$konten['Kasse'];
$bank = (int)$konten['Geschäftskonto'];
$euer->kontoSpeichern($kasse, 'Kasse', 'kasse', '300,00');
$kat = fn(string $typ) => (int)$euer->kategorien($typ)[0]['id'];
$buche = fn(string $datum, string $typ, int $brutto, int $konto, string $text = 'Test') => $euer->buchen(
    ['datum' => $datum, 'typ' => $typ, 'konto_id' => $konto, 'kategorie_id' => $kat($typ), 'text' => $text, 'brutto' => $brutto, 'ust_satz' => 19]);
$buche('2025-12-20', 'einnahme', 10000, $kasse);
$buche('2026-03-05', 'ausgabe', 3750, $kasse, 'Porto');
$buche('2026-03-03', 'einnahme', 15000, $kasse, 'Verkauf');
$buche('2026-03-04', 'einnahme', 99900, $bank);

$kb = new Kassenbuch($pdo, $lade($eId));
pruefe($kb->kassen() === [$kasse => 'Kasse'], 'EÜR: nur Konten der Art Kasse, nicht die Bank');
$j = $kb->lies(2026, $kasse);
pruefe($j['anfang'] === 40000, 'Anfangsbestand des Jahres = Kontobestand plus Vorjahre');
pruefe(array_column($j['zeilen'], 'text') === ['Verkauf', 'Porto'], 'Chronologisch, älteste zuerst, ohne Bankbuchungen');
pruefe(array_column($j['zeilen'], 'bestand') === [55000, 51250], 'Laufender Bestand brutto');
pruefe($j['einnahmen'] === 15000 && $j['ausgaben'] === 3750 && $j['ende'] === 51250 && !$j['negativ'], 'Summen und Endbestand');
$m = $kb->lies(2026, $kasse, 4);
pruefe($m['anfang'] === 51250 && $m['zeilen'] === [] && $m['ende'] === 51250, 'Monat ohne Bewegung: Übertrag aus den Vormonaten');

// Storno als eigene Zeile
$zuviel = $buche('2026-05-01', 'ausgabe', 60000, $kasse, 'Zu viel');
$n = $kb->lies(2026, $kasse, 5);
pruefe($n['negativ'] && $n['zeilen'][0]['negativ'] && $n['ende'] === -8750, 'Negativer Bestand am Tagesende wird markiert');
$euer->stornieren($zuviel, '2026-05-01');
$n = $kb->lies(2026, $kasse, 5);
pruefe(count($n['zeilen']) === 2 && $n['ende'] === 51250, 'Storno erscheint als eigene Zeile');
pruefe(!$n['negativ'], 'Nur der Stand am Tagesende zählt, nicht die Reihenfolge im Tag');

$zweite = $euer->kontoSpeichern(null, 'Portokasse', 'kasse', '', false);
pruefe(array_keys($kb->kassen()) === [$kasse, $zweite], 'Mehrere Kassen, auch stillgelegte');
erwarteFehler(fn() => $kb->lies(2026, $bank), 'Kasse wurde nicht gefunden', 'Bankkonto ist keine Kasse');

// ---------- Doppik (SKR04 und SKR03) ----------
foreach (['skr04' => ['1600', '1800'], 'skr03' => ['1000', '1200']] as $rahmen => [$kassenNr, $bankNr]) {
    [$dId] = testOrg($pdo, "kb-$rahmen", null);
    Fibu::einrichten($pdo, $dId, 'doppik', $rahmen);
    $jahre = new DpJahre($pdo, $dId);
    foreach ([2025, 2026] as $jahr) {
        if ($jahre->nachJahr($jahr) === null) {
            $jahre->anlegen($jahr);
        }
    }
    $konto = fn(string $nr) => (int)$pdo->query("SELECT id FROM kbs_dp_konten WHERE org_id = $dId AND nummer = '$nr'")->fetchColumn();
    $db = new DpBuchungen($pdo, $dId);
    $satz = fn(string $datum, string $text, string $soll, string $haben, int $cent) => $db->buchen($datum, $text,
        [['konto' => $soll, 'soll' => $cent], ['konto' => $haben, 'haben' => $cent]]);
    $satz('2025-01-02', 'Eröffnung', $kassenNr, '9000', 20000);
    $satz('2026-02-01', 'Abhebung', $kassenNr, $bankNr, 5000);

    $kb = new Kassenbuch($pdo, $lade($dId));
    $k = $konto($kassenNr);
    pruefe(array_keys($kb->kassen()) === [$k], "$rahmen: Kasse ohne leere Nebenkasse und ohne Bank");
    $v = $kb->lies(2025, $k);
    pruefe($v['ende'] === 20000 && !$v['eroeffnung_fehlt'], "$rahmen: Jahr mit Eröffnung");
    $a = $kb->lies(2026, $k);
    pruefe($a['anfang'] === 0 && $a['einnahmen'] === 5000 && $a['eroeffnung_fehlt'], "$rahmen: fehlende Eröffnungsbuchung wird gemeldet");
    $falsch = $satz('2026-01-01', 'Eröffnung falsch', $kassenNr, '9000', 700);
    $db->stornieren($falsch);
    pruefe($kb->lies(2026, $k)['eroeffnung_fehlt'] && $kb->lies(2026, $k)['einnahmen'] === 5000, "$rahmen: stornierte Eröffnung zählt als fehlend");
    $satz('2026-01-01', 'Eröffnung', $kassenNr, '9000', 20000);
    $a = $kb->lies(2026, $k);
    pruefe(!$a['eroeffnung_fehlt'] && $a['anfang'] === 20000 && $a['einnahmen'] === 5000 && $a['ausgaben'] === 0 && $a['ende'] === 25000 && array_column($a['zeilen'], 'bestand') === [25000], "$rahmen: Eröffnung ist Anfangsbestand, keine Einnahme");
    pruefe((new DpAuswertung($pdo, $dId))->liquiditaet() === 20000, "$rahmen: liquide Mittel zählen den Anfangsbestand des Folgejahres nicht doppelt");
    $f = $kb->lies(2026, $k, 2);
    pruefe($f['anfang'] === 20000 && $f['einnahmen'] === 5000, "$rahmen: Monatsübertrag");
    pruefe($kb->lies(2024, $k)['zeilen'] === [], "$rahmen: Jahr ohne Geschäftsjahr ist leer");
    (new DpKonten($pdo, $dId))->anlegen($kassenNr . '0', 'Fünfstelliges Konto', 'aktiv');
    $satz('2026-03-01', 'Fremdes Konto', $kassenNr . '0', $bankNr, 100);
    pruefe(array_keys($kb->kassen()) === [$k], "$rahmen: fünfstellige Konten sind keine Kasse");
    erwarteFehler(fn() => $kb->lies(2026, $kasse), 'Kasse wurde nicht gefunden', "$rahmen: fremde Kasse bleibt unsichtbar");
}

// ---------- Menü ----------
$eintrag = fn(array $org) => str_contains((string)json_encode(menueGruppen($org), JSON_UNESCAPED_SLASHES), 'fibu/kassenbuch.php');
pruefe($eintrag($lade($eId)), 'Menüpunkt Kassenbuch bei gewählter Buchführung');
pruefe(!$eintrag(['fibu_modus' => null] + $lade($eId)), 'Ohne Buchführungsmodus kein Menüpunkt');
