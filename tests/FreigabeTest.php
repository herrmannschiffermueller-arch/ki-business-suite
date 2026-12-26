<?php
// Freigabe selbst registrierter Organisationen
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$admin = ['name' => 'Frieda Frei', 'email' => 'frieda@frei.test', 'benutzername' => 'frieda-frei', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'];
[$orgF] = $orgs->registrieren(['name' => 'Frei GmbH', 'strasse' => 'Weg 2', 'plz' => '91541', 'ort' => 'Rothenburg', 'email' => 'info@frei.test', 'thema' => 'hanse'], $admin, null, true);
pruefe($orgs->nachId($orgF)['freigabe_status'] === 'wartend', 'Selbst registrierte Organisation wartet auf Freigabe');

$auth = new Auth($pdo);
erwarteFehler(fn() => $auth->pruefen('frieda-frei', 'Geheim-Wort-1', '10.1.0.1', null, kennungVon('frieda-frei')), 'noch nicht freigeschaltet', 'Anmeldung vor der Freigabe abgelehnt');
erwarteFehler(fn() => $auth->pruefen('frieda-frei', 'falsch-falsch-1', '10.1.0.1', null, kennungVon('frieda-frei')), 'falsch', 'Falsches Passwort verrät den Wartestatus nicht');

$s = Freigabe::schluesselErzeugen($pdo, $orgF);
$gespeichert = $pdo->query("SELECT freigabe_schluessel FROM kbs_organisationen WHERE id = $orgF")->fetchColumn();
pruefe($gespeichert === hash('sha256', $s) && $gespeichert !== $s, 'Nur der Hash des Freigabe-Schlüssels steht in der Datenbank');
pruefe(Freigabe::finden($pdo, $orgF, str_repeat('0', 64)) === null, 'Falscher Schlüssel findet nichts');
pruefe(Freigabe::finden($pdo, $orgF + 1, $s) === null, 'Schlüssel gilt nur für seine Organisation');
$f = Freigabe::finden($pdo, $orgF, $s);
pruefe($f !== null && $f['admin']['benutzername'] === 'frieda-frei', 'Freigabeseite findet Organisation samt Administrator');

$m = Freigabe::anfrageMail($f, $f['admin'], 'https://beispiel.test/freigabe.php?org=' . $orgF . '&s=' . $s);
$mText = MailVorlage::text($m);
pruefe(str_contains($mText, 'Frei GmbH') && str_contains($mText, 'frieda-frei') && str_contains($mText, $s), 'Freigabe-Mail nennt Organisation, Benutzername und Link');
$mHtml = MailVorlage::html($m);
pruefe(str_contains($mHtml, 'cid:kbs-logo') && str_contains($mHtml, 'Registrierung prüfen') && str_contains($mHtml, 'org=' . $orgF . '&amp;s=' . $s), 'Freigabe-Mail im Design der Suite: Logo per CID und Knopf mit Link');
pruefe(!str_contains($mHtml, 'Schiffermüller') && !str_contains($mHtml, 'hsc-portrait'), 'Freigabe-Mail ohne HSC-SA-Signatur und Porträt');
$bild = MailVorlage::html(['betreff' => 'X', 'text' => '<b>Test</b>'], ['kbs-logo' => 'data:image/jpeg;base64,AA==']);
pruefe(str_contains($bild, 'data:image/jpeg;base64,AA==') && str_contains($bild, '&lt;b&gt;Test') && !str_contains($bild, '<b>Test'), 'Vorschau mit eingebettetem Logo, Text wird maskiert');
pruefe(array_map('is_file', MailVorlage::bilder()) === ['kbs-logo' => true], 'Mail-Logo liegt unter assets/img');
$best = MailVorlage::text(Freigabe::bestaetigungMail($f, $f['admin'], 'https://beispiel.test/anmelden.php'));
pruefe(Freigabe::bestaetigungMail($f, $f['admin'], 'x')['von'] === 'noreply@hsc-sa.de' && Freigabe::eingangMail($f, $f['admin'], 'x')['von'] === 'noreply@hsc-sa.de',
    'Eingangs- und Bestätigungsmail an den Klienten kommen von noreply@hsc-sa.de');
$gesperrt = Plattform::gesperrtMail($f, $f['admin']);
pruefe($gesperrt['von'] === 'noreply@hsc-sa.de' && Plattform::geloeschtMail($f, $f['admin'])['von'] === 'noreply@hsc-sa.de'
    && !str_contains(MailVorlage::text($gesperrt), 'antworten Sie'), 'Plattform-Mails an den Klienten von noreply, ohne Bitte um Antwort');
pruefe(str_contains($best, 'frieda-frei') && str_contains($best, 'https://beispiel.test/anmelden.php'), 'Bestätigung nennt Benutzername und Anmeldelink');
pruefe(Freigabe::empfaenger() === 'kbs-admin@hsc-sa.de', 'Freigabe-Mail geht an kbs-admin@hsc-sa.de');
$zustimmung = [$mText, MailVorlage::text(Freigabe::eingangMail($f, $f['admin'], 'x'))];
foreach (['Betreiber-Mail', 'Eingangs-Mail'] as $i => $welche) {
    $t = $zustimmung[$i];
    pruefe(str_contains($t, 'verbindlich akzeptiert') && str_contains($t, Agb::STAND) && str_contains($t, Avv::STAND), $welche . ' nennt die Zustimmung zu AGB und AVV samt Stand');
}
pruefe(str_contains($best, 'verbindlich akzeptiert') && str_contains($best, 'AGB') && str_contains($best, 'AVV'), 'Bestätigung nennt die Zustimmung zu AGB und AVV');

// Mailversand abfangen
$gesendet = [];
Mail::$abfangen = function (string $an, array $mail) use (&$gesendet): void { $gesendet[] = [$an, $mail]; };
Mail::senden(Freigabe::empfaenger(), '', $m);
pruefe(count($gesendet) === 1 && $gesendet[0][0] === 'kbs-admin@hsc-sa.de', 'Mail wird über Mail::senden verschickt');
Mail::$abfangen = null;

pruefe(Freigabe::genehmigen($pdo, $orgF, $s) !== null, 'Genehmigen mit gültigem Link');
pruefe($orgs->nachId($orgF)['freigabe_status'] === 'freigegeben', 'Organisation ist freigegeben');
pruefe(Freigabe::genehmigen($pdo, $orgF, $s) === null, 'Freigabe-Link lässt sich nur einmal benutzen');
pruefe(Freigabe::ablehnen($pdo, $orgF, $s) === null, 'Freigegebene Organisation lässt sich über den alten Link nicht löschen');
$b = $auth->pruefen('frieda-frei', 'Geheim-Wort-1', '10.1.0.2', null, kennungVon('frieda-frei'));
pruefe((int)$b['org_id'] === $orgF, 'Nach der Freigabe ist die Anmeldung möglich');

// Ablehnen löscht
[$orgX] = $orgs->registrieren(['name' => 'Spam AG', 'strasse' => 'Weg 3', 'plz' => '91541', 'ort' => 'Rothenburg', 'email' => 'info@spam.test', 'thema' => 'hanse'],
    ['name' => 'Sam Spam', 'email' => 'sam@spam.test', 'benutzername' => 'sam-spam', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], null, true);
$sx = Freigabe::schluesselErzeugen($pdo, $orgX);
pruefe(Freigabe::ablehnen($pdo, $orgX, $sx) !== null, 'Ablehnen mit gültigem Link');
pruefe($orgs->nachId($orgX) === null, 'Abgelehnte Organisation ist gelöscht');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_benutzer WHERE benutzername = 'sam-spam'")->fetchColumn() === 0, 'Benutzer der abgelehnten Organisation gelöscht, Name wieder frei');

// Bestehende (alte) Organisationen bleiben freigegeben
[$orgAlt] = testOrg($pdo, 'frei-alt');
pruefe($orgs->nachId($orgAlt)['freigabe_status'] === 'freigegeben', 'Ohne Freigabepflicht angelegte Organisationen sind freigegeben');

// Vertragsstart nach der Freigabe (freigabe.php, Plattform-Verwaltung): erste Jahresrechnung über die Plattform-Abrechnung
$post = [];
Mail::$abfangen = function (string $an, array $mail, array $anhaenge = []) use (&$post): void { $post[] = [$an, $mail]; };
$hinweise = function () use (&$post): array {
    return array_values(array_filter($post, fn($p) => $p[0] === Freigabe::empfaenger() && str_contains((string)$p[1]['betreff'], 'Abrechnung nicht eingeschaltet')));
};
$neueOrg = function (string $kuerzel, string $zahlungsweise) use ($orgs, $pdo): array {
    [$id] = $orgs->registrieren(['name' => "Start $kuerzel GmbH", 'strasse' => 'Weg 5', 'plz' => '91541', 'ort' => 'Rothenburg', 'email' => "info@$kuerzel.test", 'thema' => 'hanse'],
        ['name' => "Admin $kuerzel", 'email' => "admin@$kuerzel.test", 'benutzername' => "admin-$kuerzel", 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], null, true);
    Apps::paketeSpeichern($pdo, $id, ['komplett']);
    Apps::zahlungsweiseSpeichern($pdo, $id, $zahlungsweise);
    Apps::orgPreiseSpeichern($pdo, $id, ['paket_komplett' => '30,00']); // eigener Preis: unabhängig von der Preisliste
    return [$id, Freigabe::schluesselErzeugen($pdo, $id)];
};
$abrZeilen = function (int $org, ?string $art = null) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ?' . ($art !== null ? ' AND art = ?' : ''));
    $stmt->execute($art !== null ? [$org, $art] : [$org]);
    return (int)$stmt->fetchColumn();
};
PlattformAbrechnung::$startFuerTests = date('Y-m-d');
[$orgJ, $sJ] = $neueOrg('start-jahr', 'jaehrlich');
pruefe(Freigabe::genehmigen($pdo, $orgJ, $sJ) !== null, 'Jahreskunde genehmigt');
pruefe((new PlattformAbrechnung($pdo))->voraussetzungen() !== [], 'Betreiber-Organisation hier unvollständig');
$geworfen = null;
try {
    PlattformAbrechnung::vertragsstart($pdo, $orgJ);
} catch (Throwable $ex) {
    $geworfen = $ex;
}
pruefe($geworfen === null, 'Vertragsstart wirft auch bei unvollständigem Betreiber nichts');
pruefe($abrZeilen($orgJ, 'jahr') === 1 && $abrZeilen($orgJ) === 1, 'Nach Freigabe und Vertragsstart hat der Jahreskunde genau eine Jahreszeile');
$plattformF = new Plattform($pdo);
$plattformF->sperren($orgJ);
$plattformF->freigeben($orgJ);
PlattformAbrechnung::vertragsstart($pdo, $orgJ);
PlattformAbrechnung::vertragsstart($pdo, $orgJ);
pruefe($abrZeilen($orgJ) === 1, 'Erneutes Freigeben bzw. Entsperren legt keine zweite Zeile an');
pruefe($hinweise() === [], 'Bei eingeschalteter Abrechnung kein Hinweis an den Betreiber');
$pdo->beginTransaction();
$geworfen = null;
try {
    PlattformAbrechnung::vertragsstart($pdo, $orgJ); // lauf() in einer Transaktion wirft – darf nicht nach außen dringen
} catch (Throwable $ex) {
    $geworfen = $ex;
}
$pdo->rollBack();
pruefe($geworfen === null, 'Ein Fehler der Abrechnung lässt die Freischaltung nicht scheitern');

