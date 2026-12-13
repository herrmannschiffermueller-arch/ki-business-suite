<?php
// „Passwort ändern?“: neues Passwort per Mail, bisheriges gilt weiter, Ablauf, Begrenzung, keine Auskunft über Benutzer
$pdo = Db::get();
[$org, $benutzerId] = testOrg($pdo, 'pwneu');
$kennung = kennungVon('admin-pwneu');
$auth = new Auth($pdo);
$pn = new PasswortNeu($pdo);
$post = [];
$senden = function (string $an, string $name, array $mail) use (&$post) {
    $post[] = ['an' => $an, 'name' => $name, 'mail' => $mail];
};
$url = 'https://example.test/anmelden.php';
$zaehlerLeeren = fn() => $pdo->exec("DELETE FROM kbs_anmeldeversuche WHERE schluessel LIKE 'pw%'");

// Passwort-Erzeugung
$alleGut = true;
for ($i = 0; $i < 200; $i++) {
    $p = PasswortNeu::erzeugen();
    try {
        Benutzer::pruefePasswort($p, $p);
    } catch (EingabeFehler) {
        $alleGut = false;
    }
    $alleGut = $alleGut && strlen($p) === 10 && preg_match('/[A-Z]/', $p) && preg_match('/[a-z]/', $p) && preg_match('/[2-9]/', $p)
        && preg_match('/[!#$%&*+\-=?@]/', $p) && !preg_match('/[0O1lI]/', $p);
}
pruefe($alleGut, 'Erzeugte Passwörter: 10 Zeichen, gemischt, ohne verwechselbare Zeichen, erfüllen die Passwortregel');
pruefe(PasswortNeu::erzeugen() !== PasswortNeu::erzeugen(), 'Passwörter sind zufällig');

// Keine Mail bei falschen Angaben
pruefe(!$pn->anfordern('KBS-000000', 'admin-pwneu', '10.7.0.1', $url, $senden), 'Falsche Organisations-ID: keine Mail');
pruefe(!$pn->anfordern($kennung, 'gibt-es-nicht', '10.7.0.1', $url, $senden), 'Unbekannter Benutzer: keine Mail');
pruefe(!$pn->anfordern('', 'admin-pwneu', '10.7.0.1', $url, $senden), 'Ohne Organisations-ID: keine Mail');
pruefe($post === [], 'Nichts versendet');

// Anfordern
$zaehlerLeeren();
pruefe($pn->anfordern(strtolower(substr($kennung, 4)), 'Admin-PWneu', '10.7.0.2', $url, $senden), 'Mail mit neuem Passwort (ID ohne „KBS-“, Name in anderer Schreibweise)');
$mail = $post[0]['mail'];
$angaben = array_column($mail['angaben'], 1, 0);
$neu = $angaben['Neues Passwort'];
pruefe($post[0]['an'] === 'admin@pwneu.test' && strlen($neu) === 10, 'An die hinterlegte Adresse, Passwort mit 10 Zeichen');
pruefe($angaben['Organisations-ID'] === $kennung && $angaben['Benutzername'] === 'admin-pwneu' && $mail['knopf']['url'] === $url, 'Mail nennt ID, Benutzername und Anmeldelink');
pruefe(str_contains(MailVorlage::html($mail), e($neu)) && str_contains(MailVorlage::text($mail), $neu), 'Passwort steht in HTML- und Textfassung');
$hashNeu = (string)$pdo->query("SELECT neues_passwort_hash FROM kbs_benutzer WHERE id = $benutzerId")->fetchColumn();
pruefe($hashNeu !== '' && $hashNeu !== $neu && password_verify($neu, $hashNeu), 'In der Datenbank nur der Hash');

