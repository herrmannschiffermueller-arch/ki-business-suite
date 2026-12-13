<?php
// Einkaufs-Workflows: Auslöser „Bestellung freigegeben“ mit Bestellmail und „Als bestellt vermerken“, Auslöser „Abweichung beim 3-Wege-Abgleich“
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-einkauf');
$ben = new Benutzer($pdo, $org);
$admin = $ben->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$best = new Bestellungen($pdo, $org);
$er = new Eingangsrechnungen($pdo, $org);
$lief = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Stahlwerk Nord GmbH', 'email' => 'vertrieb@stahlwerk.test']);

pruefe(WorkflowKatalog::passt('bestellung_vermerkt', WorkflowKatalog::AUSLOESER['bestellung_freigegeben']) && !WorkflowKatalog::passt('bestellung_vermerkt', WorkflowKatalog::AUSLOESER['rechnung_bezahlt']),
    'Als bestellt vermerken passt nur zu Auslösern mit Bestellung');

// ---------- Bestellung freigegeben: Mail mit Positionen und Summe ----------
$pos = [['bezeichnung' => 'Coil 2 mm', 'menge' => '10', 'einheit' => 'kg', 'preis' => '5,00'], ['bezeichnung' => 'Band', 'menge' => '2', 'einheit' => 'Stk', 'preis' => '12,50']];
$bid = $best->speichern(null, ['kontakt_id' => $lief, 'liefertermin' => '2027-01-15', 'positionen' => $pos], $adminId);
$defId = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['bestellung_freigegeben'], $admin);
$wd->aktivSetzen($defId, true, $admin);
pruefe($best->anfordern($bid) === 'freigegeben', 'Bestellung bis zur Wertgrenze ist direkt freigegeben');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'bestellung_freigegeben', $bid, $adminId) === 1, 'Ereignis legt einen Lauf an');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'bestellung_freigegeben', $bid, $adminId) === 0, 'Je Bestellung höchstens ein Lauf');
$lauf = (int)$pdo->query("SELECT MAX(id) FROM kbs_workflow_laeufe WHERE org_id = $org")->fetchColumn();
$l = $eng->lauf($lauf);
$m = $l['schritte'][0]['eingabe'];
pruefe($m['an'] === 'vertrieb@stahlwerk.test' && str_contains($m['text'], '1. Coil 2 mm – 10 kg à 5,00 € netto') && str_contains($m['text'], '2. Band – 2 Stk à 12,50 € netto')
    && str_contains($m['text'], 'Nettosumme: 75,00 €') && !str_contains($m['text'], '{'), 'Mailvorschlag mit Positionen, Summe und Lieferant als Empfänger');
pruefe($l['schritte'][1]['typ'] === 'bestellung_vermerkt', 'Zweiter Schritt: Als bestellt vermerken');
pruefe(Bestellungen::positionenText($best->positionen($bid)) === "1. Coil 2 mm – 10 kg à 5,00 € netto\n2. Band – 2 Stk à 12,50 € netto", 'Positionstext der Standardvorlage');

// Mail abgewählt: Bestellung bleibt „freigegeben“, Schritt übersprungen
$eingaben = WorkflowEngine::eingabenAusFormular($l, ['s1' => ['an' => $m['an'], 'betreff' => $m['betreff'], 'text' => $m['text']]]); // ohne 'senden'
$eng->ausfuehren($lauf, $admin, 'Admin', $eingaben);
$l = $eng->lauf($lauf);
pruefe($l['status'] === 'erledigt' && $l['schritte'][0]['status'] === 'uebersprungen' && $l['schritte'][1]['status'] === 'uebersprungen'
    && str_contains((string)$l['schritte'][1]['meldung'], 'keine Mail gesendet') && $best->nachId($bid)['status'] === 'freigegeben', 'Ohne gesendete Mail wird nicht als bestellt vermerkt');

// Mail gesendet: der Schritt vermerkt (Versand scheitert in der Testumgebung ohne Postfach – daher direkter Test des Vermerkens über einen Lauf mit erledigtem Mailschritt)
$bid2 = $best->speichern(null, ['kontakt_id' => $lief, 'liefertermin' => '2027-01-15', 'positionen' => $pos], $adminId);
$best->anfordern($bid2);
$lauf2 = (int)$eng->ausloesen($wd->nachId($defId), $bid2, $adminId);
$pdo->prepare("UPDATE kbs_workflow_schritte SET status = 'erledigt' WHERE lauf_id = ? AND schritt = 's1'")->execute([$lauf2]);
$eng->ausfuehren($lauf2, $admin, 'Admin', []);
$l2 = $eng->lauf($lauf2);
pruefe($l2['schritte'][1]['status'] === 'erledigt' && $l2['schritte'][1]['verweis_typ'] === 'bestellung' && $best->nachId($bid2)['status'] === 'bestellt', 'Nach gesendeter Mail wird die Bestellung als bestellt vermerkt');

