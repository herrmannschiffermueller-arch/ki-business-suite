<?php
// Datensicherung beim Abmelden und Zurückspielen
$pdo = Db::get();
[$o1, $admin1] = testOrg($pdo, 'sich-1');
[$o2] = testOrg($pdo, 'sich-2');
$k1 = new Kontakte($pdo, $o1);
$k2 = new Kontakte($pdo, $o2);
$firma = fn(string $name) => ['typ' => 'firma', 'firmenname' => $name];
$a = $k1->speichern(null, $firma('Alpha AG'));
$fremd = $k2->speichern(null, $firma('Fremde KG'));
$roh = function (string $sql) use ($pdo): mixed {
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    $wert = $pdo->query($sql)->fetchColumn();
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TresorStatement::class]);
    return $wert;
};
$rohName = $roh("SELECT firmenname FROM kbs_kontakte WHERE id = $a");

// Zuordnung aller Tabellen
$alle = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'kbs\\_%'")->fetchAll(PDO::FETCH_COLUMN);
$offen = array_diff($alle, Datensicherung::SICHERN, Datensicherung::GESCHUETZT, OrgExport::GLOBAL);
pruefe($offen === [], 'Jede Tabelle ist zugeordnet' . ($offen ? ': ' . implode(', ', $offen) : ''));
pruefe(array_intersect(Datensicherung::SICHERN, Datensicherung::GESCHUETZT) === [], 'Keine Tabelle ist doppelt zugeordnet');

$s = new Datensicherung($pdo, $o1);
$erste = $s->sichern('Admin', zeit: time() - 100);
pruefe($erste !== null && in_array('Kontakte', $erste['bereiche'], true), 'Erste Sicherung angelegt, Bereich Kontakte');
pruefe($s->sichern('Admin') === null && count($s->liste()) === 1, 'Ohne Änderung keine neue Datei');
$inhalt = file_get_contents(Datensicherung::basis() . "/$o1/{$erste['datei']}");
pruefe(!str_contains($inhalt, 'Alpha') && !str_contains($inhalt, 'kbs_kontakte'), 'Datei ist verschlüsselt');

// ändern, anlegen, löschen
$k1->speichern($a, $firma('Alpha neu'));
$b = $k1->speichern(null, $firma('Beta GmbH'));
$pdo->prepare('INSERT INTO kbs_zaehler (org_id, bereich, jahr, letzte_nummer) VALUES (?, ?, 2026, 7)')->execute([$o1, 'test']);
$pdo->prepare('UPDATE kbs_benutzer SET passwort_wechseln = 1 WHERE id = ?')->execute([$admin1]);
$v = $s->vorschau($erste['datei']);
pruefe(($v['Kontakte']['neu'] ?? 0) === 1 && ($v['Kontakte']['geaendert'] ?? 0) === 1, 'Vorschau nennt neue und geänderte Kontakte');

$s->zurueckspielen($erste['datei'], 'Admin', $admin1);
pruefe($k1->nachId($a)['firmenname'] === 'Alpha AG', 'Geänderter Kontakt hat wieder den alten Namen (lesbar)');
pruefe($roh("SELECT firmenname FROM kbs_kontakte WHERE id = $a") === $rohName, 'Verschlüsselter Rohwert ist unverändert');
pruefe($k1->nachId($b) === null, 'Danach angelegter Kontakt ist weg');
pruefe($k2->nachId($fremd)['firmenname'] === 'Fremde KG', 'Andere Organisation bleibt unberührt');
pruefe((int)$roh("SELECT letzte_nummer FROM kbs_zaehler WHERE org_id = $o1 AND bereich = 'test'") === 7, 'Nummernzähler wird nicht zurückgedreht');
pruefe((int)$roh("SELECT passwort_wechseln FROM kbs_benutzer WHERE id = $admin1") === 1, 'Benutzerkonten bleiben unverändert');
pruefe($s->liste()[0]['art'] === 'vor-zurueckspielen', 'Vorher wurde der aktuelle Stand gesichert');
pruefe(Datensicherung::pausiert($o1) && !Datensicherung::pausiert($o2), 'Automatisierungen nur dieser Organisation angehalten');
pruefe(!Datensicherung::gesperrtFuer($o1, 0), 'Sperre ist wieder aufgehoben');
Datensicherung::fortsetzen($o1);
pruefe(!Datensicherung::pausiert($o1), 'Automatisierungen lassen sich wieder einschalten');

