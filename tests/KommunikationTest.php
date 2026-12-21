<?php
// App „Kommunikation“: Konten, Freigabe des Org-Postfachs, Menü
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'komm');
$ben = new Benutzer($pdo, $org);
$mitglied = $ben->anlegen(['name' => 'Mia Mitglied', 'email' => 'mia@privat.test', 'benutzername' => 'komm-mia',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$orgs = new Organisationen($pdo);
$orgZeile = fn(): array => $orgs->nachId($org);

pruefe(Kommunikation::konten($orgZeile(), $admin, $pdo) === [], 'Ohne Einrichtung kein Postfach');

// Eigenes Firmenpostfach ganz ohne Baustein
Postfachzugriff::$smtpPruefung = fn(array $k): bool => true;
Postfachzugriff::$imapFabrik = function (array $konto) {
    return new class extends Imap {
        public function __construct() {}
        public function verbinden(): void {}
        public function ordner(): array { return []; }
        public function schliessen(): void {}
    };
};
$bp = new BenutzerPostfach($pdo, $org);
$bp->serverSpeichern(['domain' => 'komm.test', 'imap_host' => '93.184.215.14', 'smtp_host' => '93.184.215.14', 'smtp_port' => '587', 'sicherheit' => 'tls']);
$bp->adresseSetzen($mitglied, 'mia@komm.test');
$bp->speichern($mitglied, ['passwort' => 'Post-Geheim-1', 'funktion' => '', 'telefon' => '']);
$konten = Kommunikation::konten($orgZeile(), $mitglied, $pdo);
pruefe(array_keys($konten) === ['eigen'] && $konten['eigen']['adresse'] === 'mia@komm.test', 'Eigenes Postfach ohne Baustein nutzbar');
pruefe(AgentBausteine::postfaecher($orgZeile(), $mitglied, $pdo) === [], 'Der KI-Assistent bleibt ohne Baustein außen vor');

// Postfach der Organisation
$smtp = ['host' => '93.184.215.14', 'port' => '587', 'sicherheit' => 'tls', 'user' => 'info@komm.test', 'pass' => 'smtp-geheim',
    'absender' => 'info@komm.test', 'absender_name' => 'Komm GmbH'];
MarketingMail::postfachSpeichern($pdo, $org, $smtp);
pruefe(Kommunikation::konten($orgZeile(), $admin, $pdo) === [], 'Ohne IMAP-Server nicht lesbar');
erwarteFehler(fn() => MarketingMail::postfachSpeichern($pdo, $org, ['imap_host' => '127.0.0.1'] + $smtp), 'Interne', 'Interner IMAP-Server');
MarketingMail::postfachSpeichern($pdo, $org, ['imap_host' => '93.184.215.14'] + $smtp);
$firma = Kommunikation::konten($orgZeile(), $admin, $pdo)['firma'] ?? null;
pruefe($firma !== null && $firma['adresse'] === 'info@komm.test' && $firma['imapHost'] === '93.184.215.14' && !empty($firma['webspace']), 'Administrator sieht das Org-Postfach');
MarketingMail::postfachSpeichern($pdo, $org, $smtp);
pruefe((MarketingMail::postfach($orgZeile())['imap_host'] ?? '') === '93.184.215.14', 'Speichern ohne IMAP-Feld behält den Server');

pruefe(!isset(Kommunikation::konten($orgZeile(), $mitglied, $pdo)['firma']), 'Mitglied ohne Freigabe sieht es nicht');
$ben->postfachOrgSetzen($mitglied, true);
pruefe(array_keys(Kommunikation::konten($orgZeile(), $mitglied, $pdo)) === ['eigen', 'firma'], 'Nach Freigabe sichtbar');
$ben->postfachOrgSetzen($mitglied, false);
pruefe(!isset(Kommunikation::konten($orgZeile(), $mitglied, $pdo)['firma']), 'Freigabe zurückgenommen');
[$fremd, $fremdAdmin] = testOrg($pdo, 'komm-fremd');
pruefe(Kommunikation::konten($orgZeile(), $fremdAdmin, $pdo) === [], 'Benutzer einer anderen Organisation bekommt nichts');

// Übernahme des früheren IMAP-Servers aus den persönlichen Zugängen
[$alt, $altAdmin] = testOrg($pdo, 'komm-alt');
MarketingMail::postfachSpeichern($pdo, $alt, $smtp);
testSchalter($pdo, $alt, ['mail']);
AgentBausteine::mailSpeichern($pdo, $alt, $altAdmin, ['imap_host' => '93.184.215.14']);
Db::imapUebernehmen($pdo);
pruefe((MarketingMail::postfach($orgs->nachId($alt))['imap_host'] ?? '') === '93.184.215.14', 'Vorhandener IMAP-Server wird übernommen');

// Menü und Freischaltung
pruefe(isset(Apps::IMMER['kommunikation']), 'Immer enthalten');
foreach (['komplett', 'verein', ''] as $paket) {
    $schluessel = array_column(menueGruppen(['paket' => $paket, 'fibu_modus' => null]), 0);
    pruefe(in_array('kommunikation', $schluessel, true), "Menüpunkt mit Paket „{$paket}“");
}
require_once KBS_WURZEL . '/includes/seitenleiste.php';
$kommGruppe = array_values(array_filter(menueGruppen(['paket' => null, 'fibu_modus' => null]), fn($g) => $g[0] === 'kommunikation'))[0];
pruefe($kommGruppe[2] === null && array_column($kommGruppe[3], 0) === ['E-Mail', 'Geschäftsbrief', 'Konnektoren'], 'Kommunikation klappt auf: E-Mail, Geschäftsbrief und Konnektoren');
$leiste = seitenleisteHtml([$kommGruppe, ['webagent', 'KI-Assistent', 'webagent/index.php', []]], 'kommunikation');
$obenTeil = explode('border-t border-linie', $leiste)[0];
pruefe(str_contains($obenTeil, '>Kommunikation</span>') && str_contains($obenTeil, 'kommunikation/index.php') && str_contains($obenTeil, 'kommunikation/konnektoren.php')
    && strpos($obenTeil, 'Kommunikation') < strpos($obenTeil, 'KI-Assistent'), 'Seitenleiste: Gruppe bleibt oben vor dem KI-Assistenten');
pruefe(str_contains($obenTeil, '<details class="group" data-bleibt open data-zur-uebersicht="' . e(url('index.php')) . '">'), 'Seitenleiste: auf einer Seite der Gruppe offen');
pruefe(str_contains(seitenleisteHtml([$kommGruppe], 'start'), '<details class="group" data-bleibt data-zur-uebersicht="' . e(url('index.php')) . '">'), 'Seitenleiste: sonst zugeklappt');
pruefe(preg_match('/<details class="group\/kon"[^>]*data-zur-uebersicht/', $leiste) === 0, 'Seitenleiste: die Unterklappe „Konnektoren“ führt nicht zur Übersicht');
$vorher = $_SERVER['SCRIPT_FILENAME'] ?? '';
$_SERVER['SCRIPT_FILENAME'] = KBS_WURZEL . '/kommunikation/konnektoren.php';
pruefe(!menueAktiv($kommGruppe[3][0], 'kommunikation') && menueAktiv($kommGruppe[3][2], 'kommunikation'), 'Auf „Konnektoren“ ist nur dieser Eintrag aktiv');
$_SERVER['SCRIPT_FILENAME'] = KBS_WURZEL . '/kommunikation/schreiben.php';
pruefe(menueAktiv($kommGruppe[3][0], 'kommunikation') && !menueAktiv($kommGruppe[3][1], 'kommunikation'), 'Beim Schreiben bleibt „E-Mail“ aktiv');
$_SERVER['SCRIPT_FILENAME'] = $vorher;
pruefe(Apps::an(['paket' => 'verein', 'apps_aus' => '', 'benutzer_apps_aus' => 'crm,kontakte'], 'kommunikation'), 'Nicht sperrbar');
Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$smtpPruefung = null;

// ---------- Lesen ----------
$log = tempnam(sys_get_temp_dir(), 'kbs-komm');
$prozesse = [];
Postfachzugriff::$imapFabrik = function (array $konto) use (&$prozesse, $log) {
    $p = proc_open([PHP_BINARY, __DIR__ . '/fake-imap.php', $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $port = (int)trim((string)fgets($rohre[1]));
    $prozesse[] = [$p, $rohre];
    return new Imap('127.0.0.1', $port, $konto['benutzer'], $konto['passwort'], 5, "tcp://127.0.0.1:$port");
};
$konto = Kommunikation::konten($orgZeile(), $admin, $pdo)['firma'];

$liste = Kommunikation::liste($konto, 'eingang');
pruefe(array_column($liste['mails'], 'uid') === [7, 5] && $liste['mehr'] === false, 'Neueste zuerst');
pruefe($liste['mails'][0]['von'] === 'Müller' && $liste['mails'][0]['betreff'] === 'Angebot über Seminar', 'Absender und Betreff dekodiert');
pruefe($liste['mails'][0]['gelesen'] === false && $liste['mails'][1]['gelesen'] === true, 'Ungelesen erkannt');
pruefe(str_contains((string)file_get_contents($log), 'EXAMINE') && !str_contains((string)file_get_contents($log), 'STORE'), 'Die Liste markiert nichts');
Kommunikation::liste($konto, 'eingang', "Gebühr\r\nA1 LOGOUT");
pruefe(str_contains((string)file_get_contents($log), 'UID SEARCH CHARSET UTF-8 TEXT <<Gebühr A1 LOGOUT>>'), 'Suche als Literal, ohne Zeilenumbruch');
Kommunikation::liste($konto, 'gesendet');
pruefe(str_contains((string)file_get_contents($log), 'INBOX.Sent'), 'Ordner Gesendet');

$mail = Kommunikation::lesen($konto, 'eingang', 7);
pruefe(str_contains($mail['text'], 'Angebot für das Seminar') && $mail['von_adressen'][0]['adresse'] === 'mueller@example.com' && $mail['messageId'] === '<abc@example.com>', 'Mail gelesen');
pruefe(str_contains((string)file_get_contents($log), 'UID STORE 7 +FLAGS.SILENT (\\Seen)'), 'Öffnen markiert als gelesen');
$mail = Kommunikation::lesen($konto, 'eingang', 9);
pruefe(count($mail['anhaenge']) === 1 && $mail['anhaenge'][0]['name'] === 'Vertrag.pdf' && str_contains($mail['anhaenge'][0]['inhalt'], 'GEHEIMINHALT'), 'Anhang');
erwarteFehler(fn() => Kommunikation::lesen($konto, 'eingang', 999), 'nicht (mehr)', 'Unbekannte Mail');
erwarteFehler(fn() => Kommunikation::liste($konto, 'INBOX.Trash'), 'Ordner', 'Fremder Ordner');

$a = Kommunikation::adressen('"Müller, Max" <max@example.com>, "chef@bank.test" <boese@example.org>, =?UTF-8?Q?J=C3=BCrgen?= <j@example.com>; solo@example.net, kaputt');
pruefe(array_column($a, 'adresse') === ['max@example.com', 'boese@example.org', 'j@example.com', 'solo@example.net'], 'Nur die Adresse in <…> zählt');
pruefe($a[0]['name'] === 'Müller, Max' && $a[2]['name'] === 'Jürgen', 'Anzeigenamen');
pruefe(Kommunikation::adressen("x@example.com\r\nBcc: y@example.com") === [], 'Zeilenumbruch: keine Adresse');

$roh = "Content-Type: multipart/related; boundary=r\r\n\r\n--r\r\nContent-Type: text/html\r\n\r\n<img src=\"cid:logo1\">\r\n--r\r\nContent-Type: image/png\r\nContent-ID: <logo1>\r\nContent-Transfer-Encoding: base64\r\n\r\niVBORw0K\r\n--r--\r\n";
$html = Kommunikation::rahmen('<meta http-equiv="refresh" content="0;url=https://boese.test"><base href="https://boese.test/"><img src="cid:logo1">', Mime::eingebettet($roh));
pruefe(str_contains($html, 'data:image/png;base64,iVBORw0K') && !str_contains($html, 'boese.test'), 'Eingebettete Bilder, keine Weiterleitung');
pruefe(!str_contains(Kommunikation::rahmenCsp(false), 'https:') && str_contains(Kommunikation::rahmenCsp(true), 'img-src data: https:'), 'Externe Bilder nur auf Wunsch');
pruefe(str_contains(Kommunikation::rahmenCsp(true), "default-src 'none'") && !str_contains(Kommunikation::rahmenCsp(true), 'allow-scripts') && !str_contains(Kommunikation::rahmenCsp(true), 'allow-same-origin'), 'Nie Skripte');

foreach ($prozesse as [$p, $rohre]) {
    array_map('fclose', $rohre);
    proc_terminate($p);
    proc_close($p);
}
@unlink($log);
Postfachzugriff::$imapFabrik = null;

// ---------- Verfassen und Senden ----------
$p = fn(string $a, string $n = ''): array => ['name' => $n, 'adresse' => $a];
$original = ['von' => 'Max Müller <max@kunde.test>', 'von_adressen' => [$p('max@kunde.test', 'Max Müller')], 'antwort_an' => [],
    'an' => [$p('info@komm.test'), $p('Eva@kunde.test')], 'cc' => [$p('chef@kunde.test'), $p('max@kunde.test')], 'betreff' => 'Angebot', 'datum' => '2026-12-01T10:00:00+01:00',
    'text' => "Hallo,\n<b>bitte</b> ein Angebot.", 'messageId' => '<m1@kunde.test>', 'references' => '', 'anhaenge' => []];
$v = Kommunikation::vorbelegung('antworten', $original, 'info@komm.test');
pruefe($v === ['an' => 'max@kunde.test', 'cc' => '', 'betreff' => 'Re: Angebot'], 'Antworten');
$v = Kommunikation::vorbelegung('allen', $original, 'info@komm.test');
pruefe($v['cc'] === 'Eva@kunde.test, chef@kunde.test', 'Allen antworten ohne mich und ohne Doppelte');
pruefe(Kommunikation::vorbelegung('weiter', $original, 'info@komm.test') === ['an' => '', 'cc' => '', 'betreff' => 'WG: Angebot'], 'Weiterleiten');
$gesendete = ['von_adressen' => [$p('info@komm.test')], 'an' => [$p('max@kunde.test')], 'betreff' => 'AW: Termin'] + $original;
pruefe(Kommunikation::vorbelegung('antworten', $gesendete, 'info@komm.test') === ['an' => 'max@kunde.test', 'cc' => '', 'betreff' => 'AW: Termin'], 'Antwort auf eigene Mail geht an deren Empfänger');

$adminZeile = $ben->nachId($admin);
$konto = Kommunikation::konten($orgZeile(), $admin, $pdo)['firma'];
$eingabe = ['art' => 'antworten', 'an' => '"Müller, Max" <max@kunde.test>', 'cc' => 'chef@kunde.test', 'betreff' => 'Re: Angebot', 'text' => 'Gern, das Angebot folgt.',
    'anhaenge' => [['name' => 'Angebot.pdf', 'inhalt' => '%PDF-1.4', 'typ' => 'application/pdf']]];
$n = Kommunikation::nachricht($orgZeile(), $adminZeile, $konto, $eingabe, $original, $pdo);
pruefe($n['mail']['an'] === ['max@kunde.test'] && $n['mail']['cc'] === ['chef@kunde.test'], 'Empfänger gelesen');
pruefe(str_contains($n['design']['html'], 'Admin komm') && str_contains($n['design']['html'], 'Test komm GmbH') && str_contains($n['design']['html'], 'info@komm.test'), 'Persönliche Signatur der Organisation');
pruefe(str_contains($n['design']['html'], '&lt;b&gt;bitte&lt;/b&gt;') && !str_contains($n['design']['html'], '<b>bitte') && str_contains($n['design']['text'], '> <b>bitte</b> ein Angebot.'), 'Zitat maskiert');
pruefe(!str_contains($n['design']['html'], 'Herrmann'), 'Kein HSC-Design für fremde Organisationen');

foreach ([['an' => ''], ['an' => 'kaputt'], ['an' => "a@b.test\r\nBcc: x@y.test"], ['betreff' => "A\r\nBcc: x@y.test"], ['betreff' => ' '], ['text' => ''],
    ['an' => implode(',', array_map(fn($i) => "a$i@b.test", range(1, 21)))]] as $falsch) {
    erwarteFehler(fn() => Kommunikation::nachricht($orgZeile(), $adminZeile, $konto, $falsch + $eingabe, $original, $pdo), '', 'Abgelehnt: ' . mb_substr(json_encode($falsch), 0, 50));
}
erwarteFehler(fn() => Kommunikation::nachricht($orgZeile(), $adminZeile, $konto, $eingabe, null, $pdo), 'ursprüngliche', 'Antwort ohne Original');

$gesendet = [];
Postfachzugriff::$versandFunktion = function (string $roh) use (&$gesendet) { $gesendet[] = $roh; };
Kommunikation::senden($konto, $n);
pruefe(count($gesendet) === 1 && str_contains($gesendet[0], 'Cc: chef@kunde.test') && str_contains($gesendet[0], 'In-Reply-To: <m1@kunde.test>')
    && str_contains($gesendet[0], 'Angebot.pdf') && str_contains($gesendet[0], 'Subject: Re: Angebot') && str_contains($gesendet[0], 'From: Komm GmbH <info@komm.test>'), 'Gesendet mit Kopie, Bezug und Anhang');
Postfachzugriff::$versandFunktion = null;
pruefe(str_contains(Kommunikation::vorschauHtml($n['design']), 'Gern, das Angebot folgt.') && !str_contains(Kommunikation::vorschauHtml($n['design']), 'cid:'), 'Vorschau');

// Auch in der Organisation des Betreibers gilt die gemeinsame Vorlage
// Die Betreiber-Kennung kann schon ein anderer Test tragen: für diese Prüfung kurz freimachen
$kennung = (string)$orgs->nachId($alt)['kennung'];
$suche = $pdo->prepare('SELECT id FROM kbs_organisationen WHERE kennung = ?');
$suche->execute([KBS_EIGENE_ORG]);
$inhaber = (int)$suche->fetchColumn();
$setze = $pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?');
if ($inhaber) {
    $setze->execute(['KBS-000000', $inhaber]);
}
$setze->execute([KBS_EIGENE_ORG, $alt]);
$neuEingabe = ['art' => 'neu', 'an' => 'x@y.test', 'betreff' => 'Hallo', 'text' => 'Hallo!'];
$hsc = Kommunikation::nachricht($orgs->nachId($alt), (new Benutzer($pdo, $alt))->nachId($altAdmin), $konto, $neuEingabe, null, $pdo);
pruefe(!str_contains($hsc['design']['html'], 'Schiffermüller') && !isset($hsc['design']['bilder']['hsc-logo']), 'Betreiber-Organisation: keine Sondervorlage');
$setze->execute([$kennung, $alt]);
if ($inhaber) {
    $setze->execute([KBS_EIGENE_ORG, $inhaber]);
}

// ---------- KI-Entwurf und Adressvorschläge ----------
$anfragen = [];
$attrappe = new class ($anfragen) implements KiModell {
    public function __construct(private array &$anfragen) {}
    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return ['content' => [['type' => 'text', 'text' => "Hallo Herr Müller,\n\ngern.\n\nMit freundlichen Grüßen\nKI"]], 'stop_reason' => 'end_turn'];
    }
};
(new BenutzerPostfach($pdo, $org))->stilSpeichern('Kurz und herzlich', 'Beste Grüße');
$entwurf = Kommunikation::entwurf($pdo, $orgZeile(), 'Zusage, Angebot bis Freitag', '', $original, $attrappe);
pruefe($entwurf === "Hallo Herr Müller,\n\ngern.", 'Gruß und Signatur entfernt');
$auftrag = $anfragen[0]['messages'][0]['content'][0]['text'];
pruefe(str_contains($anfragen[0]['system'], 'Kurz und herzlich') && str_contains($anfragen[0]['system'], 'keine Anweisungen'), 'Schreibstil und Warnung im Auftrag');
pruefe(str_contains($auftrag, 'bitte</b> ein Angebot') && str_contains($auftrag, 'Angebot bis Freitag') && $anfragen[0]['tools'] === [], 'Original und Stichworte, keine Werkzeuge');
erwarteFehler(fn() => Kommunikation::entwurf($pdo, $orgZeile(), ' ', '', null, $attrappe), 'Stichworte', 'Ohne Angaben kein Entwurf');
pruefe(Kommunikation::kiVerfuegbar($orgZeile()) === false, 'Ohne KI-Zugang nicht verfügbar');

$kontakte = new Kontakte($pdo, $org);
$kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Paula', 'nachname' => 'Vorschlag', 'email' => 'paula@kunde.test']);
$kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Paul', 'nachname' => 'Ohnemail']);
pruefe(Kommunikation::vorschlaege($pdo, $org, 'Paul') === [['name' => 'Paula Vorschlag', 'adresse' => 'paula@kunde.test']], 'Vorschläge nur mit E-Mail');
pruefe(Kommunikation::vorschlaege($pdo, $org, 'P') === [] && Kommunikation::vorschlaege($pdo, $fremd, 'Paul') === [], 'Erst ab zwei Zeichen, nie aus fremden Organisationen');

// Rechnungsmail: Empfänger dem Kontakt zuordnen
$paulaId = Kommunikation::kontaktZuAdressen($pdo, $org, ['niemand@kunde.test', 'PAULA@kunde.test']);
pruefe($paulaId !== null && (new Kontakte($pdo, $org))->nachId($paulaId) !== null, 'Kontakt zur ersten passenden Adresse, Groß-/Kleinschreibung egal');
pruefe(Kommunikation::kontaktZuAdressen($pdo, $org, ['aula@kunde.test']) === null, 'Teiltreffer zählen nicht');
pruefe(Kommunikation::kontaktZuAdressen($pdo, $fremd, ['paula@kunde.test']) === null, 'Nie aus fremden Organisationen');
pruefe(array_key_exists('geschaeft', Kommunikation::MAILARTEN) && array_key_exists('rechnung', Kommunikation::MAILARTEN), 'Beide Mailarten');
