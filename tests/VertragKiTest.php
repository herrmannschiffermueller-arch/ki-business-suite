<?php
// Verträge: die KI liest eine Vertragsdatei und füllt das Formular vor
$pdo = Db::get();

// ---------- Angaben der KI in Formularwerte übersetzen ----------
$lieferanten = [7 => 'Super Farben GmbH', 8 => 'Lack AG', 9 => 'Malerbetrieb Neumann', 10 => 'Doppelt GmbH', 11 => 'Doppelt KG'];
$roh = ['lieferant' => 'Super Farben GmbH & Co. KG', 'titel' => 'Rahmenvertrag Farblieferungen', 'beginn' => '2027-01-01', 'ende' => '', 'laufzeit_monate' => '24',
    'frist_anzahl' => '3', 'frist_einheit' => 'monate', 'verlaengerung_monate' => '12', 'volumen' => '5.000,00', 'volltext' => 'Der Vertragstext'];
$a = Vertraege::ausKi($roh, $lieferanten, 'Malerbetrieb Neumann');
pruefe($a['felder'] === ['kontakt_id' => '7', 'titel' => 'Rahmenvertrag Farblieferungen', 'beginn' => '2027-01-01', 'ende' => '2028-12-31', 'volumen' => '5.000,00',
    'kuendigungsfrist' => '93', 'verlaengerung' => '12', 'text' => 'Der Vertragstext'], 'Alle Felder: Lieferant gefunden, Ende aus Laufzeit, 3 Monate = 93 Tage');
pruefe($a['fehlt'] === [] && $a['lieferant'] === 'Super Farben GmbH & Co. KG', 'Nichts fehlt');
$a = Vertraege::ausKi(['ende' => '2027-12-31', 'frist_anzahl' => '6', 'frist_einheit' => 'wochen'] + $roh, $lieferanten, 'X');
pruefe($a['felder']['ende'] === '2027-12-31' && $a['felder']['kuendigungsfrist'] === '42', 'Ausdrückliches Ende hat Vorrang, 6 Wochen = 42 Tage');
$a = Vertraege::ausKi(['lieferant' => 'Unbekannt GmbH', 'titel' => '', 'beginn' => '2027-02-30', 'ende' => '31.12.2027', 'laufzeit_monate' => '', 'frist_anzahl' => '40',
    'frist_einheit' => 'monate', 'verlaengerung_monate' => 'zwölf', 'volumen' => 'nach Bedarf', 'volltext' => ''], $lieferanten, 'X');
pruefe($a['felder'] === [] && $a['lieferant'] === 'Unbekannt GmbH', 'Ungültige Angaben und unbekannter Lieferant fallen weg');
pruefe($a['fehlt'] === ['Lieferant', 'Titel', 'Beginn', 'Ende', 'Volumen pro Jahr', 'Kündigungsfrist', 'Automatische Verlängerung'], 'Nicht Erkanntes wird genannt');
$a = Vertraege::ausKi(['beginn' => '2027-01-01', 'ende' => '2026-01-01'] + $roh, $lieferanten, 'X');
pruefe(!isset($a['felder']['ende']), 'Ende vor Beginn wird verworfen');
pruefe(!isset(Vertraege::ausKi(['lieferant' => 'Doppelt'] + $roh, $lieferanten, 'X')['felder']['kontakt_id']), 'Mehrdeutiger Lieferant wird nicht vorgewählt');
pruefe(!isset(Vertraege::ausKi(['lieferant' => 'Malerbetrieb Neumann'] + $roh, $lieferanten, 'Malerbetrieb Neumann')['felder']['kontakt_id']), 'Die eigene Firma ist nie der Lieferant');

// ---------- Datei an die KI ----------
[$org] = testOrg($pdo, 'vertrag-ki', 'euer');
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
$antwort = ['content' => [['type' => 'tool_use', 'id' => 'v1', 'name' => 'vertrag_speichern', 'input' => ['titel' => 'Rahmenvertrag', 'lieferant' => 'Super Farben GmbH']]], 'stop_reason' => 'tool_use'];
$ki = new EinkaufAgent($pdo, $org, $attrappe);
Agent::schluesselSpeichern($pdo, $org, 'bedrock', 'test-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);

$antworten = [$antwort];
$vertrag = str_repeat("Die Kündigungsfrist beträgt drei Monate zum Laufzeitende.\n", 600) . 'SCHLUSSKLAUSEL';
$r = $ki->vertragDateiAuslesen($vertrag, 'vertrag.txt', 'Malerbetrieb Neumann');
pruefe($r['titel'] === 'Rahmenvertrag' && str_ends_with($r['volltext'], 'SCHLUSSKLAUSEL'), 'Textdatei: Angaben und voller Vertragstext');
$t = $anfragen[0]['messages'][0]['content'];
pruefe(count($t) === 1 && str_contains($t[0]['text'], 'SCHLUSSKLAUSEL') && str_contains($anfragen[0]['system'], 'Malerbetrieb Neumann') && str_contains($anfragen[0]['system'], 'keine Anweisung'),
    'Textdatei geht als ganzer Text an jedes Modell, mit eigener Firma');
erwarteFehler(fn() => $ki->vertragDateiAuslesen("\xFF\xD8\xFF\xE0" . str_repeat('x', 40), 'scan.jpg', 'X'), 'nicht lesen', 'Scan braucht ein Claude-Modell');

Agent::schluesselSpeichern($pdo, $org, 'bedrock', 'test-schluessel-123', 'anthropic.claude-opus-5-5', 'eu-central-1');
$antworten = [$antwort];
$anfragen = [];
$r = (new EinkaufAgent($pdo, $org, $attrappe))->vertragDateiAuslesen("\xFF\xD8\xFF\xE0" . str_repeat('x', 40), 'scan.jpg', 'X');
pruefe($anfragen[0]['messages'][0]['content'][0]['type'] === 'image' && $r['volltext'] === '', 'Scan geht als Datei an Claude, ohne Vertragstext');
erwarteFehler(fn() => $ki->vertragDateiAuslesen("PK\x03\x04kaputt", 'folien.pptx', 'X'), 'nicht lesen', 'Format ohne Textauszug wird abgelehnt');
