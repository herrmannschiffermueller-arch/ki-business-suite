<?php
// Organisations-ID „KBS-123456“: Vergabe bei der Registrierung, Pflicht bei der Anmeldung, Mails, Nachrüsten
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$auth = new Auth($pdo);

[$o1] = testOrg($pdo, 'kennung-a');
[$o2] = testOrg($pdo, 'kennung-b');
$k1 = (string)$orgs->nachId($o1)['kennung'];
$k2 = (string)$orgs->nachId($o2)['kennung'];
pruefe(preg_match('/^KBS-\d{6}$/', $k1) === 1 && preg_match('/^KBS-\d{6}$/', $k2) === 1, 'Neue Organisationen bekommen eine ID im Format KBS-123456');
pruefe($k1 !== $k2, 'Die IDs sind verschieden');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_organisationen' AND INDEX_NAME = 'uq_kbs_organisationen_kennung' AND NON_UNIQUE = 0")->fetchColumn() === 1,
    'Die Datenbank erzwingt eindeutige IDs');

pruefe(Organisationen::kennungNormalisieren(' kbs-012345 ') === 'KBS-012345' && Organisationen::kennungNormalisieren('012345') === 'KBS-012345'
    && Organisationen::kennungNormalisieren('KBS 012345') === 'KBS-012345' && Organisationen::kennungNormalisieren('KBS-12345') === ''
    && Organisationen::kennungNormalisieren('ABC-012345') === '', 'Eingabe der ID wird vereinheitlicht, falsche Formate abgelehnt');

// Anmeldung
$b = $auth->pruefen('admin-kennung-a', 'Geheim-Wort-1', '10.7.0.1', null, $k1);
pruefe((int)$b['org_id'] === $o1, 'Anmeldung mit richtiger ID, Benutzername und Passwort');
pruefe((int)$auth->pruefen('admin-kennung-a', 'Geheim-Wort-1', '10.7.0.1', null, strtolower(substr($k1, 4)))['org_id'] === $o1, 'ID auch ohne „KBS-“ und klein geschrieben');
erwarteFehler(fn() => $auth->pruefen('admin-kennung-a', 'Geheim-Wort-1', '10.7.0.2'), 'Organisations-ID, Benutzername oder Passwort ist falsch', 'Ohne ID keine Anmeldung');
erwarteFehler(fn() => $auth->pruefen('admin-kennung-a', 'Geheim-Wort-1', '10.7.0.2', null, $k2), 'falsch', 'ID einer anderen Organisation wird abgelehnt');
$versuche = (int)$pdo->query("SELECT COUNT(*) FROM kbs_anmeldeversuche WHERE schluessel LIKE 'u:%admin-kennung-a'")->fetchColumn();
pruefe($versuche === 2, 'Falsche oder fehlende ID zählt als Fehlversuch');

// Plattform-Administratoren haben keine Organisation: Feld leer oder ihr Benutzername als ID
(new Plattform($pdo))->adminAnlegen('kennung.admin', 'Kennung-Admin', 'Geheim-Wort-1');
pruefe(!empty($auth->pruefen('kennung.admin', 'Geheim-Wort-1', '10.7.0.3')['plattform_admin']), 'Plattform-Admin meldet sich ohne ID an');
pruefe(!empty($auth->pruefen('kennung.admin', 'Geheim-Wort-1', '10.7.0.3', null, ' Kennung.Admin ')['plattform_admin']), 'Plattform-Admin meldet sich mit seinem Benutzernamen als ID an');
erwarteFehler(fn() => $auth->pruefen('kennung.admin', 'Geheim-Wort-1', '10.7.0.4', null, 'admin.andere'), 'falsch', 'Plattform-Admin mit fremdem Namen als ID wird abgelehnt');
erwarteFehler(fn() => $auth->pruefen('kennung.admin', 'Geheim-Wort-1', '10.7.0.4', null, $k1), 'falsch', 'Plattform-Admin mit einer Organisations-ID wird abgelehnt');

// Mails
$org = $orgs->nachId($o1);
$admin = ['name' => 'Admin kennung-a', 'email' => 'admin@kennung-a.test', 'benutzername' => 'admin-kennung-a'];
$eingang = Freigabe::eingangMail($org, $admin, 'https://beispiel.test/anmelden.php');
pruefe(str_contains($eingang['betreff'], $k1) && str_contains(MailVorlage::text($eingang), 'Organisations-ID: ' . $k1)
    && str_contains(MailVorlage::text($eingang), 'Benutzername: admin-kennung-a') && !str_contains(MailVorlage::text($eingang), 'Geheim-Wort'),
    'Registrierungsmail nennt ID und Benutzername, aber kein Passwort');
pruefe(str_contains(MailVorlage::html($eingang), $k1), 'ID steht auch in der HTML-Fassung');
pruefe(str_contains(MailVorlage::text(Freigabe::bestaetigungMail($org, $admin, 'https://beispiel.test/anmelden.php')), $k1), 'Freischalt-Mail nennt die ID');
pruefe(str_contains(MailVorlage::text(Freigabe::anfrageMail($org, $admin, 'https://beispiel.test/freigabe.php')), $k1), 'Betreiber-Mail nennt die ID');
pruefe(str_contains(MailVorlage::text(Plattform::entsperrtMail($org, $admin, 'https://beispiel.test/anmelden.php')), $k1), 'Entsperr-Mail nennt die ID');

// Nachrüsten: bestehende Organisationen ohne ID bekommen eine
$pdo->exec('ALTER TABLE kbs_organisationen DROP INDEX uq_kbs_organisationen_kennung, DROP COLUMN kennung');
Db::nachruesten($pdo);
$ohne = (int)$pdo->query("SELECT COUNT(*) FROM kbs_organisationen WHERE kennung IS NULL OR kennung NOT REGEXP '^KBS-[0-9]{6}$'")->fetchColumn();
$doppelt = (int)$pdo->query('SELECT COUNT(*) - COUNT(DISTINCT kennung) FROM kbs_organisationen')->fetchColumn();
pruefe($ohne === 0 && $doppelt === 0, 'Nachrüsten vergibt allen bestehenden Organisationen eine eindeutige ID');
