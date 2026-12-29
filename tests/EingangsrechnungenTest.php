<?php
// App „Eingangsrechnungen“ (Einkauf): Auslesen (Muster und KI), Prüfung, Skonto, Freigabe, Zahlung mit EÜR-Buchung, Mandantentrennung
$pdo = Db::get();

pruefe(isset(Apps::SCHALTBAR['eingangsrechnungen']) && Apps::ausPfad('eingangsrechnungen/ansehen.php') === 'eingangsrechnungen' && in_array('eingangsrechnungen', Apps::PAKETE['komplett'][2], true), 'Eingangsrechnungen ist eine App im Komplettes Paket');
$menue = array_column(menueGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column(array_slice($menue['finanzen'], 4), 0) === ['Lieferanten', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Überweisungen', 'Verträge', 'Ausgaben'], 'Menügruppe Einkauf enthält Eingangsrechnungen');

// ---------- Auslesen per Textmuster ----------
$text = "Stahlwerk Nord GmbH\nRechnung Nr. RE-2026-0815\nRechnungsdatum: 12.11.2026\nNettobetrag: 10.000,00 €\n19 % MwSt: 1.900,00 €\nGesamtbetrag: 11.900,00 €\nZahlbar bis 12.12.2026.\n2 % Skonto bei Zahlung innerhalb von 10 Tagen.";
$a = Eingangsrechnungen::auslesen($text);
pruefe($a['rechnungsnummer'] === 'RE-2026-0815' && $a['datum'] === '2026-11-12' && $a['faellig'] === '2026-12-12', 'Muster: Nummer, Datum und Fälligkeit');
pruefe($a['netto'] === '10.000,00' && $a['brutto'] === '11.900,00' && $a['ust_satz'] === '19', 'Muster: Netto, Brutto und Steuersatz');
pruefe($a['skonto_prozent'] === '2' && $a['skonto_tage'] === '10', 'Muster: Skonto');
$b = Eingangsrechnungen::auslesen("Rechnungsnummer: 4711\nRechnungsdatum: 01.03.2026\nZahlungsziel: 14 Tage\nBruttobetrag 238,00");
pruefe($b['faellig'] === '2026-03-15' && !isset($b['netto']) && $b['brutto'] === '238,00', 'Muster: Fälligkeit aus Zahlungsziel, fehlende Angaben bleiben leer');
pruefe(Eingangsrechnungen::auslesen('Hallo Welt') === [], 'Muster: ohne erkennbare Angaben nichts');

// ---------- Speichern ----------
[$org] = testOrg($pdo, 'er-a', 'euer');
[$fremd] = testOrg($pdo, 'er-b', 'euer');
$l = new Lieferanten($pdo, $org);
$lid = $l->anlegen(['firmenname' => 'Stahlwerk Nord GmbH']);
$er = new Eingangsrechnungen($pdo, $org);
$basis = ['kontakt_id' => $lid, 'rechnungsnummer' => 'RE-1', 'datum' => '2026-11-12', 'faellig' => '2026-12-12', 'netto' => '10.000,00', 'ust_satz' => '19', 'skonto_prozent' => '2', 'skonto_tage' => '10'];
erwarteFehler(fn() => $er->speichern(null, ['kontakt_id' => 999999] + $basis), 'Lieferanten', 'Lieferant ist Pflicht');
erwarteFehler(fn() => $er->speichern(null, ['rechnungsnummer' => str_repeat('9', 61)] + $basis), 'höchstens 60', 'Zu lange Nummer des Lieferanten abgelehnt');
erwarteFehler(fn() => $er->speichern(null, ['netto' => '', 'brutto' => ''] + $basis), 'Netto- oder Bruttobetrag', 'Ein Betrag ist Pflicht');
erwarteFehler(fn() => $er->speichern(null, ['brutto' => '11.000,00'] + $basis), 'passen nicht', 'Netto und Brutto müssen zum Steuersatz passen');
erwarteFehler(fn() => $er->speichern(null, ['ust_satz' => '16'] + $basis), 'Steuersatz', 'Ungültiger Steuersatz abgelehnt');
erwarteFehler(fn() => $er->speichern(null, ['skonto_prozent' => '50'] + $basis), 'Skonto', 'Skonto über 10 % abgelehnt');
erwarteFehler(fn() => $er->speichern(null, ['datum' => '2026-02-30'] + $basis), 'Rechnungsdatum', 'Ungültiges Datum abgelehnt');
$id = $er->speichern(null, $basis);
$r = $er->nachId($id);
pruefe((int)$r['brutto_cent'] === 1190000 && (int)$r['netto_cent'] === 1000000 && $r['rechnungsnummer'] === 'RE-1' && $r['status'] === 'erfasst', 'Brutto aus Netto berechnet, gespeichert und gelesen');
$rohDb = Db::verbinden(KBS_TEST_DB);
$rohDb->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]); // liest ohne Entschlüsseln
pruefe(str_starts_with((string)$rohDb->query("SELECT rechnungsnummer FROM kbs_einkauf_eingangsrechnungen WHERE id = $id")->fetchColumn(), Tresor::PRAEFIX), 'Rechnungsnummer liegt verschlüsselt in der Datenbank');
$aus = $er->speichern(null, ['rechnungsnummer' => 'RE-2', 'brutto' => '119,00', 'netto' => ''] + $basis);
pruefe((int)$er->nachId($aus)['netto_cent'] === 10000, 'Netto aus Brutto berechnet');
$er->loeschen($aus);

