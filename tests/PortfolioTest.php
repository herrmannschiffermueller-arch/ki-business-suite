<?php
// Projekt- und Portfoliomanagement (aus hsc-ppm): Projektfelder, Geschäftsfelder, Meilensteine, Risiken, Ressourcen,
// Portfolio-Kennzahlen, Trennung der Organisationen, Verschlüsselung, Nachrüstung und Export.
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'ppm-a', 'euer');
[$o2, $u2] = testOrg($pdo, 'ppm-b', 'euer');
$proj = new Projekte($pdo, $o);
$rohDb = Db::verbinden(TEST_DB_NAME);
$rohDb->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]); // liest ohne Entschlüsseln
$roh = fn(string $sql) => $rohDb->query($sql)->fetch(PDO::FETCH_NUM);
$plan = new ProjektPlanung($pdo, $o);

// Geschäftsfelder
$bBeratung = $plan->bereichSpeichern(null, 'Beratung', '3,5');
$bEntw = $plan->bereichSpeichern(null, 'Entwicklung', '2');
pruefe(array_values($plan->bereichAuswahl()) === ['Beratung', 'Entwicklung'], 'Geschäftsfelder nach Name');
erwarteFehler(fn() => $plan->bereichSpeichern(null, 'beratung', '1'), 'gibt es schon', 'Geschäftsfeldname je Organisation eindeutig');
erwarteFehler(fn() => $plan->bereichSpeichern(null, 'Vertrieb', 'viel'), 'FTE', 'Kapazität muss eine Zahl sein');
pruefe((float)$plan->bereich($bBeratung)['kapazitaet_fte'] === 3.5, 'Kapazität mit Komma gespeichert');
pruefe((new ProjektPlanung($pdo, $o2))->bereich($bBeratung) === null, 'Fremde Organisation sieht das Geschäftsfeld nicht');
pruefe(Tresor::istVerschluesselt($roh("SELECT `name` FROM kbs_ppm_bereiche WHERE id = $bBeratung")[0]), 'Name des Geschäftsfelds verschlüsselt');

// Projekte mit PPM-Feldern
$p1 = $proj->speichern(null, ['name' => 'Kundenportal', 'kuerzel' => 'kp-1', 'bereich_id' => $bEntw, 'leitung_id' => $u, 'projektart' => 'kunde',
    'foerdergeber' => 'Muster AG', 'status' => 'aktiv', 'phase' => 'durchfuehrung', 'prioritaet' => 'hoch', 'start' => '2026-10-01', 'ende' => '2027-03-31',
    'budget' => '10.000,00', 'kosten_ist' => '1.500,00', 'stundensatz' => '100,00', 'fortschritt' => '40', 'ampel_gesamt' => 'gelb', 'ampel_termine' => 'rot',
    'ampel_kosten' => 'gruen', 'ampel_qualitaet' => 'gruen', 'bedeutung' => '5', 'risiko' => '4']);
$p = $proj->nachId($p1);
pruefe($p['kuerzel'] === 'KP-1' && $p['bereich'] === 'Entwicklung' && $p['phase'] === 'durchfuehrung' && $p['ampel_termine'] === 'rot', 'Projekt mit Portfolio-Feldern angelegt (Kürzel groß)');
pruefe($p['leitung'] !== null && $p['budget_cent'] === 1000000 && $p['kosten_ist_cent'] === 150000, 'Leitung, Budget und Sachkosten gelesen');
[$rf, $rk] = $roh("SELECT foerdergeber, kosten_ist FROM kbs_projekte WHERE id = $p1");
pruefe(Tresor::istVerschluesselt($rf) && Tresor::istVerschluesselt($rk), 'Fördergeber und Sachkosten verschlüsselt');
$proj->zeitErfassen($p1, $u, '2026-11-02', '5', 'Konzept');
$p = $proj->nachId($p1);
pruefe($p['aufwand_cent'] === 50000 && $p['ist_cent'] === 200000, 'Ist-Kosten = Stunden × Satz + Sachkosten');

