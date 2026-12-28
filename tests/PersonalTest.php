<?php
// App „Personal“: Feiertage und Arbeitstage, Mitarbeiterstamm, Urlaubskonto, Antrag und Freigabe mit Mails,
// Lohnbuchung in EÜR und Doppik (SKR03/SKR04) mit Storno, Dokumente, Fristen, Mandantentrennung
$pdo = Db::get();

// ---------- App und Paket ----------
pruefe(isset(Apps::SCHALTBAR['personal']) && Apps::ausPfad('personal/lohn.php') === 'personal' && in_array('personal', Apps::PAKETE['komplett'][2], true), 'Personal gehört zum Paket Arbeit');
pruefe(in_array('personal', Apps::PAKETE['verein'][2], true) && Apps::an(['apps_aus' => 'personal', 'testzeitraum' => 0, 'paket' => 'verein'], 'personal'),
    'Im Paket Vereinsverwaltung enthalten (auch wenn früher abgeschaltet)');
pruefe(!array_key_exists('personal', Apps::preise($pdo)), 'Personal hat keinen Einzelpreis mehr');

// ---------- Feiertage und Arbeitstage ----------
pruefe(Personal::ostersonntag(2026)->format('Y-m-d') === '2026-04-05' && Personal::ostersonntag(2027)->format('Y-m-d') === '2027-03-28', 'Ostersonntag 2026 und 2027');
$by = Personal::feiertage(2026, 'BY');
$be = Personal::feiertage(2026, 'BE');
pruefe(isset($by['2026-01-06'], $by['2026-06-04'], $by['2026-11-01'], $by['2026-04-03'], $by['2026-05-14']) && !isset($by['2026-10-31']) && count($by) === 13,
    'Bayern 2026: 13 Feiertage mit Hl. Drei Könige, Fronleichnam, Mariä Himmelfahrt, Allerheiligen');
pruefe(isset($be['2026-03-08']) && !isset($be['2026-01-06']) && count($be) === 10, 'Berlin 2026: Frauentag, 10 Feiertage');
pruefe(isset(Personal::feiertage(2026, 'SN')['2026-11-18']) && isset(Personal::feiertage(2026, 'NI')['2026-10-31']), 'Sachsen: Buß- und Bettag 18.11.2026; Niedersachsen: Reformationstag');
$mf = [1, 2, 3, 4, 5];
pruefe(Personal::arbeitstage('2026-03-30', '2026-04-10', $mf, 'BY') === 8.0, 'Osterferien: 10 Werktage minus Karfreitag und Ostermontag = 8');
pruefe(Personal::arbeitstage('2026-06-01', '2026-06-05', $mf, 'BY') === 4.0 && Personal::arbeitstage('2026-06-01', '2026-06-05', $mf, 'BE') === 5.0, 'Fronleichnam nur in Bayern frei');
pruefe(Personal::arbeitstage('2026-06-01', '2026-06-03', $mf, 'BE', true, true) === 2.0 && Personal::arbeitstage('2026-06-01', '2026-06-01', $mf, 'BE', true) === 0.5,
    'Halbe Tage am Anfang und Ende');
pruefe(Personal::arbeitstage('2026-06-01', '2026-06-07', [1, 3], 'BE') === 2.0, 'Teilzeit Mo und Mi: zwei Arbeitstage je Woche');

// ---------- Mitarbeiterstamm ----------
[$org, $adminId] = testOrg($pdo, 'pers-euer', 'euer');
$p = new Personal($pdo, $org);
pruefe($p->einstellungen()['bundesland'] === 'BY' && $p->einstellungen()['urlaubstage'] === 30, 'Standard: Bayern, 30 Urlaubstage');
$p->einstellungenSpeichern(['bundesland' => 'BE', 'urlaubstage' => '28', 'frist_tage' => '45']);
pruefe($p->einstellungen()['bundesland'] === 'BE' && $p->einstellungen()['frist_tage'] === 45, 'Einstellungen gespeichert');
erwarteFehler(fn() => $p->einstellungenSpeichern(['bundesland' => 'XX', 'urlaubstage' => '28', 'frist_tage' => '45']), 'Bundesland', 'Unbekanntes Bundesland abgelehnt');
$stamm = ['vorname' => 'Mia', 'nachname' => 'Müller', 'email' => 'mia@pers.test', 'eintritt' => '2026-04-01', 'urlaubstage' => '30', 'wochenstunden' => '40',
    'arbeitstage' => ['1', '2', '3', '4', '5'], 'gehalt' => '3.500,00', 'iban' => 'DE89 3704 0044 0532 0130 00', 'geburtsdatum' => '1990-12-10', 'probezeit_bis' => '2026-09-30'];
