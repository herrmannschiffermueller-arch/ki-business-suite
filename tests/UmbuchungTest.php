<?php
// Umbuchung zwischen eigenen Konten in der EÜR (Bank ↔ Kasse): zwei gekoppelte Buchungen, ergebnisneutral,
// gemeinsames Storno, Kassenbuch, Import, Nachrüsten und Zurückspielen der Datensicherung.
$pdo = Db::get();
[$id, $admin] = testOrg($pdo, 'umb', 'euer');
$org = (new Organisationen($pdo))->nachId($id);
$euer = new Euer($pdo, $id);
$konten = array_column($euer->konten(), 'id', 'name');
$bank = (int)$konten['Geschäftskonto'];
$kasse = (int)$konten['Kasse'];
$euer->kontoSpeichern($bank, 'Geschäftskonto', 'bank', '1000,00');
$kat = fn(string $typ) => (int)$euer->kategorien($typ, true)[0]['id'];
$euer->buchen(['datum' => '2026-03-01', 'typ' => 'einnahme', 'konto_id' => $bank, 'kategorie_id' => $kat('einnahme'), 'text' => 'Honorar', 'brutto' => 119000, 'ust_satz' => 19]);

$stand = fn() => [$euer->auswertung(2026), $euer->monatsergebnisse(2026), (new ControllingFinanz($pdo, $org))->monatsverlauf(2026),
    (new ControllingFinanz($pdo, $org))->monatsverlauf(2026, 'einnahme'), Fibu::ustZahllast($pdo, $id, 'euer', '2026-01-01', '2026-12-31'),
    Fibu::monatsSumme($pdo, $id, 'euer', '2026-03'), $euer->liquiditaet()];
$saldo = fn() => array_column($euer->konten(), 'saldo_cent', 'id');
$vorher = $stand();
$salden = $saldo();

$u = $euer->umbuchen('2026-03-10', $bank, $kasse, 20000);
[$ab, $zu] = [$euer->buchung($u[0]), $euer->buchung($u[1])];
pruefe($ab['typ'] === 'ausgabe' && (int)$ab['konto_id'] === $bank && $zu['typ'] === 'einnahme' && (int)$zu['konto_id'] === $kasse, 'Abgang beim Quellkonto, Zugang beim Zielkonto');
pruefe((int)$ab['umbuchung_id'] === $u[0] && (int)$zu['umbuchung_id'] === $u[0], 'Beide Hälften sind gekoppelt');
pruefe((int)$ab['ust_satz'] === 0 && str_contains($ab['text'], 'Geschäftskonto') && str_contains($ab['text'], 'Kasse'), 'Ohne Umsatzsteuer, Text nennt beide Konten');
pruefe($saldo()[$bank] === $salden[$bank] - 20000 && $saldo()[$kasse] === $salden[$kasse] + 20000, 'Beide Salden ändern sich');
pruefe($stand() === $vorher, 'Ergebnis, Monatswerte, Controlling, Umsatzsteuer und liquide Mittel bleiben gleich');

$kb = (new Kassenbuch($pdo, $org))->lies(2026, $kasse, 3);
pruefe($kb['einnahmen'] === 20000 && count($kb['zeilen']) === 1, 'Kassenbuch zeigt die Abhebung als Zugang');
$pdfText = (new FibuPdf($pdo, $org))->pdf(2026, 'steuerberater', '2026-12-23');
pruefe(str_contains($pdfText, 'Buchungsliste \\(3 Buchungen') || str_contains($pdfText, 'Buchungsliste (3 Buchungen'), 'PDF-Liste zeigt beide Hälften');
// Die PDF-Schrift kennt nur Windows-1252: Die Richtung muss dort lesbar sein
preg_match_all('/\((?:\\\\.|[^\\\\)])*\) Tj/s', $pdfText, $m);
$sichtbar = (string)iconv('Windows-1252', 'UTF-8//IGNORE', implode(' ', array_map(fn($t) => stripcslashes(substr($t, 1, -4)), $m[0])));
pruefe(str_contains($sichtbar, 'nach Kasse'), 'PDF nennt die Richtung der Umbuchung');

// Schutz vor einseitigen Umbuchungen
$umbKat = (int)$zu['kategorie_id'];
pruefe(!in_array(Fibu::UMBUCHUNG_KATEGORIE, array_column($euer->kategorien(null, true), 'name'), true), 'Kategorie steht in keiner Auswahlliste');
erwarteFehler(fn() => $euer->buchen(['datum' => '2026-03-11', 'typ' => 'einnahme', 'konto_id' => $kasse, 'kategorie_id' => $umbKat, 'text' => 'x', 'brutto' => 100, 'ust_satz' => 0]),
    'Umbuchung', 'Einzelbuchung auf die Umbuchungs-Kategorie wird abgelehnt');
