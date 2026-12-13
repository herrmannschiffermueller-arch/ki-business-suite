<?php
// Kündigung aussprechen (Administrator), erfassen (Betreiber) und zurücknehmen, samt Mails und Paketsperre
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$k = new Kuendigung($pdo);
$pw = 'Geheim-Wort-1';
$jetzt = strtotime('2026-12-05 10:00:00');
$post = [];
$fangen = function (string $an, array $m) use (&$post): void {
    $post[] = [$an, $m];
};
Mail::$abfangen = $fangen;

/** Kunden-Organisation mit Paket, freigegeben am 10.01.2026. @return array{0:int,1:array,2:string} [org, admin, kennung] */
$kunde = function (string $kuerzel, array $pakete = ['finanzen']) use ($pdo, $orgs): array {
    [$org, $adminId] = testOrg($pdo, $kuerzel);
    $pdo->prepare("UPDATE kbs_organisationen SET freigegeben_am = '2026-01-10 09:00:00' WHERE id = ?")->execute([$org]);
    Apps::paketeSpeichern($pdo, $org, $pakete);
    return [$org, ['id' => $adminId, 'name' => "Admin $kuerzel", 'email' => "admin@$kuerzel.test"], (string)$orgs->nachId($org)['kennung']];
};
$offene = fn(int $org): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_kuendigungen WHERE organisation_id = $org AND offen = 1")->fetchColumn();

// Vertragsbeginn und Zahlungsweise
pruefe(Kuendigung::beginn(['vertrag_beginn' => '2026-03-02', 'freigegeben_am' => '2026-01-10 09:00:00', 'erstellt_am' => '2025-12-01 08:00:00']) === '2026-03-02', 'Beginn: Vertragsbeginn zählt zuerst');
pruefe(Kuendigung::beginn(['vertrag_beginn' => null, 'freigegeben_am' => '2026-01-10 09:00:00', 'erstellt_am' => '2025-12-01 08:00:00']) === '2026-01-10', 'Beginn: sonst Tag der Freischaltung');
pruefe(Kuendigung::beginn(['vertrag_beginn' => null, 'freigegeben_am' => null, 'erstellt_am' => '2025-12-01 08:00:00']) === '2025-12-01', 'Beginn: sonst Anlagedatum');
foreach (['quartalsweise', '', 'Monatlich'] as $falsch) {
    $abgelehnt = false;
    try {
        Kuendigung::vertragsende($falsch, '2026-01-01', '2026-01-01');
    } catch (InvalidArgumentException) {
        $abgelehnt = true;
    }
    pruefe($abgelehnt, "Vertragsende: unbekannte Zahlungsweise „{$falsch}“ wird abgelehnt");
}

// Der Administrator kündigt
[$org, $admin, $kennung] = $kunde('kd-a', ['finanzen', 'vertrieb']);
Apps::orgPreiseSpeichern($pdo, $org, ['paket_finanzen' => '20,00', 'paket_vertrieb' => '10,00']);
$mitgliedId = (new Benutzer($pdo, $org))->anlegen(['name' => 'Mitglied A', 'email' => 'mitglied@kd-a.test', 'benutzername' => 'mitglied-kd-a',
    'passwort' => $pw, 'passwort2' => $pw], 'mitglied');
$mitglied = ['id' => $mitgliedId, 'name' => 'Mitglied A', 'email' => 'mitglied@kd-a.test', 'rolle' => 'admin']; // die Rolle zählt aus der Datenbank
[, $fremd] = $kunde('kd-fremd');
$beginn = '2026-01-10';

