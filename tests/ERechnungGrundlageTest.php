<?php
// E-Rechnung, Grundlage: Leistungszeitraum, neue Felder an Kontakt und Rechnung
$pdo = Db::get();

pruefe(Leistungszeitraum::lesen('März 2026') === ['2026-03-01', '2026-03-31'], 'Monatsangabe');
pruefe(Leistungszeitraum::lesen('01.03.2026 - 31.03.2026') === ['2026-03-01', '2026-03-31'], 'Zeitraum mit Bindestrich');
pruefe(Leistungszeitraum::lesen('01.03.2026 – 31.03.2026') === ['2026-03-01', '2026-03-31'], 'Zeitraum mit Gedankenstrich');
pruefe(Leistungszeitraum::lesen('15.03.2026') === ['2026-03-15', null], 'Einzeltag');
pruefe(Leistungszeitraum::lesen('KW 12') === null && Leistungszeitraum::lesen('31.02.2026') === null, 'Unlesbares bleibt Text');
pruefe(Leistungszeitraum::lesen('31.03.2026 – 01.03.2026') === null, 'Verdrehter Zeitraum wird nicht gelesen');
pruefe(Leistungszeitraum::text(null, null) === '' && Leistungszeitraum::text('2026-03-15', null) === '15.03.2026'
    && Leistungszeitraum::text('2026-03-01', '2026-03-31') === '01.03.2026 – 31.03.2026', 'Text aus den Datumsfeldern');

[$o] = testOrg($pdo, 'erg');
$kon = new Kontakte($pdo, $o);
$firma = $kon->speichern(null, ['typ' => 'firma', 'firmenname' => 'Stadt X', 'erechnung' => '1', 'leitweg_id' => '991-12345-67']);
$kon->speichern($firma, ['typ' => 'firma', 'firmenname' => 'Stadt X']);
pruefe((int)$kon->nachId($firma)['erechnung'] === 1 && $kon->nachId($firma)['leitweg_id'] === '991-12345-67', 'Fehlende Schlüssel lassen die Werte stehen');
$roh = (string)hex2bin((string)$pdo->query("SELECT HEX(leitweg_id) FROM kbs_kontakte WHERE id = $firma")->fetchColumn());
pruefe(str_starts_with($roh, 'kbs1:'), 'Leitweg-ID liegt verschlüsselt in der Datenbank');
$kon->speichern($firma, ['typ' => 'firma', 'firmenname' => 'Stadt X', 'erechnung' => '0', 'leitweg_id' => '']);
pruefe((int)$kon->nachId($firma)['erechnung'] === 0 && $kon->nachId($firma)['leitweg_id'] === '', 'Ausdrücklich 0 schaltet ab');

$rech = new Rechnungen($pdo, $o);
$pos = [['text' => 'A', 'menge' => '1', 'einzelpreis' => '10', 'ust_satz' => 19]];
$basis = ['kontakt_id' => $firma, 'datum' => '2026-12-22'];
$id = $rech->entwurfSpeichern(null, $basis + ['leistungsdatum' => 'März 2026', 'referenz' => 'B-77'], $pos);
$r = $rech->nachId($id);
pruefe($r['leistung_von'] === '2026-03-01' && $r['leistung_bis'] === '2026-03-31' && $r['referenz'] === 'B-77', 'Zeitraum aus Text gelesen, Referenz gespeichert');
$rech->entwurfSpeichern($id, $basis + ['leistung_von' => '2026-04-01', 'leistung_bis' => '2026-04-30', 'ust0_grund' => 'par4', 'ust0_paragraf' => '22'], $pos);
$r = $rech->nachId($id);
pruefe($r['leistungsdatum'] === '01.04.2026 – 30.04.2026' && $r['ust0_grund'] === 'par4' && $r['ust0_paragraf'] === '22', 'Datumsfelder ergeben den Text, 0-%-Grund gespeichert');
$rech->entwurfSpeichern($id, $basis + ['leistungsdatum' => 'KW 12'], $pos);
$r = $rech->nachId($id);
pruefe($r['leistungsdatum'] === 'KW 12' && $r['leistung_von'] === null, 'Unlesbarer Text bleibt, ohne Datum');
erwarteFehler(fn() => $rech->entwurfSpeichern($id, $basis + ['leistung_von' => '2026-04-02', 'leistung_bis' => '2026-04-01'], $pos), 'Leistung', 'Ende vor Anfang abgelehnt');
erwarteFehler(fn() => $rech->entwurfSpeichern($id, $basis + ['leistung_bis' => '2026-04-01'], $pos), 'Leistung', 'Ende ohne Anfang abgelehnt');
erwarteFehler(fn() => $rech->entwurfSpeichern($id, $basis + ['ust0_grund' => 'quatsch'], $pos), 'Grund', 'Unbekannter 0-%-Grund abgelehnt');

// Umstieg: Beim ersten Anlegen der Spalte erhalten die Kontakte der Plattform-Kunden E-Rechnungen
[$oKunde] = testOrg($pdo, 'erg-kunde');
$kundenKontakt = $kon->speichern(null, ['typ' => 'firma', 'firmenname' => 'Plattform-Kunde']);
$anderer = $kon->speichern(null, ['typ' => 'firma', 'firmenname' => 'Anderer Kontakt']);
$pdo->exec("UPDATE kbs_organisationen SET abrechnung_kontakt_id = $kundenKontakt WHERE id = $oKunde");
$pdo->exec('ALTER TABLE kbs_kontakte DROP COLUMN erechnung');
Db::nachruesten($pdo);
pruefe((int)$kon->nachId($kundenKontakt)['erechnung'] === 1 && (int)$kon->nachId($anderer)['erechnung'] === 0, 'Umstieg: nur Plattform-Kunden eingeschaltet');
$kon->speichern($kundenKontakt, ['typ' => 'firma', 'firmenname' => 'Plattform-Kunde', 'erechnung' => '0']);
Db::nachruesten($pdo);
pruefe((int)$kon->nachId($kundenKontakt)['erechnung'] === 0, 'Umstieg läuft nur einmal, Abschalten bleibt');
