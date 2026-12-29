<?php
// KI-Assistent und Überweisungen: nur Administratoren, nur vorbereiten, erst nach Zustimmung und nur mit den bestätigten Angaben
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'agent-ue', 'euer', ['iban' => 'DE89370400440532013000']);
$lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Agentlieferant GmbH', 'iban' => 'DE02500105170137075030']);
$er = new Eingangsrechnungen($pdo, $org);
$id = $er->speichern(null, ['kontakt_id' => $lid, 'rechnungsnummer' => 'AG-1', 'datum' => date('Y-m-d'), 'netto' => '100,00', 'ust_satz' => '19']);
$er->statusSetzen($id, 'geprueft');
$er->statusSetzen($id, 'freigegeben');
$nr = $er->nachId($id)['er_nummer'];
$u = new Ueberweisungen($pdo, $org);
$mitglied = (new Benutzer($pdo, $org))->anlegen(['name' => 'Mitglied', 'email' => 'm@agent-ue.test', 'benutzername' => 'mitglied-ue',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1']);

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
Agent::schluesselSpeichern($pdo, $org, 'anthropic', 'test-schluessel-123', 'claude-opus-5-5', bestaetigtVon: 1);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
$agent = new Agent($pdo, $org, $adminId, $attrappe);
$aufruf = fn(string $werkzeug, array $eingabe, string $rid = 'u1') => ['content' => [['type' => 'tool_use', 'id' => $rid, 'name' => $werkzeug, 'input' => $eingabe]], 'stop_reason' => 'tool_use'];
$fertig = ['content' => [['type' => 'text', 'text' => 'Fertig.']], 'stop_reason' => 'end_turn'];
$rueckgabe = function () use (&$anfragen): array {
    $m = end($anfragen)['messages'];
    return $m[count($m) - 1]['content'][0];
};

$antworten = [$aufruf('ueberweisbare_rechnungen', []), $fertig];
$agent->frage('Was ist zu überweisen?');
$namen = array_column($anfragen[0]['tools'], 'name');
pruefe(in_array('ueberweisbare_rechnungen', $namen, true) && in_array('ueberweisung_vorbereiten', $namen, true), 'Administratoren bekommen beide Werkzeuge');
$liste = (string)$rueckgabe()['content'];
pruefe(str_contains($liste, $nr) && str_contains($liste, 'DE02…5030') && !str_contains($liste, 'DE02500105170137075030'), 'Die Liste nennt die IBAN nur gekürzt');

$antworten = [$aufruf('ueberweisung_vorbereiten', ['er_nummer' => $nr, 'iban' => 'DE02120300000000202051', 'betrag' => '1'])];
$r = $agent->frage('Überweise sie');
$frage = (string)($r['freigabe']['beschreibung'] ?? '');
pruefe($r['freigabe'] !== null && str_contains($frage, 'Agentlieferant GmbH') && str_contains($frage, 'DE02 5001 0517 0137 0750 30') && str_contains($frage, '119,00') && !str_contains($frage, 'DE02 1203'),
    'Die Frage nennt Empfänger, volle IBAN und Betrag; Angaben des Modells zählen nicht');
pruefe($u->fuerRechnung($id) === null, 'Ohne Zustimmung entsteht keine Überweisung');

// Zwischen Frage und Ja ändert sich die IBAN des Lieferanten
(new Lieferanten($pdo, $org))->bearbeiten($lid, ['iban' => 'DE02120300000000202051']);
$antworten = [$aufruf('ueberweisung_vorbereiten', ['er_nummer' => $nr], 'u2')];
$r2 = $agent->entscheiden($r['freigabe']['token'], true);
pruefe($u->fuerRechnung($id) === null && str_contains((string)$rueckgabe()['content'], 'geändert') && $r2['freigabe'] !== null && str_contains($r2['freigabe']['beschreibung'], 'DE02 1203'),
    'Geänderte IBAN: nichts angelegt, neue Frage mit der neuen IBAN');
$antworten = [$fertig];
$agent->entscheiden($r2['freigabe']['token'], true);
$z = $u->fuerRechnung($id);
pruefe($z !== null && $z['iban'] === 'DE02120300000000202051' && $z['status'] === 'offen' && (int)$z['betrag_cent'] === 11900, 'Nach dem Ja ist die Überweisung vorbereitet, nicht ausgeführt');
$ergebnis = (string)$rueckgabe()['content'];
pruefe(str_contains($ergebnis, 'DE02…2051') && !str_contains($ergebnis, 'DE02120300000000202051') && str_contains($ergebnis, 'ueberweisungen.php'), 'Antwort an das Modell: IBAN gekürzt, Verweis auf die Seite');

// Abweichung und Lastschrift stehen in der Frage
$id2 = $er->speichern(null, ['kontakt_id' => $lid, 'rechnungsnummer' => 'AG-2', 'datum' => date('Y-m-d'), 'netto' => '10,00', 'ust_satz' => '19', 'iban' => 'DE02500105170137075030',
    'notiz' => 'Wird per Lastschrift eingezogen – nicht überweisen.']);
$er->statusSetzen($id2, 'geprueft');
$er->statusSetzen($id2, 'freigegeben');
$antworten = [$aufruf('ueberweisung_vorbereiten', ['er_nummer' => $er->nachId($id2)['er_nummer']], 'u3')];
$r = $agent->frage('Und die zweite');
pruefe(str_contains($r['freigabe']['beschreibung'], 'weicht') && str_contains($r['freigabe']['beschreibung'], 'Lastschrift'), 'Abweichende IBAN und Lastschrift werden genannt');
$antworten = [$fertig];
$agent->entscheiden($r['freigabe']['token'], false);
pruefe($u->fuerRechnung($id2) === null, 'Abgelehnt: keine Überweisung');

// Mitglieder: kein Werkzeug angeboten, und ein trotzdem genanntes wird abgewiesen
$anfragen = [];
$antworten = [$aufruf('ueberweisung_vorbereiten', ['er_nummer' => $er->nachId($id2)['er_nummer']], 'u4'), $fertig];
$rm = (new Agent($pdo, $org, $mitglied, $attrappe))->frage('Überweise');
pruefe(!in_array('ueberweisung_vorbereiten', array_column($anfragen[0]['tools'], 'name'), true) && !in_array('ueberweisbare_rechnungen', array_column($anfragen[0]['tools'], 'name'), true), 'Mitglieder bekommen die Werkzeuge nicht');
pruefe($rm['freigabe'] === null && str_contains((string)$rueckgabe()['content'], 'Administrator') && $u->fuerRechnung($id2) === null, 'Ein trotzdem genanntes Werkzeug wird abgewiesen');

// Ohne die App Eingangsrechnungen
$pdo->prepare('UPDATE kbs_organisationen SET apps_aus = ? WHERE id = ?')->execute(['eingangsrechnungen', $org]);
$anfragen = [];
$antworten = [$fertig];
$agent->frage('Hallo');
pruefe(!in_array('ueberweisung_vorbereiten', array_column($anfragen[0]['tools'], 'name'), true), 'Ohne die App keine Werkzeuge');
