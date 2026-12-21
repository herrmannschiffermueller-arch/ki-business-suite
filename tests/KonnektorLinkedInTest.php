<?php
// LinkedIn (Beitrag im eigenen Profil, optional mit Bild): Anmeldung, 60-Tage-Zugang, Freigaben (Anbieter als Attrappe)
$pdo = Db::get();
[$lfOrg, $lfAdmin] = testOrg($pdo, 'konlf');
$lfNutzer = (new Benutzer($pdo, $lfOrg))->anlegen(['name' => 'Lea Linde', 'email' => 'lea@konlf.test', 'benutzername' => 'lea-konlf',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$lfLaden = fn(): array => (new Organisationen($pdo))->nachId($lfOrg);

testSchalter($pdo, $lfOrg, ['linkedin']);
pruefe(isset(AgentBausteine::LISTE['linkedin']) && !isset(AgentBausteine::LISTE['facebook']), 'LinkedIn ist ein eigener Baustein, Facebook gibt es nicht mehr');
Konnektor::appSpeichern($pdo, $lfOrg, $lfAdmin, 'linkedin', ['client_id' => '77abcdefgh1234', 'client_secret' => 'WPL_AP1.geheim']);
pruefe(Konnektoren::dienst('linkedin') === 'linkedin' && Konnektoren::dienst('facebook') === null, 'Die App LinkedIn gehört zu ihrem Konnektor, Facebook ist entfernt');

// ---------- Anbieter als Attrappe ----------
$lfAufrufe = [];
$lfAntworten = [];
Konnektor::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$lfAufrufe, &$lfAntworten): array {
    $lfAufrufe[] = compact('methode', 'url', 'kopf', 'body');
    if ($url === 'https://www.linkedin.com/oauth/v2/accessToken') {
        return [200, 'application/json', '{"access_token":"li-a1","expires_in":5184000,"scope":"email,openid,profile,w_member_social"}'];
    }
    if ($url === 'https://api.linkedin.com/v2/userinfo') {
        return [200, 'application/json', '{"sub":"aB3-xy","name":"Lea Linde","email":"lea@linkedin.test"}'];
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
    'Menü: nur der eigene, verbundene Konnektor gilt als verbunden (andere Benutzer nicht)');

pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_konnektor_verbindungen WHERE org_id = $lfOrg AND LEFT(daten, 5) = 'kbs1:' AND LOCATE('li-a1', daten) = 0")->fetchColumn() === 1,
    'Token liegen verschlüsselt in der Datenbank');

// ---------- Werkzeuge ----------
Agent::schluesselSpeichern($pdo, $lfOrg, 'bedrock', 'mistral-start-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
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

$lfModellAntworten = [$lfText('Hallo.')];
$lfAgent->frage('Was kannst du?');
pruefe(in_array('linkedin_posten', $lfNamen(), true) && str_contains(end($lfAnfragen)['system'], 'LinkedIn (nur Beiträge im eigenen Profil)') && !str_contains(end($lfAnfragen)['system'], 'Facebook'), 'Verbundener Benutzer bekommt das LinkedIn-Werkzeug, der Auftrag nennt LinkedIn');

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

// LinkedIn mit Bild (Bildablage nur mit eingerichteten Bildmodellen)
$lfModellAntworten = [$lfText('Kein Bild.')];
$lfAgent->frage('Hallo');
pruefe(str_contains(json_encode(end($lfAnfragen)['tools'], JSON_UNESCAPED_UNICODE), 'Ein Bild ist gerade nicht verfügbar'), 'Ohne Bildablage nur Text');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $lfOrg]);
$lfOrdner = sys_get_temp_dir() . '/kbs-lf-' . bin2hex(random_bytes(4));
AgentMedien::setzeBasis($lfOrdner);
KiModelle::zugangSpeichern($pdo, $lfOrg, 'bedrock', 'bedrock-lf-' . str_repeat('x', 20), [KiAnbieter::STABILITY_MODELL_STANDARD], 'eu-west-1');
$lfPng = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR" . pack('NN', 400, 400) . "\x08\x02\x00\x00\x00" . "\x00\x00\x00\x00" . 'BILDDATEN';
$lfBild = (new AgentMedien($pdo, $lfLaden(), $lfNutzer, new BedrockBild('', KiAnbieter::STABILITY_MODELL_STANDARD)))->startbildSpeichern($lfPng, 'brezen.png');
$lfFremd = (new AgentMedien($pdo, $lfLaden(), $lfAdmin, new BedrockBild('', KiAnbieter::STABILITY_MODELL_STANDARD)))->startbildSpeichern($lfPng, 'fremd.png');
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
pruefe(AgentLinkedIn::fuer($lfLaden(), $lfAdmin, $pdo) === null, 'Ohne eigene Verbindung keine Werkzeuge');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'lokal' WHERE id = ?")->execute([$lfOrg]);
pruefe(AgentLinkedIn::fuer($lfLaden(), $lfNutzer, $pdo) === null, 'Lokaler Modus greift nie auf LinkedIn zu');
pruefe(AgentLinkedIn::geschuetzt('a_b*c') === 'a\_b\*c' && AgentLinkedIn::geschuetzt('Grüße') === 'Grüße', 'LinkedIn-Schutz nur für Sonderzeichen');
Konnektor::$http = null;
