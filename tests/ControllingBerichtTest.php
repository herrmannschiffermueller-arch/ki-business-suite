<?php
// Controlling-Bericht: Inhalte, PDF, KI-Zusammenfassung ohne Namen, regelbasierter Kommentar, Archiv, KI-Assistent
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'ctlb', 'euer', ['steuernummer' => '203/111/55555']);
$orgs = new Organisationen($pdo);
$kunde = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Geheimkunde AG', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'kunde' => '1']);
$euer = new Euer($pdo, $org);
$konto = $euer->kontoSpeichern(null, 'Bank', 'bank', '1.000');
$miete = $euer->kategorieAnlegen('Miete CTL', 'ausgabe');
$euer->buchen(['datum' => '2026-01-10', 'typ' => 'ausgabe', 'konto_id' => $konto, 'kategorie_id' => $miete, 'text' => 'x', 'brutto' => 200000, 'ust_satz' => 0]);
$leer = array_fill(1, 12, '');
(new ControllingFinanz($pdo, $orgs->nachId($org)))->budgetSpeichern(2026, ["k:$miete" => ['jahr' => '12.000', 'monate' => $leer]]);
(new ControllingVertrieb($pdo, $org))->zieleSpeichern(2026, [0 => ['jahr' => '120.000', 'monate' => $leer]]);
$re = new Rechnungen($pdo, $org);
$r = $re->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => '2026-02-10', 'faellig_am' => '2026-02-20', 'betreff' => 'R'], [['text' => 'L', 'menge' => '1', 'einzelpreis' => '3.000', 'ust_satz' => 19]]);
$re->stellen($r);
$proj = new Projekte($pdo, $org);
$p = $proj->speichern(null, ['name' => 'Geheimprojekt', 'projektart' => 'kunde', 'kontakt_id' => $kunde, 'stundensatz' => '90', 'budget' => '100', 'kosten_ist' => '500', 'fortschritt' => '50', 'status' => 'aktiv']);
$proj->zeitErfassen($p, $admin, '2026-02-03', '4', 'x');
(new Crm($pdo, $org))->speichern(null, ['titel' => 'Geheimchance', 'phase' => 'angebot', 'wert' => '10.000', 'wahrscheinlichkeit' => '50', 'erwartet_am' => '2026-06-01', 'kontakt_id' => $kunde], $admin);
$o = $orgs->nachId($org);

foreach (['finanz', 'vertrieb', 'projekt'] as $bereich) {
    $b = new ControllingBericht($pdo, $o);
    $d = $b->daten($bereich, 2026, 3, '2026-03-15');
    pruefe($d['kennzahlen'] !== [] && $d['tabellen'] !== [] && $d['hinweise'] !== [], "$bereich: Kennzahlen, Tabellen und Hinweise");
    $pdf = $b->pdf($d, "Kommentar mit Umlauten: Prüfung läuft.\nZweite Zeile.");
    pruefe(str_starts_with($pdf, '%PDF-') && str_contains($pdf, iconv('UTF-8', 'Windows-1252', 'Prüfung läuft')), "$bereich: PDF mit Kommentar");
    [$text, $namen] = $b->fuerKi($d);
    pruefe(!str_contains($text, 'Geheimkunde') && !str_contains($text, 'Geheimprojekt') && !str_contains($text, 'Admin ctlb'), "$bereich: KI bekommt keine Namen");
    pruefe(str_contains($b->text($d), 'Kennzahlen'), "$bereich: Textfassung");
}
$b = new ControllingBericht($pdo, $o);
$d = $b->daten('vertrieb', 2026, 3, '2026-03-15');
[$text, $namen] = $b->fuerKi($d);
pruefe(str_contains($text, 'Kunde A') && ControllingBericht::namenEinsetzen('Kunde A ist wichtig.', $namen) === 'Geheimkunde AG ist wichtig.', 'Platzhalter werden lokal zurückgetauscht');
pruefe(str_contains($b->text($d), 'Geheimkunde AG'), 'Textfassung für den KI-Assistenten mit Namen');
$dp = $b->daten('projekt', 2026, 3, '2026-03-15');
pruefe(str_contains(implode(' ', $dp['hinweise']), 'Geheimprojekt'), 'Regelbasierter Hinweis zur Kostenwarnung');
erwarteFehler(fn() => $b->daten('quatsch', 2026, 3), 'Bereich', 'Unbekannter Bereich');
pruefe(isset(Archiv::QUELLEN['controlling']), 'Archivquelle Controlling');
$archiv = Archiv::fuerOrg($pdo, $org, $admin);
pruefe($archiv !== null && $b->archivieren($d, '', $admin) > 0, 'Bericht im Archiv abgelegt');

