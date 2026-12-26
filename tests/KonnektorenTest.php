<?php
// Konnektoren: Gmail wird unter Kommunikation → Konnektoren gepflegt, der IMAP-Server der Organisation unter
// Einstellungen → KI-Assistent. Keine der beiden Seiten darf die Angaben der anderen löschen.
[$konOrg, $konAdmin] = testOrg($pdo, 'konnektor');
testSchalter($pdo, $konOrg, ['mail', 'google']);
$konLaden = fn(): array => (new Organisationen($pdo))->nachId($konOrg);

AgentBausteine::mailSpeichern($pdo, $konOrg, $konAdmin, ['gmail_adresse' => 'ich@gmail.com', 'gmail_passwort' => 'abcd']);
AgentBausteine::mailSpeichern($pdo, $konOrg, $konAdmin, ['imap_host' => '93.184.215.14']);
$konDaten = AgentBausteine::zugaenge($konLaden(), $pdo);
pruefe(($konDaten['gmail']['adresse'] ?? '') === 'ich@gmail.com' && ($konDaten['imap_host'] ?? '') === '93.184.215.14', 'IMAP-Server speichern lässt Gmail stehen');
AgentBausteine::mailSpeichern($pdo, $konOrg, $konAdmin, ['gmail_adresse' => 'ich@gmail.com', 'gmail_passwort' => '']);
pruefe((AgentBausteine::zugaenge($konLaden(), $pdo)['imap_host'] ?? '') === '93.184.215.14', 'Gmail speichern lässt den IMAP-Server stehen');

AgentBausteine::mailEntfernen($pdo, $konOrg, $konAdmin, ['gmail']);
$konDaten = AgentBausteine::zugaenge($konLaden(), $pdo);
pruefe(!isset($konDaten['gmail']) && isset($konDaten['imap_host']), 'Gmail löschen lässt den IMAP-Server stehen');
AgentBausteine::mailSpeichern($pdo, $konOrg, $konAdmin, ['gmail_adresse' => 'ich@gmail.com', 'gmail_passwort' => 'abcd']);
AgentBausteine::mailEntfernen($pdo, $konOrg, $konAdmin, ['imap_host']);
$konDaten = AgentBausteine::zugaenge($konLaden(), $pdo);
pruefe(isset($konDaten['gmail']) && !isset($konDaten['imap_host']), 'IMAP-Server löschen lässt Gmail stehen');

// Die Seiten selbst: Felder sind umgezogen, die Google-Rücksprungadresse bleibt
$konSeite = (string)file_get_contents(KBS_WURZEL . '/kommunikation/konnektoren.php');
$konKi = (string)file_get_contents(KBS_WURZEL . '/einstellungen/webagent.php');
pruefe(str_contains($konSeite, 'name="gmail_adresse"') && str_contains($konSeite, 'name="google_client_id"'), 'Konnektoren: Gmail und Google-Apps');
pruefe(!str_contains($konKi, 'gmail_adresse') && !str_contains($konKi, 'google_client_id') && str_contains($konKi, 'name="imap_host"'), 'KI-Assistent: ohne Gmail und Google, IMAP-Server bleibt');
pruefe(str_contains((string)file_get_contents(KBS_WURZEL . '/lib/AgentGoogle.php'), "absoluteUrl('einstellungen/google-callback.php')")
    && str_contains((string)file_get_contents(KBS_WURZEL . '/einstellungen/google-callback.php'), 'kommunikation/konnektoren.php'), 'Google-Rücksprungadresse unverändert, danach zurück zu den Konnektoren');

