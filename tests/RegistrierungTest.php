<?php
// Registrierung, Benutzer, Anmeldung, Captcha, Themen
$pdo = Db::get();
// Plattform-Abrechnung ausdrücklich aus (unabhängig von ABRECHNUNG_AB in der config.php); am Ende zurückgesetzt
PlattformAbrechnung::$startFuerTests = '';

[$orgA, $adminA] = testOrg($pdo, 'reg-a', 'euer');
pruefe($orgA > 0 && $adminA > 0, 'Organisation mit Admin registriert');
$org = (new Organisationen($pdo))->nachId($orgA);
pruefe($org['fibu_modus'] === 'euer', 'FIBU-Modus bei der Registrierung gesetzt');
$k = $pdo->prepare('SELECT COUNT(*) FROM kbs_euer_kategorien WHERE org_id = ?');
$k->execute([$orgA]);
pruefe((int)$k->fetchColumn() === count(Fibu::EUER_KATEGORIEN['einnahme']) + count(Fibu::EUER_KATEGORIEN['ausgabe']), 'EÜR-Kategorien angelegt');

// Registerfeld: Vereine stehen im Vereinsregister
pruefe(Organisationen::registerBezeichnung('e. V.') === 'Vereinsregister', 'e. V.: Vereinsregister');
pruefe(Organisationen::registerBezeichnung('GmbH') === 'Handelsregister' && Organisationen::registerBezeichnung('') === 'Handelsregister', 'Sonst: Handelsregister');

