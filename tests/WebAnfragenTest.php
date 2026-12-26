<?php
// Web-Anfragen (WebAnfragen): Formular-Mails erkennen, mit KI einstufen, ins CRM eintragen, bestätigen und benachrichtigen.
// Postfach, Versand und Modell sind nachgestellt.
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'wa');
$benutzer = new Benutzer($pdo, $org);
$vera = $benutzer->anlegen(['name' => 'Vera Vertrieb', 'email' => 'vera@wa.test', 'benutzername' => 'wa-vera', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$otto = $benutzer->anlegen(['name' => 'Otto', 'email' => 'otto@wa.test', 'benutzername' => 'wa-otto', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');

$mails = new ArrayObject();
Postfachzugriff::$imapFabrik = static fn() => new class($mails) extends Imap {
    public function __construct(private ArrayObject $mails)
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

    public function stand(string $pfad): array
    {
        return ['gueltig' => 1, 'naechste' => count($this->mails) ? max(array_keys($this->mails->getArrayCopy())) + 1 : 1];
    }

    public function uidSuche(array $kriterien): array
    {
        $uids = array_keys($this->mails->getArrayCopy());
        sort($uids);
        return $uids;
    }

    public function uidHole(array $uids, int $maxBytes = 0): array
    {
        return array_intersect_key($this->mails->getArrayCopy(), array_flip($uids));
    }
};
Postfachzugriff::$smtpPruefung = static fn(): bool => true;
$gesendet = new ArrayObject();
$kaputt = new ArrayObject([false]);
Postfachzugriff::$versandFunktion = static function (string $mime) use ($gesendet, $kaputt): void {
    if ($kaputt[0]) {
        throw new RuntimeException('Versand fehlgeschlagen: Server nicht erreichbar');
    }
    $gesendet[] = $mime;
};
MarketingMail::postfachSpeichern($pdo, $org, ['host' => '93.184.215.14', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'info@muster.test', 'pass' => 'x-Geheim-1',
    'absender' => 'info@muster.test', 'absender_name' => 'Muster', 'imap_host' => '93.184.215.14']);

/** Nachgestelltes Modell: liefert die vorgegebenen Antworten der Reihe nach und merkt sich die Anfragen. */
$ki = new class implements KiModell {
    public array $antworten = [];
    public array $anfragen = [];

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        $a = array_shift($this->antworten) ?? throw new EingabeFehler('Modell nicht erreichbar.');
        return ['content' => [['type' => 'text', 'text' => is_string($a) ? $a : json_encode($a, JSON_UNESCAPED_UNICODE)]], 'stop_reason' => 'end_turn'];
    }
};
$ja = static fn(string $email, string $vorname = 'Eva', string $nachname = 'Kunde', string $firma = ''): array
    => ['einstufung' => 'ja', 'vorname' => $vorname, 'nachname' => $nachname, 'firma' => $firma, 'email' => $email, 'anliegen' => 'Möchte ein Angebot.'];
$formular = static fn(string $email, string $text = 'Bitte ein Angebot.', string $mehr = '', string $von = 'WordPress <wordpress@muster.test>'): string
    => "From: $von\r\nSubject: Kontaktformular www.muster.test\r\n{$mehr}Content-Type: text/plain; charset=utf-8\r\n\r\nName: Eva Kunde\r\nE-Mail: $email\r\n$text\r\n";
$an = static function (string $adresse) use ($gesendet): int {
    return count(array_filter($gesendet->getArrayCopy(), static fn(string $m): bool => preg_match('/^To:.*' . preg_quote($adresse, '/') . '/mi', $m) === 1));
};
$chancen = fn(): array => (new Crm($pdo, $org))->liste();

$wa = new WebAnfragen($pdo, $org);
$daten = ['url' => 'https://www.Muster.test/kontakt', 'postfach' => 'firma', 'verantwortlich_id' => $vera, 'begriffe' => implode(', ', WebAnfragen::BEGRIFFE),
    'betreff' => WebAnfragen::BETREFF, 'text' => WebAnfragen::TEXT];

erwarteFehler(fn() => $wa->speichern(null, $daten, $otto), 'Administrator', 'Nur Administratoren richten ein');
erwarteFehler(fn() => $wa->speichern(null, ['url' => 'muster'] + $daten, $admin), 'Adresse der Webseite', 'URL braucht eine Domain');
erwarteFehler(fn() => $wa->speichern(null, ['verantwortlich_id' => 0] + $daten, $admin), 'zuständige Person', 'Zuständige Person ist Pflicht');
erwarteFehler(fn() => $wa->speichern(null, ['text' => '{anliegen}'] + $daten, $admin), 'Platzhalter', 'Unbekannter Platzhalter');
$id = $wa->speichern(null, $daten, $admin);
pruefe($wa->webseite($id)['domain'] === 'muster.test' && (int)$wa->webseite($id)['aktiv'] === 0, 'Angelegt: Domain ohne www, ausgeschaltet');
pruefe(array_map('intval', $pdo->query("SELECT url LIKE 'kbs1:%', `text` LIKE 'kbs1:%' FROM kbs_mkt_webseiten WHERE id = $id")->fetch(PDO::FETCH_NUM)) === [1, 1], 'Webseite liegt verschlüsselt');
pruefe($wa->darfSehen($admin, $id) && $wa->darfSehen($vera, $id) && !$wa->darfSehen($otto, $id), 'Sehen: Administratoren und zuständige Person');

$mails[1] = $formular('alt@extern.test');
$wa->schalten($id, true, $admin);
WebAnfragen::lauf($pdo, strtotime('2027-03-01 10:00'), $ki);
pruefe($ki->anfragen === [] && $chancen() === [], 'Vorhandene Mails zählen nicht');

// Vorfilter: ohne Domain, ohne Stichwort, Antworten und automatische Antworten gehen nie an die KI
$mails[2] = "From: x@extern.test\r\nSubject: Angebot\r\nContent-Type: text/plain\r\n\r\nWir haben ein Angebot für supermuster.test.\r\n";
$mails[3] = $formular('gruss@extern.test', 'Nur ein Gruß.');
$mails[4] = $formular('antwort@extern.test', 'Ihr Angebot', "In-Reply-To: <a@b>\r\n");
$mails[5] = $formular('robot@extern.test', 'Angebot', "Auto-Submitted: auto-replied\r\n");
WebAnfragen::lauf($pdo, strtotime('2027-03-01 10:05'), $ki);
pruefe($ki->anfragen === [] && $wa->anfragen($admin) === [], 'Vorfilter: Domain, Stichwort, Antworten');

// Sichere Anfrage: Kontakt, Chance 10 %, Bestätigung, Nachricht an die zuständige Person
$mails[6] = $formular('eva@kunde.test', 'Was kostet ein Seminar? Bitte ein Angebot.');
$ki->antworten = [$ja('eva@kunde.test', 'Eva', 'Kunde', 'Kunde GmbH')];
WebAnfragen::lauf($pdo, strtotime('2027-03-01 10:10'), $ki);
$c = $chancen();
pruefe(count($c) === 1 && $c[0]['phase'] === 'neu' && (int)$c[0]['wahrscheinlichkeit'] === 10 && (int)$c[0]['verantwortlich_id'] === $vera, 'Neue Chance in „Neu“ mit 10 %');
pruefe($c[0]['naechster_schritt'] === 'Zurückmelden' && $c[0]['naechster_schritt_am'] === '2027-03-01' && $c[0]['firmenname'] === 'Kunde GmbH' && $c[0]['ap_nachname'] === 'Kunde', 'Nächster Schritt, Firma und Ansprechpartner');
pruefe($an('eva@kunde.test') === 1 && $an('vera@wa.test') === 1, 'Bestätigung und Benachrichtigung gesendet');
pruefe(!str_contains($ki->anfragen[0]['system'], 'eva@kunde.test') && str_contains(json_encode($ki->anfragen[0]['messages']), 'eva@kunde.test'), 'Mail ist Material, nicht Anweisung');
$z = $wa->anfragen($admin)[0];
pruefe($z['status'] === 'uebernommen' && (int)$z['chance_id'] === (int)$c[0]['id'] && $z['bestaetigung'] === 'gesendet' && (string)$z['auszug'] === '', 'Vermerkt, Auszug geleert');
WebAnfragen::lauf($pdo, strtotime('2027-03-01 10:15'), $ki);
pruefe(count($ki->anfragen) === 1 && count($chancen()) === 1, 'Keine Mail zweimal');

// Zweite Anfrage derselben Adresse: Chance weiterführen, Kontakt nicht überschreiben, keine zweite Bestätigung in 24 Stunden
$mails[7] = $formular('eva@kunde.test', 'Noch eine Frage zum Preis.');
$ki->antworten = [$ja('eva@kunde.test', 'Falsch', 'Name', 'Andere AG')];
WebAnfragen::lauf($pdo, strtotime('2027-03-01 11:00'), $ki);
$akt = (new Crm($pdo, $org))->aktivitaeten((int)$c[0]['id']);
pruefe(count($chancen()) === 1 && count($akt) === 1 && $akt[0]['art'] === 'mail', 'Offene Chance weitergeführt (Aktivität)');
pruefe((new Kontakte($pdo, $org))->nachId((int)$c[0]['ansprechpartner_id'])['nachname'] === 'Kunde' && $chancen()[0]['ap_vorname'] === 'Eva', 'Kontakt nicht überschrieben');
pruefe($an('eva@kunde.test') === 1 && $an('vera@wa.test') === 2, 'Keine zweite Bestätigung in 24 Stunden, Benachrichtigung trotzdem');

// Unsicher, erfundene Adresse, Systemadresse, KI-Ausfall, Nein
$mails[8] = $formular('max@kunde.test', 'Angebot?');
$mails[9] = $formular('moritz@kunde.test', 'Angebot bitte.');
$mails[10] = $formular('wordpress@muster.test', 'Angebot bitte.');
$mails[11] = $formular('lea@kunde.test', 'Angebot bitte.');
$mails[12] = $formular('werber@spam.test', 'Unser Angebot für Sie.');
$ki->antworten = [['einstufung' => 'unsicher'] + $ja('max@kunde.test'), $ja('erfunden@boese.test'), $ja('wordpress@muster.test'), 'kein JSON', ['einstufung' => 'nein']];
$vorher = count($gesendet);
WebAnfragen::lauf($pdo, strtotime('2027-03-01 11:05'), $ki);
$status = array_column($wa->anfragen($admin), 'status', 'uid');
pruefe(count($chancen()) === 1 && $status[8] === 'pruefen' && $status[9] === 'pruefen' && $status[10] === 'pruefen' && $status[11] === 'pruefen' && $status[12] === 'verworfen', 'Unsicheres kommt in die Liste, Nein ist verworfen');
pruefe(count($gesendet) - $vorher === 4 && $an('max@kunde.test') === 0, 'Bei unsicher nur die zuständige Person benachrichtigt');

// Übernehmen: korrigierbar, Bestätigung abwählbar, nie doppelt
$zeilen = array_column($wa->anfragen($vera), null, 'uid');
erwarteFehler(fn() => $wa->uebernehmen((int)$zeilen[8]['id'], ['nachname' => 'Mann', 'email' => 'max@kunde.test'], $otto), 'nicht gefunden', 'Fremde dürfen nicht übernehmen');
erwarteFehler(fn() => $wa->uebernehmen((int)$zeilen[8]['id'], ['nachname' => 'Mann', 'email' => 'kaputt'], $vera), 'E-Mail', 'Gültige Adresse nötig');
$wa->uebernehmen((int)$zeilen[8]['id'], ['vorname' => 'Max', 'nachname' => 'Mann', 'email' => 'max@kunde.test', 'bestaetigen' => ''], $vera, strtotime('2027-03-01 12:00'));
pruefe(count($chancen()) === 2 && $an('max@kunde.test') === 0, 'Übernommen ohne Bestätigung');
erwarteFehler(fn() => $wa->uebernehmen((int)$zeilen[8]['id'], ['nachname' => 'Mann', 'email' => 'max@kunde.test'], $vera), 'schon', 'Kein zweites Übernehmen');
$kaputt[0] = true;
$wa->uebernehmen((int)$zeilen[9]['id'], ['nachname' => 'Moritz', 'email' => 'moritz@kunde.test', 'bestaetigen' => '1'], $vera, strtotime('2027-03-01 12:00'));
$z9 = array_column($wa->anfragen($admin), null, 'uid')[9];
pruefe(count($chancen()) === 3 && $z9['bestaetigung'] === 'fehler', 'Versandfehler: Chance bleibt');
$kaputt[0] = false;
$wa->erneutSenden((int)$z9['id'], $vera, strtotime('2027-03-01 12:05'));
pruefe(count($chancen()) === 3 && $an('moritz@kunde.test') === 1 && array_column($wa->anfragen($admin), 'bestaetigung', 'uid')[9] === 'gesendet', 'Erneut senden legt nichts doppelt an');
$wa->verwerfen((int)$zeilen[11]['id'], $vera);
pruefe(array_column($wa->anfragen($admin), 'status', 'uid')[11] === 'verworfen', 'Verwerfen');

// Name in der Anrede: kein Text aus dem Formular an Dritte
pruefe(WebAnfragen::anredeName('Eva', "O'Neill-Weiß") === "Eva O'Neill-Weiß" && WebAnfragen::anredeName('Dr. Jan', 'Hof') === 'Dr. Jan Hof', 'Gewöhnliche Namen');
pruefe(WebAnfragen::anredeName('Besuchen Sie', 'evil.com') === '' && WebAnfragen::anredeName('', 'x http://a') === '' && WebAnfragen::anredeName(str_repeat('a', 61), '') === '', 'Verdächtiges wird weggelassen');

// Testen: zeigt, was erkannt würde, ohne KI und ohne Änderung
$probe = $wa->testen($id, $admin);
pruefe($probe !== [] && array_filter($probe, fn($p) => str_contains($p['betreff'], 'Angebot') && $p['absender'] === 'x@extern.test') === [] && count($chancen()) === 3, 'Testen zeigt Treffer ohne Änderung');

// Aufräumen nach 90 Tagen: Nicht Übernommenes fällt weg
$pdo->exec("UPDATE kbs_mkt_webanfragen SET erstellt_am = '2026-01-01 00:00:00' WHERE org_id = $org");
WebAnfragen::lauf($pdo, strtotime('2027-03-01 13:00'), $ki);
$rest = array_count_values(array_column($wa->anfragen($admin), 'status'));
pruefe(array_keys($rest) === ['uebernommen'], 'Nur Übernommenes bleibt nach 90 Tagen');

// Deaktivierte zuständige Person, offene Chance ohne Verantwortlichen: der erste Administrator übernimmt
$pdo->exec("UPDATE kbs_crm_chancen SET verantwortlich_id = NULL WHERE org_id = $org");
$pdo->exec("UPDATE kbs_benutzer SET aktiv = 0 WHERE id = $vera");
$mails[13] = $formular('eva@kunde.test', 'Und was kostet der Service?');
$ki->antworten = [$ja('eva@kunde.test')];
$vorherAdmin = $an('admin@wa.test');
WebAnfragen::lauf($pdo, strtotime('2027-03-05 10:00'), $ki);
pruefe(array_column($wa->anfragen($admin), 'status', 'uid')[13] === 'uebernommen' && $an('admin@wa.test') === $vorherAdmin + 1, 'Deaktivierte Person: Administrator springt ein');

// Zweite Bestätigung innerhalb von 24 Stunden wird nicht als gesendet gemeldet
$z13 = array_column($wa->anfragen($admin), null, 'uid')[13];
$pdo->exec("UPDATE kbs_mkt_webanfragen SET bestaetigung = 'fehler' WHERE id = " . (int)$z13['id']);
$pdo->prepare("INSERT INTO kbs_mkt_webanfragen (org_id, webseite_id, uid_gueltig, uid, email_hash, status, bestaetigung, bestaetigt_am, erstellt_am) VALUES (?, ?, 9, 9, ?, 'uebernommen', 'gesendet', '2027-03-05 11:00:00', '2027-03-05 11:00:00')")
    ->execute([$org, $id, Krypto::hmac('webanfrage|' . $org . '|eva@kunde.test')]);
erwarteFehler(fn() => $wa->erneutSenden((int)$z13['id'], $admin, strtotime('2027-03-05 12:00')), '24 Stunden', 'Erneut senden meldet die Sperrfrist');

// Ohne CRM wird nichts gelesen
$pdo->exec("UPDATE kbs_benutzer SET aktiv = 1 WHERE id = $vera");
$paket = $pdo->query("SELECT paket, apps_aus FROM kbs_organisationen WHERE id = $org")->fetch();
$pdo->exec("UPDATE kbs_organisationen SET paket = 'verein' WHERE id = $org");
$mails[14] = $formular('neu@kunde.test', 'Angebot bitte.');
$vorherKi = count($ki->anfragen);
WebAnfragen::lauf($pdo, strtotime('2027-03-05 13:00'), $ki);
pruefe(count($ki->anfragen) === $vorherKi && !isset(array_column($wa->anfragen($admin), 'status', 'uid')[14]), 'Ohne Marketing und CRM im Paket wird nichts geprüft');
$pdo->prepare('UPDATE kbs_organisationen SET paket = ?, apps_aus = ? WHERE id = ?')->execute([$paket['paket'], $paket['apps_aus'], $org]);

// Datensicherung: Lesestand bleibt, eine unbekannt wiederhergestellte Webseite bleibt aus
$zweite = $wa->speichern(null, ['url' => 'zweite.muster.test'] + $daten, $admin);
$wa->schalten($zweite, true, $admin);
$ds = new Datensicherung($pdo, $org);
$stand = $ds->sichern('Admin', immer: true);
$pdo->exec("UPDATE kbs_mkt_webseiten SET letzte_uid = 4711 WHERE id = $id");
$wa->loeschen($zweite, $admin);
$ds->zurueckspielen($stand['datei'], 'Admin', $admin);
pruefe((int)$wa->webseite($id)['letzte_uid'] === 4711, 'Zurückspielen behält den Lesestand');
pruefe($wa->webseite($zweite) !== null && (int)$wa->webseite($zweite)['aktiv'] === 0, 'Wiederhergestellte Webseite bleibt ausgeschaltet');
Datensicherung::fortsetzen($org);
$wa->loeschen($zweite, $admin);

// Gelöschte Chance: kein toter Verweis
$mitChance = array_values(array_filter($wa->anfragen($admin), fn($z) => $z['chance_id'] !== null))[0];
(new Crm($pdo, $org))->loeschen((int)$mitChance['chance_id']);
pruefe(array_column($wa->anfragen($admin), 'chance_id', 'id')[$mitChance['id']] === null, 'Verweis auf gelöschte Chance wird geleert');
$zahl = count($chancen());

$wa->loeschen($id, $admin);
pruefe($wa->webseiten($admin) === [] && count($chancen()) === $zahl, 'Löschen der Webseite lässt CRM unberührt');
Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$versandFunktion = null;
Postfachzugriff::$smtpPruefung = null;
