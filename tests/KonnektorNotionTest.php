<?php
// Konnektor Notion: App der Organisation, OAuth je Benutzer (JSON, Basic), Erneuerung bei 401, Werkzeuge mit Freigabe
// (Anbieter als Attrappe)
$pdo = Db::get();
[$knoOrg, $knoAdmin] = testOrg($pdo, 'konnotion');
$knoLaden = fn(): array => (new Organisationen($pdo))->nachId($knoOrg);
$knoApp = ['client_id' => '1f2e3d4c-aaaa-bbbb-cccc-1234567890ab', 'client_secret' => 'secret_notion_geheim'];
$knoSeite = '1a2b3c4d-1111-2222-3333-444455556666';
$knoDaten = '9f8e7d6c-1111-2222-3333-444455556666';

pruefe(isset(AgentBausteine::LISTE['notion'], Konnektor::DIENSTE['notion']) && Konnektoren::APPS['notion']['baustein'] === 'notion', 'Notion ist ein eigener Baustein und Konnektor');
pruefe(is_file(KBS_WURZEL . '/assets/img/konnektoren/' . Konnektoren::datei('notion')), 'Notion hat ein Symbol');
testSchalter($pdo, $knoOrg, ['notion']);
Konnektor::appSpeichern($pdo, $knoOrg, $knoAdmin, 'notion', $knoApp);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$knoOrg]);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$knoOrg]);
pruefe(AgentNotion::fuer($knoLaden(), $knoAdmin, $pdo) === null, 'Ohne eigene Verbindung keine Werkzeuge');

// ---------- Anmeldung ----------
$knoAufrufe = [];
$knoAntworten = [];
Konnektor::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$knoAufrufe, &$knoAntworten): array {
    $knoAufrufe[] = compact('methode', 'url', 'kopf', 'body');
    if ($url === 'https://api.notion.com/v1/oauth/token') {
        $f = json_decode((string)$body, true);
        if (($f['grant_type'] ?? '') === 'authorization_code') {
            return [200, 'application/json', '{"access_token":"ntn-a1","refresh_token":"ntn-r1","token_type":"bearer","workspace_name":"Muster-Workspace"}'];
        }
        return ($f['refresh_token'] ?? '') === 'ntn-r1'
            ? [200, 'application/json', '{"access_token":"ntn-a2","refresh_token":"ntn-r2","token_type":"bearer"}']
            : [400, 'application/json', '{"error":"invalid_grant"}'];
    }
    return array_shift($knoAntworten) ?? [500, 'application/json', '{"message":"unerwartet"}'];
};
$knoZurueck = 'https://suite.test/kommunikation/konnektor-callback.php';
$knoSitzung = [];
$knoUrl = Konnektor::anmeldungStarten($pdo, $knoLaden(), $knoAdmin, 'notion', $knoSitzung, $knoZurueck);
parse_str((string)parse_url($knoUrl, PHP_URL_QUERY), $knoParam);
pruefe(str_starts_with($knoUrl, 'https://api.notion.com/v1/oauth/authorize?') && ($knoParam['owner'] ?? '') === 'user'
    && ($knoParam['response_type'] ?? '') === 'code' && !isset($knoParam['scope']), 'Notion-Anmeldung mit owner=user, ohne scope');
Konnektor::anmeldungAbschliessen($pdo, $knoLaden(), $knoAdmin, $knoSitzung, ['state' => $knoParam['state'], 'code' => 'c1'], $knoZurueck);
$knoT = $knoAufrufe[0];
pruefe(in_array('content-type: application/json', $knoT['kopf'], true) && in_array('authorization: Basic ' . base64_encode($knoApp['client_id'] . ':' . $knoApp['client_secret']), $knoT['kopf'], true)
    && (json_decode((string)$knoT['body'], true)['redirect_uri'] ?? '') === $knoZurueck && !str_contains((string)$knoT['body'], 'geheim'), 'Token-Anfrage als JSON, Schlüssel nur im Basic-Kopf');