$p2 = $proj->speichern(null, ['name' => 'Internes Wiki', 'projektart' => 'intern', 'status' => 'geplant', 'bereich_id' => $bBeratung, 'budget' => '2.000', 'start' => '', 'ende' => '']);
pruefe($proj->nachId($p2)['kuerzel'] === 'P-001' && $proj->nachId($p2)['phase'] === 'planung' && $proj->nachId($p2)['ampel_gesamt'] === 'gruen', 'Ohne Kürzel: nächste Nummer und Vorgaben');
pruefe($proj->naechstesKuerzel() === 'P-002', 'Nächstes freies Kürzel');
erwarteFehler(fn() => $proj->speichern(null, ['name' => 'Doppelt', 'kuerzel' => 'KP-1']), 'schon vergeben', 'Kürzel je Organisation eindeutig');
pruefe((new Projekte($pdo, $o2))->speichern(null, ['name' => 'Gleiches Kürzel', 'kuerzel' => 'KP-1']) > 0, 'Andere Organisation darf dasselbe Kürzel nutzen');
erwarteFehler(fn() => $proj->speichern(null, ['name' => 'X', 'kuerzel' => 'mit leer']), 'Kürzel', 'Kürzel mit Leerzeichen abgelehnt');
erwarteFehler(fn() => $proj->speichern(null, ['name' => 'X', 'fortschritt' => '120']), 'Fortschritt', 'Fortschritt über 100 abgelehnt');
erwarteFehler(fn() => $proj->speichern(null, ['name' => 'X', 'ampel_kosten' => 'blau']), 'Ampel Kosten', 'Unbekannte Ampel abgelehnt');
erwarteFehler(fn() => $proj->speichern(null, ['name' => 'X', 'bedeutung' => '9']), 'Bedeutung', 'Bedeutung außerhalb 1–5 abgelehnt');
erwarteFehler(fn() => $proj->speichern(null, ['name' => 'X', 'leitung_id' => $u2]), 'Projektleitung', 'Leitung aus fremder Organisation abgelehnt');
erwarteFehler(fn() => $proj->speichern(null, ['name' => 'X', 'bereich_id' => $bBeratung + 999]), 'Geschäftsfeld', 'Unbekanntes Geschäftsfeld abgelehnt');

// Teiländerung (z. B. durch den KI-Assistenten) lässt übrige Felder unverändert
$proj->speichern($p1, ['status' => 'pausiert']);
$p = $proj->nachId($p1);
pruefe($p['status'] === 'pausiert' && $p['budget_cent'] === 1000000 && $p['kosten_ist_cent'] === 150000 && $p['kuerzel'] === 'KP-1' && $p['ampel_termine'] === 'rot'
    && $p['geaendert_am'] !== null, 'Teiländerung behält Budget, Kürzel und Ampeln');
$proj->speichern($p1, ['status' => 'aktiv']);

// Liste: Filter, Suche, Sortierung
pruefe(count($proj->liste('alle', '', null, ['bereich' => $bEntw])) === 1, 'Filter nach Geschäftsfeld');
pruefe(count($proj->liste('alle', '', null, ['ampel' => 'gelb'])) === 1 && count($proj->liste('alle', '', null, ['phase' => 'abschluss'])) === 0, 'Filter nach Ampel und Phase');
pruefe(count($proj->liste('alle', 'kp-1')) === 1, 'Suche findet das Kürzel');
pruefe(array_column($proj->liste('alle', '', null, ['sort' => 'budget', 'richtung' => 'desc']), 'id') === [$p1, $p2], 'Sortierung nach Budget absteigend');
pruefe(array_column($proj->liste('alle', '', null, ['sort' => 'ampel']), 'id') === [$p1, $p2], 'Sortierung nach Ampel (gelb vor grün)');

