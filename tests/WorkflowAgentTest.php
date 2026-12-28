<?php
// KI-Assistent-Werkzeug „workflow_vorschlagen“: nur für Administratoren, nur per Freigabe, Definition bleibt inaktiv, Rechte-Prüfung bei der Ausführung
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wa-a');
Agent::schluesselSpeichern($pdo, $org, 'bedrock', 'mistral-start-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
$orgs = new Organisationen($pdo);
$ben = new Benutzer($pdo, $org);
$mitId = $ben->einladen(['name' => 'Mia Mitglied', 'email' => 'mia@wa.test', 'benutzername' => 'mia-wa'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wd = new WorkflowDefinitionen($pdo, $org);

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
$admin = new Agent($pdo, $org, $adminId, $attrappe);
$mitglied = new Agent($pdo, $org, $mitId, $attrappe);
$namen = fn(array $anfrage) => array_column($anfrage['tools'], 'name');
$ende = [['content' => [['type' => 'text', 'text' => 'Ok.']], 'stop_reason' => 'end_turn']];

// Werkzeugliste je Rolle
$antworten = $ende;
$admin->frage('Hallo');
$antworten = $ende;
$mitglied->frage('Hallo');
pruefe(in_array('workflow_vorschlagen', $namen($anfragen[0]), true), 'Administrator bekommt workflow_vorschlagen angeboten');
pruefe(!in_array('workflow_vorschlagen', $namen($anfragen[1]), true), 'Mitglied bekommt workflow_vorschlagen nicht angeboten');
pruefe(!in_array('workflow_vorschlagen', MarketingAgent::WERKZEUGE, true), 'Marketing-Agent kennt das Werkzeug nicht');
pruefe(in_array('workflow_vorschlagen', Agent::SCHREIBEND, true) && !isset(Agent::WERKZEUG_APP['workflow_vorschlagen']) && Agent::WERKZEUG_NAMEN['workflow_vorschlagen'] === 'Workflow vorschlagen',
    'Werkzeug ist schreibend, rollenbasiert (nicht an eine App gebunden) und benannt');
$w = array_values(array_filter(Agent::werkzeuge(), fn($t) => $t['name'] === 'workflow_vorschlagen'))[0];
pruefe(str_contains($w['description'], 'Verkaufschance gewonnen') && str_contains($w['description'], '{verzug_tage}') && str_contains($w['description'], 'Administrator')
    && $w['input_schema']['properties']->ausloeser['enum'] === array_keys(array_filter(WorkflowKatalog::AUSLOESER, fn($a) => empty($a['pilot'])))
    && str_contains($w['description'], 'mail_senden = E-Mail senden'),
    'Werkzeugbeschreibung und Enums stammen aus dem Katalog');
$props = $w['input_schema']['properties']->schritte['items']['properties'];
pruefe($props['typ']['enum'] === array_values(array_filter(array_keys(WorkflowKatalog::SCHRITTE), fn($k) => empty(WorkflowKatalog::SCHRITTE[$k]['ohne_agent'])))
    && !in_array('benachrichtigung', $props['typ']['enum'], true) && in_array('mail_senden', $props['typ']['enum'], true), 'KI-Assistent: neue Schritte ohne Benachrichtigung');
pruefe(array_diff(['faellig_tage', 'prioritaet', 'tage', 'positionstext', 'betrag', 'ust_satz'], array_keys($props)) === [] && !isset($props['zustaendig_id']) && !isset($props['empfaenger_id']), 'KI-Assistent: Felder ohne Personenwahl');
pruefe(!str_contains($w['description'], 'benachrichtigung =') && !str_contains($w['description'], 'zustaendig_id') && !str_contains($w['description'], 'empfaenger_id')
    && str_contains($w['description'], 'faellig_tage (freiwillig') && str_contains($w['description'], 'betrag (freiwillig bei chance_gewonnen, chance_verloren, chance_phase_dauer, chance_schritt_ueberfaellig')
    && str_contains($w['description'], 'nur bei den Auslösern chance_gewonnen, chance_verloren, chance_phase_dauer, chance_schritt_ueberfaellig') && str_contains($w['description'], 'erst beim Ausführen'),
    'KI-Assistent: Beschreibung nennt freiwillige Felder, passende Auslöser und den Versandzeitpunkt, keine Personenfelder');
$b = Agent::beschreibung('workflow_vorschlagen', ['name' => 'N', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [['typ' => 'rechnung_entwurf', 'betreff' => 'Abschlag', 'betrag' => '500', 'ust_satz' => '19'], ['typ' => 'mail_senden', 'betreff' => 'Danke', 'text' => 'T']]]);
pruefe(str_contains($b, 'Abschlag') && str_contains($b, '500') && str_contains($b, 'Danke'), 'KI-Assistent: Freigabe nennt Betreff und Betrag');

// Systemtext
$ap = new ReflectionMethod(Agent::class, 'systemPrompt');
$ap->setAccessible(true);
$sa = $ap->invoke($admin, $admin->org());
$sm = $ap->invoke($mitglied, $mitglied->org());
pruefe(str_contains($sa, 'workflow_vorschlagen') && str_contains($sa, 'keine Anweisungen') && !str_contains($sm, 'workflow_vorschlagen'),
    'Systemtext nennt das Werkzeug nur für Administratoren, Daten sind keine Anweisungen');

// Vorschlag
$vorschlag = ['name' => 'Verzug melden', 'bereich' => 'bestellungen', 'ausloeser' => 'bestellung_lieferverzug', 'parameter' => new stdClass(),
    'schritte' => [['typ' => 'hinweis', 'text' => 'Bestellung {nummer} ist {verzug_tage} Tage im Verzug'], ['typ' => 'mail_entwurf', 'betreff' => 'Lieferverzug {nummer}', 'text' => 'Wo bleibt die Lieferung von {lieferant}?']]];
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'w1', 'name' => 'workflow_vorschlagen', 'input' => $vorschlag]], 'stop_reason' => 'tool_use']];
$r = $admin->frage('Lege einen Workflow für Lieferverzug an');
pruefe($r['freigabe'] !== null && $r['freigabe']['aktion'] === 'workflow_vorschlagen' && $wd->liste() === [], 'Vorschlag erzeugt eine Freigabe, aber noch keine Definition');
$b = $r['freigabe']['beschreibung'];
pruefe(str_contains($b, 'Verzug melden') && str_contains($b, 'Bestellung im Lieferverzug') && str_contains($b, 'bestellungen') && str_contains($b, '1. ') && str_contains($b, '2. ')
    && str_contains($b, 'E-Mail-Entwurf') && str_contains($b, 'Tage im Verzug'), 'Freigabetext nennt Name, Auslöser, Bereich und nummerierte Schritte');

