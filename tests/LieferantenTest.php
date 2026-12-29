<?php
// App „Lieferanten“ (Einkauf): Bewertung, Einstufung, Hinweise, Liste, Mandantentrennung, Komplettes Paket
$pdo = Db::get();

// ---------- App und Paket ----------
pruefe(isset(Apps::SCHALTBAR['lieferanten']) && Apps::ausPfad('lieferanten/ansehen.php') === 'lieferanten', 'Lieferanten ist eine schaltbare App');
pruefe(in_array('lieferanten', Apps::PAKETE['komplett'][2], true) && !in_array('lieferanten', Apps::PAKETE['verein'][2], true), 'Im Komplettes Paket, nicht in der Vereinsverwaltung');
$einkaufMenue = array_column(menueGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column(array_slice($einkaufMenue['finanzen'], 4), 0) === ['Kreditoren', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Überweisungen', 'Verträge', 'Ausgaben'] && array_slice($einkaufMenue['finanzen'], 4)[0][2] === 'lieferanten', 'Menügruppe Einkauf mit Lieferanten');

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

// ---------- Faxnummer und Lieferantennummer ----------
[$nr] = testOrg($pdo, 'lief-nr', 'euer');
$n = new Lieferanten($pdo, $nr);
$kon = new Kontakte($pdo, $nr);
$jahr = date('Y');
$a = $n->anlegen(['firmenname' => 'Alpha GmbH', 'fax' => '040 123-99']);
$b = $n->anlegen(['firmenname' => 'Beta GmbH', 'lieferantennummer' => 'LI-9999-1999']);
pruefe($kon->nachId($a)['lieferantennummer'] === "LI-0001-$jahr" && $kon->nachId($b)['lieferantennummer'] === "LI-0002-$jahr", 'Lieferantennummer wird aufsteigend vergeben, eine mitgegebene Nummer zählt nicht');
pruefe($kon->nachId($a)['fax'] === '040 123-99', 'Faxnummer wird gespeichert und entschlüsselt gelesen');
$kon->speichern($a, ['lieferantennummer' => ''] + $kon->nachId($a));
pruefe($kon->nachId($a)['lieferantennummer'] === "LI-0001-$jahr", 'Nummer bleibt beim Ändern erhalten');
$k = $kon->speichern(null, ['typ' => 'firma', 'firmenname' => 'Gamma AG', 'kunde' => 1]);
pruefe(($kon->nachId($k)['lieferantennummer'] ?? null) === null, 'Kein Lieferant, keine Nummer');
$kon->speichern($k, ['lieferant' => 1] + $kon->nachId($k));
pruefe($kon->nachId($k)['lieferantennummer'] === "LI-0003-$jahr", 'Neu als Lieferant markierter Kontakt bekommt eine Nummer');
pruefe(array_column($n->liste("LI-0002-$jahr"), 'name') === ['Beta GmbH'], 'Suche nach Lieferantennummer');
pruefe((new Lieferanten($pdo, $fremd))->liste() === [] && (new Kontakte($pdo, $fremd))->nachId((new Lieferanten($pdo, $fremd))->anlegen(['firmenname' => 'Delta']))['lieferantennummer'] === "LI-0001-$jahr", 'Jede Organisation zählt für sich');
// Bestehende Datenbank: Spalten werden nachgerüstet, vorhandene Lieferanten bekommen nachträglich eine Nummer
$pdo->exec('ALTER TABLE kbs_kontakte DROP INDEX uq_kbs_kontakte_liefnr, DROP COLUMN fax, DROP COLUMN lieferantennummer');
Db::nachruesten($pdo);
pruefe(array_key_exists('fax', $kon->nachId($a)) && $pdo->query("SHOW INDEX FROM kbs_kontakte WHERE Key_name = 'uq_kbs_kontakte_liefnr'")->fetchColumn() !== false, 'Nachrüstung: neue Spalten und eindeutiger Schlüssel');

[$alt] = testOrg($pdo, 'lief-alt', 'euer');
$n = new Lieferanten($pdo, $alt);
$kon = new Kontakte($pdo, $alt);
[$x, $y, $z] = array_map(fn($name) => $n->anlegen(['firmenname' => $name]), ['Xaver', 'Ypsilon', 'Zeta']);
$ohne = $kon->speichern(null, ['typ' => 'firma', 'firmenname' => 'Nur Kunde', 'kunde' => 1]);
$pdo->exec("UPDATE kbs_kontakte SET lieferantennummer = NULL WHERE org_id = $alt");
$pdo->exec("UPDATE kbs_kontakte SET erstellt_am = '2024-03-01 10:00:00', geaendert_am = '2024-03-02 10:00:00' WHERE id = $y");
$pdo->exec("DELETE FROM kbs_zaehler WHERE org_id = $alt AND bereich = 'lieferant'");
Db::nachruesten($pdo);
$nummern = fn() => array_map(fn($id) => $kon->nachId($id)['lieferantennummer'], [$x, $y, $z, $ohne]);
pruefe($nummern() === ["LI-0001-$jahr", 'LI-0001-2024', "LI-0002-$jahr", null], 'Bestehende Lieferanten: Nummer nach Anlagejahr und Reihenfolge, Kunden ohne');
pruefe($kon->nachId($y)['geaendert_am'] === '2024-03-02 10:00:00', 'Nachvergabe lässt das Änderungsdatum stehen');
Db::nachruesten($pdo);
pruefe($nummern() === ["LI-0001-$jahr", 'LI-0001-2024', "LI-0002-$jahr", null], 'Zweimal nachrüsten ändert keine Nummer');
pruefe($kon->nachId($n->anlegen(['firmenname' => 'Neu']))['lieferantennummer'] === "LI-0003-$jahr", 'Neue Lieferanten zählen weiter');

// ---------- Nachträglich ändern: Stammdaten, Nummer und Bewertungen ----------
[$orgC] = testOrg($pdo, 'lief-aendern', 'euer');
$c = new Lieferanten($pdo, $orgC);
$jahrC = (int)date('Y');
$eins = $c->anlegen(['firmenname' => 'Alt GmbH', 'ort' => 'Ulm', 'land' => 'USA', 'notiz' => 'bleibt']);
(new Kontakte($pdo, $orgC))->speichern($eins, array_merge($c->lieferant($eins), ['kunde' => 1, 'kontakt_rolle' => 'administrator', 'mobil' => '0170 1']));
$c->bearbeiten($eins, ['firmenname' => 'Neu GmbH', 'land' => 'Irland', 'ort' => '', 'lieferantennummer' => 'LI-0002-' . $jahrC]);
$n = $c->lieferant($eins);
pruefe($n['firmenname'] === 'Neu GmbH' && $n['land'] === 'Irland' && $n['ort'] === '' && $n['lieferantennummer'] === 'LI-0002-' . $jahrC, 'Stammdaten und Nummer geändert');
pruefe($n['notiz'] === 'bleibt' && (int)$n['kunde'] === 1 && (string)$n['kontakt_rolle'] === '' && $n['mobil'] === '0170 1' && (int)$n['lieferant'] === 1, 'Nicht gesendete Angaben bleiben erhalten');
$zwei = $c->anlegen(['firmenname' => 'Zweite AG']);
pruefe($c->lieferant($zwei)['lieferantennummer'] === 'LI-0003-' . $jahrC, 'Automatik überspringt eine von Hand vergebene Nummer');
erwarteFehler(fn() => $c->bearbeiten($zwei, ['firmenname' => 'Zweite AG', 'lieferantennummer' => 'LI-0002-' . $jahrC]), 'schon vergeben', 'Doppelte Nummer abgelehnt');
erwarteFehler(fn() => $c->bearbeiten($zwei, ['firmenname' => 'Zweite AG', 'lieferantennummer' => ' ']), 'Kreditorennummer', 'Leere Nummer abgelehnt');
erwarteFehler(fn() => $c->bearbeiten($zwei, ['firmenname' => '']), 'Firmennamen', 'Ohne Firmennamen keine Änderung');
erwarteFehler(fn() => (new Lieferanten($pdo, $fremd))->bearbeiten($zwei, ['firmenname' => 'X']), 'nicht gefunden', 'Fremder Lieferant kann nicht geändert werden');
$bid = $c->bewerten($eins, ['qualitaet' => 2, 'liefertreue' => 2, 'preis' => 2, 'datum' => '2026-01-10']);
$c->bewertungAendern($eins, $bid, ['qualitaet' => 5, 'liefertreue' => 4, 'preis' => 3, 'datum' => '2026-02-11', 'bemerkung' => 'korrigiert']);
$bw = $c->bewertungen($eins);
pruefe(count($bw) === 1 && (int)$bw[0]['qualitaet'] === 5 && $bw[0]['datum'] === '2026-02-11' && $bw[0]['bemerkung'] === 'korrigiert', 'Bewertung geändert, keine neue angelegt');
erwarteFehler(fn() => $c->bewertungAendern($eins, $bid, ['qualitaet' => 9, 'liefertreue' => 4, 'preis' => 3]), 'Note von 1 bis 5', 'Änderung wird geprüft');
erwarteFehler(fn() => $c->bewertungAendern($zwei, $bid, ['qualitaet' => 1, 'liefertreue' => 1, 'preis' => 1]), 'nicht gefunden', 'Bewertung eines anderen Lieferanten nicht änderbar');

// ---------- Bemerkung liegt verschlüsselt ----------
$liegt = fn(int $b): bool => (int)$pdo->query("SELECT bemerkung LIKE 'kbs1:%' FROM kbs_lieferanten_bewertungen WHERE id = $b")->fetchColumn() === 1;
pruefe($liegt($bid), 'Geänderte Bemerkung liegt verschlüsselt');
$neu = $c->bewerten($eins, ['qualitaet' => 3, 'liefertreue' => 3, 'preis' => 3, 'bemerkung' => 'vertraulich']);
pruefe($liegt($neu) && $c->bewertungen($eins)[0]['bemerkung'] === 'vertraulich', 'Neue Bemerkung liegt verschlüsselt und wird lesbar gezeigt');
$pdo->exec("UPDATE kbs_lieferanten_bewertungen SET bemerkung = 'Altbestand' WHERE id = $neu");
Tresor::migrieren($pdo);
pruefe($liegt($neu) && $c->bewertungen($eins)[0]['bemerkung'] === 'Altbestand', 'Vorhandene Bemerkungen werden nachträglich verschlüsselt');