// Bisheriges Passwort gilt weiter – und verwirft das neue
$b = $auth->pruefen('admin-pwneu', 'Geheim-Wort-1', '10.7.0.3', null, $kennung);
pruefe(empty($b['mit_neuem_passwort']) && !isset($b['neues_passwort_hash']), 'Anmeldung mit dem bisherigen Passwort klappt weiter');
pruefe($pdo->query("SELECT neues_passwort_hash FROM kbs_benutzer WHERE id = $benutzerId")->fetchColumn() === null, 'Dabei wird das angeforderte Passwort verworfen');
erwarteFehler(fn() => $auth->pruefen('admin-pwneu', $neu, '10.7.0.3', null, $kennung), 'falsch', 'Verworfenes neues Passwort gilt nicht mehr');

// Anmeldung mit dem neuen Passwort ersetzt das bisherige
$zaehlerLeeren();
$pn->anfordern($kennung, 'admin-pwneu', '10.7.0.4', $url, $senden);
$neu = array_column($post[1]['mail']['angaben'], 1, 0)['Neues Passwort'];
erwarteFehler(fn() => $auth->pruefen('admin-pwneu', $neu, '10.7.0.4', null, 'KBS-000000'), 'falsch', 'Neues Passwort nur mit richtiger Organisations-ID');
$b = $auth->pruefen('admin-pwneu', $neu, '10.7.0.4', null, $kennung);
pruefe(!empty($b['mit_neuem_passwort']), 'Anmeldung mit dem neuen Passwort (Hinweis zum Ändern)');
erwarteFehler(fn() => $auth->pruefen('admin-pwneu', 'Geheim-Wort-1', '10.7.0.5', null, $kennung), 'falsch', 'Danach gilt das bisherige Passwort nicht mehr');
pruefe(empty($auth->pruefen('admin-pwneu', $neu, '10.7.0.5', null, $kennung)['mit_neuem_passwort']), 'Das neue ist jetzt das eigentliche Passwort');

// Ablauf nach 24 Stunden
$zaehlerLeeren();
$jetzt = time();
$pn->anfordern($kennung, 'admin-pwneu', '10.7.0.6', $url, $senden, $jetzt);
$abgelaufen = array_column($post[2]['mail']['angaben'], 1, 0)['Neues Passwort'];
erwarteFehler(fn() => $auth->pruefen('admin-pwneu', $abgelaufen, '10.7.0.6', $jetzt + 25 * 3600, $kennung), 'falsch', 'Neues Passwort verfällt nach 24 Stunden');

// Eigenes Passwort ändern verwirft ein offenes neues
(new Benutzer($pdo, $org))->passwortAendern($benutzerId, $neu, 'Eigenes-Wort-2', 'Eigenes-Wort-2');
pruefe($pdo->query("SELECT neues_passwort_hash FROM kbs_benutzer WHERE id = $benutzerId")->fetchColumn() === null, 'Passwort ändern verwirft ein angefordertes Passwort');

// Gesperrte Organisation und inaktive Benutzer bekommen nichts
$zaehlerLeeren();
$vorher = count($post);
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'gesperrt' WHERE id = ?")->execute([$org]);
pruefe(!$pn->anfordern($kennung, 'admin-pwneu', '10.7.0.7', $url, $senden) && count($post) === $vorher, 'Gesperrte Organisation: keine Mail');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = ?")->execute([$org]);

// Begrenzung: 3 je Benutzername und Stunde, 10 je IP
$zaehlerLeeren();
for ($i = 0; $i < 3; $i++) {
    $pn->anfordern($kennung, 'admin-pwneu', '10.7.1.' . $i, $url, $senden);
}
erwarteFehler(fn() => $pn->anfordern($kennung, 'admin-pwneu', '10.7.0.8', $url, $senden), 'Zu viele', 'Höchstens drei Anforderungen je Benutzername und Stunde');
for ($i = 0; $i < 10; $i++) {
    $pn->anfordern($kennung, 'name-' . $i, '10.7.0.9', $url, $senden);
}
erwarteFehler(fn() => $pn->anfordern($kennung, 'noch-einer', '10.7.0.9', $url, $senden), 'Zu viele', 'Höchstens zehn Anforderungen je IP und Stunde');