$mia = $p->mitarbeiterSpeichern(null, $stamm);
$m = $p->mitarbeiter($mia);
pruefe($m['personalnummer'] === '1' && Personal::gehalt($m) === 350000 && $m['iban'] === 'DE89370400440532013000' && $m['arbeitstage'] === '1,2,3,4,5', 'Mitarbeiterin angelegt: Nr. 1, Gehalt, IBAN');
$roh = $pdo->query("SELECT CONCAT('#', nachname), CONCAT('#', gehalt) FROM kbs_mitarbeiter WHERE id = $mia")->fetch(PDO::FETCH_NUM);
pruefe(!str_contains($roh[0], 'Müller') && !str_contains($roh[1], '350000'), 'Name und Gehalt verschlüsselt gespeichert');
erwarteFehler(fn() => $p->mitarbeiterSpeichern(null, array_merge($stamm, ['nachname' => ''])), 'Nachname', 'Nachname ist Pflicht');
erwarteFehler(fn() => $p->mitarbeiterSpeichern(null, ['iban' => 'DE00 1234'] + $stamm), 'IBAN', 'Ungültige IBAN abgelehnt');
erwarteFehler(fn() => $p->mitarbeiterSpeichern(null, ['arbeitstage' => []] + $stamm), 'Arbeitstag', 'Ohne Arbeitstage abgelehnt');
erwarteFehler(fn() => $p->mitarbeiterSpeichern(null, ['vertragsart' => 'befristet'] + $stamm), 'Befristet bis', 'Befristung braucht ein Enddatum');
erwarteFehler(fn() => $p->mitarbeiterSpeichern(null, ['austritt' => '2026-01-01'] + $stamm), 'vor dem Eintritt', 'Austritt vor Eintritt abgelehnt');
erwarteFehler(fn() => $p->mitarbeiterSpeichern(null, ['personalnummer' => '1'] + $stamm), 'schon vergeben', 'Doppelte Personalnummer abgelehnt');
$teil = $p->mitarbeiterSpeichern(null, ['vorname' => 'Tom', 'nachname' => 'Teilzeit', 'email' => '', 'eintritt' => '2020-01-15', 'urlaubstage' => '12',
    'wochenstunden' => '16', 'arbeitstage' => ['1', '3'], 'gehalt' => '', 'iban' => '', 'geburtsdatum' => '', 'probezeit_bis' => '']);
pruefe($p->mitarbeiter($teil)['personalnummer'] === '2' && count($p->mitarbeiterListe()) === 2, 'Zweiter Mitarbeiter: Nr. 2');

// ---------- Urlaubskonto ----------
pruefe(Personal::anspruch($m, 2026) === 23.0 && Personal::anspruch($m, 2027) === 30.0, 'Eintritt 1.4.: 9/12 von 30 = 22,5 → 23 Tage, Folgejahr 30');
pruefe(Personal::anspruch(['eintritt' => '2026-04-15', 'austritt' => null, 'urlaubstage' => 30], 2026) === 20.0, 'Eintritt 15.4.: 8 volle Monate = 20 Tage');

// ---------- Antrag und Freigabe ----------
$benutzer = new Benutzer($pdo, $org);
$orgZeile = (new Organisationen($pdo))->nachId($org);
$miaB = $benutzer->einladen(['name' => 'Mia Müller', 'email' => 'mia@pers.test', 'benutzername' => 'mia'], 'mitglied', $orgZeile, 'u', fn() => null);
$p->mitarbeiterSpeichern($mia, ['benutzer_id' => $miaB] + $stamm);
pruefe((int)$p->mitarbeiterVonBenutzer($miaB)['id'] === $mia, 'Mitarbeiterin mit Benutzer verknüpft');
erwarteFehler(fn() => $p->mitarbeiterSpeichern($teil, ['vorname' => 'Tom', 'nachname' => 'Teilzeit', 'eintritt' => '2020-01-15', 'urlaubstage' => '12',
    'arbeitstage' => ['1'], 'wochenstunden' => '8', 'benutzer_id' => $miaB]), 'schon mit', 'Ein Benutzer gehört zu höchstens einem Mitarbeiter');
