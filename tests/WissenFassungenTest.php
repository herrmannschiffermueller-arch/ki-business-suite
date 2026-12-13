<?php
// Wissensdatenbank: Fassungen, Freigabe, Prüf-Rhythmus bei Veröffentlichung, Index, Verweise, Protokoll, Diff
$pdo = Db::get();
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-f');
$ben = new Benutzer($pdo, $org);
$m = $ben->einladen(['name' => 'Mia Autorin', 'email' => 'm@wiss-f.test', 'benutzername' => 'm-wiss-f'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wA = new Wissen($pdo, $org, $admin);
$wM = new Wissen($pdo, $org, $m);
$kat = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$idx = new WissenIndex($pdo, $org);
$gefunden = fn(string $b, array $z = ['veroeffentlicht']) => array_column($idx->suchen($b, $z), 'artikel_id');

// ---------- Anlegen, Speichern, Konflikt ----------
erwarteFehler(fn() => $wM->artikelAnlegen($kat, '  ', 'Text', ''), 'Titel', 'Leerer Titel abgelehnt');
erwarteFehler(fn() => $wM->artikelAnlegen($kat, str_repeat('t', 201), 'Text', ''), 'Titel', 'Zu langer Titel abgelehnt');
erwarteFehler(fn() => $wM->artikelAnlegen($kat, 'Titel', str_repeat('x', 200001), ''), 'Text', 'Zu langer Text abgelehnt');
$a = $wM->artikelAnlegen($kat, 'Urlaubsantrag stellen', 'Der Antrag geht an die Teamleitung.', 'urlaub, antrag');
$f = $wM->artikel($a)['offene_fassung'];
pruefe($f['nummer'] === 1 && $f['zustand'] === 'entwurf' && $f['stand'] === 1 && $f['titel'] === 'Urlaubsantrag stellen', 'Erste Fassung als Entwurf');
$roh = $pdo->query("SELECT CONCAT('#', `titel`, `text`, `schlagwoerter`) FROM kbs_wissen_fassungen WHERE id = {$f['id']}")->fetchColumn();
pruefe(!str_contains((string)$roh, 'Urlaubsantrag') && !str_contains((string)$roh, 'Teamleitung'), 'Titel, Text und Schlagwörter verschlüsselt gespeichert');
pruefe($gefunden('teamleitung', ['entwurf']) === [$a] && $gefunden('teamleitung') === [], 'Entwurf steht im Index, ist aber nur mit Zustand „entwurf“ findbar');
$wM->entwurfSpeichern($f['id'], 'Urlaubsantrag stellen', 'Der Antrag geht an die Abteilungsleitung.', 'urlaub', 'Leitung korrigiert', (string)$f['stand']);
$f = $wM->fassung($f['id']);
pruefe($f['stand'] === 2 && $f['notiz'] === 'Leitung korrigiert' && $gefunden('abteilungsleitung', ['entwurf']) === [$a] && $gefunden('teamleitung', ['entwurf']) === [], 'Speichern erhöht den Stand und baut den Index neu');
erwarteFehler(fn() => $wM->entwurfSpeichern($f['id'], 'Alt', 'Veralteter Text', '', '', '1'), 'inzwischen geändert', 'Veralteter Stand wird abgelehnt');
pruefe($wM->fassung($f['id'])['text'] === 'Der Antrag geht an die Abteilungsleitung.', 'Der Text bleibt unverändert');

// ---------- Vorlegen, Zurückgeben ----------
$wM->vorlegen($f['id']);
pruefe($wM->fassung($f['id'])['zustand'] === 'vorgelegt', 'Vorgelegt');
erwarteFehler(fn() => $wA->zurueckgeben($f['id'], '  '), 'Grund', 'Rückgabe braucht einen Grund');
$wA->zurueckgeben($f['id'], 'Bitte Quelle nennen.');
$f = $wM->fassung($f['id']);
pruefe($f['zustand'] === 'entwurf' && $f['rueckgabegrund'] === 'Bitte Quelle nennen.', 'Zurückgegeben mit Grund, wieder Entwurf');
$wM->entwurfSpeichern($f['id'], 'Urlaubsantrag stellen', 'Der Antrag geht an die Abteilungsleitung (siehe [[W-0002]]).', 'urlaub', '', (string)$f['stand']);
$wM->vorlegen($f['id']);
pruefe($wM->fassung($f['id'])['rueckgabegrund'] === null, 'Beim erneuten Vorlegen entfällt der Rückgabegrund');

// ---------- Veröffentlichen und Prüf-Rhythmus ----------
$pdo->exec("UPDATE kbs_wissen_artikel SET pruef_monate = 6 WHERE id = $a");
$wA->veroeffentlichen($f['id']);
$f = $wA->fassung($f['id']);
$art = $wA->artikel($a);
pruefe($art['status'] === 'veroeffentlicht' && $art['veroeffentlichte_fassung']['id'] === $f['id'] && $art['offene_fassung'] === null && $art['naechste_pruefung'] === date('Y-m-d', strtotime('+6 months')), 'Veröffentlicht: Status, Fassung, nächste Prüfung in 6 Monaten');
pruefe($gefunden('abteilungsleitung') === [$a] && $gefunden('abteilungsleitung', ['entwurf', 'vorgelegt']) === [], 'Nach der Veröffentlichung ist die Fassung findbar');
pruefe($wA->fassung($f['id'])['veroeffentlicht_von'] === $admin && $wA->fassung($f['id'])['veroeffentlicht_am'] !== null, 'Wer und wann veröffentlicht');

// Verweis auf noch nicht vorhandenen Artikel: ignoriert
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_verweise WHERE fassung_id = {$f['id']}")->fetchColumn() === 0, 'Verweis auf einen nicht vorhandenen Artikel wird nicht gespeichert');

// ---------- Neue Fassung, Ersetzen ----------
$f2 = $wM->neueFassung($a);
$fa2 = $wM->fassung($f2);
pruefe($fa2['nummer'] === 2 && $fa2['zustand'] === 'entwurf' && $fa2['titel'] === 'Urlaubsantrag stellen' && $fa2['text'] === $f['text'] && $wA->artikel($a)['veroeffentlichte_fassung']['id'] === $f['id'], 'Neue Fassung übernimmt den Text, die veröffentlichte bleibt unverändert');
erwarteFehler(fn() => $wM->neueFassung($a), 'offenen Entwurf', 'Nur ein offener Entwurf je Artikel');
$b = $wA->artikelAnlegen($kat, 'Reisekosten', 'Siehe auch Urlaub.', '');
$wM->entwurfSpeichern($f2, 'Urlaub beantragen', 'Neuer Ablauf mit [[W-0002]] und [[W-0099]].', 'urlaub', 'Neu', (string)$fa2['stand']);
$wA->veroeffentlichen($wA->artikel($b)['offene_fassung']['id']);
$wA->veroeffentlichen($f2);
pruefe($wA->fassung($f['id'])['zustand'] === 'ersetzt' && $wA->fassung($f2)['zustand'] === 'veroeffentlicht' && $wA->artikel($a)['veroeffentlichte_fassung']['id'] === $f2, 'Die bisherige Fassung ist ersetzt');
pruefe($gefunden('abteilungsleitung') === [] && $gefunden('neuer ablauf') === [$a], 'Der Index folgt der neuen Fassung');
pruefe($gefunden('abteilungsleitung', ['ersetzt']) === [], 'Ersetzte Fassungen stehen nicht mehr im Index');
$verweise = $pdo->query("SELECT ziel_artikel_id FROM kbs_wissen_verweise WHERE fassung_id = $f2")->fetchAll(PDO::FETCH_COLUMN);
pruefe(array_map('intval', $verweise) === [$b] && (int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_verweise WHERE fassung_id = {$f['id']}")->fetchColumn() === 0, 'Verweise der veröffentlichten Fassung gespeichert, die der ersetzten entfernt');
pruefe(array_column($wM->fassungen($a), 'nummer') === [2, 1] && array_column($wM->fassungen($a), 'zustand') === ['veroeffentlicht', 'ersetzt'], 'Historie: neueste zuerst');

// ---------- Verwerfen ----------
$f3 = $wM->neueFassung($a);
$wM->entwurfSpeichern($f3, 'Urlaub neu', 'Verworfener Text xylophon.', '', '', '1');
pruefe($gefunden('xylophon', ['entwurf']) === [$a], 'Entwurf im Index');
$wM->verwerfen($f3);
pruefe($wA->artikel($a)['offene_fassung'] === null && $wA->artikel($a)['veroeffentlichte_fassung']['id'] === $f2 && $gefunden('xylophon', ['entwurf']) === [], 'Verworfen: veröffentlichte Fassung bleibt, Index bereinigt');
pruefe($wA->fassung($f3)['zustand'] === 'verworfen', 'Fassung als verworfen vermerkt');
$neu = $wM->artikelAnlegen($kat, 'Wird verworfen', 'Text', '');
$wM->verwerfen($wM->artikel($neu)['offene_fassung']['id']);
erwarteFehler(fn() => $wA->artikel($neu), 'nicht gefunden', 'Verwerfen des ersten Entwurfs entfernt den nie veröffentlichten Artikel');

// ---------- Protokoll ----------
$aktionen = array_column($wA->protokoll($a), 'aktion');
pruefe(array_slice($aktionen, 0, 3) === ['angelegt', 'vorgelegt', 'zurueckgegeben'] && in_array('veroeffentlicht', $aktionen, true) && in_array('verworfen', $aktionen, true), 'Protokoll enthält die Ereignisse in der Reihenfolge');
erwarteFehler(fn() => $wM->protokoll($a), 'Berechtigung', 'Protokoll nur für Administratoren');

// ---------- Diff ----------
pruefe(WissenDiff::zeilen("a\nb\nc", "a\nx\nc\nd") === [['=', 'a'], ['-', 'b'], ['+', 'x'], ['=', 'c'], ['+', 'd']], 'Diff: gleich, entfernt, hinzugefügt');
pruefe(WissenDiff::zeilen('', '') === [] && WissenDiff::zeilen("a", "a") === [['=', 'a']], 'Diff: leer und gleich');
pruefe(WissenDiff::zeilen("a\nb", "") === [['-', 'a'], ['-', 'b']], 'Diff: alles entfernt');
$gross = implode("\n", range(1, 3000));
pruefe(count(WissenDiff::zeilen($gross, $gross . "\nneu")) === 3001, 'Diff: große Texte bleiben handhabbar');