pruefe($k->moeglich($orgs->nachId($org)) === null && $k->laufende($org) === null, 'Kunde mit Paketen kann kündigen');
erwarteFehler(fn() => $k->kuendigen($org, $admin, 'falsch', $kennung), 'Passwort', 'Falsches Passwort');
erwarteFehler(fn() => $k->kuendigen($org, $admin, $pw, 'KBS-000000'), 'Organisations-ID', 'Falsche ID');
erwarteFehler(fn() => $k->kuendigen($org, $admin, $pw, ''), 'Organisations-ID', 'Leere ID');
erwarteFehler(fn() => $k->kuendigen($org, $mitglied, $pw, $kennung), 'Administrator', 'Mitglied darf nicht');
erwarteFehler(fn() => $k->kuendigen($org, $fremd, $pw, $kennung), 'Administrator', 'Administrator einer anderen Organisation darf nicht');
$pdo->prepare('UPDATE kbs_benutzer SET aktiv = 0 WHERE id = ?')->execute([$admin['id']]);
erwarteFehler(fn() => $k->kuendigen($org, $admin, $pw, $kennung), 'Administrator', 'Inaktiver Administrator darf nicht');
$pdo->prepare('UPDATE kbs_benutzer SET aktiv = 1 WHERE id = ?')->execute([$admin['id']]);
pruefe($offene($org) === 0 && $post === [], 'Abgelehnte Versuche ändern nichts und verschicken nichts');

$r = $k->kuendigen($org, $admin, $pw, ' ' . strtolower(str_replace('-', ' ', $kennung)), $jetzt);
pruefe($r['status'] === 'gekuendigt' && $r['vertragsende'] === Kuendigung::vertragsende('monatlich', date('Y-m-d', $jetzt), $beginn), 'Gekündigt mit Vertragsende');
pruefe($r['vertragsende'] === '2026-12-31' && $r['eingang'] === '2026-12-05' && $r['gekuendigt_am'] === '2026-12-05 10:00:00'
    && $r['erfasst_durch'] === 'kunde' && $r['begruendung'] === null && (int)$r['offen'] === 1, 'Eingang, Zeitpunkt und „durch den Kunden“');
pruefe($r['kennung'] === $kennung && $r['org_name'] === 'Test kd-a GmbH' && $r['admin_name'] === 'Admin kd-a' && $r['admin_email'] === 'admin@kd-a.test'
    && $r['pakete'] === 'finanzen,vertrieb' && (int)$r['preis_cent'] === 3000 && $r['zahlungsweise'] === 'monatlich', 'Protokoll: Organisation, Administrator, Pakete, Preis, Zahlungsweise');
pruefe($k->laufende($org) === $r && $k->nachId((int)$r['id']) === $r, 'laufende() und nachId() liefern die entschlüsselte Zeile');
pruefe($k->nachId(999999) === null, 'Unbekannte ID: null');
$roh = $pdo->query('SELECT org_name, admin_name, admin_email FROM kbs_kuendigungen WHERE id = ' . (int)$r['id'])->fetch();
pruefe(str_starts_with($roh['admin_email'], 'v1:') && str_starts_with($roh['admin_name'], 'v1:') && str_starts_with($roh['org_name'], 'v1:'),
    'Personenangaben stehen mit dem App-Schlüssel verschlüsselt in der Datenbank');
pruefe(array_column($post, 0) === ['admin@kd-a.test', 'kbs-admin@hsc-sa.de'], 'Mails an Kunde und Betreiber');
$kundenText = MailVorlage::text($post[0][1]);
pruefe(str_contains($post[0][1]['betreff'], '31.12.2026') && str_contains($kundenText, 'Guten Tag Admin kd-a') && str_contains($kundenText, 'Sie')
    && str_contains($kundenText, '31.12.2026') && str_contains($kundenText, '30 Tage') && str_contains($kundenText, 'zurücknehmen')
    && str_contains($kundenText, $kennung), 'Bestätigung an den Kunden mit Vertragsende und nächsten Schritten');
$betreiberText = MailVorlage::text($post[1][1]);
pruefe(str_contains($post[1][1]['betreff'], 'Kündigung') && str_contains($betreiberText, 'Test kd-a GmbH') && str_contains($betreiberText, 'admin@kd-a.test')
    && str_contains($betreiberText, '31.12.2026') && str_contains($betreiberText, '30,00') && str_contains($betreiberText, 'plattform/index.php'),
    'Nachricht an den Betreiber mit den Angaben');

