<?php
// Gestaltung im Stil der Organisation und Absenderwahl (GeschaeftsMail, MarketingMail::geschaeftlichSenden, AgentMail)
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'gm');
$laden = fn() => (new Organisationen($pdo))->nachId($org);
$benutzer = new Benutzer($pdo, $org);
$a = $benutzer->anlegen(['name' => 'Anna <Adler>', 'email' => 'gm-anna@privat.test', 'benutzername' => 'gm-anna', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
AgentBausteine::setzen($pdo, $org, ['mail']);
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
pruefe(str_contains($ohne['text'], '0800 ZENTRALE') && !str_contains($ohne['text'], '@gm.test') && !str_contains($ohne['text'], 'Leitung'), 'Ohne Benutzer: Angaben der Organisation');
pruefe(!str_contains(GeschaeftsMail::bauen($laden(), $a, 'A', 'B', 'T', $pdo)['text'], 'ZENTRALE'), 'Eigenes Telefon hat Vorrang');

if (!is_dir(Logo::ordner())) {
    mkdir(Logo::ordner(), 0775, true);
}
$png = bin2hex(random_bytes(16)) . '.png';
file_put_contents(Logo::ordner() . '/' . $png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$pdo->prepare('UPDATE kbs_organisationen SET logo_datei = ? WHERE id = ?')->execute([$png, $org]);
$mit = GeschaeftsMail::bauen($laden(), 0, 'Büro', 'B', 'T', $pdo);
pruefe(($mit['bilder']['org-logo'] ?? '') === Logo::pfad($png) && str_contains($mit['html'], 'cid:org-logo'), 'PNG-Logo eingebettet');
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
pruefe($post[0]['von'] === 'post@gm.test' && !str_contains($post[0]['text'], '@gm.test'), 'Ohne eigenes: Postfach der Organisation');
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
pruefe(!str_contains($post[0]['html'], 'org-logo') && str_contains($post[0]['text'], 'Mit freundlichen Grüßen'), 'Marketing unverändert');
MarketingMail::$abfangen = null;

pruefe(HscMailDesign::ohneSchlussgruss("Hallo\n\nHerzliche Grüße aus Rothenburg\nAnna", 'Herzliche Grüße aus Rothenburg') === 'Hallo', 'Eigene Grußformel wird abgeschnitten');
pruefe(HscMailDesign::ohneSchlussgruss("Hallo\n\nBis bald\nAnna", 'Bis bald') === 'Hallo', 'Auch eine ungewöhnliche Grußformel');

// KI-Assistent: HSC-SA-Design nur für den Besitzer der persönlichen Zugänge der Betreiber-Organisation
$kennung = $laden()['kennung'];
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $org]);
Agent::schluesselSpeichern($pdo, $org, 'mistral', 'mistral-start-schluessel-123', 'mistral-large-latest');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
$gesendet = [];
Postfachzugriff::$versandFunktion = function (string $roh) use (&$gesendet) { $gesendet[] = $roh; };
AgentMail::fuer($laden(), $a, $pdo)->ausfuehren('mail_senden', ['an' => 'k@kunde.test', 'betreff' => 'B', 'text' => 'T']);
$mime = (string)preg_replace('/=\r\n/', '', $gesendet[0]);
pruefe(!str_contains($mime, 'hsc-portrait') && !str_contains($mime, 'Herrmann') && str_contains($mime, 'org-logo') && str_contains($mime, 'anna.adler@gm.test'), 'Mitglied der Betreiber-Organisation: eigene Signatur');
AgentBausteine::mailSpeichern($pdo, $org, $admin, ['gmail_adresse' => 'chef@gmail.com', 'gmail_passwort' => 'abcd', 'imap_host' => '']);
$gesendet = [];
AgentMail::fuer($laden(), $admin, $pdo)->ausfuehren('mail_senden', ['an' => 'k@kunde.test', 'betreff' => 'B', 'text' => 'T']);
pruefe(str_contains($gesendet[0], 'hsc-portrait'), 'Besitzer der Betreiber-Organisation: HSC-SA-Design wie bisher');

$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([$kennung, $org]);
Postfachzugriff::$versandFunktion = null;
Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$smtpPruefung = null;
(new Plattform($pdo))->loeschen($org);
Logo::loeschen($png);
