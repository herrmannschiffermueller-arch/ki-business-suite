<?php
// App „Fahrtenbuch“: Einstellungen, Fahrzeuge, Fahrer, Pauschalen, Privat- und Dienstfahrten, Buchung in EÜR und Doppik, Storno
$pdo = Db::get();

// ---------- App und Paket ----------
pruefe(isset(Apps::SCHALTBAR['fahrtenbuch']) && Apps::ausPfad('fahrtenbuch/fahrt.php') === 'fahrtenbuch', 'Fahrtenbuch ist eine schaltbare App');
pruefe(!in_array('fahrtenbuch', Apps::PAKETE['verein'][2], true) && in_array('fahrtenbuch', Apps::PAKETE['arbeit'][2], true), 'Im Paket Arbeit, nicht in der Vereinsverwaltung');
$testVerein = ['apps_aus' => '', 'testzeitraum' => 1, 'freigegeben_am' => date('Y-m-d H:i:s'), 'paket' => 'verein'];
pruefe(!Apps::an($testVerein, 'fahrtenbuch') && Apps::an(['apps_aus' => '', 'testzeitraum' => 1, 'freigegeben_am' => date('Y-m-d H:i:s'), 'paket' => null], 'fahrtenbuch'),
    'Im Testzeitraum mit Vereinsverwaltung gesperrt, ohne Paket frei');
pruefe(!array_key_exists('fahrtenbuch', Apps::preise($pdo)), 'Fahrtenbuch hat keinen Einzelpreis mehr (Paket Arbeit)');

// ---------- Pauschalen ----------
$v = fn(string $a, string $r, bool $ohne = false, int $f = 0, int $m = 0, int $ab = 0) => Fahrtenbuch::verpflegung($a, $r, $ohne, $f, $m, $ab, 1400, 2800);
pruefe($v('2026-05-04 08:00', '2026-05-04 16:00') === 0 && $v('2026-05-04 08:00', '2026-05-04 16:01') === 1400, 'Eintägig: genau 8 Std. nichts, mehr als 8 Std. 14 €');
pruefe($v('2026-05-04 08:00', '2026-05-06 18:00') === 5600, 'Drei Tage: An- und Abreisetag je 14 € + ein voller Tag 28 € = 56 €');
pruefe($v('2026-05-04 08:00', '2026-05-05 12:00') === 2800, 'Zwei Tage mit Übernachtung: 2 × 14 €');
pruefe($v('2026-05-04 18:00', '2026-05-05 03:00', true) === 1400 && $v('2026-05-04 20:00', '2026-05-05 03:00', true) === 0, 'Über Mitternacht ohne Übernachtung: eintägig nach Stunden');
pruefe($v('2026-05-04 08:00', '2026-05-06 18:00', false, 2, 1, 0) === 5600 - 2 * 560 - 1120 && $v('2026-05-04 08:00', '2026-05-04 18:00', false, 0, 1, 0) === 280,
    'Gestellte Mahlzeiten kürzen (Frühstück 5,60 €, Mittag 11,20 €)');
pruefe($v('2026-05-04 08:00', '2026-05-04 18:00', false, 1, 1, 1) === 0, 'Kürzung nie unter 0');

