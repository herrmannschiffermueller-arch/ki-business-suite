<?php
// Einrichtungsassistent: Schritte, Erledigt-Logik und Stand je Organisation
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$setzen = function (int $org, string $spalte, mixed $wert) use ($pdo): void {
    $pdo->prepare("UPDATE kbs_organisationen SET `$spalte` = ? WHERE id = ?")->execute([$wert, $org]);
};

[$org, $admin] = testOrg($pdo, 'assi', null);
$e = new Einrichtung($pdo, $org);
$a = ['rolle' => 'admin'];
pruefe($e->zielNachAnmeldung($a) === 'einrichtung.php' && $e->offen() === 'organisation', 'Neue Organisation: Assistent beim ersten offenen Schritt');
pruefe($e->zielNachAnmeldung(['rolle' => 'mitglied']) === 'index.php', 'Mitglied sieht ihn nie');
pruefe($e->zielNachAnmeldung($a + ['plattform_admin' => 1]) === 'index.php', 'Plattform-Administrator sieht ihn nie');
pruefe(array_keys($e->schritte()) === array_keys(Einrichtung::SCHRITTE), 'Alle sechs Schritte in der festen Reihenfolge');
pruefe($e->offen('organisation') === 'design', 'Nächster offener Schritt hinter „Organisation“');
erwarteFehler(fn() => $e->ohne('organisation'), 'Organisation', '„Brauche ich nicht“ gibt es für die Organisation nicht');
erwarteFehler(fn() => $e->ohne('quatsch'), '', 'Unbekannter Schritt abgelehnt');
[$suiteOrg] = testOrg($pdo, 'assisuite', null);
(new Einrichtung($pdo, $suiteOrg))->suiteKalender();
pruefe((new Einrichtung($pdo, $suiteOrg))->schritte()['kalender']['erledigt'], '„Der Kalender der Suite genügt“ erledigt den Schritt');
$e->ohne('kalender');
pruefe($e->schritte()['kalender']['erledigt'], '„Brauche ich nicht“ zählt als erledigt');
pruefe((new Einrichtung($pdo, $org))->schritte()['kalender']['erledigt'], 'Gilt für die Organisation, also auch für den zweiten Administrator');

// Organisation: ohne die App „Rechnungen“ genügt die Anschrift
$setzen($org, 'apps_aus', 'rechnungen');
pruefe($e->schritte()['organisation']['erledigt'], 'Ohne App „Rechnungen“ genügt die Anschrift');
$setzen($org, 'apps_aus', '');
pruefe(!$e->schritte()['organisation']['erledigt'], 'Mit App „Rechnungen“ fehlen Steuernummer und IBAN');
$orgs->aendern($org, array_merge($orgs->nachId($org), ['steuernummer' => '203/123/45678', 'iban' => 'DE89370400440532013000']));
pruefe($e->schritte()['organisation']['erledigt'], 'Mit Steuernummer und IBAN erledigt');

$setzen($org, 'apps_aus', 'fibu');
pruefe(!isset($e->schritte()['fibu']) && isset($e->schritte()['ki']), 'Abgeschaltete App „FIBU“: kein Schritt Buchführung');
$setzen($org, 'apps_aus', '');

// Jeder Schritt erkennt die vorhandene Angabe
pruefe(!$e->schritte()['design']['erledigt'] && !$e->schritte()['fibu']['erledigt'] && !$e->schritte()['email']['erledigt'] && !$e->schritte()['ki']['erledigt'], 'Noch offen: Erscheinungsbild, Buchführung, E-Mail, KI');
$setzen($org, 'logo_datei', 'logo-test.png');
$setzen($org, 'fibu_modus', 'euer');
MarketingMail::postfachSpeichern($pdo, $org, ['host' => '93.184.215.14', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'u@assi.test', 'pass' => 'Geheim-1', 'absender' => 'u@assi.test']);
KiModelle::zugangSpeichern($pdo, $org, 'bedrock', 'schluessel-123456', ['amazon.nova-lite-v1:0'], 'eu-central-1');
$s = $e->schritte();
pruefe($s['design']['erledigt'] && $s['fibu']['erledigt'] && $s['email']['erledigt'] && $s['ki']['erledigt'], 'Logo, Buchführung, Postfach und KI-Zugang erkannt');

