<?php
// FIBU: EÜR und Doppik, jeweils mit Mandantentrennung
$pdo = Db::get();

// ---------- EÜR ----------
[$o1] = testOrg($pdo, 'fibu-1', 'euer');
[$o2] = testOrg($pdo, 'fibu-2', 'euer');
$e1 = new Euer($pdo, $o1);
$e2 = new Euer($pdo, $o2);
$konto1 = (int)$e1->konten()[0]['id'];
$katEin1 = (int)array_values(array_filter($e1->kategorien('einnahme'), fn($k) => $k['name'] === 'Umsatzerlöse'))[0]['id'];
$katAus1 = (int)$e1->kategorien('ausgabe')[0]['id'];

$id = $e1->buchen(['datum' => '2026-03-15', 'typ' => 'einnahme', 'konto_id' => $konto1, 'kategorie_id' => $katEin1, 'text' => 'Beratung', 'brutto' => 119000, 'ust_satz' => 19]);
$b = $e1->buchung($id);
pruefe($b['belegnummer'] === 'EB-0001-2026', 'Erste Belegnummer EB-0001-2026');
pruefe(Geld::ausDb($b['netto']) === 100000 && Geld::ausDb($b['ust']) === 19000, 'Brutto 1.190 € → 1.000 € netto + 190 € USt');
$e1->buchen(['datum' => '2026-04-01', 'typ' => 'ausgabe', 'konto_id' => $konto1, 'kategorie_id' => $katAus1, 'text' => 'Material', 'brutto' => 10700, 'ust_satz' => 7]);
$a = $e1->auswertung(2026);
pruefe($a['summe_einnahmen'] === 100000 && $a['summe_ausgaben'] === 10000 && $a['gewinn'] === 90000, 'EÜR: Gewinn 900 €');
pruefe($a['zahllast'] === 19000 - 700, 'EÜR: Zahllast 190 € − 7 € Vorsteuer');
pruefe($e1->liquiditaet() === 119000 - 10700, 'Kontostand aus Einnahmen und Ausgaben');
pruefe($e1->monatsergebnisse(2026)[3]['einnahmen'] === 100000, 'Monatswerte für das Diagramm');

erwarteFehler(fn() => $e1->buchen(['datum' => '2026-03-15', 'typ' => 'ausgabe', 'konto_id' => $konto1, 'kategorie_id' => $katEin1, 'text' => 'x', 'brutto' => 100, 'ust_satz' => 19]), 'passende Kategorie', 'Einnahme-Kategorie bei Ausgabe abgelehnt');
erwarteFehler(fn() => $e1->buchen(['datum' => '2026-02-30', 'typ' => 'einnahme', 'konto_id' => $konto1, 'kategorie_id' => $katEin1, 'text' => 'x', 'brutto' => 100, 'ust_satz' => 19]), 'Datum', 'Ungültiges Datum abgelehnt');
erwarteFehler(fn() => $e1->buchen(['datum' => '2026-03-15', 'typ' => 'einnahme', 'konto_id' => $konto1, 'kategorie_id' => $katEin1, 'text' => 'x', 'brutto' => 100, 'ust_satz' => 16]), '0, 7 oder 19', 'Unbekannter Steuersatz abgelehnt');

// Mandantentrennung: Org 2 darf weder Konto noch Kategorie von Org 1 benutzen und sieht nichts
$katEin2 = (int)$e2->kategorien('einnahme')[0]['id'];
erwarteFehler(fn() => $e2->buchen(['datum' => '2026-03-15', 'typ' => 'einnahme', 'konto_id' => $konto1, 'kategorie_id' => $katEin2, 'text' => 'Fremd', 'brutto' => 100, 'ust_satz' => 0]), 'Konto', 'Fremdes Konto abgelehnt');
pruefe($e2->liste(2026) === [] && $e2->buchung($id) === null, 'Org 2 sieht keine Buchungen von Org 1');
erwarteFehler(fn() => $e2->stornieren($id), 'nicht gefunden', 'Org 2 kann Buchung von Org 1 nicht stornieren');
pruefe($e2->auswertung(2026)['summe_einnahmen'] === 0, 'Auswertung von Org 2 ist leer');
$id2 = $e2->buchen(['datum' => '2026-01-02', 'typ' => 'einnahme', 'konto_id' => (int)$e2->konten()[0]['id'], 'kategorie_id' => $katEin2, 'text' => 'Org2', 'brutto' => 500, 'ust_satz' => 0]);
pruefe($e2->buchung($id2)['belegnummer'] === 'EB-0001-2026', 'Belegnummern zählen je Organisation getrennt');

// Storno
$sid = $e1->stornieren($id, '2026-03-20');
$s = $e1->buchung($sid);
pruefe(Geld::ausDb($s['brutto']) === -119000 && (int)$e1->buchung($id)['storniert'] === 1, 'Storno legt Gegenbuchung an');
erwarteFehler(fn() => $e1->stornieren($id), 'bereits storniert', 'Doppeltes Storno abgelehnt');
pruefe($e1->auswertung(2026)['summe_einnahmen'] === 0, 'Nach Storno keine Einnahmen mehr');

