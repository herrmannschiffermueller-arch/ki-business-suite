<?php
// Feste Anlässe der Bestandskunden-Kampagne und strenge Anweisung an den KI-Agenten
$pdo = Db::get();
$erster = fn(string $branche, int $monat): string => (string)array_key_first(MarketingAnlaesse::fuer($branche, $monat));
pruefe($erster('Handwerk – Sanitär/Heizung', 9) === 'heizung_wartung', 'September: Heizungswartung zuerst');
pruefe($erster('Handwerk – Sanitär/Heizung', 3) === 'bad', 'März: Bad zuerst');
pruefe(array_keys(MarketingAnlaesse::fuer('Handwerk – Sanitär/Heizung', 3)) === ['bad', 'heizung_wartung', 'neutral'], 'Unpassende Jahreszeit steht hinten, neutral zuletzt');
pruefe($erster('Handwerk – Elektro', 10) === 'beleuchtung' && $erster('Handwerk – Elektro', 5) === 'elektroanlage', 'Elektro: Beleuchtung nur im Herbst vorn');
pruefe($erster('Handwerk – Maler', 1) === 'innenraeume' && $erster('Handwerk – Maler', 2) === 'fassade', 'Maler: Jahreswechsel richtig');
pruefe($erster('Handwerk – Schreiner', 4) === 'holz_aussen' && $erster('Handwerk – Kfz', 6) === 'urlaubscheck', 'Schreiner und Kfz');
foreach (['Handwerk – Bäcker', 'Handwerk – Sonstiges Handwerk', 'Steuerberater', 'Klempnerei Alt', ''] as $b) {
    pruefe(array_keys(MarketingAnlaesse::fuer($b, 5)) === ['neutral'], "Neutral für „{$b}“");
}
$alle = MarketingAnlaesse::ANLAESSE;
pruefe(count($alle) === 13, 'Zwölf Anlässe und die neutrale Fassung');
foreach ($alle as $schluessel => $a) {
    pruefe($schluessel === 'neutral' || in_array($a['branche'], Branchen::werte(), true), "$schluessel: Branche gibt es in der Auswahl");
    pruefe(str_starts_with($a['text'], "{anrede},\n\n") && strlen($schluessel) <= 40, "$schluessel: beginnt mit der Anrede");
    preg_match_all('/\{\w+\}|\[\w+\]/u', $a['betreff'] . $a['text'], $m);
    pruefe(array_diff($m[0], array_keys(Marketing::PLATZHALTER), $schluessel === 'neutral' ? [MarketingAnlaesse::LUECKE] : []) === [], "$schluessel: nur bekannte Platzhalter");
}
pruefe(str_contains($alle['neutral']['text'], MarketingAnlaesse::LUECKE), 'Neutrale Fassung hat eine Lücke für den Anlass');
pruefe(MarketingAnlaesse::nach('bad')['name'] === 'Badmodernisierung' && MarketingAnlaesse::nach('gibtsnicht') === null, 'Anlass nach Schlüssel');

// Anweisung an den KI-Agenten
[$o, $u] = testOrg($pdo, 'anlass-ki');
$anfragen = [];
$modell = new class ($anfragen) implements KiModell {
    public function __construct(private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return ['content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'entwurf_speichern', 'input' => ['betreff' => 'B', 'text' => 'T']]], 'stop_reason' => 'tool_use'];
    }
};
Agent::schluesselSpeichern($pdo, $o, 'bedrock', 'test-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$o]);
$agent = new MarketingAgent($pdo, $o, $u, $modell);
$kampagne = ['name' => 'K', 'briefing' => 'Kunden ansprechen', 'betreff_vorlage' => 'Neues Bad?', 'text_vorlage' => "{anrede},\n\neigene Änderung am Text.", 'anlass' => 'bad'];
$empfaenger = ['name' => 'Eva', 'kontakt_id' => 0];
$platz = ['{firma}' => '', '{position}' => '', '{anrede}' => 'Guten Tag Eva'];
$agent->entwurf($kampagne, $empfaenger, $platz);
$auftrag = $anfragen[0]['messages'][0]['content'][0]['text'];
foreach (['Kernaussage, die inhaltlich unverändert bleibt', 'eigene Änderung am Text', 'Nenne keine Pflichten, Fristen, Preise, Rabatte oder Mängel', 'nicht, dass du Daten ausgewertet hast'] as $satz) {
    pruefe(str_contains($auftrag, $satz), "Mit Anlass: „{$satz}“");
}
pruefe(!str_contains($auftrag, 'Orientiere dich'), 'Mit Anlass: keine lose Orientierung an der Vorlage');
$agent->entwurf(['anlass' => ''] + $kampagne, $empfaenger, $platz);
$ohne = $anfragen[1]['messages'][0]['content'][0]['text'];
pruefe(str_contains($ohne, "\n\nOrientiere dich an dieser Vorlage (Platzhalter durch echte Angaben ersetzen):\nBetreff: Neues Bad?") && !str_contains($ohne, 'Kernaussage'), 'Ohne Anlass bleibt die Anweisung wie bisher');
$agent->entwurf(['text_vorlage' => ' '] + $kampagne, $empfaenger, $platz);
$leer = $anfragen[2]['messages'][0]['content'][0]['text'];
pruefe(str_contains($leer, 'Nenne keine Pflichten, Fristen, Preise'), 'Auch ohne Vorlagentext gelten die Verbote');
erwarteFehler(fn() => $agent->vorlage($kampagne, false), 'Anlass', 'Mit Anlass schreibt die KI keine neue Vorlage');