// ---------- EÜR ----------
[$org] = testOrg($pdo, 'fahrt-euer', 'euer');
$fb = new Fahrtenbuch($pdo, $org);
pruefe($fb->einstellungen()['km_satz'] === 38 && $fb->einstellungen()['vma_8h'] === 1400 && $fb->einstellungen()['reisekosten'] === 'pauschal', 'Standard: 0,38 € je km, 14 €/28 €, Pauschalen');
erwarteFehler(fn() => $fb->einstellungenSpeichern(['km_satz' => 'viel', 'vma_8h' => '14', 'vma_24h' => '28']), 'Kosten je km', 'Ungültiger km-Satz abgelehnt');
erwarteFehler(fn() => $fb->einstellungenSpeichern(['km_satz' => '7,00', 'vma_8h' => '14', 'vma_24h' => '28']), 'zwischen 0,00 und 5,00', 'km-Satz höchstens 5 €');
$auto = $fb->fahrzeugSpeichern(null, ['kennzeichen' => 'an-kb 1', 'bezeichnung' => 'Golf', 'halter' => 'privat', 'km_anfang' => '10.000']);
$firma = $fb->fahrzeugSpeichern(null, ['kennzeichen' => 'AN-KB 2', 'bezeichnung' => 'Transporter', 'halter' => 'betrieb', 'km_anfang' => '500']);
$chef = $fb->fahrerSpeichern(null, ['name' => 'Clara Chefin', 'art' => 'unternehmer']);
$mitarbeiter = $fb->fahrerSpeichern(null, ['name' => 'Max Monteur', 'art' => 'arbeitnehmer']);
pruefe($fb->fahrzeug($auto)['kennzeichen'] === 'AN-KB 1' && $fb->letzterKmStand($auto) === 10000, 'Kennzeichen groß, km-Stand mit Tausenderpunkt');
$roh = $pdo->query("SELECT CONCAT('#', kennzeichen) FROM kbs_fahrzeuge WHERE id = $auto")->fetchColumn();
pruefe(str_starts_with((string)$roh, '#' . Tresor::PRAEFIX), 'Kennzeichen verschlüsselt gespeichert');

// Privatfahrt: keine Kosten, keine Buchung
$privat = $fb->speichern(null, ['datum' => '2026-05-02', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'privat', 'km_start' => '10000', 'km_ende' => '10080', 'ziel' => 'Einkauf']);
$p = $fb->fahrt($privat);
pruefe((int)$p['fahrtkosten'] === 0 && (int)$p['verpflegung'] === 0 && $p['buchungen'] === '' && $p['reisekosten'] === 'keine', 'Privatfahrt ohne Kosten und Buchung');
pruefe($fb->letzterKmStand($auto) === 10080, 'km-Stand folgt der letzten Fahrt');

// Dienstfahrt mit Pauschale: 120 km × 0,38 € = 45,60 € + 14 € Verpflegung
erwarteFehler(fn() => $fb->speichern(null, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'dienst', 'km_start' => '10080', 'km_ende' => '10200']),
    'Ziel und Zweck', 'Dienstfahrt braucht Ziel und Zweck');
erwarteFehler(fn() => $fb->speichern(null, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'dienst', 'km_start' => '10080', 'km_ende' => '10080', 'ziel' => 'X', 'zweck' => 'Y']),
    'größer', 'km-Stand Ende muss größer sein');
erwarteFehler(fn() => $fb->speichern(null, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'dienst', 'km_start' => '10080', 'km_ende' => '10200', 'ziel' => 'X', 'zweck' => 'Y', 'reisekosten' => 'pauschal']),
    'Abfahrt und Rückkehr', 'Pauschale braucht Abfahrt und Rückkehr');
$dienst = $fb->speichern(null, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'dienst', 'km_start' => '10080', 'km_ende' => '10200',
    'start_ort' => 'Rothenburg', 'ziel' => 'Nürnberg, Kunde Meier', 'zweck' => 'Projektbesprechung', 'partner' => 'Meier GmbH',
    'reisekosten' => 'pauschal', 'abfahrt' => '2026-05-04T07:30', 'rueckkehr' => '2026-05-04T17:00'], 7);
$d = $fb->fahrt($dienst);
pruefe((int)$d['fahrtkosten'] === 4560 && (int)$d['verpflegung'] === 1400 && (int)$d['km_satz'] === 38 && (int)$d['erstellt_von'] === 7, 'Dienstfahrt: 45,60 € Kilometergeld, 14 € Pauschale, Satz gemerkt');
pruefe($d['buchung_art'] === 'euer' && count(explode(',', $d['buchungen'])) === 2, 'Zwei Buchungen in der EÜR');
$euer = new Euer($pdo, $org);
$bu = array_map(fn($i) => $euer->buchung((int)$i), explode(',', $d['buchungen']));
$kat = $euer->kategorie((int)$bu[0]['kategorie_id']);
pruefe($bu[0]['typ'] === 'ausgabe' && Geld::ausDb($bu[0]['brutto']) === 4560 && (int)$bu[0]['ust_satz'] === 0 && $kat['name'] === 'Reisekosten'
    && Geld::ausDb($bu[1]['brutto']) === 1400 && str_contains($bu[0]['text'], '120 km × 0,38 €'), 'Ausgaben „Reisekosten“ ohne USt mit km und Satz im Text');
