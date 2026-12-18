<?php
// Gestaltung im Stil der Organisation und Absenderwahl (GeschaeftsMail, MarketingMail::geschaeftlichSenden, AgentMail)
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'gm');
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$benutzer = new Benutzer($pdo, $org);
$a = $benutzer->anlegen(['name' => 'Anna <Adler>', 'email' => 'gm-anna@privat.test', 'benutzername' => 'gm-anna', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
testSchalter($pdo, $org, ['mail']);
Postfachzugriff::$imapFabrik = static fn() => new class extends Imap {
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
Postfachzugriff::$smtpPruefung = static fn(): bool => true;
$p = new BenutzerPostfach($pdo, $org);
$p->serverSpeichern(['domain' => 'gm.test', 'imap_host' => '93.184.215.14', 'smtp_host' => '93.184.215.14', 'smtp_port' => 587, 'sicherheit' => 'tls']);
$p->stilSpeichern('', 'Herzliche Grüße aus Rothenburg');
$p->adresseSetzen($a, 'anna.adler@gm.test');
$p->speichern($a, ['passwort' => 'Anna-Geheim-1', 'funktion' => 'Leitung Einkauf', 'telefon' => '09861 555']);

$d = GeschaeftsMail::bauen($laden(), $a, 'Anna <Adler>', 'Betreff', "Guten Tag,\n\n<script>x</script>", $pdo, 'anna.adler@gm.test');
foreach (['Herzliche Grüße aus Rothenburg', 'Anna <Adler>', 'Leitung Einkauf', 'Test gm GmbH', 'Weg 1', '09861 555', 'anna.adler@gm.test'] as $teil) {
    pruefe(str_contains($d['text'], $teil) && str_contains($d['html'], htmlspecialchars($teil)), "Signatur und Gruß: $teil");
}
pruefe(!str_contains($d['html'], '<script>'), 'Eingaben maskiert');
pruefe($d['bilder'] === [] && !str_contains($d['html'], 'cid:'), 'Ohne Logo kein Bild');
$pdo->prepare('UPDATE kbs_organisationen SET telefon = ? WHERE id = ?')->execute([Tresor::zu($org, '0800 ZENTRALE'), $org]);
$ohne = GeschaeftsMail::bauen($laden(), 0, 'Büro', 'B', 'T', $pdo);
pruefe(str_contains($ohne['text'], '0800 ZENTRALE') && !str_contains($ohne['text'], 'anna.adler@gm.test') && !str_contains($ohne['text'], 'Leitung'), 'Ohne Benutzer: Angaben der Organisation');
pruefe(!str_contains(GeschaeftsMail::bauen($laden(), $a, 'A', 'B', 'T', $pdo)['text'], 'ZENTRALE'), 'Eigenes Telefon hat Vorrang');

// Web in der Signatur: volle Adresse mit https://; eine eingetragene Adresse ersetzt die Website
$pdo->prepare('UPDATE kbs_organisationen SET website = ? WHERE id = ?')->execute(['beispiel-web.test', $org]);
$w1 = GeschaeftsMail::bauen($laden(), $a, 'A', 'B', 'T', $pdo)['html'];
pruefe(str_contains($w1, 'href="https://beispiel-web.test"') && str_contains($w1, '>https://beispiel-web.test</a>') && !str_contains($w1, 'kbs-webseite'), 'Web mit https:// angezeigt, ohne weitere Adresse nur eine Zeile');
(new Organisationen($pdo))->mailDesignSpeichern($org, ['mail_hinweis' => GeschaeftsMail::HINWEIS_STANDARD, 'mail_web_zusatz' => 'https://beispiel-web.test/kbs-webseite/']);
$w2 = GeschaeftsMail::bauen($laden(), $a, 'A', 'B', 'T', $pdo)['html'];
pruefe(str_contains($w2, '>https://beispiel-web.test/kbs-webseite/</a>') && !str_contains($w2, '>https://beispiel-web.test</a>'), 'Eingetragene Web-Adresse ersetzt die Website');
try {
    (new Organisationen($pdo))->mailDesignSpeichern($org, ['mail_web_zusatz' => 'javascript:alert(1)']);
    pruefe(false, 'Ungültige Web-Adresse in der Signatur wird abgelehnt');
} catch (EingabeFehler $ex) {
    pruefe(str_contains($ex->getMessage(), 'Web-Adresse in der Signatur'), 'Ungültige Web-Adresse in der Signatur wird abgelehnt');
}

if (!is_dir(Logo::ordner())) {
    mkdir(Logo::ordner(), 0775, true);
}
$png = bin2hex(random_bytes(16)) . '.png';
file_put_contents(Logo::ordner() . '/' . $png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$png, $org]);
$mit = GeschaeftsMail::bauen($laden(), 0, 'Büro', 'B', 'T', $pdo);
pruefe(($mit['bilder']['org-logo'] ?? '') === Logo::pfad($png) && str_contains($mit['html'], 'cid:org-logo'), 'PNG-Logo eingebettet');
pruefe(preg_match('/<img src="cid:org-logo"[^>]*min-width:(\d+)px;max-width:none/', $mit['html']) === 1 && !str_contains($mit['html'], '<td width="1"'), 'Logo behält seine Breite auch bei img{max-width:100%}');
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([str_repeat('0', 32) . '.png', $org]);
pruefe(!str_contains(GeschaeftsMail::bauen($laden(), 0, 'Büro', 'B', 'T', $pdo)['html'], 'cid:'), 'Fehlende Logodatei: ohne Bild');
if (function_exists('imagewebp')) {
    $webp = bin2hex(random_bytes(16)) . '.webp';
    $bild = imagecreatetruecolor(20, 20);
    imagewebp($bild, Logo::ordner() . '/' . $webp);
    $pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$webp, $org]);
    $w = GeschaeftsMail::bauen($laden(), 0, 'Büro', 'B', 'T', $pdo);
    pruefe(str_ends_with($w['bilder']['org-logo'] ?? '', '.png') && str_starts_with((string)file_get_contents($w['bilder']['org-logo']), "\x89PNG"), 'WebP-Logo geht als PNG mit');
    Logo::loeschen($webp);
}
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$png, $org]);

