<?php
// Administrator bearbeitet Benutzer (ohne Passwort) und legt fest, welche Apps ein Mitglied nutzen darf
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'rechte');
$orgs = new Organisationen($pdo);
$ben = new Benutzer($pdo, $org);
$orgApps = Apps::freigeschaltet($orgs->nachId($org));
$mitId = $ben->einladen(['name' => 'Mia Mitglied', 'email' => 'mia@rechte.test', 'benutzername' => 'mia'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$mia = $ben->nachId($mitId);
pruefe($mia['apps_gesperrt'] === '' && Apps::freigeschaltet(Apps::mitBenutzer($orgs->nachId($org), $mia)) === array_values(array_diff($orgApps, Apps::NUR_FREIGABE)), 'Neues Mitglied darf standardmäßig alle Apps der Organisation außer dem Controlling');

// Angaben und Apps ändern
$hashVorher = $pdo->query('SELECT passwort_hash FROM kbs_benutzer WHERE id = ' . (int)$mitId)->fetchColumn();
$ben->aendern($mitId, ['name' => 'Mia Muster', 'email' => 'mia.muster@rechte.test', 'benutzername' => 'Mia.Muster', 'rolle' => 'mitglied', 'aktiv' => '1',
    'apps' => array_values(array_diff($orgApps, ['fibu', 'projekte'])), 'passwort' => 'Soll-ignoriert-1'], $orgApps);
$mia = $ben->nachId($mitId);
pruefe($mia['name'] === 'Mia Muster' && $mia['email'] === 'mia.muster@rechte.test' && $mia['benutzername'] === 'mia.muster', 'Name, E-Mail und Benutzername geändert');
pruefe($pdo->query('SELECT passwort_hash FROM kbs_benutzer WHERE id = ' . (int)$mitId)->fetchColumn() === $hashVorher, 'Passwort bleibt unverändert');
pruefe($mia['apps_gesperrt'] === 'fibu,projekte', 'Nicht angehakte Apps gespeichert als gesperrt');
$sicht = Apps::mitBenutzer($orgs->nachId($org), $mia);
pruefe(!Apps::an($sicht, 'fibu') && !Apps::an($sicht, 'projekte') && !Apps::an($sicht, 'agil') && Apps::an($sicht, 'kontakte') && Apps::an($sicht, 'start'),
    'Gesperrte Apps aus; Agile Projekte ohne Projekte ebenfalls aus; Übersicht immer an');
pruefe(Apps::an($orgs->nachId($org), 'fibu'), 'Für die Organisation bleibt die App freigeschaltet');
$roh = $pdo->query("SELECT CONCAT('#', name), CONCAT('#', email) FROM kbs_benutzer WHERE id = " . (int)$mitId)->fetch(PDO::FETCH_NUM);
pruefe(str_starts_with((string)$roh[0], '#' . Tresor::PRAEFIX) && str_starts_with((string)$roh[1], '#' . Tresor::PRAEFIX), 'Name und E-Mail weiter verschlüsselt gespeichert');

// Administratoren sind nie eingeschränkt
$ben->aendern($mitId, ['name' => 'Mia Muster', 'email' => 'mia.muster@rechte.test', 'benutzername' => 'mia.muster', 'rolle' => 'admin', 'aktiv' => '1', 'apps' => []], $orgApps);
$mia = $ben->nachId($mitId);
pruefe($mia['rolle'] === 'admin' && Apps::freigeschaltet(Apps::mitBenutzer($orgs->nachId($org), $mia)) === $orgApps, 'Als Administrator alle Apps, auch ohne Häkchen');
$ben->aendern($mitId, ['name' => 'Mia Muster', 'email' => 'mia.muster@rechte.test', 'benutzername' => 'mia.muster', 'rolle' => 'mitglied', 'aktiv' => '1',
    'apps' => ['kontakte', 'crm']], $orgApps);
$mia = $ben->nachId($mitId);
pruefe(Apps::freigeschaltet(Apps::mitBenutzer($orgs->nachId($org), $mia)) === array_values(array_intersect($orgApps, ['kontakte', 'crm'])), 'Wieder Mitglied: nur Kontakte und CRM');

// Regeln
erwarteFehler(fn() => $ben->aendern($mitId, ['name' => 'X', 'email' => 'x@rechte.test', 'benutzername' => 'admin-rechte', 'rolle' => 'mitglied', 'aktiv' => '1'], $orgApps),
    'schon vergeben', 'Vergebener Benutzername abgelehnt');
erwarteFehler(fn() => $ben->aendern($mitId, ['name' => '', 'email' => 'x@rechte.test', 'benutzername' => 'mia.muster', 'rolle' => 'mitglied', 'aktiv' => '1'], $orgApps),
    'Namen', 'Name ist Pflicht');
erwarteFehler(fn() => $ben->aendern($mitId, ['name' => 'X', 'email' => 'kaputt', 'benutzername' => 'mia.muster', 'rolle' => 'mitglied', 'aktiv' => '1'], $orgApps),
    'E-Mail', 'Ungültige E-Mail abgelehnt');
$admin = $ben->nachId($adminId);
erwarteFehler(fn() => $ben->aendern($adminId, ['name' => $admin['name'], 'email' => $admin['email'], 'benutzername' => $admin['benutzername'], 'rolle' => 'mitglied', 'aktiv' => '1'], $orgApps),
    'mindestens einen aktiven Administrator', 'Letzter Administrator bleibt Administrator');
pruefe($ben->nachId($adminId)['rolle'] === 'admin' && $ben->nachId($mitId)['benutzername'] === 'mia.muster', 'Nach Fehlern nichts geändert');
erwarteFehler(fn() => $ben->aendern(999999, ['name' => 'X'], $orgApps), 'nicht gefunden', 'Fremder oder unbekannter Benutzer abgelehnt');
[$fremd] = testOrg($pdo, 'rechte-2');
erwarteFehler(fn() => (new Benutzer($pdo, $fremd))->aendern($mitId, ['name' => 'X', 'email' => 'x@x.test', 'benutzername' => 'xx', 'rolle' => 'mitglied', 'aktiv' => '1'], $orgApps),
    'nicht gefunden', 'Andere Organisation kann den Benutzer nicht ändern');

// KI-Assistent: Werkzeuge und Suche nur für erlaubte Apps
$agentMia = new Agent($pdo, $org, $mitId);
$werkzeuge = array_column(Agent::werkzeugeFuer($agentMia->org()), 'name');
$alleWerkzeuge = array_column(Agent::werkzeugeFuer((new Agent($pdo, $org, $adminId))->org()), 'name');
pruefe(!$agentMia->appAn('fibu') && $agentMia->appAn('crm') && count($werkzeuge) < count($alleWerkzeuge), 'KI-Assistent des Mitglieds ohne Werkzeuge gesperrter Apps');

// Benutzer löschen mit Abschiedsmail
$orgDatenL = $orgs->nachId($org);
$weg = $ben->einladen(['name' => 'Jürgen Lösch', 'email' => 'juergen@rechte.test', 'benutzername' => 'juergen'], 'mitglied', $orgDatenL, 'u', fn() => null);
$projekt = (new Projekte($pdo, $org))->speichern(null, ['name' => 'Projekt mit Leitung']);
$pdo->prepare('UPDATE kbs_projekte SET leitung_id = ? WHERE id = ?')->execute([$weg, $projekt]);
$pdo->prepare('INSERT INTO kbs_agent_nachrichten (org_id, benutzer_id, rolle, inhalt) VALUES (?, ?, ?, ?)')->execute([$org, $weg, 'user', Tresor::zu($org, '"Hallo"')]);
$abschied = [];
$geloescht = $ben->loeschen($weg, $adminId, $orgDatenL, function (string $an, string $name, array $m) use (&$abschied): void { $abschied[] = [$an, $name, $m]; });
pruefe($geloescht && $ben->nachId($weg) === null, 'Benutzer gelöscht');
pruefe(count($abschied) === 1 && $abschied[0][0] === 'juergen@rechte.test' && str_contains($abschied[0][2]['betreff'], 'beendet')
    && str_contains($abschied[0][2]['text'], 'juergen') && ($abschied[0][2]['von'] ?? '') === Mail::noreply() && empty($abschied[0][2]['stil']),
    'Abschiedsmail im Design der Suite an die Person, von noreply');
pruefe($pdo->query('SELECT leitung_id FROM kbs_projekte WHERE id = ' . (int)$projekt)->fetchColumn() === null
    && (int)$pdo->query('SELECT COUNT(*) FROM kbs_agent_nachrichten WHERE benutzer_id = ' . (int)$weg)->fetchColumn() === 0,
    'Projekt bleibt, Projektleitung geleert, KI-Assistent-Verlauf gelöscht');
erwarteFehler(fn() => $ben->loeschen($adminId, $adminId, $orgDatenL, fn() => null), 'nicht selbst löschen', 'Administrator kann sich nicht selbst löschen');
$zweiterAdmin = $ben->einladen(['name' => 'Zweiter Admin', 'email' => 'z@rechte.test', 'benutzername' => 'zweiter'], 'admin', $orgDatenL, 'u', fn() => null);
erwarteFehler(fn() => (new Benutzer($pdo, $fremd))->loeschen($zweiterAdmin, $adminId, $orgDatenL, fn() => null), 'nicht gefunden', 'Andere Organisation kann nicht löschen');
$ben->setzeRolleUndStatus($adminId, 'admin', false);
erwarteFehler(fn() => $ben->loeschen($zweiterAdmin, $adminId, $orgDatenL, fn() => null), 'mindestens einen aktiven Administrator', 'Letzter aktiver Administrator lässt sich nicht löschen');
$ben->setzeRolleUndStatus($adminId, 'admin', true);
$geloescht = $ben->loeschen($zweiterAdmin, $adminId, $orgDatenL, function () { throw new RuntimeException('SMTP kaputt'); });
pruefe($geloescht === false && $ben->nachId($zweiterAdmin) === null, 'Scheitert nur die Abschiedsmail, bleibt der Benutzer gelöscht (Rückgabe false)');