pruefe($euer->auswertung(2026)['summe_ausgaben'] === 5960, 'EÜR: 59,60 € Ausgaben');

// km-Satz ändern: neue Fahrten mit neuem Satz, alte behalten ihren
$fb->einstellungenSpeichern(['km_satz' => '0,30', 'vma_8h' => '14,00', 'vma_24h' => '28,00', 'reisekosten' => 'einzeln']);
$einzeln = $fb->speichern(null, ['datum' => '2026-05-10', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'dienst', 'km_start' => '10200', 'km_ende' => '10300',
    'ziel' => 'München', 'zweck' => 'Messe', 'abfahrt' => '2026-05-10T06:00', 'rueckkehr' => '2026-05-12T20:00']);
$x = $fb->fahrt($einzeln);
pruefe((int)$x['km_satz'] === 30 && (int)$x['fahrtkosten'] === 3000 && $x['reisekosten'] === 'einzeln' && count(explode(',', $x['buchungen'])) === 1,
    'Neuer Satz 0,30 €, Einzelnachweis: nur Kilometergeld gebucht');
pruefe((int)$fb->fahrt($dienst)['km_satz'] === 38, 'Alte Fahrt behält 0,38 €');

// Firmenwagen: kein Kilometergeld
$fw = $fb->speichern(null, ['datum' => '2026-05-11', 'fahrzeug_id' => $firma, 'fahrer_id' => $mitarbeiter, 'art' => 'dienst', 'km_start' => '500', 'km_ende' => '650',
    'ziel' => 'Baustelle Ansbach', 'zweck' => 'Montage', 'reisekosten' => 'pauschal', 'abfahrt' => '2026-05-11T06:00', 'rueckkehr' => '2026-05-11T16:00']);
$f = $fb->fahrt($fw);
pruefe((int)$f['fahrtkosten'] === 0 && (int)$f['verpflegung'] === 1400 && count(explode(',', $f['buchungen'])) === 1, 'Firmenwagen: kein Kilometergeld, nur Pauschale gebucht');

// Ändern: Storno und Neubuchung; Löschen: Storno
$alteIds = explode(',', $d['buchungen']);
$fb->speichern($dienst, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'dienst', 'km_start' => '10080', 'km_ende' => '10230',
    'start_ort' => 'Rothenburg', 'ziel' => 'Nürnberg, Kunde Meier', 'zweck' => 'Projektbesprechung', 'partner' => 'Meier GmbH',
    'reisekosten' => 'pauschal', 'abfahrt' => '2026-05-04T07:30', 'rueckkehr' => '2026-05-04T17:00']);
$d2 = $fb->fahrt($dienst);
pruefe((int)$d2['fahrtkosten'] === 5700 && (int)$d2['km_satz'] === 38 && $d2['buchungen'] !== $d['buchungen'], 'Geänderte km: 150 × 0,38 € = 57,00 €, neu gebucht');
pruefe((int)$euer->buchung((int)$alteIds[0])['storniert'] === 1, 'Alte Buchung storniert');
$vorher = $d2['buchungen'];
$fb->speichern($dienst, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'dienst', 'km_start' => '10080', 'km_ende' => '10230',
    'start_ort' => 'Rothenburg', 'ziel' => 'Nürnberg, Kunde Meier', 'zweck' => 'Projektbesprechung und Abnahme', 'partner' => 'Meier GmbH',
    'reisekosten' => 'pauschal', 'abfahrt' => '2026-05-04T07:30', 'rueckkehr' => '2026-05-04T17:00']);
