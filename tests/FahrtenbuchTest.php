<?php
// App „Fahrtenbuch“: Fahrzeuge, Fahrer, Privat- und Dienstfahrten, Sperren und Übernahme in die Reisekosten
$pdo = Db::get();

// ---------- App und Paket ----------
pruefe(isset(Apps::SCHALTBAR['fahrtenbuch']) && Apps::ausPfad('fahrtenbuch/fahrt.php') === 'fahrtenbuch', 'Fahrtenbuch ist eine schaltbare App');
pruefe(!in_array('fahrtenbuch', Apps::PAKETE['verein'][2], true) && in_array('fahrtenbuch', Apps::PAKETE['komplett'][2], true), 'Im Paket Arbeit, nicht in der Vereinsverwaltung');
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

// ---------- Erfassen ohne Berechnung und Buchung ----------
[$org, $admin] = testOrg($pdo, 'fahrt-euer', 'euer');
$fb = new Fahrtenbuch($pdo, $org);
$auto = $fb->fahrzeugSpeichern(null, ['kennzeichen' => 'an-kb 1', 'bezeichnung' => 'Golf', 'halter' => 'privat', 'km_anfang' => '10.000']);
$firma = $fb->fahrzeugSpeichern(null, ['kennzeichen' => 'AN-KB 2', 'bezeichnung' => 'Transporter', 'halter' => 'betrieb', 'km_anfang' => '500']);
$chef = $fb->fahrerSpeichern(null, ['name' => 'Clara Chefin', 'art' => 'unternehmer']);
$mitarbeiter = $fb->fahrerSpeichern(null, ['name' => 'Max Monteur', 'art' => 'arbeitnehmer']);
pruefe($fb->fahrzeug($auto)['kennzeichen'] === 'AN-KB 1' && $fb->letzterKmStand($auto) === 10000, 'Kennzeichen groß, km-Stand mit Tausenderpunkt');
$roh = $pdo->query("SELECT CONCAT('#', kennzeichen) FROM kbs_fahrzeuge WHERE id = $auto")->fetchColumn();
pruefe(str_starts_with((string)$roh, '#' . Tresor::PRAEFIX), 'Kennzeichen verschlüsselt gespeichert');

$fahrt = fn(array $d) => $d + ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'dienst', 'ziel' => 'Nürnberg', 'zweck' => 'Termin'];
erwarteFehler(fn() => $fb->speichern(null, $fahrt(['ziel' => '', 'km_start' => '10000', 'km_ende' => '10120'])), 'Ziel und Zweck', 'Dienstfahrt braucht Ziel und Zweck');
erwarteFehler(fn() => $fb->speichern(null, $fahrt(['km_start' => '10000', 'km_ende' => '10000'])), 'größer', 'km-Stand Ende muss größer sein');
$dienst = $fb->speichern(null, $fahrt(['km_start' => '10000', 'km_ende' => '10120']), 7);
$d = $fb->fahrt($dienst);
pruefe((int)$d['fahrtkosten'] === 0 && (int)$d['verpflegung'] === 0 && $d['buchungen'] === '' && $d['buchung_art'] === null && (int)$d['erstellt_von'] === 7,
    'Dienstfahrt: kein Kilometergeld, keine Pauschale, keine Buchung');
pruefe($fb->gesperrt($d) === null && $fb->letzterKmStand($auto) === 10120, 'Frei änderbar, km-Stand folgt');

// Altfahrt mit Buchung: gesperrt
$alt = $fb->speichern(null, $fahrt(['km_start' => '10120', 'km_ende' => '10220']));
$pdo->exec("UPDATE kbs_fahrten SET buchungen = '999', buchung_art = 'euer', fahrtkosten = 3800 WHERE id = $alt");
erwarteFehler(fn() => $fb->speichern($alt, $fahrt(['km_start' => '10120', 'km_ende' => '10230'])), 'bereits abgerechnet', 'Gebuchte Altfahrt nicht änderbar');
erwarteFehler(fn() => $fb->loeschen($alt), 'bereits abgerechnet', 'Gebuchte Altfahrt nicht löschbar');
pruefe($fb->fahrt($alt) !== null, 'Fahrt bleibt erhalten');

// Altfahrt ohne Buchung: Betrag bleibt stehen, auch nach dem Ändern
$offen = $fb->speichern(null, $fahrt(['km_start' => '10220', 'km_ende' => '10270']));
$pdo->exec("UPDATE kbs_fahrten SET fahrtkosten = 1900, reisekosten = 'keine' WHERE id = $offen");
$fb->speichern($offen, $fahrt(['km_start' => '10220', 'km_ende' => '10270', 'zweck' => 'Abnahme']));
pruefe((int)$fb->fahrt($offen)['fahrtkosten'] === 1900, 'Alter Betrag bleibt beim Ändern erhalten');

