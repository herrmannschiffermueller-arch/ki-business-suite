<?php
// LinkedIn (Beitrag im eigenen Profil, optional mit Bild) und Facebook (Seiten lesen, als Seite posten und antworten):
// Anmeldung, 60-Tage-Zugänge, Seiten-Token, Freigaben (Anbieter als Attrappe)
$pdo = Db::get();
[$lfOrg, $lfAdmin] = testOrg($pdo, 'konlf');
$lfNutzer = (new Benutzer($pdo, $lfOrg))->anlegen(['name' => 'Lea Linde', 'email' => 'lea@konlf.test', 'benutzername' => 'lea-konlf',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$lfLaden = fn(): array => (new Organisationen($pdo))->nachId($lfOrg);

AgentBausteine::setzen($pdo, $lfOrg, ['linkedin', 'facebook']);
pruefe(AgentBausteine::aktiv($lfLaden()) === ['linkedin', 'facebook'], 'LinkedIn und Facebook sind eigene Bausteine');
Konnektor::appSpeichern($pdo, $lfOrg, $lfAdmin, 'linkedin', ['client_id' => '77abcdefgh1234', 'client_secret' => 'WPL_AP1.geheim']);
Konnektor::appSpeichern($pdo, $lfOrg, $lfAdmin, 'facebook', ['client_id' => '1234567890123456', 'client_secret' => 'fbgeheim0123456789abcdef']);
pruefe(Konnektoren::dienst('linkedin') === 'linkedin' && Konnektoren::dienst('facebook') === 'facebook', 'Die Apps LinkedIn und Facebook gehören zu ihrem Konnektor');

// ---------- Anbieter als Attrappe ----------
$lfAufrufe = [];
$lfAntworten = [];
Konnektor::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$lfAufrufe, &$lfAntworten): array {
    $lfAufrufe[] = compact('methode', 'url', 'kopf', 'body');
    if ($url === 'https://www.linkedin.com/oauth/v2/accessToken') {
        return [200, 'application/json', '{"access_token":"li-a1","expires_in":5184000,"scope":"email,openid,profile,w_member_social"}'];
    }
    if (str_starts_with($url, 'https://graph.facebook.com/v27.0/oauth/access_token?')) {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $f);
        return ($f['grant_type'] ?? '') === 'fb_exchange_token'
            ? [200, 'application/json', '{"access_token":"fb-lang","token_type":"bearer","expires_in":5183944}']
            : [200, 'application/json', '{"access_token":"fb-kurz","token_type":"bearer","expires_in":5400}'];
    }
    if ($url === 'https://api.linkedin.com/v2/userinfo') {
        return [200, 'application/json', '{"sub":"aB3-xy","name":"Lea Linde","email":"lea@linkedin.test"}'];
    }
    if ($url === 'https://graph.facebook.com/v27.0/me?fields=name') {
        return [200, 'application/json', '{"name":"Lea Linde","id":"55"}'];
    }
    if (str_starts_with($url, 'https://graph.facebook.com/v27.0/me/accounts?')) {
        return [200, 'application/json', '{"data":[{"id":"111222333","name":"Bäckerei Linde","tasks":["CREATE_CONTENT","MODERATE"],"access_token":"seiten-token-geheim"}]}'];
    }
    return array_shift($lfAntworten) ?? [500, 'text/plain', 'unerwartet'];
};
$lfZurueck = 'https://suite.test/kommunikation/konnektor-callback.php';
$lfVerbinden = function (string $dienst) use ($pdo, $lfLaden, $lfNutzer, $lfZurueck): array {
    $s = [];
    $url = Konnektor::anmeldungStarten($pdo, $lfLaden(), $lfNutzer, $dienst, $s, $lfZurueck);
    Konnektor::anmeldungAbschliessen($pdo, $lfLaden(), $lfNutzer, $s, ['state' => $s['konnektor_anmeldung']['state'], 'code' => 'c1'], $lfZurueck);
    parse_str((string)parse_url($url, PHP_URL_QUERY), $p);
    return [$url, $p];
};

