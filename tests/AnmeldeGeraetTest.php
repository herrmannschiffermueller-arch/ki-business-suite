<?php
// Benutzerliste bei der Anmeldung: nur auf Geräten, die sich bei der Organisation schon angemeldet haben
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'ag-a');
[$orgB, $adminBId] = testOrg($pdo, 'ag-b');
$o = new Organisationen($pdo);
$ben = new Benutzer($pdo, $org);
$mitId = $ben->einladen(['name' => 'Berta Beispiel', 'email' => 'berta@ag.test', 'benutzername' => 'berta-ag'], 'mitglied', $o->nachId($org), 'u', fn() => null);
$wegId = $ben->einladen(['name' => 'Walter Weg', 'email' => 'walter@ag.test', 'benutzername' => 'walter-ag'], 'mitglied', $o->nachId($org), 'u', fn() => null);
$ben->setzeRolleUndStatus($wegId, 'mitglied', false);
$kennung = (string)$o->nachId($org)['kennung'];
$kennungB = (string)$o->nachId($orgB)['kennung'];
$namen = fn(array $l) => array_column($l, 'benutzername');
$jetzt = time();
$cookie = BekannteGeraete::merken('', $org, $mitId, $jetzt);

$l = BekannteGeraete::benutzerListe($pdo, $kennung, $cookie, $jetzt);
pruefe(in_array('berta-ag', $namen($l), true) && in_array('admin-ag-a', $namen($l), true) && !in_array('walter-ag', $namen($l), true), 'Bekanntes Gerät: nur aktive Benutzer der Organisation');
pruefe(!in_array('admin-ag-b', $namen($l), true) && array_keys($l[0]) === ['benutzername', 'name'], 'Liste: nur Benutzername und Name, keine fremde Organisation');
pruefe(BekannteGeraete::benutzerListe($pdo, strtolower(str_replace('-', ' ', $kennung)), $cookie, $jetzt) === $l, 'Schreibweise der ID wird vereinheitlicht');
pruefe(BekannteGeraete::benutzerListe($pdo, $kennung, '', $jetzt) === [], 'Unbekanntes Gerät: keine Liste');
pruefe(BekannteGeraete::benutzerListe($pdo, $kennungB, $cookie, $jetzt) === [], 'Gerät der Organisation A sieht B nicht');
pruefe(BekannteGeraete::benutzerListe($pdo, 'KBS-000000', $cookie, $jetzt) === [] && BekannteGeraete::benutzerListe($pdo, 'quatsch', $cookie, $jetzt) === [], 'Unbekannte oder ungültige ID: keine Liste');
$gefaelscht = preg_replace('/^\d+/', (string)$orgB, $cookie);
pruefe(BekannteGeraete::benutzerListe($pdo, $kennungB, $gefaelscht, $jetzt) === [], 'Gefälschter Cookie: keine Liste');
pruefe(BekannteGeraete::benutzerListe($pdo, $kennung, $cookie, $jetzt + BekannteGeraete::TAGE * 86400 + 1) === [], 'Abgelaufener Cookie: keine Liste');
pruefe(BekannteGeraete::benutzerListe($pdo, $kennung, 'x~1.2~' . str_repeat('a.', 500), $jetzt) === [], 'Unsinn im Cookie: keine Liste, kein Fehler');
$beide = BekannteGeraete::merken($cookie, $orgB, $adminBId, $jetzt);
pruefe(BekannteGeraete::benutzerListe($pdo, $kennung, $beide, $jetzt) !== [] && BekannteGeraete::benutzerListe($pdo, $kennungB, $beide, $jetzt) !== [], 'Mehrere Organisationen auf einem Gerät');
$neu = BekannteGeraete::merken($beide, $org, $adminId, $jetzt);
pruefe(count(explode('~', $neu)) === 2 && str_starts_with($neu, $org . '.' . $adminId . '.'), 'Je Organisation ein Eintrag, der neueste zuerst');
$viele = '';
for ($i = 1; $i <= 8; $i++) {
    $viele = BekannteGeraete::merken($viele, 900000 + $i, 1, $jetzt);
}
pruefe(count(explode('~', $viele)) === BekannteGeraete::MAX && str_starts_with($viele, '900008.'), 'Höchstens fünf Organisationen');
$ben->setzeRolleUndStatus($mitId, 'mitglied', false);
pruefe(BekannteGeraete::benutzerListe($pdo, $kennung, $cookie, $jetzt) === [], 'Gemerkter Benutzer deaktiviert: Gerät sieht nichts mehr');
$ben->setzeRolleUndStatus($mitId, 'mitglied', true);
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'gesperrt' WHERE id = ?")->execute([$org]);
pruefe(BekannteGeraete::benutzerListe($pdo, $kennung, $cookie, $jetzt) === [], 'Gesperrte Organisation: keine Liste');