// Kleinunternehmer: keine Umsatzsteuer
$kid = $e1->buchen(['datum' => '2026-05-01', 'typ' => 'einnahme', 'konto_id' => $konto1, 'kategorie_id' => $katEin1, 'text' => 'KU', 'brutto' => 5000, 'ust_satz' => 19], true);
pruefe(Geld::ausDb($e1->buchung($kid)['ust']) === 0, 'Kleinunternehmer: Steuer 0');

// Moduswechsel nur ohne Buchungen
erwarteFehler(fn() => Fibu::einrichten($pdo, $o1, 'doppik'), 'keine Buchungen', 'Moduswechsel mit Buchungen abgelehnt');

// ---------- Doppik ----------
[$d1] = testOrg($pdo, 'dp-1', 'doppik');
[$d2] = testOrg($pdo, 'dp-2', 'doppik');
$kontenD1 = new DpKonten($pdo, $d1);
pruefe(count($kontenD1->liste()) === count(require __DIR__ . '/../lib/skr04.php'), 'SKR04 je Organisation angelegt');
$jahr = (int)date('Y');
$bu1 = new DpBuchungen($pdo, $d1);
$bu2 = new DpBuchungen($pdo, $d2);
$dat = "$jahr-02-01";
$bu1->buchen($dat, 'Eröffnung Bank', [['konto' => '1800', 'soll' => 1000000], ['konto' => '9000', 'haben' => 1000000]]);
$bu1->buchen($dat, 'Eröffnung EK', [['konto' => '9000', 'soll' => 1000000], ['konto' => '2000', 'haben' => 1000000]]);
$rid = $bu1->buchen("$jahr-02-10", 'Ausgangsrechnung', [['konto' => '1800', 'soll' => 119000], ['konto' => '4400', 'haben' => 119000, 'ust' => 'ust19']]);
$r = $bu1->buchung($rid);
pruefe(count($r['zeilen']) === 3 && $r['zeilen'][2]['nummer'] === '3806' && $r['zeilen'][2]['haben'] === 19000, 'Umsatzsteuer automatisch auf 3806 gebucht');
erwarteFehler(fn() => $bu1->buchen($dat, 'Schief', [['konto' => '1800', 'soll' => 100], ['konto' => '4400', 'haben' => 90]]), 'nicht ausgeglichen', 'Unausgeglichener Satz abgelehnt');
erwarteFehler(fn() => $bu1->buchen($dat, 'VSt falsch', [['konto' => '6815', 'haben' => 100, 'ust' => 'vst19'], ['konto' => '1800', 'soll' => 100]]), 'Soll-Seite', 'Vorsteuer im Haben abgelehnt');
$jahrId = (int)(new DpJahre($pdo, $d1))->nachJahr($jahr)['id'];
$aus = new DpAuswertung($pdo, $d1);
$bil = $aus->bilanz($jahrId);
pruefe($bil['differenz'] === 0, 'Bilanz ausgeglichen');
pruefe($aus->guv($jahrId)['ergebnis'] === 100000, 'GuV-Ergebnis 1.000 €');
pruefe($aus->ustva($jahrId, "$jahr-01-01", "$jahr-12-31")['zahllast'] === 19000, 'UStVA-Zahllast 190 €');
pruefe($aus->liquiditaet() === 1000000 + 119000, 'Liquide Mittel aus Konten 1600–1899');
pruefe($bu1->buchung($rid)['belegnummer'] === "BU-0003-$jahr", 'Doppik-Belegnummer fortlaufend');

// Mandantentrennung Doppik
$jahrId2 = (int)(new DpJahre($pdo, $d2))->nachJahr($jahr)['id'];
pruefe($bu2->buchung($rid) === null && $bu2->journal($jahrId2) === [], 'Org 2 sieht keine Doppik-Buchungen von Org 1');
pruefe($bu2->journal($jahrId) === [], 'Org 2 sieht auch über die Jahr-ID von Org 1 nichts');
pruefe((new DpAuswertung($pdo, $d2))->susa($jahrId)['zeilen'] === [], 'SuSa über fremde Jahr-ID ist leer');
erwarteFehler(fn() => $bu2->stornieren($rid), 'nicht gefunden', 'Org 2 kann Buchung von Org 1 nicht stornieren');
$bu2->buchen("$jahr-03-01", 'Org2', [['konto' => '1800', 'soll' => 100], ['konto' => '4400', 'haben' => 100]]);
pruefe((new DpAuswertung($pdo, $d1))->guv($jahrId)['ergebnis'] === 100000, 'Buchung von Org 2 ändert nichts bei Org 1');

$st = $bu1->stornieren($rid);
pruefe($aus->guv($jahrId)['ergebnis'] === 0 && $bu1->buchung($st)['storno_von_id'] === $rid, 'Doppik-Storno hebt die Buchung auf');
(new DpJahre($pdo, $d1))->setzeSperre($jahrId, true);
erwarteFehler(fn() => $bu1->buchen($dat, 'Gesperrt', [['konto' => '1800', 'soll' => 100], ['konto' => '4400', 'haben' => 100]]), 'gesperrt', 'Gesperrtes Jahr nimmt keine Buchung an');
