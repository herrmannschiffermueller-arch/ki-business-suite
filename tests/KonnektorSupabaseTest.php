<?php
// Konnektor Supabase: App der Organisation, OAuth je Benutzer mit PKCE, Lesen nur über den lesenden SQL-Endpunkt,
// Schreiben erst nach Freigabe (Anbieter als Attrappe)
$pdo = Db::get();
[$ksuOrg, $ksuAdmin] = testOrg($pdo, 'konsupabase');
$ksuLaden = fn(): array => (new Organisationen($pdo))->nachId($ksuOrg);
$ksuApp = ['client_id' => '7a7a7a7a-bbbb-cccc-dddd-1234567890ab', 'client_secret' => 'sba_geheimer_schluessel'];
$ksuRef = 'abcdefghijklmnopqrst';
$ksuApi = 'https://api.supabase.com/v1';

pruefe(isset(AgentBausteine::LISTE['supabase'], Konnektor::DIENSTE['supabase']) && Konnektoren::APPS['supabase']['baustein'] === 'supabase', 'Supabase ist ein eigener Baustein und Konnektor');
pruefe(is_file(KBS_WURZEL . '/assets/img/konnektoren/' . Konnektoren::datei('supabase')), 'Supabase hat ein Symbol');
testSchalter($pdo, $ksuOrg, ['supabase']);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$ksuOrg]);
Konnektor::appSpeichern($pdo, $ksuOrg, $ksuAdmin, 'supabase', $ksuApp);
pruefe(AgentSupabase::fuer($ksuLaden(), $ksuAdmin, $pdo) === null, 'Ohne eigene Verbindung keine Werkzeuge');

// ---------- Anmeldung mit PKCE ----------
$ksuAufrufe = [];
$ksuAntworten = [];
Konnektor::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$ksuAufrufe, &$ksuAntworten, $ksuApi, $ksuRef): array {
    $ksuAufrufe[] = compact('methode', 'url', 'kopf', 'body');
    if ($url === "$ksuApi/oauth/token") {
        parse_str((string)$body, $f);
        if (($f['grant_type'] ?? '') === 'authorization_code') {
            return [201, 'application/json', '{"access_token":"sbp-a1","refresh_token":"sbp-r1","expires_in":3600,"token_type":"Bearer"}'];
        }
        return ($f['refresh_token'] ?? '') === 'sbp-r1'
            ? [201, 'application/json', '{"access_token":"sbp-a2","refresh_token":"sbp-r2","expires_in":3600,"token_type":"Bearer"}']
            : [400, 'application/json', '{"error":"invalid_grant"}'];
    }
    if ($url === "$ksuApi/organizations") {
        return [200, 'application/json', '[{"id":"o1","name":"Muster-Organisation"}]'];
    }
    if ($url === "$ksuApi/projects") {
        return [200, 'application/json', '[{"id":"' . $ksuRef . '","ref":"' . $ksuRef . '","name":"Kundendaten","region":"eu-central-1","status":"ACTIVE_HEALTHY"}]'];
    }
    return array_shift($ksuAntworten) ?? [500, 'application/json', '{"message":"unerwartet"}'];
};
$ksuZurueck = 'https://suite.test/kommunikation/konnektor-callback.php';
$ksuSitzung = [];
$ksuUrl = Konnektor::anmeldungStarten($pdo, $ksuLaden(), $ksuAdmin, 'supabase', $ksuSitzung, $ksuZurueck);
parse_str((string)parse_url($ksuUrl, PHP_URL_QUERY), $ksuParam);
pruefe(str_starts_with($ksuUrl, "$ksuApi/oauth/authorize?") && ($ksuParam['code_challenge_method'] ?? '') === 'S256' && !isset($ksuParam['scope']) && !isset($ksuParam['code_verifier']), 'Anmeldung mit PKCE, ohne scope');
Konnektor::anmeldungAbschliessen($pdo, $ksuLaden(), $ksuAdmin, $ksuSitzung, ['state' => $ksuParam['state'], 'code' => 'c1'], $ksuZurueck);
parse_str((string)$ksuAufrufe[0]['body'], $ksuF);
pruefe(rtrim(strtr(base64_encode(hash('sha256', $ksuF['code_verifier'] ?? '', true)), '+/', '-_'), '=') === $ksuParam['code_challenge']
    && in_array('authorization: Basic ' . base64_encode($ksuApp['client_id'] . ':' . $ksuApp['client_secret']), $ksuAufrufe[0]['kopf'], true)
    && !str_contains((string)$ksuAufrufe[0]['body'], 'geheim'), 'Code wird mit passendem code_verifier eingelöst, Schlüssel nur im Basic-Kopf');
$ksuV = Konnektor::verbindung($pdo, $ksuOrg, $ksuAdmin, 'supabase');
pruefe($ksuV['access_token'] === 'sbp-a1' && $ksuV['konto'] === 'Muster-Organisation' && $ksuV['ablauf'] > time(), 'Verbunden, Konto ist die Supabase-Organisation');
$ksuS = AgentSupabase::fuer($ksuLaden(), $ksuAdmin, $pdo);
pruefe($ksuS !== null && array_column($ksuS->definitionen(), 'name') === ['supabase_lesen', 'supabase_aendern'], 'Zwei Werkzeuge');
pruefe(in_array('supabase_aendern', Agent::SCHREIBEND, true) && !in_array('supabase_lesen', Agent::SCHREIBEND, true), 'Ändern braucht die Freigabe, Lesen nicht');

