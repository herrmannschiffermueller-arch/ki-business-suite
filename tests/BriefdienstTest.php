<?php
// Briefdienste LetterXpress und Pingen mit nachgestellten Antworten
$pdo = Db::get();
[$o, $adminId] = testOrg($pdo, 'briefdienst');
$org = (new Organisationen($pdo))->nachId($o);
$anna = (new Benutzer($pdo, $o))->einladen(['name' => 'Anna Dienst', 'email' => 'anna@briefdienst.test', 'benutzername' => 'anna-dienst'], 'mitglied', $org, 'u', fn() => null);

$dienstAufrufe = [];
$dienstAntworten = [];
Konnektor::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$dienstAufrufe, &$dienstAntworten): array {
    $dienstAufrufe[] = [$methode, $url, $kopf, $body];
    $a = array_shift($dienstAntworten) ?? throw new RuntimeException('Unerwarteter Aufruf ' . $methode . ' ' . $url);
    if ($a instanceof Throwable) {
        throw $a;
    }
    return [$a[0], 'application/json', is_string($a[1]) ? $a[1] : json_encode($a[1])];
};
$lxPreis = [200, ['data' => ['price' => 0.93]]];
$lxAuftrag = [200, ['data' => ['id' => 4711, 'status' => 'queue']]];

erwarteFehler(fn() => Briefdienste::speichern($pdo, $o, $anna, 'letterxpress', ['benutzer' => 'x', 'schluessel' => 'y']), 'Administrator', 'Nur Administratoren richten Dienste ein');
erwarteFehler(fn() => Briefdienste::speichern($pdo, $o, $adminId, 'letterxpress', ['benutzer' => 'x']), 'API-Key', 'API-Key ist Pflicht');
Briefdienste::speichern($pdo, $o, $adminId, 'letterxpress', ['benutzer' => 'firma', 'schluessel' => 'GEHEIM-123']);
Briefdienste::speichern($pdo, $o, $adminId, 'letterxpress', ['benutzer' => 'firma2', 'schluessel' => '']);
pruefe(Briefdienste::zugang($pdo, $o, 'letterxpress')['schluessel'] === 'GEHEIM-123', 'Leerer Schlüssel behält den alten');
pruefe(!str_contains((string)$pdo->query("SELECT daten FROM kbs_konnektor_apps WHERE org_id = $o")->fetchColumn(), 'GEHEIM'), 'Schlüssel liegt nur verschlüsselt in der Datenbank');
pruefe(Briefdienste::eingerichtet($pdo, $o) === ['letterxpress' => 'LetterXpress'], 'Eingerichtete Dienste');

$briefe = new Briefe($pdo, $o, $adminId, true);
$eingabe = ['empfaenger' => "Muster AG\nWeg 1\n90402 Nürnberg", 'betreff' => 'Angebot', 'anrede' => 'Guten Tag,', 'text' => 'Inhalt.', 'datum' => '2026-12-23'];
$id = $briefe->speichern(null, $eingabe);
$online = new BriefOnline($pdo, $o, $adminId, true);
$wahl = ['versand' => 'national'];

$annaBrief = (new Briefe($pdo, $o, $anna, false))->speichern(null, $eingabe);
$annaOnline = new BriefOnline($pdo, $o, $anna, false);
erwarteFehler(fn() => $annaOnline->vorbereiten($annaBrief, $org, 'letterxpress', $wahl), 'Freigabe', 'Mitglied ohne Freigabe darf nicht senden');
erwarteFehler(fn() => $online->vorbereiten($briefe->speichern(null, ['empfaenger' => 'Nur Name'] + $eingabe), $org, 'letterxpress', $wahl), 'drei Zeilen', 'Unvollständige Anschrift');
erwarteFehler(fn() => $online->vorbereiten($id, $org, 'letterxpress', ['versand' => 'x']), 'Versandart', 'Unbekannte Versandart');
erwarteFehler(fn() => $online->vorbereiten($id, $org, 'pingen', ['versand' => 'fast']), 'nicht eingerichtet', 'Nicht eingerichteter Dienst');