// gelöschter Eintrag kommt zurück; Verweise auf nicht mehr vorhandene Benutzer werden geleert
$zweiter = (new Benutzer($pdo, $o1))->anlegen(['name' => 'Zweite Person', 'email' => 'z@sich-1.test', 'benutzername' => 'zweite-sich', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1']);
$pdo->prepare("INSERT INTO kbs_crm_chancen (org_id, titel, wert, naechster_schritt, kontakt_id, verantwortlich_id) VALUES (?, 't', '1', '', ?, ?)")->execute([$o1, $a, $zweiter]);
$chance = (int)$pdo->lastInsertId();
$mit = $s->sichern('Admin');
$pdo->prepare('DELETE FROM kbs_crm_chancen WHERE id = ?')->execute([$chance]);
$pdo->prepare('DELETE FROM kbs_benutzer WHERE id = ?')->execute([$zweiter]);
$s->zurueckspielen($mit['datei'], 'Admin', $admin1);
pruefe((int)$roh("SELECT COUNT(*) FROM kbs_crm_chancen WHERE id = $chance AND verantwortlich_id IS NULL AND kontakt_id = $a") === 1,
    'Gelöschte Chance ist zurück, Verweis auf gelöschten Benutzer geleert');

// Abbruch mitten im Zurückspielen: alles bleibt, wie es war
$c = $k2->speichern(null, $firma('Kollision'));
$weg = $k1->speichern(null, $firma('Wird belegt'));
$stand = $s->sichern('Admin');
$pdo->prepare('UPDATE kbs_kontakte SET org_id = ? WHERE id = ?')->execute([$o2, $weg]); // die ID ist nun anderweitig belegt
$k1->speichern($a, $firma('Vor dem Abbruch'));
try {
    $s->zurueckspielen($stand['datei'], 'Admin', $admin1);
    pruefe(false, 'Abbruch erwartet');
} catch (PDOException) {
    pruefe($k1->nachId($a)['firmenname'] === 'Vor dem Abbruch' && !Datensicherung::gesperrtFuer($o1, 0), 'Bei einem Fehler bleibt der Stand unverändert');
}

// Verschicktes bleibt verschickt, fehlende Dateien werden genannt
$pdo->prepare("INSERT INTO kbs_mkt_kampagnen (org_id, name, briefing, betreff_vorlage, text_vorlage, followup_betreff, followup_text, status, erstellt_am) VALUES (?, 'k', '', '', '', '', '', 'versand', NOW())")->execute([$o1]);
$kampagne = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO kbs_mkt_empfaenger (org_id, kampagne_id, email, name, betreff, text, status, token) VALUES (?, ?, 'x@y.test', 'x', '', '', 'entwurf', ?)")->execute([$o1, $kampagne, bin2hex(random_bytes(16))]);
$mail = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO kbs_rechnung_anhaenge (org_id, formular, benutzer_id, name, groesse, datei, erstellt_am) VALUES (?, 'f', ?, ?, 1, 'gibt-es-nicht.bin', NOW())")
    ->execute([$o1, $admin1, Tresor::zu($o1, 'Angebot.pdf')]);
$offen = $s->sichern('Admin');
$pdo->exec("UPDATE kbs_mkt_empfaenger SET status = 'gesendet', gesendet_am = NOW() WHERE id = $mail");
$pdo->exec("UPDATE kbs_mkt_kampagnen SET status = 'versendet', gesendet_am = NOW() WHERE id = $kampagne");
$fehlend = $s->zurueckspielen($offen['datei'], 'Admin', $admin1);
pruefe($roh("SELECT status FROM kbs_mkt_empfaenger WHERE id = $mail") === 'gesendet' && $roh("SELECT status FROM kbs_mkt_kampagnen WHERE id = $kampagne") === 'versendet',
    'Inzwischen verschickte Mails werden nicht wieder offen');
pruefe($fehlend === ['Rechnungen: Angebot.pdf'], 'Fehlende Dateien werden mit Namen genannt');
erwarteFehler(fn() => (new Marketing($pdo, $o1))->sendenSchritt($kampagne), 'gesendet', 'Versendete Kampagne sendet nicht erneut');
$pdo->exec("UPDATE kbs_mkt_kampagnen SET status = 'versand' WHERE id = $kampagne");
erwarteFehler(fn() => (new Marketing($pdo, $o1))->sendenSchritt($kampagne), 'angehalten', 'Kampagnenversand ist nach dem Zurückspielen angehalten');
Datensicherung::fortsetzen($o1);

// fremde und erfundene Dateien
erwarteFehler(fn() => (new Datensicherung($pdo, $o2))->vorschau($erste['datei']), 'nicht', 'Sicherung einer anderen Organisation ist nicht erreichbar');

// Ausdünnen
$jetzt = strtotime('2026-12-18 12:00');
$liste = [];
for ($i = 0; $i < 12; $i++) {
    $liste[] = ['datei' => "heute$i", 'zeit' => $jetzt - $i * 60];
}
$liste[] = ['datei' => 'gestern-spaet', 'zeit' => $jetzt - 86400];
$liste[] = ['datei' => 'gestern-frueh', 'zeit' => $jetzt - 90000];
$liste[] = ['datei' => 'alt', 'zeit' => $jetzt - 40 * 86400];
$bleibt = array_column(Datensicherung::ausduennen($liste, $jetzt), 'datei');
pruefe(count($bleibt) === 11 && in_array('gestern-spaet', $bleibt, true) && !in_array('gestern-frueh', $bleibt, true) && !in_array('alt', $bleibt, true), '10 neueste, davor eine je Tag, höchstens 30 Tage');
pruefe(array_column(Datensicherung::ausduennen([end($liste)], $jetzt), 'datei') === ['alt'], 'Die neueste bleibt immer');

Datensicherung::entfernen($o1);
pruefe(!is_dir(Datensicherung::basis() . "/$o1"), 'Ordner der Organisation wird entfernt');