// ---------- Übernahme in die Reisekosten ----------
$privat = $fb->speichern(null, $fahrt(['art' => 'privat', 'km_start' => '10270', 'km_ende' => '10300']));
$firmenfahrt = $fb->speichern(null, $fahrt(['fahrzeug_id' => $firma, 'km_start' => '500', 'km_ende' => '600']));
$fremdeFahrt = $fb->speichern(null, $fahrt(['fahrer_id' => $mitarbeiter, 'km_start' => '10300', 'km_ende' => '10350']));
$reisen = new Reisen($pdo, $org, $admin, true);
$kopf = ['anlass' => 'Termin', 'ziel' => 'Nürnberg', 'beginn' => '2026-05-04T07:00', 'ende' => '2026-05-04T18:00', 'person_name' => 'Clara Chefin', 'personenart' => 'unternehmer'];
$reise = $reisen->speichern(null, $kopf);
$auswahl = array_column($reisen->fahrtenZurAuswahl($reise), null, 'id');
$ids = array_keys($auswahl);
sort($ids);
pruefe($ids === [$dienst, $offen], 'Zur Auswahl: eigene Dienstfahrten mit Privatfahrzeug, ohne gebuchte');
pruefe($auswahl[$offen]['warnung'] === true && $auswahl[$dienst]['warnung'] === false && $auswahl[$dienst]['km'] === 120, 'Warnung bei alter Fahrt mit Betrag');
foreach ([$privat, $firmenfahrt, $fremdeFahrt, $alt] as $nein) {
    erwarteFehler(fn() => $reisen->fahrtUebernehmen($reise, $nein), 'nicht zur Auswahl', 'Fahrt ' . $nein . ' lässt sich nicht übernehmen');
}
$posten = $reisen->fahrtUebernehmen($reise, $dienst);
$p = $reisen->posten($reise)[0];
pruefe((int)$p['menge'] === 120 && $p['art'] === 'km_pkw' && (int)$p['betrag_cent'] === 3600 && $p['datum'] === '2026-05-04' && $p['text'] === 'Nürnberg', '120 km × 0,30 € als Posten');
erwarteFehler(fn() => $reisen->fahrtUebernehmen($reise, $dienst), 'nicht zur Auswahl', 'Jede Fahrt nur einmal');
erwarteFehler(fn() => $reisen->postenSpeichern($reise, $posten, ['art' => 'km_pkw', 'datum' => '2026-05-04', 'km' => '500']), 'Fahrtenbuch', 'Übernommener Posten nicht änderbar');
pruefe($fb->gesperrt($fb->fahrt($dienst)) === null, 'Im Entwurf ist die Fahrt noch frei');

$ablauf = new ReiseAblauf($pdo, $org, $admin, true);
Mail::$abfangen = fn() => null;
$fb->speichern($dienst, $fahrt(['km_start' => '10000', 'km_ende' => '10110']));
erwarteFehler(fn() => $ablauf->einreichen($reise), 'geändert', 'Im Entwurf geänderte Fahrt: Einreichen wird abgewiesen');
$reisen->postenLoeschen($reise, $posten);
$posten = $reisen->fahrtUebernehmen($reise, $dienst);
$ablauf->einreichen($reise);
erwarteFehler(fn() => $fb->speichern($dienst, $fahrt(['km_start' => '10000', 'km_ende' => '10130'])), 'bereits abgerechnet', 'Ab dem Einreichen gesperrt');
erwarteFehler(fn() => $fb->loeschen($dienst), 'bereits abgerechnet', 'Auch nicht löschbar');
$ablauf->zurueckgeben($reise, 'Bitte prüfen');
pruefe($fb->gesperrt($fb->fahrt($dienst)) === null, 'Zurückgegeben: wieder frei');
$ablauf->einreichen($reise);
$ablauf->zurueckgeben($reise, 'x');
$reisen->postenLoeschen($reise, $posten);
pruefe(array_key_exists($dienst, array_column($reisen->fahrtenZurAuswahl($reise), null, 'id')), 'Posten gelöscht: wieder zur Auswahl');
Mail::$abfangen = null;

$csv = Fahrtenbuch::csv($fb->liste(2026));
pruefe(str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, 'Nürnberg;Abnahme') && str_contains($csv, '19,00'), 'CSV mit Ziel, Zweck und altem Betrag');
$fb->loeschen($privat);
pruefe($fb->fahrt($privat) === null, 'Ungesperrte Fahrt löschbar');

// Mandantentrennung
[$fremd] = testOrg($pdo, 'fahrt-fremd', 'euer');
$fbFremd = new Fahrtenbuch($pdo, $fremd);
pruefe($fbFremd->fahrt($dienst) === null && $fbFremd->liste(2026) === [] && $fbFremd->fahrzeug($auto) === null, 'Andere Organisation sieht nichts');
erwarteFehler(fn() => $fbFremd->speichern(null, ['datum' => '2026-05-04', 'fahrzeug_id' => $auto, 'fahrer_id' => $chef, 'art' => 'privat', 'km_start' => '1', 'km_ende' => '2']),
    'Fahrzeug', 'Fremdes Fahrzeug nicht nutzbar');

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
pruefe(!in_array('fahrtenbuch', Apps::appsDerPakete(['verein']), true) && in_array('fahrtenbuch', Apps::appsDerPakete(['komplett']), true),
    'Fahrtenbuch nur im Kompletten Paket');
$kv = Apps::kosten(Apps::preise($pdo), ['verein']);
pruefe(!str_contains(json_encode($kv, JSON_UNESCAPED_UNICODE), 'Fahrtenbuch'), 'Kosten mit Vereinsverwaltung enthalten kein Fahrtenbuch');
[$orgV] = testOrg($pdo, 'fahrt-verein', 'euer', ['rechtsform' => 'e. V.']);
Apps::testStarten($pdo, $orgV, ['verein']);
Mail::$abfangen = fn() => null;
KundeWerden::abschliessen($pdo, $orgV, 'monatlich');
Mail::$abfangen = null;
$ov = (new Organisationen($pdo))->nachId($orgV);
pruefe($ov['paket'] === 'verein' && !Apps::an($ov, 'fahrtenbuch') && !Apps::an($ov, 'crm') && in_array('fahrtenbuch', Apps::aus($ov['apps_aus']), true),
    'Kunde werden als Verein: Fahrtenbuch und CRM bleiben aus');