pruefe($e->offen() === null && $e->zielNachAnmeldung($a) === 'index.php', 'Alles erledigt: kein Assistent');
pruefe($orgs->nachId($org)['assistent_beendet_am'] !== null, 'Das Ende ist gespeichert');
$setzen($org, 'logo_datei', null);
pruefe($e->zielNachAnmeldung($a) === 'index.php', 'Er kommt nicht zurück, wenn später etwas entfernt wird');

[$zweite, $zweiterAdmin] = testOrg($pdo, 'assi-kalender', null);
$e2 = new Einrichtung($pdo, $zweite);
$pdo->prepare('INSERT INTO kbs_kalender (org_id, benutzer_id, quelle, adresse) VALUES (?, ?, ?, ?)')->execute([$zweite, $zweiterAdmin, 'google', '']);
pruefe($e2->schritte()['kalender']['erledigt'], 'Ein gewählter Kalender irgendeines Benutzers zählt');
$setzen($zweite, 'testzeitraum', 1);
$setzen($zweite, 'freigegeben_am', date('Y-m-d H:i:s', time() - 40 * 86400));
pruefe($e2->zielNachAnmeldung($a) === 'index.php', 'Abgelaufener Testzeitraum: „Kunde werden“ hat Vorrang');
$setzen($zweite, 'testzeitraum', 0);
$e2->beenden();
pruefe($e2->zielNachAnmeldung($a) === 'index.php' && $e2->offen() !== null, '„Ohne Assistent einrichten“ beendet ihn, auch wenn Schritte offen sind');

// Einstieg: Schrittwahl und beide Login-Wege
pruefe($e2->waehlen('quatsch') === $e2->offen() && $e2->waehlen('email') === 'email' && $e2->waehlen(null) === $e2->offen(), 'Unbekannter Schritt führt zum ersten offenen');
foreach (['anmelden.php', 'passwort-festlegen.php'] as $d) {
    pruefe(str_contains((string)file_get_contents(KBS_WURZEL . '/' . $d), 'zielNachAnmeldung('), "$d fragt nach dem Assistenten");
}

// Schritte „Organisation“ und „Erscheinungsbild“: Teilformulare ändern nur ihre Felder
[$teil] = testOrg($pdo, 'assi-teil', null);
$e3 = new Einrichtung($pdo, $teil);
$e3->stammdaten('organisation', ['strasse' => 'Neuweg 2', 'name' => 'Gekapert', 'email' => 'fremd@boese.test']);
$o = $orgs->nachId($teil);
pruefe($o['strasse'] === 'Neuweg 2' && $o['name'] === 'Test assi-teil GmbH' && $o['email'] === 'info@assi-teil.test' && $o['ort'] === 'Rothenburg', 'Teilformular ändert nur seine Felder');
erwarteFehler(fn() => $e3->stammdaten('organisation', ['strasse' => '']), '', 'Ungültige Eingabe wird abgelehnt');
pruefe($orgs->nachId($teil)['strasse'] === 'Neuweg 2', 'Nach dem Fehler bleibt der Stand');
$e3->stammdaten('design', ['thema' => 'hanse', 'strasse' => 'Falsch 1']);
pruefe($orgs->nachId($teil)['strasse'] === 'Neuweg 2', 'Erscheinungsbild ändert keine Anschrift');
erwarteFehler(fn() => $e3->stammdaten('ki', []), '', 'Nur Schritte mit Stammdaten');