// Jede App einzeln mit eigenem Originalsymbol (lokal)
pruefe(array_column(Konnektoren::APPS, 'name') === ['Gmail', 'Google Drive', 'Google Kalender', 'Google Meet', 'Google Docs', 'Google Präsentationen', 'Google Tabellen', 'Slack', 'Zoom', 'Microsoft Teams', 'Outlook-Mail', 'Outlook-Kalender', 'OneDrive', 'LinkedIn', 'Notion', 'Supabase'], 'Sechzehn Apps einzeln ausgewiesen');
pruefe(array_filter(array_keys(Konnektoren::APPS), fn($k) => !is_file(KBS_WURZEL . '/assets/img/konnektoren/' . Konnektoren::datei($k))
    || (str_ends_with(Konnektoren::datei($k), '.png') && @getimagesize(KBS_WURZEL . '/assets/img/konnektoren/' . Konnektoren::datei($k)) === false)) === [], 'Zu jeder App liegt ihr Symbol lokal');
pruefe(Konnektoren::datei('zoom') === 'zoom.png' && Konnektoren::datei('teams') === 'teams.svg' && Konnektoren::datei('linkedin') === 'linkedin.png' && Konnektoren::datei('slack') === 'slack.png', 'Originalsymbole: Microsoft als SVG, die übrigen als PNG');
$konAlt = KBS_WURZEL . '/assets/img/konnektoren/linkedin.svg';
file_put_contents($konAlt, '<svg xmlns="http://www.w3.org/2000/svg"/>');
pruefe(Konnektoren::datei('linkedin') === 'linkedin.png', 'Ein übrig gebliebenes altes SVG verdrängt das Originalsymbol nicht');
unlink($konAlt);
pruefe(array_filter(glob(KBS_WURZEL . '/assets/img/konnektoren/*.svg'), fn($f) => preg_match('/<script|\bon[a-z]+\s*=|javascript:|<foreignObject/i', (string)file_get_contents($f))) === [], 'Die SVG-Symbole enthalten keine Skripte');
pruefe(Konnektoren::wahl('drive') === 'drive' && Konnektoren::wahl('../x') === null && Konnektoren::wahl(['gmail']) === null, 'Nur bekannte Apps wählbar');

require_once KBS_WURZEL . '/includes/seitenleiste.php';
$konGruppe = array_values(array_filter(menueGruppen(['paket' => null, 'fibu_modus' => null]), fn($g) => $g[0] === 'kommunikation'));
$konVorher = [$_SERVER['SCRIPT_FILENAME'] ?? '', $_GET];
$_SERVER['SCRIPT_FILENAME'] = KBS_WURZEL . '/kommunikation/konnektoren.php';
$_GET = [];
$konLeiste = seitenleisteHtml($konGruppe, 'kommunikation');
pruefe(substr_count($konLeiste, 'img/konnektoren/') === 16 && str_contains($konLeiste, 'app=meet') && str_contains($konLeiste, 'app=zoom'), 'Seitenleiste: nach Klick auf Konnektoren erscheinen alle Apps');
$konKlappe = static fn(string $html): string => preg_match('/<details class="group\/kon"[^>]*>/', $html, $m) === 1 ? $m[0] : '';
pruefe(str_ends_with($konKlappe($konLeiste), ' open>') && str_contains($konKlappe($konLeiste), 'data-bleibt') && str_contains($konLeiste, '>Alle Konnektoren</span></a>'), 'Seitenleiste: Konnektoren lässt sich zuklappen, die Übersicht bleibt erreichbar');
$_GET = ['app' => 'docs'];
$konLeiste = seitenleisteHtml($konGruppe, 'kommunikation');
pruefe(substr_count($konLeiste, 'aria-current="page"') === 1 && (bool)preg_match('/app=docs"[^>]*aria-current="page"/', $konLeiste), 'Seitenleiste: nur die gewählte App ist hervorgehoben');
$_GET = [];
$konLeiste = seitenleisteHtml($konGruppe, 'kommunikation', [], ['slack', 'linkedin']);
$konZeile = static fn(string $html, string $app): string => preg_match('/<a href="[^"]*app=' . $app . '"[^>]*>.*?<\/a>/', $html, $m) === 1 ? $m[0] : '';
pruefe(str_contains($konZeile($konLeiste, 'linkedin'), 'font-semibold text-tinte') && !str_contains($konZeile($konLeiste, 'linkedin'), 'grayscale')
    && str_contains($konZeile($konLeiste, 'zoom'), 'text-leise') && str_contains($konZeile($konLeiste, 'zoom'), 'grayscale')
    && str_contains($konZeile($konLeiste, 'zoom'), '(nicht verbunden)'), 'Seitenleiste: verbundene Konnektoren fett, nicht verbundene grau');