pruefe($fb->fahrt($dienst)['buchungen'] === $vorher, 'Nur Zweck geändert: Buchung bleibt');
$fb->loeschen($fw);
pruefe($fb->fahrt($fw) === null && $euer->auswertung(2026)['summe_ausgaben'] === 5700 + 1400 + 3000, 'Gelöschte Fahrt: Buchung storniert');
$fb->speichern($dienst, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'privat', 'km_start' => '10080', 'km_ende' => '10230', 'ziel' => 'Nürnberg']);
pruefe($fb->fahrt($dienst)['buchungen'] === '' && $euer->auswertung(2026)['summe_ausgaben'] === 3000, 'Dienst- wird Privatfahrt: Buchungen storniert');
$s = Fahrtenbuch::summen($fb->liste(2026));
pruefe($s['anzahl'] === 3 && $s['km_privat'] === 230 && $s['km_dienst'] === 100 && $s['fahrtkosten'] === 3000, 'Summen: 230 km privat, 100 km dienstlich, 30 € Kilometergeld');
$csv = Fahrtenbuch::csv($fb->liste(2026));
pruefe(str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, 'München;Messe') && str_contains($csv, 'Einzelnachweis'), 'CSV mit Ziel, Zweck und Abrechnungsart');

// Mandantentrennung
[$fremd] = testOrg($pdo, 'fahrt-fremd', 'euer');
$fbFremd = new Fahrtenbuch($pdo, $fremd);
pruefe($fbFremd->fahrt($einzeln) === null && $fbFremd->liste(2026) === [] && $fbFremd->fahrzeug($auto) === null, 'Andere Organisation sieht nichts');
erwarteFehler(fn() => $fbFremd->speichern(null, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'privat', 'km_start' => '1', 'km_ende' => '2']),
    'Fahrzeug', 'Fremdes Fahrzeug nicht nutzbar');

// ---------- Doppelte Buchführung (SKR03) ----------
[$orgD] = testOrg($pdo, 'fahrt-doppik', null);
Fibu::einrichten($pdo, $orgD, 'doppik', 'skr03');
$fd = new Fahrtenbuch($pdo, $orgD);
$wagen = $fd->fahrzeugSpeichern(null, ['kennzeichen' => 'AN-D 1', 'halter' => 'privat']);
$inhaber = $fd->fahrerSpeichern(null, ['name' => 'Ina Inhaberin', 'art' => 'unternehmer']);
$angestellt = $fd->fahrerSpeichern(null, ['name' => 'Anton Angestellt', 'art' => 'arbeitnehmer']);
$r1 = $fd->fahrt($fd->speichern(null, ['datum' => '2026-06-01', 'fahrzeug_id' => $wagen, 'fahrer_id' => $inhaber, 'art' => 'dienst', 'km_start' => '0', 'km_ende' => '100',
    'ziel' => 'Würzburg', 'zweck' => 'Akquise', 'reisekosten' => 'pauschal', 'abfahrt' => '2026-06-01T08:00', 'rueckkehr' => '2026-06-02T18:00']));
$dp = new DpBuchungen($pdo, $orgD);
$z = $dp->buchung((int)$r1['buchungen'])['zeilen'];
$nach = fn(array $zeilen) => array_map(fn($x) => $x['nummer'] . ':' . (int)$x['soll'] . '/' . (int)$x['haben'], $zeilen);
pruefe($r1['buchung_art'] === 'doppik' && $nach($z) === ['4670:3800/0', '4670:2800/0', '1890:0/6600'], 'Unternehmer: 4670 Reisekosten an 1890 Privateinlagen (38 € + 28 €)');
$r2 = $fd->fahrt($fd->speichern(null, ['datum' => '2026-06-03', 'fahrzeug_id' => $wagen, 'fahrer_id' => $angestellt, 'art' => 'dienst', 'km_start' => '100', 'km_ende' => '150',
    'ziel' => 'Ansbach', 'zweck' => 'Kundendienst', 'reisekosten' => 'keine']));
pruefe($nach($dp->buchung((int)$r2['buchungen'])['zeilen']) === ['4660:1900/0', '1740:0/1900'], 'Arbeitnehmer: 4660 Reisekosten an 1740 Verbindlichkeiten Lohn (19 €)');
$fd->loeschen((int)$r2['id']);
pruefe($dp->buchung((int)$r2['buchungen'])['storniert'] === true, 'Gelöschte Fahrt: Doppik-Buchung storniert');