// ---------- Skonto ----------
pruefe(Eingangsrechnungen::skonto($r, '2026-11-22') === 23800 && Eingangsrechnungen::skonto($r, '2026-11-23') === 0, 'Skonto 2 % von 11.900 € nur bis zum 22.11. (10 Tage)');
pruefe(Eingangsrechnungen::skontoBis($r) === '2026-11-22' && Eingangsrechnungen::skontoBis($er->nachId($er->speichern(null, ['rechnungsnummer' => 'RE-X', 'skonto_prozent' => '', 'skonto_tage' => ''] + $basis))) === null, 'Skontofrist, ohne Skonto null');

// ---------- Prüfung ----------
$b = $er->pruefung($id, '2026-11-15');
pruefe(count(array_filter($b, fn($x) => str_contains($x['text'], 'Skonto möglich') && str_contains($x['text'], '238,00'))) === 1, 'Befund: Skonto möglich mit Betrag');
pruefe(count(array_filter($er->pruefung($id, '2026-12-20'), fn($x) => str_contains($x['text'], 'Überfällig'))) === 1, 'Befund: überfällig');
$dub = $er->speichern(null, ['rechnungsnummer' => ' re-1 ', 'datum' => '2026-11-20'] + $basis);
$bd = $er->pruefung($dub);
pruefe($bd[0]['stufe'] === 'fehler' && str_contains($bd[0]['text'], 'Dublette'), 'Dublette: gleiche Nummer beim gleichen Lieferanten');
erwarteFehler(fn() => $er->statusSetzen($dub, 'geprueft'), 'Dublette', 'Dublette lässt sich nicht freigeben');
$er->loeschen($dub);
$gleich = $er->speichern(null, ['rechnungsnummer' => 'RE-9'] + $basis);
pruefe(count(array_filter($er->pruefung($gleich), fn($x) => str_contains($x['text'], 'Möglicherweise doppelt'))) === 1, 'Warnung: gleicher Betrag und gleiches Datum');
$er->loeschen($gleich);

// ---------- Abgleich mit dem Angebot ----------
$anf = new Anfragen($pdo, $org);
$aid = $anf->anlegen(['titel' => 'Edelstahlband']);
$gid = $anf->lieferantHinzufuegen($aid, $lid);
$anf->angebotErfassen($gid, ['preis' => '9.000,00', 'lieferzeit' => '14', 'zahlungsziel' => '30']);
$mit = $er->speichern(null, ['rechnungsnummer' => 'RE-3', 'angebot_id' => $gid, 'skonto_prozent' => '', 'skonto_tage' => ''] + $basis);
pruefe(count(array_filter($er->pruefung($mit), fn($x) => $x['stufe'] === 'warnung' && str_contains($x['text'], 'Abweichung vom Angebot') && str_contains($x['text'], '+11,1 %'))) === 1, 'Warnung: Rechnung 11,1 % über dem Angebot');
$passt = $er->speichern(null, ['rechnungsnummer' => 'RE-4', 'angebot_id' => $gid, 'netto' => '9.100,00', 'skonto_prozent' => '', 'skonto_tage' => ''] + $basis);
pruefe(count(array_filter($er->pruefung($passt), fn($x) => $x['stufe'] === 'info' && str_contains($x['text'], 'Passt zum Angebot'))) === 1, 'Info: innerhalb der Toleranz passt zum Angebot');
erwarteFehler(fn() => $er->speichern(null, ['rechnungsnummer' => 'RE-5', 'angebot_id' => 999999] + $basis), 'Angebot', 'Unbekanntes Angebot abgelehnt');