$gesendet = [];
Mail::$abfangen = function ($an, $mail) use (&$gesendet) { $gesendet[] = ['an' => $an, 'm' => $mail]; };
$antrag = $p->beantragen(['mitarbeiter_id' => $mia, 'art' => 'urlaub', 'von' => '2026-08-03', 'bis' => '2026-08-14', 'bemerkung' => 'Sommerurlaub'], $miaB);
$a = $p->abwesenheit($antrag);
pruefe($a['status'] === 'beantragt' && (float)$a['tage'] === 10.0 && $a['bemerkung'] === 'Sommerurlaub', 'Antrag: 10 Arbeitstage, beantragt');
pruefe(count($gesendet) === 1 && str_contains($gesendet[0]['m']['betreff'], 'Antrag auf Urlaub: Mia Müller') && !empty($gesendet[0]['m']['stil']),
    'Mail an den Administrator im Stil der Organisation');
$konto = $p->urlaubskonto($p->mitarbeiter($mia), 2026);
pruefe($konto['beantragt'] === 10.0 && $konto['genehmigt'] === 0.0 && $konto['verfuegbar'] === 13.0, 'Urlaubskonto: 10 beantragt, 13 verfügbar');
erwarteFehler(fn() => $p->beantragen(['mitarbeiter_id' => $mia, 'art' => 'urlaub', 'von' => '2026-08-10', 'bis' => '2026-08-11'], $miaB), 'schon eine', 'Überschneidung abgelehnt');
erwarteFehler(fn() => $p->beantragen(['mitarbeiter_id' => $mia, 'art' => 'urlaub', 'von' => '2026-10-01', 'bis' => '2026-10-31'], $miaB), 'nur noch 13 Tage', 'Mehr als verfügbar abgelehnt');
erwarteFehler(fn() => $p->beantragen(['mitarbeiter_id' => $mia, 'art' => 'krank', 'von' => '2026-09-01', 'bis' => '2026-09-01'], $miaB), 'Art', 'Krankheit kann nicht beantragt werden');
erwarteFehler(fn() => $p->beantragen(['mitarbeiter_id' => $mia, 'art' => 'urlaub', 'von' => '2026-09-05', 'bis' => '2026-09-06'], $miaB), 'kein Arbeitstag', 'Nur Wochenende abgelehnt');
erwarteFehler(fn() => $p->beantragen(['mitarbeiter_id' => $mia, 'art' => 'urlaub', 'von' => '2026-03-02', 'bis' => '2026-03-03'], $miaB), 'außerhalb', 'Vor dem Eintritt abgelehnt');
$gesendet = [];
$p->entscheiden($antrag, true, '', $adminId);
pruefe($p->abwesenheit($antrag)['status'] === 'genehmigt' && count($gesendet) === 1 && $gesendet[0]['an'] === 'mia@pers.test'
    && str_contains($gesendet[0]['m']['betreff'], 'genehmigt'), 'Genehmigt, Mail an die Mitarbeiterin');
erwarteFehler(fn() => $p->entscheiden($antrag, false, 'nein', $adminId), 'schon entschieden', 'Doppelte Entscheidung abgelehnt');
pruefe($p->urlaubskonto($p->mitarbeiter($mia), 2026)['rest'] === 13.0, 'Nach Genehmigung: Rest 13 Tage');
$zweiter = $p->beantragen(['mitarbeiter_id' => $mia, 'art' => 'urlaub', 'von' => '2026-12-21', 'bis' => '2026-12-23', 'halb_ende' => '1'], $miaB);
pruefe((float)$p->abwesenheit($zweiter)['tage'] === 2.5, 'Antrag mit halbem letzten Tag: 2,5 Tage');
erwarteFehler(fn() => $p->entscheiden($zweiter, false, '', $adminId), 'Grund', 'Ablehnung braucht einen Grund');
$gesendet = [];
$p->entscheiden($zweiter, false, 'Betriebsferien sind schon belegt.', $adminId);
pruefe($p->abwesenheit($zweiter)['status'] === 'abgelehnt' && str_contains($gesendet[0]['m']['betreff'], 'abgelehnt')
    && in_array(['Antwort', 'Betriebsferien sind schon belegt.'], $gesendet[0]['m']['angaben'], true), 'Abgelehnt, Mail nennt den Grund');
