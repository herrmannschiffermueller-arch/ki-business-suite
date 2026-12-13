<?php
// Wissensdatenbank: Anhänge im Archiv, Text im Index, Grenzen, Rechte, Vernichtung
$pdo = Db::get();
$d = __DIR__ . '/dateien/wissen/';
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-a');
Apps::paketeSpeichern($pdo, $org, ['wissen']);
$ben = new Benutzer($pdo, $org);
$m1 = $ben->einladen(['name' => 'Mia Eins', 'email' => 'm1@wiss-a.test', 'benutzername' => 'm1-wiss-a'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$m2 = $ben->einladen(['name' => 'Max Zwei', 'email' => 'm2@wiss-a.test', 'benutzername' => 'm2-wiss-a'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wA = new Wissen($pdo, $org, $admin);
$w1 = new Wissen($pdo, $org, $m1);
$w2 = new Wissen($pdo, $org, $m2);
$arch = Archiv::fuerWissen($pdo, $org, $admin);
$idx = new WissenIndex($pdo, $org);
$kat = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$intern = $wA->kategorieSpeichern(null, 'Intern', 'admin');
$lies = fn(string $n) => (string)file_get_contents($d . $n);

// ---------- Hinzufügen ----------
$a = $w1->artikelAnlegen($kat, 'Brandschutz', 'Text', '');
$f = $w1->artikel($a)['offene_fassung']['id'];
$id = $w1->anhangInhaltHinzufuegen($f, $lies('probe.pdf'), 'Brandschutzordnung für Käufer & Co (1).pdf');
$e = $arch->finden($id, true);
pruefe($e['quelle'] === 'wissen' && $e['dokumentart'] === 'wissensunterlage' && $e['bezug_typ'] === 'wissen_artikel' && (int)$e['bezug_id'] === $a, 'Anhang im Archiv: Quelle, Dokumentart, Bezug auf den Artikel');
$liste = $w1->anhaenge($f);
pruefe(count($liste) === 1 && $liste[0]['id'] === $id && str_contains($liste[0]['name'], 'Käufer') && $liste[0]['mime'] === 'application/pdf', 'Anhang aufgelistet (Name mit Umlauten und Sonderzeichen)');
$w1->vorlegen($f);
$wA->veroeffentlichen($f);
$tr = $idx->suchen('brandschutzordnung');
pruefe(count($tr) === 1 && $tr[0]['anhang_ids'] === [$id], 'Text aus dem Anhang ist durchsuchbar, Treffer nennt den Anhang');

// ---------- Nur Entwürfe ----------
erwarteFehler(fn() => $w1->anhangInhaltHinzufuegen($f, $lies('probe.txt'), 'x.txt'), 'Entwurf', 'An veröffentlichte Fassung keine Anhänge');
erwarteFehler(fn() => $w1->anhangEntfernen($f, $id), 'Entwurf', 'Aus veröffentlichter Fassung kein Entfernen');

// ---------- Neue Fassung übernimmt Anhänge; Entfernen im Entwurf lässt die Datei, solange die alte Fassung sie hat ----------
$f2 = $w1->neueFassung($a);
pruefe(array_column($w1->anhaenge($f2), 'id') === [$id], 'Neue Fassung übernimmt den Anhang');
pruefe(count($idx->suchen('brandschutzordnung', ['entwurf'])) === 1, 'Index des Anhangs wird mit übernommen');
$w1->anhangEntfernen($f2, $id);
pruefe($w1->anhaenge($f2) === [] && $arch->finden($id, true)['status'] === 'aktiv', 'Entfernen im Entwurf: Datei bleibt, die veröffentlichte Fassung hat sie noch');
pruefe(count($idx->suchen('brandschutzordnung')) === 1 && $idx->suchen('brandschutzordnung', ['entwurf']) === [], 'Veröffentlichte Fassung findet sie weiter, der Entwurf nicht mehr');
$w1->anhangInhaltHinzufuegen($f2, $lies('probe.docx'), 'Urlaub.docx');
$w1->vorlegen($f2);
$wA->veroeffentlichen($f2);
pruefe($arch->finden($id, true)['status'] === 'aktiv', 'Alte Fassung (ersetzt) hält die Datei weiter');

// ---------- Vernichten, wenn keine Fassung mehr verweist ----------
$a3 = $w1->artikelAnlegen($kat, 'Nur Entwurf', '', '');
$f3 = $w1->artikel($a3)['offene_fassung']['id'];
$id3 = $w1->anhangInhaltHinzufuegen($f3, $lies('probe.csv'), 'Preise.csv');
$pfad = $arch->absoluterPfad($arch->finden($id3, true)['datei']);
$w1->anhangEntfernen($f3, $id3);
$e3 = $arch->finden($id3, true);
pruefe($e3['status'] === 'vernichtet' && !is_file($pfad) && in_array('vernichten', array_column($arch->protokollZu($id3), 'aktion'), true), 'Ohne Verweis: Datei sofort vernichtet, Archiv-Protokoll hält es fest');
erwarteFehler(fn() => $w1->anhangEntfernen($f3, $id3), 'nicht gefunden', 'Zweites Entfernen schlägt fehl');

// ---------- Grenzen ----------
$a4 = $w1->artikelAnlegen($kat, 'Viele', '', '');
$f4 = $w1->artikel($a4)['offene_fassung']['id'];
for ($i = 1; $i <= 20; $i++) {
    $w1->anhangInhaltHinzufuegen($f4, "Zeile $i\n", "datei$i.txt");
}
erwarteFehler(fn() => $w1->anhangInhaltHinzufuegen($f4, "x\n", 'datei21.txt'), 'höchstens 20', '21. Anhang abgelehnt');
$a5 = $w1->artikelAnlegen($kat, 'Gross', '', '');
$f5 = $w1->artikel($a5)['offene_fassung']['id'];
erwarteFehler(fn() => $w1->anhangInhaltHinzufuegen($f5, str_repeat('a', 20 * 1024 * 1024 + 1), 'gross.txt'), 'zu groß', 'Datei über 20 MB abgelehnt');
erwarteFehler(fn() => $w1->anhangInhaltHinzufuegen($f5, '<?php echo 1;', 'skript.php'), 'Format', 'Unerlaubtes Format abgelehnt');
pruefe($w1->anhaenge($f5) === [], 'Nach Ablehnung kein Anhang');
$tmp = tempnam(sys_get_temp_dir(), 'wa');
file_put_contents($tmp, $lies('probe.csv'));
$id6 = $w1->anhangHinzufuegen($f5, ['name' => 'Upload.csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)], false);
pruefe(count($w1->anhaenge($f5)) === 1 && count($idx->suchen('gartenschlauch', ['entwurf'])) === 1, 'Anhang über $_FILES-Eintrag');
@unlink($tmp);
erwarteFehler(fn() => $w1->anhangHinzufuegen($f5, null, false), 'Datei', 'Ohne Datei abgelehnt');

// ---------- Rechte ----------
erwarteFehler(fn() => $w2->anhangInhaltHinzufuegen($f5, "x\n", 'fremd.txt'), 'nicht gefunden', 'Fremder Entwurf: fremdes Mitglied sieht ihn nicht');
pruefe($w2->anhangInhalt($id)['inhalt'] === $lies('probe.pdf'), 'Anhang einer veröffentlichten Fassung: Download für alle Mitglieder');
erwarteFehler(fn() => $w2->anhangInhalt($id6), 'nicht gefunden', 'Anhang eines fremden Entwurfs: nicht sichtbar');
pruefe($w1->anhangInhalt($id6)['name'] === 'Upload.csv' && $wA->anhangInhalt($id6)['mime'] === 'text/csv', 'Autor und Administrator laden den Entwurfs-Anhang');
$aI = $wA->artikelAnlegen($intern, 'Geheim', '', '');
$fI = $wA->artikel($aI)['offene_fassung']['id'];
$idI = $wA->anhangInhaltHinzufuegen($fI, $lies('probe.txt'), 'geheim.txt');
$wA->veroeffentlichen($fI);
erwarteFehler(fn() => $w2->anhangInhalt($idI), 'nicht gefunden', 'Anhang aus Kategorie „nur Administratoren“: Mitglied bekommt ihn nicht');
pruefe($wA->anhangInhalt($idI)['name'] === 'geheim.txt', 'Administrator schon');

// ---------- Mandanten ----------
[$org2, $admin2] = testOrg($pdo, 'wiss-a2');
$wF = new Wissen($pdo, $org2, $admin2);
erwarteFehler(fn() => $wF->anhangInhalt($id), 'nicht gefunden', 'Andere Organisation bekommt den Anhang nicht');