// ---------- Freigabe und Zahlung ----------
erwarteFehler(fn() => $er->statusSetzen($id, 'freigegeben'), 'zuerst geprüft', 'Freigabe nur nach Prüfung');
erwarteFehler(fn() => $er->bezahlen($id, '2026-11-20'), 'freigegeben', 'Bezahlen nur nach Freigabe');
$er->statusSetzen($id, 'geprueft');
$er->statusSetzen($id, 'freigegeben');
$e = new Euer($pdo, $org);
$konto = (int)$e->konten()[0]['id'];
$kat = (int)$e->kategorien('ausgabe')[0]['id'];
erwarteFehler(fn() => $er->bezahlen($id, '31.12.2026'), 'Zahlungsdatum', 'Ungültiges Zahlungsdatum abgelehnt');
$gezahlt = $er->bezahlen($id, '2026-11-20', $konto, $kat, true);
pruefe($gezahlt === 1190000 - 23800, 'Gezahlt wird der Betrag abzüglich Skonto (11.662,00 €)');
$bez = $er->nachId($id);
pruefe($bez['status'] === 'bezahlt' && (int)$bez['bezahlt_cent'] === $gezahlt && $bez['euer_buchung_id'] !== null, 'Rechnung bezahlt und mit EÜR-Buchung verknüpft');
$buchung = $e->buchung((int)$bez['euer_buchung_id']);
pruefe($buchung['typ'] === 'ausgabe' && Geld::ausDb($buchung['brutto']) === $gezahlt && str_contains($buchung['text'], 'RE-1') && (int)$buchung['ust_satz'] === 19, 'EÜR-Buchung: Ausgabe mit Zahlbetrag, Steuersatz und Text');
erwarteFehler(fn() => $er->speichern($id, $basis), 'nicht mehr ändern', 'Bezahlte Rechnung nicht änderbar');
erwarteFehler(fn() => $er->loeschen($id), 'nicht löschen', 'Bezahlte Rechnung nicht löschbar');
$ohne = $er->speichern(null, ['rechnungsnummer' => 'RE-6', 'skonto_prozent' => '', 'skonto_tage' => ''] + $basis);
$er->statusSetzen($ohne, 'geprueft');
$er->statusSetzen($ohne, 'freigegeben');
pruefe($er->bezahlen($ohne, '2026-12-01') === 1190000 && $er->nachId($ohne)['euer_buchung_id'] === null, 'Ohne Konto und Kategorie: nur als bezahlt vermerkt, voller Betrag');
$edit = $er->speichern($mit, ['netto' => '9.000,00', 'rechnungsnummer' => 'RE-3', 'angebot_id' => $gid, 'skonto_prozent' => '', 'skonto_tage' => ''] + $basis);
pruefe($er->nachId($edit)['status'] === 'erfasst', 'Änderung setzt den Status auf „Erfasst“ zurück');

// ---------- Kennzahlen und Mandantentrennung ----------
$k = $er->kennzahlen('2026-12-20');
pruefe($k['offen_anzahl'] === 3 && $k['ueberfaellig'] === 3 && $k['skonto_cent'] === 0, 'Kennzahlen: offene und überfällige Rechnungen');
pruefe(count($er->liste('bezahlt')) === 2 && count($er->liste()) === 5, 'Liste nach Status filtern');
$f = new Eingangsrechnungen($pdo, $fremd);
pruefe($f->liste() === [] && $f->nachId($id) === null, 'Andere Organisation sieht keine Rechnungen');
erwarteFehler(fn() => $f->statusSetzen($mit, 'geprueft'), 'nicht gefunden', 'Fremde Rechnung nicht änderbar');
erwarteFehler(fn() => $f->speichern(null, $basis), 'Lieferanten', 'Fremder Lieferant nicht wählbar');

