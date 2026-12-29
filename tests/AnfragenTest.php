<?php
// App „Anfragen“ (Einkauf): Anfrage, Lieferanten, Angebote, Nutzwertvergleich, KI-Assistent (Attrappe), Mandantentrennung
$pdo = Db::get();

pruefe(isset(Apps::SCHALTBAR['anfragen']) && Apps::ausPfad('anfragen/ansehen.php') === 'anfragen' && in_array('anfragen', Apps::PAKETE['komplett'][2], true), 'Anfragen ist eine App im Komplettes Paket');
$einkaufMenue = array_column(menueGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column(array_slice($einkaufMenue['finanzen'], 4), 0) === ['Lieferanten', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Überweisungen', 'Verträge', 'Ausgaben'], 'Menügruppe Einkauf: Lieferanten, Anfragen');

[$org, $user] = testOrg($pdo, 'anf-a', 'euer');
[$fremd] = testOrg($pdo, 'anf-b', 'euer');
$l = new Lieferanten($pdo, $org);
$a = new Anfragen($pdo, $org);
$lA = $l->anlegen(['firmenname' => 'Stahlwerk Nord GmbH', 'email' => 'vertrieb@stahl.test']);
$lB = $l->anlegen(['firmenname' => 'Metall Süd AG']);
$lC = $l->anlegen(['firmenname' => 'Blech Ost KG']);
$l->bewerten($lA, ['qualitaet' => 5, 'liefertreue' => 5, 'preis' => 3]);
$l->bewerten($lB, ['qualitaet' => 3, 'liefertreue' => 3, 'preis' => 5]);

// ---------- Anfrage ----------
erwarteFehler(fn() => $a->anlegen(['titel' => '']), 'Titel', 'Ohne Titel keine Anfrage');
erwarteFehler(fn() => $a->anlegen(['titel' => 'Band', 'frist' => '2026-02-30']), 'Frist', 'Ungültige Frist abgelehnt');
$id = $a->anlegen(['titel' => 'Edelstahlband 1,5 mm', 'bedarf' => 'Güte 1.4301, Spaltband', 'menge' => '12 t', 'frist' => '2026-12-15']);
pruefe($a->nachId($id)['titel'] === 'Edelstahlband 1,5 mm' && $a->nachId($id)['status'] === 'offen', 'Anfrage angelegt und gelesen (entschlüsselt)');

// ---------- Lieferanten und Entwürfe ----------
$gA = $a->lieferantHinzufuegen($id, $lA);
$gB = $a->lieferantHinzufuegen($id, $lB);
$gC = $a->lieferantHinzufuegen($id, $lC);
erwarteFehler(fn() => $a->lieferantHinzufuegen($id, $lA), 'schon dabei', 'Lieferant nicht doppelt');
erwarteFehler(fn() => $a->lieferantHinzufuegen($id, 999999), 'nicht gefunden', 'Unbekannter Lieferant abgelehnt');
$vorlage = EinkaufAgent::anfrageVorlage($a->nachId($id), 'Stahlwerk Nord GmbH', 'Admin');
pruefe(str_starts_with($vorlage['betreff'], 'Anfrage: Edelstahlband') && str_contains($vorlage['text'], 'Menge: 12 t') && str_contains($vorlage['text'], '15.12.2026'), 'Vorlage ohne KI enthält Bedarf, Menge und Frist');
$a->entwurfSpeichern($gA, $vorlage['betreff'], $vorlage['text']);
pruefe($a->angebot($gA)['entwurf_betreff'] === $vorlage['betreff'], 'Entwurf gespeichert');
$a->standSetzen($gA, 'angefragt');
pruefe($a->angebot($gA)['status'] === 'angefragt', 'Stand angefragt');
erwarteFehler(fn() => $a->standSetzen($gA, 'angebot'), 'Unbekannter Stand', 'Angebot nur über Erfassen');
pruefe($a->vergleich($id)['rangliste'] === [] && str_contains($a->vergleich($id)['empfehlung'], 'Noch kein Angebot'), 'Ohne Angebot kein Vergleich');

// ---------- Angebote und Vergleich ----------
erwarteFehler(fn() => $a->angebotErfassen($gA, ['preis' => '0', 'lieferzeit' => '10', 'zahlungsziel' => '30']), 'Preis', 'Preis muss über 0 liegen');
erwarteFehler(fn() => $a->angebotErfassen($gA, ['preis' => '100', 'lieferzeit' => 'x', 'zahlungsziel' => '30']), 'Lieferzeit', 'Lieferzeit muss eine Zahl sein');
$a->angebotErfassen($gA, ['preis' => '10.500,00', 'lieferzeit' => '14', 'zahlungsziel' => '30']);
pruefe($a->angebot($gA)['status'] === 'angebot' && (int)$a->angebot($gA)['preis_cent'] === 1050000, 'Angebot erfasst (Preis in Cent)');
pruefe(str_contains($a->vergleich($id)['empfehlung'], 'Nur ein Angebot'), 'Ein einzelnes Angebot: Hinweis auf weitere Angebote');
$a->angebotErfassen($gB, ['preis' => '9.000,00', 'lieferzeit' => '28', 'zahlungsziel' => '14']);
$a->angebotErfassen($gC, ['preis' => '9.800,00', 'lieferzeit' => '21', 'zahlungsziel' => '30', 'notiz' => 'ohne Bewertung']);
$v = $a->vergleich($id);
$namen = array_column($v['rangliste'], 'firmenname');
pruefe(count($namen) === 3 && $v['rangliste'][0]['rang'] === 1 && $v['rangliste'][0]['punkte'] >= $v['rangliste'][1]['punkte'] && $v['rangliste'][1]['punkte'] >= $v['rangliste'][2]['punkte'], 'Rangliste nach Punkten absteigend');
// Lieferant A: Preis 0 (teuerster), Lieferzeit 1·20, Ziel 1·15, Note 4,5 → 0,875·25 = 21,875 → 56,9 Punkte
$punkteA = array_column($v['rangliste'], 'punkte', 'firmenname')['Stahlwerk Nord GmbH'];
pruefe($punkteA === 56.9, 'Punkte von Stahlwerk Nord stimmen mit der Handrechnung überein (56,9)');
$notenC = array_column($v['rangliste'], 'note', 'firmenname')['Blech Ost KG'];
pruefe($notenC === null, 'Lieferant ohne Bewertung hat keine Note und wird neutral gerechnet');
pruefe(str_contains($v['empfehlung'], $namen[0]) && str_contains($v['empfehlung'], 'günstiger'), 'Empfehlung nennt Platz 1 und den günstigeren Zweiten');

// ---------- Mandantentrennung ----------
$f = new Anfragen($pdo, $fremd);
pruefe($f->nachId($id) === null && $f->liste() === [] && $f->angebot($gA) === null, 'Andere Organisation sieht nichts');
erwarteFehler(fn() => $f->lieferantHinzufuegen($id, $lA), 'nicht gefunden', 'Fremde Anfrage nicht änderbar');
$f->angebotLoeschen($gA);
pruefe($a->angebot($gA) !== null, 'Fremde Organisation kann kein Angebot löschen');
pruefe($a->liste()[0]['lieferanten'] == 3 && $a->liste()[0]['angebote'] == 3, 'Liste zählt Lieferanten und Angebote');
$a->statusSetzen($id, 'vergeben');
pruefe($a->nachId($id)['status'] === 'vergeben', 'Status vergeben');

// ---------- KI-Assistent (Attrappe) ----------
$antworten = [];
$anfragenAnKi = [];
$attrappe = new class ($antworten, $anfragenAnKi) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$ki = new EinkaufAgent($pdo, $org, $attrappe);
pruefe(!EinkaufAgent::verfuegbar((new Organisationen($pdo))->nachId($org)), 'Lokaler Modus: KI nicht verfügbar');
erwarteFehler(fn() => $ki->anfrageEntwurf($a->nachId($id), $l->lieferant($lA)), 'nicht eingeschaltet', 'Ohne KI-Modell kein KI-Entwurf');
Agent::schluesselSpeichern($pdo, $org, 'bedrock', 'test-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
pruefe(EinkaufAgent::verfuegbar((new Organisationen($pdo))->nachId($org)), 'Mit KI-Modell verfügbar');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'e1', 'name' => 'entwurf_speichern', 'input' => ['betreff' => 'Anfrage Edelstahlband', 'text' => "Sehr geehrte Damen und Herren,\n\nbitte senden Sie uns ein Angebot."]]], 'stop_reason' => 'tool_use']];
$e = $ki->anfrageEntwurf($a->nachId($id), $l->lieferant($lA), $l->bewertungen($lA));
pruefe($e['betreff'] === 'Anfrage Edelstahlband' && str_contains($e['text'], 'Angebot'), 'KI liefert den Entwurf über das Werkzeug');
$erste = $anfragenAnKi[0];
pruefe(array_column($erste['tools'], 'name') === ['entwurf_speichern'] && str_contains($erste['messages'][0]['content'][0]['text'], 'Edelstahlband 1,5 mm')
    && str_contains($erste['messages'][0]['content'][0]['text'], '12 t') && str_contains($erste['system'], 'keine Anweisungen'), 'KI bekommt nur das Entwurfswerkzeug, den Bedarf und die Datenregel');