// Schritt „E-Mail“: ein vorhandener Mailserver wird nie überschrieben (sonst wären alle Passwörter weg)
[$mail, $mailAdmin] = testOrg($pdo, 'assi-mail', null);
$e4 = new Einrichtung($pdo, $mail);
$post = ['adresse' => 'admin@assi-mail.test', 'passwort' => '', 'imap_host' => '93.184.215.14', 'smtp_host' => '93.184.215.14', 'smtp_port' => '587', 'sicherheit' => 'tls'];
erwarteFehler(fn() => $e4->eigenesPostfach($mailAdmin, array_merge($post, ['adresse' => 'keine-adresse'])), 'Adresse', 'Ungültige Adresse abgelehnt');
$p = new BenutzerPostfach($pdo, $mail);
pruefe($p->server() === null, 'Bei ungültiger Adresse wird kein Server angelegt');
$e4->eigenesPostfach($mailAdmin, $post);
pruefe(($p->server()['domain'] ?? '') === 'assi-mail.test' && $p->adresse($mailAdmin) === 'admin@assi-mail.test', 'Ohne Server: er wird angelegt und die Adresse gesetzt');
$vorher = $p->server();
$e4->eigenesPostfach($mailAdmin, array_merge($post, ['smtp_host' => '93.184.215.99', 'imap_host' => '93.184.215.99']));
pruefe($p->server() === $vorher, 'Vorhandener Server bleibt unverändert');

// Schritt „KI-Zugang“: je Modell ein echter Aufruf, hier mit einem Ersatz-Modell
[$ki] = testOrg($pdo, 'assi-ki', null);
$e5 = new Einrichtung($pdo, $ki);
$ersatz = fn(array $geht): callable => fn(): KiModell => new class($geht) implements KiModell {
    public function __construct(private array $geht) {}
    public function nachricht(array $anfrage): array
    {
        if (!in_array($anfrage['model'], $this->geht, true)) {
            throw new EingabeFehler('Modell nicht freigeschaltet');
        }
        return ['content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn'];
    }
    public function modelle(): array { return $this->geht; }
};
$ja = fn(): int => 200;
$r = $e5->kiEinrichten('eu-central-1', 'schluessel-123456', ['openai.gpt-oss-20b', 'amazon.nova-lite-v1:0'], $ersatz([]), $ja);
$o = $orgs->nachId($ki);
pruefe(count(array_filter($r, 'is_string')) === 2 && $o['agent_modus'] === 'lokal' && isset(KiModelle::zugaenge($ki, $pdo)['bedrock']), 'Alle scheitern: Zugang gespeichert, Arbeitsweise bleibt lokal');
$r = $e5->kiEinrichten('eu-central-1', '', ['openai.gpt-oss-20b', 'amazon.nova-lite-v1:0'], $ersatz(['amazon.nova-lite-v1:0']), $ja);
$o = $orgs->nachId($ki);
pruefe($r['amazon.nova-lite-v1:0'] === null && is_string($r['openai.gpt-oss-20b']), 'Ergebnis je Modell');
pruefe($o['agent_modus'] === 'ki' && $o['agent_modell'] === 'bedrock:amazon.nova-lite-v1:0', 'Funktionierendes Modell ist Standard');
pruefe(Einrichtung::vorauswahl('eu-west-1', ['deepseek.v3.2', 'amazon.nova-lite-v1:0', 'stability.stable-image-core-v1:1']) === ['amazon.nova-lite-v1:0'], 'Vorauswahl nach Region, ohne Bildmodelle');
[$ki2] = testOrg($pdo, 'assi-ki2', null);
erwarteFehler(fn() => (new Einrichtung($pdo, $ki2))->kiEinrichten('eu-central-1', 'schluessel-123456', ['deepseek.v3.2'], $ersatz([])), 'nicht', 'Modell außerhalb der Region abgelehnt');
pruefe(!isset(KiModelle::zugaenge($ki2, $pdo)['bedrock']), 'Dabei wird nichts gespeichert');
erwarteFehler(fn() => (new Einrichtung($pdo, $ki2))->kiEinrichten('eu-central-1', 'schluessel-123456', [], $ersatz([])), 'Modell', 'Ohne Modell kein Speichern');

// Schritt „Kalender“: nach Google/Microsoft zurück in den Assistenten, aber nie auf ein fremdes Ziel
$s = ['kbs_oauth_ziel' => 'assistent'];
pruefe(Einrichtung::ruecksprungZiel($s, 'x.php') === url('einrichtung.php', ['schritt' => 'kalender']) && !isset($s['kbs_oauth_ziel']), 'Rücksprung in den Assistenten, einmalig');
$s = ['kbs_oauth_ziel' => 'https://boese.test'];
pruefe(Einrichtung::ruecksprungZiel($s, 'x.php') === 'x.php', 'Kein fremdes Ziel');