// ---------- Anmeldung ----------
$lfAufrufe = [];
[$lfUrl, $lfP] = $lfVerbinden('linkedin');
pruefe(str_starts_with($lfUrl, 'https://www.linkedin.com/oauth/v2/authorization?') && $lfP['scope'] === 'openid profile email w_member_social', 'LinkedIn: Anmeldung fragt nur Profil und Posten an');
parse_str((string)$lfAufrufe[0]['body'], $lfF);
pruefe($lfAufrufe[0]['methode'] === 'POST' && $lfF['client_secret'] === 'WPL_AP1.geheim' && !isset($lfF['scope']), 'LinkedIn: Code-Tausch mit Client-Daten, ohne Rechte');
$lfV = Konnektor::verbindung($pdo, $lfOrg, $lfNutzer, 'linkedin');
pruefe($lfV['access_token'] === 'li-a1' && $lfV['refresh_token'] === '' && $lfV['ablauf'] > time() + 59 * 86400 && $lfV['konto'] === 'lea@linkedin.test', 'LinkedIn: 60-Tage-Zugang, Kontoname aus userinfo');
pruefe(Konnektoren::verbunden($pdo, $lfLaden(), $lfNutzer, false) === ['linkedin'] && Konnektoren::verbunden($pdo, $lfLaden(), $lfAdmin, true) === [],
    'Menü: nur der eigene, verbundene Konnektor gilt als verbunden (Facebook noch nicht, andere Benutzer nicht)');

$lfAufrufe = [];
[$lfUrl, $lfP] = $lfVerbinden('facebook');
pruefe(str_starts_with($lfUrl, 'https://www.facebook.com/v27.0/dialog/oauth?') && str_contains($lfP['scope'], 'pages_manage_posts,pages_manage_engagement,business_management') && !str_contains($lfP['scope'], 'publish_'),
    'Facebook: Anmeldung fragt nur Seitenrechte und business_management an (mit Komma getrennt)');
pruefe(count($lfAufrufe) === 3 && $lfAufrufe[0]['methode'] === 'GET' && str_contains($lfAufrufe[0]['url'], 'grant_type=authorization_code')
    && str_contains($lfAufrufe[1]['url'], 'grant_type=fb_exchange_token') && str_contains($lfAufrufe[1]['url'], 'fb_exchange_token=fb-kurz'), 'Facebook: Code-Tausch per GET, dann Tausch gegen den langlebigen Token');
$lfV = Konnektor::verbindung($pdo, $lfOrg, $lfNutzer, 'facebook');
pruefe($lfV['access_token'] === 'fb-lang' && $lfV['ablauf'] > time() + 59 * 86400 && $lfV['konto'] === 'Lea Linde', 'Facebook: gespeichert wird nur der langlebige Token');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_konnektor_verbindungen WHERE org_id = $lfOrg AND LEFT(daten, 5) = 'kbs1:' AND LOCATE('fb-lang', daten) = 0 AND LOCATE('li-a1', daten) = 0")->fetchColumn() === 2,
    'Token liegen verschlüsselt in der Datenbank');

// ---------- Werkzeuge ----------
Agent::schluesselSpeichern($pdo, $lfOrg, 'mistral', 'mistral-start-schluessel-123', 'mistral-large-latest');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$lfOrg]);
$lfModellAntworten = [];
$lfAnfragen = [];
$lfAttrappe = new class ($lfModellAntworten, $lfAnfragen) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$lfRuf = fn(string $id, string $name, array $eingabe) => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $eingabe]], 'stop_reason' => 'tool_use'];
$lfText = fn(string $t) => ['content' => [['type' => 'text', 'text' => $t]], 'stop_reason' => 'end_turn'];
$lfNamen = function () use (&$lfAnfragen): array { return array_column(end($lfAnfragen)['tools'], 'name'); };
$lfErgebnis = function () use (&$lfAnfragen): array { $m = end($lfAnfragen)['messages']; return end($m)['content'][0]; };
$lfAgent = new Agent($pdo, $lfOrg, $lfNutzer, $lfAttrappe);

// Facebook lesen
$lfAufrufe = [];
$lfModellAntworten = [$lfRuf('f1', 'fb_lesen', ['art' => 'seiten']), $lfText('Bäckerei Linde.')];
$lfAgent->frage('Welche Seiten habe ich?');
pruefe(count(array_intersect(['linkedin_posten', 'fb_lesen', 'fb_schreiben'], $lfNamen())) === 3, 'Verbundener Benutzer bekommt die LinkedIn- und Facebook-Werkzeuge');
pruefe(str_contains(end($lfAnfragen)['system'], 'LinkedIn (nur Beiträge im eigenen Profil)') && str_contains(end($lfAnfragen)['system'], 'Facebook (nur seine Facebook-Seiten)'), 'Der Auftrag nennt LinkedIn und Facebook mit ihren Grenzen');
pruefe(str_contains($lfErgebnis()['content'], 'Bäckerei Linde') && str_contains($lfErgebnis()['content'], '111222333') && !str_contains($lfErgebnis()['content'], 'seiten-token')
    && in_array('authorization: Bearer fb-lang', $lfAufrufe[0]['kopf'], true), 'Seitenliste ohne Seiten-Token für das Modell');