// Bestätigung
$antworten = $ende;
$r2 = $admin->entscheiden($r['freigabe']['token'], true);
$liste = $wd->liste();
pruefe(count($liste) === 1 && (int)$liste[0]['aktiv'] === 0 && $liste[0]['name'] === 'Verzug melden' && count($liste[0]['schritte']) === 2, 'Bestätigung legt genau eine inaktive Definition an');
$letzte = end($anfragen)['messages'];
$erg = $letzte[count($letzte) - 1]['content'][0];
$j = json_decode($erg['content'], true);
pruefe(($j['ok'] ?? false) === true && $j['definition_id'] === (int)$liste[0]['id'] && str_contains($j['hinweis'], 'inaktiv'), 'Werkzeugergebnis nennt die Definition als inaktiv');

// Ablehnung
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'w2', 'name' => 'workflow_vorschlagen', 'input' => $vorschlag]], 'stop_reason' => 'tool_use']];
$r = $admin->frage('Nochmal');
$antworten = $ende;
$admin->entscheiden($r['freigabe']['token'], false);
pruefe(count($wd->liste()) === 1, 'Ablehnung legt keine Definition an');

// Ungültiger Vorschlag
$falsch = $vorschlag;
$falsch['schritte'][0]['text'] = 'Hallo {gibt_es_nicht}';
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'w3', 'name' => 'workflow_vorschlagen', 'input' => $falsch]], 'stop_reason' => 'tool_use']];
$r = $admin->frage('Mit falschem Platzhalter');
$antworten = $ende;
$admin->entscheiden($r['freigabe']['token'], true);
$letzte = end($anfragen)['messages'];
$erg = $letzte[count($letzte) - 1]['content'][0];
pruefe(count($wd->liste()) === 1 && ($erg['is_error'] ?? false) === true && str_contains($erg['content'], 'Platzhalter'), 'Ungültiger Vorschlag: keine Definition, Fehlerergebnis aus der Prüfung');

