<?php
// Paket „Vereinsverwaltung“ und App „Mitglieder“: Mitglieder anlegen, prüfen, verschlüsseln, Kennzahlen, CSV;
// Paketpreis in Preisliste und Kosten, Buchen bei „Kunde werden“ und „Apps & Kosten“, Nachrüsten bestehender Organisationen
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$gesendet = [];
Mail::$abfangen = function (string $an, array $m, array $anhaenge) use (&$gesendet): void {
    $gesendet[] = ['an' => $an, 'm' => $m];
};

// ---------- App „Mitglieder“ ----------
[$org] = testOrg($pdo, 'verein');
$mg = new Mitglieder($pdo, $org);
$id1 = $mg->speichern(null, ['vorname' => 'Anna', 'nachname' => 'Zeller', 'geburtsdatum' => '05.03.1990', 'email' => 'anna@verein.test',
    'ort' => 'Rothenburg', 'art' => 'aktiv', 'eintritt' => '01.01.2020', 'beitrag' => '5,00', 'turnus' => 'monatlich', 'zahlart' => 'lastschrift',
    'iban' => 'DE03 7656 0060 0008 9406 49', 'mandat' => 'M-001']);
$id2 = $mg->speichern(null, ['vorname' => 'Bernd', 'nachname' => 'Adler', 'art' => 'ehren', 'beitrag' => '', 'turnus' => 'jaehrlich']);
$a = $mg->nachId($id1);
pruefe($a['nummer'] === '1' && $mg->nachId($id2)['nummer'] === '2', 'Mitgliedsnummer leer = nächste freie Zahl');
pruefe($a['iban'] === 'DE03765600600008940649' && $a['geburtsdatum'] === '05.03.1990' && $a['eintritt'] === '2020-01-01', 'IBAN ohne Leerzeichen, Daten normalisiert');
$roh = $pdo->query('SELECT nachname, iban, beitrag FROM kbs_mitglieder WHERE id = ' . (int)$id1)->fetch(PDO::FETCH_NUM);
// Mit vorangestelltem „#“ entschlüsselt TresorStatement nicht – so ist der gespeicherte Rohwert sichtbar
$rohWerte = $pdo->query("SELECT CONCAT('#', nachname), CONCAT('#', iban), CONCAT('#', beitrag) FROM kbs_mitglieder WHERE id = " . (int)$id1)->fetch(PDO::FETCH_NUM);
pruefe(array_filter($rohWerte, fn($w) => !str_starts_with((string)$w, '#' . Tresor::PRAEFIX)) === [] && $roh[0] === 'Zeller', 'Name, IBAN und Beitrag verschlüsselt gespeichert');
erwarteFehler(fn() => $mg->speichern(null, ['vorname' => 'Ohne']), 'Nachnamen', 'Nachname ist Pflicht');
erwarteFehler(fn() => $mg->speichern(null, ['nachname' => 'X', 'nummer' => '1']), 'schon vergeben', 'Mitgliedsnummer eindeutig');
erwarteFehler(fn() => $mg->speichern(null, ['nachname' => 'X', 'zahlart' => 'lastschrift']), 'IBAN und Mandatsreferenz', 'Lastschrift braucht IBAN und Mandat');
erwarteFehler(fn() => $mg->speichern(null, ['nachname' => 'X', 'eintritt' => '01.05.2024', 'austritt' => '01.01.2024']), 'vor dem Eintritt', 'Austritt nicht vor Eintritt');
erwarteFehler(fn() => $mg->speichern(null, ['nachname' => 'X', 'geburtsdatum' => '31.02.2000']), 'Datum', 'Ungültiges Datum abgelehnt');
erwarteFehler(fn() => $mg->speichern(null, ['nachname' => 'X', 'iban' => 'kaputt']), 'IBAN', 'Ungültige IBAN abgelehnt');