$dienstAntworten = [$lxPreis];
$v = $online->vorbereiten($id, $org, 'letterxpress', ['versand' => 'r1', 'farbe' => '1']);
$anfrage = json_decode($dienstAufrufe[0][3], true);
pruefe($dienstAufrufe[0][0] === 'GET' && $dienstAufrufe[0][1] === 'https://api.letterxpress.de/v3/price' && $anfrage['auth'] === ['username' => 'firma2', 'apikey' => 'GEHEIM-123', 'mode' => 'live'], 'Preisabfrage mit Anmeldung im Body');
pruefe($anfrage['letter']['specification'] === ['pages' => 1, 'color' => '4', 'mode' => 'simplex', 'shipping' => 'national'] && $anfrage['letter']['registered'] === 'r1', 'Optionen im Preisauftrag');
pruefe($v['status'] === 'vorbereitet' && (float)$v['preis'] === 0.93 && (int)$v['seiten'] === 1 && str_contains($online->pdf((int)$v['id']), '/FontFile2'), 'Vorbereitet: Preis, Seiten, Versandfassung');
pruefe($briefe->finden($id)['status'] === 'entwurf' && $briefe->versandPdf($id) === null, 'Vorbereitet gilt nicht als versendet');

$dienstAntworten = [$lxAuftrag];
$dienstAufrufe = [];
$v2 = $online->senden((int)$v['id']);
$anfrage = json_decode($dienstAufrufe[0][3], true);
pruefe($dienstAufrufe[0][0] === 'POST' && $anfrage['letter']['base64_file_checksum'] === md5($anfrage['letter']['base64_file']) && base64_decode($anfrage['letter']['base64_file']) === $online->pdf((int)$v['id']), 'Gesendet wird genau die gezeigte Datei, Prüfsumme über Base64');
pruefe($v2['status'] === 'uebergeben' && $v2['extern_id'] === '4711' && $briefe->finden($id)['status'] === 'versendet', 'Übergeben: Brief gilt als versendet');
erwarteFehler(fn() => $online->senden((int)$v['id']), 'schon ausgelöst', 'Zweites Absenden bestellt nichts');
pruefe(count($dienstAufrufe) === 1, 'Dabei kein weiterer Aufruf');
erwarteFehler(fn() => $briefe->loeschen($id), 'versendet', 'Übergebener Brief lässt sich nicht löschen');

$dienstAntworten = [[200, ['data' => ['id' => 4711, 'status' => 'done', 'items' => [['tracking_code' => 'RC1DE']]]]]];
$s = $online->aktualisieren((int)$v['id']);
pruefe($s['status'] === 'versendet' && $s['sendung'] === 'RC1DE' && $s['extern_status'] === 'verarbeitet', 'Status mit Sendungsnummer');

$id2 = $briefe->speichern(null, $eingabe);
$dienstAntworten = [$lxPreis];
$w = $online->vorbereiten($id2, $org, 'letterxpress', $wahl);
$dienstAntworten = [new RuntimeException('Der Dienst hat nicht rechtzeitig geantwortet.')];
erwarteFehler(fn() => $online->senden((int)$w['id']), 'Unklar', 'Zeitüberschreitung: unklar statt Fehler');
pruefe($online->auftraege($id2)[0]['status'] === 'unklar', 'Auftrag bleibt unklar');
erwarteFehler(fn() => $online->vorbereiten($id2, $org, 'letterxpress', $wahl), 'unklar', 'Solange unklar, kein neuer Versand');
erwarteFehler(fn() => $briefe->loeschen($id2), 'versendet', 'Unklarer Brief lässt sich nicht löschen');
$dienstAntworten = [[200, ['data' => ['printjobs' => [['id' => 99, 'notice' => $w['schluessel']]]]]], [200, ['data' => ['status' => 'queue']]]];
pruefe($online->aktualisieren((int)$w['id'])['status'] === 'uebergeben', 'Unklarer Auftrag wird über das Kennzeichen wiedergefunden');
$dienstAntworten = [[200, ['message' => 'Print job deleted successfully']]];
$online->stornieren((int)$w['id']);
pruefe($online->auftraege($id2)[0]['status'] === 'storniert' && $briefe->finden($id2)['status'] === 'entwurf', 'Storniert: wieder Entwurf');
$briefe->loeschen($id2);
pruefe($briefe->finden($id2) === null, 'Stornierter Entwurf lässt sich löschen');