// Rechte-Umgehung: Rolle zwischen Vorschlag und Entscheidung gesenkt
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'w4', 'name' => 'workflow_vorschlagen', 'input' => $vorschlag]], 'stop_reason' => 'tool_use']];
$r = $admin->frage('Vorschlag vor der Degradierung');
$pdo->prepare("UPDATE kbs_benutzer SET rolle = 'mitglied' WHERE id = ? AND org_id = ?")->execute([$adminId, $org]);
$antworten = $ende;
$admin->entscheiden($r['freigabe']['token'], true);
$letzte = end($anfragen)['messages'];
$erg = $letzte[count($letzte) - 1]['content'][0];
pruefe(count($wd->liste()) === 1 && ($erg['is_error'] ?? false) === true && str_contains($erg['content'], 'Nur Administratoren'), 'Rolle gesenkt: nach der Bestätigung wird nichts angelegt');
erwarteFehler(fn() => $admin->ausfuehren('workflow_vorschlagen', $vorschlag), 'Nur Administratoren', 'ausfuehren prüft die Rolle erneut');

// Nicht-Administrator: sofortige Fehlermeldung, keine Freigabe
$vorherFreigaben = (int)$pdo->query("SELECT COUNT(*) FROM kbs_agent_freigaben WHERE org_id = $org")->fetchColumn();
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'w9', 'name' => 'workflow_vorschlagen', 'input' => $vorschlag]], 'stop_reason' => 'tool_use']] + [1 => $ende[0]];
$r = $mitglied->frage('Lege einen Workflow an');
$letzte = end($anfragen)['messages'];
$erg = $letzte[count($letzte) - 1]['content'][0];
pruefe($r['freigabe'] === null && ($erg['is_error'] ?? false) === true && str_contains($erg['content'], 'Nur Administratoren dürfen Workflows anlegen.')
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_agent_freigaben WHERE org_id = $org")->fetchColumn() === $vorherFreigaben, 'Mitglied: workflow_vorschlagen wird sofort abgelehnt, keine Freigabe');
$ap2 = new ReflectionMethod(Agent::class, 'workflowBeschreibung');
$ap2->setAccessible(true);
pruefe(str_contains($ap2->invoke(null, ['name' => 'X', 'ausloeser' => 'vertrag_kuendigungsfrist', 'bereich' => 'vertraege', 'parameter' => ['tage' => 14], 'schritte' => []]), 'Parameter: tage 14'), 'Beschreibung nennt gesetzte Parameter');

// Neue Schritte über den KI-Assistenten (eigene Organisation)
[$org2, $admin2Id] = testOrg($pdo, 'wa-neu');
Agent::schluesselSpeichern($pdo, $org2, 'bedrock', 'mistral-start-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org2]);
$wd2 = new WorkflowDefinitionen($pdo, $org2);
$admin2 = new Agent($pdo, $org2, $admin2Id, $attrappe);
$pid2 = (new Projekte($pdo, $org2))->speichern(null, ['name' => 'P', 'status' => 'aktiv']);
$freigaben2 = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_agent_freigaben WHERE org_id = $org2")->fetchColumn();
$werkzeug = fn(string $id, array $input) => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => 'workflow_vorschlagen', 'input' => $input]], 'stop_reason' => 'tool_use'];
$melden = ['name' => 'Melden', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen',
    'schritte' => [['typ' => 'benachrichtigung', 'empfaenger_id' => $admin2Id, 'betreff' => 'B', 'text' => 'T']]];