// Meilensteine
$m1 = $plan->meilensteinSpeichern($p1, null, ['titel' => 'Konzept abgenommen', 'plan_datum' => '2026-11-15', 'status' => 'offen']);
$m2 = $plan->meilensteinSpeichern($p1, null, ['titel' => 'Go-live', 'plan_datum' => '2027-03-15', 'status' => 'offen']);
$plan->meilensteinSpeichern($p1, null, ['titel' => 'Kick-off', 'plan_datum' => '2026-10-01', 'status' => 'erreicht']);
pruefe(array_column($plan->meilensteine($p1), 'titel') === ['Kick-off', 'Konzept abgenommen', 'Go-live'], 'Meilensteine nach Plandatum');
pruefe($plan->meilensteine($p1)[0]['ist_datum'] !== null, 'Erreichter Meilenstein ohne Ist-Datum bekommt heute');
erwarteFehler(fn() => $plan->meilensteinSpeichern($p1, null, ['titel' => 'Ohne Datum']), 'Plandatum', 'Meilenstein braucht ein Plandatum');
erwarteFehler(fn() => (new ProjektPlanung($pdo, $o2))->meilensteinSpeichern($p1, null, ['titel' => 'Fremd', 'plan_datum' => '2027-01-01']), 'Projekt nicht gefunden', 'Kein Meilenstein in fremdem Projekt');
erwarteFehler(fn() => (new ProjektPlanung($pdo, $o2))->meilensteinLoeschen($m1), 'nicht gefunden', 'Fremder Meilenstein kann nicht gelöscht werden');
$plan->meilensteinSpeichern($p1, $m2, ['titel' => 'Go-live (verschoben)', 'plan_datum' => '2027-04-15', 'status' => 'verschoben']);
pruefe($plan->meilensteine($p1)[2]['titel'] === 'Go-live (verschoben)', 'Meilenstein geändert');
pruefe(Tresor::istVerschluesselt($roh("SELECT titel FROM kbs_ppm_meilensteine WHERE id = $m1")[0]), 'Meilensteintitel verschlüsselt');

// Risiken
$r1 = $plan->risikoSpeichern($p1, null, ['titel' => 'Schnittstelle des Kunden fehlt', 'wahrscheinlichkeit' => '4', 'auswirkung' => '5', 'massnahme' => 'Attrappe bauen']);
$plan->risikoSpeichern($p1, null, ['titel' => 'Urlaub im Team', 'wahrscheinlichkeit' => '2', 'auswirkung' => '2']);
$plan->risikoSpeichern($p2, null, ['titel' => 'Geschlossenes Risiko', 'wahrscheinlichkeit' => '5', 'auswirkung' => '5', 'status' => 'geschlossen']);
pruefe((int)$plan->risiken($p1)[0]['score'] === 20 && $plan->risiken($p1)[0]['massnahme'] === 'Attrappe bauen', 'Risiko mit Score und Maßnahme');
erwarteFehler(fn() => $plan->risikoSpeichern($p1, null, ['titel' => 'X', 'wahrscheinlichkeit' => '6']), 'zwischen 1 und 5', 'Skala der Risiken geprüft');

// Ressourcen
$plan->ressourceSpeichern($p1, null, ['bereich_id' => $bEntw, 'quartal' => '2027-q1', 'fte' => '1,5']);
$plan->ressourceSpeichern($p2, null, ['bereich_id' => $bEntw, 'quartal' => '2027-Q1', 'fte' => '1']);
$plan->ressourceSpeichern($p2, null, ['bereich_id' => $bBeratung, 'quartal' => '2027-Q1', 'fte' => '0,5']);
erwarteFehler(fn() => $plan->ressourceSpeichern($p1, null, ['bereich_id' => $bEntw, 'quartal' => '2027-Q1', 'fte' => '1']), 'schon einen Eintrag', 'Ressource je Feld und Quartal nur einmal');
erwarteFehler(fn() => $plan->ressourceSpeichern($p1, null, ['bereich_id' => $bEntw, 'quartal' => '2027-5', 'fte' => '1']), 'JJJJ-Qn', 'Quartalsformat geprüft');
erwarteFehler(fn() => $plan->ressourceSpeichern($p1, null, ['bereich_id' => $bEntw, 'quartal' => '2027-Q2', 'fte' => '0']), 'größer als 0', 'FTE größer als 0');
pruefe(ProjektPlanung::quartale('2026-11-20', '2027-04-02') === ['2026-Q4', '2027-Q1', '2027-Q2'], 'Quartale der Laufzeit');
pruefe(count(ProjektPlanung::quartale(null, null)) >= 4, 'Ohne Laufzeit: Quartale ab heute');