pruefe(!str_contains(seitenleisteHtml($konGruppe, 'kommunikation'), 'grayscale'), 'Seitenleiste: ohne Angabe keine Kennzeichnung');
pruefe(str_contains(seitenleisteHtml($konGruppe, 'kommunikation', [], null, true), '#briefdienste') && !str_contains(seitenleisteHtml($konGruppe, 'kommunikation'), '#briefdienste'),
    'Seitenleiste: „Briefdienste“ nur für Administratoren');
$_SERVER['SCRIPT_FILENAME'] = KBS_WURZEL . '/kommunikation/index.php';
$_GET = [];
$konLeiste = seitenleisteHtml($konGruppe, 'kommunikation');
pruefe($konKlappe($konLeiste) !== '' && !str_contains($konKlappe($konLeiste), ' open'), 'Seitenleiste: unter E-Mail sind die Konnektoren zugeklappt');
[$_SERVER['SCRIPT_FILENAME'], $_GET] = $konVorher;

// ---------- Freigabe je Google-App ----------
foreach ([
    'https://www.googleapis.com/drive/v3/files' => ['drive'],
    'https://www.googleapis.com//calendar/v3/calendars/primary/events' => ['calendar'],
    'https://www.googleapis.com/%64rive/v3/files' => ['drive'],
    'https://meet.googleapis.com/v2/spaces' => ['meet'],
    'https://meet.googleapis.com/v2/conferenceRecords/abc/transcripts/def/entries' => ['meet'],
    'https://docs.googleapis.com/v1/documents/abc' => ['docs'],
    'https://slides.googleapis.com/v1/presentations/abc' => ['slides'],
    'https://sheets.googleapis.com/v4/spreadsheets/abc' => ['sheets'],
    'https://people.googleapis.com/v1/people/me' => ['weitere'],
    'https://www.googleapis.com/tasks/v1/users/@me/lists' => ['weitere'],
    'https://www.googleapis.com/drive/v3/files/abc/export?mimeType=text/plain' => ['drive', 'docs', 'sheets', 'slides'],
    'https://www.googleapis.com/upload/drive/v3/files/abc' => ['drive', 'docs', 'sheets', 'slides'],
] as $adresse => $apps) {
    pruefe(GoogleApi::appsVon($adresse) === $apps, "Freigabe nötig für $adresse: " . implode(', ', $apps));
}
foreach (['https://www.googleapis.com/youtube/v3/videos', 'https://docs.googleapis.com/drive/v3/files', 'https://meet.googleapis.com/v2beta/spaces', 'https://meet.googleapis.com/v2/andere'] as $adresse) {
    erwarteFehler(fn() => GoogleApi::appsVon($adresse), 'keiner freigebbaren App', "Abgelehnt: $adresse");
}

$konZugang = ['google_client_id' => '123-kon.apps.googleusercontent.com', 'google_client_secret' => 'geheim'];
AgentBausteine::googleSpeichern($pdo, $konOrg, $konAdmin, $konZugang);
$konAlle = array_keys(GoogleApi::FREIGABEN);
pruefe(AgentBausteine::googleApps($konLaden(), $pdo) === $konAlle, 'Ohne Auswahl ist alles freigegeben');
pruefe(count(array_filter(['meetings.space.created', 'meetings.space.readonly'], fn($r) => in_array('https://www.googleapis.com/auth/' . $r, GoogleApi::SCOPES, true))) === 2, 'Anmeldung fragt die Rechte für Google Meet an');
AgentBausteine::googleFreigeben($pdo, $konOrg, $konAdmin, 'drive', false);
pruefe(AgentBausteine::googleApps($konLaden(), $pdo) === array_values(array_diff($konAlle, ['drive'])), 'Genau eine App gesperrt');
AgentBausteine::googleSpeichern($pdo, $konOrg, $konAdmin, ['google_client_id' => '456-neu.apps.googleusercontent.com', 'google_client_secret' => 'neu']);
pruefe(!in_array('drive', AgentBausteine::googleApps($konLaden(), $pdo), true), 'Neu speichern behält die Freigaben');
erwarteFehler(fn() => AgentBausteine::googleFreigeben($pdo, $konOrg, $konAdmin, 'gmail', true), 'Google-Zugang', 'Nur bekannte Freigaben');