$mg->speichern($id2, ['vorname' => 'Bernd', 'nachname' => 'Adler', 'nummer' => '2', 'art' => 'ehren', 'austritt' => date('d.m.Y', strtotime('-1 day'))]);
pruefe(array_column($mg->liste(), 'id') === [$id1] && array_column($mg->liste('', 'ausgetreten'), 'id') === [$id2] && count($mg->liste('', '')) === 2,
    'Status-Filter: aktuelle, ausgetretene, alle');
pruefe(array_column($mg->liste('zell'), 'id') === [$id1] && $mg->liste('', '', 'passiv') === [], 'Suche und Filter nach Mitgliedsart');
$kz = $mg->kennzahlen();
pruefe($kz['anzahl'] === 1 && $kz['je_art']['aktiv'] === 1 && $kz['beitraege_jahr'] === 6000 && $kz['lastschrift'] === 1 && $kz['ausgetreten'] === 1,
    'Kennzahlen: 1 Mitglied, 60,00 € pro Jahr, 1 Lastschrift, 1 ausgetreten');
$csv = Mitglieder::csv($mg->liste('', ''));
pruefe(str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, 'Zeller;') && str_contains($csv, 'SEPA-Lastschrift') && str_contains($csv, '60,00'), 'CSV mit BOM, Zahlart und Jahresbeitrag');
[$fremd] = testOrg($pdo, 'verein2');
pruefe((new Mitglieder($pdo, $fremd))->nachId($id1) === null && (new Mitglieder($pdo, $fremd))->liste('', '') === [], 'Andere Organisation sieht keine Mitglieder');
pruefe(Apps::ausPfad('mitglieder/index.php') === 'mitglieder' && isset(Apps::SCHALTBAR['mitglieder']), 'Seiten der App Mitglieder sind schaltbar');
$mg->loeschen($id2);
pruefe($mg->nachId($id2) === null, 'Mitglied gelöscht');

// ---------- CSV-Import ----------
$vorlage = MitgliederImport::lesen("\xEF\xBB\xBF" . MitgliederImport::VORLAGE);
pruefe(count($vorlage['zeilen']) === 2 && in_array('iban', $vorlage['spalten'], true), 'Vorlage wird gelesen (2 Mitglieder, alle Spalten erkannt)');
$vg = MitgliederImport::pruefen($mg, $vorlage['zeilen']);
pruefe(array_column($vg, 'status') === ['ok', 'ok'] && $vg[0]['werte']['zahlart'] === 'lastschrift' && $vg[1]['werte']['art'] === 'jugend'
    && $vg[1]['werte']['turnus'] === 'monatlich' && $vg[1]['werte']['beitrag'] === 250, 'Vorlage: Zahlart, Mitgliedsart, Turnus und Beitrag erkannt');
// Excel-Datei in Windows-1252 mit Komma, Spalte „Name“ und freien Bezeichnungen
$excel = mb_convert_encoding("Nr,Name,Status,Mitglied seit,Beitrag,Zahlungsrhythmus,Zahlungsart\r\n"
    . "10,\"Müller, Jörg\",Ehrenmitglied,15.04.1999,0,jährlich,bar\r\n"
    . "11,Sabine Groß,Fördermitglied,2021-01-01,\"120,00 €\",Halbjahr,Überweisung\r\n"
    . "12,Peter Klein,Trainer,01.01.2020,10,monatlich,bar\r\n"
    . "10,Doppelt Eins,aktiv,,,,\r\n"
    . "1,Vorhanden Schon,aktiv,,,,\r\n"
    . ",Ohne Datum,aktiv,32.13.2020,,,\r\n", 'Windows-1252', 'UTF-8');
