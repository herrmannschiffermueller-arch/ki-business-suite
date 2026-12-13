<?php
// CRM: Verkaufschancen werden nach dem Startdatum (Start des Projekts) aufsteigend gelistet, ohne Datum zuletzt
$pdo = Db::get();
[$org] = testOrg($pdo, 'crm-start', 'euer');
$crm = new Crm($pdo, $org);
$firma = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Start AG']);
$neu = fn(string $titel, string $start, string $schrittAm) => $crm->speichern(null, ['titel' => $titel, 'kontakt_id' => $firma, 'phase' => 'bestaetigt', 'wert' => '100',
    'wahrscheinlichkeit' => '80', 'projektstart_am' => $start, 'naechster_schritt' => 'Buchen', 'naechster_schritt_am' => $schrittAm]);
$neu('Spät', '2027-03-01', '2026-12-01');
$neu('Ohne Start', '', '2026-11-01');
$neu('Früh', '2027-01-15', '2027-01-01');
$neu('Mitte', '2027-02-10', '');
pruefe(array_column($crm->liste(), 'titel') === ['Früh', 'Mitte', 'Spät', 'Ohne Start'], 'Liste nach Startdatum aufsteigend, ohne Startdatum zuletzt');
pruefe(array_column($crm->liste('', 'bestaetigt'), 'titel') === ['Früh', 'Mitte', 'Spät', 'Ohne Start'], 'Auch gefiltert nach Phase');
$agent = new Agent($pdo, $org, (int)(new Benutzer($pdo, $org))->liste()[0]['id']);
$aus = json_decode($agent->ausfuehren('crm_uebersicht', ['phase' => 'alle']), true);
pruefe(($aus['chancen'][0]['titel'] ?? '') === 'Früh' && ($aus['chancen'][0]['projektstart'] ?? '') === '15.01.2027', 'KI-Assistent nennt das Startdatum');
$crm->setzePhase((int)$crm->liste('Früh')[0]['id'], 'verloren');
$aus = json_decode($agent->ausfuehren('crm_uebersicht', ['phase' => 'alle']), true);
pruefe(array_column($aus['chancen'], 'titel') === ['Mitte', 'Spät', 'Ohne Start', 'Früh'], 'KI-Assistent: offene Chancen zuerst, damit die Begrenzung keine offenen abschneidet');
pruefe(array_column($crm->naechsteSchritte(10), 'titel') === ['Mitte', 'Spät', 'Ohne Start'], 'Nächste Schritte auf der Übersicht nach Startdatum');
pruefe(array_column($crm->naechsteSchritte(1), 'titel') === ['Ohne Start'], 'Ausgewählt wird weiter nach der Fälligkeit des nächsten Schritts');
