<?php
// Projektcontrolling: Kostensätze, Nachkalkulation, Endkostenprognose, offene Leistungen, Auslastung
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'ctlp', 'euer', ['steuernummer' => '203/111/44444']);
[$fremd] = testOrg($pdo, 'ctlp-fremd', 'euer');
$orgs = new Organisationen($pdo);
$paul = (new Benutzer($pdo, $org))->anlegen(['name' => 'Paul Projekt', 'email' => 'p@ctlp.test', 'benutzername' => 'paul-ctlp',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$kunde = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Bau AG', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'kunde' => '1']);
$proj = new Projekte($pdo, $org);
$p = $proj->speichern(null, ['name' => 'Hallenbau', 'projektart' => 'kunde', 'kontakt_id' => $kunde, 'stundensatz' => '100', 'budget' => '6.000', 'kosten_ist' => '500',
    'fortschritt' => '40', 'start' => '2026-01-01', 'ende' => '2026-04-11', 'status' => 'aktiv']);
$intern = $proj->speichern(null, ['name' => 'Intern', 'projektart' => 'intern', 'stundensatz' => '0', 'status' => 'aktiv']);
$proj->zeitErfassen($p, $admin, '2026-03-02', '10', 'a');
$proj->zeitErfassen($p, $paul, '2026-03-03', '20', 'b');
$proj->zeitErfassen($intern, $paul, '2026-03-04', '8', 'c');
$re = new Rechnungen($pdo, $org);
$r = $re->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => '2026-03-10', 'faellig_am' => '2026-03-24', 'betreff' => 'Abschlag', 'projekt_id' => $p], [['text' => 'L', 'menge' => '1', 'einzelpreis' => '5.000', 'ust_satz' => 19]]);
$re->stellen($r);

$cp = new ControllingProjekt($pdo, $org);
// ---------- Kostensätze ----------
$cp->kostensaetzeSpeichern([0 => '40', $paul => '60']);
pruefe($cp->kostensaetze() === [0 => 4000, $paul => 6000] && $cp->satz($admin) === 4000 && $cp->satz($paul) === 6000, 'Eigener Satz, sonst Standard');
erwarteFehler(fn() => $cp->kostensaetzeSpeichern([999999 => '1']), 'Benutzer', 'Fremder Benutzer abgelehnt');
erwarteFehler(fn() => $cp->kostensaetzeSpeichern([0 => '-1']), 'negativ', 'Kein negativer Satz');
(new Personal($pdo, $org))->mitarbeiterSpeichern(null, ['vorname' => 'Paul', 'nachname' => 'Projekt', 'eintritt' => '2020-01-01', 'gehalt' => '4.000', 'arbeitstage' => [1, 2, 3, 4, 5],
    'wochenstunden' => '40', 'urlaubstage' => '30', 'benutzer_id' => (string)$paul]);
$orgZeile = $orgs->nachId($org);
pruefe(($cp->vorschlaege($orgZeile)[$paul] ?? 0) === 2792, 'Vorschlag: Gehalt plus Zuschlag je Arbeitsstunde');
pruefe($cp->vorschlaege(['benutzer_apps_aus' => 'personal'] + $orgZeile) === [], 'Ohne Personalrecht kein Vorschlag');