$gelesen = MitgliederImport::lesen($excel);
$gp = MitgliederImport::pruefen($mg, $gelesen['zeilen']);
pruefe(array_column($gp, 'status') === ['ok', 'ok', 'fehler', 'fehler', 'vorhanden', 'fehler'], 'Status je Zeile: ok, Fehler, schon vorhanden');
pruefe($gp[0]['werte']['nachname'] === 'Müller' && $gp[0]['werte']['vorname'] === 'Jörg' && $gp[0]['werte']['art'] === 'ehren' && $gp[0]['werte']['zahlart'] === 'bar'
    && $gp[1]['werte']['nachname'] === 'Groß' && $gp[1]['werte']['art'] === 'foerder' && $gp[1]['werte']['beitrag'] === 12000 && $gp[1]['werte']['turnus'] === 'halbjaehrlich',
    'Windows-1252, Komma, „Name“ geteilt, freie Bezeichnungen übersetzt');
pruefe(str_contains($gp[2]['grund'], 'Trainer') && str_contains($gp[3]['grund'], 'doppelt') && str_contains($gp[5]['grund'], 'Datum'), 'Fehlergründe: unbekannte Art, doppelte Nummer, ungültiges Datum');
erwarteFehler(fn() => MitgliederImport::lesen("Vorname;Ort\nAnna;X\n"), 'Nachname', 'Ohne Spalte Nachname abgelehnt');
$vorher = count($mg->liste('', ''));
pruefe(MitgliederImport::importieren($pdo, $mg, $gp) === 2 && count($mg->liste('', '')) === $vorher + 2, 'Nur geprüfte Zeilen werden angelegt');
$neu = MitgliederImport::importieren($pdo, $mg, $vg);
$nummern = array_column($mg->liste('', ''), 'nummer');
pruefe($neu === 2 && in_array('12', $nummern, true) && in_array('13', $nummern, true), 'Ohne Mitgliedsnummer: nächste freie Zahlen');
// Der eigene Export lässt sich wieder einlesen – alle schon vorhanden
$zurueck = MitgliederImport::pruefen($mg, MitgliederImport::lesen(Mitglieder::csv($mg->liste('', '')))['zeilen']);
pruefe(array_unique(array_column($zurueck, 'status')) === ['vorhanden'], 'Eigener CSV-Export wird erkannt, nichts doppelt angelegt');

// ---------- Paket „Vereinsverwaltung“: Preise und Kosten ----------
Apps::preiseSpeichern($pdo, ['paket_finanzen' => '20,00', 'paket_vertrieb' => '15,00', 'paket_arbeit' => '15,00', 'paket_verein' => '39,00', 'archiv' => '5,00', 'mitglieder' => '15,00']);
$preise = Apps::preise($pdo);
pruefe($preise['paket_verein'] === 3900 && !isset($preise['mitglieder']), 'Paketpreis in der Preisliste, Mitglieder ohne eigenen Preis');
pruefe(!Apps::an(['apps_aus' => '', 'paket' => 'finanzen,vertrieb,arbeit'], 'mitglieder') && Apps::an(['apps_aus' => 'mitglieder', 'paket' => 'verein'], 'mitglieder'),
    'Mitglieder genau dann freigeschaltet, wenn die Vereinsverwaltung gebucht ist');
pruefe(Apps::appsDerPakete(['verein']) === ['fibu', 'rechnungen', 'kontakte', 'projekte', 'personal', 'mitglieder'] && Apps::pakete('verein,crm,arbeit') === ['verein'],
    'Paket mit genau seinen Apps, weitere Pakete fallen weg');
pruefe(Apps::paketOhne('verein') === ['lieferanten', 'anfragen', 'ausschreibungen', 'bestellungen', 'eingangsrechnungen', 'vertraege', 'ausgaben', 'crm', 'marketing', 'agil', 'fahrtenbuch', 'vertriebscontrolling'] && Apps::paketOhne(null) === [], 'Mit dem Paket nicht buchbar: Apps anderer Pakete');
$k = Apps::kosten($preise, ['verein', 'vertrieb']);
pruefe($k['netto'] === 3900 && $k['pakete'] === ['verein'] && count($k['apps']) === 1 && str_starts_with($k['apps'][0][1], 'Paket Vereinsverwaltung (Mitglieder, FIBU'),
    'Nur der Paketpreis (39,00 €), keine weiteren Pakete');