$id3 = $briefe->speichern(null, $eingabe);
$dienstAntworten = [$lxPreis];
$f = $online->vorbereiten($id3, $org, 'letterxpress', $wahl);
$dienstAntworten = [[400, ['message' => 'Bad Request']]];
erwarteFehler(fn() => $online->senden((int)$f['id']), 'abgelehnt', 'Ablehnung des Dienstes');
pruefe($online->auftraege($id3)[0]['status'] === 'fehler' && $briefe->finden($id3)['status'] === 'entwurf', 'Abgelehnt: nichts versendet');

Briefdienste::speichern($pdo, $o, $adminId, 'letterxpress', ['benutzer' => 'firma2', 'test' => '1']);
$dienstAntworten = [$lxPreis, $lxAuftrag];
$dienstAufrufe = [];
$t = $online->vorbereiten($id3, $org, 'letterxpress', $wahl);
$online->senden((int)$t['id']);
pruefe(json_decode($dienstAufrufe[1][3], true)['auth']['mode'] === 'test' && $briefe->finden($id3)['status'] === 'entwurf' && $briefe->versandPdf($id3) === null, 'Testmodus zählt nicht als versendet');

$id4 = $briefe->speichern(null, $eingabe);
$dienstAntworten = [$lxPreis];
$g = $online->vorbereiten($id4, $org, 'letterxpress', $wahl);
$pdo->exec("UPDATE kbs_briefe SET geaendert_am = NOW() + INTERVAL 1 MINUTE WHERE id = $id4");
erwarteFehler(fn() => $online->senden((int)$g['id']), 'geändert', 'Nach Änderung des Briefs wird die alte Fassung nicht gesendet');
$pdo->exec("UPDATE kbs_briefe SET geaendert_am = NOW() - INTERVAL 3 HOUR WHERE id = $id4");
$pdo->exec("UPDATE kbs_brief_versand SET erstellt_am = NOW() - INTERVAL 2 HOUR WHERE id = " . (int)$g['id']);
erwarteFehler(fn() => $online->senden((int)$g['id']), 'abgelaufen', 'Eine alte Preisanzeige verfällt');
(new Benutzer($pdo, $o))->briefOnlineSetzen($anna, true);
pruefe(BriefOnline::darf($pdo, $o, $anna), 'Freigegebenes Mitglied darf senden');

// Pingen
$orgUuid = '11111111-2222-3333-4444-555555555555';
$briefUuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
Briefdienste::speichern($pdo, $o, $adminId, 'pingen', ['client_id' => 'cid', 'schluessel' => 'PINGEN-GEHEIM', 'test' => '1']);
$token = [200, ['access_token' => 'TOKEN']];
$orgListe = [200, ['data' => [['id' => $orgUuid]]]];
$dienstAntworten = [$token, $orgListe, [200, ['data' => ['attributes' => ['currency' => 'EUR', 'price' => 1.1]]]]];
$dienstAufrufe = [];
$p = $online->vorbereiten($id3, $org, 'pingen', ['versand' => 'cheap', 'duplex' => '1']);
pruefe($dienstAufrufe[0][1] === 'https://identity-staging.pingen.com/auth/access-tokens' && str_starts_with($dienstAufrufe[1][1], 'https://api-staging.pingen.com/organisations'), 'Testmodus nutzt die Staging-Umgebung');
$preis = json_decode($dienstAufrufe[2][3], true)['data']['attributes'];
pruefe($preis['delivery_product'] === 'cheap' && $preis['print_mode'] === 'duplex' && $preis['print_spectrum'] === 'grayscale' && $preis['paper_types'] === ['normal'] && (float)$p['preis'] === 1.1, 'Preisrechner ohne Hochladen des Briefs');

$dienstAntworten = [$token, $orgListe, [200, ['data' => ['attributes' => ['url' => 'https://speicher.example/x', 'url_signature' => 'sig']]]], [200, ''],
    [201, ['data' => ['id' => $briefUuid, 'attributes' => ['status' => 'validating']]]]];