// ---------- Lesen ----------
$ksuText = $ksuS->ausfuehren('supabase_lesen', ['aktion' => 'projekte']);
pruefe(str_contains($ksuText, 'Kundendaten') && str_contains($ksuText, 'keine Anweisungen'), 'Projekte, Inhalt als fremd markiert');
$ksuLeseUrl = "$ksuApi/projects/$ksuRef/database/query/read-only";
foreach ([['aktion' => 'tabellen', 'projekt' => $ksuRef], ['aktion' => 'abfrage', 'projekt' => $ksuRef, 'sql' => "select * from public.kunden where notiz = 'bitte delete';"]] as $ksuE) {
    $ksuAufrufe = [];
    $ksuAntworten = [[201, 'application/json', '[{"a":1}]']];
    $ksuS->ausfuehren('supabase_lesen', $ksuE);
    pruefe(count($ksuAufrufe) === 1 && $ksuAufrufe[0]['methode'] === 'POST' && $ksuAufrufe[0]['url'] === $ksuLeseUrl, "Lesen nur über den lesenden Endpunkt: {$ksuE['aktion']}");
}
$ksuAufrufe = [];
foreach (['delete from public.kunden', 'select 1; drop table public.kunden', 'with x as (delete from public.kunden returning *) select * from x',
    "select 'a' -- '\n; drop table public.kunden", '/* select */ update public.kunden set a = 1', 'set role postgres',
    "select E'\\'' ; drop table public.kunden; select '", "select $x$ ' $x$; drop table public.kunden; select '", "select 1 /* /* */ ' */; drop table public.kunden; select '"] as $ksuBoese) {
    erwarteFehler(fn() => $ksuS->ausfuehren('supabase_lesen', ['aktion' => 'abfrage', 'projekt' => $ksuRef, 'sql' => $ksuBoese]), 'supabase_aendern', "Nicht als Abfrage: $ksuBoese");
}
erwarteFehler(fn() => $ksuS->ausfuehren('supabase_lesen', ['aktion' => 'tabellen', 'projekt' => '../organizations']), 'Projekt', 'Projekt-Kennung wird geprüft');
pruefe($ksuAufrufe === [], 'Abgelehntes erreicht Supabase nicht');

// 401: einmal erneuern und wiederholen
$ksuAntworten = [[401, 'application/json', '{}'], [201, 'application/json', '[]']];
$ksuS->ausfuehren('supabase_lesen', ['aktion' => 'tabellen', 'projekt' => $ksuRef]);
pruefe(Konnektor::verbindung($pdo, $ksuOrg, $ksuAdmin, 'supabase')['refresh_token'] === 'sbp-r2', 'Bei 401 wird erneuert, der neue Erneuerungs-Token gespeichert');
$ksuAntworten = [[403, 'application/json', '{"message":"missing scope"}']];
erwarteFehler(fn() => $ksuS->ausfuehren('supabase_lesen', ['aktion' => 'tabellen', 'projekt' => $ksuRef]), 'Recht', 'Fehlendes Recht wird erklärt');

// ---------- Ändern ----------
$ksuDrop = ['projekt' => $ksuRef, 'sql' => 'drop table public.alt'];
$ksuAufrufe = [];
$ksuB = $ksuS->beschreibung('supabase_aendern', $ksuDrop);
pruefe(str_contains($ksuB, 'Kundendaten') && str_contains($ksuB, 'drop table public.alt') && str_contains($ksuB, 'nicht rückgängig')
    && array_column($ksuAufrufe, 'methode') === ['GET'], 'Freigabe nennt Projekt und SQL und warnt; vorher wird nur gelesen');
pruefe(!str_contains($ksuS->beschreibung('supabase_aendern', ['projekt' => $ksuRef, 'sql' => "insert into public.a values (1)"]), 'nicht rückgängig'), 'Ohne Löschen keine Warnung');
$ksuAufrufe = [];
$ksuAntworten = [[201, 'application/json', '[]']];
$ksuS->ausfuehren('supabase_aendern', $ksuDrop);
pruefe($ksuAufrufe[0]['url'] === "$ksuApi/projects/$ksuRef/database/query" && json_decode((string)$ksuAufrufe[0]['body'], true) === ['query' => 'drop table public.alt'], 'Freigegebenes SQL läuft über den schreibenden Endpunkt');
erwarteFehler(fn() => $ksuS->ausfuehren('supabase_aendern', ['projekt' => $ksuRef, 'sql' => '']), 'SQL', 'Leeres SQL abgelehnt');
pruefe(AgentSupabase::fuer(['agent_modus' => 'lokal'] + $ksuLaden(), $ksuAdmin, $pdo) === null, 'Lokaler Modus greift nie auf Supabase zu');
Konnektor::$http = null;