// Abrechnung ausgeschaltet: keine Zeile, aber ein Hinweis an den Betreiber (nicht im Testzeitraum, nicht für den Betreiber)
PlattformAbrechnung::$startFuerTests = '';
[$orgK, $sK] = $neueOrg('start-aus', 'jaehrlich');
Freigabe::genehmigen($pdo, $orgK, $sK);
$post = [];
PlattformAbrechnung::vertragsstart($pdo, $orgK);
$h = $hinweise();
pruefe($abrZeilen($orgK) === 0 && count($post) === 1 && count($h) === 1, 'Abrechnung aus: keine Zeile, genau eine Mail an den Betreiber');
$hText = MailVorlage::text($h[0][1] ?? ['betreff' => '', 'text' => '']);
pruefe(str_contains($hText, 'Start start-aus GmbH') && str_contains($hText, 'jährlich: jetzt fällig') && str_contains($hText, 'bei Beginn am 1. sofort'), 'Hinweis nennt die Organisation und wann die Rechnung fällig ist');
[$orgN, $sN] = $neueOrg('start-null', 'jaehrlich');
Apps::orgPreiseSpeichern($pdo, $orgN, ['paket_komplett' => '0,00']);
Freigabe::genehmigen($pdo, $orgN, $sN);
$post = [];
PlattformAbrechnung::vertragsstart($pdo, $orgN);
pruefe($post === [], 'Bei 0,00 € kein Hinweis');
[$orgT, $sT] = $neueOrg('start-test', 'monatlich');
Apps::testStarten($pdo, $orgT);
Freigabe::genehmigen($pdo, $orgT, $sT);
$post = [];
PlattformAbrechnung::vertragsstart($pdo, $orgT);
pruefe($post === [], 'Im Testzeitraum kein Hinweis');

// Aufräumen: die Zeilen würde sonst der Lauf über alle Organisationen in PlattformAbrechnungTest ausführen
$pdo->exec("DELETE FROM kbs_plattform_abrechnungen WHERE kunde_org_id IN ($orgJ, $orgK, $orgT, $orgN)");
PlattformAbrechnung::$startFuerTests = null;
Mail::$abfangen = null;

// Nachrüsten einer alten Tabelle ohne Freigabe-Spalten
$pdo->exec('ALTER TABLE kbs_organisationen DROP COLUMN freigegeben_am, DROP COLUMN freigabe_schluessel, DROP COLUMN freigabe_status');
Db::nachruesten($pdo);
pruefe($orgs->nachId($orgAlt)['freigabe_status'] === 'freigegeben', 'Nachrüsten ergänzt die Spalten, bestehende Organisationen sind freigegeben');