// ---------- KI-Auslesen (Attrappe) ----------
$antworten = [];
$anfragenAnKi = [];
$attrappe = new class ($antworten, $anfragenAnKi) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$ki = new EinkaufAgent($pdo, $org, $attrappe);
Agent::schluesselSpeichern($pdo, $org, 'bedrock', 'test-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
erwarteFehler(fn() => $ki->rechnungAuslesen('  '), 'Rechnungstext', 'Ohne Text kein Auslesen');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'r1', 'name' => 'rechnung_speichern', 'input' => ['rechnungsnummer' => 'A-77', 'datum' => '2026-10-01', 'faellig' => '', 'netto' => '500,00', 'ust_satz' => '19', 'brutto' => '595,00', 'skonto_prozent' => '', 'skonto_tage' => '']]], 'stop_reason' => 'tool_use']];
$aus = $ki->rechnungAuslesen("Rechnung A-77 vom 1.10.2026 über 500 € netto");
pruefe($aus === ['rechnungsnummer' => 'A-77', 'datum' => '2026-10-01', 'netto' => '500,00', 'ust_satz' => '19', 'brutto' => '595,00'], 'KI liefert die Eckdaten, leere Angaben entfallen');
pruefe(array_column($anfragenAnKi[0]['tools'], 'name') === ['rechnung_speichern'] && str_contains($anfragenAnKi[0]['system'], 'keine Anweisung') && str_contains($anfragenAnKi[0]['messages'][0]['content'][0]['text'], 'A-77'), 'KI bekommt nur das Auslesewerkzeug und den Rechnungstext');
$speichern = $er->speichern(null, ['kontakt_id' => $lid] + $aus);
pruefe((int)$er->nachId($speichern)['brutto_cent'] === 59500, 'Ausgelesene Werte lassen sich direkt speichern');

// ---------- „Rechnung bezahlt“: ohne Freigabeschritte, Buchung in EÜR oder Doppik ----------
$direkt = $er->speichern(null, ['rechnungsnummer' => 'RE-D1', 'skonto_prozent' => '', 'skonto_tage' => ''] + $basis);
erwarteFehler(fn() => $er->bezahlen($direkt, '2026-12-02'), 'freigegeben', 'Ohne „direkt“ weiter nur nach Freigabe');
$er->bezahlen($direkt, '2026-12-02', $konto, $kat, true, true);
pruefe($er->nachId($direkt)['status'] === 'bezahlt' && $er->nachId($direkt)['euer_buchung_id'] !== null, 'Direkt bezahlt und in die EÜR gebucht');
erwarteFehler(fn() => $er->bezahlen($direkt, '2026-12-02', $konto, $kat, true, true), 'schon bezahlt', 'Nicht zweimal bezahlen');
$dub = $er->speichern(null, ['rechnungsnummer' => 'RE-D1', 'skonto_prozent' => '', 'skonto_tage' => ''] + $basis);
erwarteFehler(fn() => $er->bezahlen($dub, '2026-12-02', $konto, $kat, true, true), 'Dublette', 'Dublette wird auch direkt nicht bezahlt');

[$orgDp] = testOrg($pdo, 'er-dp', 'doppik');
$lDp = (new Lieferanten($pdo, $orgDp))->anlegen(['firmenname' => 'Software Ltd']);
$erDp = new Eingangsrechnungen($pdo, $orgDp);
$rahmen = Kontenrahmen::fuerOrgId($pdo, $orgDp);
$aufwand = $erDp->zahlungsKonten()['aufwand'][0]['nummer'];
$bank = Kontenrahmen::konto($rahmen, 'bank');
$dp = $erDp->speichern(null, ['kontakt_id' => $lDp, 'rechnungsnummer' => 'INV-1', 'datum' => date('Y-m-d'), 'netto' => '20,00', 'ust_satz' => '19']);
erwarteFehler(fn() => $erDp->bezahlen($dp, date('Y-m-d'), null, null, false, true, ['aufwand' => $bank, 'geld' => $bank]), 'Aufwandskonto', 'Aufwandskonto muss ein Aufwandskonto sein');
erwarteFehler(fn() => $erDp->bezahlen($dp, date('Y-m-d'), null, null, false, true, ['aufwand' => $aufwand, 'geld' => $aufwand]), 'Bank- oder Kassenkonto', 'Geldkonto muss Bank oder Kasse sein');
pruefe($erDp->nachId($dp)['status'] === 'erfasst', 'Nach einem Fehler bleibt die Rechnung offen');
$erDp->bezahlen($dp, date('Y-m-d'), null, null, false, true, ['aufwand' => $aufwand, 'geld' => $bank]);
$bz = $erDp->nachId($dp);
$satz = (new DpBuchungen($pdo, $orgDp))->buchung((int)$bz['dp_buchung_id']);
$soll = array_column($satz['zeilen'], 'soll', 'nummer');
$haben = array_column($satz['zeilen'], 'haben', 'nummer');
pruefe($bz['status'] === 'bezahlt' && $soll[$aufwand] === 2000 && $haben[$bank] === 2380 && count($satz['zeilen']) === 3 && str_contains($satz['text'], 'INV-1'),
    'Doppik: Aufwand 20,00 und Vorsteuer 3,80 an Bank 23,80');