$k2 = Apps::kosten($preise, ['verein'], ['archiv']);
pruefe($k2['netto'] === 4400 && count($k2['apps']) === 2, 'Archiv zusätzlich zum Paketpreis');
pruefe(Apps::an(['apps_aus' => 'crm', 'testzeitraum' => 0, 'paket' => 'verein'], 'webagent'), 'KI-Assistent immer an');
pruefe(str_contains(Apps::kostenAngaben($k)[0][1], 'Paket Vereinsverwaltung'), 'Mail-Angaben nennen das Paket');

// ---------- Registrierung: Testzeitraum mit Paket ----------
[$org4] = testOrg($pdo, 'verein4');
Apps::testStarten($pdo, $org4);
pruefe(!in_array('mitglieder', Apps::freigeschaltet($orgs->nachId($org4)), true), 'Testzeitraum ohne Paket: keine Mitglieder');
Apps::testStarten($pdo, $org4, ['verein']);
$o4 = $orgs->nachId($org4);
$testKosten = Apps::kostenFuerOrg($preise, $o4) + ['test' => true];
pruefe(Apps::imTestmodus($o4) && in_array('mitglieder', Apps::freigeschaltet($o4), true)
    && str_contains(Apps::kostenAngaben($testKosten)[0][1], 'Paket Vereinsverwaltung'), 'Testzeitraum mit Paket: Mitglieder frei, Mails nennen das Paket');
pruefe(Apps::freigeschaltet($o4) === ['fibu', 'rechnungen', 'kontakte', 'projekte', 'personal', 'mitglieder'], 'Testzeitraum mit Paket Vereinsverwaltung: nur die Apps des Pakets');
pruefe(Apps::testUmfang('verein') === 'die Apps des Pakets Vereinsverwaltung' && Apps::testUmfang(null) === 'alle Apps' && Apps::testUmfang('finanzen') === 'alle Apps'
    && str_contains(Apps::kostenAngaben($testKosten)[0][1], 'die Apps des Pakets Vereinsverwaltung'), 'Texte zum Testumfang');

// ---------- Kunde werden mit Paket ----------
[$org3] = testOrg($pdo, 'verein3');
Apps::testStarten($pdo, $org3, ['verein']);
$gesendet = [];
$kosten = KundeWerden::abschliessen($pdo, $org3, ['verein'], [], 'monatlich');
$o3 = $orgs->nachId($org3);
pruefe($o3['paket'] === 'verein' && Apps::freigeschaltet($o3) === ['fibu', 'rechnungen', 'kontakte', 'projekte', 'personal', 'mitglieder'] && $kosten['netto'] === 3900,
    'Kunde werden: Paket gebucht, seine Apps freigeschaltet, 39,00 € netto');

// ---------- Apps & Kosten: Paket wechseln und Archiv dazubuchen ----------
$admin3 = KundeWerden::admin($pdo, $org3);
erwarteFehler(fn() => KundeWerden::appsAendern($pdo, $org3, ['verein'], [], 'monatlich', $admin3), 'unverändert', 'Paket unverändert wird abgelehnt');
$gesendet = [];
$erg = KundeWerden::appsAendern($pdo, $org3, ['verein'], ['archiv'], 'monatlich', $admin3);
pruefe($erg['nachher']['netto'] === 4400 && Apps::an($orgs->nachId($org3), 'archiv') && str_contains(MailVorlage::text($gesendet[0]['m']), 'Neu: ab sofort: Archiv (Zusatz)'),
    'Archiv zur Vereinsverwaltung dazugebucht (sofort)');
