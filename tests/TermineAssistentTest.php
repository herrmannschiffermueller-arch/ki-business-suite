<?php
// KI-Assistent und Suite-Kalender: suchen, anlegen, ändern, löschen, Tag ausfallen lassen – ändernd nur mit Freigabe
$pdo = Db::get();
[$o, $chef] = testOrg($pdo, 'ta');
Agent::schluesselSpeichern($pdo, $o, 'bedrock', 'mistral-start-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$o]);
$org = (new Organisationen($pdo))->nachId($o);
$mia = (new Benutzer($pdo, $o))->einladen(['name' => 'Mia', 'email' => 'mia@ta.test', 'benutzername' => 'mia-ta'], 'mitglied', $org, 'u', fn() => null);

$antworten = [];
$anfragen = [];
$attrappe = new class ($antworten, $anfragen) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$agent = new Agent($pdo, $o, $chef, $attrappe);
$tag = (new DateTimeImmutable('+10 days'))->format('Y-m-d');
$de = datumDe($tag);
$chefT = new Termine($pdo, $o, $chef, true);
$miaT = new Termine($pdo, $o, $mia, false);
$e = static fn(string $titel, string $zeit, array $mehr = []): array => $mehr + ['titel' => $titel, 'beginn_datum' => $tag, 'beginn_zeit' => $zeit, 'ende_datum' => $tag, 'ende_zeit' => substr($zeit, 0, 2) . ':45'];
$eigen = $chefT->speichern(null, $e('Eigener Termin', '09:00', ['ort' => 'Büro', 'serie' => 'woechentlich']));
$frei = $miaT->speichern(null, $e('Mia frei', '11:00', ['freigegeben' => '1']));
$privat = $miaT->speichern(null, $e('Mia privat', '12:00'));
$suche = static fn(string $begriff = '') => json_decode($agent->ausfuehren('termine_suchen', ['von' => $tag, 'bis' => $tag, 'begriff' => $begriff]), true);

pruefe(array_column($suche(), 'titel') === ['Eigener Termin', 'Mia frei'], 'Suche: eigene und freigegebene, fremde private nicht');
$r = $suche('büro')[0];
pruefe($r['termin_id'] === $eigen && $r['beginn'] === "$tag 09:00" && $r['eigener'] === true && count($suche('büro')) === 1, 'Suchbegriff; Kennung, Beginn und Besitzer im Ergebnis');
foreach (['termin_anlegen', 'termin_aendern', 'termin_loeschen', 'termin_ausfallen'] as $n) {
    pruefe(in_array($n, Agent::SCHREIBEND, true) && isset(Agent::WERKZEUG_NAMEN[$n]), "$n braucht die Freigabe und hat einen Namen");
}
pruefe(!in_array('termine_suchen', Agent::SCHREIBEND, true) && array_diff(array_keys(AgentTermine::NAMEN), array_column(Agent::werkzeuge(), 'name')) === [], 'Alle fünf Werkzeuge angeboten, Suchen ohne Freigabe');

// Ablauf mit Freigabe
$werkzeug = static fn(string $name, array $eingabe) => ['content' => [['type' => 'tool_use', 'id' => 'tu1', 'name' => $name, 'input' => $eingabe]], 'stop_reason' => 'tool_use'];
$fertig = ['content' => [['type' => 'text', 'text' => 'Erledigt.']], 'stop_reason' => 'end_turn'];
$antworten = [$werkzeug('termin_anlegen', ['titel' => 'Vom Assistenten', 'beginn' => "$tag 14:00"])];
$r = $agent->frage('Trage den Termin ein');
pruefe(($r['freigabe']['aktion'] ?? '') === 'termin_anlegen' && str_contains($r['freigabe']['beschreibung'], 'Vom Assistenten') && str_contains($r['freigabe']['beschreibung'], "$de, 14:00")
    && array_column($suche('Assistenten'), 'titel') === [], 'Anlegen: erst Vorschlag mit Zeit, noch nichts gespeichert');
$antworten = [$fertig];
$agent->entscheiden($r['freigabe']['token'], true);
$neu = $suche('Assistenten')[0];
pruefe($neu['ende'] === "$tag 15:00" && $neu['freigegeben'] === false, 'Nach Zustimmung angelegt: eine Stunde, privat');

$neuTag = (new DateTimeImmutable('+11 days'))->format('Y-m-d');
$antworten = [$werkzeug('termin_aendern', ['termin_id' => $eigen, 'beginn' => "$neuTag 10:00"])];
$r = $agent->frage('Verschiebe ihn');
$b = $r['freigabe']['beschreibung'];
pruefe(str_contains($b, "$de, 09:00") && str_contains($b, datumDe($neuTag) . ', 10:00') && str_contains($b, 'ganze Serie'), 'Freigabe nennt alten und neuen Beginn und die ganze Serie');
$antworten = [$fertig];
$agent->entscheiden($r['freigabe']['token'], true);
$t = $chefT->laden($eigen);
pruefe($t['start_am'] === "$neuTag 10:00:00" && $t['ende_am'] === "$neuTag 10:45:00" && $t['ort'] === 'Büro' && $t['serie'] === 'woechentlich' && $t['titel'] === 'Eigener Termin', 'Dauer, Ort und Serie bleiben');
$agent->ausfuehren('termin_ausfallen', ['termin_id' => $eigen, 'datum' => $neuTag]);
pruefe($chefT->laden($eigen)['ausfall'] === $neuTag, 'Tag ausfallen lassen');
$agent->ausfuehren('termin_loeschen', ['termin_id' => $eigen]);
erwarteFehler(fn() => $chefT->laden($eigen), 'gibt es nicht', 'Gelöscht');

// Auch der Administrator ändert über den Assistenten nur eigene
foreach (['termin_aendern' => ['titel' => 'x'], 'termin_loeschen' => [], 'termin_ausfallen' => ['datum' => $tag]] as $n => $mehr) {
    erwarteFehler(fn() => $agent->ausfuehren($n, ['termin_id' => $frei] + $mehr), 'nur eigene', "$n: fremder freigegebener abgelehnt");
    erwarteFehler(fn() => $agent->ausfuehren($n, ['termin_id' => $privat] + $mehr), 'gibt es nicht', "$n: fremder privater unsichtbar");
}
$antworten = [$werkzeug('termin_loeschen', ['termin_id' => $frei]), $fertig];
$r = $agent->frage('Lösche Mias Termin');
pruefe($r['freigabe'] === null, 'Für Fremdes gibt es gar keine Freigabe-Frage');
erwarteFehler(fn() => $agent->ausfuehren('termin_anlegen', ['titel' => 'x', 'beginn' => 'morgen']), 'JJJJ-MM-TT', 'Unlesbare Zeit');
$agent->ausfuehren('termin_anlegen', ['titel' => 'Ganzer Tag', 'beginn' => $neuTag, 'ganztags' => true]);
pruefe($suche('') !== null && $chefT->zeitraum(new DateTimeImmutable($neuTag), (new DateTimeImmutable($neuTag))->modify('+1 day'))[0]['titel'] === 'Ganzer Tag', 'Nur mit Datum: ganztägig');

$prompt = new ReflectionMethod(Agent::class, 'systemPrompt');
pruefe(str_contains($prompt->invoke($agent, $agent->org()), 'Kalender der Suite'), 'Systemtext erlaubt die Kalender-Aktionen');

// ---------- Serien: späteres Vorkommen ----------
$serie = $chefT->speichern(null, $e('Jour fixe', '09:00', ['serie' => 'woechentlich']));
$spaeter = (new DateTimeImmutable($tag))->modify('+14 days')->format('Y-m-d');
$f = json_decode($agent->ausfuehren('termine_suchen', ['von' => $spaeter, 'bis' => $spaeter, 'begriff' => 'jour']), true)[0];
pruefe($f['beginn'] === "$spaeter 09:00" && ($f['serienbeginn'] ?? '') === "$tag 09:00", 'Suche nennt bei Serien auch den Serienbeginn');
$antworten = [$werkzeug('termin_aendern', ['termin_id' => $serie, 'beginn' => "$spaeter 10:00"])];
$b = $agent->frage('Verschiebe den Jour fixe in zwei Wochen auf zehn')['freigabe']['beschreibung'] ?? '';
pruefe(str_contains($b, 'Termine der Serie vor dem ' . datumDe($spaeter) . ' entfallen'), 'Freigabe warnt, wenn frühere Termine der Serie wegfallen');

// ---------- Serienende und nur das Datum ----------
$pdo->prepare('DELETE FROM kbs_agent_freigaben WHERE org_id = ?')->execute([$o]);
$ende = (new DateTimeImmutable($tag))->modify('+28 days')->format('Y-m-d');
$antworten = [$werkzeug('termin_anlegen', ['titel' => 'Bis Ende', 'beginn' => "$tag 16:00", 'serie' => 'woechentlich', 'serie_bis' => $ende])];
$r = $agent->frage('Jede Woche bis dahin');
pruefe(str_contains($r['freigabe']['beschreibung'], 'bis ' . datumDe($ende)), 'Freigabe nennt das Serienende');
$antworten = [$fertig];
$agent->entscheiden($r['freigabe']['token'], true);
$id = $suche('Bis Ende')[0]['termin_id'];
pruefe($chefT->laden($id)['serie_bis'] === $ende, 'Serienende gespeichert');
$agent->ausfuehren('termin_aendern', ['termin_id' => $id, 'serie_bis' => '']);
pruefe($chefT->laden($id)['serie_bis'] === null, 'Serienende lässt sich aufheben');
$antworten = [$werkzeug('termin_anlegen', ['titel' => 'Endlos', 'beginn' => "$tag 17:00", 'serie' => 'taeglich'])];
pruefe(str_contains($agent->frage('Täglich')['freigabe']['beschreibung'], 'ohne Ende'), 'Freigabe sagt „ohne Ende“');
pruefe(isset(((array)AgentTermine::werkzeuge()[1]['input_schema']['properties'])['serie_bis']), 'Werkzeug kennt serie_bis');
$einzel = $chefT->speichern(null, $e('Nur Datum', '13:00'));
$agent->ausfuehren('termin_aendern', ['termin_id' => $einzel, 'beginn' => $neuTag]);
$t = $chefT->laden($einzel);
pruefe($t['start_am'] === "$neuTag 13:00:00" && $t['ende_am'] === "$neuTag 13:45:00" && (int)$t['ganztags'] === 0, 'Nur ein neues Datum: Uhrzeit bleibt');
