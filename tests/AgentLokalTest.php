<?php
// KI-Assistent im lokalen Modus: Standard, Suche ohne KI-Modell, Übersichten, Hilfe, Mandantentrennung, Umschalten
$pdo = Db::get();
[$ol, $ul] = testOrg($pdo, 'lokal-a', 'euer');
[$om] = testOrg($pdo, 'lokal-b', 'euer');
$orgs = new Organisationen($pdo);

pruefe($orgs->nachId($ol)['agent_modus'] === 'lokal', 'Neue Organisationen arbeiten lokal (Standard)');
pruefe(Agent::lokal($orgs->nachId($ol)) && Agent::bereit($orgs->nachId($ol)), 'Lokaler KI-Assistent ist ohne Anbieter bereit');

$k = new Kontakte($pdo, $ol);
$kid = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Atelier Nordlicht UG', 'ort' => 'Rothenburg', 'email' => 'info@nordlicht.test', 'kunde' => 1]);
(new Kontakte($pdo, $om))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Nordlicht Fremdfirma GmbH']);
(new Crm($pdo, $ol))->speichern(null, ['titel' => 'Website-Relaunch Nordlicht', 'kontakt_id' => $kid, 'phase' => 'angebot', 'wert' => '12.500,00', 'naechster_schritt' => 'Angebot nachfassen']);
(new Projekte($pdo, $ol))->speichern(null, ['name' => 'Relaunch Nordlicht', 'status' => 'aktiv', 'kontakt_id' => $kid]);

// Ein KI-Modell darf im lokalen Modus nie angefragt werden
$aufrufe = 0;
$attrappe = new class ($aufrufe) implements KiModell {
    public function __construct(private int &$aufrufe)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->aufrufe++;
        return ['content' => [['type' => 'text', 'text' => 'Modell']], 'stop_reason' => 'end_turn'];
    }
};
$agent = new Agent($pdo, $ol, $ul, $attrappe);

$r = $agent->frage('Was wissen wir über Nordlicht?');
pruefe($aufrufe === 0, 'Lokaler Modus fragt kein KI-Modell an');
pruefe(str_contains($r['antwort'], 'Atelier Nordlicht UG') && str_contains($r['antwort'], 'Website-Relaunch Nordlicht') && str_contains($r['antwort'], 'Relaunch Nordlicht'),
    'Suche findet Kontakt, Verkaufschance und Projekt');
pruefe(!str_contains($r['antwort'], 'Fremdfirma'), 'Lokale Suche sieht keine Daten anderer Organisationen');
pruefe(in_array('Suche', $r['werkzeuge'], true) && $r['freigabe'] === null, 'Antwort nennt die Suche als Quelle, keine Freigabe');
$verlauf = $agent->verlauf();
pruefe(count($verlauf) === 2 && $verlauf[1]['role'] === 'assistant' && Agent::text($verlauf[1]['content']) === $r['antwort'], 'Frage und Antwort stehen im Verlauf');

$r = $agent->frage('Wie steht die Vertriebspipeline?');
pruefe(str_contains($r['antwort'], 'Vertrieb') && str_contains($r['antwort'], 'Angebot') && str_contains($r['antwort'], '12.500,00 €') && str_contains($r['antwort'], 'Angebot nachfassen'),
    'Pipeline-Übersicht mit Phase, Wert und nächstem Schritt');