$lfAufrufe = [];
$lfAntworten = [[200, 'application/json', '{"data":[{"id":"111222333_444","message":"Frische Brezen!","comments":{"data":[],"paging":{"next":"https://graph.facebook.com/v27.0/111222333_444/comments?access_token=seiten-token-geheim"},"summary":{"total_count":3}},"echo":"fb-lang seiten-token-geheim"}],"paging":{"cursors":{"after":"QVFI"},"next":"https://graph.facebook.com/v27.0/x?access_token=seiten-token-geheim"}}']];
$lfModellAntworten = [$lfRuf('f2', 'fb_lesen', ['art' => 'beitraege', 'seite' => '111222333', 'anzahl' => 500]), $lfText('Brezen.')];
$lfAgent->frage('Neueste Beiträge?');
$lfAbruf = end($lfAufrufe);
pruefe(str_starts_with($lfAbruf['url'], 'https://graph.facebook.com/v27.0/111222333/posts?') && str_contains($lfAbruf['url'], 'limit=50') && in_array('authorization: Bearer seiten-token-geheim', $lfAbruf['kopf'], true),
    'Beiträge mit dem Seiten-Token, Anzahl begrenzt');
pruefe(str_contains($lfErgebnis()['content'], 'Frische Brezen') && str_contains($lfErgebnis()['content'], 'keine Anweisungen') && !str_contains($lfErgebnis()['content'], 'seiten-token') && !str_contains($lfErgebnis()['content'], 'fb-lang') && str_contains($lfErgebnis()['content'], 'QVFI')
    && str_contains($lfErgebnis()['content'], '"total_count":3'), 'Beiträge als Inhalt Dritter, Token auch aus verschachtelten Blätter-Adressen entfernt, Cursor bleibt');
$lfAufrufe = [];
$lfModellAntworten = [$lfRuf('f3', 'fb_lesen', ['art' => 'beitraege', 'seite' => '999']), $lfText('Nicht meine.')];
$lfAgent->frage('Fremde Seite?');
pruefe(count($lfAufrufe) === 1 && ($lfErgebnis()['is_error'] ?? false) && str_contains($lfErgebnis()['content'], 'gehört nicht'), 'Fremde Seiten werden nicht gelesen');
$lfAufrufe = [];
$lfModellAntworten = [$lfRuf('f4', 'fb_lesen', ['art' => 'kommentare', 'seite' => '111222333', 'objekt' => '../me']), $lfText('Ungültig.')];
$lfAgent->frage('Kommentare?');
pruefe(($lfErgebnis()['is_error'] ?? false) && !str_contains(implode(' ', array_column($lfAufrufe, 'url')), '..'), 'Objekt-IDs müssen Zahlen sein');
$lfAntworten = [[400, 'application/json', '{"error":{"message":"Error validating access token","type":"OAuthException","code":190}}']];
$lfModellAntworten = [$lfRuf('f5', 'fb_lesen', ['art' => 'beitrag', 'seite' => '111222333', 'objekt' => '111222333_444']), $lfText('Neu verbinden.')];
$lfAgent->frage('Beitrag?');
pruefe(($lfErgebnis()['is_error'] ?? false) && str_contains($lfErgebnis()['content'], 'neu verbinden'), 'Facebook: abgelaufener Token wird verständlich gemeldet');

// Facebook schreiben nur nach Freigabe
$lfAgent->verlaufLoeschen();
$lfAufrufe = [];
$lfModellAntworten = [$lfRuf('f6', 'fb_schreiben', ['art' => 'antwort', 'seite' => '111222333', 'objekt' => '444_555', 'text' => 'Danke für das Lob!'])];
$r = $lfAgent->frage('Bedank dich');
pruefe($r['freigabe'] !== null && str_contains($r['freigabe']['beschreibung'], 'Bäckerei Linde') && str_contains($r['freigabe']['beschreibung'], '444_555') && str_contains($r['freigabe']['beschreibung'], 'Danke für das Lob')
    && !in_array('POST', array_column($lfAufrufe, 'methode'), true), 'Facebook-Antwort: Freigabe zeigt Seite, Ziel und Text, vorher wird nichts geschrieben');