// ---------- Nachkalkulation ----------
$cp->planSpeichern($p, ['planerloes' => '10.000', 'planstunden' => '100', 'plansachkosten' => '1.000']);
$n = array_column($cp->nachkalkulation()['zeilen'], null, 'id');
pruefe($n[$p]['erloes'] === 500000 && $n[$p]['stunden'] === 30.0 && $n[$p]['stundenkosten'] === 160000 && $n[$p]['sachkosten'] === 50000, 'Erlös aus Rechnungen, Stunden zum internen Satz, Sachkosten');
pruefe($n[$p]['db'] === 290000 && $n[$p]['marge'] === 58.0 && $n[$p]['plankosten'] === 500000 && $n[$p]['plan_db'] === 500000, 'Deckungsbeitrag und Plan');
pruefe($n[$intern]['erloes'] === 0 && $n[$intern]['db'] === -48000 && $n[$intern]['marge'] === null && $n[$intern]['plankosten'] === null, 'Internes Projekt ohne Erlös');
$cp->planSpeichern($p, ['planerloes' => '', 'planstunden' => '', 'plansachkosten' => '']);
pruefe($cp->plan($p) === null, 'Leerer Plan wird entfernt');
$cp->planSpeichern($p, ['planerloes' => '10.000', 'planstunden' => '100', 'plansachkosten' => '1.000']);
erwarteFehler(fn() => $cp->planSpeichern($p, ['planstunden' => 'viel']), 'Planstunden', 'Planstunden geprüft');
erwarteFehler(fn() => (new ControllingProjekt($pdo, $fremd))->planSpeichern($p, ['planerloes' => '1']), 'nicht gefunden', 'Fremde Organisation plant nichts');

// ---------- Prognose (Earned Value) ----------
$e = array_column($cp->prognose('2026-02-20')['zeilen'], null, 'id');
pruefe($e[$p]['bac'] === 500000 && $e[$p]['ev'] === 200000 && $e[$p]['ist'] === 210000 && $e[$p]['eac'] === 525000, 'Fertigstellungswert und Endkosten');
pruefe($e[$p]['cpi'] === 0.95 && $e[$p]['soll_fortschritt'] === 50 && $e[$p]['spi'] === 0.8 && $e[$p]['stundenquote'] === 30 && !$e[$p]['warnung'], 'Kennzahlen');
pruefe(!isset($e[$intern]) && in_array('Intern', array_column($cp->prognose('2026-02-20')['ohne'], 'name'), true), 'Ohne Plankosten und Budget gesondert');
$cp->planSpeichern($p, ['planstunden' => '50', 'plansachkosten' => '']);
pruefe(array_column($cp->prognose('2026-02-20')['zeilen'], null, 'id')[$p]['warnung'], 'Warnung ab 10 % über Plan');

// ---------- Offene Leistungen ----------
$o = $cp->offeneLeistungen();
pruefe(count($o['zeilen']) === 1 && $o['zeilen'][0]['stunden'] === 30.0 && $o['summe'] === 300000 && $o['zeilen'][0]['aelteste'] === '2026-03-02', 'Nicht abgerechnete Zeiten der Kundenprojekte');
$re->ausProjektzeiten($p);
pruefe($cp->offeneLeistungen()['zeilen'] === [], 'Nach der Abrechnung leer');

// ---------- Auslastung ----------
$pers = new Personal($pdo, $org);
$mid = (int)$pers->mitarbeiterVonBenutzer($paul)['id'];
$pdo->prepare("INSERT INTO kbs_abwesenheiten (org_id, mitarbeiter_id, art, von, bis, tage, status, bemerkung, antwort) VALUES (?, ?, 'urlaub', '2026-03-09', '2026-03-13', 5, 'genehmigt', '', '')")->execute([$org, $mid]);
$a = $cp->auslastung($orgZeile, 2026, 3);
$je = array_column($a['zeilen'], null, 'benutzer_id');
pruefe($je[$paul]['monate'][3]['stunden'] === 28.0 && $je[$paul]['monate'][3]['kapazitaet'] === 136.0, 'Kapazität: 22 Arbeitstage minus 5 Urlaubstage zu 8 Stunden');
pruefe($je[$paul]['stunden'] === 28.0 && $je[$paul]['abrechenbar'] === 71.4 && $je[$admin]['monate'][3]['kapazitaet'] === null, 'Abrechenbarer Anteil; ohne Personalstamm keine Kapazität');
$ohne = $cp->auslastung(['benutzer_apps_aus' => 'personal'] + $orgZeile, 2026, 3);
pruefe(!$ohne['personal'] && array_column($ohne['zeilen'], null, 'benutzer_id')[$paul]['kapazitaet'] === null, 'Ohne Personalrecht keine Kapazität');

pruefe((new ControllingProjekt($pdo, $fremd))->nachkalkulation()['zeilen'] === [], 'Mandantentrennung');