// Schon bestellt: nicht erneut, kein Fehler
$lauf3 = (int)$eng->ausloesen($wd->nachId($defId), $bid2, $adminId, 'nochmal');
$pdo->prepare("UPDATE kbs_workflow_schritte SET status = 'erledigt' WHERE lauf_id = ? AND schritt = 's1'")->execute([$lauf3]);
$eng->ausfuehren($lauf3, $admin, 'Admin', []);
$l3 = $eng->lauf($lauf3);
pruefe($l3['status'] === 'erledigt' && $l3['schritte'][1]['status'] === 'uebersprungen' && str_contains((string)$l3['schritte'][1]['meldung'], 'Bestellt'), 'Nicht mehr freigegebene Bestellung wird übersprungen');

// ---------- Abweichung beim 3-Wege-Abgleich ----------
$abDef = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['abgleich_abweichung'], $admin);
$wd->aktivSetzen($abDef, true, $admin);
$b3 = $best->speichern(null, ['kontakt_id' => $lief, 'liefertermin' => '2027-01-15', 'positionen' => [['bezeichnung' => 'Coil', 'menge' => '10', 'einheit' => 'kg', 'preis' => '10,00']]], $adminId);
$best->anfordern($b3);
$best->bestellt($b3);
$rid = $er->speichern(null, ['kontakt_id' => $lief, 'bestellung_id' => $b3, 'rechnungsnummer' => 'RE-ABW-1', 'datum' => '2026-12-01', 'faellig' => '2027-01-01', 'netto' => '100,00', 'ust_satz' => '19']);
$ids = fn() => array_map(fn($z) => $z['anlass'], $pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$abDef' ORDER BY id")->fetchAll());
$r = WorkflowAusloeser::zeit($pdo, '2026-12-10');
pruefe($r['fehler'] === 0 && $ids() === ['ohne_ware'], 'Rechnung ohne Ware: Lauf mit Anlass „ohne_ware“');
WorkflowAusloeser::zeit($pdo, '2026-12-11');
pruefe($ids() === ['ohne_ware'], 'Am nächsten Tag kein zweiter Lauf zur selben Warnung');
$lauf = (int)$pdo->query("SELECT MAX(id) FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$abDef'")->fetchColumn();
$l = $eng->lauf($lauf);
pruefe(str_contains((string)$l['schritte'][0]['vorschau'], 'noch keine Ware eingegangen') && !str_contains((string)$l['schritte'][0]['vorschau'], '{abweichung}')
    && str_contains((string)$l['schritte'][1]['eingabe']['text'], 'noch keine Ware eingegangen') && $l['schritte'][1]['eingabe']['an'] === 'vertrieb@stahlwerk.test',
    'Hinweis und Rückfragemail nennen die Abweichung, Empfänger ist der Lieferant');
// Ware eingegangen (Menge 5 von 10 = 50 €), Rechnung über 100 € netto: jetzt „mehr berechnet“ → neue Warnung, neuer Lauf
$posId = (int)$best->positionen($b3)[0]['id'];
$best->wareneingang($b3, [(string)$posId => '5'], '2026-12-05');
WorkflowAusloeser::zeit($pdo, '2026-12-12');
pruefe($ids() === ['ohne_ware', 'mehr_berechnet'], 'Ändert sich die Art der Warnung, gibt es einen neuen Lauf');
// Voll geliefert: keine Abweichung mehr
$best->wareneingang($b3, [(string)$posId => '5'], '2026-12-06');
WorkflowAusloeser::zeit($pdo, '2026-12-13');
pruefe($ids() === ['ohne_ware', 'mehr_berechnet'], 'Ohne Abweichung kein weiterer Lauf');
// Bezahlte Rechnungen und Rechnungen ohne Bestellung bleiben außen vor
$r2 = $er->speichern(null, ['kontakt_id' => $lief, 'rechnungsnummer' => 'RE-ABW-2', 'datum' => '2026-12-01', 'faellig' => '2027-01-01', 'netto' => '100,00', 'ust_satz' => '19']);
WorkflowAusloeser::zeit($pdo, '2026-12-14');
pruefe(count($ids()) === 2, 'Rechnung ohne Bestellung löst nichts aus');
