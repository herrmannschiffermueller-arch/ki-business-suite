<?php
// Geschützter Download des Datenexports (Kuendigung::abholen, Auth::downloadPruefen): nur mit Link und Passwort eines
// aktiven Administrators der Organisation, Sperre nach Fehlversuchen, Hinweise per Mail, Protokoll der Downloads,
// „Passwort ändern?“ im Status „beendet“, Erinnerung 7 Tage vor Linkablauf, verspätete Zustellung des Links
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$k = new Kuendigung($pdo);
$auth = new Auth($pdo);
$pw = 'Geheim-Wort-1';
$post = [];
$scheitern = [];
Mail::$abfangen = function (string $an, array $m) use (&$post, &$scheitern): void {
    if (in_array($an, $scheitern, true)) {
        throw new RuntimeException('Postfach nicht erreichbar');
    }
    $post[] = [$an, $m];
};
$an = function (string $adresse) use (&$post): array {
    return array_values(array_filter($post, fn($p) => $p[0] === $adresse));
};
$betreiber = fn(): array => $an(Freigabe::empfaenger());
$zaehlerLeeren = fn() => $pdo->exec('DELETE FROM kbs_anmeldeversuche');
$FEHLER = 'Link, Benutzername oder Passwort ist falsch oder der Link ist abgelaufen.';