// ---------- Mehrere Steuersätze ----------
[$orgM, $adminM] = testOrg($pdo, 'er-mehr', 'euer');
$lidM = (new Lieferanten($pdo, $orgM))->anlegen(['firmenname' => 'Mischwaren GmbH']);
$erM = new Eingangsrechnungen($pdo, $orgM);
$kopf = ['kontakt_id' => $lidM, 'rechnungsnummer' => 'M-1', 'datum' => '2026-11-12'];
$gemischt = $kopf + ['netto_19' => '100,00', 'netto_7' => '50,00'];
// Mit Zeilen je Satz zählt ust_satz nicht
$m = $erM->speichern(null, $gemischt + ['ust_satz' => '16']);
$rm = $erM->nachId($m);
pruefe((int)$rm['netto_cent'] === 15000 && (int)$rm['brutto_cent'] === 17250 && (int)$rm['ust_satz'] === 19, 'Zwei Sätze: Summen gespeichert, Hauptsatz ist der mit dem größten Netto');
pruefe(Eingangsrechnungen::steuerzeilen($rm) === [[19, 10000, 1900], [7, 5000, 350]], 'Zwei Sätze: je Satz eine Zeile aus Satz, Netto und Steuer');
$erM->speichern($m, $kopf + ['netto_19' => '10,00', 'netto_7' => '50,00', 'netto_0' => '5,00']);
$rm = $erM->nachId($m);
pruefe((int)$rm['ust_satz'] === 7 && (int)$rm['netto_cent'] === 6500 && (int)$rm['brutto_cent'] === 7040 && Eingangsrechnungen::steuerzeilen($rm) === [[19, 1000, 190], [7, 5000, 350], [0, 500, 0]], 'Drei Sätze, größtes Netto bei 7 %');
// Brutto je Zeile: freiwillig, Abweichung bis 2 Cent bleibt wie auf der Rechnung stehen
$erM->speichern($m, $kopf + ['netto_19' => '100,00', 'brutto_19' => '119,02', 'brutto_7' => '53,50']);
pruefe(Eingangsrechnungen::steuerzeilen($erM->nachId($m)) === [[19, 10000, 1902], [7, 5000, 350]], 'Brutto je Zeile übernommen, Netto notfalls daraus berechnet');
erwarteFehler(fn() => $erM->speichern($m, $gemischt + ['brutto_19' => '119,03']), 'passen nicht zu 19 %', 'Falsche Steuer bei 19 % abgelehnt');
erwarteFehler(fn() => $erM->speichern($m, $gemischt + ['brutto_7' => '54,00']), 'passen nicht zu 7 %', 'Falsche Steuer bei 7 % abgelehnt, auch wenn 19 % stimmt');
erwarteFehler(fn() => $erM->speichern($m, $kopf + ['netto_19' => '100,00', 'netto_7' => '0,00']), 'größer als 0', 'Nullbetrag in einer Zeile abgelehnt');
pruefe((int)$erM->nachId($m)['brutto_cent'] === 17252, 'Abgelehnte Eingaben ändern nichts');
// Eingetippte Einzelbeträge fallen nie ohne Meldung weg: Sie müssen zur Summe der Zeilen passen
erwarteFehler(fn() => $erM->speichern($m, $kopf + ['netto' => '100,00', 'brutto' => '119,00', 'netto_7' => '50,00']), '100,00', 'Einzelsatz um eine zweite Zeile ergänzt: Meldung statt Verlust');
erwarteFehler(fn() => $erM->speichern($m, $gemischt + ['netto' => '999,00']), '150,00', 'Gemischte Rechnung oben mit Netto überschrieben: Meldung nennt auch die Zeilensumme');
erwarteFehler(fn() => $erM->speichern($m, $gemischt + ['brutto' => '172,53']), 'leeren', 'Brutto oben weicht um 3 Cent ab: Meldung mit Ausweg');
erwarteFehler(fn() => $erM->speichern($m, $kopf + ['netto_19' => '100,00', 'netto_7' => '0,00']), 'größer als 0 (7 %)', 'Meldung zum Nullbetrag nennt den Satz');
pruefe((int)$erM->nachId($m)['brutto_cent'] === 17252, 'Auch dabei bleibt die Rechnung unverändert');
$erM->speichern($m, $gemischt + ['netto' => '150,00', 'brutto' => '172,52']);
pruefe((int)$erM->nachId($m)['brutto_cent'] === 17250, 'Passende Einzelbeträge (2 Cent Toleranz) stören nicht');
// Altbestand und Rückkehr zum Einzelsatz
$erM->speichern($m, $kopf + ['netto_7' => '50,00', 'ust_satz' => '19']);
$rm = $erM->nachId($m);
pruefe($rm['steuer'] === null && (int)$rm['ust_satz'] === 7 && (int)$rm['netto_cent'] === 5000 && (int)$rm['brutto_cent'] === 5350, 'Nur eine Zeile gefüllt: ein Satz wie bisher');
$erM->speichern($m, $gemischt);
$erM->speichern($m, $kopf + ['netto' => '200,00', 'ust_satz' => '19', 'netto_19' => '', 'netto_7' => '']);
$rm = $erM->nachId($m);
pruefe($rm['steuer'] === null && Eingangsrechnungen::steuerzeilen($rm) === [[19, 20000, 3800]], 'Einzelfelder: steuer wieder leer, steuerzeilen() liefert eine Zeile');
// Die Spalte geht in die Datensicherung mit (der Datenexport liest ohnehin alle Spalten)
$erM->speichern($m, $gemischt);
$sm = new Datensicherung($pdo, $orgM);
$gesichert = $sm->sichern('Admin');
$erM->speichern($m, $kopf + ['netto' => '1,00']);
$sm->zurueckspielen($gesichert['datei'], 'Admin', $adminM);
Datensicherung::fortsetzen($orgM);
pruefe(Eingangsrechnungen::steuerzeilen($erM->nachId($m)) === [[19, 10000, 1900], [7, 5000, 350]], 'Zurückspielen stellt die Steuerzeilen wieder her');

