<?php
// KI-Assistent-Bausteine: Freischaltung je Organisation, genau ein Besitzer der persönlichen Zugänge, Postfachangaben
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'baustein-a', 'euer');
[$fremd, $fremdAdmin] = testOrg($pdo, 'baustein-b', 'euer');
$benutzer = new Benutzer($pdo, $org);
$zweiter = $benutzer->anlegen(['name' => 'Zweiter Admin', 'email' => 'zwei@baustein-a.test', 'benutzername' => 'zwei-baustein',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'admin');
$mitarbeiter = $benutzer->anlegen(['name' => 'Mitarbeit', 'email' => 'ma@baustein-a.test', 'benutzername' => 'ma-baustein',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$laden = fn(int $id) => (new Organisationen($pdo))->nachId($id);

pruefe(AgentBausteine::aktiv($laden($org)) === [], 'Ohne Freischaltung ist kein Baustein aktiv');
erwarteFehler(fn() => AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'x@gmail.com', 'gmail_passwort' => 'abcd']), 'nicht freigeschaltet', 'Zugänge erst nach Freischaltung');
erwarteFehler(fn() => AgentBausteine::setzen($pdo, $org, ['mail', 'unfug']), 'Unbekannter Baustein', 'Unbekannte Bausteine werden abgelehnt');
AgentBausteine::setzen($pdo, $org, ['mail']);
pruefe(AgentBausteine::aktiv($laden($org)) === ['mail'] && AgentBausteine::aktiv($laden($fremd)) === [], 'Freischaltung gilt nur für diese Organisation');
pruefe(!AgentBausteine::darf($laden($org), $admin, 'mail'), 'Ohne Besitzer darf niemand die Postfächer nutzen');

erwarteFehler(fn() => AgentBausteine::mailSpeichern($pdo, $org, $mitarbeiter, ['gmail_adresse' => 'x@gmail.com', 'gmail_passwort' => 'abcd']), 'Administrator', 'Mitarbeiter richten keine persönlichen Zugänge ein');
erwarteFehler(fn() => AgentBausteine::mailSpeichern($pdo, $org, $fremdAdmin, ['gmail_adresse' => 'x@gmail.com', 'gmail_passwort' => 'abcd']), 'Administrator', 'Fremde Organisation kann nichts speichern');
erwarteFehler(fn() => AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'kein-konto', 'gmail_passwort' => 'abcd']), 'Gmail-Adresse', 'Gmail-Adresse wird geprüft');
erwarteFehler(fn() => AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'x@gmail.com', 'gmail_passwort' => '']), 'App-Passwort', 'Gmail braucht ein App-Passwort');
erwarteFehler(fn() => AgentBausteine::mailSpeichern($pdo, $org, $admin, ['imap_host' => '127.0.0.1']), 'Interne', 'Interne Adressen sind als IMAP-Server verboten');
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'ich@gmail.com', 'gmail_passwort' => 'abcd efgh ijkl mnop', 'imap_host' => '']);
$o = $laden($org);
pruefe(AgentBausteine::darf($o, $admin, 'mail'), 'Wer die Zugänge speichert, wird Besitzer');
pruefe(!AgentBausteine::darf($o, $zweiter, 'mail') && !AgentBausteine::darf($o, $mitarbeiter, 'mail'), 'Andere Benutzer derselben Organisation dürfen nicht');
$konten = AgentBausteine::konten($o);
pruefe(array_keys($konten) === ['gmail'] && $konten['gmail']['passwort'] === 'abcd efgh ijkl mnop' && $konten['gmail']['imapHost'] === 'imap.gmail.com', 'Gmail-Konto steht bereit');
$roh = (string)$pdo->query("SELECT daten FROM kbs_agent_persoenlich WHERE org_id = $org")->fetchColumn();
pruefe($roh !== '' && !str_contains($roh, 'ich@gmail.com') && !str_contains($roh, 'abcd efgh'), 'Zugänge liegen verschlüsselt in der Datenbank');
erwarteFehler(fn() => AgentBausteine::mailSpeichern($pdo, $org, $zweiter, ['gmail_adresse' => 'zwei@gmail.com', 'gmail_passwort' => 'abcd']), 'gehören', 'Zweiter Admin überschreibt die Zugänge nicht');

// Postfach der Organisation wird mitgenutzt, sobald ein IMAP-Server genannt ist
$pdo->prepare('UPDATE kbs_organisationen SET mkt_smtp = ? WHERE id = ?')->execute([Krypto::verschluesseln(json_encode(
    ['host' => 'mail.example.org', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'post@firma.test', 'pass' => 'smtp-geheim', 'absender' => 'post@firma.test', 'absender_name' => 'Firma'])), $org]);
pruefe(array_keys(AgentBausteine::konten($laden($org))) === ['gmail'], 'Ohne IMAP-Server wird das Firmenpostfach nicht gelesen');
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'ich@gmail.com', 'gmail_passwort' => '', 'imap_host' => '93.184.215.14']);
$konten = AgentBausteine::konten($laden($org));
pruefe(array_keys($konten) === ['firma', 'gmail'] && $konten['firma']['adresse'] === 'post@firma.test' && $konten['firma']['passwort'] === 'smtp-geheim'
    && $konten['firma']['imapPort'] === 993 && $konten['firma']['smtpHost'] === 'mail.example.org', 'Firmenpostfach: Anmeldung aus Einstellungen → Postfach');
pruefe($konten['gmail']['passwort'] === 'abcd efgh ijkl mnop', 'Leeres Passwortfeld behält das gespeicherte');

// Übernahme durch einen anderen Administrator löscht die gespeicherten Zugänge
erwarteFehler(fn() => AgentBausteine::uebernehmen($pdo, $org, $mitarbeiter), 'Administrator', 'Übernahme nur durch Administratoren');
AgentBausteine::uebernehmen($pdo, $org, $zweiter);
$o = $laden($org);
pruefe(AgentBausteine::darf($o, $zweiter, 'mail') && !AgentBausteine::darf($o, $admin, 'mail'), 'Nach der Übernahme gilt der neue Besitzer');
pruefe(AgentBausteine::konten($o) === [], 'Übernahme löscht die Zugänge des Vorgängers (auch den IMAP-Server)');

// Abschalten durch die Plattform und Löschen des Besitzers
AgentBausteine::mailSpeichern($pdo, $org, $zweiter, ['gmail_adresse' => 'zwei@gmail.com', 'gmail_passwort' => 'abcd']);
AgentBausteine::setzen($pdo, $org, []);
pruefe(!AgentBausteine::darf($laden($org), $zweiter, 'mail'), 'Abgeschalteter Baustein sperrt sofort');
AgentBausteine::setzen($pdo, $org, ['mail']);
$pdo->prepare('DELETE FROM kbs_benutzer WHERE id = ?')->execute([$zweiter]);
pruefe(AgentBausteine::besitzer($laden($org)) === null && AgentBausteine::konten($laden($org)) === [], 'Mit dem Besitzer verschwinden seine Zugänge');