$r = $agent->frage('Welche Rechnungen sind überfällig?');
pruefe(str_contains($r['antwort'], 'Rechnungen') && str_contains($r['antwort'], 'Keine überfälligen Rechnungen'), 'Rechnungsübersicht ohne überfällige Rechnungen');
$r = $agent->frage('Wie hoch ist der Gewinn in diesem Jahr?');
pruefe(str_contains($r['antwort'], 'FIBU ' . date('Y') . ' (EÜR)') && str_contains($r['antwort'], 'Gewinn'), 'FIBU-Kennzahlen des laufenden Jahres');
$r = $agent->frage('Wie stelle ich eine Rechnung?');
pruefe(str_contains($r['antwort'], '**Rechnungen**') && str_contains($r['antwort'], 'Entwurf') && $r['werkzeuge'] === ['Hilfe zur Suite'], 'Bedienungsfrage geht an die Hilfe zur Suite');
$r = $agent->frage('Zeige laufende Projekte');
pruefe(str_contains($r['antwort'], 'Laufende Projekte') && str_contains($r['antwort'], 'Relaunch Nordlicht'), 'Projektübersicht');
// AGB und AVV: Wortlaut der passenden Paragraphen, ohne Thema das Inhaltsverzeichnis
$r = $agent->frage('Was steht in den AGB zur Kündigung?');
pruefe(str_contains($r['antwort'], 'AGB – § 10 Laufzeit und Kündigung') && str_contains($r['antwort'], Agb::DATEI) && $r['werkzeuge'] === ['AGB und AVV'], 'AGB-Frage: Kündigungsparagraph mit Quelle');
$r = $agent->frage('Welche Unterauftragsverarbeiter nennt die AVV?');
pruefe(str_contains($r['antwort'], 'AVV – ') && str_contains($r['antwort'], 'Unterauftragsverarbeiter') && !str_contains($r['antwort'], 'AGB – '), 'AVV-Frage: nur Abschnitte der AVV');
$r = $agent->frage('Was steht in den AGB?');
pruefe(str_contains($r['antwort'], '§ 1 Geltungsbereich') && str_contains($r['antwort'], '§ 15 Haftung'), 'AGB ohne Thema: Inhaltsverzeichnis');
$r = $agent->frage('AGB § 9');
pruefe(str_contains($r['antwort'], '§ 9 Preisänderungen') && !str_contains($r['antwort'], '§ 2 '), 'Paragraph per Nummer');
$r = $agent->frage('Wie lange ist die Kündigungsfrist?');
pruefe(str_contains($r['antwort'], '§ 10 Laufzeit und Kündigung'), 'Ohne Nennung der AGB: deutlicher Treffer in den AGB statt „nichts gefunden“');
pruefe(SuiteHilfe::suchen('AVV Auftragsverarbeitung')[0]['thema'] === 'AGB und AVV', 'Hilfe kennt AGB und AVV');
pruefe(in_array('rechtstexte', array_column(Agent::werkzeuge(), 'name'), true)
    && str_contains((string)json_decode($agent->ausfuehren('rechtstexte', ['frage' => 'Haftung']), true)[0]['paragraph'], 'Haftung'), 'Werkzeug „rechtstexte“ für den Agenten mit KI-Modell');

$r = $agent->frage('Xylophonquartett');
pruefe(str_contains($r['antwort'], 'nichts gefunden'), 'Ohne Treffer ein klarer Hinweis');
pruefe($aufrufe === 0, 'Auch nach mehreren Fragen kein Modellaufruf');
pruefe(AgentLokal::stichwoerter('Was wissen wir über die Firma Nordlicht?') === ['Firma', 'Nordlicht'], 'Füllwörter werden aus der Frage entfernt');

// Umschalten
erwarteFehler(fn() => Agent::modusSetzen($pdo, $ol, 'ki'), 'zuerst', '„Mit KI-Modell“ erst mit eingerichtetem Anbieter');
erwarteFehler(fn() => Agent::modusSetzen($pdo, $ol, 'egal'), 'wählen', 'Unbekannter Modus abgelehnt');
Agent::schluesselSpeichern($pdo, $ol, 'bedrock', 'lokal-test-schluessel', 'openai.gpt-oss-20b', 'eu-central-1');
pruefe(Agent::lokal($orgs->nachId($ol)), 'Anbieter speichern schaltet nicht von selbst auf KI-Modell um');
Agent::modusSetzen($pdo, $ol, 'ki');
$agentKi = new Agent($pdo, $ol, $ul, $attrappe);
$r = $agentKi->frage('Hallo');
pruefe($r['antwort'] === 'Modell' && $aufrufe === 1, 'Mit KI-Modell antwortet das Modell');
Agent::schluesselEntfernen($pdo, $ol);
pruefe(!Agent::bereit($orgs->nachId($ol)), 'Ohne Schlüssel ist „Mit KI-Modell“ nicht bereit');
Agent::modusSetzen($pdo, $ol, 'lokal');
pruefe(Agent::bereit($orgs->nachId($ol)), 'Zurück auf lokal ist der KI-Assistent wieder bereit');

// Nachrüsten: bestehende Organisationen mit eingerichtetem Anbieter behalten das KI-Modell
[$oalt] = testOrg($pdo, 'lokal-alt');
Agent::schluesselSpeichern($pdo, $oalt, 'bedrock', 'alt-test-schluessel', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->exec('ALTER TABLE kbs_organisationen DROP COLUMN agent_modus');
Db::nachruesten($pdo);
pruefe($orgs->nachId($oalt)['agent_modus'] === 'ki' && $orgs->nachId($om)['agent_modus'] === 'lokal', 'Nachrüsten: eingerichtete Organisationen behalten das KI-Modell, alle anderen lokal');
