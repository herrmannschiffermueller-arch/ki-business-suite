<?php
// Import von Buchungen in die EÜR: DATEV-Buchungsstapel (SKR03/SKR04), einfache CSV, KBS-Export, Dubletten
$pdo = Db::get();

[$o] = testOrg($pdo, 'import-skr03', 'euer', ['kontenrahmen' => 'skr03']);
$euer = new Euer($pdo, $o);
$bank = (int)array_column($euer->konten(true), 'id', 'name')['Geschäftskonto'];
$kasse = (int)array_column($euer->konten(true), 'id', 'name')['Kasse'];

// Datumsformate
pruefe(EuerImport::datum('05.03.2026', null) === '2026-03-05' && EuerImport::datum('2026-03-05', null) === '2026-03-05'
    && EuerImport::datum('0503', 2026) === '2026-03-05' && EuerImport::datum('05032026', null) === '2026-03-05' && EuerImport::datum('5.3.26', null) === '2026-03-05', 'Datumsformate');
erwarteFehler(fn() => EuerImport::datum('0503', null), 'Jahr fehlt', 'DATEV-Datum ohne Jahr abgelehnt');
pruefe(EuerImport::geldArt('1200', 'skr03') === 'bank' && EuerImport::geldArt('1000', 'skr03') === 'kasse' && EuerImport::geldArt('8400', 'skr03') === null
    && EuerImport::geldArt('1800', 'skr04') === 'bank' && EuerImport::geldArt('1600', 'skr04') === 'kasse', 'Kasse und Bank je Kontenrahmen');

// DATEV-Buchungsstapel im SKR03 (Windows-1252, wie aus DATEV exportiert)
$datev = "\"EXTF\";700;21;\"Buchungsstapel\";13;20260115120000000;;\"RE\";\"\";\"\";1001;12345;20260101;4;20260101;20261231;\"Import\";\"\";1;0;0;\"EUR\"\r\n"
    . "Umsatz (ohne Soll/Haben-Kz);Soll/Haben-Kennzeichen;WKZ Umsatz;Kurs;Basis-Umsatz;WKZ Basis-Umsatz;Konto;Gegenkonto (ohne BU-Schlüssel);BU-Schlüssel;Belegdatum;Belegfeld 1;Belegfeld 2;Skonto;Buchungstext\r\n"
    . "1190,00;S;EUR;;;;1200;8400;;1501;RE-1001;;;Beratung Müller GmbH\r\n"
    . "59,50;H;EUR;;;;1200;4930;9;2001;ER-17;;;Bürobedarf Papier\r\n"
    . "23,80;S;EUR;;;;4920;1000;;2101;ER-18;;;Telefonkarte\r\n"
    . "500,00;S;EUR;;;;1400;8400;;2201;RE-1002;;;Forderung ohne Zahlung\r\n"
    . "100,00;H;EUR;;;;1200;4964;9;2301;ER-19;;;Software-Abo\r\n";
$gelesen = EuerImport::lesen(mb_convert_encoding($datev, 'Windows-1252', 'UTF-8'), 'skr03');
pruefe($gelesen['format'] === 'datev' && count($gelesen['zeilen']) === 5, 'DATEV-Stapel erkannt, 5 Zeilen');
$z = $gelesen['zeilen'];
pruefe($z[0]['datum'] === '2026-01-15' && $z[0]['typ'] === 'einnahme' && $z[0]['brutto'] === 119000 && $z[0]['sachkonto'] === '8400' && $z[0]['geld_art'] === 'bank', 'Bank im Soll an Erlöse = Einnahme');
pruefe($z[1]['typ'] === 'ausgabe' && $z[1]['sachkonto'] === '4930' && $z[1]['satz'] === 19 && $z[1]['text'] === 'Bürobedarf Papier', 'Bank im Haben = Ausgabe, BU 9 = 19 %, Umlaute aus Windows-1252');
pruefe($z[2]['typ'] === 'ausgabe' && $z[2]['sachkonto'] === '4920' && $z[2]['geld_art'] === 'kasse', 'Aufwand im Soll gegen Kasse = Ausgabe aus der Kasse');
pruefe($z[3]['fehler'] !== null && str_contains($z[3]['fehler'], 'Kasse oder Bank'), 'Buchung ohne Geldkonto wird nicht übernommen');

$geprueft = EuerImport::pruefen($pdo, $o, $gelesen['zeilen'], 'skr03', $bank);
$p = $geprueft['zeilen'];
pruefe($p[0]['status'] === 'ok' && $p[0]['kategorie_name'] === 'Umsatzerlöse' && $p[0]['satz'] === 19 && $p[0]['text'] === 'Beratung Müller GmbH (Beleg RE-1001)', 'Erlöse 8400 → Kategorie Umsatzerlöse, 19 % aus dem Konto, Beleg im Text');
pruefe($p[1]['kategorie_name'] === 'Bürobedarf' && $p[2]['kategorie_name'] === 'Telefon und Internet' && (int)$p[2]['konto_id'] === $kasse, 'Sachkonten finden die Standard-Kategorien, Kasse aus DATEV');
pruefe($p[2]['satz'] === 0, 'Ohne BU-Schlüssel und ohne Steuer im Kontonamen: 0 %');
pruefe($p[3]['status'] === 'fehler' && $p[4]['kategorie_name'] === 'Software und IT', 'Fehlerzeile übersprungen, 4964 → Software und IT');

