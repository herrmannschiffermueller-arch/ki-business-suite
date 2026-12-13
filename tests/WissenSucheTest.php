<?php
// Wissensdatenbank: Suche mit Rechten, Rangfolge, Filter, Auszug, Seiten, Überholt, Wiederherstellen, Löschen, Verweise
$pdo = Db::get();
$d = __DIR__ . '/dateien/wissen/';
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-s');
Apps::paketeSpeichern($pdo, $org, ['wissen']);
$ben = new Benutzer($pdo, $org);
$m1 = $ben->einladen(['name' => 'Mia Eins', 'email' => 'm1@wiss-s.test', 'benutzername' => 'm1-wiss-s'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$m2 = $ben->einladen(['name' => 'Max Zwei', 'email' => 'm2@wiss-s.test', 'benutzername' => 'm2-wiss-s'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wA = new Wissen($pdo, $org, $admin);
$w1 = new Wissen($pdo, $org, $m1);
$w2 = new Wissen($pdo, $org, $m2);
$arch = Archiv::fuerWissen($pdo, $org, $admin);
$alle = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$intern = $wA->kategorieSpeichern(null, 'Intern', 'admin');
$veroeff = function (Wissen $autor, int $kat, string $titel, string $text, string $tags = '') use ($wA): array {
    $a = $autor->artikelAnlegen($kat, $titel, $text, $tags);
    $f = $autor->artikel($a)['offene_fassung']['id'];
    $wA->veroeffentlichen($f);
    return [$a, $f];
};
$ids = fn(array $r) => array_column($r['treffer'], 'artikel_id');

[$aTitel] = $veroeff($w1, $alle, 'Reklamation bearbeiten', 'So läuft es ab.', 'kunde');
[$aText] = $veroeff($w1, $alle, 'Allgemeines', 'Bei einer Reklamation <b>immer</b> den Kunden anrufen & dokumentieren. Siehe auch Rückerstattung.', 'tipps');
[$aGeheim] = $veroeff($wA, $intern, 'Reklamation Geheim', 'Nur intern');

// ---------- Rangfolge, Felder, Auszug ----------
$r = $w2->suchen('reklamation');
pruefe($ids($r) === [$aTitel, $aText] && $r['gesamt'] === 2, 'Titeltreffer vor Texttreffer; Mitglied findet nichts aus „nur Administratoren“');
$t = $r['treffer'][1];
pruefe(array_keys($t) === ['artikel_id', 'fassung_id', 'nummer', 'nummer_text', 'titel', 'kategorie_id', 'kategorie', 'status', 'punkte', 'auszug', 'anhang_treffer'] && $t['nummer_text'] === 'W-0002' && $t['kategorie'] === 'Allgemein', 'Trefferfelder');
pruefe(str_contains($t['auszug'], '<mark>Reklamation</mark>') && !str_contains($t['auszug'], '<b>') && str_contains($t['auszug'], '&lt;b&gt;') && str_contains($t['auszug'], '&amp;'), 'Auszug: Suchwort markiert, Artikeltext maskiert');
pruefe(str_contains($w2->suchen('ruckerstattung')['treffer'][0]['auszug'], '<mark>Rückerstattung</mark>'), 'Auszug markiert auch Umlaut-Schreibungen');
pruefe($ids($wA->suchen('reklamation')) === [$aTitel, $aGeheim, $aText] || count($wA->suchen('reklamation')['treffer']) === 3, 'Administrator findet auch Artikel aus „nur Administratoren“');
pruefe($ids($w2->suchen('reklam')) === [$aTitel, $aText], 'Präfix');
pruefe($ids($w2->suchen('reklamation kunden')) === [$aText], 'Mehrere Wörter: UND');
pruefe($w2->suchen('gibtsnicht') === ['treffer' => [], 'gesamt' => 0], 'Kein Treffer');
erwarteFehler(fn() => $w2->suchen('a'), 'zwei Zeichen', 'Zu kurzer Begriff');

// ---------- Rechte: Umstellen der Kategorie wirkt sofort ----------
$wA->kategorieSpeichern($alle, 'Allgemein', 'admin');
pruefe($w2->suchen('reklamation') === ['treffer' => [], 'gesamt' => 0], 'Nach Umstellen auf „nur Administratoren“ findet das Mitglied sofort nichts mehr');
$wA->kategorieSpeichern($alle, 'Allgemein', 'alle');
pruefe(count($w2->suchen('reklamation')['treffer']) === 2, 'Nach Zurückstellen wieder');

// ---------- Filter ----------
$wA->kategorieSpeichern(null, 'Zweite', 'alle');
pruefe($ids($w2->suchen('reklamation', ['kategorie' => $alle])) === [$aTitel, $aText] && $w2->suchen('reklamation', ['kategorie' => $intern])['gesamt'] === 0, 'Kategorie-Filter, auch mit unsichtbarer Kategorie');
pruefe($ids($w2->suchen('reklamation', ['schlagwort' => 'Tipps'])) === [$aText], 'Schlagwort-Filter');

// ---------- Entwürfe ----------
$aE = $w1->artikelAnlegen($alle, 'Reklamation Entwurf', 'x', '');
pruefe(!in_array($aE, $ids($w2->suchen('reklamation')), true) && !in_array($aE, $ids($w1->suchen('reklamation')), true), 'Entwürfe standardmäßig nicht gefunden');
pruefe(in_array($aE, $ids($w1->suchen('reklamation', ['zustaende' => ['veroeffentlicht', 'entwurf']])), true), 'Autor findet den eigenen Entwurf mit Filter');
pruefe(!in_array($aE, $ids($w2->suchen('reklamation', ['zustaende' => ['veroeffentlicht', 'entwurf']])), true), 'Fremde Entwürfe nie für Mitglieder');
pruefe(in_array($aE, $ids($wA->suchen('reklamation', ['zustaende' => ['veroeffentlicht', 'entwurf']])), true), 'Administrator findet alle Entwürfe mit Filter');

// ---------- Überholt, Wiederherstellen ----------
erwarteFehler(fn() => $w1->ueberholtSetzen($aText), 'Berechtigung', 'Mitglied setzt nicht auf überholt');
$wA->ueberholtSetzen($aText);
pruefe(!in_array($aText, $ids($w2->suchen('reklamation')), true) && in_array($aText, $ids($w2->suchen('reklamation', ['zustaende' => ['veroeffentlicht', 'ueberholt']])), true), 'Überholte Artikel nur mit Filter');
pruefe($w2->artikel($aText)['status'] === 'ueberholt', 'Überholter Artikel bleibt lesbar');
$fAlt = $w2->artikel($aText)['veroeffentlichte_fassung']['id'];
erwarteFehler(fn() => $w1->wiederherstellen($aText, $fAlt), 'Berechtigung', 'Mitglied stellt nicht wieder her');
$neu = $wA->wiederherstellen($aText, $fAlt);
pruefe($wA->fassung($neu)['zustand'] === 'entwurf' && $wA->artikel($aText)['offene_fassung']['id'] === $neu && $wA->artikel($aText)['status'] === 'ueberholt', 'Wiederherstellen aus „überholt“: neuer Entwurf');
$wA->veroeffentlichen($neu);
pruefe($wA->artikel($aText)['status'] === 'veroeffentlicht' && in_array($aText, $ids($w2->suchen('reklamation')), true), 'Veröffentlichen macht den Artikel wieder auffindbar');
$alt = $wA->fassungen($aTitel);
$neu2 = $wA->wiederherstellen($aTitel, $alt[0]['id']);
pruefe($wA->fassung($neu2)['titel'] === 'Reklamation bearbeiten', 'Wiederherstellen einer Fassung des veröffentlichten Artikels');
erwarteFehler(fn() => $wA->wiederherstellen($aTitel, $alt[0]['id']), 'offenen Entwurf', 'Mit offenem Entwurf kein zweiter');
$wA->verwerfen($neu2);

// ---------- Anhänge in den Treffern ----------
$aAn = $w1->artikelAnlegen($alle, 'Formulare', 'Sammlung', '');
$fAn = $w1->artikel($aAn)['offene_fassung']['id'];
$idAn = $w1->anhangInhaltHinzufuegen($fAn, (string)file_get_contents($d . 'probe.pdf'), 'Brandschutz ü.pdf');
$wA->veroeffentlichen($fAn);
$rAn = $w2->suchen('brandschutzordnung');
pruefe($ids($rAn) === [$aAn] && $rAn['treffer'][0]['anhang_treffer'] === ['Brandschutz ü.pdf'], 'Anhangstreffer nennt den Dateinamen');

// ---------- Ohne Begriff, Seiten, Sortierung ----------
$liste = $w2->suchen('');
pruefe($liste['gesamt'] === 3 && !in_array($aGeheim, $ids($liste), true) && $liste['treffer'][0]['auszug'] !== null, 'Ohne Begriff: Liste der sichtbaren veröffentlichten Artikel');
for ($i = 1; $i <= 25; $i++) {
    $veroeff($wA, $alle, "Massenartikel $i", "Inhalt $i", 'masse');
}
$s1 = $w2->suchen('masse');
$s2 = $w2->suchen('masse', [], 2);
pruefe($s1['gesamt'] === 25 && count($s1['treffer']) === 20 && count($s2['treffer']) === 5 && $w2->suchen('masse', [], 9)['treffer'] === [], 'Seitengröße 20, Gesamtzahl, Seite hinter dem Ende leer');
pruefe(count(array_intersect($ids($s1), $ids($s2))) === 0, 'Seiten überschneiden sich nicht');
pruefe($w2->suchen('masse', [], 1, 'neueste')['treffer'][0]['titel'] === 'Massenartikel 25', 'Sortierung „neueste“');

// ---------- Verweise ----------
$wB = $veroeff($wA, $alle, 'Verweist', 'Siehe [[' . $wA->artikel($aTitel)['nummer_text'] . ']] und [[' . $wA->artikel($aGeheim)['nummer_text'] . ']].');
$v = $w2->verweise($wB[0]);
pruefe(array_column($v['aus'], 'artikel_id') === [$aTitel] && $v['ein'] === [], 'Verweise „aus“: unsichtbare Artikel fehlen');
pruefe(array_column($w2->verweise($aTitel)['ein'], 'artikel_id') === [$wB[0]], 'Verweise „ein“: wer auf diesen Artikel zeigt');
pruefe(count($wA->verweise($wB[0])['aus']) === 2, 'Administrator sieht auch den Verweis auf „nur Administratoren“');

// ---------- Löschen ----------
erwarteFehler(fn() => $w1->loeschen($aAn), 'Berechtigung', 'Mitglied löscht nicht');
$pfad = $arch->absoluterPfad($arch->finden($idAn, true)['datei']);
$wA->loeschen($aAn);
pruefe($w2->suchen('brandschutzordnung')['gesamt'] === 0, 'Gelöschter Artikel nicht mehr auffindbar');
pruefe($arch->finden($idAn, true)['status'] === 'vernichtet' && !is_file($pfad), 'Archiv-Datei sofort vernichtet');
erwarteFehler(fn() => $wA->artikel($aAn), 'nicht gefunden', 'Artikel weg');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_fassungen WHERE artikel_id = $aAn")->fetchColumn() === 0 && (int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_index WHERE org_id = $org AND fassung_id = $fAn")->fetchColumn() === 0, 'Fassungen und Index gelöscht');
pruefe(in_array('geloescht', array_column($pdo->query("SELECT aktion FROM kbs_wissen_protokoll WHERE org_id = $org AND artikel_nummer = 5")->fetchAll(), 'aktion'), true), 'Protokoll „gelöscht“ mit Nummer');

// ---------- Mandanten ----------
[$org2, $admin2] = testOrg($pdo, 'wiss-s2');
Apps::paketeSpeichern($pdo, $org2, ['wissen']);
$wF = new Wissen($pdo, $org2, $admin2);
pruefe($wF->suchen('reklamation')['gesamt'] === 0 && $wF->suchen('')['gesamt'] === 0, 'Andere Organisation findet nichts');
erwarteFehler(fn() => $wF->artikel($aTitel), 'nicht gefunden', 'Artikel einer anderen Organisation nicht lesbar');