// Absenderwahl
$post = [];
MarketingMail::$abfangen = function (array $m) use (&$post): void { $post[] = $m; };
pruefe(MarketingMail::absenderFuer($laden(), $a) === ['adresse' => 'anna.adler@gm.test', 'name' => 'Anna <Adler>', 'eigen' => true], 'Absender: eigenes Postfach');
pruefe(MarketingMail::absenderFuer($laden(), $admin) === null, 'Absender: ohne beide Postfächer keiner');
MarketingMail::geschaeftlichSenden($laden(), 'Anna <Adler>', 'k@kunde.test', '', 'B', 'T', [], $a);
pruefe($post[0]['von'] === 'anna.adler@gm.test' && isset($post[0]['bilder']['org-logo']) && str_contains($post[0]['text'], 'anna.adler@gm.test'), 'Versand vom eigenen Postfach mit Logo, auch ohne Postfach der Organisation');
$pdo->prepare('UPDATE kbs_organisationen SET mkt_smtp = ? WHERE id = ?')->execute([Krypto::verschluesseln(json_encode(
    ['host' => 'mail.example.org', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'post@gm.test', 'pass' => 'x', 'absender' => 'post@gm.test', 'absender_name' => 'Zentrale'])), $org]);
$post = [];
MarketingMail::geschaeftlichSenden($laden(), 'Admin gm', 'k@kunde.test', '', 'B', 'T', [], $admin);
pruefe($post[0]['von'] === 'post@gm.test' && !str_contains($post[0]['text'], 'anna.adler@gm.test') && str_contains($post[0]['text'], 'info@gm.test'), 'Ohne eigenes: Postfach der Organisation, E-Mail der Organisation in der Signatur');
pruefe(MarketingMail::absenderFuer($laden(), $admin) === ['adresse' => 'post@gm.test', 'name' => 'Zentrale', 'eigen' => false], 'Absender: Organisation');
$versuche = [];
MarketingMail::$abfangen = function (array $m) use (&$versuche): void {
    $versuche[] = $m['von'];
    throw new RuntimeException('SMTP Error: Could not authenticate.');
};
$fehler = false;
try {
    MarketingMail::geschaeftlichSenden($laden(), 'Anna', 'k@kunde.test', '', 'B', 'T', [], $a);
} catch (RuntimeException) {
    $fehler = true;
}
pruefe($fehler && $versuche === ['anna.adler@gm.test'], 'Eigenes Postfach scheitert: Fehler, nichts über das der Organisation');
MarketingMail::$abfangen = function (array $m) use (&$post): void { $post[] = $m; };

