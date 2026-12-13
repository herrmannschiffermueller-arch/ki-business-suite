<?php
// Plattform-Administratoren: Anmeldung ohne Organisation, Organisationen freigeben, sperren und löschen
$pdo = Db::get();
$plattform = new Plattform($pdo);
$orgs = new Organisationen($pdo);
$auth = new Auth($pdo);

$adminId = $plattform->adminAnlegen('Admin.KBS', 'Plattform-Administrator', 'Admin4kbs', false);
pruefe($plattform->adminNachId($adminId)['benutzername'] === 'admin.kbs', 'Plattform-Administrator angelegt, Name klein geschrieben');
$hash = $pdo->query("SELECT passwort_hash FROM kbs_plattform_admins WHERE id = $adminId")->fetchColumn();
pruefe($hash !== 'Admin4kbs' && password_verify('Admin4kbs', (string)$hash), 'Passwort nur als Hash gespeichert');
erwarteFehler(fn() => $plattform->adminAnlegen('admin.kbs', 'Doppelt', 'Admin4kbs', false), 'vergeben', 'Benutzername des Plattform-Admins ist eindeutig');
erwarteFehler(fn() => $plattform->adminAnlegen('zweiter.admin', 'Zu kurz', 'kurz', false), '8 Zeichen', 'Auch ein vorgegebenes Passwort braucht 8 Zeichen');
erwarteFehler(fn() => $plattform->adminAnlegen('dritter.admin', 'Regeln', 'Admin4kbs'), 'mindestens', 'Mit Passwortregeln gelten 10 Zeichen');
[$orgBelegt] = testOrg($pdo, 'belegt');
$kopie = (new Benutzer($pdo, $orgBelegt))->anlegen(['name' => 'Kopie', 'email' => 'k@k.test', 'benutzername' => 'admin.kbs',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1']);
pruefe($kopie > 0, 'Benutzer einer Organisation darf wie ein Plattform-Admin heißen (Anmeldung mit Organisations-ID)');
$kBelegt = (new Organisationen($pdo))->nachId($orgBelegt)['kennung'];
$bk = $auth->pruefen('admin.kbs', 'Geheim-Wort-1', '10.9.0.9', null, $kBelegt);
pruefe(empty($bk['plattform_admin']) && (int)$bk['id'] === $kopie, 'Mit Organisations-ID meldet sich der Benutzer der Organisation an');
erwarteFehler(fn() => $auth->pruefen('admin.kbs', 'Admin4kbs', '10.9.0.9', null, $kBelegt), 'falsch', 'Passwort des Plattform-Admins gilt nicht mit Organisations-ID');
$pdo->prepare('DELETE FROM kbs_benutzer WHERE id = ?')->execute([$kopie]);
$pdo->exec("DELETE FROM kbs_anmeldeversuche WHERE schluessel LIKE '%10.9.0.9' OR schluessel LIKE 'u:%admin.kbs'");

// Anmeldung
$b = $auth->pruefen('admin.kbs', 'Admin4kbs', '10.9.0.1');
pruefe(!empty($b['plattform_admin']) && !isset($b['org_id']) && !isset($b['passwort_hash']), 'Anmeldung als Plattform-Admin: ohne Organisation, ohne Hash im Ergebnis');
erwarteFehler(fn() => $auth->pruefen('admin.kbs', 'falsch-falsch', '10.9.0.1'), 'falsch', 'Falsches Passwort des Plattform-Admins abgelehnt');
$_SESSION = [];
@Auth::sitzungStarten($b); // ohne aktive Sitzung in der Kommandozeile: Warnung von session_regenerate_id unterdrücken
pruefe(isset($_SESSION['plattform_admin_id']) && !isset($_SESSION['org_id']) && !isset($_SESSION['benutzer_id']), 'Sitzung des Plattform-Admins hat keine Organisation');
pruefe($auth->aktuell() === null, 'Plattform-Admin ist kein Benutzer einer Organisation (kein Zugriff auf Fachdaten)');
pruefe(($auth->plattformAdmin()['id'] ?? 0) === $adminId, 'Plattform-Admin aus der Sitzung erkannt');
$_SESSION = ['benutzer_id' => 1, 'org_id' => 1, 'zuletzt' => time()];
pruefe($auth->plattformAdmin() === null, 'Normale Sitzung ist keine Plattform-Sitzung');
$_SESSION = [];
pruefe($plattform->adminPasswortSetzen('admin.kbs', 'Admin4kbs', false), 'Passwort lässt sich neu setzen (Skript wiederholbar)');
erwarteFehler(fn() => $plattform->adminPasswortAendern($adminId, 'falsch', 'Neues-Wort-1', 'Neues-Wort-1'), 'bisherige', 'Passwort ändern verlangt das alte Passwort');
$plattform->adminPasswortAendern($adminId, 'Admin4kbs', 'Neues-Wort-1', 'Neues-Wort-1');
pruefe(!empty($auth->pruefen('admin.kbs', 'Neues-Wort-1', '10.9.0.2')['plattform_admin']), 'Anmeldung mit neuem Passwort');
$plattform->adminPasswortSetzen('admin.kbs', 'Admin4kbs', false);

// Freigeben einer wartenden Organisation
[$orgW, $benW] = $orgs->registrieren(['name' => 'Warte GmbH', 'strasse' => 'Weg 4', 'plz' => '91541', 'ort' => 'Rothenburg', 'email' => 'info@warte.test', 'thema' => 'hanse'],
    ['name' => 'Wanda Warte', 'email' => 'wanda@warte.test', 'benutzername' => 'wanda-warte', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], null, true);
$link = Freigabe::schluesselErzeugen($pdo, $orgW);
$liste = $plattform->organisationen();
pruefe($liste[0]['id'] == $orgW && $liste[0]['name'] === 'Warte GmbH', 'Wartende Organisationen stehen oben, Name entschlüsselt');
pruefe($liste[0]['admin']['email'] === 'wanda@warte.test' && (int)$liste[0]['benutzer_anzahl'] === 1, 'Liste nennt Administrator und Zahl der Benutzer');
pruefe($plattform->zaehlen()['wartend'] === 1, 'Zählung je Status');
$f = $plattform->freigeben($orgW);
pruefe($f !== null && $f['vorher'] === 'wartend' && $orgs->nachId($orgW)['freigabe_status'] === 'freigegeben', 'Wartende Organisation freigegeben');
pruefe(Freigabe::genehmigen($pdo, $orgW, $link) === null, 'Freigabe-Link aus der Mail ist danach ungültig');
pruefe($plattform->freigeben($orgW) === null, 'Schon freigegebene Organisation: keine zweite Freigabe');
pruefe((int)$auth->pruefen('wanda-warte', 'Geheim-Wort-1', '10.9.0.3', null, kennungVon('wanda-warte'))['org_id'] === $orgW, 'Nach der Freigabe kann sich der Administrator anmelden');

// Sperren
pruefe($plattform->sperren($orgW) !== null && $orgs->nachId($orgW)['freigabe_status'] === 'gesperrt', 'Organisation gesperrt');
pruefe($plattform->sperren($orgW) === null, 'Gesperrte Organisation lässt sich nicht noch einmal sperren');
erwarteFehler(fn() => $auth->pruefen('wanda-warte', 'Geheim-Wort-1', '10.9.0.4', null, kennungVon('wanda-warte')), 'gesperrt', 'Anmeldung einer gesperrten Organisation abgelehnt');
erwarteFehler(fn() => $auth->pruefen('wanda-warte', 'falsch-falsch-1', '10.9.0.4', null, kennungVon('wanda-warte')), 'falsch', 'Falsches Passwort verrät die Sperre nicht');
$_SESSION = ['benutzer_id' => $benW, 'org_id' => $orgW, 'zuletzt' => time(), 'csrf' => 'x'];
pruefe($auth->aktuell() === null, 'Laufende Sitzung einer gesperrten Organisation endet');
$_SESSION = [];
$e = $plattform->freigeben($orgW);
pruefe($e !== null && $e['vorher'] === 'gesperrt' && $orgs->nachId($orgW)['freigabe_status'] === 'freigegeben', 'Sperre aufgehoben');

// Mails im Design der Suite
$mGesperrt = Plattform::gesperrtMail($e, $e['admin']);
$html = MailVorlage::html($mGesperrt);
pruefe(str_contains($html, 'cid:kbs-logo') && str_contains($html, 'Warte GmbH') && str_contains($html, 'gesperrt'), 'Sperr-Mail im Design der Suite');
pruefe(str_contains(MailVorlage::text(Plattform::entsperrtMail($e, $e['admin'], 'https://beispiel.test/anmelden.php')), 'https://beispiel.test/anmelden.php'), 'Entsperr-Mail mit Anmeldelink');
pruefe(str_contains(Plattform::geloeschtMail(['name' => 'X', 'freigabe_status' => 'wartend'], ['name' => 'Y'])['betreff'], 'nicht freigegeben'), 'Löschen einer wartenden Registrierung: Mail „nicht freigegeben“');
pruefe(str_contains(Plattform::geloeschtMail($e, $e['admin'])['betreff'], 'gelöscht'), 'Löschen einer Organisation: Mail „gelöscht“');

// Löschen
$pdo->exec("INSERT INTO kbs_zaehler (org_id, bereich, jahr, letzte_nummer) VALUES ($orgW, 'test', 2026, 1)");
$pdo->exec("UPDATE kbs_organisationen SET freigabe_status = 'wartend' WHERE id = $orgW"); // sofort löschbar: Registrierung
erwarteFehler(fn() => $plattform->sofortLoeschen($orgW, 'löschen', 'betreiber'), 'LÖSCHEN', 'Verwaltung: ohne „LÖSCHEN“ nichts gelöscht');
pruefe($orgs->nachId($orgW) !== null, 'Dabei nichts gelöscht');
$weg = $plattform->sofortLoeschen($orgW, ' LÖSCHEN ', 'betreiber');
pruefe($weg !== null && $orgs->nachId($orgW) === null, 'Organisation gelöscht');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_benutzer WHERE org_id = $orgW")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_zaehler WHERE org_id = $orgW")->fetchColumn() === 0, 'Benutzer und Daten der Organisation gelöscht');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_benutzer WHERE benutzername = 'wanda-warte'")->fetchColumn() === 0, 'Benutzer der Organisation gelöscht');
pruefe($plattform->loeschen($orgW) === null, 'Zweites Löschen findet nichts');
pruefe($orgs->nachId($orgBelegt) !== null, 'Andere Organisationen bleiben unberührt');

// Nachrüsten einer alten Datenbank ohne Sperrstatus
$pdo->exec("ALTER TABLE kbs_organisationen MODIFY freigabe_status ENUM('wartend','freigegeben') NOT NULL DEFAULT 'freigegeben'");
Db::nachruesten($pdo);
$typ = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_organisationen' AND COLUMN_NAME = 'freigabe_status'")->fetchColumn();
pruefe(str_contains($typ, 'gesperrt'), 'Nachrüsten ergänzt den Status „gesperrt“');