// ---------- Bezahlen je Steuersatz ----------
pruefe(Eingangsrechnungen::aufteilen([[19, 10000, 1900], [7, 5000, 350]], 16905) === [[19, 11662], [7, 5243]], 'Aufteilen: Skonto anteilig, zusammen 169,05');
pruefe(Eingangsrechnungen::aufteilen([[7, 93, 7], [19, 252, 48]], 398) === [[7, 100], [19, 298]], 'Aufteilen: Rundungsrest auf die größte Zeile, Summe exakt');
pruefe(Eingangsrechnungen::aufteilen([[19, 1, 0], [7, 1, 0], [0, 1, 0]], 2) === [[7, 1], [0, 1]], 'Aufteilen: kein Anteil mit Betrag 0');
pruefe(Eingangsrechnungen::aufteilen([[19, 10000, 1900]], 11662) === [[19, 11662]], 'Aufteilen: ein Satz bekommt den ganzen Betrag');

$skontoM = ['datum' => '2026-11-12', 'skonto_prozent' => '2', 'skonto_tage' => '10'];
$zweiSaetze = $skontoM + ['netto_19' => '100,00', 'netto_7' => '50,00'];
/** Legt für eine neue Organisation einen Lieferanten an. @return array{0:int, 1:Eingangsrechnungen, 2:int} */
$neu = function (string $kuerzel, string $fibu, array $extra = []) use ($pdo): array {
    [$o] = testOrg($pdo, $kuerzel, $fibu, $extra);
    return [$o, new Eingangsrechnungen($pdo, $o), (new Lieferanten($pdo, $o))->anlegen(['firmenname' => 'Mischwaren GmbH'])];
};
$euerBuchungen = function (int $o) use ($pdo): array {
    $s = $pdo->prepare('SELECT id FROM kbs_euer_buchungen WHERE org_id = ? ORDER BY id');
    $s->execute([$o]);
    return array_map(fn($id) => (new Euer($pdo, $o))->buchung((int)$id), $s->fetchAll(PDO::FETCH_COLUMN));
};
$kurz = fn(array $b) => [(int)$b['ust_satz'], Geld::ausDb($b['brutto']), Geld::ausDb($b['ust'])];