// Rechnung und Workflow-Mail nutzen das Postfach des Handelnden
$kontakt = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Gasse 2', 'plz' => '91541', 'ort' => 'Rothenburg', 'email' => 'k@kunde.test', 'kunde' => '1']);
$wd = new WorkflowDefinitionen($pdo, $org);
$chefin = $benutzer->nachId($admin);
$def = $wd->nachId($wd->speichern(null, ['name' => 'M', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [['typ' => 'mail_senden', 'betreff' => 'Danke', 'text' => 'T']]], $chefin));
$wd->aktivSetzen((int)$def['id'], true, $chefin);
$engine = new WorkflowEngine($pdo, $org);
$chance = (new Crm($pdo, $org))->speichern(null, ['titel' => 'X', 'phase' => 'angebot', 'kontakt_id' => $kontakt]);
$lauf = $engine->ausloesen($def, $chance, null);
$post = [];
$engine->ausfuehren($lauf, $benutzer->nachId($a), 'Anna', ['s1' => ['an' => 'k@kunde.test', 'betreff' => 'B', 'text' => 'T', 'senden' => true]]);
pruefe(($post[0]['von'] ?? '') === 'anna.adler@gm.test', 'Workflow-Mail vom Postfach dessen, der ausführt');
$rech = new Rechnungen($pdo, $org);
$rid = $rech->entwurfSpeichern(null, ['kontakt_id' => $kontakt, 'datum' => date('Y-m-d'), 'faellig_am' => date('Y-m-d', time() + 14 * 86400), 'betreff' => 'Rechnung'],
    [['text' => 'Beratung', 'menge' => '1', 'einheit' => 'Std.', 'einzelpreis' => '100,00', 'ust_satz' => 19]]);
$pdo->prepare('UPDATE kbs_organisationen SET steuernummer = ? WHERE id = ?')->execute([Tresor::zu($org, '123/456/78901'), $org]);
$rech->stellen($rid);
$post = [];
$rech->perMailSenden($rid, 'k@kunde.test', 'Rechnung', 'Anbei.', $a, 'Anna');
pruefe(($post[0]['von'] ?? '') === 'anna.adler@gm.test', 'Rechnung vom eigenen Postfach');
$post = [];
MarketingMail::senden(MarketingMail::konfig($laden()), $laden(), 'Marketing', ['email' => 'm@kunde.test', 'name' => 'M', 'token' => str_repeat('a', 32)], 'Kampagne', 'Text', false);
pruefe(str_contains($post[0]['html'], 'org-logo') && str_contains($post[0]['text'], 'Herzliche Grüße aus Rothenburg'), 'Kampagne nutzt Vorlage und Grußformel der Organisation');
MarketingMail::$abfangen = null;

pruefe(GeschaeftsMail::ohneSchlussgruss("Hallo\n\nHerzliche Grüße aus Rothenburg\nAnna", 'Herzliche Grüße aus Rothenburg') === 'Hallo', 'Eigene Grußformel wird abgeschnitten');
pruefe(GeschaeftsMail::ohneSchlussgruss("Hallo\n\nBis bald\nAnna", 'Bis bald') === 'Hallo', 'Auch eine ungewöhnliche Grußformel');

// ---------- Mail-Vorlage: Terminkasten, Hinweis, Unterzeile, Profilbild, Kampagne ----------
$bauen = fn(?int $wer = null) => GeschaeftsMail::bauen($laden(), $wer ?? $a, 'Anna', 'B', 'Text', $pdo);
$personal = new Benutzer($pdo, $org);
$angaben = ['funktion' => 'Leitung Einkauf', 'telefon' => '09861 555'];
$ohneAlles = $bauen();
pruefe(!str_contains($ohneAlles['html'], 'Termin wählen') && !str_contains($ohneAlles['text'], 'Termin mit'), 'Ohne Terminlink kein Terminkasten');
pruefe(str_contains($ohneAlles['text'], 'vertrauliche') && !str_contains($ohneAlles['text'], 'Datenschutzerklärung') && !str_contains($ohneAlles['text'], 'Privacy Policy'), 'Ohne Datenschutz-Adresse entfällt der Satz mit dem Link');

$orgs = new Organisationen($pdo);
$orgAngaben = ['mail_unterzeile' => 'Seminare & Beratung', 'mail_hinweis' => GeschaeftsMail::HINWEIS_STANDARD, 'datenschutz_url' => 'beispiel.de/datenschutz', 'termin_url' => 'https://beispiel.de/org-termin'];
$orgs->mailDesignSpeichern($org, $orgAngaben);
$m = $bauen();
pruefe($laden()['mail_hinweis'] === null, 'Unveränderter Standardtext wird nicht gespeichert');
pruefe(str_contains($m['html'], 'href="https://beispiel.de/org-termin"') && str_contains($m['text'], 'https://beispiel.de/org-termin') && str_contains($m['html'], 'Termin mit Anna vereinbaren'), 'Terminlink der Organisation');
pruefe(str_contains($m['html'], 'href="https://beispiel.de/datenschutz"') && str_contains($m['html'], '>Privacy Policy</a>') && !str_contains($m['text'], '{'), 'Datenschutz-Link im Hinweis');
pruefe(str_contains($m['html'], 'Seminare &amp; Beratung'), 'Unterzeile im Kopfband');