erwarteFehler(fn() => $k->kuendigen($org, $admin, $pw, $kennung), 'bereits', 'Nur eine laufende Kündigung');
erwarteFehler(fn() => $k->erfassen($org, '2026-12-01', null, '', $jetzt), 'bereits', 'Auch der Betreiber erfasst keine zweite');
pruefe(str_contains((string)$k->moeglich($orgs->nachId($org)), 'bereits'), 'moeglich() nennt die laufende Kündigung');
erwarteFehler(fn() => KundeWerden::appsAendern($pdo, $org, ['arbeit'], [], 'monatlich', $admin), 'gekündigt', 'Pakete gesperrt');
erwarteFehler(fn() => KundeWerden::appsAendern($pdo, $org, ['finanzen', 'vertrieb'], [], 'jaehrlich', $admin), 'gekündigt', 'Zahlungsweise gesperrt');
$o = $orgs->nachId($org);
pruefe($o['paket'] === 'finanzen,vertrieb' && $o['zahlungsweise'] === 'monatlich' && !$pdo->inTransaction(), 'Pakete und Zahlungsweise unverändert');

// Rücknahme durch den Kunden: bis einschließlich Vertragsende
$amEnde = strtotime('2026-12-31 23:59:00');
$danach = strtotime('2027-01-01 00:01:00');
erwarteFehler(fn() => $k->zuruecknehmen($org, $admin, 'falsch', $amEnde), 'Passwort', 'Rücknahme: falsches Passwort');
erwarteFehler(fn() => $k->zuruecknehmen($org, $mitglied, $pw, $amEnde), 'Administrator', 'Rücknahme: Mitglied darf nicht');
erwarteFehler(fn() => $k->zuruecknehmen($org, $admin, $pw, $danach), '31.12.2026', 'Rücknahme am Tag nach Vertragsende nicht mehr');
pruefe($offene($org) === 1, 'Abgelehnte Rücknahmen ändern nichts');
$post = [];
$k->zuruecknehmen($org, $admin, $pw, $amEnde);
$alt = $k->nachId((int)$r['id']);
pruefe($k->laufende($org) === null && $alt['status'] === 'zurueckgenommen' && $alt['offen'] === null && $alt['zurueckgenommen_am'] === '2026-12-31 23:59:00',
    'Rücknahme am Vertragsende möglich, Protokollzeile bleibt');
pruefe(array_column($post, 0) === ['admin@kd-a.test', 'kbs-admin@hsc-sa.de'] && str_contains($post[0][1]['betreff'], 'zurückgenommen')
    && str_contains($post[1][1]['betreff'], 'zurückgenommen'), 'Mails zur Rücknahme an Kunde und Betreiber');
erwarteFehler(fn() => $k->zuruecknehmen($org, $admin, $pw, $amEnde), 'keine laufende', 'Ohne laufende Kündigung keine Rücknahme');
// Abbestellung und Wechsel auf jährlich gelten zum nächsten 1. (PaketWechsel); hier gleich angewendet
$wechsel = KundeWerden::appsAendern($pdo, $org, ['arbeit'], [], 'jaehrlich', $admin, '2026-12-05')['wechsel'];
PaketWechsel::anwenden($pdo, '2027-01-01');
pruefe($wechsel['ab'] === '2027-01-01' && $wechsel['zahlungsweiseAb'] === '2027-01-01' && $orgs->nachId($org)['paket'] === 'arbeit', 'Nach der Rücknahme sind die Pakete wieder änderbar');
$r2 = $k->kuendigen($org, $admin, $pw, $kennung, $jetzt);
pruefe((int)$r2['id'] !== (int)$r['id'] && $r2['vertragsende'] === '2027-12-31' && $r2['zahlungsweise'] === 'jaehrlich',
    'Nach der Rücknahme erneut kündbar; Jahresvertrag zum Ende der neuen Laufzeit ab 01.01.2027 (laufzeit_beginn)');

// Betreiber nimmt auch nach dem Vertragsende zurück, aber nur solange „gekündigt“
$pdo->prepare("UPDATE kbs_kuendigungen SET status = 'beendet' WHERE id = ?")->execute([$r2['id']]);
erwarteFehler(fn() => $k->zuruecknehmen($org, null), 'beendet', 'Beendete Verträge lassen sich so nicht zurücknehmen');
erwarteFehler(fn() => $k->zuruecknehmen($org, $admin, $pw, $jetzt), 'beendet', 'Auch der Kunde nicht');
$pdo->prepare("UPDATE kbs_kuendigungen SET status = 'gekuendigt' WHERE id = ?")->execute([$r2['id']]);
$k->zuruecknehmen($org, null, '', strtotime('2027-02-01 08:00:00'));
pruefe($k->laufende($org) === null && $k->nachId((int)$r2['id'])['status'] === 'zurueckgenommen', 'Betreiber nimmt ohne Passwort zurück, auch nach dem Vertragsende');