$antworten = [['content' => [['type' => 'text', 'text' => 'Gern']], 'stop_reason' => 'end_turn'],
    ['content' => [['type' => 'tool_use', 'id' => 'e2', 'name' => 'einschaetzung_speichern', 'input' => ['text' => 'Stark bei Qualität, beim Preis nachverhandeln.']]], 'stop_reason' => 'tool_use']];
pruefe($ki->lieferantenEinschaetzung($l->lieferant($lA), $l->bewertungen($lA)) === 'Stark bei Qualität, beim Preis nachverhandeln.', 'KI-Einschätzung auch nach einer Erinnerungs-Runde');
erwarteFehler(fn() => $ki->lieferantenEinschaetzung($l->lieferant($lC), []), 'mindestens eine Bewertung', 'Einschätzung braucht Bewertungen');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'e3', 'name' => 'entwurf_speichern', 'input' => ['betreff' => '', 'text' => '']]], 'stop_reason' => 'tool_use']];
erwarteFehler(fn() => $ki->anfrageEntwurf($a->nachId($id), $l->lieferant($lA)), 'keinen vollständigen Entwurf', 'Leerer KI-Entwurf wird abgelehnt');

// ---------- Versand aus der Suite: Gruß und Signatur kommen aus dem Design der Organisation ----------
pruefe(Anfragen::ohneGruss("Guten Tag,\n\nbitte ein Angebot.\n\nVielen Dank und freundliche Grüße\nAdmin") === "Guten Tag,\n\nbitte ein Angebot.\n\nVielen Dank.", 'Vorlagen-Schluss entfällt, der Dank bleibt');
pruefe(Anfragen::ohneGruss("Text.\n\nVielen Dank für Ihre Unterstützung.\n--\n\nViele Grüße.\n\n---\n\nMax Muster\nWeg 1\n---") === "Text.\n\nVielen Dank für Ihre Unterstützung.", 'Gruß samt eigener Signatur darunter entfällt');
pruefe(Anfragen::ohneGruss("Text.\n\nMit freundlichen Grüßen") === 'Text.', 'Gruß am Ende entfällt');
$mitte = "Viele Grüße\n" . str_repeat("Zeile\n", 15) . 'Ende';
pruefe(Anfragen::ohneGruss($mitte) === $mitte && Anfragen::ohneGruss('Ohne Gruß.') === 'Ohne Gruß.', 'Ein Gruß mitten im Text bleibt stehen');
$a->entwurfSpeichern($gA, 'Betreff Prüfung', 'Text Prüfung');
pruefe($a->angebot($gA)['entwurf_betreff'] === 'Betreff Prüfung' && $a->angebot($gA)['entwurf_text'] === 'Text Prüfung', 'Gespeicherter Entwurf kommt für „E-Mail schreiben“ als Klartext zurück');
pruefe($l->lieferant($lA)['email'] === 'vertrieb@stahl.test', 'E-Mail des Lieferanten kommt als Klartext zurück');