$anzahl = EuerImport::importieren($pdo, $o, $p, false);
pruefe($anzahl === 4, '4 Buchungen importiert');
$a = $euer->auswertung(2026);
pruefe($a['summe_einnahmen'] === 100000 && $a['umsatzsteuer'] === 19000, 'Einnahme netto 1.000 €, USt 190 €');
pruefe($a['summe_ausgaben'] === 5000 + 2380 + 8403 && $a['vorsteuer'] === 950 + 1597, 'Ausgaben und Vorsteuer stimmen');

// Zweiter Import derselben Datei: alles schon gebucht
$nochmal = EuerImport::pruefen($pdo, $o, EuerImport::lesen($datev, 'skr03')['zeilen'], 'skr03', $bank)['zeilen'];
pruefe(count(array_filter($nochmal, fn($r) => $r['status'] === 'doppelt')) === 4 && EuerImport::importieren($pdo, $o, $nochmal, false) === 0, 'Erneuter Import erkennt Dubletten und bucht nichts');

// Einfache CSV mit Vorzeichen, unbekanntem Sachkonto und Kategorie-Namen
$csv = "Datum,Text,Betrag,Sachkonto,Kategorie,Konto\n"
    . "01.02.2026,Honorar Vortrag,\"450,00\",,Vorträge,Kasse\n"
    . "02.02.2026,Porto Briefmarken,-8.50,4910,,\n"
    . "03.02.2026,Unsinn,abc,,,\n";
$g = EuerImport::lesen($csv, 'skr03');
$p = EuerImport::pruefen($pdo, $o, $g['zeilen'], 'skr03', $bank);
$z = $p['zeilen'];
pruefe($g['format'] === 'csv' && $z[0]['typ'] === 'einnahme' && $z[0]['kategorie_neu'] === 'Vorträge' && (int)$z[0]['konto_id'] === $kasse, 'CSV: positiver Betrag = Einnahme, neue Kategorie, Konto nach Name');
pruefe($z[1]['typ'] === 'ausgabe' && $z[1]['brutto'] === 850 && $z[1]['kategorie_neu'] === 'Porto' && (int)$z[1]['konto_id'] === $bank, 'Negativer Betrag = Ausgabe, Kategorie aus der Kontobezeichnung, Standardkonto');
pruefe($z[2]['status'] === 'fehler', 'Ungültiger Betrag als Fehler markiert');
pruefe(count($p['neue_kategorien']) === 2, 'Vorschau nennt die neuen Kategorien');
pruefe(EuerImport::importieren($pdo, $o, $z, false) === 2, 'CSV: 2 Buchungen importiert');
pruefe(array_column($euer->kategorien(), 'konto', 'name')['Porto'] === '4910', 'Neue Kategorie übernimmt das Sachkonto');

// KBS-Export einer anderen Organisation (SKR04) lässt sich einlesen
[$o4] = testOrg($pdo, 'import-skr04', 'euer');
$e4 = new Euer($pdo, $o4);
$bank4 = (int)$e4->konten(true)[0]['id'];
$export = "\xEF\xBB\xBFDatum;Beleg;Art;Text;Kategorie;Sachkonto (SKR04);Konto;Netto;USt-Satz;USt;Brutto\n"
    . "10.03.2026;EB-0001-2026;Einnahme;Workshop;Umsatzerlöse;4400;Geschäftskonto;1.000,00;19 %;190,00;1.190,00\n"
    . "11.03.2026;EB-0002-2026;Ausgabe;Bahnfahrt;Reisekosten;6670;Geschäftskonto;50,00;7 %;3,50;53,50\n";
$z = EuerImport::pruefen($pdo, $o4, EuerImport::lesen($export, 'skr04')['zeilen'], 'skr04', $bank4)['zeilen'];
pruefe($z[0]['kategorie_name'] === 'Umsatzerlöse' && $z[0]['satz'] === 19 && $z[1]['kategorie_name'] === 'Reisekosten' && $z[1]['satz'] === 7 && $z[1]['brutto'] === 5350, 'KBS-Export: Art, Brutto, Satz und Kategorie über Sachkonto');
pruefe(EuerImport::importieren($pdo, $o4, $z, true) === 2 && $e4->auswertung(2026)['umsatzsteuer'] === 0, 'Kleinunternehmer: Import ohne Umsatzsteuer');

// SKR04-Datei in einer SKR03-FIBU: Standard-Kategorien über die Zuordnung, sonst neue Kategorie ohne fremdes Sachkonto
$z = EuerImport::pruefen($pdo, $o, EuerImport::lesen($export, 'skr04')['zeilen'], 'skr04', $bank)['zeilen'];
pruefe($z[0]['kategorie_name'] === 'Umsatzerlöse' && $z[1]['kategorie_name'] === 'Reisekosten', 'Fremder Kontenrahmen: Kategorien über die Standard-Zuordnung');

// Fehlende Pflichtspalten und Mandantentrennung
erwarteFehler(fn() => EuerImport::lesen("Name;Wert\nA;1\n", 'skr03'), 'Kopfzeile wurde nicht erkannt', 'Unbekannte Kopfzeile abgelehnt');
erwarteFehler(fn() => EuerImport::pruefen($pdo, $o4, [], 'skr04', $bank), 'aktives Bank- oder Kassenkonto', 'Konto einer fremden Organisation abgelehnt');
