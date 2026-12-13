<?php
// App „Lieferanten“ (Einkauf): Bewertung, Einstufung, Hinweise, Liste, Mandantentrennung, Paket Finanzen
$pdo = Db::get();

// ---------- App und Paket ----------
pruefe(isset(Apps::SCHALTBAR['lieferanten']) && Apps::ausPfad('lieferanten/ansehen.php') === 'lieferanten', 'Lieferanten ist eine schaltbare App');
pruefe(in_array('lieferanten', Apps::PAKETE['finanzen'][2], true) && !in_array('lieferanten', Apps::PAKETE['verein'][2], true), 'Im Paket Finanzen, nicht in der Vereinsverwaltung');
$einkaufMenue = array_column(menueGruppen(['paket' => 'finanzen', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column(array_slice($einkaufMenue['finanzen'], 4), 0) === ['Lieferanten', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Verträge', 'Ausgaben'] && array_slice($einkaufMenue['finanzen'], 4)[0][2] === 'lieferanten', 'Menügruppe Einkauf mit Lieferanten');

// ---------- Note und Einstufung ----------
pruefe(Lieferanten::gesamtnote(5, 5, 5) === 5.0 && Lieferanten::gesamtnote(1, 1, 1) === 1.0 && Lieferanten::gesamtnote(4, 2, 5) === 3.6, 'Gewichtete Gesamtnote (40/35/25)');
pruefe(Lieferanten::klasse(4.0) === 'A' && Lieferanten::klasse(3.9) === 'B' && Lieferanten::klasse(3.0) === 'B' && Lieferanten::klasse(2.9) === 'C' && Lieferanten::klasse(null) === '–', 'Einstufung A, B, C und unbewertet');

// ---------- Anlegen und Bewerten ----------
[$org] = testOrg($pdo, 'lief-a', 'euer');
[$fremd] = testOrg($pdo, 'lief-b', 'euer');
$l = new Lieferanten($pdo, $org);
$id = $l->anlegen(['firmenname' => 'Stahlwerk Nord GmbH', 'ort' => 'Hamburg', 'email' => 'vertrieb@stahl.test']);
pruefe($l->lieferant($id) !== null && (int)$l->lieferant($id)['lieferant'] === 1 && $l->lieferant($id)['typ'] === 'firma', 'Lieferant ist eine Firma mit Rolle Lieferant');
erwarteFehler(fn() => $l->anlegen(['firmenname' => '']), 'Firmennamen', 'Ohne Firmennamen kein Lieferant');
pruefe($l->liste()[0]['klasse'] === '–' && $l->liste()[0]['note'] === null, 'Neuer Lieferant ist unbewertet');
erwarteFehler(fn() => $l->bewerten($id, ['qualitaet' => 6, 'liefertreue' => 3, 'preis' => 3]), 'Note von 1 bis 5', 'Note über 5 abgelehnt');
erwarteFehler(fn() => $l->bewerten($id, ['qualitaet' => 3, 'liefertreue' => 3, 'preis' => 3, 'datum' => '31.02.2026']), 'Datum', 'Ungültiges Datum abgelehnt');
erwarteFehler(fn() => $l->bewerten(999999, ['qualitaet' => 3, 'liefertreue' => 3, 'preis' => 3]), 'nicht gefunden', 'Unbekannter Lieferant abgelehnt');
$l->bewerten($id, ['qualitaet' => 5, 'liefertreue' => 4, 'preis' => 4, 'datum' => date('Y-m-d', strtotime('-60 days'))]);
$l->bewerten($id, ['qualitaet' => 3, 'liefertreue' => 1, 'preis' => 1, 'bemerkung' => 'Lieferung 10 Tage zu spät']);
$zeile = $l->liste()[0];
pruefe($zeile['anzahl'] === 2 && $zeile['note'] === 3.1 && $zeile['klasse'] === 'B', 'Durchschnitt aus zwei Bewertungen (4,4 und 1,8 → 3,1)');
$bew = $l->bewertungen($id);
pruefe(count($bew) === 2 && (int)$bew[0]['liefertreue'] === 1 && $bew[0]['bemerkung'] === 'Lieferung 10 Tage zu spät', 'Neueste Bewertung zuerst');
$hinweis = Lieferanten::hinweis($bew);
pruefe(str_contains($hinweis, 'Schwach bei „Liefertreue“') && str_contains($hinweis, 'Verschlechterung'), 'Hinweis: schwächstes Kriterium und Verschlechterung');
pruefe(str_contains(Lieferanten::hinweis([]), 'Noch nicht bewertet'), 'Hinweis ohne Bewertung');

// ---------- Mandantentrennung ----------
$f = new Lieferanten($pdo, $fremd);
pruefe($f->liste() === [] && $f->lieferant($id) === null, 'Andere Organisation sieht den Lieferanten nicht');
erwarteFehler(fn() => $f->bewerten($id, ['qualitaet' => 3, 'liefertreue' => 3, 'preis' => 3]), 'nicht gefunden', 'Fremder Lieferant kann nicht bewertet werden');
$f->bewertungLoeschen($id, (int)$bew[0]['id']);
pruefe(count($l->bewertungen($id)) === 2, 'Fremde Organisation kann keine Bewertung löschen');
$l->bewertungLoeschen($id, (int)$bew[0]['id']);
pruefe(count($l->bewertungen($id)) === 1, 'Bewertung löschen');

// ---------- Suche und Kunden ohne Rolle Lieferant ----------
(new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'kunde' => 1]);
pruefe(count($l->liste()) === 1 && count($l->liste('stahl')) === 1 && $l->liste('xyz') === [], 'Nur Lieferanten in der Liste, Suche funktioniert');
