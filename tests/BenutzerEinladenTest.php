<?php
// Benutzer anlegen durch den Administrator: Erstpasswort per Willkommensmail, Pflicht zum eigenen Passwort, höchstens 20 aktive Benutzer
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'einladen');
$orgDaten = (new Organisationen($pdo))->nachId($org);
$ben = new Benutzer($pdo, $org);
$auth = new Auth($pdo);

$gesendet = [];
$senden = function (string $an, string $name, array $mail) use (&$gesendet): void {
    $gesendet[] = ['an' => $an, 'name' => $name, 'mail' => $mail];
};
$neuId = $ben->einladen(['name' => 'Hugo Strasser', 'email' => 'hugo@einladen.test', 'benutzername' => 'Hugo.Strasser'], 'mitglied',
    $orgDaten, 'https://kbs.test/anmelden.php', $senden);
$m = $gesendet[0]['mail'] ?? [];
$angaben = array_column($m['angaben'] ?? [], 1, 0);
$erst = (string)($angaben['Erstpasswort'] ?? '');
pruefe(count($gesendet) === 1 && $gesendet[0]['an'] === 'hugo@einladen.test' && $gesendet[0]['name'] === 'Hugo Strasser', 'Willkommensmail an die neue Person');
pruefe(($angaben['Organisations-ID'] ?? '') === $orgDaten['kennung'] && ($angaben['Benutzername'] ?? '') === 'hugo.strasser'
    && ($m['knopf']['url'] ?? '') === 'https://kbs.test/anmelden.php' && ($m['von'] ?? '') === Mail::noreply() && empty($m['stil']),
    'Mail im Design der Suite mit Organisations-ID, Benutzername, Anmelde-Knopf, von noreply');
pruefe(strlen($erst) === Benutzer::ERSTPASSWORT_LAENGE && preg_match('/[A-Z]/', $erst) && preg_match('/[a-z]/', $erst) && preg_match('/[2-9]/', $erst)
    && preg_match('/[^A-Za-z0-9]/', $erst), 'Erstpasswort zufällig, 16 Zeichen, mit Groß-, Kleinbuchstaben, Ziffer und Sonderzeichen');
pruefe(str_contains((string)$m['nachsatz'], 'eigenes Passwort') && str_contains((string)$m['betreff'], $orgDaten['name']), 'Mail erklärt den Passwortwechsel');
$roh = $pdo->query('SELECT passwort_hash, passwort_wechseln FROM kbs_benutzer WHERE id = ' . (int)$neuId)->fetch();
pruefe((int)$roh['passwort_wechseln'] === 1 && password_verify($erst, $roh['passwort_hash']) && !str_contains($roh['passwort_hash'], $erst),
    'Erstpasswort nur als Hash gespeichert, Wechsel vorgemerkt');

$b = $auth->pruefen('hugo.strasser', $erst, '10.9.9.1', null, $orgDaten['kennung']);
pruefe((int)$b['passwort_wechseln'] === 1, 'Anmeldung mit dem Erstpasswort meldet: Passwort muss geändert werden');
erwarteFehler(fn() => $ben->erstesPasswortSetzen($neuId, $erst, $erst), 'nicht das Erstpasswort', 'Erstpasswort darf nicht das neue Passwort sein');
erwarteFehler(fn() => $ben->erstesPasswortSetzen($neuId, 'Eigenes-Wort-9', 'Anderes-Wort-9'), 'stimmen nicht', 'Wiederholung muss stimmen');
$ben->erstesPasswortSetzen($neuId, 'Eigenes-Wort-9', 'Eigenes-Wort-9');
$b = $auth->pruefen('hugo.strasser', 'Eigenes-Wort-9', '10.9.9.1', null, $orgDaten['kennung']);
pruefe((int)$b['passwort_wechseln'] === 0, 'Nach dem eigenen Passwort keine Pflicht mehr');
erwarteFehler(fn() => $auth->pruefen('hugo.strasser', $erst, '10.9.9.1', null, $orgDaten['kennung']), 'falsch', 'Erstpasswort gilt danach nicht mehr');
pruefe((int)$pdo->query('SELECT passwort_wechseln FROM kbs_benutzer WHERE id = ' . (int)$adminId)->fetchColumn() === 0, 'Registrierter Administrator muss nicht wechseln');

// Scheitert der Versand, wird niemand angelegt
$gemeldet = false;
try {
    $ben->einladen(['name' => 'Ohne Mail', 'email' => 'x@einladen.test', 'benutzername' => 'ohne.mail'], 'mitglied', $orgDaten, 'u',
        function () { throw new RuntimeException('SMTP kaputt'); });
} catch (RuntimeException $ex) {
    $gemeldet = $ex->getMessage() === 'SMTP kaputt';
}
pruefe($gemeldet, 'Versandfehler wird gemeldet');
pruefe(!Benutzer::nameVergeben($pdo, $org, 'ohne.mail'), 'Ohne versandte Mail kein neuer Benutzer');
erwarteFehler(fn() => $ben->einladen(['name' => 'Doppelt', 'email' => 'd@einladen.test', 'benutzername' => 'hugo.strasser'], 'mitglied', $orgDaten, 'u', $senden),
    'schon vergeben', 'Vergebener Benutzername abgelehnt');