erwarteFehler(fn() => $euer->umbuchen('2026-03-11', $bank, $bank, 100), 'verschiedene', 'Gleiches Konto');
erwarteFehler(fn() => $euer->umbuchen('2026-03-11', $bank, $kasse, 0), 'größer als 0', 'Betrag 0');
erwarteFehler(fn() => $euer->umbuchen('2026-13-40', $bank, $kasse, 100), 'Datum', 'Ungültiges Datum');
[$fremdId] = testOrg($pdo, 'umb-fremd', 'euer');
$fremdKonto = (int)(new Euer($pdo, $fremdId))->konten()[0]['id'];
erwarteFehler(fn() => $euer->umbuchen('2026-03-11', $bank, $fremdKonto, 100), 'aktive', 'Fremdes Konto');
$alt = $euer->kontoSpeichern(null, 'Alte Kasse', 'kasse', '', false);
erwarteFehler(fn() => $euer->umbuchen('2026-03-11', $bank, $alt, 100), 'aktive', 'Stillgelegtes Konto');

// Eine selbst angelegte Kategorie „Umbuchung“ zählt weiter normal
$eigene = $euer->kategorieAnlegen('Umbuchung', 'ausgabe');
$n = $euer->buchen(['datum' => '2026-04-01', 'typ' => 'ausgabe', 'konto_id' => $bank, 'kategorie_id' => $eigene, 'text' => 'x', 'brutto' => 500, 'ust_satz' => 0]);
pruefe($euer->auswertung(2026)['summe_ausgaben'] === 500, 'Eigene Kategorie mit ähnlichem Namen zählt mit');
$euer->stornieren($n, '2026-04-01');

// Storno trifft immer beide Hälften
foreach ([0, 1] as $haelfte) {
    $u2 = $euer->umbuchen('2026-05-02', $kasse, $bank, 3000);
    $vorStorno = $saldo();
    $s = $euer->stornieren($u2[$haelfte], '2026-05-03');
    pruefe((int)$euer->buchung($s)['storno_von_id'] === $u2[$haelfte], 'Storno-Nummer gehört zur gewählten Hälfte');
    pruefe((int)$euer->buchung($u2[0])['storniert'] === 1 && (int)$euer->buchung($u2[1])['storniert'] === 1, 'Beide Hälften storniert');
    pruefe($saldo()[$kasse] === $vorStorno[$kasse] + 3000 && $saldo()[$bank] === $vorStorno[$bank] - 3000, 'Salden zurückgesetzt');
    erwarteFehler(fn() => $euer->stornieren($u2[1 - $haelfte]), 'bereits storniert', 'Zweites Storno über die andere Hälfte');
}
pruefe($euer->auswertung(2026)['gewinn'] === 100000, 'Nach allen Stornos unverändertes Ergebnis');

// Import: ein exportiertes CSV mit Umbuchungen darf keine halben Buchungen erzeugen
$csv = "Datum,Text,Betrag,Art,Kategorie,Konto\n10.03.2026,Fremde Umbuchung,\"200,00\",Ausgabe," . Fibu::UMBUCHUNG_KATEGORIE . ",Geschäftskonto\n";
$gelesen = EuerImport::lesen($csv, 'skr04');
$geprueft = EuerImport::pruefen($pdo, $id, $gelesen['zeilen'], 'skr04', $bank);
pruefe($geprueft['zeilen'][0]['status'] === 'fehler' && str_contains($geprueft['zeilen'][0]['hinweis'], 'Umbuchen'), 'Import weist Umbuchungen mit Hinweis ab');

// Datensicherung: Kopplung bleibt beim Zurückspielen erhalten
$sich = new Datensicherung($pdo, $id);
$datei = $sich->sichern('Admin')['datei'];
$pdo->exec("UPDATE kbs_euer_buchungen SET umbuchung_id = NULL WHERE org_id = $id");
$sich->zurueckspielen($datei, 'Admin', $admin);
pruefe((int)$euer->buchung($u[1])['umbuchung_id'] === $u[0], 'Kopplung nach dem Zurückspielen erhalten');

// Nachrüsten einer älteren Datenbank
$pdo->exec('ALTER TABLE kbs_euer_buchungen DROP COLUMN umbuchung_id');
Db::nachruesten($pdo);
pruefe($pdo->query("SHOW COLUMNS FROM kbs_euer_buchungen LIKE 'umbuchung_id'")->fetch() !== false, 'Nachrüsten legt die Spalte an');
