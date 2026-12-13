<?php
// Selbst-Export: ein Administrator lädt mit seinem Passwort alle Daten der eigenen Organisation herunter
$pdo = Db::get();
$pw = 'Geheim-Wort-1';
[$org, $admin] = testOrg($pdo, 'dx-a');
[$andere, $fremdAdmin] = testOrg($pdo, 'dx-b');
(new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Eigener Kunde AG']);
(new Kontakte($pdo, $andere))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Fremde Firma GmbH']);

/** Alle Einträge eines ZIPs (lokale Köpfe) entpackt aneinandergehängt. */
$entpacken = static function (string $pfad): string {
    $roh = (string)file_get_contents($pfad);
    $alles = '';
    for ($i = 0; substr($roh, $i, 4) === "PK\x03\x04";) {
        $k = unpack('Vsig/vv/vf/vm/vt/vd/Vcrc/Vc/Vu/vn/ve', substr($roh, $i, 30));
        $daten = substr($roh, $i + 30 + $k['n'] + $k['e'], $k['c']);
        $alles .= $k['m'] === 8 ? (string)gzinflate($daten) : $daten;
        $i += 30 + $k['n'] + $k['e'] + $k['c'];
    }
    return $alles;
};

$e = OrgExport::fuerAdministrator($pdo, $org, $admin, $pw);
$inhalt = $entpacken($e['pfad']);
pruefe(str_starts_with((string)file_get_contents($e['pfad']), "PK") && $e['name'] === OrgExport::dateiname('Test dx-a GmbH'), 'ZIP mit dem Namen der Organisation');
pruefe(str_contains($inhalt, 'Eigener Kunde AG') && !str_contains($inhalt, 'Fremde Firma GmbH'), 'Nur die Daten der eigenen Organisation');
@unlink($e['pfad']);

erwarteFehler(fn() => OrgExport::fuerAdministrator($pdo, $org, $admin, 'falsch'), 'Passwort ist falsch', 'Falsches Passwort');
erwarteFehler(fn() => OrgExport::fuerAdministrator($pdo, $org, $fremdAdmin, $pw), 'Nur ein Administrator', 'Administrator einer anderen Organisation');
$pdo->prepare("UPDATE kbs_benutzer SET rolle = 'mitglied' WHERE id = ?")->execute([$admin]);
erwarteFehler(fn() => OrgExport::fuerAdministrator($pdo, $org, $admin, $pw), 'Nur ein Administrator', 'Kein Administrator');
$pdo->prepare("UPDATE kbs_benutzer SET rolle = 'admin', aktiv = 0 WHERE id = ?")->execute([$admin]);
erwarteFehler(fn() => OrgExport::fuerAdministrator($pdo, $org, $admin, $pw), 'Nur ein Administrator', 'Deaktivierter Administrator');
$pdo->prepare('UPDATE kbs_benutzer SET aktiv = 1 WHERE id = ?')->execute([$admin]);

$pdo->prepare("UPDATE kbs_organisationen SET testzeitraum = 1, freigegeben_am = '2026-01-01 09:00:00' WHERE id = ?")->execute([$org]);
$e = OrgExport::fuerAdministrator($pdo, $org, $admin, $pw);
pruefe(is_file($e['pfad']) && filesize($e['pfad']) > 100, 'Auch ein abgelaufenes Testkonto kann exportieren');
@unlink($e['pfad']);

(new Plattform($pdo))->loeschen($org);
(new Plattform($pdo))->loeschen($andere);

// Passwort-Hashes aus „Passwort ändern?“ gehören nicht in das ZIP
[$orgH, $adminH] = testOrg($pdo, 'dx-hash');
$pdo->prepare("UPDATE kbs_benutzer SET neues_passwort_hash = 'RESET-HASH-MARKE', neues_passwort_bis = '2027-01-01 10:00:00' WHERE id = ?")->execute([$adminH]);
$e = OrgExport::fuerAdministrator($pdo, $orgH, $adminH, $pw);
pruefe(!str_contains($entpacken($e['pfad']), 'RESET-HASH-MARKE'), 'Kein Hash eines angeforderten neuen Passworts im ZIP');
@unlink($e['pfad']);
(new Plattform($pdo))->loeschen($orgH);

// Bricht das Skript ab (Verbindung weg, Zeit- oder Speicherlimit), bleibt keine unverschlüsselte Datei liegen
$kind = 'require ' . var_export(KBS_WURZEL . '/lib/OrgExport.php', true) . '; $p = OrgExport::tempDatei(); file_put_contents($p, "x"); echo $p; trigger_error("Abbruch", E_USER_ERROR);';
$ausgabe = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=0 -r ' . escapeshellarg(str_replace('"', "'", $kind)));
clearstatcache();
pruefe(str_contains($ausgabe, 'kbs') && !is_file(trim($ausgabe)), 'Nach einem Abbruch ist die temporäre Datei entfernt');

// Private Verläufe des KI-Assistenten: im Selbst-Export nur die eigenen, der Export des Betreibers bleibt vollständig
[$orgK, $adminK] = testOrg($pdo, 'dx-chat');
$pdo->prepare("INSERT INTO kbs_benutzer (org_id, benutzername, name, email, passwort_hash, rolle) VALUES (?, 'dx-kollege', 'Kollege', 'kollege@dx.test', 'x', 'mitglied')")->execute([$orgK]);
$kollege = (int)$pdo->lastInsertId();
foreach ([[$adminK, 'CHAT-EIGEN'], [$kollege, 'CHAT-KOLLEGE']] as [$wer, $marke]) {
    $pdo->prepare("INSERT INTO kbs_agent_nachrichten (org_id, benutzer_id, rolle, inhalt) VALUES (?, ?, 'user', ?)")->execute([$orgK, $wer, $marke]);
    $pdo->prepare("INSERT INTO kbs_agent_freigaben (token, org_id, benutzer_id, aktion, parameter, tool_use_id, ablauf) VALUES (?, ?, ?, 'x', ?, 'x', '2027-01-01 10:00:00')")
        ->execute([md5($marke), $orgK, $wer, "FREIGABE-$marke"]);
}
$e = OrgExport::fuerAdministrator($pdo, $orgK, $adminK, $pw);
$inhalt = $entpacken($e['pfad']);
@unlink($e['pfad']);
pruefe(str_contains($inhalt, 'CHAT-EIGEN') && str_contains($inhalt, 'FREIGABE-CHAT-EIGEN'), 'Eigener Verlauf ist dabei');
pruefe(!str_contains($inhalt, 'CHAT-KOLLEGE'), 'Verlauf und offene Aktionen anderer Benutzer fehlen (SQL und CSV)');
pruefe(str_contains($inhalt, 'kollege@dx.test') && str_contains($inhalt, 'nur die eigenen'), 'Der Benutzer selbst bleibt enthalten; LIESMICH nennt die Einschränkung');
$voll = tempnam(sys_get_temp_dir(), 'kbs-export-');
(new OrgExport($pdo, $orgK))->zipSchreiben($voll);
$inhalt = $entpacken($voll);
@unlink($voll);
pruefe(str_contains($inhalt, 'CHAT-KOLLEGE') && !str_contains($inhalt, 'nur die eigenen'), 'Export des Betreibers unverändert vollständig');
(new Plattform($pdo))->loeschen($orgK);

// Kündigungs-Export: eine Datei für alle Administratoren, deshalb ganz ohne Verläufe des KI-Assistenten
Mail::$abfangen = function (): void {
};
$k = new Kuendigung($pdo);
$fremde = $pdo->query('SELECT id, vertragsende FROM kbs_kuendigungen WHERE offen = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
$pdo->exec("UPDATE kbs_kuendigungen SET vertragsende = '2099-12-31' WHERE offen = 1");
[$orgE, $adminE] = testOrg($pdo, 'dx-ende');
Apps::paketeSpeichern($pdo, $orgE, ['finanzen']);
$pdo->prepare("UPDATE kbs_organisationen SET freigegeben_am = '2026-01-10 09:00:00' WHERE id = ?")->execute([$orgE]);
$pdo->prepare("INSERT INTO kbs_agent_nachrichten (org_id, benutzer_id, rolle, inhalt) VALUES (?, ?, 'user', 'CHAT-VOR-ENDE')")->execute([$orgE, $adminE]);
$pdo->prepare("INSERT INTO kbs_agent_freigaben (token, org_id, benutzer_id, aktion, parameter, tool_use_id, ablauf) VALUES (?, ?, ?, 'x', 'FREIGABE-VOR-ENDE', 'x', '2027-01-01 10:00:00')")
    ->execute([md5('vor-ende'), $orgE, $adminE]);
$neu = $k->erfassen($orgE, '2026-12-05', null, '', strtotime('2026-12-05 10:00:00'));
$k->lauf(strtotime('2027-01-01 05:00:00'));
$datei = (string)$pdo->query('SELECT export_datei FROM kbs_kuendigungen WHERE id = ' . (int)$neu['id'])->fetchColumn();
$klar = tempnam(sys_get_temp_dir(), 'kbs-export-');
ExportAblage::ausgeben($datei, static function (string $block) use ($klar): void {
    file_put_contents($klar, $block, FILE_APPEND);
});
$inhalt = $entpacken($klar);
@unlink($klar);
pruefe(str_contains($inhalt, 'admin@dx-ende.test') && !str_contains($inhalt, 'CHAT-VOR-ENDE') && !str_contains($inhalt, 'FREIGABE-VOR-ENDE'),
    'Kündigungs-Export: alle Daten, aber keine Verläufe des KI-Assistenten');
pruefe(str_contains($inhalt, 'in diesem Export nicht enthalten'), 'Kündigungs-Export: LIESMICH nennt die Einschränkung');
Mail::$abfangen = null;
(new Plattform($pdo))->loeschen($orgE);
foreach ($fremde as $id => $ende) {
    $pdo->prepare('UPDATE kbs_kuendigungen SET vertragsende = ? WHERE id = ?')->execute([$ende, $id]);
}