// Wechsel von der Vereinsverwaltung: als Ganzes zum nächsten 1. vorgemerkt (PaketWechsel)
$ab = AbrechnungPlan::naechsterErster(date('Y-m-d'));
$abText = Kuendigung::datumText($ab);
$gesendet = [];
$erg = KundeWerden::appsAendern($pdo, $org3, ['finanzen', 'vertrieb'], [], 'monatlich', $admin3);
$o3 = $orgs->nachId($org3);
pruefe($o3['paket'] === 'verein' && $o3['paket_neu'] === 'finanzen,vertrieb' && $o3['pakete_ab'] === $ab && $erg['nachher']['netto'] === 3500 && Apps::an($o3, 'mitglieder')
    && !Apps::an(PaketWechsel::stand($o3, $ab), 'mitglieder') && Apps::an(PaketWechsel::stand($o3, $ab), 'crm'), 'Wechsel zu Finanzen und Vertrieb zum nächsten 1. vorgemerkt');
$angaben = array_column($gesendet[0]['m']['angaben'], 1, 0);
pruefe(str_contains($angaben['Abbestellt zum ' . $abText] ?? '', 'Paket Vereinsverwaltung') && str_contains($angaben['Neu zum ' . $abText] ?? '', 'Paket Vertrieb'), 'Mail nennt abbestelltes und neues Paket mit Datum');
KundeWerden::appsAendern($pdo, $org3, ['verein'], [], 'monatlich', $admin3);
$o3 = $orgs->nachId($org3);
pruefe($o3['paket'] === 'verein' && $o3['paket_neu'] === 'verein' && Apps::an($o3, 'archiv') && !Apps::an(PaketWechsel::stand($o3, $ab), 'crm') && !Apps::an(PaketWechsel::stand($o3, $ab), 'archiv'),
    'Vereinsverwaltung wieder gewählt: Wechsel verworfen, Archiv zum nächsten 1. abbestellt');

// ---------- Nachrüsten: Mitglieder nicht geschenkt, Umstellung auf Pakete ----------
$pdo->exec('ALTER TABLE kbs_organisationen DROP COLUMN paket');
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = 'crm,rechnungen,fibu,archiv,lieferanten,anfragen,ausschreibungen,bestellungen,eingangsrechnungen,vertraege,ausgaben', testzeitraum = 0 WHERE id = ?")->execute([$fremd]);
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = '', testzeitraum = 0 WHERE id = ?")->execute([$org]);
Db::nachruesten($pdo);
pruefe($orgs->nachId($fremd)['paket'] === 'vertrieb,arbeit' && $orgs->nachId($fremd)['apps_aus'] === 'fibu,archiv,rechnungen,lieferanten,anfragen,ausschreibungen,bestellungen,eingangsrechnungen,vertraege,ausgaben,mitglieder,finanzcontrolling,vertriebscontrolling,projektcontrolling,wissen'
    && $orgs->nachId($org)['paket'] === 'finanzen,vertrieb,arbeit' && $orgs->nachId($org)['apps_aus'] === 'mitglieder,finanzcontrolling,vertriebscontrolling,projektcontrolling,wissen',
    'Nachrüsten: Spalte paket angelegt, Mitglieder abgeschaltet, Pakete aus den bisherigen Apps');
pruefe((int)$pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'paket'")->fetchColumn() === 60,
    'Spalte paket für mehrere Pakete verbreitert');
Db::nachruesten($pdo);
pruefe($orgs->nachId($fremd)['paket'] === 'vertrieb,arbeit' && $orgs->nachId($fremd)['apps_aus'] === 'fibu,archiv,rechnungen,lieferanten,anfragen,ausschreibungen,bestellungen,eingangsrechnungen,vertraege,ausgaben,mitglieder,finanzcontrolling,vertriebscontrolling,projektcontrolling,wissen', 'Zweites Nachrüsten ändert nichts');
Mail::$abfangen = null;