// Laufende Kündigungen anderer Testdateien aus dem Weg (am Ende zurückgesetzt)
$fremde = $pdo->query('SELECT id, vertragsende FROM kbs_kuendigungen WHERE offen = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
$pdo->exec("UPDATE kbs_kuendigungen SET vertragsende = '2099-12-31' WHERE offen = 1");

$meine = [];
$gekuendigt = function (string $kuerzel) use ($pdo, $orgs, $k, $pw, &$meine): array {
    [$org, $adminId] = testOrg($pdo, $kuerzel);
    $meine[] = $org;
    $pdo->prepare("UPDATE kbs_organisationen SET freigegeben_am = '2026-01-10 09:00:00' WHERE id = ?")->execute([$org]);
    Apps::paketeSpeichern($pdo, $org, ['finanzen']);
    $kennung = (string)$orgs->nachId($org)['kennung'];
    $k->kuendigen($org, ['id' => $adminId], $pw, $kennung, strtotime('2026-12-05 10:00:00'));
    return [$org, $adminId, $kennung];
};
$tokenAus = function (array $mail): string {
    parse_str((string)parse_url($mail['knopf']['url'], PHP_URL_QUERY), $q);
    return (string)($q['t'] ?? '');
};
$amTagDanach = strtotime('2027-01-01 03:00:00');
$spaeter = strtotime('2027-01-05 10:00:00');

// ---------- Aufbau: beendete Organisation mit Export und Link, dazu Mitglied, inaktiver Admin, fremde Organisation ----------
[$org, $adminId, $kennung] = $gekuendigt('dl-a');
$ben = new Benutzer($pdo, $org);
$mitgliedId = $ben->anlegen(['name' => 'Mitglied dl-a', 'email' => 'mitglied@dl-a.test', 'benutzername' => 'mitglied-dl-a', 'passwort' => $pw, 'passwort2' => $pw]);
$inaktivId = $ben->anlegen(['name' => 'Inaktiv dl-a', 'email' => 'inaktiv@dl-a.test', 'benutzername' => 'inaktiv-dl-a', 'passwort' => $pw, 'passwort2' => $pw], 'admin');
$pdo->prepare('UPDATE kbs_benutzer SET aktiv = 0 WHERE id = ?')->execute([$inaktivId]);
[$orgB, , ] = $gekuendigt('dl-b');
$post = [];
$k->lauf($amTagDanach);
$z = $k->laufende($org);
$token = $tokenAus($an('admin@dl-a.test')[0][1]);
$tokenB = $tokenAus($an('admin@dl-b.test')[0][1]);
pruefe(preg_match('/^[0-9a-f]{64}$/', $token) === 1 && $z['status'] === 'beendet' && $z['export_datei'] !== null, 'Aufbau: Export und Link liegen vor');
pruefe($z['link_gesendet_am'] === '2027-01-01 03:00:00' && $z['link_bis'] === '2027-01-31 03:00:00', 'Link gilt 30 Tage ab der Zustellung');

// ---------- Richtige Angaben: Datei, Name, Größe ----------
$post = [];
$zaehlerLeeren();
$d = $k->abholen($token, 'Admin-DL-A', $pw, '10.9.0.1', $spaeter);
pruefe($d['datei'] === $z['export_datei'] && preg_match('/^kbs-export-' . preg_quote($kennung, '/') . '-2027-01-01\.zip$/', $d['name']) === 1, 'Richtig: Datei und Name ' . $d['name']);
$laenge = 0;
ExportAblage::ausgeben($d['datei'], function (string $b) use (&$laenge): void {
    $laenge += strlen($b);
});
pruefe($d['groesse'] === $laenge && $laenge > 0, 'Größe der entschlüsselten Datei für Content-Length');
$z = $k->laufende($org);
pruefe(json_decode((string)$z['downloads'], true) === ['2027-01-05 10:00:00'], 'Download protokolliert');
$kunde = $an('admin@dl-a.test');
pruefe(count($kunde) === 1 && str_contains($kunde[0][1]['betreff'], 'heruntergeladen'), 'Kunde bekommt einen Hinweis');
$kText = MailVorlage::text($kunde[0][1]);
pruefe(str_contains($kText, 'Guten Tag Admin dl-a') && str_contains($kText, 'Sie') && !str_contains($kText, ' du ') && str_contains($kText, '05.01.2027')
    && !str_contains($kText, $token), 'Hinweis in der Sie-Form mit Zeitpunkt, ohne Link-Schlüssel');
$bm = $betreiber();
pruefe(count($bm) === 1 && str_contains($bm[0][1]['betreff'], 'Download') && !str_contains(MailVorlage::text($bm[0][1]), $token), 'Betreiber erfährt vom ersten Download (ohne Schlüssel)');
pruefe(count($post) === 2, 'Sonst keine Mail');

$post = [];
$d2 = $k->abholen($token, 'admin-dl-a', $pw, '10.9.0.1', $spaeter + 3600);
$z = $k->laufende($org);
pruefe($d2['datei'] === $d['datei'] && json_decode((string)$z['downloads'], true) === ['2027-01-05 10:00:00', '2027-01-05 11:00:00'], 'Zweiter Download: zwei Zeitpunkte');
pruefe(count($an('admin@dl-a.test')) === 1 && $betreiber() === [], 'Zweiter Download: Kunde wieder informiert, Betreiber nicht');

// Ein gescheiterter Mailversand hält den Download nicht auf
$post = [];
$scheitern = ['admin@dl-a.test', Freigabe::empfaenger()];
$d3 = $k->abholen($token, 'admin-dl-a', $pw, '10.9.0.1', $spaeter + 7200);
$scheitern = [];
pruefe($d3['datei'] === $d['datei'] && count(json_decode((string)$k->laufende($org)['downloads'], true)) === 3, 'Mailfehler: Download trotzdem möglich und protokolliert');

// ---------- Fehlversuche: immer dieselbe Meldung ----------
$zaehlerLeeren();
$post = [];
$fall = function (string $t, string $name, string $passwort, string $text, ?int $wann = null) use ($k, $FEHLER, $spaeter): void {
    erwarteFehler(fn() => $k->abholen($t, $name, $passwort, '10.9.1.' . random_int(1, 250), $wann ?? $spaeter), $FEHLER, $text);
};
$fall(str_repeat('a', 64), 'admin-dl-a', $pw, 'Falscher Link');
$fall('kein-link', 'admin-dl-a', $pw, 'Link in falscher Form');
$fall('', 'admin-dl-a', $pw, 'Ohne Link');
$fall($token, 'admin-dl-a', 'falsch', 'Falsches Passwort');
$fall($token, 'mitglied-dl-a', $pw, 'Mitglied statt Administrator');
$fall($token, 'inaktiv-dl-a', $pw, 'Inaktiver Administrator');
$zaehlerLeeren();
$fall($token, 'admin-dl-b', $pw, 'Administrator einer anderen Organisation');
$fall($tokenB, 'admin-dl-a', $pw, 'Administrator mit dem Link einer anderen Organisation');
$fall($token, 'admin-dl-a', $pw, 'Abgelaufener Link', strtotime('2027-01-31 03:00:01'));
$d = $k->abholen($token, 'admin-dl-a', $pw, '10.9.2.1', strtotime('2027-01-31 03:00:00'));
pruefe($d['datei'] === $z['export_datei'], 'Bis zum Ablaufzeitpunkt gilt der Link');
pruefe($an('admin@dl-a.test') !== [] && count($post) === 1, 'Fehlversuche lösen keine Mail aus');
$roh = (string)$pdo->query('SELECT GROUP_CONCAT(schluessel) FROM kbs_anmeldeversuche')->fetchColumn();
pruefe(!str_contains($roh, $token) && !str_contains($roh, hash('sha256', $token)), 'Der Link steht nicht in den Fehlversuchen');

// ---------- Sperre nach 5 Fehlversuchen ----------
$zaehlerLeeren();
for ($i = 0; $i < Auth::MAX_VERSUCHE_NAME; $i++) {
    $fall($token, 'admin-dl-a', 'falsch-' . $i, 'Fehlversuch ' . ($i + 1));
}
erwarteFehler(fn() => $k->abholen($token, 'admin-dl-a', $pw, '10.9.3.1', $spaeter), 'Zu viele Fehlversuche', 'Danach gesperrt – auch mit richtigem Passwort');
erwarteFehler(fn() => $k->abholen($token, 'admin-dl-a', $pw, '10.9.3.3', $spaeter), 'Zu viele Fehlversuche', 'Gesperrt auch von einer anderen IP-Adresse');
pruefe($k->abholen($token, 'admin-dl-a', $pw, '10.9.3.1', $spaeter + Auth::SPERRE_MINUTEN * 60 + 1)['datei'] === $z['export_datei'], 'Nach Ablauf der Sperre wieder möglich');

// Fehlanmeldungen ohne Link (Organisations-ID und Benutzername sind nicht geheim) sperren den Download nicht
$zaehlerLeeren();
for ($i = 0; $i < Auth::MAX_VERSUCHE_NAME; $i++) {
    erwarteFehler(fn() => $auth->pruefen('admin-dl-a', 'falsch-' . $i, '10.9.3.' . (10 + $i), $spaeter, $kennung), 'ist falsch', 'Fehlanmeldung ' . ($i + 1));
}
erwarteFehler(fn() => $auth->pruefen('admin-dl-a', $pw, '10.9.3.30', $spaeter, $kennung), 'Zu viele Fehlversuche', 'Anmeldung danach gesperrt');
pruefe($k->abholen($token, 'admin-dl-a', $pw, '10.9.3.31', $spaeter)['datei'] === $z['export_datei'], 'Fehlanmeldungen sperren den Download nicht');
// Die Download-Sperre greift weiter, auch nach den Fehlanmeldungen
for ($i = 0; $i < Auth::MAX_VERSUCHE_NAME; $i++) {
    $fall($token, 'admin-dl-a', 'falsch-dl-' . $i, 'Fehlversuch beim Download ' . ($i + 1));
}
erwarteFehler(fn() => $k->abholen($token, 'admin-dl-a', $pw, '10.9.3.32', $spaeter), 'Zu viele Fehlversuche', 'Download nach 5 Fehlversuchen gesperrt');

// Wechselnde Benutzernamen umgehen die Sperre nicht (sie zählt auch je Link)
$zaehlerLeeren();
for ($i = 0; $i < Auth::MAX_VERSUCHE_NAME; $i++) {
    $fall($token, 'gibt-es-nicht-' . $i, $pw, 'Unbekannter Benutzername ' . ($i + 1));
}
erwarteFehler(fn() => $k->abholen($token, 'admin-dl-a', $pw, '10.9.4.1', $spaeter), 'Zu viele Fehlversuche', 'Wechselnde Benutzernamen: Link gesperrt');

// Wechselnde Links von einer IP-Adresse: gesperrt; Fremde ohne Link sperren keine Zugänge
$zaehlerLeeren();
for ($i = 0; $i < Auth::MAX_VERSUCHE_IP; $i++) {
    erwarteFehler(fn() => $k->abholen(bin2hex(random_bytes(32)), 'admin-dl-a', $pw, '10.9.5.1', $spaeter), $FEHLER, 'Geratener Link ' . ($i + 1));
}
erwarteFehler(fn() => $k->abholen($token, 'admin-dl-a', $pw, '10.9.5.1', $spaeter), 'Zu viele Fehlversuche', 'Wechselnde Links: IP-Adresse gesperrt');
pruefe($k->abholen($token, 'admin-dl-a', $pw, '10.9.5.2', $spaeter)['datei'] === $z['export_datei'], 'Ohne Link lassen sich keine Zugänge sperren');
$zaehlerLeeren();

// ---------- Beschädigte Datei: kein Download, nichts protokolliert ----------
$pfad = ExportAblage::basis() . '/' . $z['export_datei'];
$heil = (string)file_get_contents($pfad);
file_put_contents($pfad, substr_replace($heil, chr(ord($heil[100]) ^ 1), 100, 1));
$vorher = $k->laufende($org)['downloads'];
$post = [];
$geworfen = false;
try {
    $k->abholen($token, 'admin-dl-a', $pw, '10.9.6.1', $spaeter);
} catch (RuntimeException $ex) {
    $geworfen = !($ex instanceof EingabeFehler);
}
file_put_contents($pfad, $heil);
pruefe($geworfen && $k->laufende($org)['downloads'] === $vorher && $an('admin@dl-a.test') === [], 'Beschädigte Datei: Fehler vor der Auslieferung, kein Protokoll, keine Kundenmail');

// ---------- „Passwort ändern?“ im Status „beendet“ ----------
$zaehlerLeeren();
$pn = new PasswortNeu($pdo);
$pnPost = [];
$senden = function (string $adresse, string $name, array $mail) use (&$pnPost): void {
    $pnPost[] = [$adresse, $mail];
};
pruefe($pn->anfordern($kennung, 'admin-dl-a', '10.9.7.1', 'https://suite.test/anmelden.php', $senden, $spaeter), 'Administrator einer beendeten Organisation bekommt ein neues Passwort');
$pnText = MailVorlage::text($pnPost[0][1]);
pruefe($pnPost[0][0] === 'admin@dl-a.test' && str_contains($pnText, 'herunterladen') && !isset($pnPost[0][1]['knopf']), 'Mail verweist auf den Download statt auf die Anmeldung');
pruefe(!$pn->anfordern($kennung, 'mitglied-dl-a', '10.9.7.2', 'https://suite.test/anmelden.php', $senden, $spaeter) && count($pnPost) === 1, 'Mitglied einer beendeten Organisation: kein neues Passwort');
pruefe(!$pn->anfordern($kennung, 'inaktiv-dl-a', '10.9.7.3', 'https://suite.test/anmelden.php', $senden, $spaeter) && count($pnPost) === 1, 'Inaktiver Administrator: kein neues Passwort');
$neu = array_column($pnPost[0][1]['angaben'], 1, 0)['Neues Passwort'];
erwarteFehler(fn() => $auth->pruefen('admin-dl-a', $neu, '10.9.7.4', $spaeter, $kennung), 'beendet', 'Anmeldung bleibt auch mit dem neuen Passwort gesperrt');
$hashVorher = (string)$pdo->query("SELECT passwort_hash FROM kbs_benutzer WHERE id = $adminId")->fetchColumn();
pruefe($hashVorher !== '' && password_verify($pw, $hashVorher), 'Gesperrte Anmeldung ändert das Passwort nicht');
$d = $k->abholen($token, 'admin-dl-a', $neu, '10.9.7.5', $spaeter);
pruefe($d['datei'] === $z['export_datei'], 'Download mit dem angeforderten Passwort');
$zeile = $pdo->query("SELECT passwort_hash, neues_passwort_hash FROM kbs_benutzer WHERE id = $adminId")->fetch();
pruefe($zeile['neues_passwort_hash'] === null && password_verify($neu, (string)$zeile['passwort_hash']), 'Das neue Passwort ist danach das eigentliche');
erwarteFehler(fn() => $k->abholen($token, 'admin-dl-a', $pw, '10.9.7.6', $spaeter), $FEHLER, 'Das alte Passwort gilt nicht mehr');
$pdo->prepare('UPDATE kbs_benutzer SET passwort_hash = ? WHERE id = ?')->execute([Benutzer::hash($pw), $adminId]);
// Ein Mitglied einer freigegebenen Organisation bekommt weiter ein neues Passwort (unverändert)
[$orgF, ] = testOrg($pdo, 'dl-f');
$meine[] = $orgF;
(new Benutzer($pdo, $orgF))->anlegen(['name' => 'Mitglied dl-f', 'email' => 'mitglied@dl-f.test', 'benutzername' => 'mitglied-dl-f', 'passwort' => $pw, 'passwort2' => $pw]);
pruefe($pn->anfordern(kennungVon('admin-dl-f'), 'mitglied-dl-f', '10.9.7.7', 'https://suite.test/anmelden.php', $senden, $spaeter)
    && ($pnPost[1][1]['knopf']['url'] ?? '') === 'https://suite.test/anmelden.php', 'Freigegebene Organisation: Mitglied wie bisher, mit Anmeldelink');
erwarteFehler(fn() => $k->abholen($token, 'admin-dl-f', $pw, '10.9.7.8', $spaeter), $FEHLER, 'Administrator einer freigegebenen Organisation: kein Download mit fremdem Link');
$zaehlerLeeren();

// ---------- Erinnerung 7 Tage vor Linkablauf: genau einmal ----------
$post = [];
$r = $k->lauf(strtotime('2027-01-24 02:00:00'));
pruefe($r['erinnert'] === 0 && $an('admin@dl-a.test') === [], 'Mehr als 7 Tage vor Ablauf: keine Erinnerung');
$scheitern = ['admin@dl-b.test'];
$r = $k->lauf(strtotime('2027-01-24 04:00:00'));
$scheitern = [];
$er = $an('admin@dl-a.test');
pruefe($r['erinnert'] === 1 && $r['fehler'] === 1 && count($er) === 1 && str_contains($er[0][1]['betreff'], 'Erinnerung'), 'Erinnerung an den Administrator (die gescheiterte zählt als Fehler)');
$erText = MailVorlage::text($er[0][1]);
pruefe(str_contains($erText, '31.01.2027') && str_contains($erText, 'Sie') && $tokenAus($er[0][1]) === $token, 'Erinnerung in der Sie-Form, mit Ablaufdatum und demselben Link');
pruefe($k->laufende($org)['link_erinnert_am'] === '2027-01-24 04:00:00' && $k->laufende($orgB)['link_erinnert_am'] === null, 'Erinnerung vermerkt, gescheiterte nicht');
$post = [];
$r = $k->lauf(strtotime('2027-01-25 04:00:00'));
pruefe($r['erinnert'] === 1 && $an('admin@dl-a.test') === [] && count($an('admin@dl-b.test')) === 1, 'Nächster Lauf: keine zweite Erinnerung, die gescheiterte wird nachgeholt');
$post = [];
$r = $k->lauf(strtotime('2027-01-26 04:00:00'));
pruefe($r['erinnert'] === 0 && $post === [], 'Danach keine weitere Erinnerung');
// Verlängert der Betreiber (Task 8: link_bis neu, link_erinnert_am = NULL), gibt es im neuen Zeitraum wieder genau eine
$pdo->prepare("UPDATE kbs_kuendigungen SET link_bis = '2027-02-10 03:00:00', link_erinnert_am = NULL WHERE organisation_id = ? AND offen = 1")->execute([$org]);
$r = $k->lauf(strtotime('2027-01-27 04:00:00'));
pruefe($r['erinnert'] === 0, 'Verlängerter Link: zunächst keine Erinnerung');
$r = $k->lauf(strtotime('2027-02-04 04:00:00'));
$r2 = $k->lauf(strtotime('2027-02-05 04:00:00'));
pruefe($r['erinnert'] === 1 && $r2['erinnert'] === 0 && count($an('admin@dl-a.test')) === 1, 'Verlängerter Link: wieder genau eine Erinnerung');
// Abgelaufene Links werden nicht erinnert
$pdo->prepare("UPDATE kbs_kuendigungen SET link_bis = '2027-02-01 00:00:00', link_erinnert_am = NULL WHERE organisation_id = ? AND offen = 1")->execute([$orgB]);
$post = [];
$r = $k->lauf(strtotime('2027-02-06 04:00:00'));
pruefe($r['erinnert'] === 0 && $post === [], 'Abgelaufener Link: keine Erinnerung');

// ---------- Verspätete erste Zustellung: Link gilt 30 Tage ab Zustellung ----------
[$orgS, , ] = $gekuendigt('dl-s');
$scheitern = ['admin@dl-s.test'];
$post = [];
$k->lauf($amTagDanach);
$scheitern = [];
$zS = $k->laufende($orgS);
pruefe($zS['link_gesendet_am'] === null && $zS['export_datei'] !== null, 'Link-Mail gescheitert, Export liegt vor');
$tokenS = (string)$zS['link_schluessel'];
erwarteFehler(fn() => $k->abholen($tokenS, 'admin-dl-s', $pw, '10.9.8.1', $amTagDanach + 60), $FEHLER, 'Nicht zugestellter Link gilt noch nicht');
$post = [];
$r = $k->lauf(strtotime('2027-01-20 03:00:00'));
$zS = $k->laufende($orgS);
$lm = $an('admin@dl-s.test');
pruefe($zS['link_gesendet_am'] === '2027-01-20 03:00:00' && $zS['link_bis'] === '2027-02-19 03:00:00', 'Verspätete Zustellung: Link gilt 30 Tage ab dann');
pruefe(count($lm) === 1 && str_contains(MailVorlage::text($lm[0][1]), '19.02.2027') && $r['erinnert'] === 0, 'Mail nennt das neue Ablaufdatum, keine Erinnerung');
pruefe($k->abholen($tokenS, 'admin-dl-s', $pw, '10.9.8.2', strtotime('2027-02-15 10:00:00'))['datei'] === $zS['export_datei'], 'Download nach dem ursprünglichen Ablauf möglich');
$post = [];
$r = $k->lauf(strtotime('2027-02-12 04:00:00'));
pruefe($r['erinnert'] === 1 && count($an('admin@dl-s.test')) === 1, 'Erinnerung 7 Tage vor dem neuen Ablauf');

// ---------- Nach Rücknahme/Stopp gilt der Link nicht ----------
$zaehlerLeeren();
$pdo->prepare("UPDATE kbs_kuendigungen SET status = 'zurueckgenommen', offen = NULL WHERE organisation_id = ? AND offen = 1")->execute([$orgS]);
erwarteFehler(fn() => $k->abholen($tokenS, 'admin-dl-s', $pw, '10.9.9.1', strtotime('2027-02-15 10:00:00')), $FEHLER, 'Zurückgenommener Vorgang: Link gilt nicht');
// Rücknahme vor dem Vertragsende (auch mit vorhandenem Link-Hash)
[$orgR, $adminR, ] = $gekuendigt('dl-r');
$tokenR = bin2hex(random_bytes(32));
$pdo->prepare("UPDATE kbs_kuendigungen SET link_hash = ?, link_bis = '2027-12-31 00:00:00', link_gesendet_am = '2026-12-06 00:00:00' WHERE organisation_id = ? AND offen = 1")
    ->execute([hash('sha256', $tokenR), $orgR]);
$k->zuruecknehmen($orgR, ['id' => $adminR], $pw, strtotime('2026-12-06 10:00:00'));
erwarteFehler(fn() => $k->abholen($tokenR, 'admin-dl-r', $pw, '10.9.9.2', strtotime('2026-12-07 10:00:00')), $FEHLER, 'Nach der Rücknahme: Link gilt nicht');
// Wieder freigeschaltete Organisation (Stopp, Task 8): kein Download, auch wenn die Zeile noch offen wäre
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = ?")->execute([$org]);
erwarteFehler(fn() => $k->abholen($token, 'admin-dl-a', $pw, '10.9.9.3', $spaeter), $FEHLER, 'Organisation nicht mehr beendet: Link gilt nicht');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'beendet' WHERE id = ?")->execute([$org]);
$zaehlerLeeren();

// Aufräumen: eigene Organisationen samt Kündigung und Export entfernen
foreach ($meine as $id) {
    $stmt = $pdo->prepare('SELECT export_datei FROM kbs_kuendigungen WHERE organisation_id = ?');
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $datei) {
        ExportAblage::entfernen($datei);
    }
    (new Plattform($pdo))->loeschen($id);
    $pdo->prepare('DELETE FROM kbs_kuendigungen WHERE organisation_id = ?')->execute([$id]);
}
foreach ($fremde as $id => $ende) {
    $pdo->prepare('UPDATE kbs_kuendigungen SET vertragsende = ? WHERE id = ?')->execute([$ende, $id]);
}
Mail::$abfangen = null;