// Portfolio-Kennzahlen (Stichtag 2026-11-26)
$pf = new Portfolio($pdo, $o, 'laufend', '2026-11-26');
$k = $pf->kpis();
pruefe($k['projekte'] === 2 && $k['aktiv'] === 1 && $k['budget_plan'] === 1200000 && $k['budget_ist'] === 200000, 'KPIs: Anzahl, aktiv, Budget Plan und Ist');
pruefe($k['gelb'] === 1 && $k['gruen'] === 1 && $k['meilensteine_ueberfaellig'] === 1 && $k['risiken_offen'] === 2, 'KPIs: Ampeln, überfällige Meilensteine, offene Risiken');
pruefe(array_column($pf->ampelMatrix(), 'id') === [$p1, $p2], 'Ampel-Matrix: gelb vor grün');
$a = $pf->ressourcenAuslastung();
pruefe($a['quartale'] === ['2027-Q1'] && $a['kapazitaet_gesamt'] === 5.5, 'Auslastung: Quartale und Gesamtkapazität');
pruefe(count($a['ueberlastungen']) === 1 && $a['ueberlastungen'][0]['bereich'] === 'Entwicklung' && $a['ueberlastungen'][0]['bedarf'] === 2.5, 'Überlastung der Entwicklung erkannt');
pruefe(count($pf->roadmap()) === 1 && count($pf->roadmap()[0]['meilensteine']) === 3, 'Roadmap nur mit Projekten mit Laufzeit, samt Meilensteinen');
pruefe(array_column($pf->anstehendeMeilensteine(60), 'titel') === ['Konzept abgenommen'], 'Anstehend: überfällige und nächste 60 Tage');
pruefe(count($pf->topRisiken(5)) === 2 && $pf->topRisiken(5)[0]['kuerzel'] === 'KP-1', 'Top-Risiken nur offene, mit Kürzel');
pruefe(array_column($pf->verteilungBereich(), 'label') === ['Entwicklung', 'Beratung'], 'Budget nach Geschäftsfeld');
$json = json_encode($pf->diagrammDaten());
pruefe(is_string($json) && str_contains($json, 'Kundenportal'), 'Diagrammdaten als JSON');
$leer = new Portfolio($pdo, $o2, 'laufend', '2026-11-26');
pruefe($leer->kpis()['projekte'] === 1 && $leer->topRisiken() === [], 'Andere Organisation sieht nur ihre Projekte');
$proj->speichern($p2, ['status' => 'abgeschlossen']);
pruefe((new Portfolio($pdo, $o, 'laufend'))->kpis()['projekte'] === 1 && (new Portfolio($pdo, $o, 'alle'))->kpis()['projekte'] === 2, 'Umfang laufend ohne abgeschlossene');

// Geschäftsfeld löschen: Projekte bleiben ohne Feld, Ressourcen des Felds weg
$plan->bereichLoeschen($bBeratung);
pruefe($proj->nachId($p2)['bereich_id'] === null && count($plan->ressourcen($p2)) === 1, 'Geschäftsfeld gelöscht: Projekt ohne Feld, Ressourcen des Felds entfernt');

// Export und Suche
$ex = new OrgExport($pdo, $o);
pruefe(array_intersect(['kbs_ppm_bereiche', 'kbs_ppm_meilensteine', 'kbs_ppm_risiken', 'kbs_ppm_ressourcen'], $ex->tabellen()) !== [] && count(array_intersect(['kbs_ppm_bereiche', 'kbs_ppm_meilensteine', 'kbs_ppm_risiken', 'kbs_ppm_ressourcen'], $ex->tabellen())) === 4, 'Export enthält die PPM-Tabellen');
pruefe(str_contains($ex->sql('kbs_ppm_risiken')['inhalt'], 'Attrappe bauen'), 'Export entschlüsselt die Risiken');
$t = (new Suche($pdo, $o, Apps::freigeschaltet((new Organisationen($pdo))->nachId($o))))->suchen('Schnittstelle');
pruefe(!empty($t['risiken']), 'Suche findet Projektrisiken');

// Projekt löschen entfernt Meilensteine, Risiken und Ressourcen
$proj->loeschen($p1);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_ppm_meilensteine WHERE projekt_id = $p1")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_ppm_risiken WHERE projekt_id = $p1")->fetchColumn() === 0, 'Löschen des Projekts entfernt Meilensteine und Risiken');

// Nachrüstung: alte Projekte ohne Kürzel bekommen P-<id>
$pdo->exec("INSERT INTO kbs_projekte (org_id, `name`, budget, stundensatz) VALUES ($o2, 'Altprojekt', '0', '0')");
$alt = (int)$pdo->lastInsertId();
Db::nachruesten($pdo);
pruefe((new Projekte($pdo, $o2))->nachId($alt)['kuerzel'] === sprintf('P-%03d', $alt), 'Nachrüsten vergibt Kürzel an Altprojekte');