// ---------- Standardbeiträge je Mitgliedsart (Einstellungen → Mitgliedsbeiträge) ----------
[$orgB] = testOrg($pdo, 'verein-beitraege');
$mb = new Mitglieder($pdo, $orgB);
pruefe($mb->standardBeitraege() === [], 'Ohne Einstellung keine Standardbeiträge');
$mb->standardBeitraegeSpeichern(['aktiv' => '5,00', 'jugend' => '30', 'ehren' => '0', 'passiv' => ''],
    ['aktiv' => 'monatlich', 'jugend' => 'jaehrlich', 'ehren' => 'jaehrlich', 'passiv' => 'halbjaehrlich']);
$std = $mb->standardBeitraege();
pruefe(array_keys($std) === ['aktiv', 'jugend', 'ehren'] && $std['aktiv'] === ['beitrag' => 500, 'turnus' => 'monatlich'] && $std['jugend']['beitrag'] === 3000
    && $std['ehren']['beitrag'] === 0, 'Standardbeiträge gespeichert, leeres Feld = kein Standard, 0 erlaubt');
erwarteFehler(fn() => $mb->standardBeitraegeSpeichern(['aktiv' => 'viel'], []), 'Aktives Mitglied', 'Ungültiger Betrag mit Mitgliedsart abgelehnt');
erwarteFehler(fn() => $mb->standardBeitraegeSpeichern(['aktiv' => '-5'], []), 'zwischen 0', 'Negativer Beitrag abgelehnt');
erwarteFehler(fn() => $mb->standardBeitraegeSpeichern(['aktiv' => '5'], ['aktiv' => 'woechentlich']), 'Turnus', 'Unbekannter Turnus abgelehnt');
pruefe($mb->standardBeitraege()['aktiv']['beitrag'] === 500, 'Nach Fehler bleiben die alten Standardbeiträge');
$neuId = $mb->speichern(null, ['nachname' => 'Neu', 'art' => 'aktiv', 'beitrag' => '', 'turnus' => 'jaehrlich']);
$neuM = $mb->nachId($neuId);
pruefe((int)$neuM['beitrag'] === 500 && $neuM['turnus'] === 'monatlich', 'Neues Mitglied ohne Beitrag bekommt Standardbeitrag und Turnus der Art');
$eigenId = $mb->speichern(null, ['nachname' => 'Ermäßigt', 'art' => 'aktiv', 'beitrag' => '2,50', 'turnus' => 'monatlich']);
pruefe((int)$mb->nachId($eigenId)['beitrag'] === 250, 'Eigener Beitrag geht vor dem Standard');
$passivId = $mb->speichern(null, ['nachname' => 'Passiv', 'art' => 'passiv', 'beitrag' => '']);
pruefe((int)$mb->nachId($passivId)['beitrag'] === 0, 'Art ohne Standard: Beitrag bleibt 0');
$mb->speichern($neuId, ['nachname' => 'Neu', 'nummer' => $neuM['nummer'], 'art' => 'aktiv', 'beitrag' => '', 'turnus' => 'jaehrlich']);
pruefe((int)$mb->nachId($neuId)['beitrag'] === 0, 'Beim Bearbeiten wird kein Standard eingesetzt');
$imp = MitgliederImport::pruefen($mb, MitgliederImport::lesen("Nachname;Mitgliedsart;Beitrag\nJung;Jugendmitglied;\nVoll;aktiv;7,00\n")['zeilen']);
pruefe($imp[0]['werte']['beitrag'] === 3000 && $imp[0]['werte']['turnus'] === 'jaehrlich' && $imp[1]['werte']['beitrag'] === 700,
    'CSV-Import: leerer Beitrag = Standard der Art, angegebener Beitrag bleibt');
pruefe($std !== [] && (new Mitglieder($pdo, $org))->standardBeitraege() === [], 'Standardbeiträge gelten nur für die eigene Organisation');