// EÜR: je Satz eine Buchung
[$o, $erB, $l3] = $neu('er-bz', 'euer');
$eB = new Euer($pdo, $o);
$kontoB = (int)$eB->konten()[0]['id'];
$katB = (int)$eB->kategorien('ausgabe')[0]['id'];
$m = $erB->speichern(null, $zweiSaetze + ['kontakt_id' => $l3, 'rechnungsnummer' => 'B-1']);
pruefe($erB->bezahlen($m, '2026-11-20', $kontoB, $katB, true, true) === 16905, 'EÜR, zwei Sätze: gezahlt wird 172,50 abzüglich 2 % Skonto');
$bs = $euerBuchungen($o);
pruefe(array_map($kurz, $bs) === [[19, 11662, 1862], [7, 5243, 343]], 'EÜR, zwei Sätze: je Satz eine Buchung, zusammen centgenau der Zahlbetrag');
pruefe(str_ends_with($bs[0]['text'], 'B-1 ' . $erB->nachId($m)['firmenname'] . ' (19 %)') && str_ends_with($bs[1]['text'], ' (7 %)'), 'EÜR, zwei Sätze: der Buchungstext nennt den Satz');
pruefe((int)$erB->nachId($m)['euer_buchung_id'] === (int)$bs[0]['id'] && $bs[0]['kategorie_id'] === $bs[1]['kategorie_id'], 'EÜR: die erste Buchung ist verknüpft, beide mit derselben Kategorie');

// EÜR: 0-%-Zeile
$m = $erB->speichern(null, ['kontakt_id' => $l3, 'rechnungsnummer' => 'B-2', 'datum' => '2026-11-13', 'netto_19' => '100,00', 'netto_0' => '5,00']);
$erB->bezahlen($m, '2026-11-20', $kontoB, $katB, true, true);
pruefe(array_map($kurz, array_slice($euerBuchungen($o), 2)) === [[19, 11900, 1900], [0, 500, 0]], 'EÜR mit 0-%-Zeile: eigene Buchung ohne Vorsteuer');

// EÜR: langer Lieferantenname – der Satz fällt nicht der 255-Zeichen-Grenze zum Opfer; bei nur einem Satz kein Zusatz
[$o, $erB, $l3] = $neu('er-lang', 'euer');
$eB = new Euer($pdo, $o);
$pdo->prepare('UPDATE kbs_kontakte SET firmenname = ? WHERE id = ?')->execute([Tresor::werteZu($o, 'kbs_kontakte', ['firmenname' => str_repeat('Ü', 300)])['firmenname'], $l3]);
$m = $erB->speichern(null, $zweiSaetze + ['kontakt_id' => $l3, 'rechnungsnummer' => 'L-1']);
$erB->bezahlen($m, '2026-11-20', (int)$eB->konten()[0]['id'], (int)$eB->kategorien('ausgabe')[0]['id'], true, true);
$bs = $euerBuchungen($o);
pruefe(mb_strlen($bs[0]['text']) === 255 && str_ends_with($bs[0]['text'], 'Ü (19 %)') && str_ends_with($bs[1]['text'], 'Ü (7 %)'), 'EÜR, langer Name: gekürzt, der Satz bleibt stehen');
$m = $erB->speichern(null, ['kontakt_id' => $l3, 'rechnungsnummer' => 'L-2', 'datum' => '2026-11-13', 'netto' => '100,00', 'ust_satz' => '19']);
$erB->bezahlen($m, '2026-11-20', (int)$eB->konten()[0]['id'], (int)$eB->kategorien('ausgabe')[0]['id'], true, true);
pruefe(!str_contains($euerBuchungen($o)[2]['text'], '%'), 'EÜR, ein Satz: Buchungstext ohne Zusatz');

