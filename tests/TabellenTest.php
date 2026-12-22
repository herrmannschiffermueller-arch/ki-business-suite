<?php
// Tabellenkalkulation (Werkzeuge): privat je Benutzer, verschlüsselt, Freigabe lesend, Versionen, Prüfung des Inhalts, Export, Löschen
$pdo = Db::get();

[$org, $admin] = testOrg($pdo, 'tabelle', 'euer');
[$fremdOrg, $fremdAdmin] = testOrg($pdo, 'tabelle-fremd', 'euer');
$mia = (new Benutzer($pdo, $org))->anlegen(['name' => 'Mia Tabelle', 'email' => 'mia@tabelle.test', 'benutzername' => 'mia-tabelle',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$n = new Tabellen($pdo, $org, $mia);
$a = new Tabellen($pdo, $org, $admin);
$f = new Tabellen($pdo, $fremdOrg, $fremdAdmin);

// ---------- Anlegen, Speichern, Verschlüsselung ----------
$id = $n->anlegen('  Haushalt  ');
$x = $n->laden($id);
pruefe($x['name'] === 'Haushalt' && $x['version'] === 1 && $x['eigene'] && !$x['freigegeben'] && json_decode($x['inhalt'], true)['sp'] === 26 && json_decode($x['inhalt'], true)['ze'] === 200,
    'Neue Tabelle: Name getrimmt, Version 1, 26 × 200, privat');
$inhalt = json_encode(['z' => ['A1' => '5', 'B1' => '=A1*2', 'C3' => 'Geheimer Kaffee'], 'f' => ['A1' => ['b' => 1, 'z' => 'euro', 'x' => 'ignoriert']], 'w' => ['A' => 150], 'sp' => 26, 'ze' => 200]);
$v = $n->speichern($id, $inhalt, null, 1);
$x = $n->laden($id);
$daten = json_decode($x['inhalt'], true);
pruefe($v === 2 && $daten['z']['B1'] === '=A1*2' && $daten['f']['A1'] === ['b' => 1, 'z' => 'euro'] && $daten['w'] === ['A' => 150], 'Gespeichert, unbekannte Formatfelder verworfen');
$roh = $pdo->query("SELECT CONCAT('#', `name`), CONCAT('#', inhalt) FROM kbs_tabellen WHERE id = $id")->fetch(PDO::FETCH_NUM);
pruefe(count(array_filter($roh, fn($s) => str_starts_with($s, '#' . Tresor::PRAEFIX))) === 2 && !str_contains($roh[1], 'Kaffee'), 'Name und Inhalt verschlüsselt gespeichert');
$konflikt = false;
try {
    $n->speichern($id, $inhalt, null, 1);
} catch (TabellenKonflikt) {
    $konflikt = true;
}
pruefe($konflikt && $n->laden($id)['version'] === 2, 'Veraltete Version: Konflikt, nichts überschrieben');
$n->speichern($id, null, 'Haushalt 2027', 2);
pruefe($n->laden($id)['name'] === 'Haushalt 2027' && $n->laden($id)['inhalt'] === $x['inhalt'] && $n->laden($id)['version'] === 3, 'Nur den Namen ändern lässt den Inhalt unberührt');

// ---------- Prüfung des Inhalts ----------
erwarteFehler(fn() => $n->speichern($id, 'kein json', null, 3), 'ungültig', 'Kein JSON abgelehnt');
erwarteFehler(fn() => $n->speichern($id, '[1,2]', null, 3), 'ungültig', 'Liste statt Objekt abgelehnt');
erwarteFehler(fn() => $n->speichern($id, '{"z":{"AA1":"x"},"sp":26,"ze":200}', null, 3), 'ungültig', 'Zelle außerhalb der Spalten abgelehnt');
erwarteFehler(fn() => $n->speichern($id, '{"z":{"A201":"x"},"sp":26,"ze":200}', null, 3), 'ungültig', 'Zelle außerhalb der Zeilen abgelehnt');
erwarteFehler(fn() => $n->speichern($id, '{"z":{"1A":"x"}}', null, 3), 'ungültig', 'Ungültiger Zellname abgelehnt');
erwarteFehler(fn() => $n->speichern($id, '{"z":{"A1":["x"]}}', null, 3), 'ungültig', 'Zellwert muss ein Text sein');
erwarteFehler(fn() => $n->speichern($id, '{"sp":53,"ze":200}', null, 3), '52', 'Höchstens 52 Spalten');
erwarteFehler(fn() => $n->speichern($id, '{"sp":26,"ze":1001}', null, 3), '1000', 'Höchstens 1000 Zeilen');
erwarteFehler(fn() => $n->speichern($id, json_encode(['z' => ['A1' => str_repeat('a', 2001)]]), null, 3), '2000', 'Zelle höchstens 2000 Zeichen');
erwarteFehler(fn() => $n->speichern($id, json_encode(['z' => ['A1' => str_repeat('a', 2000)], 'pad' => str_repeat('x', 3 * 1048576)]), null, 3), 'zu groß', 'Höchstens 2 MB');
erwarteFehler(fn() => $n->speichern($id, null, '   ', 3), 'Namen', 'Name nötig');
erwarteFehler(fn() => $n->speichern($id, null, str_repeat('n', 121), 3), '120', 'Name höchstens 120 Zeichen');
pruefe($n->laden($id)['version'] === 3, 'Nach Fehlern unverändert');
$leerZellen = $n->anlegen('Leer', '{"z":{"A1":"","B1":"x"},"f":{"A1":{}},"w":{"B":5000},"sp":30,"ze":10}');
$e = json_decode($n->laden($leerZellen)['inhalt'], true);
pruefe($e['z'] === ['B1' => 'x'] && $e['f'] === [] && $e['w'] === ['B' => 600] && $e['sp'] === 30 && $e['ze'] === 10, 'Leere Zellen weggelassen, Spaltenbreite begrenzt');
$n->loeschen($leerZellen);

// ---------- Privat und Freigabe ----------
foreach ([[$a, 'Administrator derselben Organisation'], [$f, 'Fremde Organisation']] as [$anderer, $wer]) {
    erwarteFehler(fn() => $anderer->laden($id), 'gibt es nicht', "$wer: nicht lesbar");
    erwarteFehler(fn() => $anderer->speichern($id, null, 'fremd', 3), 'gibt es nicht', "$wer: nicht änderbar");
    erwarteFehler(fn() => $anderer->loeschen($id), 'gibt es nicht', "$wer: nicht löschbar");
    erwarteFehler(fn() => $anderer->freigeben($id, true), 'gibt es nicht', "$wer: nicht freigebbar");
    pruefe($anderer->liste() === [] && $anderer->freigegebene() === [], "$wer: weder Liste noch Freigaben");
}
$n->freigeben($id, true);
$fg = $a->freigegebene();
pruefe(count($fg) === 1 && $fg[0]['id'] === $id && $fg[0]['besitzer'] === 'Mia Tabelle' && $fg[0]['name'] === 'Haushalt 2027' && $a->liste() === [], 'Freigabe: für die Organisation sichtbar, nicht in „Meine Tabellen“');
$gelesen = $a->laden($id);
pruefe(!$gelesen['eigene'] && $gelesen['inhalt'] === $n->laden($id)['inhalt'], 'Freigegebene Tabelle lesbar, aber nicht eigene');
erwarteFehler(fn() => $a->speichern($id, null, 'fremd', 3), 'gibt es nicht', 'Freigegeben heißt nur lesend: nicht änderbar');
erwarteFehler(fn() => $a->loeschen($id), 'gibt es nicht', 'Freigegeben heißt nur lesend: nicht löschbar');
erwarteFehler(fn() => $a->freigeben($id, false), 'gibt es nicht', 'Freigabe nur durch den Besitzer zurücknehmbar');
pruefe($f->freigegebene() === [], 'Freigabe gilt nur in der eigenen Organisation');
erwarteFehler(fn() => $f->laden($id), 'gibt es nicht', 'Fremde Organisation: auch freigegeben nicht lesbar');
pruefe($n->freigegebene() === [], 'Eigene Tabellen stehen nicht bei „freigegeben von anderen“');
$n->freigeben($id, false);
pruefe($a->freigegebene() === [], 'Freigabe zurückgenommen');
erwarteFehler(fn() => $a->laden($id), 'gibt es nicht', 'Wieder privat: nicht lesbar');

// ---------- Anzahl ----------
$pdo->exec("INSERT INTO kbs_tabellen (org_id, benutzer_id, `name`, inhalt, erstellt_am, geaendert_am) SELECT $org, $admin, 'x', 'x', NOW(), NOW() FROM information_schema.COLUMNS LIMIT " . (Tabellen::MAX_TABELLEN));
erwarteFehler(fn() => $a->anlegen('zu viel'), '200', 'Höchstens 200 Tabellen je Benutzer');
$pdo->exec("DELETE FROM kbs_tabellen WHERE benutzer_id = $admin");

// ---------- Export ----------
$a->anlegen('Chefsache');
$sql = fn(?int $nur) => (new OrgExport($pdo, $org, $nur))->sql('kbs_tabellen');
pruefe($sql(null)['zeilen'] === 2 && $sql($admin)['zeilen'] === 1 && $sql($mia)['zeilen'] === 1 && $sql(OrgExport::NIEMAND)['zeilen'] === 0, 'Export: Betreiber alle, Selbst nur eigene, Kündigung keine');

// ---------- Benutzer löschen ----------
(new Benutzer($pdo, $org))->loeschen($mia, $admin, (new Organisationen($pdo))->nachId($org), fn() => null);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_tabellen WHERE benutzer_id = $mia")->fetchColumn() === 0 && count($a->liste()) === 1, 'Benutzer gelöscht: seine Tabellen weg, die des Administrators bleiben');

// ---------- Stand ins Archiv ----------
$aid = $a->anlegen('Kalkulation Q1');
$archiv = Archiv::fuerOrg($pdo, $org, $admin);
$nr = $a->archivieren($aid, "Posten;Betrag\nMiete;1.200,00\nÜberschuss;300,00");
$e = $archiv->finden($nr);
pruefe($e !== null && $e['quelle'] === 'tabellen' && $e['bezug_typ'] === 'tabelle' && (int)$e['bezug_id'] === $aid && str_ends_with((string)$e['dateiname'], '.csv')
    && str_starts_with((string)$archiv->inhalt($e), "\xEF\xBB\xBFPosten;Betrag"), 'Stand liegt als CSV im Archiv (mit BOM, Bezug zur Tabelle)');
erwarteFehler(fn() => $a->archivieren($aid, "Posten;Betrag\nMiete;1.200,00\nÜberschuss;300,00"), 'schon im Archiv', 'Unveränderter Stand nicht doppelt');
$nr2 = $a->archivieren($aid, "Posten;Betrag\nMiete;1.300,00");
pruefe($nr2 !== $nr && count($archiv->zuBezug('tabelle', $aid)) === 2, 'Geänderter Stand wird neue Version');
erwarteFehler(fn() => $a->archivieren($aid, '  '), 'leer', 'Leerer Stand abgelehnt');
erwarteFehler(fn() => $n->archivieren($aid, 'x;y'), 'nicht (mehr)', 'Fremde Tabelle nicht archivierbar');
$a->loeschen($aid);
pruefe(($archiv->finden($nr2)['status'] ?? '') !== 'vernichtet' && $archiv->finden($nr2) !== null, 'Tabelle gelöscht: Archivkopie bleibt');

// ---------- Einbindung ----------
pruefe(isset(Apps::IMMER['tabellen']) && !isset(Apps::SCHALTBAR['tabellen']), 'Tabellenkalkulation ist immer enthalten');
pruefe(str_contains(Apps::verfuegbarText([]), 'Tabellenkalkulation'), 'Mails nennen die Tabellenkalkulation');
pruefe(in_array('kbs_tabellen', Datensicherung::SICHERN, true), 'Datensicherung enthält die Tabellen');

// ---------- Rechenlogik im Browser (node --test) ----------
$node = trim((string)@shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node'));
if ($node !== '') {
    $ausgabe = [];
    exec('node --test ' . escapeshellarg(KBS_WURZEL . '/tests/tabellen/modell.test.js') . ' 2>&1', $ausgabe, $code);
    pruefe($code === 0, 'Rechenlogik der Tabellen (node --test)' . ($code === 0 ? '' : ': ' . implode("\n", array_slice($ausgabe, -15))));
}