// Stornieren vergleicht mit dem heutigen Tag: daher ein Montag im Juli des Folgejahres (keine Feiertage) statt eines festen Datums
$montag = new DateTimeImmutable('first monday of july ' . ((int)date('Y') + 1));
$dritter = $p->beantragen(['mitarbeiter_id' => $mia, 'art' => 'urlaub', 'von' => $montag->format('Y-m-d'), 'bis' => $montag->modify('+2 days')->format('Y-m-d')], $miaB);
erwarteFehler(fn() => $p->stornieren($dritter, false, $teil), 'Nur eigene', 'Fremde Abwesenheit nicht stornierbar');
$p->stornieren($dritter, false, $mia);
pruefe($p->abwesenheit($dritter)['status'] === 'storniert', 'Eigener Antrag storniert');
erwarteFehler(fn() => $p->stornieren($antrag, false, $mia), 'noch nicht begonnene', 'Begonnener Urlaub (August 2026) nicht selbst stornierbar');
$krank = $p->eintragen(['mitarbeiter_id' => $teil, 'art' => 'krank', 'von' => '2026-06-01', 'bis' => '2026-06-05'], $adminId);
pruefe($p->abwesenheit($krank)['status'] === 'genehmigt' && (float)$p->abwesenheit($krank)['tage'] === 2.0, 'Admin trägt Krankheit ein (Mo + Mi = 2 Tage)');
$raster = $p->monat(2026, 8);
$zeileMia = array_values(array_filter($raster['zeilen'], fn($z) => (int)$z['mitarbeiter']['id'] === $mia))[0];
pruefe(count($raster['tage']) === 31 && isset($zeileMia['tage'][3], $zeileMia['tage'][14]) && !isset($zeileMia['tage'][17]), 'Monatsraster August: Urlaub 3.–14.');
pruefe(count($p->monat(2026, 8, $mia)['zeilen']) === 1 && count($p->abwesendAm('2026-08-05')) === 1, 'Raster eines Mitarbeiters, abwesend am 5.8.');
Mail::$abfangen = null;

// ---------- Lohn: EÜR ----------
$vorschlag = $p->vorschlag('2026-04');
pruefe(count($vorschlag) === 2 && $vorschlag[0]['lohn'] === null && in_array(350000, array_column($vorschlag, 'brutto'), true), 'Vorschlag April: Gehalt aus dem Stamm');
$lohnId = $p->lohnSpeichern('2026-04', $mia, ['brutto' => '3.500,00', 'lohnsteuer' => '450,00', 'sv_an' => '700,00', 'sv_ag' => '720,00'], $adminId);
$l = $p->lohnliste('2026-04', $mia)[0];
$euer = new Euer($pdo, $org);
$eb = $euer->buchung((int)$l['buchungen']);
pruefe($l['netto'] === 235000 && $l['buchung_art'] === 'euer' && Geld::ausDb($eb['brutto']) === 422000 && $eb['datum'] === '2026-04-30'
    && $euer->kategorie((int)$eb['kategorie_id'])['name'] === 'Personalkosten', 'EÜR: Ausgabe Personalkosten 4.220 € (Brutto + SV-AG) zum Monatsletzten');
$rohLohn = (string)$pdo->query("SELECT CONCAT('#', brutto) FROM kbs_lohnlaeufe WHERE id = $lohnId")->fetchColumn();
pruefe(!str_contains($rohLohn, '350000'), 'Lohnbeträge verschlüsselt');
erwarteFehler(fn() => $p->lohnSpeichern('2026-04', $mia, ['brutto' => '100', 'lohnsteuer' => '80', 'sv_an' => '30', 'sv_ag' => '0']), 'höher als das Brutto', 'Negatives Netto abgelehnt');
pruefe($p->vorschlag('2026-05')[array_search($mia, array_map(fn($v) => (int)$v['mitarbeiter']['id'], $p->vorschlag('2026-05')), true)]['lohnsteuer'] === 45000,
    'Vorschlag Mai: Werte aus dem Vormonat');
$p->lohnSpeichern('2026-04', $mia, ['brutto' => '3.500,00', 'lohnsteuer' => '450,00', 'sv_an' => '700,00', 'sv_ag' => '720,00'], $adminId);
pruefe($p->lohnliste('2026-04', $mia)[0]['buchungen'] === $l['buchungen'], 'Unveränderte Werte: Buchung bleibt');
$p->lohnSpeichern('2026-04', $mia, ['brutto' => '3.600,00', 'lohnsteuer' => '470,00', 'sv_an' => '720,00', 'sv_ag' => '740,00'], $adminId);
$l2 = $p->lohnliste('2026-04', $mia)[0];
pruefe($euer->buchung((int)$l['buchungen'])['storniert'] && $l2['buchungen'] !== $l['buchungen'] && Geld::ausDb($euer->buchung((int)$l2['buchungen'])['brutto']) === 434000,
    'Geänderte Werte: alte Buchung storniert, neu gebucht');
