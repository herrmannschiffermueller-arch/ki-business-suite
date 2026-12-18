<?php
// Dokumentensuche: Abschnittssuche mit Rechteprüfung (Dokumente und veröffentlichte Artikel), Präfix, ODER, Mandantentrennung
$pdo = Db::get();
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-s');
Apps::paketeSpeichern($pdo, $org, ['komplett']);
[$org2, $admin2] = testOrg($pdo, 'wiss-s2');
Apps::paketeSpeichern($pdo, $org2, ['komplett']);
$ben = new Benutzer($pdo, $org);
$mitglied = $ben->einladen(['name' => 'Mia Eins', 'email' => 'm1@wiss-s.test', 'benutzername' => 'm1-wiss-s'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wA = new Wissen($pdo, $org, $admin);
$wM = new Wissen($pdo, $org, $mitglied);
$dA = new WissenDokumente($pdo, $org, $admin);
$dM = new WissenDokumente($pdo, $org, $mitglied);
$dF = new WissenDokumente($pdo, $org2, $admin2);
$alle = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$intern = $wA->kategorieSpeichern(null, 'Intern', 'admin');
$personal = $wA->kategorieSpeichern(null, 'Personal', 'app', 'personal');
$datei = function (string $name, string $inhalt): array {
    $tmp = tempnam(sys_get_temp_dir(), 'kbsdok');
    file_put_contents($tmp, $inhalt);
    return ['name' => $name, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($inhalt)];
};
$hinein = fn(int $kat, string $name, string $text) => $dA->hinzufuegen($kat, $datei($name, $text), false);
$d1 = $hinein($alle, 'reklamation.txt', 'Die Reklamation eines Kunden wird innerhalb von drei Tagen beantwortet. Zuständig ist der Vertrieb.');
$d2 = $hinein($intern, 'gehalt.txt', 'Gehaltsverhandlung: Das Zielgehalt der Geschäftsführung bleibt vertraulich.');
$d3 = $hinein($personal, 'urlaub.txt', 'Urlaubsregelung: Resturlaub verfällt zum 31. März des Folgejahres.');
$d4 = $hinein($alle, 'reise.txt', 'Reisekosten werden monatlich abgerechnet. Belege sind beizufügen.');
$dA->verarbeiten();
$titel = fn(array $t) => array_column($t, 'titel');

// ---------- Rechte ----------
$a = $dA->abschnitteSuchen('Reklamation');
pruefe(count($a) === 1 && $a[0]['titel'] === 'reklamation.txt' && $a[0]['quelle'] === 'dokument' && $a[0]['dokument_id'] === $d1 && str_contains($a[0]['text'], 'drei Tagen'), 'Administrator findet das Dokument samt Text und Titel');
pruefe(count($dA->abschnitteSuchen('Gehaltsverhandlung')) === 1, 'Administrator findet Dokumente aus „nur Administratoren“');
pruefe($dM->abschnitteSuchen('Gehaltsverhandlung') === [] && $dM->abschnitteSuchen('Zielgehalt') === [], 'Mitglied findet nichts aus „nur Administratoren“');
pruefe($titel($dM->abschnitteSuchen('Resturlaub')) === ['urlaub.txt'], 'Mitglied mit der App findet Dokumente der App-Kategorie');
$pdo->prepare("UPDATE kbs_benutzer SET apps_gesperrt = 'personal' WHERE id = ?")->execute([$mitglied]);
pruefe($dM->abschnitteSuchen('Resturlaub') === [], 'Mitglied ohne die App findet nichts mehr daraus');
$pdo->prepare("UPDATE kbs_benutzer SET apps_gesperrt = '' WHERE id = ?")->execute([$mitglied]);
$dA->kategorieAendern($d1, $intern);
pruefe($dM->abschnitteSuchen('Reklamation') === [] && count($dA->abschnitteSuchen('Reklamation')) === 1, 'Kategoriewechsel wirkt sofort auf die Suche');
$dA->kategorieAendern($d1, $alle);

// ---------- Wortsuche ----------
pruefe(count($dA->abschnitteSuchen('Reklam')) === 1, 'Präfix: „Reklam“ findet „Reklamation“');
$a = $dA->abschnitteSuchen('Wie werden Reisekosten oder Reklamation behandelt?');
pruefe(count($a) === 2, 'ODER: jedes Wort genügt');
$d5 = $hinein($alle, 'kurz.txt', 'Reklamation: siehe Anweisung.');
$dA->verarbeiten();
$a = $dA->abschnitteSuchen('Reklamation Kunden Vertrieb');
pruefe(count($a) === 2 && $a[0]['dokument_id'] === $d1 && $a[0]['rang'] > $a[1]['rang'], 'Mehr getroffene Wörter ranken höher');
$dA->entfernen($d5);
pruefe($dA->abschnitteSuchen('und die der') === [] && $dA->abschnitteSuchen('') === [], 'Nur Füllwörter oder leer: keine Treffer');
pruefe($dA->abschnitteSuchen('Quatschwort') === [], 'Unbekanntes Wort: keine Treffer');
pruefe(count($dA->abschnitteSuchen('Reisekosten Reklamation Urlaub Gehalt', 2)) === 2, 'Limit gilt');

// ---------- Status und Archiv ----------
$wartend = $hinein($alle, 'neu.txt', 'Blaupause für Zukunftsprojekte');
pruefe($dA->abschnitteSuchen('Blaupause') === [], 'Noch nicht gelesene Dokumente werden nicht gefunden');
$dA->entfernen($d4);
pruefe($dA->abschnitteSuchen('Reisekosten') === [], 'Entfernte Dokumente werden nicht gefunden');

// ---------- Artikel ----------
$art = $wA->artikelAnlegen($alle, 'Brandschutzordnung', 'Fluchtwege müssen jederzeit frei bleiben. Feuerlöscher werden jährlich geprüft.', 'brandschutz');
$fa = $wA->artikel($art)['offene_fassung']['id'];
pruefe($dA->abschnitteSuchen('Fluchtwege') === [], 'Entwurf eines Artikels wird nicht gefunden');
$wA->veroeffentlichen($fa);
$t = $dA->abschnitteSuchen('Fluchtwege Feuerlöscher');
pruefe(count($t) === 1 && $t[0]['quelle'] === 'artikel' && $t[0]['artikel_id'] === $art && $t[0]['fassung_id'] === $fa && $t[0]['titel'] === 'Brandschutzordnung' && $t[0]['seite'] === null, 'Veröffentlichter Artikel wird gefunden (Quelle Artikel, Titel)');
pruefe(count($dM->abschnitteSuchen('Fluchtwege')) === 1, 'Mitglied findet veröffentlichte Artikel aus Kategorien für alle');
pruefe(count($dA->abschnitteSuchen('Brandschutzordnung')) === 1, 'Auch der Titel ist durchsuchbar');
$roh = $pdo->query("SELECT CONCAT('#', `text`) FROM kbs_wissen_abschnitte WHERE fassung_id = $fa")->fetchColumn();
pruefe(Tresor::istVerschluesselt(substr((string)$roh, 1)), 'Artikelabschnitte verschlüsselt');
$intArt = $wA->artikelAnlegen($intern, 'Notfallplan Geschäftsführung', 'Zugangscodes liegen im Tresor.', '');
$wA->veroeffentlichen($wA->artikel($intArt)['offene_fassung']['id']);
pruefe(count($dA->abschnitteSuchen('Zugangscodes')) === 1 && $dM->abschnitteSuchen('Zugangscodes') === [], 'Artikel aus „nur Administratoren“: Mitglied findet nichts');

// Neue Fassung: Entwurf unsichtbar, bis veröffentlicht; die alte wird ersetzt
$fa2 = $wA->neueFassung($art);
$wA->entwurfSpeichern($fa2, 'Brandschutzordnung', 'Rauchmelder werden halbjährlich getestet.', 'brandschutz', '', (string)$wA->fassung($fa2)['stand']);
pruefe(count($dA->abschnitteSuchen('Fluchtwege')) === 1 && $dA->abschnitteSuchen('Rauchmelder') === [], 'Offene Fassung ändert die Suche nicht');
$wA->veroeffentlichen($fa2);
pruefe($dA->abschnitteSuchen('Fluchtwege') === [] && count($dA->abschnitteSuchen('Rauchmelder')) === 1, 'Ersetzte Fassung verschwindet, neue wird gefunden');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_abschnitte WHERE fassung_id = $fa")->fetchColumn() === 0, 'Abschnitte der ersetzten Fassung entfernt');
$wA->ueberholtSetzen($art);
pruefe($dA->abschnitteSuchen('Rauchmelder') === [], 'Überholter Artikel wird nicht gefunden');

// Löschen
$wA->loeschen($intArt);
pruefe($dA->abschnitteSuchen('Zugangscodes') === [] && (int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_abschnitt_index WHERE org_id = $org AND abschnitt_id NOT IN (SELECT id FROM kbs_wissen_abschnitte)")->fetchColumn() === 0, 'Gelöschter Artikel: keine Treffer, kein verwaister Index');

// Nachholen für früher veröffentlichte Artikel
$alt = $wA->artikelAnlegen($alle, 'Altartikel', 'Garagenordnung seit jeher gültig.', '');
$fl = $wA->artikel($alt)['offene_fassung']['id'];
$wA->veroeffentlichen($fl);
$pdo->exec("DELETE ix FROM kbs_wissen_abschnitt_index ix JOIN kbs_wissen_abschnitte a ON a.id = ix.abschnitt_id WHERE a.fassung_id = $fl");
$pdo->exec("DELETE FROM kbs_wissen_abschnitte WHERE fassung_id = $fl");
pruefe($dA->abschnitteSuchen('Garagenordnung') === [], 'Ohne Abschnitte nicht gefunden');
$dA->verarbeiten();
pruefe(count($dA->abschnitteSuchen('Garagenordnung')) === 1, 'Nachholen beim Verarbeiten schneidet früher veröffentlichte Artikel');
erwarteFehler(fn() => $wM->abschnitteNachholen(), 'Berechtigung', 'Nachholen nur für Administratoren');

// ---------- Mandanten ----------
pruefe($dF->abschnitteSuchen('Reklamation') === [] && $dF->abschnitteSuchen('Garagenordnung') === [], 'Andere Organisation findet nichts');
$kF = (new Wissen($pdo, $org2, $admin2))->kategorieSpeichern(null, 'Allgemein', 'alle');
$dF->hinzufuegen($kF, $datei('fremd.txt', 'Reklamation bei der Firma Fremd wird sofort bearbeitet.'), false);
$dF->verarbeiten();
$a = $dA->abschnitteSuchen('Reklamation');
$f = $dF->abschnitteSuchen('Reklamation');
pruefe(count($a) === 1 && count($f) === 1 && $a[0]['titel'] === 'reklamation.txt' && $f[0]['titel'] === 'fremd.txt', 'Jede Organisation findet nur die eigenen Abschnitte');
$dF->abschnitteSuchen('Reklamation');
$pdo->prepare('DELETE FROM kbs_organisationen WHERE id IN (?, ?)')->execute([$org, $org2]);