// Werkzeuge: nur Freigegebenes erreicht Google
foreach (['drive', 'meet', 'docs', 'slides', 'sheets', 'weitere'] as $a) {
    AgentBausteine::googleFreigeben($pdo, $konOrg, $konAdmin, $a, false);
}
AgentBausteine::googleVerbinden($pdo, $konOrg, $konAdmin, 'erneuerung-kon');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$konOrg]);
$konAufrufe = [];
$konHttp = GoogleApi::$http;
$konMime = 'application/vnd.google-apps.document';
GoogleApi::$http = function (string $methode, string $url, array $kopf, ?string $body) use (&$konAufrufe, &$konMime): array {
    if ($url === 'https://oauth2.googleapis.com/token') {
        return [200, 'application/json', '{"access_token":"a"}'];
    }
    $konAufrufe[] = $url;
    return [200, 'application/json', json_encode(['name' => 'Datei', 'mimeType' => $konMime])];
};
$konWerkzeug = AgentGoogle::fuer($konLaden(), $konAdmin, $pdo);
pruefe($konWerkzeug !== null && $konWerkzeug->freigegeben() === 'Google Kalender', 'Nur Kalender freigegeben');
$konWerkzeug->ausfuehren('google_lesen', ['url' => 'https://www.googleapis.com/calendar/v3/calendars/primary/events']);
pruefe(count($konAufrufe) === 1, 'Freigegebene App erreicht Google');
$konAufrufe = [];
erwarteFehler(fn() => $konWerkzeug->ausfuehren('google_lesen', ['url' => 'https://www.googleapis.com/drive/v3/files']), 'Google Drive', 'Gesperrtes Drive: Lesen abgelehnt');
erwarteFehler(fn() => $konWerkzeug->beschreibung('google_aendern', ['methode' => 'POST', 'url' => 'https://docs.googleapis.com/v1/documents', 'inhalt' => ['title' => 'x']]), 'Google Docs', 'Gesperrte App kommt nicht zur Freigabe');
erwarteFehler(fn() => $konWerkzeug->ausfuehren('google_aendern', ['methode' => 'POST', 'url' => 'https://sheets.googleapis.com/v4/spreadsheets', 'inhalt' => []]), 'Google Tabellen', 'Gesperrte App: auch nach Freigabe nichts');
erwarteFehler(fn() => $konWerkzeug->datei('abcdefghijklmnop', 1048576), 'Google Drive', 'Drive-Anhang braucht Drive');
pruefe($konAufrufe === [], 'Nichts davon ging an Google');

AgentBausteine::googleFreigeben($pdo, $konOrg, $konAdmin, 'drive', true);
$konWerkzeug = AgentGoogle::fuer($konLaden(), $konAdmin, $pdo);
erwarteFehler(fn() => $konWerkzeug->datei('abcdefghijklmnop', 1048576), 'Google Docs', 'Dokument als Anhang braucht auch Docs');
pruefe(count($konAufrufe) === 1 && !str_contains($konAufrufe[0], 'export'), 'Der Inhalt wird dabei nicht abgerufen');

foreach (['drive', 'calendar'] as $a) {
    AgentBausteine::googleFreigeben($pdo, $konOrg, $konAdmin, $a, false);
}
pruefe(AgentGoogle::fuer($konLaden(), $konAdmin, $pdo) === null, 'Nichts freigegeben: keine Google-Werkzeuge');
GoogleApi::$http = $konHttp;