// ---------- Nachbesserungen aus dem Review ----------

// POST nur für einen ausdrücklich genannten Schritt
[$n] = testOrg($pdo, 'assi-n', null);
$e6 = new Einrichtung($pdo, $n);
pruefe($e6->gueltig(null) === null && $e6->gueltig('quatsch') === null && $e6->gueltig('kalender') === 'kalender', 'Ohne gültigen Schritt wird nichts gespeichert');
$setzen($n, 'apps_aus', 'fibu');
pruefe($e6->gueltig('fibu') === null, 'Schritt einer abgeschalteten App ist nicht ausführbar');
$e6->ohne('kalender');
$e6->ohne('kalender');
pruefe($orgs->nachId($n)['assistent_ohne'] === 'kalender', 'Doppelt abgesendet hakt nur einen Schritt ab');

// Vor dem Nachrüsten der Spalten erscheint der Assistent nirgends
pruefe(Einrichtung::bereit($orgs->nachId($n)) && !Einrichtung::bereit(['id' => $n, 'name' => 'alt']), 'Ohne die neuen Spalten ist der Assistent nicht bereit');

// Eigenes Postfach: scheitert es, bleibt auch der Mailserver nicht stehen
[$p, $pAdmin] = testOrg($pdo, 'assi-p', null);
$anderer = (new Benutzer($pdo, $p))->anlegen(['name' => 'Zweite Person', 'email' => 'zwei@assi-p.test', 'benutzername' => 'zwei-assi-p', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$pdo->prepare('UPDATE kbs_benutzer SET mail_adresse = ? WHERE id = ?')->execute([Tresor::zu($p, 'post@example.com'), $anderer]);
erwarteFehler(fn() => (new Einrichtung($pdo, $p))->eigenesPostfach($pAdmin, ['adresse' => 'post@example.com', 'imap_host' => 'example.com', 'smtp_host' => 'example.com', 'smtp_port' => 587, 'sicherheit' => 'tls']), 'hat schon', 'Vergebene Adresse abgelehnt');
pruefe((new BenutzerPostfach($pdo, $p))->server() === null, 'Dabei bleibt kein Mailserver zurück');

// KI-Zugang: Schlüsselprüfung, Standardmodell, Zeitgrenze
$beide = ['openai.gpt-oss-20b', 'amazon.nova-lite-v1:0'];
[$s1] = testOrg($pdo, 'assi-s', null);
$e7 = new Einrichtung($pdo, $s1);
erwarteFehler(fn() => $e7->kiEinrichten('eu-central-1', 'falsch-123456', $beide, $ersatz($beide), fn(): int => 403), 'abgelehnt', 'Abgelehnter Schlüssel bricht ab');
pruefe(KiModelle::zugaenge($s1, $pdo)['bedrock']['abgelehnt'] && !$e7->schritte()['ki']['erledigt'], 'Abgelehnt gespeichert, Schritt bleibt offen');
$r = $e7->kiEinrichten('eu-central-1', '', $beide, $ersatz(['amazon.nova-lite-v1:0']), fn(): int => 0);
pruefe($r['amazon.nova-lite-v1:0'] === null && !KiModelle::zugaenge($s1, $pdo)['bedrock']['abgelehnt'] && $orgs->nachId($s1)['agent_modell'] === 'bedrock:amazon.nova-lite-v1:0', 'Antwortet ein Modell, gilt der Schlüssel wieder');
$e7->kiEinrichten('eu-central-1', '', $beide, $ersatz($beide), $ja);
pruefe($orgs->nachId($s1)['agent_modell'] === 'bedrock:amazon.nova-lite-v1:0', 'Ein genutztes, funktionierendes Standardmodell bleibt');
$e7->kiEinrichten('eu-central-1', '', $beide, $ersatz(['openai.gpt-oss-20b']), $ja);
pruefe($orgs->nachId($s1)['agent_modell'] === 'bedrock:openai.gpt-oss-20b', 'Antwortet das Standardmodell nicht, wird gewechselt');
Agent::modusSetzen($pdo, $s1, 'lokal');
$e7->kiEinrichten('eu-central-1', '', $beide, $ersatz($beide), $ja);
pruefe($orgs->nachId($s1)['agent_modell'] === 'bedrock:openai.gpt-oss-20b' && $orgs->nachId($s1)['agent_modus'] === 'ki', 'Aus „lokal“ heraus zählt das erste antwortende Modell');
$zeit = 0;
$r = $e7->kiEinrichten('eu-central-1', '', $beide, $ersatz($beide), $ja, function () use (&$zeit): int { return $zeit += 50; });
pruefe($r['openai.gpt-oss-20b'] === null && $r['amazon.nova-lite-v1:0'] === Einrichtung::NICHT_GETESTET, 'Nach der Zeitgrenze werden Modelle nicht mehr getestet');

// Mistral, Claude und GPT im Assistenten: gleicher Ablauf, USA-Anbieter nur mit bestätigter eigener Verantwortung
[$d1, $d1Admin] = testOrg($pdo, 'assi-direkt', null);
$e8 = new Einrichtung($pdo, $d1);
$r = $e8->kiEinrichten('', 'mistral-schluessel-1', ['mistral-large-latest'], $ersatz(['mistral-large-latest']), $ja, null, 'mistral');
pruefe($r === ['mistral-large-latest' => null] && $orgs->nachId($d1)['agent_modell'] === 'mistral:mistral-large-latest' && $orgs->nachId($d1)['agent_modus'] === 'ki', 'Mistral ohne Häkchen eingerichtet, Modell ist Standard');
erwarteFehler(fn() => $e8->kiEinrichten('', 'claude-schluessel-1', ['claude-opus-5-5'], $ersatz(['claude-opus-5-5']), $ja, null, 'anthropic'), 'eigene Verantwortung', 'Claude verlangt die Bestätigung');
pruefe(!isset(KiModelle::zugaenge($d1, $pdo)['anthropic']), 'Ohne Bestätigung wird nichts gespeichert');
$r = $e8->kiEinrichten('', 'claude-schluessel-1', ['claude-opus-5-5'], $ersatz(['claude-opus-5-5']), $ja, null, 'anthropic', $d1Admin);
pruefe($r === ['claude-opus-5-5' => null] && $orgs->nachId($d1)['agent_modell'] === 'mistral:mistral-large-latest', 'Claude dazu: Das genutzte Standardmodell eines anderen Anbieters bleibt');
$e8->kiEinrichten('', 'openai-schluessel-1', ['gpt-6.2-sol'], $ersatz([]), $ja, null, 'openai', $d1Admin);
pruefe($orgs->nachId($d1)['agent_modell'] === 'mistral:mistral-large-latest' && isset(KiModelle::zugaenge($d1, $pdo)['openai']), 'Scheitert GPT, bleibt der Zugang gespeichert und der Standard unverändert');
erwarteFehler(fn() => $e8->kiEinrichten('', 'falsch-12345', ['mistral-large-latest'], $ersatz([]), fn(): int => 401, null, 'mistral'), 'Mistral hat den Schlüssel abgelehnt', 'Meldung nennt den Anbieter');
erwarteFehler(fn() => $e8->kiEinrichten('', 'schluessel-1234', ['x'], $ersatz([]), $ja, null, 'eigen'), 'aus der Liste', 'Der eigene Server gehört nicht in den Assistenten');

// Gesperrter Google Kalender lässt sich im Assistenten freigeben
[$g, $gAdmin] = testOrg($pdo, 'assi-g', null);
AgentBausteine::googleSpeichern($pdo, $g, $gAdmin, ['google_client_id' => '123-abc.apps.googleusercontent.com', 'google_client_secret' => 'geheim-1']);
AgentBausteine::googleVerbinden($pdo, $g, $gAdmin, 'erneuerung-1');
AgentBausteine::googleFreigeben($pdo, $g, $gAdmin, 'calendar', false);
(new Einrichtung($pdo, $g))->googleKalender($gAdmin);
pruefe((new Kalender($pdo, $orgs->nachId($g), $gAdmin, true))->einstellung()['quelle'] === 'google', 'Google Kalender freigegeben und verbunden');