// EÜR: scheitert die zweite Buchung, bleibt auch die erste nicht stehen
[$o, $erB, $l3] = $neu('er-rb', 'euer');
$eB = new Euer($pdo, $o);
$m = $erB->speichern(null, $zweiSaetze + ['kontakt_id' => $l3, 'rechnungsnummer' => 'RB-1']);
$pdo->exec("UPDATE kbs_einkauf_eingangsrechnungen SET steuer = '[[19,10000,1900],[16,5000,800]]' WHERE id = " . $m);
erwarteFehler(fn() => $erB->bezahlen($m, '2026-11-20', (int)$eB->konten()[0]['id'], (int)$eB->kategorien('ausgabe')[0]['id'], true, true), 'Umsatzsteuersatz', 'EÜR: zweite Buchung scheitert');
$zaehler = $pdo->query("SELECT COUNT(*) FROM kbs_zaehler WHERE org_id = $o AND bereich = 'euer_beleg'");
pruefe($euerBuchungen($o) === [] && $erB->nachId($m)['status'] === 'erfasst' && (int)$zaehler->fetchColumn() === 0 && !$pdo->inTransaction(),
    'Alles oder nichts: keine Buchung, kein Belegzähler, Rechnung bleibt offen');

// Kleinunternehmer: eine Buchung ohne Vorsteuer
[$o, $erB, $l3] = $neu('er-ku', 'euer', ['kleinunternehmer' => 1]);
$eB = new Euer($pdo, $o);
$m = $erB->speichern(null, $zweiSaetze + ['kontakt_id' => $l3, 'rechnungsnummer' => 'KU-1']);
$erB->bezahlen($m, '2026-11-20', (int)$eB->konten()[0]['id'], (int)$eB->kategorien('ausgabe')[0]['id'], true, true);
pruefe(array_map($kurz, $euerBuchungen($o)) === [[0, 16905, 0]], 'Kleinunternehmer, EÜR: eine Buchung über den Gesamtbetrag ohne Vorsteuer');

// Doppik: eine Buchung, je Satz eine Aufwandszeile, eine Geldzeile
$doppik = function (string $kuerzel, array $werte, array $extra = []) use ($pdo, $neu): array {
    [$o, $erB, $l3] = $neu($kuerzel, 'doppik', $extra);
    $konten = ['aufwand' => $erB->zahlungsKonten()['aufwand'][0]['nummer'], 'geld' => Kontenrahmen::konto(Kontenrahmen::fuerOrgId($pdo, $o), 'bank')];
    $m = $erB->speichern(null, $werte + ['kontakt_id' => $l3, 'rechnungsnummer' => 'DP-1', 'datum' => date('Y-m-d')]);
    $erB->bezahlen($m, date('Y-m-d'), null, null, false, true, $konten);
    $zeilen = (new DpBuchungen($pdo, $o))->buchung((int)$erB->nachId($m)['dp_buchung_id'])['zeilen'];
    $anzahl = (int)$pdo->query("SELECT COUNT(*) FROM kbs_dp_buchungen WHERE org_id = $o")->fetchColumn();
    // Listen statt array_column nach Kontonummer: beide Aufwandszeilen haben dieselbe Nummer
    $soll = $haben = [];
    foreach ($zeilen as $z) {
        if ($z['soll'] > 0) {
            $soll[] = [$z['nummer'] === $konten['aufwand'], $z['ust_schluessel'], $z['soll']];
        } else {
            $haben[] = [$z['nummer'] === $konten['geld'], $z['haben']];
        }
    }
    return [$anzahl, $soll, $haben];
};
[$anzahl, $soll, $haben] = $doppik('er-dpm', ['netto_19' => '100,00', 'netto_7' => '50,00', 'skonto_prozent' => '2', 'skonto_tage' => '10']);
pruefe($anzahl === 1 && $soll === [[true, 'vst19', 9800], [false, 'vst19', 1862], [true, 'vst7', 4900], [false, 'vst7', 343]] && $haben === [[true, 16905]],
    'Doppik, zwei Sätze: eine Buchung mit Aufwand und Vorsteuer je Satz an eine Geldzeile');
[$anzahl, $soll, $haben] = $doppik('er-dp0', ['netto_19' => '100,00', 'netto_0' => '5,00']);
pruefe($anzahl === 1 && $soll === [[true, 'vst19', 10000], [false, 'vst19', 1900], [true, null, 500]] && $haben === [[true, 12400]], 'Doppik mit 0-%-Zeile: ohne Steuerschlüssel');
[$anzahl, $soll, $haben] = $doppik('er-dpku', ['netto_19' => '100,00', 'netto_7' => '50,00'], ['kleinunternehmer' => 1]);
pruefe($anzahl === 1 && $soll === [[true, null, 17250]] && $haben === [[true, 17250]], 'Kleinunternehmer, Doppik: eine Aufwandszeile ohne Vorsteuer');