// Benutzernamen sind je Organisation eindeutig: Eine andere Organisation darf denselben Namen vergeben.
[$orgA2, $adminA2] = testOrg($pdo, 'reg-a');
pruefe($orgA2 !== $orgA && $adminA2 !== $adminA, 'Gleicher Benutzername in einer anderen Organisation erlaubt');
erwarteFehler(fn() => (new Benutzer($pdo, $orgA))->anlegen(['name' => 'Doppelt', 'email' => 'd@reg-a.test', 'benutzername' => 'Admin-Reg-A',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1']), 'schon vergeben', 'In derselben Organisation bleibt der Name eindeutig');
$kA = (new Organisationen($pdo))->nachId($orgA)['kennung'];
$kA2 = (new Organisationen($pdo))->nachId($orgA2)['kennung'];
$authReg = new Auth($pdo);
pruefe((int)$authReg->pruefen('admin-reg-a', 'Geheim-Wort-1', '10.7.0.1', null, $kA)['id'] === $adminA
    && (int)$authReg->pruefen('admin-reg-a', 'Geheim-Wort-1', '10.7.0.1', null, $kA2)['id'] === $adminA2,
    'Anmeldung findet den Benutzer über Organisations-ID und Benutzername');
$pdo->prepare('UPDATE kbs_benutzer SET passwort_hash = ? WHERE id = ?')->execute([Benutzer::hash('Anderes-Wort-2'), $adminA2]);
erwarteFehler(fn() => $authReg->pruefen('admin-reg-a', 'Anderes-Wort-2', '10.7.0.1', null, $kA), 'falsch', 'Passwort des gleichnamigen Benutzers gilt nicht in der anderen Organisation');
erwarteFehler(fn() => $authReg->pruefen('admin-reg-a', 'Geheim-Wort-1', '10.7.0.1'), 'falsch', 'Ohne Organisations-ID keine Anmeldung als Benutzer einer Organisation');
$pdo->exec("DELETE FROM kbs_anmeldeversuche WHERE schluessel LIKE '%10.7.0.1' OR schluessel LIKE 'u:%admin-reg-a'");
(new Plattform($pdo))->loeschen($orgA2);
erwarteFehler(fn() => testOrg($pdo, 'reg-b', null, ['iban' => 'DE89370400440532013001']), 'IBAN', 'Falsche IBAN abgelehnt');
pruefe(Organisationen::ibanGueltig('DE89370400440532013000'), 'Gültige IBAN erkannt');
erwarteFehler(fn() => testOrg($pdo, 'reg-c', null, ['thema' => 'logo']), 'Logo', 'Logo-Thema ohne Farben abgelehnt');
erwarteFehler(fn() => testOrg($pdo, 'reg-d', null, ['email' => 'kaputt']), 'E-Mail', 'Ungültige E-Mail abgelehnt');
erwarteFehler(fn() => Benutzer::pruefePasswort('kurz', 'kurz'), 'mindestens', 'Zu kurzes Passwort abgelehnt');
erwarteFehler(fn() => Benutzer::pruefePasswort('nurbuchstaben', 'nurbuchstaben'), 'Ziffer', 'Passwort ohne Ziffer abgelehnt');
$cnt = count(array_filter($pdo->query('SELECT name FROM kbs_organisationen')->fetchAll(PDO::FETCH_COLUMN), fn($n) => str_starts_with($n, 'Test reg-')));
pruefe($cnt === 1, 'Fehlgeschlagene Registrierungen hinterlassen keine Organisation');

// Logo-Thema mit gültigen Farben
[$orgL] = testOrg($pdo, 'reg-logo', null, ['thema' => 'logo', 'thema_primaer' => '#FFCC00', 'thema_akzent' => '#0055aa']);
$l = (new Organisationen($pdo))->nachId($orgL);
pruefe($l['thema_primaer'] === '#ffcc00', 'Logo-Farben gespeichert (klein geschrieben)');
$v = Themen::variablen('logo', $l['thema_primaer'], $l['thema_akzent']);
pruefe(Themen::kontrast($v['--kbs-primaer'], '#ffffff') >= 4.5, 'Helle Logofarbe wird für weiße Schrift abgedunkelt');
foreach (array_keys(Themen::THEMEN) as $t) {
    $v = Themen::variablen($t);
    pruefe(Themen::kontrast($v['--kbs-primaer-text'], $v['--kbs-primaer']) >= 4.5, "Thema $t: Text auf Primärfarbe lesbar");
    pruefe(Themen::kontrast($v['--kbs-leise'], $v['--kbs-papier']) >= 4.5, "Thema $t: leiser Text auf Papier lesbar");
}

// Anmeldung und Sperre
$auth = new Auth($pdo);
$b = $auth->pruefen('ADMIN-reg-a', 'Geheim-Wort-1', '10.0.0.1', null, kennungVon('ADMIN-reg-a'));
pruefe((int)$b['org_id'] === $orgA, 'Anmeldung (Groß-/Kleinschreibung egal) liefert die richtige Organisation');
for ($i = 0; $i < Auth::MAX_VERSUCHE_NAME; $i++) {
    try {
        $auth->pruefen('admin-reg-a', 'falsch', '10.0.0.2', null, kennungVon('admin-reg-a'));
    } catch (EingabeFehler) {
    }
}
erwarteFehler(fn() => $auth->pruefen('admin-reg-a', 'Geheim-Wort-1', '10.0.0.3', null, kennungVon('admin-reg-a')), 'gesperrt', 'Nach 5 Fehlversuchen gesperrt – auch mit richtigem Passwort');
pruefe((function () use ($auth) {
    try {
        $auth->pruefen('admin-reg-a', 'Geheim-Wort-1', '10.0.0.3', time() + Auth::SPERRE_MINUTEN * 60 + 5, kennungVon('admin-reg-a'));
        return true;
    } catch (EingabeFehler) {
        return false;
    }
})(), 'Sperre läuft nach 15 Minuten ab');
erwarteFehler(fn() => $auth->pruefen('gibt-es-nicht', 'egal-egal-1', '10.0.0.4'), 'falsch', 'Unbekannter Benutzer: gleiche Meldung wie falsches Passwort');

// Benutzerverwaltung: letzter Admin bleibt
$ben = new Benutzer($pdo, $orgA);
erwarteFehler(fn() => $ben->setzeRolleUndStatus($adminA, 'mitglied', true), 'mindestens einen', 'Letzter Admin kann nicht herabgestuft werden');
$m = $ben->anlegen(['name' => 'Max Mitglied', 'email' => 'max@reg-a.test', 'benutzername' => 'max-reg-a', 'passwort' => 'Mitglied-Pass-1', 'passwort2' => 'Mitglied-Pass-1']);
pruefe((new Benutzer($pdo, $orgL))->nachId($m) === null, 'Benutzer einer anderen Organisation ist nicht sichtbar');

// Captcha
$aufgabe = Captcha::aufgabe(2000);
$jetzt = time();
$post = ['captcha' => Captcha::loesen($aufgabe), 'formular_start' => Captcha::startMarke($jetzt - 10)];
Captcha::pruefen($pdo, $post, $jetzt);
pruefe(true, 'Gelöstes Captcha wird angenommen');
erwarteFehler(fn() => Captcha::pruefen($pdo, $post, $jetzt), 'schon verwendet', 'Captcha-Lösung gilt nur einmal');
$a2 = Captcha::aufgabe(2000);
erwarteFehler(fn() => Captcha::pruefen($pdo, ['captcha' => Captcha::loesen($a2), 'formular_start' => Captcha::startMarke($jetzt)], $jetzt), 'zu schnell', 'Zu schnelles Absenden abgelehnt');
erwarteFehler(fn() => Captcha::pruefen($pdo, ['captcha' => Captcha::loesen($a2), 'formular_start' => Captcha::startMarke($jetzt - 10), Captcha::HONIGTOPF => 'x'], $jetzt), 'fehlgeschlagen', 'Ausgefüllter Honigtopf abgelehnt');
$falsch = json_decode(base64_decode(Captcha::loesen($a2)), true);
$falsch['zahl']++;
erwarteFehler(fn() => Captcha::pruefen($pdo, ['captcha' => base64_encode(json_encode($falsch)), 'formular_start' => Captcha::startMarke($jetzt - 10)], $jetzt), 'fehlgeschlagen', 'Falsche Lösung abgelehnt');
erwarteFehler(fn() => Captcha::pruefen($pdo, ['captcha' => Captcha::loesen($a2), 'formular_start' => Captcha::startMarke($jetzt - 10)], $jetzt + 700), 'abgelaufen', 'Abgelaufene Aufgabe abgelehnt');
erwarteFehler(fn() => Captcha::pruefen($pdo, ['captcha' => '', 'formular_start' => Captcha::startMarke($jetzt - 10)], $jetzt), 'kein Roboter', 'Fehlende Lösung abgelehnt');

// Krypto
$c = Krypto::verschluesseln('sk-ant-geheim');
pruefe($c !== 'sk-ant-geheim' && Krypto::entschluesseln($c) === 'sk-ant-geheim', 'Verschlüsselung hin und zurück');
pruefe(Krypto::entschluesseln(substr($c, 0, -2) . 'AA') === null, 'Manipulierter Geheimtext wird erkannt');

PlattformAbrechnung::$startFuerTests = null;