pruefe(count($gesendet) === 1, 'Bei Fehlern keine Mail');

// Höchstens 20 aktive Benutzer
for ($i = $ben->anzahlAktiv(); $i < Benutzer::STANDARD_MAX; $i++) {
    $ben->einladen(['name' => "Person $i", 'email' => "p$i@einladen.test", 'benutzername' => "person$i"], 'mitglied', $orgDaten, 'u', $senden);
}
pruefe($ben->anzahlAktiv() === 20, '20 aktive Benutzer angelegt');
erwarteFehler(fn() => $ben->einladen(['name' => 'Nummer 21', 'email' => 'p21@einladen.test', 'benutzername' => 'person21'], 'mitglied', $orgDaten, 'u', $senden),
    'bereits 20 aktive Benutzer', 'Der 21. Benutzer wird abgelehnt');
$letzter = Benutzer::nameVergeben($pdo, $org, 'person19') ? (int)$pdo->query("SELECT id FROM kbs_benutzer WHERE org_id = $org AND benutzername = 'person19'")->fetchColumn() : 0;
$ben->setzeRolleUndStatus($letzter, 'mitglied', false);
$ben->einladen(['name' => 'Nummer 21', 'email' => 'p21@einladen.test', 'benutzername' => 'person21'], 'mitglied', $orgDaten, 'u', $senden);
pruefe($ben->anzahlAktiv() === 20, 'Nach dem Deaktivieren eines Benutzers ist wieder Platz');
erwarteFehler(fn() => $ben->setzeRolleUndStatus($letzter, 'mitglied', true), 'bereits 20 aktive Benutzer', 'Reaktivieren über der Grenze abgelehnt');
[$andere] = testOrg($pdo, 'einladen-2');
pruefe((new Benutzer($pdo, $andere))->anzahlAktiv() === 1, 'Grenze zählt je Organisation');

// Höchstzahl je Organisation durch die Plattform-Verwaltung änderbar (Standard 20)
pruefe($ben->maxBenutzer() === 20 && (int)(new Organisationen($pdo))->nachId($andere)['max_benutzer'] === 20, 'Standard: höchstens 20 aktive Benutzer');
pruefe(Benutzer::maxBenutzerSetzen($pdo, $org, ' 22 ') === 22 && $ben->maxBenutzer() === 22, 'Plattform-Admin erhöht die Höchstzahl auf 22');
$ben->setzeRolleUndStatus($letzter, 'mitglied', true);
$ben->einladen(['name' => 'Nummer 22', 'email' => 'p22@einladen.test', 'benutzername' => 'person22'], 'mitglied', $orgDaten, 'u', $senden);
pruefe($ben->anzahlAktiv() === 22, 'Mit neuer Höchstzahl: Reaktivieren und Anlegen bis 22 möglich');
erwarteFehler(fn() => $ben->einladen(['name' => 'Nummer 23', 'email' => 'p23@einladen.test', 'benutzername' => 'person23'], 'mitglied', $orgDaten, 'u', $senden),
    'bereits 22 aktive Benutzer', 'Darüber hinaus abgelehnt');
foreach (['0', '1000', 'zehn', '-3', '2.5', ''] as $falsch) {
    erwarteFehler(fn() => Benutzer::maxBenutzerSetzen($pdo, $org, $falsch), 'ganze Zahl von 1 bis 999', "Ungültige Höchstzahl „{$falsch}“ abgelehnt");
}
pruefe($ben->maxBenutzer() === 22, 'Nach ungültiger Eingabe bleibt die Höchstzahl');
Benutzer::maxBenutzerSetzen($pdo, $org, 5);
pruefe($ben->anzahlAktiv() === 22 && $ben->maxBenutzer() === 5, 'Senken unter die aktuelle Zahl: bestehende Benutzer bleiben aktiv');
erwarteFehler(fn() => $ben->einladen(['name' => 'Zu viel', 'email' => 'z@einladen.test', 'benutzername' => 'zuviel'], 'mitglied', $orgDaten, 'u', $senden),
    'bereits 5 aktive Benutzer', 'Dann keine neuen Benutzer');
pruefe((new Benutzer($pdo, $andere))->maxBenutzer() === 20, 'Höchstzahl gilt nur für die eine Organisation');
$po = array_values(array_filter((new Plattform($pdo))->organisationen(), fn($o) => (int)$o['id'] === $org))[0];
pruefe((int)$po['max_benutzer'] === 5 && (int)$po['benutzer_aktiv'] === 22, 'Plattform-Liste zeigt Höchstzahl und aktive Benutzer');
