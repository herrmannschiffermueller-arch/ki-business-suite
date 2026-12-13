<?php
// Firmenpostfach je Benutzer: Adressvorschlag, Servereinstellungen, Passwort speichern (BenutzerPostfach)
$pdo = Db::get();

$v = fn(string $n): string => BenutzerPostfach::adressvorschlag($n, 'firma.test');
pruefe($v('Jürgen Schäfermüller') === 'juergen.schaefermueller@firma.test', 'Umlaute');
pruefe($v('Prof. Dr. Anna-Lena von der Heide') === 'anna-lena.heide@firma.test', 'Titel, Bindestrich, erstes und letztes Wort');
pruefe($v('Dipl.-Ing. Max Muster') === 'max.muster@firma.test', 'Zusammengesetzter Titel');
pruefe($v('José Núñez') === 'jose.nunez@firma.test' && $v('Cher') === 'cher@firma.test', 'Akzente, Einzelname');
pruefe($v('李 伟') === '' && $v('  ') === '' && $v('Dr.') === '', 'Unbrauchbar: leer');
pruefe($v('Max 伟') === '' && $v('Anna -') === 'anna@firma.test', 'Nie ein halber oder ungültiger Vorschlag');

[$org, $admin] = testOrg($pdo, 'bp');
$benutzer = new Benutzer($pdo, $org);
$neu = fn(string $name, string $bn): int => $benutzer->anlegen(['name' => $name, 'email' => "$bn@privat.test", 'benutzername' => $bn,
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$a = $neu('Jürgen Schäfermüller', 'bp-juergen');
$b = $neu('Bert Beispiel', 'bp-bert');
$p = new BenutzerPostfach($pdo, $org);
$server = ['domain' => 'Firma.test', 'imap_host' => '93.184.215.14', 'smtp_host' => '93.184.215.14', 'smtp_port' => '587', 'sicherheit' => 'tls'];

pruefe($p->server() === null && $p->konto($a) === null && $p->adresse($a) === '', 'Ohne Servereinstellungen nichts');
AgentBausteine::setzen($pdo, $org, ['mail']);
foreach ([['imap_host' => '127.0.0.1'], ['smtp_host' => '10.0.0.5']] as $falsch) {
    erwarteFehler(fn() => $p->serverSpeichern($falsch + $server), 'Interne', 'Interne Adresse: ' . implode(' ', $falsch));
}
foreach (['outlook.office365.com', 'smtp.office365.com', 'imap-mail.outlook.com'] as $h) {
    erwarteFehler(fn() => $p->serverSpeichern(['imap_host' => $h] + $server), 'Microsoft 365', "Microsoft 365: $h");
}
erwarteFehler(fn() => $p->serverSpeichern(['smtp_port' => '8080'] + $server), 'Ports', 'Fremder Port');
erwarteFehler(fn() => $p->serverSpeichern(['sicherheit' => 'keine'] + $server), 'Verschlüsselung', 'Ohne Verschlüsselung');
erwarteFehler(fn() => $p->serverSpeichern(['domain' => 'post@firma.test'] + $server), 'Domain', 'Domain mit @');
$p->serverSpeichern($server);
pruefe($p->server()['domain'] === 'firma.test' && $p->server()['smtp_port'] === 587, 'Gespeichert, Domain klein');

pruefe($p->adresse($a) === 'juergen.schaefermueller@firma.test', 'Vorschlag als Adresse');
erwarteFehler(fn() => $p->adresseSetzen($a, 'juergen@fremd.test'), 'firma.test', 'Fremde Domain');
erwarteFehler(fn() => $p->adresseSetzen($a, 'BERT.beispiel@firma.test'), 'schon', 'Adresse eines anderen (Vorschlag, Großschreibung)');
$c = $neu('Bert Beispiel', 'bp-bert2');
$doppelt = array_column($p->uebersicht(), 'doppelt', 'id');
pruefe($doppelt[$b] === true && $doppelt[$c] === true && $doppelt[$a] === false, 'Gleiche Vorschläge sind markiert');

$imapFehler = false;
$smtp = true;
Postfachzugriff::$imapFabrik = function (array $konto) use (&$imapFehler) {
    if ($imapFehler) {
        throw new RuntimeException('Anmeldung abgelehnt für ' . $konto['passwort']);
    }
    return new class extends Imap {
        public function __construct()
        {
        }

        public function verbinden(): void
        {
        }

        public function ordner(): array
        {
            return [];
        }

        public function schliessen(): void
        {
        }
    };
};
Postfachzugriff::$smtpPruefung = function (array $konto) use (&$smtp): bool {
    if ($smtp === 'falsch') {
        throw new RuntimeException('535 Authentication failed ' . $konto['passwort']);
    }
    return $smtp;
};
$zeile = fn(int $id) => $pdo->query("SELECT passwort FROM kbs_mail_zugaenge WHERE benutzer_id = $id")->fetchColumn();
$eingabe = ['passwort' => 'Post-Geheim-77', 'funktion' => 'Buchhaltung', 'telefon' => '09861 123'];
$meldung = function (callable $f): string {
    try {
        $f();
        return '';
    } catch (EingabeFehler $ex) {
        return $ex->getMessage();
    }
};
$imapFehler = true;
$m = $meldung(fn() => $p->speichern($a, $eingabe));
pruefe($m !== '' && !str_contains($m, 'Post-Geheim-77') && $zeile($a) === false, 'IMAP scheitert: nichts gespeichert, kein Passwort in der Meldung');
$imapFehler = false;
$smtp = 'falsch';
$m = $meldung(fn() => $p->speichern($a, $eingabe));
pruefe($m !== '' && !str_contains($m, 'Post-Geheim-77') && $zeile($a) === false, 'Falsche SMTP-Anmeldung: nichts gespeichert');
$smtp = false;
BenutzerPostfach::$mailModus = 'smtp';
pruefe($meldung(fn() => $p->speichern($a, $eingabe)) !== '' && $zeile($a) === false, 'SMTP nicht erreichbar ohne Webspace-Versand: Fehler');
BenutzerPostfach::$mailModus = 'auto';
pruefe(str_contains($p->speichern($a, $eingabe), 'SPF') && $zeile($a) !== false, 'SMTP nicht erreichbar, Webspace-Versand: gespeichert mit Hinweis');
BenutzerPostfach::$mailModus = null;
$smtp = true;
pruefe($p->speichern($a, ['passwort' => '', 'funktion' => 'Leitung', 'telefon' => '']) === '' && $zeile($a) !== false, 'Leeres Passwort behält das gespeicherte');
erwarteFehler(fn() => $p->speichern($b, $eingabe), 'Administrator', 'Doppelter Vorschlag: erst der Administrator');
erwarteFehler(fn() => $p->speichern($neu('Dora Dritte', 'bp-dora'), ['passwort' => '', 'funktion' => '', 'telefon' => '']), 'Passwort', 'Ohne Passwort kein Zugang');

$roh = (string)$zeile($a);
pruefe($roh !== '' && !str_contains($roh, 'Post-Geheim-77'), 'Passwort verschlüsselt');
$k = $p->konto($a);
pruefe($k['adresse'] === 'juergen.schaefermueller@firma.test' && $k['benutzer'] === $k['adresse'] && $k['passwort'] === 'Post-Geheim-77'
    && $k['name'] === 'Jürgen Schäfermüller' && $k['imapPort'] === 993 && $k['smtpPort'] === 587 && $k['sicherheit'] === 'tls', 'Konto vollständig');
$pdo->prepare('UPDATE kbs_benutzer SET name = ? WHERE id = ?')->execute([Tresor::zu($org, 'Jürgen Neu'), $a]);
pruefe($p->adresse($a) === 'juergen.schaefermueller@firma.test', 'Adresse bleibt nach Namensänderung');
pruefe($p->konto($b) === null, 'Mitglied ohne Passwort hat kein Konto');
AgentBausteine::setzen($pdo, $org, []);
pruefe($p->konto($a) !== null && AgentBausteine::postfaecher((new Organisationen($pdo))->nachId($org), $a, $pdo) === [], 'Ohne Baustein für „Kommunikation“ nutzbar, nicht für den Assistenten');
AgentBausteine::setzen($pdo, $org, ['mail']);

$sql = (new OrgExport($pdo, $org))->sql('kbs_mail_zugaenge')['inhalt'];
pruefe(!str_contains($sql, 'Post-Geheim-77') && !str_contains($sql, $roh), 'Kein Passwort im Export');

$p->stilSpeichern("Per Sie, knapp.", '');
pruefe($p->stil() === ['stil' => 'Per Sie, knapp.', 'gruss' => 'Mit freundlichen Grüßen'], 'Schreibstil, Standardgruß');
erwarteFehler(fn() => $p->stilSpeichern(str_repeat('a', 501), ''), '500', 'Schreibstil zu lang');

$p->serverSpeichern($server);
pruefe($zeile($a) !== false, 'Gleiche Servereinstellungen: Passwort bleibt');
$p->serverSpeichern(['imap_host' => '93.184.215.15'] + $server);
pruefe($zeile($a) === false, 'Geänderter Server: alle Passwörter weg');
$p->speichern($a, $eingabe);
$p->entfernen($a);
pruefe($zeile($a) === false, 'Angaben löschen');

// Anlässe, bei denen das gespeicherte Passwort sofort verschwindet
$p->serverSpeichern($server);
$da = function () use ($p, $a, $eingabe, $zeile): bool {
    $p->speichern($a, $eingabe);
    return $zeile($a) !== false;
};
$angaben = fn(array $neu = []): array => $neu + ['name' => 'Jürgen Neu', 'email' => 'bp-juergen@privat.test', 'benutzername' => 'bp-juergen', 'rolle' => 'mitglied', 'aktiv' => 1, 'apps' => []];
$apps = Apps::freigeschaltet((new Organisationen($pdo))->nachId($org));
$da();
$benutzer->aendern($a, $angaben(['name' => 'Jürgen Anders', 'apps' => $apps]), $apps);
$benutzer->aendern($a, $angaben(['email' => 'BP-Juergen@privat.test']), $apps);
$benutzer->setzeRolleUndStatus($a, 'admin', true);
$benutzer->setzeRolleUndStatus($a, 'mitglied', true);
$p->adresseSetzen($a, 'juergen.schaefermueller@firma.test');
pruefe($zeile($a) !== false, 'Name, Apps, Rolle, gleiche Adresse und E-Mail: Passwort bleibt');
$benutzer->aendern($a, $angaben(['email' => 'chef@privat.test']), $apps);
pruefe($zeile($a) === false, 'Neue Profil-E-Mail (Weg zum Passwort-Reset): Passwort weg');
$da();
$benutzer->aendern($a, $angaben(['email' => 'chef@privat.test', 'benutzername' => 'bp-lu']), $apps);
pruefe($zeile($a) === false, 'Neuer Benutzername: Passwort weg');
$da();
$benutzer->setzeRolleUndStatus($a, 'mitglied', false);
pruefe($zeile($a) === false, 'Deaktiviert: Passwort weg');
$benutzer->setzeRolleUndStatus($a, 'mitglied', true);
pruefe($p->konto($a) === null, 'Nach dem Reaktivieren neu eingeben');
$da();
$p->adresseSetzen($a, 'lu@firma.test');
pruefe($zeile($a) === false && $p->adresse($a) === 'lu@firma.test', 'Neue Postfachadresse: Passwort weg');
$da();
$benutzer->loeschen($a, $admin, (new Organisationen($pdo))->nachId($org), static function (): void {
});
pruefe($zeile($a) === false, 'Benutzer gelöscht: Passwort weg');

Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$smtpPruefung = null;
(new Plattform($pdo))->loeschen($org);

// Die Profilkarte belegt Funktion und Telefon vor, sonst löschte jedes erneute Speichern beides.
[$org5, $admin5] = testOrg($pdo, 'bp5');
$p5 = new BenutzerPostfach($pdo, $org5);
$pdo->prepare('UPDATE kbs_benutzer SET funktion = ?, telefon = ? WHERE id = ?')->execute([Tresor::zu($org5, 'Vertrieb'), Tresor::zu($org5, '09861 123'), $admin5]);
pruefe($p5->angaben($admin5) === ['funktion' => 'Vertrieb', 'telefon' => '09861 123'], 'Funktion und Telefon zum Vorbelegen');
pruefe($p->angaben($admin5) === ['funktion' => '', 'telefon' => ''], 'Angaben anderer Organisationen bleiben leer');