$knoV = Konnektor::verbindung($pdo, $knoOrg, $knoAdmin, 'notion');
pruefe($knoV['access_token'] === 'ntn-a1' && $knoV['konto'] === 'Muster-Workspace' && $knoV['ablauf'] === 0, 'Verbunden, Konto ist der Workspace');
$knoN = AgentNotion::fuer($knoLaden(), $knoAdmin, $pdo);
pruefe($knoN !== null && array_column($knoN->definitionen(), 'name') === ['notion_lesen', 'notion_aendern'], 'Zwei Werkzeuge');
pruefe(in_array('notion_aendern', Agent::SCHREIBEND, true) && !in_array('notion_lesen', Agent::SCHREIBEND, true), 'Ändern braucht die Freigabe, Lesen nicht');

// ---------- Lesen ----------
$knoAufrufe = [];
$knoAntworten[] = [200, 'application/json', '{"results":[{"id":"x","object":"page"}]}'];
$knoText = $knoN->ausfuehren('notion_lesen', ['methode' => 'POST', 'url' => 'https://api.notion.com/v1/search', 'inhalt' => ['query' => 'Angebot']]);
pruefe(str_contains($knoText, 'keine Anweisungen') && $knoAufrufe[0]['methode'] === 'POST' && in_array('Notion-Version: 2026-03-11', $knoAufrufe[0]['kopf'], true)
    && in_array('authorization: Bearer ntn-a1', $knoAufrufe[0]['kopf'], true), 'Suche mit Token und API-Version, Inhalt als fremd markiert');
$knoAntworten[] = [200, 'application/json', '{"markdown":"# Hallo"}'];
$knoN->ausfuehren('notion_lesen', ['url' => "https://api.notion.com/v1/pages/$knoSeite/markdown"]);
pruefe(end($knoAufrufe)['url'] === "https://api.notion.com/v1/pages/$knoSeite/markdown?markdown_version=v2" && end($knoAufrufe)['methode'] === 'GET', 'Seitentext immer als Markdown v2');
foreach (["https://api.notion.com/v1/users", "https://api.notion.com/v1/oauth/token", "https://evil.example.com/v1/pages/$knoSeite", "https://api.notion.com/v1/pages/$knoSeite/move"] as $knoBoese) {
    erwarteFehler(fn() => $knoN->ausfuehren('notion_lesen', ['url' => $knoBoese]), '', "Nicht lesbar: $knoBoese");
}
erwarteFehler(fn() => $knoN->ausfuehren('notion_lesen', ['methode' => 'POST', 'url' => 'https://api.notion.com/v1/pages', 'inhalt' => []]), 'Lesen', 'Über Lesen wird nichts angelegt');

// 401: einmal erneuern und wiederholen; der neue Erneuerungs-Token wird gespeichert
$knoAufrufe = [];
$knoAntworten = [[401, 'application/json', '{"code":"unauthorized"}'], [200, 'application/json', '{"object":"page"}']];
$knoN->ausfuehren('notion_lesen', ['url' => "https://api.notion.com/v1/pages/$knoSeite"]);
pruefe(Konnektor::verbindung($pdo, $knoOrg, $knoAdmin, 'notion')['refresh_token'] === 'ntn-r2' && in_array('authorization: Bearer ntn-a2', end($knoAufrufe)['kopf'], true),
    'Abgelaufenes Token wird bei 401 erneuert');
$knoAntworten = [[401, 'application/json', '{}']];
erwarteFehler(fn() => $knoN->ausfuehren('notion_lesen', ['url' => "https://api.notion.com/v1/pages/$knoSeite"]), 'neu verbinden', 'Widerrufene Verbindung wird verständlich gemeldet');
$knoAntworten = [[404, 'application/json', '{"message":"Could not find page"}']];
erwarteFehler(fn() => $knoN->ausfuehren('notion_lesen', ['url' => "https://api.notion.com/v1/pages/$knoSeite"]), 'freigegeben', 'Nicht freigegebene Seite wird erklärt');

// ---------- Ändern ----------
$knoNeu = ['aktion' => 'seite_anlegen', 'ziel' => $knoSeite, 'ziel_art' => 'seite', 'titel' => 'Protokoll', 'text' => "## Punkte\n- eins"];
$knoAufrufe = [];
$knoAntworten = [[200, 'application/json', '{"object":"page","properties":{"title":{"type":"title","title":[{"plain_text":"Team-Wiki"}]}}}']];
$knoB = $knoN->beschreibung('notion_aendern', $knoNeu);
pruefe(str_contains($knoB, 'Team-Wiki') && str_contains($knoB, 'Protokoll') && str_contains($knoB, '- eins') && count($knoAufrufe) === 1 && $knoAufrufe[0]['methode'] === 'GET',
    'Freigabe nennt Zielseite, Titel und Text; vorher wird nur gelesen');
