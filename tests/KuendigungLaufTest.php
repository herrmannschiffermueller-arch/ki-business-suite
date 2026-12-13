<?php
// Cron zum Vertragsende (Kuendigung::lauf): Sperre, geprüfter Export, Download-Link per Mail, Wiederholungen nach
// Fehlern, Sperre gegen parallele Läufe; beendete Organisationen bleiben bei Anmeldung und anderen Läufen außen vor
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$k = new Kuendigung($pdo);
$pw = 'Geheim-Wort-1';
$post = [];
$scheitern = []; // Adressen, an die der Versand scheitern soll
Mail::$abfangen = function (string $an, array $m) use (&$post, &$scheitern): void {
    if (in_array($an, $scheitern, true)) {
        throw new RuntimeException('Postfach nicht erreichbar');
    }
    $post[] = [$an, $m];
};
$mktPost = [];
MarketingMail::$abfangen = function (...$a) use (&$mktPost): void {
    $mktPost[] = $a;
};
$basis = 'https://suite.test/kbs';
$status = fn(int $org): string => (string)$pdo->query("SELECT freigabe_status FROM kbs_organisationen WHERE id = $org")->fetchColumn();
$ablage = fn(): array => glob(ExportAblage::basis() . '/*') ?: [];
$an = function (string $adresse) use (&$post): array {
    return array_values(array_filter($post, fn($p) => $p[0] === $adresse));
};
$betreiber = fn(): array => $an(Freigabe::empfaenger());