erwarteFehler(fn() => $p->mitarbeiterLoeschen($mia), 'Lohnwerte', 'Mitarbeiter mit Lohnwerten nicht löschbar');
$p->lohnLoeschen((int)$l2['id']);
pruefe($euer->buchung((int)$l2['buchungen'])['storniert'] && $p->lohnliste('2026-04') === [], 'Lohnwerte gelöscht, Buchung storniert');
$n = $p->lohnlaufSpeichern('2026-05', [$mia => ['brutto' => '3500', 'lohnsteuer' => '450', 'sv_an' => '700', 'sv_ag' => '720'], $teil => ['brutto' => '0']], $adminId);
$s = Personal::lohnSummen($p->lohnliste('2026-05'));
pruefe($n === 2 && $s['brutto'] === 350000 && $s['kosten'] === 422000 && $p->lohnliste('2026-05', $teil)[0]['buchungen'] === '', 'Lohnlauf Mai: zwei Zeilen, Brutto 0 wird nicht gebucht');

// ---------- Lohn: Doppik SKR03 und SKR04 ----------
$nach = fn(array $zeilen) => array_map(fn($x) => $x['nummer'] . ':' . (int)$x['soll'] . '/' . (int)$x['haben'], $zeilen);
foreach (['skr03' => ['4120:350000/0', '4130:72000/0', '1741:0/45000', '1742:0/142000', '1740:0/235000'],
          'skr04' => ['6020:350000/0', '6110:72000/0', '3730:0/45000', '3740:0/142000', '3720:0/235000']] as $rahmen => $erwartet) {
    [$orgD] = testOrg($pdo, 'pers-' . $rahmen, null);
    Fibu::einrichten($pdo, $orgD, 'doppik', $rahmen);
    $pd = new Personal($pdo, $orgD);
    $ma = $pd->mitarbeiterSpeichern(null, ['iban' => '', 'benutzer_id' => 0] + $stamm);
    $ld = $pd->lohnlauf($pd->lohnSpeichern('2027-01', $ma, ['brutto' => '3.500,00', 'lohnsteuer' => '450,00', 'sv_an' => '700,00', 'sv_ag' => '720,00']));
    $buchung = (new DpBuchungen($pdo, $orgD))->buchung((int)$ld['buchungen']);
    $ist = $nach($buchung['zeilen']);
    sort($ist);
    sort($erwartet);
    pruefe($ld['buchung_art'] === 'doppik' && $ist === $erwartet && $buchung['datum'] === '2027-01-31', "Doppik $rahmen: Gehälter + soziale Aufwendungen an Lohnsteuer, SV und Netto");
}

// Ohne FIBU: gespeichert, nicht gebucht
[$orgOhne] = testOrg($pdo, 'pers-ohne', null);
$po = new Personal($pdo, $orgOhne);
$mo = $po->mitarbeiterSpeichern(null, ['iban' => '', 'benutzer_id' => 0] + $stamm);
$lo = $po->lohnlauf($po->lohnSpeichern('2026-06', $mo, ['brutto' => '1000']));
pruefe($lo['buchungen'] === '' && $lo['buchung_art'] === null, 'Ohne FIBU: keine Buchung');

// ---------- Dokumente ----------
$tmp = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($tmp, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
$dok = PersonalDokument::hochladen($pdo, $org, $mia, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'size' => filesize($tmp)],
    ['titel' => 'Arbeitsvertrag', 'kategorie' => 'vertrag', 'gueltig_bis' => '2026-12-20', 'sichtbar' => '1'], $adminId, false);
$geladen = PersonalDokument::laden($pdo, $org, $dok);
$dateiname = PersonalDokument::dokument($pdo, $org, $dok)['datei'];
pruefe($geladen[1] === 'application/pdf' && str_starts_with($geladen[0], '%PDF-') && $geladen[2] === 'Arbeitsvertrag.pdf', 'PDF hochgeladen und entschlüsselt geladen');
pruefe(!str_contains((string)file_get_contents(PersonalDokument::ordner() . '/' . $dateiname), '%PDF'), 'Datei liegt verschlüsselt');
file_put_contents($tmp, '<?php echo 1;');
erwarteFehler(fn() => PersonalDokument::hochladen($pdo, $org, $mia, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp], ['titel' => 'X', 'kategorie' => 'sonstiges'], $adminId, false),
    'Erlaubt sind', 'Andere Dateitypen abgelehnt');
