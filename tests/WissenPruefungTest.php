<?php
// Wissensdatenbank: Prüf-Rhythmus, „Zu prüfen“, Zähler, Freigabeliste
$pdo = Db::get();
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-p');
Apps::paketeSpeichern($pdo, $org, ['wissen']);
$ben = new Benutzer($pdo, $org);
$m1 = $ben->einladen(['name' => 'Mia Eins', 'email' => 'm1@wiss-p.test', 'benutzername' => 'm1-wiss-p'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$m2 = $ben->einladen(['name' => 'Max Zwei', 'email' => 'm2@wiss-p.test', 'benutzername' => 'm2-wiss-p'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wA = new Wissen($pdo, $org, $admin);
$w1 = new Wissen($pdo, $org, $m1);
$w2 = new Wissen($pdo, $org, $m2);
$kat = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$intern = $wA->kategorieSpeichern(null, 'Intern', 'admin');
$neu = function (Wissen $w, int $k, string $titel) use ($wA): int {
    $a = $w->artikelAnlegen($k, $titel, 'Text', '');
    $wA->veroeffentlichen($w->artikel($a)['offene_fassung']['id']);
    return $a;
};
$a1 = $neu($w1, $kat, 'Prüfartikel');
$a2 = $neu($w1, $kat, 'Ohne Rhythmus');
$aI = $neu($wA, $intern, 'Interner Prüfartikel');

// ---------- Eigenschaften ----------
erwarteFehler(fn() => $w1->eigenschaften($a1, $kat, $m1, 6), 'Berechtigung', 'Mitglied ändert keine Eigenschaften');
erwarteFehler(fn() => $wA->eigenschaften($a1, $kat, $m1, 5), 'Rhythmus', 'Ungültiger Rhythmus abgelehnt');
erwarteFehler(fn() => $wA->eigenschaften($a1, $kat, 999999, 6), 'Prüfer', 'Prüfer aus anderer Organisation oder unbekannt abgelehnt');
erwarteFehler(fn() => $wA->eigenschaften($a1, 999999, $m1, 6), 'Kategorie', 'Unbekannte Kategorie abgelehnt');
$wA->eigenschaften($a1, $kat, $m1, 6);
$x = $wA->artikel($a1);
pruefe($x['pruefer_id'] === $m1 && $x['pruef_monate'] === 6 && $x['naechste_pruefung'] === date('Y-m-d', strtotime('+6 months')), 'Rhythmus 6 Monate: nächste Prüfung in 6 Monaten');
$wA->eigenschaften($aI, $intern, $m1, 3);
$wA->eigenschaften($a2, $kat, $m1, 0);
pruefe($wA->artikel($a2)['naechste_pruefung'] === null, 'Rhythmus 0: nie fällig');
$wA->eigenschaften($a2, $intern, null, 0);
pruefe($wA->artikel($a2)['kategorie'] === 'Intern', 'Kategorie wechselbar');
$wA->eigenschaften($a2, $kat, null, 0);

// ---------- Fälligkeit ----------
pruefe($wA->zuPruefen() === [] && $w1->zuPruefen() === [], 'Noch nichts fällig');
$pdo->prepare("UPDATE kbs_wissen_artikel SET naechste_pruefung = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id IN (?, ?)")->execute([$a1, $aI]);
pruefe(array_column($wA->zuPruefen(), 'artikel_id') === [$a1, $aI] || count($wA->zuPruefen()) === 2, 'Administrator sieht alle fälligen');
pruefe(array_column($w1->zuPruefen(), 'artikel_id') === [$a1], 'Prüfer sieht den eigenen fälligen Artikel, nicht den aus „nur Administratoren“');
pruefe($w2->zuPruefen() === [], 'Andere Mitglieder sehen keine Prüfungen');
pruefe($w1->zaehler() === ['freigabe' => 0, 'pruefen' => 1] && $wA->zaehler() === ['freigabe' => 0, 'pruefen' => 2] && $w2->zaehler() === ['freigabe' => 0, 'pruefen' => 0], 'Zähler');
$z = $wA->zuPruefen()[0];
pruefe(isset($z['nummer_text'], $z['titel'], $z['kategorie'], $z['naechste_pruefung'], $z['pruefer_name']), 'Zeile der Prüfliste hat Nummer, Titel, Kategorie, Datum und Prüfer');

// ---------- Bestätigen ----------
erwarteFehler(fn() => $w2->pruefungBestaetigen($a1), 'Berechtigung', 'Fremdes Mitglied bestätigt nicht');
$fassungen = count($wA->fassungen($a1));
$w1->pruefungBestaetigen($a1);
pruefe($wA->artikel($a1)['naechste_pruefung'] === date('Y-m-d', strtotime('+6 months')) && count($wA->fassungen($a1)) === $fassungen, 'Bestätigung verschiebt das Datum ohne neue Fassung');
pruefe(array_column($w1->zuPruefen(), 'artikel_id') === [], 'Danach nicht mehr fällig');
$wA->pruefungBestaetigen($aI);
pruefe($wA->zuPruefen() === [] && in_array('geprueft', array_column($wA->protokoll($a1), 'aktion'), true), 'Administrator bestätigt jeden; Protokoll „geprüft“');
erwarteFehler(fn() => $wA->pruefungBestaetigen($a2), 'Rhythmus', 'Ohne Rhythmus nichts zu bestätigen');

// ---------- Neue Veröffentlichung setzt den Rhythmus neu ----------
$pdo->prepare("UPDATE kbs_wissen_artikel SET naechste_pruefung = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id = ?")->execute([$a1]);
$f = $w1->neueFassung($a1);
$w1->vorlegen($f);
$wA->veroeffentlichen($f);
pruefe($wA->artikel($a1)['naechste_pruefung'] === date('Y-m-d', strtotime('+6 months')), 'Veröffentlichen beginnt den Rhythmus neu');

// ---------- Freigabeliste ----------
$aV = $w1->artikelAnlegen($kat, 'Zur Freigabe', 'Text', '');
$fV = $w1->artikel($aV)['offene_fassung']['id'];
pruefe($wA->zurFreigabe() === [], 'Ein Entwurf ist noch nicht vorgelegt');
$w1->vorlegen($fV);
$fl = $wA->zurFreigabe();
pruefe(count($fl) === 1 && $fl[0]['artikel_id'] === $aV && $fl[0]['fassung_id'] === $fV && $fl[0]['titel'] === 'Zur Freigabe' && $fl[0]['autor_name'] === 'Mia Eins' && $fl[0]['neu'] === true, 'Vorgelegter Entwurf in der Freigabeliste');
pruefe($w1->zurFreigabe() === [] && $w1->zaehler()['freigabe'] === 0 && $wA->zaehler()['freigabe'] === 1, 'Mitglieder sehen die Freigabeliste nicht; Zähler für Administratoren');
$wA->veroeffentlichen($fV);
pruefe($wA->zurFreigabe() === [], 'Nach dem Veröffentlichen verschwindet der Eintrag');

// ---------- Mandanten ----------
[$org2, $admin2] = testOrg($pdo, 'wiss-p2');
Apps::paketeSpeichern($pdo, $org2, ['wissen']);
$wF = new Wissen($pdo, $org2, $admin2);
pruefe($wF->zuPruefen() === [] && $wF->zurFreigabe() === [] && $wF->zaehler() === ['freigabe' => 0, 'pruefen' => 0], 'Andere Organisation: keine Fälligkeiten');