// ---------- Abschnitt „Simulation“ ----------
$simStandard = fn(string $bereich) => (new ControllingBericht($pdo, $o))->daten($bereich, 2026, 3, '2026-03-15');
foreach (['finanz', 'vertrieb', 'projekt'] as $bereich) {
    $ds = $simStandard($bereich);
    $namenK = implode(' | ', array_column($ds['kennzahlen'], 'name'));
    $titelT = implode(' | ', array_column($ds['tabellen'], 'titel'));
    pruefe(str_contains($namenK, 'Simulation') && str_contains($titelT, 'Simulation:') && str_contains(implode(' ', $ds['hinweise']), 'Simulation:'), "$bereich: Kennzahl, Tabelle und Hinweis zur Simulation");
    pruefe($ds['kennzahlen'] === $simStandard($bereich)['kennzahlen'], "$bereich: Simulation im Bericht ist reproduzierbar (feste Standardeinstellungen)");
    $b = new ControllingBericht($pdo, $o);
    [$kiText, $kiNamen] = $b->fuerKi($ds);
    pruefe(!str_contains($kiText, 'Geheimchance') && !str_contains($kiText, 'Geheimkunde') && !str_contains($kiText, 'Geheimprojekt') && str_contains($kiText, 'Simulation'), "$bereich: KI sieht die Simulationsergebnisse, aber keine Namen");
    pruefe(str_contains(ControllingBericht::regelKommentar($ds), 'Simulation:'), "$bereich: regelbasierter Kommentar nennt die Simulation");
    $pdfS = $b->pdf($ds);
    pruefe(str_starts_with($pdfS, '%PDF-') && str_contains($pdfS, 'Simulation'), "$bereich: PDF mit Simulationsabschnitt");
}
$dv = $simStandard('vertrieb');
pruefe(count(array_filter($dv['diagramme'], fn($x) => ($x['art'] ?? '') === 'histogramm')) === 1, 'Vertrieb: Histogramm im Bericht');
pruefe(str_contains(implode(' ', $dv['hinweise']), '120.000,00 €') || str_contains(implode(' ', $dv['hinweise']), 'Wahrscheinlichkeit'), 'Vertrieb: Hinweis mit Wahrscheinlichkeit zum Jahresziel');
pruefe(count(array_filter($simStandard('finanz')['diagramme'], fn($x) => ($x['art'] ?? '') === 'histogramm')) === 1, 'Finanz: Histogramm im Bericht');
[$leerB] = testOrg($pdo, 'ctlb-leer', 'euer');
foreach (['finanz', 'vertrieb', 'projekt'] as $bereich) {
    $dl = (new ControllingBericht($pdo, $orgs->nachId($leerB)))->daten($bereich, 2026, 3, '2026-03-15');
    pruefe(!str_contains(implode(' ', array_column($dl['kennzahlen'], 'name')), 'Simulation') && !str_contains(implode(' ', $dl['hinweise']), 'Simulation:'), "$bereich: ohne Datenbasis kein Simulationsabschnitt");
}

// ---------- KI-Assistent ----------
$namenW = array_column(Agent::werkzeugeFuer($o), 'name');
pruefe(in_array('controlling_auskunft', $namenW, true), 'KI-Assistent-Werkzeug vorhanden');
pruefe(!in_array('controlling_auskunft', array_column(Agent::werkzeugeFuer(['paket' => 'finanzen', 'apps_aus' => 'finanzcontrolling,vertriebscontrolling,projektcontrolling'] + $o), 'name'), true), 'Ohne Controlling kein Werkzeug');
$agent = new Agent($pdo, $org, $admin);
$aus = $agent->ausfuehren('controlling_auskunft', ['bereich' => 'finanz', 'jahr' => 2026]);
pruefe(str_contains(is_string($aus) ? $aus : json_encode($aus, JSON_UNESCAPED_UNICODE), 'Miete CTL'), 'KI-Assistent liefert die Budgetabweichung');
$mid = (new Benutzer($pdo, $org))->anlegen(['name' => 'Mia', 'email' => 'mia@ctlb.test', 'benutzername' => 'mia-ctlb', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
erwarteFehler(fn() => (new Agent($pdo, $org, $mid))->ausfuehren('controlling_auskunft', ['bereich' => 'finanz', 'jahr' => 2026]), 'Zugriff', 'Mitglied ohne Freigabe erfährt nichts');
pruefe(str_contains((new AgentLokal($agent))->antworten('Wie ist unser Soll-Ist-Vergleich?')['antwort'], 'Controlling') && str_contains((new AgentLokal($agent))->antworten('Zeig mir die Nachkalkulation')['antwort'], 'Projektcontrolling'), 'Lokaler Modus verweist auf die Controlling-Seiten');