pruefe(count(PersonalDokument::liste($pdo, $org, $mia, true)) === 1 && PersonalDokument::laden($pdo, $fremdOrg = testOrg($pdo, 'pers-fremd', 'euer')[0], $dok) === null,
    'Für die Mitarbeiterin sichtbar, andere Organisation lädt nichts');

// ---------- Fristen ----------
$fr = $p->fristen('2026-09-01', 45);
$arten = array_column($fr, 'art');
pruefe(in_array('Probezeit', $arten, true) && !in_array('Dokument', $arten, true), 'Fristen ab 1.9.: Probezeitende 30.9., Dokument noch nicht');
$fr2 = $p->fristen('2026-11-20', 30);
pruefe(array_column($fr2, 'art') === ['Geburtstag', 'Dokument'] && $fr2[0]['text'] === 'Mia Müller wird 36', 'Fristen ab 20.11.: Geburtstag 10.12., Dokument 20.12.');
pruefe(in_array('Jubiläum', array_column($p->fristen('2025-01-10', 10), 'art'), true) && !in_array('Jubiläum', array_column($p->fristen('2026-01-10', 10), 'art'), true),
    'Fünf Jahre Tom Teilzeit am 15.1.2025, sechs Jahre sind kein Jubiläum');
$gesendet = [];
Mail::$abfangen = function ($an, $mail) use (&$gesendet) { $gesendet[] = ['an' => $an, 'm' => $mail]; };
$pdo->prepare("UPDATE kbs_organisationen SET apps_aus = '' WHERE id = ?")->execute([$org]);
[$verschickt] = Personal::fristenErinnern($pdo, '2026-11-20');
$anOrg = array_values(array_filter($gesendet, fn($g) => str_contains($g['m']['betreff'], '2 anstehende Fristen')));
pruefe($verschickt >= 1 && count($anOrg) === 1 && count($anOrg[0]['m']['angaben']) === 2, 'Sammelmail mit zwei Fristen an den Administrator');
$gesendet = [];
Personal::fristenErinnern($pdo, '2026-11-21');
pruefe(array_filter($gesendet, fn($g) => str_starts_with($g['m']['betreff'], 'Personal:') && str_ends_with($g['m']['betreff'], $orgZeile['name'])) === [],
    'Am nächsten Tag keine zweite Mail für dieselben Fristen');
Mail::$abfangen = null;

// ---------- Mandantentrennung und Löschen ----------
$pf = new Personal($pdo, $fremdOrg);
pruefe($pf->mitarbeiter($mia) === null && $pf->mitarbeiterListe() === [] && $pf->abwesenheit($antrag) === null, 'Andere Organisation sieht nichts');
erwarteFehler(fn() => $pf->eintragen(['mitarbeiter_id' => $mia, 'art' => 'krank', 'von' => '2026-06-01', 'bis' => '2026-06-01'], 1), 'Mitarbeiter', 'Fremder Mitarbeiter nicht nutzbar');
erwarteFehler(fn() => $pf->lohnSpeichern('2026-06', $mia, ['brutto' => '1']), 'nicht gefunden', 'Fremder Mitarbeiter: kein Lohn');
$benutzer->loeschen($miaB, $adminId, $orgZeile, fn() => null);
pruefe($p->mitarbeiter($mia)['benutzer_id'] === null && $p->abwesenheit($antrag)['beantragt_von'] === null, 'Gelöschter Benutzer: Verknüpfung und Antragsteller geleert');
$p->lohnLoeschen((int)$p->lohnliste('2026-05', $teil)[0]['id']);
$p->mitarbeiterLoeschen($teil);
pruefe($p->mitarbeiter($teil) === null && $p->abwesenheit($krank) === null, 'Mitarbeiter ohne Lohn gelöscht, Abwesenheiten mit');
$p->lohnLoeschen((int)$p->lohnliste('2026-05', $mia)[0]['id']);
$p->mitarbeiterLoeschen($mia);
pruefe(!is_file(PersonalDokument::ordner() . '/' . $dateiname), 'Mitarbeiterin gelöscht: Dokumentdatei entfernt');
@unlink($tmp);
