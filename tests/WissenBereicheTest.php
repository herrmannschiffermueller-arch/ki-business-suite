<?php
// Wissensdatenbank: Bereiche – Kategorien, die nur Nutzer einer App sehen (Sichtbarkeit „app“), Mandantentrennung
$pdo = Db::get();
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-b');
Apps::paketeSpeichern($pdo, $org, ['komplett']);
[$org2, $admin2] = testOrg($pdo, 'wiss-b2');
Apps::paketeSpeichern($pdo, $org2, ['komplett']);
$ben = new Benutzer($pdo, $org);
$mitApp = $ben->einladen(['name' => 'Mia Eins', 'email' => 'm1@wiss-b.test', 'benutzername' => 'm1-wiss-b'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$ohneApp = $ben->einladen(['name' => 'Max Zwei', 'email' => 'm2@wiss-b.test', 'benutzername' => 'm2-wiss-b'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$pdo->prepare("UPDATE kbs_benutzer SET apps_gesperrt = 'personal' WHERE id = ?")->execute([$ohneApp]);
$wA = new Wissen($pdo, $org, $admin);
$w1 = new Wissen($pdo, $org, $mitApp);
$w2 = new Wissen($pdo, $org, $ohneApp);
$wF = new Wissen($pdo, $org2, $admin2);

// ---------- Anlegen und Prüfen ----------
$alle = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$personal = $wA->kategorieSpeichern(null, 'Personal', 'app', 'personal');
erwarteFehler(fn() => $wA->kategorieSpeichern(null, 'X', 'app'), 'App', 'Sichtbarkeit „app“ ohne App abgelehnt');
erwarteFehler(fn() => $wA->kategorieSpeichern(null, 'X', 'app', 'gibtesnicht'), 'App', 'Unbekannte App abgelehnt');
erwarteFehler(fn() => $wA->kategorieSpeichern(null, 'X', 'app', 'wissen'), 'App', 'Die Wissensdatenbank selbst ist keine Bereichs-App');
erwarteFehler(fn() => $w1->kategorieSpeichern(null, 'X', 'app', 'personal'), 'Berechtigung', 'Mitglied legt keinen Bereich an');
$zeile = $pdo->query("SELECT sichtbarkeit, sichtbar_app FROM kbs_wissen_kategorien WHERE id = $personal")->fetch();
pruefe($zeile['sichtbarkeit'] === 'app' && $zeile['sichtbar_app'] === 'personal', 'Bereich mit App gespeichert');
$zeile = $pdo->query("SELECT sichtbar_app FROM kbs_wissen_kategorien WHERE id = $alle")->fetch();
pruefe($zeile['sichtbar_app'] === null, 'Kategorie „für alle“ hat keine App');

// ---------- Sichtbarkeit ----------
pruefe(array_values($wA->sichtbareKategorien()) === ['Allgemein', 'Personal'] || array_values($wA->sichtbareKategorien()) === ['Personal', 'Allgemein'], 'Administrator sieht alle Bereiche');
pruefe(array_keys($w1->sichtbareKategorien()) === [$alle, $personal] || array_keys($w1->sichtbareKategorien()) === [$personal, $alle], 'Mitglied mit der App sieht den Bereich');
pruefe(array_keys($w2->sichtbareKategorien()) === [$alle], 'Mitglied ohne die App sieht den Bereich nicht');
pruefe($wF->sichtbareKategorien() === [], 'Andere Organisation sieht keine Bereiche');
pruefe(count(array_filter($w1->kategorien(), fn($k) => $k['sichtbar_app'] === 'personal')) === 1, 'kategorien() liefert die App der Kategorie');

// ---------- Artikel im Bereich ----------
$aId = $wA->artikelAnlegen($personal, 'Gehaltsbänder', 'Vertraulich zur Reklamation Lohn', 'gehalt');
$wA->veroeffentlichen($wA->artikel($aId)['offene_fassung']['id']);
pruefe(($w1->artikel($aId)['veroeffentlichte_fassung']['titel'] ?? '') === 'Gehaltsbänder', 'Mitglied mit der App öffnet den Artikel');
erwarteFehler(fn() => $w2->artikel($aId), 'nicht gefunden', 'Mitglied ohne die App öffnet den Artikel nicht');
erwarteFehler(fn() => $wF->artikel($aId), 'nicht gefunden', 'Andere Organisation öffnet den Artikel nicht');
pruefe(count($w1->suchen('Gehaltsbänder')['treffer']) === 1, 'Suche: Mitglied mit der App findet den Artikel');
pruefe($w2->suchen('Gehaltsbänder')['treffer'] === [], 'Suche: Mitglied ohne die App findet den Artikel nicht');
pruefe($wF->suchen('Gehaltsbänder')['treffer'] === [], 'Suche: andere Organisation findet den Artikel nicht');
erwarteFehler(fn() => $w2->artikelAnlegen($personal, 'Eingeschleust', 'Text', ''), 'nicht gefunden', 'Mitglied ohne die App legt im Bereich nichts an');

// ---------- Wechsel der Sichtbarkeit ----------
$wA->kategorieSpeichern($personal, 'Personal', 'admin');
pruefe(array_keys($w1->sichtbareKategorien()) === [$alle], 'Nach „nur Administratoren“ sieht auch das Mitglied mit der App den Bereich nicht');
$zeile = $pdo->query("SELECT sichtbar_app FROM kbs_wissen_kategorien WHERE id = $personal")->fetch();
pruefe($zeile['sichtbar_app'] === null, 'Beim Wechsel zurück wird die App gelöscht');
$wA->kategorieSpeichern($personal, 'Personal', 'app', 'personal');
$pdo->prepare("UPDATE kbs_benutzer SET apps_gesperrt = '' WHERE id = ?")->execute([$ohneApp]);
$w2neu = new Wissen($pdo, $org, $ohneApp);
pruefe(isset($w2neu->sichtbareKategorien()[$personal]), 'Wird die App freigegeben, sieht das Mitglied den Bereich');

// ---------- Prüfer sieht nur sichtbare Bereiche ----------
$pdo->prepare("UPDATE kbs_benutzer SET apps_gesperrt = 'personal' WHERE id = ?")->execute([$ohneApp]);
$pdo->prepare("UPDATE kbs_wissen_artikel SET pruefer_id = ?, pruef_monate = 1, naechste_pruefung = '2000-01-01' WHERE id = ? AND org_id = ?")->execute([$ohneApp, $aId, $org]);
$w2alt = new Wissen($pdo, $org, $ohneApp);
pruefe($w2alt->zaehler()['pruefen'] === 0, 'Prüfer ohne die App bekommt den Artikel des Bereichs nicht zur Prüfung');
$pdo->prepare("UPDATE kbs_wissen_artikel SET pruefer_id = ? WHERE id = ? AND org_id = ?")->execute([$mitApp, $aId, $org]);
pruefe($w1->zaehler()['pruefen'] === 1, 'Prüfer mit der App bekommt den Artikel des Bereichs zur Prüfung');