// Nicht kündbar
[$test, $testAdmin, $testKennung] = $kunde('kd-test');
Apps::testStarten($pdo, $test);
erwarteFehler(fn() => $k->kuendigen($test, $testAdmin, $pw, $testKennung), 'Testzeitraum', 'Testzeitraum nicht kündbar');
Apps::testBeenden($pdo, $test); // für spätere Tests (Erinnerung nach dem Testzeitraum)
foreach (['wartend', 'gesperrt', 'beendet'] as $status) {
    [$nf, $nfAdmin, $nfKennung] = $kunde("kd-$status");
    $pdo->prepare('UPDATE kbs_organisationen SET freigabe_status = ? WHERE id = ?')->execute([$status, $nf]);
    erwarteFehler(fn() => $k->kuendigen($nf, $nfAdmin, $pw, $nfKennung), 'freigeschaltet', "Organisation „{$status}“ nicht kündbar");
    if ($status !== 'gesperrt') { // eine gesperrte kann der Betreiber kündigen (KuendigungGesperrtTest)
        erwarteFehler(fn() => $k->erfassen($nf, '2026-12-01', null, '', $jetzt), 'freigeschaltet', "Organisation „{$status}“: auch nicht erfassbar");
    }
    $pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = ?")->execute([$nf]); // für spätere Tests
}
[$leer, $leerAdmin, $leerKennung] = $kunde('kd-leer', []);
erwarteFehler(fn() => $k->kuendigen($leer, $leerAdmin, $pw, $leerKennung), 'Pakete', 'Ohne Paket nichts zu kündigen');
[$eigen, $eigenAdmin, $eigenKennung] = $kunde('kd-eigen');
pruefe(str_contains((string)$k->moeglich(['kennung' => KBS_EIGENE_ORG] + $orgs->nachId($eigen)), 'Betreiber'), 'Eigene Organisation: moeglich() lehnt ab');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $eigen]);
erwarteFehler(fn() => $k->kuendigen($eigen, $eigenAdmin, $pw, KBS_EIGENE_ORG), 'Betreiber', 'KBS_EIGENE_ORG nicht kündbar');
erwarteFehler(fn() => $k->erfassen($eigen, '2026-12-01', null, '', $jetzt), 'Betreiber', 'KBS_EIGENE_ORG nicht erfassbar');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([$eigenKennung, $eigen]);
erwarteFehler(fn() => $k->erfassen(999999, '2026-12-01', null, '', $jetzt), 'existiert nicht', 'Unbekannte Organisation');

// Paket mit Preis 0 ist kündbar
[$frei, $freiAdmin, $freiKennung] = $kunde('kd-null');
Apps::orgPreiseSpeichern($pdo, $frei, ['paket_finanzen' => '0']);
$r0 = $k->kuendigen($frei, $freiAdmin, $pw, $freiKennung, $jetzt);
pruefe($r0['status'] === 'gekuendigt' && (int)$r0['preis_cent'] === 0, 'Paket mit Preis 0 € ist kündbar');