// Ohne FIBU: Kosten berechnet, nichts gebucht
[$orgOhne] = testOrg($pdo, 'fahrt-ohne', null);
$fo = new Fahrtenbuch($pdo, $orgOhne);
$w3 = $fo->fahrzeugSpeichern(null, ['kennzeichen' => 'AN-O 1', 'halter' => 'privat']);
$p3 = $fo->fahrerSpeichern(null, ['name' => 'Olga', 'art' => 'unternehmer']);
$o3 = $fo->fahrt($fo->speichern(null, ['datum' => '2026-06-05', 'fahrzeug_id' => $w3, 'fahrer_id' => $p3, 'art' => 'dienst', 'km_start' => '0', 'km_ende' => '10', 'ziel' => 'A', 'zweck' => 'B', 'reisekosten' => 'keine']));
pruefe((int)$o3['fahrtkosten'] === 380 && $o3['buchungen'] === '' && $o3['buchung_art'] === null, 'Ohne FIBU: 3,80 € berechnet, keine Buchung');

// Benutzer löschen leert Fahrer-Verknüpfung
$bid = (new Benutzer($pdo, $org))->einladen(['name' => 'Fritz Fahrer', 'email' => 'fritz@fahrt.test', 'benutzername' => 'fritz'], 'mitglied', (new Organisationen($pdo))->nachId($org), 'u', fn() => null);
$fritz = $fb->fahrerSpeichern(null, ['name' => 'Fritz Fahrer', 'art' => 'arbeitnehmer', 'benutzer_id' => $bid]);
pruefe((int)$fb->fahrerVonBenutzer($bid)['id'] === $fritz, 'Fahrer mit Benutzer verknüpft');
$adminOrg = (int)$pdo->query("SELECT id FROM kbs_benutzer WHERE org_id = $org AND rolle = 'admin' LIMIT 1")->fetchColumn();
(new Benutzer($pdo, $org))->loeschen($bid, $adminOrg, (new Organisationen($pdo))->nachId($org), fn() => null);
pruefe($fb->fahrer($fritz) !== null && $fb->fahrer($fritz)['benutzer_id'] === null, 'Gelöschter Benutzer: Fahrer bleibt, Verknüpfung geleert');

// ---------- Nicht bei Auswahl Vereinsverwaltung ----------
$kundeVerein = ['apps_aus' => '', 'testzeitraum' => 0, 'paket' => 'verein'];
pruefe(!Apps::an($kundeVerein, 'fahrtenbuch') && !in_array('fahrtenbuch', Apps::freigeschaltet($kundeVerein), true) && Apps::an($kundeVerein, 'mitglieder'),
    'Kunde mit Vereinsverwaltung: Fahrtenbuch gesperrt, auch wenn nicht abgeschaltet');
pruefe(!in_array('fahrtenbuch', Apps::appsDerPakete(Apps::pakete(['verein', 'arbeit'])), true) && in_array('fahrtenbuch', Apps::appsDerPakete(['arbeit']), true),
    'Auswahl mit Paket Vereinsverwaltung verwirft das Paket Arbeit samt Fahrtenbuch');
$kv = Apps::kosten(Apps::preise($pdo), ['verein', 'arbeit']);
pruefe(!str_contains(json_encode($kv, JSON_UNESCAPED_UNICODE), 'Fahrtenbuch'), 'Kosten mit Vereinsverwaltung enthalten kein Fahrtenbuch');
[$orgV] = testOrg($pdo, 'fahrt-verein', 'euer');
Apps::testStarten($pdo, $orgV);
Mail::$abfangen = fn() => null;
KundeWerden::abschliessen($pdo, $orgV, ['verein'], ['fahrtenbuch', 'crm'], 'monatlich');
Mail::$abfangen = null;
$ov = (new Organisationen($pdo))->nachId($orgV);
pruefe($ov['paket'] === 'verein' && !Apps::an($ov, 'fahrtenbuch') && !Apps::an($ov, 'crm') && in_array('fahrtenbuch', Apps::aus($ov['apps_aus']), true),
    'Kunde werden mit Vereinsverwaltung, Fahrtenbuch als Zusatz verlangt: Fahrtenbuch und CRM bleiben aus');