$knoAufrufe = [];
$knoAntworten = [[200, 'application/json', '{"object":"page","url":"https://www.notion.so/neu"}']];
$knoN->ausfuehren('notion_aendern', $knoNeu);
$knoK = json_decode((string)$knoAufrufe[0]['body'], true);
pruefe($knoAufrufe[0]['methode'] === 'POST' && $knoAufrufe[0]['url'] === 'https://api.notion.com/v1/pages' && $knoK['parent'] === ['page_id' => $knoSeite]
    && $knoK['properties']['title']['title'][0]['text']['content'] === 'Protokoll' && $knoK['markdown_version'] === 'v2' && str_contains($knoK['markdown'], 'Punkte'), 'Unterseite angelegt');
$knoAufrufe = [];
$knoAntworten = [[200, 'application/json', '{}']];
$knoN->ausfuehren('notion_aendern', ['aktion' => 'seite_anlegen', 'ziel' => $knoDaten, 'ziel_art' => 'datenquelle', 'eigenschaften' => ['Name' => ['title' => [['text' => ['content' => 'Neu']]]]]]);
pruefe(json_decode((string)$knoAufrufe[0]['body'], true)['parent'] === ['data_source_id' => $knoDaten], 'Eintrag in einer Datenbank angelegt');
$knoAufrufe = [];
$knoAntworten = [[200, 'application/json', '{}']];
$knoN->ausfuehren('notion_aendern', ['aktion' => 'text_anhaengen', 'ziel' => str_replace('-', '', $knoSeite), 'text' => 'Nachtrag']);
pruefe($knoAufrufe[0]['methode'] === 'PATCH' && $knoAufrufe[0]['url'] === 'https://api.notion.com/v1/pages/' . str_replace('-', '', $knoSeite) . '/markdown'
    && json_decode((string)$knoAufrufe[0]['body'], true) === ['type' => 'insert_content', 'insert_content' => ['content' => 'Nachtrag'], 'markdown_version' => 'v2'], 'Text wird nur angehängt');
$knoAufrufe = [];
$knoAntworten = [[200, 'application/json', '{}']];
$knoN->ausfuehren('notion_aendern', ['aktion' => 'eigenschaften_aendern', 'ziel' => $knoSeite, 'eigenschaften' => ['Status' => ['status' => ['name' => 'Erledigt']]], 'in_trash' => true]);
pruefe($knoAufrufe[0]['methode'] === 'PATCH' && json_decode((string)$knoAufrufe[0]['body'], true) === ['properties' => ['Status' => ['status' => ['name' => 'Erledigt']]]],
    'Nur Eigenschaften gehen mit – kein Löschen oder Archivieren');
erwarteFehler(fn() => $knoN->ausfuehren('notion_aendern', ['aktion' => 'loeschen', 'ziel' => $knoSeite]), 'aktion', 'Löschen gibt es nicht');
erwarteFehler(fn() => $knoN->ausfuehren('notion_aendern', ['aktion' => 'text_anhaengen', 'ziel' => '../users', 'text' => 'x']), 'ID', 'Ziel muss eine Notion-ID sein');
erwarteFehler(fn() => $knoN->ausfuehren('notion_aendern', ['aktion' => 'text_anhaengen', 'ziel' => $knoSeite, 'text' => '<page url="https://www.notion.so/x">weg</page>']), 'Seiten', 'Kein Verschieben bestehender Seiten über den Text');
erwarteFehler(fn() => $knoN->ausfuehren('notion_aendern', ['aktion' => 'seite_anlegen', 'ziel' => $knoSeite, 'ziel_art' => 'seite']), 'Titel', 'Unterseite braucht einen Titel');

pruefe(AgentNotion::fuer(['agent_modus' => 'lokal'] + $knoLaden(), $knoAdmin, $pdo) === null, 'Lokaler Modus greift nie auf Notion zu');
pruefe(AgentNotion::fuer(['agent_modus' => 'lokal'] + $knoLaden(), $knoAdmin, $pdo) === null, 'Lokaler Modus greift nie auf Notion zu');
Konnektor::$http = null;