$dienstAufrufe = [];
$p2 = $online->senden((int)$p['id']);
pruefe($dienstAufrufe[3][0] === 'PUT' && !preg_grep('/^Authorization/', $dienstAufrufe[3][2]), 'Hochladen ohne Zugriffstoken');
$neu = json_decode($dienstAufrufe[4][3], true)['data']['attributes'];
pruefe($neu['auto_send'] === true && $neu['address_position'] === 'left' && in_array('Idempotency-Key: ' . $p['schluessel'], $dienstAufrufe[4][2], true), 'Brief mit Idempotency-Key angelegt');
pruefe($p2['status'] === 'uebergeben' && $p2['extern_id'] === $briefUuid, 'Pingen: übergeben');
$dienstAntworten = [$token, $orgListe, [200, ['data' => ['attributes' => ['status' => 'sent', 'tracking_number' => '98.1']]]]];
pruefe($online->aktualisieren((int)$p['id'])['status'] === 'versendet', 'Pingen: Status versendet');

$id5 = $briefe->speichern(null, $eingabe);
$dienstAntworten = [$token, $orgListe, [200, ['data' => ['attributes' => ['currency' => 'EUR', 'price' => 1.1]]]]];
$q = $online->vorbereiten($id5, $org, 'pingen', ['versand' => 'cheap']);
$dienstAntworten = [$token, $orgListe, [200, ['data' => ['attributes' => ['url' => 'https://speicher.example/x', 'url_signature' => 'sig']]]], [200, ''], new RuntimeException('Zeitüberschreitung')];
erwarteFehler(fn() => $online->senden((int)$q['id']), 'Unklar', 'Pingen: Zeitüberschreitung ist unklar');
erwarteFehler(fn() => $online->aktualisieren((int)$q['id']), 'im Pingen-Konto', 'Pingen: unklar lässt sich nicht automatisch prüfen');
$online->nichtAngekommen((int)$q['id']);
$dienstAntworten = [$token, $orgListe, [200, ['data' => ['attributes' => ['currency' => 'EUR', 'price' => 1.1]]]]];
$q = $online->vorbereiten($id5, $org, 'pingen', ['versand' => 'cheap']);
$dienstAntworten = [$token, $orgListe, [200, ['data' => ['attributes' => ['url' => 'https://speicher.example/x', 'url_signature' => 'sig']]]], [200, ''],
    [200, ['data' => ['id' => $briefUuid, 'attributes' => ['status' => 'validating']]]]];
pruefe($online->senden((int)$q['id'])['status'] === 'uebergeben', 'Jede Erfolgsantwort mit Kennung gilt');
$dienstAntworten = [$token, $orgListe, [202, []]];
pruefe($online->stornieren((int)$q['id']) === false && $online->auftraege($id5)[0]['status'] === 'uebergeben'
    && $online->auftraege($id5)[0]['extern_status'] === 'Storno angefragt', 'Pingen: Storno ist zunächst nur angefragt');
$dienstAntworten = [$token, $orgListe, [200, ['data' => ['attributes' => ['status' => 'cancelled']]]]];
pruefe($online->aktualisieren((int)$q['id'])['status'] === 'storniert', 'Pingen: Status bestätigt den Storno');

Briefdienste::speichern($pdo, $o, $adminId, 'letterxpress', ['benutzer' => 'firma2']);
$lx = Briefdienste::fuer($pdo, $o, 'letterxpress');
$dienstAntworten = [[200, ['data' => ['printjobs' => [], 'pagination' => ['last_page' => 2]]]], [200, ['data' => ['printjobs' => [['id' => 7, 'notice' => 'abc']]]]]];
$dienstAufrufe = [];
pruefe($lx->finden('abc') === '7' && str_ends_with($dienstAufrufe[1][1], '/printjobs?page=2'), 'LetterXpress: Suche blättert durch alle Seiten');

$dienstAntworten = [[401, []]];
erwarteFehler(fn() => Briefdienste::fuer($pdo, $o, 'pingen')->pruefen(), 'abgelehnt', 'Falsche Pingen-Zugangsdaten');
$dienstAntworten = [[200, ['data' => ['balance' => 12.5, 'currency' => 'EUR']]]];
pruefe(str_contains(Briefdienste::fuer($pdo, $o, 'letterxpress')->pruefen(), '12,50'), 'Verbindung prüfen zeigt das Guthaben');
Briefdienste::entfernen($pdo, $o, $adminId, 'pingen');
pruefe(!isset(Briefdienste::eingerichtet($pdo, $o)['pingen']), 'Zugang entfernt');
Konnektor::$http = null;