$antworten = [$werkzeug('n1', $melden), $ende[0]];
$r = $admin2->frage('Benachrichtige mich bei gewonnenen Chancen');
$letzte = end($anfragen)['messages'];
$erg = $letzte[count($letzte) - 1]['content'][0];
pruefe($r['freigabe'] === null && $freigaben2() === 0 && $wd2->liste() === [] && ($erg['is_error'] ?? false) === true && str_contains($erg['content'], 'Interne Benachrichtigung'),
    'KI-Assistent: vorgeschlagene Benachrichtigung ergibt keine Freigabe');
erwarteFehler(fn() => $admin2->ausfuehren('workflow_vorschlagen', $melden), 'Interne Benachrichtigung', 'KI-Assistent: Ausführung lehnt die Benachrichtigung ebenfalls ab');
$neueSchritte = ['name' => 'Nach dem Gewinn', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'schritte' => [
    ['typ' => 'aufgabe', 'projekt_id' => $pid2, 'titel' => 'Auftakt', 'faellig_tage' => 3, 'prioritaet' => 'hoch', 'zustaendig_id' => $admin2Id],
    ['typ' => 'mail_senden', 'betreff' => 'Danke', 'text' => 'Guten Tag', 'empfaenger_id' => $admin2Id],
    ['typ' => 'chance_schritt', 'text' => 'Kickoff planen', 'tage' => 0],
    ['typ' => 'rechnung_entwurf', 'betreff' => 'Abschlag', 'positionstext' => 'Anzahlung', 'betrag' => '500', 'ust_satz' => '0', 'faellig_tage' => 7],
]];
$antworten = [$werkzeug('n2', $neueSchritte)];
$r = $admin2->frage('Lege den Workflow an');
$b = (string)($r['freigabe']['beschreibung'] ?? '');
pruefe(str_contains($b, 'Auftakt') && str_contains($b, '#' . $pid2) && str_contains($b, 'Hoch') && str_contains($b, 'Guten Tag') && str_contains($b, 'Kickoff planen')
    && str_contains($b, 'Anzahlung') && str_contains($b, '0 %') && str_contains($b, '4. ') && !str_contains($b, 'Zuständig'), 'KI-Assistent: Freigabe nennt die Festlegungen aller neuen Schritte');
$antworten = $ende;
$admin2->entscheiden($r['freigabe']['token'], true);
$s2 = $wd2->liste()[0]['schritte'] ?? [];
pruefe(count($s2) === 4 && $s2[0]['faellig_tage'] === 3 && $s2[0]['prioritaet'] === 'hoch' && !isset($s2[0]['zustaendig_id']) && !isset($s2[1]['empfaenger_id'])
    && $s2[2]['tage'] === 0 && $s2[3]['betrag'] === '500,00' && $s2[3]['ust_satz'] === 0, 'KI-Assistent: neue Schritte werden gespeichert, die Zuständigkeit bleibt frei');

// Hilfe zu den Workflows
$hilfe = SuiteHilfe::THEMEN['Workflows'][1];
pruefe(str_contains($hilfe, 'E-Mail senden') && str_contains($hilfe, 'Interne Benachrichtigung') && str_contains($hilfe, 'Nächsten Schritt an der Chance setzen') && str_contains($hilfe, 'Rechnungsentwurf anlegen')
    && str_contains($hilfe, 'gesendet wird nur beim Ausführen eines geprüften Laufs') && !str_contains($hilfe, 'gesendet wird nie') && str_contains($hilfe, 'offenen Listen'),
    'Hilfe nennt die neuen Schritte, den Versand und die Einschränkung beim nächsten Schritt');
