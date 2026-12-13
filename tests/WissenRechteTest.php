<?php
// Wissensdatenbank: Rechte von Mitgliedern und Administratoren, Sichtbarkeit je Kategorie, Mandantentrennung
$pdo = Db::get();
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-r');
[$org2, $admin2] = testOrg($pdo, 'wiss-r2');
$ben = new Benutzer($pdo, $org);
$m1 = $ben->einladen(['name' => 'Mia Eins', 'email' => 'm1@wiss-r.test', 'benutzername' => 'm1-wiss-r'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$m2 = $ben->einladen(['name' => 'Max Zwei', 'email' => 'm2@wiss-r.test', 'benutzername' => 'm2-wiss-r'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wA = new Wissen($pdo, $org, $admin);
$w1 = new Wissen($pdo, $org, $m1);
$w2 = new Wissen($pdo, $org, $m2);
$wF = new Wissen($pdo, $org2, $admin2);

// ---------- Kategorien ----------
$alle = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$intern = $wA->kategorieSpeichern(null, 'Intern', 'admin');
erwarteFehler(fn() => $w1->kategorieSpeichern(null, 'Mitglied', 'alle'), 'Berechtigung', 'Mitglied legt keine Kategorie an');
erwarteFehler(fn() => $w1->kategorieSpeichern($alle, 'Umbenannt', 'admin'), 'Berechtigung', 'Mitglied ändert keine Kategorie');
erwarteFehler(fn() => $w1->kategorieLoeschen($alle), 'Berechtigung', 'Mitglied löscht keine Kategorie');
erwarteFehler(fn() => $wA->kategorieSpeichern(null, '  ', 'alle'), 'Name', 'Leerer Name abgelehnt');
erwarteFehler(fn() => $wA->kategorieSpeichern(null, 'X', 'geheim'), 'Sichtbarkeit', 'Ungültige Sichtbarkeit abgelehnt');
pruefe(array_column($w1->kategorien(), 'name') === ['Allgemein'], 'Mitglied sieht nur Kategorien „für alle“');
pruefe(array_column($wA->kategorien(), 'name') === ['Allgemein', 'Intern'], 'Administrator sieht alle');
pruefe(array_column($wF->kategorien(), 'name') === [], 'Andere Organisation sieht keine');
$roh = $pdo->query("SELECT CONCAT('#', `name`) FROM kbs_wissen_kategorien WHERE id = $alle")->fetchColumn();
pruefe(!str_contains((string)$roh, 'Allgemein'), 'Kategoriename verschlüsselt gespeichert');

// ---------- Anlegen ----------
erwarteFehler(fn() => $w1->artikelAnlegen($intern, 'Geheim', 'Text', ''), 'nicht gefunden', 'Mitglied legt in „nur Administratoren“ nichts an');
erwarteFehler(fn() => $wF->artikelAnlegen($alle, 'Fremd', 'Text', ''), 'nicht gefunden', 'Fremde Kategorie ist nicht erreichbar');
$a1 = $w1->artikelAnlegen($alle, 'Reklamation bearbeiten', 'So geht es.', 'kunde');
$art = $w1->artikel($a1);
pruefe($art['nummer'] === 1 && $art['nummer_text'] === 'W-0001' && $art['status'] === 'entwurf' && $art['autor_id'] === $m1 && $art['kategorie'] === 'Allgemein', 'Entwurf angelegt: Nummer, Status, Autor');
$aInt = $wA->artikelAnlegen($intern, 'Gehaltsbänder', 'Vertraulich', '');
pruefe($wA->artikel($aInt)['nummer_text'] === 'W-0002', 'Nummern laufen je Organisation weiter');
pruefe($wF->artikelAnlegen($wF->kategorieSpeichern(null, 'K', 'alle'), 'Fremd', 't', '') > 0 && $wF->artikel($wF->artikelAnlegen($wF->kategorieSpeichern(null, 'K2', 'alle'), 'F2', 't', ''))['nummer'] === 2, 'Nummern zählen je Organisation von vorn');

// ---------- Sichtbarkeit von Entwürfen ----------
$f1 = $art['offene_fassung']['id'];
erwarteFehler(fn() => $w2->artikel($a1), 'nicht gefunden', 'Fremder Entwurf ist für andere Mitglieder unsichtbar');
pruefe($wA->artikel($a1)['id'] === $a1, 'Administrator sieht fremde Entwürfe');
erwarteFehler(fn() => $wF->artikel($a1), 'nicht gefunden', 'Andere Organisation sieht den Artikel nicht');
erwarteFehler(fn() => $w1->artikel($aInt), 'nicht gefunden', 'Artikel in „nur Administratoren“ ist unsichtbar');
erwarteFehler(fn() => $w2->entwurfSpeichern($f1, 'Neu', 'Text', '', '', '1'), 'nicht gefunden', 'Fremder Entwurf lässt sich nicht bearbeiten');
erwarteFehler(fn() => $wF->entwurfSpeichern($f1, 'Neu', 'Text', '', '', '1'), 'nicht gefunden', 'Auch nicht von einer anderen Organisation');
erwarteFehler(fn() => $wF->veroeffentlichen($f1), 'nicht gefunden', 'Administrator einer anderen Organisation kann nicht veröffentlichen');
erwarteFehler(fn() => $w2->vorlegen($f1), 'nicht gefunden', 'Fremden Entwurf kann man nicht vorlegen');
erwarteFehler(fn() => $w2->verwerfen($f1), 'nicht gefunden', 'Fremden Entwurf kann man nicht verwerfen');

// ---------- Freigabe nur durch Administratoren ----------
$w1->vorlegen($f1);
erwarteFehler(fn() => $w1->veroeffentlichen($f1), 'Berechtigung', 'Mitglied veröffentlicht nicht');
erwarteFehler(fn() => $w1->zurueckgeben($f1, 'grund'), 'Berechtigung', 'Mitglied gibt nicht zurück');
$wA->veroeffentlichen($f1);
pruefe($w2->artikel($a1)['status'] === 'veroeffentlicht' && $w2->artikel($a1)['veroeffentlichte_fassung']['titel'] === 'Reklamation bearbeiten', 'Veröffentlichter Artikel ist für alle Mitglieder sichtbar');
pruefe($w2->artikel($a1)['offene_fassung'] === null, 'Mitglieder sehen keine fremde offene Fassung');

// ---------- Neue Fassung durch Mitglied, Eigenschaften nur Administrator ----------
$f2 = $w2->neueFassung($a1);
pruefe($w2->artikel($a1)['offene_fassung']['id'] === $f2 && $wA->artikel($a1)['offene_fassung']['id'] === $f2, 'Mitglied beginnt eine neue Fassung; sie sehen er und der Administrator');
pruefe($w1->artikel($a1)['offene_fassung'] === null, 'Die offene Fassung eines anderen Autors bleibt für Dritte verborgen');
erwarteFehler(fn() => $w1->eigenschaften($a1, $alle, $m1, 6), 'Berechtigung', 'Mitglied ändert keine Eigenschaften');
erwarteFehler(fn() => $w1->ueberholtSetzen($a1), 'Berechtigung', 'Mitglied setzt nicht auf überholt');
erwarteFehler(fn() => $w1->loeschen($a1), 'Berechtigung', 'Mitglied löscht keinen Artikel');

// ---------- Kategorie nachträglich auf „nur Administratoren“ ----------
$wA->kategorieSpeichern($alle, 'Allgemein', 'admin');
erwarteFehler(fn() => $w2->artikel($a1), 'nicht gefunden', 'Nach dem Umstellen verschwindet der Artikel sofort für Mitglieder');
erwarteFehler(fn() => $w2->neueFassung($a1), 'nicht gefunden', 'Auch neue Fassungen sind dann nicht mehr möglich');
pruefe(array_column($w2->kategorien(), 'name') === [], 'Und die Kategorie');
$wA->kategorieSpeichern($alle, 'Allgemein', 'alle');
pruefe($w2->artikel($a1)['id'] === $a1, 'Zurückgestellt: wieder sichtbar');
erwarteFehler(fn() => $wA->kategorieLoeschen($alle), 'Artikel', 'Kategorie mit Artikeln lässt sich nicht löschen');