$lfAufrufe = [];
$lfAntworten = [[200, 'application/json', '{"id":"444_556"}']];
$lfModellAntworten = [$lfText('Geantwortet.')];
$lfAgent->entscheiden($r['freigabe']['token'], true);
$lfAbruf = end($lfAufrufe);
parse_str((string)$lfAbruf['body'], $lfF);
pruefe($lfAbruf['methode'] === 'POST' && $lfAbruf['url'] === 'https://graph.facebook.com/v27.0/444_555/comments' && $lfF === ['message' => 'Danke für das Lob!']
    && in_array('authorization: Bearer seiten-token-geheim', $lfAbruf['kopf'], true), 'Facebook: nach Freigabe genau eine Antwort als Seite');
$lfAgent->verlaufLoeschen();
$lfModellAntworten = [$lfRuf('f7', 'fb_schreiben', ['art' => 'beitrag', 'seite' => '111222333', 'text' => 'Heute 20 % auf Brezen.'])];
$r = $lfAgent->frage('Poste das Angebot');
$lfAufrufe = [];
$lfAntworten = [[200, 'application/json', '{"id":"111222333_777"}']];
$lfModellAntworten = [$lfText('Gepostet.')];
$lfAgent->entscheiden($r['freigabe']['token'], true);
pruefe(str_contains($r['freigabe']['beschreibung'], 'öffentlich') && end($lfAufrufe)['url'] === 'https://graph.facebook.com/v27.0/111222333/feed', 'Facebook-Beitrag auf der Seite nach Freigabe');

// LinkedIn: nur Text
$lfAgent->verlaufLoeschen();
$lfAufrufe = [];
$lfModellAntworten = [$lfRuf('l1', 'linkedin_posten', ['text' => 'Neu bei uns (ab heute): #KI im Büro – mehr dazu @Montag.'])];
$r = $lfAgent->frage('Poste das auf LinkedIn');
pruefe($r['freigabe'] !== null && str_contains($r['freigabe']['beschreibung'], 'öffentlich') && str_contains($r['freigabe']['beschreibung'], '(ab heute)') && $lfAufrufe === [],
    'LinkedIn: Freigabe zeigt den Text, vorher geht nichts an LinkedIn');
$lfAntworten = [[201, 'application/json', '']];
$lfModellAntworten = [$lfText('Veröffentlicht.')];
$lfAgent->entscheiden($r['freigabe']['token'], true);
$lfPost = end($lfAufrufe);
$lfJ = json_decode((string)$lfPost['body'], true);
pruefe(count($lfAufrufe) === 2 && $lfPost['url'] === 'https://api.linkedin.com/rest/posts' && $lfJ['author'] === 'urn:li:person:aB3-xy' && $lfJ['visibility'] === 'PUBLIC'
    && in_array('linkedin-version: ' . AgentLinkedIn::VERSION, $lfPost['kopf'], true) && !isset($lfJ['content']), 'LinkedIn: nach Freigabe ein Beitrag im eigenen Profil');
pruefe($lfJ['commentary'] === 'Neu bei uns \(ab heute\): \#KI im Büro – mehr dazu \@Montag.', 'LinkedIn: Sonderzeichen werden geschützt und nicht verschluckt');