$personal->signaturSpeichern($a, $angaben + ['termin_url' => 'https://beispiel.de/anna']);
$m = $bauen();
pruefe(str_contains($m['html'], 'href="https://beispiel.de/anna"') && !str_contains($m['html'], 'org-termin'), 'Eigener Terminlink hat Vorrang');

foreach (['javascript:alert(1)', 'data:text/html,x', 'https://x y.de', 'https://ohne-punkt'] as $schlecht) {
    try {
        $personal->signaturSpeichern($a, $angaben + ['termin_url' => $schlecht]);
        pruefe(false, "Link abgelehnt: $schlecht");
    } catch (EingabeFehler) {
        pruefe(true, "Link abgelehnt: $schlecht");
    }
}

$orgs->mailDesignSpeichern($org, ['mail_hinweis' => ''] + $orgAngaben);
pruefe(!str_contains($bauen()['text'], 'vertrauliche'), 'Geleerter Hinweis bleibt leer');
$orgs->mailDesignSpeichern($org, ['mail_hinweis' => "Nur <intern>.\r\n\r\nSiehe {unsere Hinweise}."] + $orgAngaben);
$m = $bauen();
pruefe(str_contains($m['html'], 'Nur &lt;intern&gt;.') && str_contains($m['html'], '>unsere Hinweise</a>'), 'Eigener Hinweis maskiert und verlinkt');
$pdo->prepare('UPDATE kbs_organisationen SET mail_hinweis = NULL WHERE id = ?')->execute([$org]);

if (function_exists('imagecreatetruecolor')) {
    $quelle = sys_get_temp_dir() . '/kbs-test-foto.png';
    $bild = imagecreatetruecolor(100, 100);
    imagefill($bild, 0, 0, imagecolorallocate($bild, 200, 40, 40));
    imagepng($bild, $quelle);
    Profilbild::hochladen($pdo, $org, $a, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $quelle], false);
    pruefe(!isset($bauen()['bilder']['absender-bild']), 'Profilbild ohne Zustimmung nicht in der Mail');
    $personal->signaturSpeichern($a, $angaben + ['bild_in_mail' => '1']);
    $m = $bauen();
    $rund = imagecreatefrompng($m['bilder']['absender-bild'] ?? $quelle);
    pruefe(isset($m['bilder']['absender-bild']) && str_contains($m['html'], 'cid:absender-bild') && (imagecolorsforindex($rund, imagecolorat($rund, 0, 0))['alpha'] ?? 0) === 127, 'Mit Zustimmung rund eingebettet');
    pruefe(!isset($bauen(0)['bilder']['absender-bild']), 'Ohne sendende Person kein Bild');
    Profilbild::entfernen($pdo, $org, $a);
    unlink($quelle);

    $breit = bin2hex(random_bytes(16)) . '.png';
    $bild = imagecreatetruecolor(600, 100);
    imagepng($bild, Logo::ordner() . '/' . $breit);
    $pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$breit, $org]);
    pruefe(str_contains($bauen()['html'], 'width="160" height="27"'), 'Breites Logo behält sein Seitenverhältnis');
    Logo::loeschen($breit);
    $pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$png, $org]);
}

$post = [];
MarketingMail::$abfangen = function (array $m) use (&$post): void { $post[] = $m; };
MarketingMail::senden(MarketingMail::konfig($laden()), $laden(), 'Anna', ['email' => 'm@kunde.test', 'name' => 'M', 'token' => str_repeat('a', 32)], 'Kampagne', 'Text', true, $a);
pruefe(str_contains($post[0]['html'], 'mkt-abmelden.php') && str_contains($post[0]['html'], 'mkt-pixel.php') && str_contains($post[0]['text'], 'mkt-abmelden.php')
    && str_contains($post[0]['text'], 'Leitung Einkauf') && isset($post[0]['bilder']['org-logo']) && isset($post[0]['kopf']['List-Unsubscribe']), 'Kampagne: Vorlage mit Signatur, Abmeldelink und Zählpixel');
MarketingMail::$abfangen = null;

$lang = "Hallo,\n\nViele Grüße an alle im Team.\n\n" . str_repeat("Weitere Zeile.\n", 6);
pruefe(GeschaeftsMail::ohneSchlussgruss($lang) === rtrim($lang), 'Grußzeile mitten im Text bleibt stehen');
pruefe(GeschaeftsMail::ohneSchlussgruss("Hallo\n\nViele Grüße\nAnna\nEinkauf") === 'Hallo', 'Schlussgruß mit Name und Funktion');

Postfachzugriff::$versandFunktion = null;
Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$smtpPruefung = null;
(new Plattform($pdo))->loeschen($org);
Logo::loeschen($png);