// Laufende Kündigungen anderer Testdateien aus dem Weg (am Ende zurückgesetzt), damit nur die eigenen fällig werden
$fremde = $pdo->query('SELECT id, vertragsende FROM kbs_kuendigungen WHERE offen = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
$pdo->exec("UPDATE kbs_kuendigungen SET vertragsende = '2099-12-31' WHERE offen = 1");

/** Freigegebene Kunden-Organisation mit Paketen, gekündigt am 05.12.2026 zum 31.12.2026. @return array{0:int,1:int,2:string} */
$meine = [];
$gekuendigt = function (string $kuerzel, array $pakete = ['finanzen']) use ($pdo, $orgs, $k, $pw, &$meine): array {
    [$org, $adminId] = testOrg($pdo, $kuerzel);
    $meine[] = $org;
    $pdo->prepare("UPDATE kbs_organisationen SET freigegeben_am = '2026-01-10 09:00:00' WHERE id = ?")->execute([$org]);
    Apps::paketeSpeichern($pdo, $org, $pakete);
    $kennung = (string)$orgs->nachId($org)['kennung'];
    $k->kuendigen($org, ['id' => $adminId], $pw, $kennung, strtotime('2026-12-05 10:00:00'));
    return [$org, $adminId, $kennung];
};
$amVertragsende = strtotime('2026-12-31 23:30:00');
$amTagDanach = strtotime('2027-01-01 03:00:00');
$zweiterTag = strtotime('2027-01-02 03:00:00');
$dritterTag = strtotime('2027-01-03 03:00:00');

// ---------- ZIP lesen und prüfen ----------
$zipDatei = tempnam(sys_get_temp_dir(), 'kbszip');
$z = new ZipSchreiber($zipDatei);
$z->hinzufuegen('a.txt', str_repeat('Hallo Welt ', 1000));
$z->hinzufuegen('ordner/b.bin', random_bytes(3000)); // ungepackt
$z->hinzufuegen('leer.txt', '');
$z->schliessen();
pruefe(ZipSchreiber::eintraege($zipDatei) === ['a.txt', 'ordner/b.bin', 'leer.txt'], 'ZIP lesen: alle Einträge, Inhalte gegen Prüfsumme und Größe geprüft');
$heil = (string)file_get_contents($zipDatei);
$kaputt = function (string $inhalt, string $text) use ($zipDatei): void {
    file_put_contents($zipDatei, $inhalt);
    $erkannt = false;
    try {
        ZipSchreiber::eintraege($zipDatei);
    } catch (RuntimeException) {
        $erkannt = true;
    }
    pruefe($erkannt, $text);
};
$kaputt(substr_replace($heil, chr(ord($heil[60]) ^ 1), 60, 1), 'ZIP lesen: verändertes Byte im gepackten Inhalt fällt auf');
$posB = strpos($heil, 'ordner/b.bin') + 12 + 100;
$kaputt(substr_replace($heil, chr(ord($heil[$posB]) ^ 1), $posB, 1), 'ZIP lesen: verändertes Byte im ungepackten Inhalt fällt auf');
$kaputt(substr($heil, 0, -1), 'ZIP lesen: abgeschnittenes Ende fällt auf');
$kaputt(substr($heil, 0, 200), 'ZIP lesen: halbe Datei fällt auf');
$kaputt('', 'ZIP lesen: leere Datei fällt auf');
$kaputt(substr_replace($heil, 'ordner/c.bin', strpos($heil, 'ordner/b.bin'), 12), 'ZIP lesen: abweichender Name im lokalen Kopf fällt auf');
$verzeichnis = strpos($heil, "PK\x01\x02");
$kaputt(substr_replace($heil, 'ordner/c.bin', strpos($heil, 'ordner/b.bin', $verzeichnis), 12), 'ZIP lesen: abweichender Name im Verzeichnis fällt auf');
unlink($zipDatei);

// ---------- Vor dem Vertragsende passiert nichts, am Tag danach Sperre, Export und Link ----------
[$org, $adminId, $kennung] = $gekuendigt('kl-a', ['finanzen', 'vertrieb', 'arbeit']);
// Daten für die anderen Läufe (siehe unten): Mitarbeiterin mit Probezeitende, überfällige Bestellung mit Workflow, Kampagne mit fälligem Follow-up
$personal = new Personal($pdo, $org);
$personal->mitarbeiterSpeichern(null, ['vorname' => 'Lena', 'nachname' => 'Lauf', 'email' => 'lena@kl-a.test', 'eintritt' => '2026-10-01',
    'urlaubstage' => '30', 'wochenstunden' => '40', 'arbeitstage' => ['1', '2', '3', '4', '5'], 'gehalt' => '3.000,00', 'probezeit_bis' => '2027-01-15']);
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Lauf Lieferant GmbH']);
$best = new Bestellungen($pdo, $org);
$bid = $best->speichern(null, ['kontakt_id' => $lid, 'liefertermin' => '2026-12-20',
    'positionen' => [['bezeichnung' => 'Band', 'menge' => '1', 'einheit' => 'kg', 'preis' => '10,00']]], $adminId);
$best->anfordern($bid);
$best->bestellt($bid);
$wd = new WorkflowDefinitionen($pdo, $org);
$defId = $wd->speichern(null, ['name' => 'Verzug', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug',
    'schritte' => [['typ' => 'hinweis', 'text' => 'Hinweis']]], $admin);
$wd->aktivSetzen($defId, true, $admin);
$leer = Tresor::zu($org, '');
$pdo->prepare("INSERT INTO kbs_mkt_kampagnen (org_id, name, briefing, betreff_vorlage, text_vorlage, followup_betreff, followup_text, followup_tage, status, erstellt_am, gesendet_am)
    VALUES (?, ?, ?, ?, ?, ?, ?, 1, 'versendet', '2026-12-01 10:00:00', '2026-12-01 10:00:00')")
    ->execute([$org, Tresor::zu($org, 'Kampagne'), $leer, $leer, $leer, Tresor::zu($org, 'Nachfrage'), Tresor::zu($org, 'Text'), ]);
$kampagne = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO kbs_mkt_empfaenger (org_id, kampagne_id, email, name, betreff, text, status, token, gesendet_am)
    VALUES (?, ?, ?, ?, ?, ?, 'gesendet', ?, '2026-12-01 10:00:00')")
    ->execute([$org, $kampagne, Tresor::zu($org, 'kunde@lauf.test'), Tresor::zu($org, 'Kunde'), Tresor::zu($org, 'Hallo'), Tresor::zu($org, 'Text'), str_repeat('c', 32)]);
$empfaenger = (int)$pdo->lastInsertId();

$post = [];
$r = $k->lauf($amVertragsende);
pruefe($k->laufende($org)['status'] === 'gekuendigt' && $status($org) === 'freigegeben', 'Am Vertragsende passiert noch nichts');
pruefe($r === ['exporte' => 0, 'fehler' => 0, 'erinnert' => 0, 'entfernt' => 0, 'faellig' => 0, 'protokoll' => 0] && $post === [] && $ablage() === [], 'Kein Export, keine Mail, keine Datei');

$r = $k->lauf($amTagDanach);
$z = $k->laufende($org);
pruefe($r['exporte'] === 1 && $status($org) === 'beendet' && ExportAblage::pruefen($z['export_datei'], $z['export_sha256']), 'Export geprüft, Organisation beendet');
pruefe($z['status'] === 'beendet' && (int)$z['offen'] === 1 && $z['export_am'] === '2027-01-01 03:00:00' && $z['export_fehler'] === null && $r['fehler'] === 0,
    'Kündigung „beendet“, Exportzeitpunkt, kein Fehler');
pruefe(abs(strtotime($z['link_bis']) - ($amTagDanach + 30 * 86400)) < 5 && str_contains($post[0][1]['knopf']['url'], 'export-abholen.php?t='), 'Link 30 Tage, per Mail');
parse_str((string)parse_url($post[0][1]['knopf']['url'], PHP_URL_QUERY), $q);
$token = (string)($q['t'] ?? '');
pruefe(preg_match('/^[0-9a-f]{64}$/', $token) === 1 && hash_equals($z['link_hash'], hash('sha256', $token)) && $z['link_schluessel'] === $token,
    'Schlüssel aus 64 Hexzeichen, Hash in link_hash, Schlüssel selbst verschlüsselt in link_schluessel');
$roh = $pdo->query('SELECT link_schluessel FROM kbs_kuendigungen WHERE id = ' . (int)$z['id'])->fetchColumn();
pruefe(str_starts_with((string)$roh, 'v1:') && !str_contains((string)$roh, $token), 'Link-Schlüssel in der Datenbank verschlüsselt');
pruefe($z['link_gesendet_am'] === '2027-01-01 03:00:00' && $post[0][0] === 'admin@kl-a.test', 'Link an den Administrator, Versand vermerkt');
$kundenText = MailVorlage::text($post[0][1]);
pruefe(str_contains($kundenText, 'Guten Tag Admin kl-a') && str_contains($kundenText, 'Sie') && str_contains($kundenText, '31.01.2027')
    && str_contains($kundenText, 'Administrator') && str_contains($kundenText, $kennung) && !str_contains($kundenText, ' du '), 'Link-Mail in der Sie-Form mit Ablaufdatum');
pruefe(count($post) === 2 && $post[1][0] === Freigabe::empfaenger() && str_contains($post[1][1]['betreff'], 'Export')
    && str_contains(MailVorlage::text($post[1][1]), 'admin@kl-a.test') && !str_contains(MailVorlage::text($post[1][1]), $token), 'Danach Nachricht an den Betreiber (ohne Link)');
$dateien = $ablage();
pruefe(count($dateien) === 1 && basename($dateien[0]) === $z['export_datei'], 'In der Ablage nur die verschlüsselte Exportdatei, kein unverschlüsseltes ZIP');
$klar = tempnam(sys_get_temp_dir(), 'kbsexp');
$h = fopen($klar, 'wb');
ExportAblage::ausgeben($z['export_datei'], function (string $b) use ($h): void {
    fwrite($h, $b);
});
fclose($h);
$namen = ZipSchreiber::eintraege($klar);
pruefe(in_array('LIESMICH.txt', $namen, true) && in_array('csv/01_kbs_organisationen.csv', $namen, true) && hash_file('sha256', $klar) === $z['export_sha256'],
    'Abgelegtes ZIP lesbar, mit LIESMICH und CSV, Prüfsumme stimmt');
unlink($klar);

$n = count($post);
$r = $k->lauf($amTagDanach);
pruefe(count($post) === $n, 'Zweiter Lauf: nichts doppelt');
pruefe($r['exporte'] === 0 && $k->laufende($org)['export_datei'] === $z['export_datei'] && count($ablage()) === 1, 'Zweiter Lauf: kein zweiter Export');
$k->lauf($zweiterTag);
pruefe(count($post) === $n && count($ablage()) === 1, 'Auch am nächsten Tag nichts doppelt');

// Anmeldung und bestehende Sitzung
erwarteFehler(fn() => (new Auth($pdo))->pruefen('admin-kl-a', 'Geheim-Wort-1', '1.1.1.1', null, $kennung), 'beendet', 'Anmeldung gesperrt');
erwarteFehler(fn() => (new Auth($pdo))->pruefen('admin-kl-a', 'falsch', '1.1.1.2', null, $kennung), 'ist falsch', 'Ohne richtiges Passwort verrät die Meldung nichts');
$sitzung = $_SESSION ?? null;
$_SESSION = ['benutzer_id' => $adminId, 'org_id' => $org, 'zuletzt' => time()];
pruefe((new Auth($pdo))->aktuell() === null, 'Eine bestehende Sitzung verliert den Zugang');
$_SESSION = $sitzung ?? [];

// Andere automatische Läufe verarbeiten die beendete Organisation nicht
$post = [];
Personal::fristenErinnern($pdo, '2027-01-02');
$erinnert = (int)$pdo->query("SELECT COUNT(*) FROM kbs_personal_erinnert WHERE org_id = $org")->fetchColumn();
pruefe($an('admin@kl-a.test') === [] && $erinnert === 0, 'Personalfristen: keine Mail, nichts vorgemerkt');
WorkflowAusloeser::zeit($pdo, '2027-01-02');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $org")->fetchColumn() === 0, 'Workflow-Zeitauslöser: kein Lauf');
Marketing::followupsSenden($pdo, strtotime('2027-01-02 10:00:00'));
$fuAm = $pdo->query("SELECT followup_am FROM kbs_mkt_empfaenger WHERE id = $empfaenger")->fetchColumn();
pruefe($fuAm === null && !str_contains(serialize($mktPost), 'kunde@lauf.test'), 'Marketing-Follow-ups: nichts gesendet, nichts vorgemerkt');
Marketing::oeffnungMerken($pdo, str_repeat('c', 32));
$pdo->exec("UPDATE kbs_mkt_kampagnen SET tracking = 1 WHERE id = $kampagne");
Marketing::oeffnungMerken($pdo, str_repeat('c', 32));
pruefe($pdo->query("SELECT geoeffnet_am FROM kbs_mkt_empfaenger WHERE id = $empfaenger")->fetchColumn() === null, 'Zählpixel ändert nichts an einer beendeten Organisation');

// ---------- Rücknahme kurz vor dem Lauf: nichts wird beendet ----------
[$orgR, , ] = $gekuendigt('kl-r');
$k->zuruecknehmen($orgR, null, '', $amTagDanach);
$post = [];
$k->lauf($amTagDanach);
pruefe($status($orgR) === 'freigegeben' && $k->laufende($orgR) === null && $an('admin@kl-r.test') === [], 'Zurückgenommene Kündigung: kein Export, keine Sperre');

// ---------- Gehaltene Sperre: zweiter Lauf überspringt die Kündigung ----------
[$orgS, , ] = $gekuendigt('kl-s');
$kS = $k->laufende($orgS);
$zweite = Db::verbinden(TEST_DB_NAME);
pruefe((int)$zweite->query("SELECT GET_LOCK('" . Kuendigung::sperrName($pdo, (int)$kS['id']) . "', 0)")->fetchColumn() === 1, 'Zweite Verbindung hält die Sperre');
$post = [];
$r = $k->lauf($amTagDanach);
pruefe($r['exporte'] === 0 && $k->laufende($orgS)['status'] === 'gekuendigt' && $status($orgS) === 'freigegeben' && $post === [], 'Gesperrte Kündigung übersprungen');
$zweite->query("SELECT RELEASE_LOCK('" . Kuendigung::sperrName($pdo, (int)$kS['id']) . "')");
$zweite = null;
$r = $k->lauf($amTagDanach);
pruefe($r['exporte'] === 1 && $status($orgS) === 'beendet' && count($an('admin@kl-s.test')) === 1, 'Nach Freigabe der Sperre: genau ein Export und ein Link');

// ---------- Export scheitert: trotzdem beendet, nichts abgelegt, Betreiber informiert, nächster Lauf holt nach ----------
[$orgF, , ] = $gekuendigt('kl-f');
$vorher = $ablage();
$pdo->exec('CREATE TABLE kbs_test_ohne_regel (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$post = [];
try {
    $r = $k->lauf($amTagDanach);
} finally {
    $pdo->exec('DROP TABLE IF EXISTS kbs_test_ohne_regel');
}
$zF = $k->laufende($orgF);
pruefe($r['exporte'] === 0 && $r['fehler'] === 1 && $status($orgF) === 'beendet' && $zF['status'] === 'beendet', 'Gescheiterter Export: Organisation trotzdem beendet');
pruefe($zF['export_datei'] === null && $zF['export_sha256'] === null && $zF['link_hash'] === null && $ablage() === $vorher,
    'Gescheiterter Export: export_datei leer, kein Link, keine Datei in der Ablage');
pruefe(str_contains((string)$zF['export_fehler'], 'kbs_test_ohne_regel') && str_starts_with((string)$zF['export_fehler'], 'Export gescheitert'), 'Fehler vermerkt');
$bm = $betreiber();
pruefe($an('admin@kl-f.test') === [] && count($bm) === 1 && str_contains($bm[0][1]['betreff'], 'gescheitert')
    && str_contains(MailVorlage::text($bm[0][1]), 'kbs_test_ohne_regel'), 'Keine Link-Mail, Betreiber bekommt den Fehler');
erwarteFehler(fn() => (new Auth($pdo))->pruefen('admin-kl-f', $pw, '1.1.1.3', null, kennungVon('admin-kl-f')), 'beendet', 'Auch nach gescheitertem Export gesperrt');
$post = [];
$r = $k->lauf($zweiterTag);
$zF = $k->laufende($orgF);
pruefe($r['exporte'] === 1 && $r['fehler'] === 0 && ExportAblage::pruefen((string)$zF['export_datei'], (string)$zF['export_sha256']) && $zF['export_fehler'] === null
    && count($an('admin@kl-f.test')) === 1, 'Nächster Lauf holt den Export nach, Fehlervermerk gelöscht, Link verschickt');
pruefe(abs(strtotime($zF['link_bis']) - ($zweiterTag + 30 * 86400)) < 5, 'Link gilt 30 Tage ab dem nachgeholten Export');

// ---------- Link-Mail scheitert: nächster Lauf sendet sie, ohne neu zu exportieren ----------
[$orgM, , ] = $gekuendigt('kl-m');
$scheitern = ['admin@kl-m.test'];
$post = [];
$r = $k->lauf($amTagDanach);
$zM = $k->laufende($orgM);
$bm = $betreiber();
pruefe($r['exporte'] === 1 && $zM['export_datei'] !== null && $zM['link_gesendet_am'] === null && $status($orgM) === 'beendet', 'Link-Mail gescheitert: Export bleibt, Versand nicht vermerkt');
pruefe(count($bm) === 1 && str_contains(MailVorlage::text($bm[0][1]), 'nicht zugestellt'), 'Betreiber erfährt, dass der Link nicht zugestellt wurde');
$scheitern = [];
$post = [];
$r = $k->lauf($zweiterTag);
$zM2 = $k->laufende($orgM);
pruefe($r['exporte'] === 0 && $zM2['export_datei'] === $zM['export_datei'] && $zM2['export_am'] === $zM['export_am'] && $zM2['link_hash'] === $zM['link_hash']
    && $zM2['link_gesendet_am'] === '2027-01-02 03:00:00', 'Nächster Lauf sendet den Link, ohne neu zu exportieren');
pruefe(count($post) === 1 && $post[0][0] === 'admin@kl-m.test' && str_contains($post[0][1]['knopf']['url'], $zM['link_schluessel']), 'Derselbe Link an den Administrator');

// ---------- Ohne aktiven Administrator: Mail an den Betreiber ----------
[$orgO, $adminO, ] = $gekuendigt('kl-o');
$pdo->prepare('UPDATE kbs_benutzer SET aktiv = 0 WHERE id = ?')->execute([$adminO]);
$post = [];
$k->lauf($amTagDanach, $basis);
$zO = $k->laufende($orgO);
$bm = $betreiber();
pruefe($an('admin@kl-o.test') === [] && $zO['link_gesendet_am'] === null && $zO['export_datei'] !== null, 'Ohne aktiven Administrator kein Link-Versand');
pruefe(count($bm) === 1 && str_contains(MailVorlage::text($bm[0][1]), 'kein aktiver Administrator'), 'Betreiber erfährt es');
$pdo->prepare('UPDATE kbs_benutzer SET aktiv = 1 WHERE id = ?')->execute([$adminO]);
$post = [];
$k->lauf($zweiterTag, $basis);
pruefe(count($post) === 1 && $post[0][0] === 'admin@kl-o.test' && str_starts_with($post[0][1]['knopf']['url'], $basis . '/export-abholen.php?t='),
    'Wieder aktiver Administrator bekommt den Link (mit vorgegebener Basisadresse)');

// ---------- Fehlende Dateien: Export gilt, Betreiber und Vermerk nennen sie ----------
[$orgD, , ] = $gekuendigt('kl-d');
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([str_repeat('a', 32) . '.png', $orgD]);
$post = [];
$r = $k->lauf($amTagDanach);
$zD = $k->laufende($orgD);
pruefe($r['exporte'] === 1 && $zD['export_datei'] !== null && $zD['export_fehler'] === 'Fehlende Dateien: Logo der Organisation', 'Fehlende Dateien: Export abgelegt, Vermerk mit Präfix');
pruefe(count($an('admin@kl-d.test')) === 1 && str_contains(MailVorlage::text($betreiber()[0][1]), 'Logo der Organisation'), 'Link verschickt, Betreiber erfährt die fehlenden Dateien');

// ---------- Eine kaputte Organisation hält die anderen nicht auf ----------
[$orgX, , ] = $gekuendigt('kl-x');
[$orgY, , ] = $gekuendigt('kl-y');
$pdo->prepare('UPDATE kbs_kuendigungen SET organisation_id = 999999 WHERE organisation_id = ? AND offen = 1')->execute([$orgX]);
$post = [];
$r = $k->lauf($amTagDanach);
pruefe($r['fehler'] === 1 && $r['exporte'] === 1 && $status($orgY) === 'beendet' && count($an('admin@kl-y.test')) === 1, 'Fehler bei einer Organisation, die nächste läuft weiter');
$pdo->prepare('UPDATE kbs_kuendigungen SET organisation_id = ? WHERE organisation_id = 999999')->execute([$orgX]);
$k->lauf($amTagDanach);
pruefe($status($orgX) === 'beendet', 'Danach wieder verarbeitet');

// ---------- Abgebrochener Export (Speicher-/Zeitlimit): erkannt, gemeldet, einen Tag Pause, dann neuer Versuch ----------
[$orgAb, , ] = $gekuendigt('kl-ab');
[$orgN2, , ] = $gekuendigt('kl-n2');
$kAb = $k->laufende($orgAb);
// So sieht es nach einem fatalen Fehler mitten im Export aus: beendet, Marker gesetzt, kein Export
$pdo->prepare("UPDATE kbs_kuendigungen SET status = 'beendet', export_fehler = ? WHERE id = ?")->execute([Kuendigung::EXPORT_BEGONNEN . '01.01.2027, 03:00 Uhr', $kAb['id']]);
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'beendet' WHERE id = ?")->execute([$orgAb]);
$kN2 = $k->laufende($orgN2);
$pdo->exec('CREATE TABLE test_kuendigung_marker (id INT UNSIGNED NOT NULL) ENGINE=InnoDB');
$pdo->exec("CREATE TRIGGER test_kuendigung_marker_merken AFTER UPDATE ON kbs_kuendigungen FOR EACH ROW BEGIN
    IF NEW.export_fehler LIKE 'Export begonnen am %' THEN INSERT INTO test_kuendigung_marker VALUES (NEW.id); END IF; END");
$post = [];
try {
    $r = $k->lauf($zweiterTag);
} finally {
    $pdo->exec('DROP TRIGGER IF EXISTS test_kuendigung_marker_merken');
}
$marker = $pdo->query('SELECT id FROM test_kuendigung_marker')->fetchAll(PDO::FETCH_COLUMN);
$pdo->exec('DROP TABLE test_kuendigung_marker');
$zAb = $k->laufende($orgAb);
$bmAb = array_values(array_filter($betreiber(), fn($p) => str_contains($p[1]['betreff'], 'kl-ab')));
pruefe($zAb['export_datei'] === null && str_starts_with((string)$zAb['export_fehler'], 'Export gescheitert') && str_contains((string)$zAb['export_fehler'], 'abgebrochen')
    && count($bmAb) === 1 && str_contains($bmAb[0][1]['betreff'], 'gescheitert') && str_contains(MailVorlage::text($bmAb[0][1]), 'Speicher')
    && $an('admin@kl-ab.test') === [] && !in_array((int)$kAb['id'], array_map('intval', $marker), true),
    'Abgebrochener Export erkannt: vermerkt, Betreiber einmal informiert, heute kein neuer Versuch');
pruefe($status($orgN2) === 'beendet' && $k->laufende($orgN2)['export_datei'] !== null && count($an('admin@kl-n2.test')) === 1 && $r['exporte'] === 1 && $r['fehler'] >= 1,
    'Ein Abbruch bei einer Organisation hält die anderen nicht auf');
pruefe(in_array((int)$kN2['id'], array_map('intval', $marker), true) && $k->laufende($orgN2)['export_fehler'] === null,
    'Vor jedem Export steht der Marker, ein gelungener Export entfernt ihn');
$post = [];
$r = $k->lauf($zweiterTag + 3600);
pruefe($k->laufende($orgAb)['export_datei'] === null && $post === [] && $r['exporte'] === 0, 'Am selben Tag kein neuer Versuch und keine zweite Meldung');
$post = [];
$r = $k->lauf($dritterTag);
$zAb = $k->laufende($orgAb);
pruefe($r['exporte'] === 1 && $zAb['export_datei'] !== null && $zAb['export_fehler'] === null && count($an('admin@kl-ab.test')) === 1, 'Am Folgetag neuer Versuch: Export und Link');

// ---------- Aufräumen: liegengebliebene Teildateien älter als ein Tag ----------
$alt = ExportAblage::basis() . '/' . str_repeat('b', 32) . '.bin.teil';
$altZip = ExportAblage::basis() . '/' . str_repeat('d', 32) . '.zip.teil';
$neu = ExportAblage::basis() . '/' . str_repeat('e', 32) . '.bin.teil';
foreach ([$alt, $altZip, $neu] as $datei) {
    file_put_contents($datei, 'x');
}
touch($alt, $dritterTag - 2 * 86400);
touch($altZip, $dritterTag - 2 * 86400);
touch($neu, $dritterTag - 3600);
$r = $k->lauf($dritterTag);
pruefe($r['entfernt'] === 2 && !is_file($alt) && !is_file($altZip) && is_file($neu), 'Teildateien älter als ein Tag entfernt, jüngere bleiben');
unlink($neu);
pruefe(array_filter($ablage(), fn($d) => !str_ends_with($d, '.bin')) === [], 'Keine Teildateien und keine unverschlüsselten ZIPs in der Ablage');

// Aufräumen: eigene Organisationen samt Kündigung und Export entfernen (der Status „beendet“ stört spätere Tests)
foreach ($meine as $id) {
    $zeile = $k->laufende($id);
    ExportAblage::entfernen($zeile['export_datei'] ?? null);
    (new Plattform($pdo))->loeschen($id);
    $pdo->prepare('DELETE FROM kbs_kuendigungen WHERE organisation_id = ?')->execute([$id]);
}
foreach ($fremde as $id => $ende) {
    $pdo->prepare('UPDATE kbs_kuendigungen SET vertragsende = ? WHERE id = ?')->execute([$ende, $id]);
}
Mail::$abfangen = null;
MarketingMail::$abfangen = null;