// Betreiber erfasst: berechnetes Ende, angepasstes Ende nur mit Begründung
[$be, $beAdmin] = $kunde('kd-betr');
$pdo->prepare("UPDATE kbs_organisationen SET zahlungsweise = 'jaehrlich', vertrag_beginn = '2026-03-01' WHERE id = ?")->execute([$be]);
erwarteFehler(fn() => $k->erfassen($be, '2026-12-06', null, '', $jetzt), 'Zukunft', 'Eingang nicht in der Zukunft');
erwarteFehler(fn() => $k->erfassen($be, '2026-02-30', null, '', $jetzt), 'Datum', 'Unmögliches Eingangsdatum');
erwarteFehler(fn() => $k->erfassen($be, '2026-12-01', '2027-13-01', 'Grund', $jetzt), 'Datum', 'Unmögliches Vertragsende');
erwarteFehler(fn() => $k->erfassen($be, '2026-12-01', '2027-01-31', '  ', $jetzt), 'Begründung', 'Angepasstes Ende nur mit Begründung');
erwarteFehler(fn() => $k->erfassen($be, '2026-12-01', '2026-11-30', 'Grund', $jetzt), 'vor dem Eingang', 'Vertragsende nicht vor dem Eingang');
erwarteFehler(fn() => $k->erfassen($be, '2026-12-01', '2027-01-31', str_repeat('x', 1001), $jetzt), 'Zeichen', 'Begründung begrenzt');
pruefe($offene($be) === 0, 'Abgelehnte Erfassungen ändern nichts');
$post = [];
$rb = $k->erfassen($be, '2026-12-01', '2027-01-31', ' Test lief bis März, Kulanz ', $jetzt);
pruefe($rb['erfasst_durch'] === 'betreiber' && $rb['eingang'] === '2026-12-01' && $rb['vertragsende'] === '2027-01-31'
    && $rb['begruendung'] === 'Test lief bis März, Kulanz' && $rb['gekuendigt_am'] === '2026-12-05 10:00:00'
    && $rb['admin_email'] === 'admin@kd-betr.test' && $rb['admin_name'] === 'Admin kd-betr', 'Erfasst mit angepasstem Ende und erstem Administrator');
pruefe(array_column($post, 0) === ['admin@kd-betr.test', 'kbs-admin@hsc-sa.de'] && str_contains(MailVorlage::text($post[1][1]), 'Kulanz')
    && !str_contains(MailVorlage::text($post[0][1]), 'Kulanz'), 'Mails zur Erfassung; die Begründung sieht nur der Betreiber');
$k->zuruecknehmen($be, null, '', $jetzt);
$rb2 = $k->erfassen($be, '2026-12-01', '', 'überflüssig', $jetzt);
pruefe($rb2['vertragsende'] === '2027-02-28' && $rb2['begruendung'] === null, 'Ohne Vorgabe gilt das berechnete Ende, ohne Begründung');
$k->zuruecknehmen($be, null, '', $jetzt);
// Vertragsende vor heute (z. B. verspätet erfasster Eingang): nur mit ausdrücklicher Bestätigung genau dieses Datums
erwarteFehler(fn() => $k->erfassen($be, '2026-12-01', '2026-12-03', 'Verspätet erfasst', $jetzt), '03.12.2026', 'Vertragsende in der Vergangenheit: ohne Bestätigung abgelehnt');
erwarteFehler(fn() => $k->erfassen($be, '2026-12-01', '2026-12-03', 'Verspätet erfasst', $jetzt, '2026-12-02'), '03.12.2026', 'Bestätigung eines anderen Datums zählt nicht');
pruefe($offene($be) === 0, 'Dabei nichts erfasst');
$rv = $k->erfassen($be, '2026-12-01', '2026-12-03', 'Verspätet erfasst', $jetzt, '2026-12-03');
pruefe($rv['vertragsende'] === '2026-12-03', 'Mit Bestätigung erfasst');
$k->zuruecknehmen($be, null, '', $jetzt);
pruefe($k->erfassen($be, date('Y-m-d', $jetzt), '2026-12-05', 'Heute', $jetzt)['vertragsende'] === '2026-12-05', 'Vertragsende heute braucht keine Bestätigung');
$k->zuruecknehmen($be, null, '', $jetzt);
$rb3 = $k->erfassen($be, date('Y-m-d', $jetzt), '2027-02-28', '', $jetzt);
pruefe($rb3['vertragsende'] === '2027-02-28' && $rb3['begruendung'] === null, 'Das berechnete Ende braucht keine Begründung; Eingang heute');

// Ohne aktiven Administrator lässt sich trotzdem erfassen
[$oa, $oaAdmin] = $kunde('kd-ohne');
$pdo->prepare('UPDATE kbs_benutzer SET aktiv = 0 WHERE id = ?')->execute([$oaAdmin['id']]);
$post = [];
$logAlt = ini_set('error_log', sys_get_temp_dir() . '/kbs-test-error.log'); // die Protokollzeilen sind hier erwartet
$ro = $k->erfassen($oa, '2026-12-01', null, '', $jetzt);
pruefe($ro['admin_email'] === '' && $ro['admin_name'] === '' && array_column($post, 0) === ['kbs-admin@hsc-sa.de'],
    'Ohne aktiven Administrator: erfasst, Mail nur an den Betreiber');