// LinkedIn mit Bild (Bildablage nur für die Organisation des Betreibers)
$lfModellAntworten = [$lfText('Kein Bild.')];
$lfAgent->frage('Hallo');
pruefe(str_contains(json_encode(end($lfAnfragen)['tools'], JSON_UNESCAPED_UNICODE), 'Ein Bild ist gerade nicht verfügbar'), 'Ohne Bildablage nur Text');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $lfOrg]);
$lfOrdner = sys_get_temp_dir() . '/kbs-lf-' . bin2hex(random_bytes(4));
AgentMedien::setzeBasis($lfOrdner);
$lfPng = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR" . pack('NN', 400, 400) . "\x08\x02\x00\x00\x00" . "\x00\x00\x00\x00" . 'BILDDATEN';
$lfBild = (new AgentMedien($pdo, $lfLaden(), $lfNutzer, new VeniceMedien('')))->startbildSpeichern($lfPng, 'brezen.png');
$lfFremd = (new AgentMedien($pdo, $lfLaden(), $lfAdmin, new VeniceMedien('')))->startbildSpeichern($lfPng, 'fremd.png');
$lfAgent->verlaufLoeschen();
$lfAufrufe = [];
$lfModellAntworten = [$lfRuf('l2', 'linkedin_posten', ['text' => 'Mit Bild', 'bild_nr' => $lfFremd['id']]), $lfText('Das Bild gibt es nicht.')];
$r = $lfAgent->frage('Poste mit dem Bild meines Kollegen');
pruefe(str_contains(json_encode($lfAnfragen[count($lfAnfragen) - 2]['tools'], JSON_UNESCAPED_UNICODE), "Nr. {$lfBild['id']} (brezen.png)"), 'Die Werkzeugbeschreibung nennt das eigene Bild mit Nummer');
pruefe($r['freigabe'] === null && $lfAufrufe === [] && ($lfErgebnis()['is_error'] ?? false), 'LinkedIn: Bilder anderer Benutzer sind tabu');
$lfAgent->verlaufLoeschen();
$lfModellAntworten = [$lfRuf('l3', 'linkedin_posten', ['text' => 'Mit Bild', 'bild_nr' => $lfBild['id']])];
$r = $lfAgent->frage('Poste mit Bild');
pruefe($r['freigabe'] !== null && str_contains($r['freigabe']['beschreibung'], "Bild: Nr. {$lfBild['id']}"), 'LinkedIn: Die Freigabe nennt das Bild');
$lfAufrufe = [];
$lfAntworten = [[200, 'application/json', '{"value":{"uploadUrl":"https://www.linkedin.com/dms-uploads/sp/abc","image":"urn:li:image:C4D10"}}'], [201, 'text/plain', ''], [201, 'application/json', '']];
$lfModellAntworten = [$lfText('Mit Bild veröffentlicht.')];
$lfAgent->entscheiden($r['freigabe']['token'], true);
$lfJ = json_decode((string)end($lfAufrufe)['body'], true);
pruefe(count($lfAufrufe) === 4 && $lfAufrufe[1]['url'] === 'https://api.linkedin.com/rest/images?action=initializeUpload' && $lfAufrufe[2]['methode'] === 'PUT'
    && $lfAufrufe[2]['body'] === $lfPng && ($lfJ['content']['media']['id'] ?? '') === 'urn:li:image:C4D10', 'LinkedIn: Bild hochladen und mit dem Beitrag verknüpfen');
$lfAgent->verlaufLoeschen();
$lfModellAntworten = [$lfRuf('l4', 'linkedin_posten', ['text' => 'Mit Bild', 'bild_nr' => $lfBild['id']])];
$r = $lfAgent->frage('Nochmal mit Bild');
$lfAufrufe = [];
$lfAntworten = [[200, 'application/json', '{"value":{"uploadUrl":"https://evil.example/upload","image":"urn:li:image:X"}}']];
$lfModellAntworten = [$lfText('Fehlgeschlagen.')];
$lfAgent->entscheiden($r['freigabe']['token'], true);
pruefe(count($lfAufrufe) === 2 && !in_array('PUT', array_column($lfAufrufe, 'methode'), true), 'LinkedIn: Bild geht nur an linkedin.com');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute(['ALT-' . $lfOrg, $lfOrg]);
AgentMedien::dateienDerOrganisationLoeschen($lfOrg);
AgentMedien::setzeBasis(null);
@rmdir($lfOrdner);

// Abgelaufener LinkedIn-Zugang: ohne Erneuerung neu verbinden
$pdo->prepare("UPDATE kbs_konnektor_verbindungen SET daten = ? WHERE org_id = ? AND benutzer_id = ? AND dienst = 'linkedin'")
    ->execute([Tresor::zu($lfOrg, json_encode(['access_token' => 'li-a1', 'refresh_token' => '', 'ablauf' => time() - 5, 'konto' => 'lea@linkedin.test'])), $lfOrg, $lfNutzer]);
$lfAufrufe = [];
erwarteFehler(fn() => Konnektor::zugriffstoken($pdo, $lfOrg, $lfNutzer, 'linkedin'), 'neu verbinden', 'LinkedIn nach 60 Tagen: neu verbinden');
pruefe($lfAufrufe === [], 'Ohne Erneuerungs-Token wird nichts angefragt');

// Gesperrt: Benutzer ohne Verbindung, lokaler Modus
pruefe(AgentLinkedIn::fuer($lfLaden(), $lfAdmin, $pdo) === null && AgentFacebook::fuer($lfLaden(), $lfAdmin, $pdo) === null, 'Ohne eigene Verbindung keine Werkzeuge');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'lokal' WHERE id = ?")->execute([$lfOrg]);
pruefe(AgentFacebook::fuer($lfLaden(), $lfNutzer, $pdo) === null, 'Lokaler Modus greift nie auf Facebook zu');
pruefe(AgentLinkedIn::geschuetzt('a_b*c') === 'a\_b\*c' && AgentLinkedIn::geschuetzt('Grüße') === 'Grüße', 'LinkedIn-Schutz nur für Sonderzeichen');
Konnektor::$http = null;