// Ein gescheiterter Mailversand macht nichts rückgängig, die zweite Mail wird trotzdem versucht
$versuche = [];
Mail::$abfangen = function (string $an) use (&$versuche): void {
    $versuche[] = $an;
    throw new RuntimeException('SMTP nicht erreichbar');
};
[$mf, $mfAdmin, $mfKennung] = $kunde('kd-mail');
$rm = $k->kuendigen($mf, $mfAdmin, $pw, $mfKennung, $jetzt);
pruefe($rm['status'] === 'gekuendigt' && $offene($mf) === 1 && $versuche === ['admin@kd-mail.test', 'kbs-admin@hsc-sa.de'],
    'Mailfehler: Kündigung besteht, beide Mails versucht');
$versuche = [];
$k->zuruecknehmen($mf, $mfAdmin, $pw, $jetzt);
pruefe($offene($mf) === 0 && $versuche === ['admin@kd-mail.test', 'kbs-admin@hsc-sa.de'], 'Mailfehler: Rücknahme besteht ebenfalls');
ini_set('error_log', (string)$logAlt);
Mail::$abfangen = $fangen;

// Verletzt das Einfügen doch den eindeutigen Schlüssel, kommt eine verständliche Meldung statt eines SQL-Fehlers
$pdo->exec("CREATE TRIGGER kbs_test_doppelt BEFORE INSERT ON kbs_kuendigungen FOR EACH ROW
    SIGNAL SQLSTATE '23000' SET MYSQL_ERRNO = 1062, MESSAGE_TEXT = 'Duplicate entry'");
try {
    erwarteFehler(fn() => $k->kuendigen($mf, $mfAdmin, $pw, $mfKennung, $jetzt), 'bereits', 'Doppelter Schlüssel ergibt „bereits gekündigt“');
} finally {
    $pdo->exec('DROP TRIGGER kbs_test_doppelt');
}
pruefe(!$pdo->inTransaction() && $offene($mf) === 0, 'Danach keine offene Transaktion und keine Zeile');

// Zwei gleichzeitige Kündigungen (zwei Prozesse, beide warten auf dieselbe Organisation): genau eine gewinnt
[$gz, $gzAdmin, $gzKennung] = $kunde('kd-gleich');
$skript = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($skript, '<?php require ' . var_export(KBS_WURZEL . '/includes/bootstrap.php', true) . ';
Mail::$abfangen = function (): void {};
Db::setzen(Db::verbinden(TEST_DB_NAME));
try {
    (new Kuendigung(Db::get()))->kuendigen((int)$argv[1], ["id" => (int)$argv[2]], "Geheim-Wort-1", $argv[3]);
    echo "gekuendigt";
} catch (Throwable $e) {
    echo get_class($e), ": ", $e->getMessage();
}');
$sperre = Db::verbinden(TEST_DB_NAME);
$sperre->beginTransaction();
$sperre->query("SELECT id FROM kbs_organisationen WHERE id = $gz FOR UPDATE")->fetchAll();
$laeufe = [];
foreach ([1, 2] as $n) {
    $prozess = proc_open([PHP_BINARY, $skript, (string)$gz, (string)$gzAdmin['id'], $gzKennung], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $laeufe[] = [$prozess, $rohre];
}
usleep(1500000);
$wartend = $offene($gz) === 0;
$sperre->commit();
$aus = [];
foreach ($laeufe as [$prozess, $rohre]) {
    $aus[] = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($prozess);
}
unlink($skript);
sort($aus);
pruefe($wartend, 'Solange die Organisation gesperrt ist, kündigt kein zweiter Vorgang an ihr vorbei');
pruefe($offene($gz) === 1 && $aus[1] === 'gekuendigt' && str_starts_with($aus[0], 'EingabeFehler') && str_contains($aus[0], 'bereits'),
    'Gleichzeitig: eine Kündigung, die andere bekommt „bereits“ – ' . implode(' | ', $aus));

Mail::$abfangen = null;
