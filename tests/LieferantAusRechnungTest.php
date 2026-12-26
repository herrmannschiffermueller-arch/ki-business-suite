<?php
// Neuer Lieferant aus einer Rechnung: Auslesen der Stammdaten mit der KI (Attrappe), Bereinigen, Dublettenhinweis
$pdo = Db::get();
[$org] = testOrg($pdo, 'liefre', 'euer');
Agent::schluesselSpeichern($pdo, $org, 'anthropic', 'test-schluessel-123', 'claude-opus-5-5', bestaetigtVon: 1);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
// Der Schlüssel gilt als geprüft: kein Aufruf beim Anbieter im Test
$pdo->prepare("UPDATE kbs_agent_zugaenge SET abgelehnt = 0, pruefen_ab = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE org_id = ?")->execute([$org]);
$pdf = "%PDF-1.4\n%%EOF";

$modell = new class implements KiModell {
    public array $antwort = [];
    public array $anfrage = [];

    public function nachricht(array $anfrage): array
    {
        $this->anfrage = $anfrage;
        return ['content' => [['type' => 'tool_use', 'id' => 'l1', 'name' => 'lieferant_speichern', 'input' => $this->antwort]], 'stop_reason' => 'tool_use'];
    }
};
$agent = new EinkaufAgent($pdo, $org, $modell);
$modell->antwort = ['firmenname' => ' Holz Huber GmbH ', 'email' => 'info@huber.test', 'telefon' => '089 1234', 'fax' => '089 1235', 'strasse' => 'Sägeweg 3', 'plz' => '80331',
    'ort' => 'München', 'land' => 'Deutschland', 'website' => 'www.huber.test', 'ust_id' => 'DE123456789', 'lieferantennummer' => 'LI-9999-1999'];
$w = $agent->lieferantDateiAuslesen($pdf, 'application/pdf');
pruefe($w === ['firmenname' => 'Holz Huber GmbH', 'email' => 'info@huber.test', 'telefon' => '089 1234', 'fax' => '089 1235', 'strasse' => 'Sägeweg 3', 'plz' => '80331',
    'ort' => 'München', 'land' => 'Deutschland', 'website' => 'www.huber.test', 'ust_id' => 'DE123456789'], 'Stammdaten des Rechnungsstellers übernommen, fremde Schlüssel nicht');
$inhalt = $modell->anfrage['messages'][0]['content'];
pruefe($inhalt[0]['type'] === 'document' && base64_decode($inhalt[0]['source']['data']) === $pdf, 'Die Datei geht als Dokument an das Modell');

$modell->antwort = ['firmenname' => str_repeat('A', 300), 'email' => 'keine-adresse', 'land' => 'Atlantis', 'plz' => '1234567890123', 'ort' => ''];
$w = $agent->lieferantDateiAuslesen('bild', 'image/png');
pruefe(mb_strlen($w['firmenname']) === 150 && mb_strlen($w['plz']) === 10 && !isset($w['email'], $w['land'], $w['ort']), 'Kürzen auf Feldlänge; ungültige E-Mail, unbekanntes Land und Leeres fallen weg');

$modell->antwort = ['firmenname' => ''];
erwarteFehler(fn() => $agent->lieferantDateiAuslesen($pdf, 'application/pdf'), 'keine Angaben', 'Ohne Ergebnis klare Meldung');
erwarteFehler(fn() => $agent->lieferantDateiAuslesen('x', 'text/plain'), 'nicht lesen', 'Anderes Format abgelehnt');
// Organisation mit einem offenen Modell (kein Dateiunterstützung)
[$orgOffen] = testOrg($pdo, 'liefoffen', 'euer');
Agent::schluesselSpeichern($pdo, $orgOffen, 'bedrock', 'test-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$orgOffen]);
$pdo->prepare("UPDATE kbs_agent_zugaenge SET abgelehnt = 0, pruefen_ab = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE org_id = ?")->execute([$orgOffen]);
erwarteFehler(fn() => (new EinkaufAgent($pdo, $orgOffen))->lieferantDateiAuslesen($pdf, 'application/pdf'), 'Claude-Modell', 'Modell ohne Dateiunterstützung bekommt die Datei nicht');

// ---------- Dublettenhinweis ----------
$l = new Lieferanten($pdo, $org);
$l->anlegen(['firmenname' => 'Holz Huber GmbH & Co. KG', 'ust_id' => 'DE 111 222 333']);
pruefe($l->aehnliche('Holz Huber', '') === ['Holz Huber GmbH & Co. KG'], 'Gleicher Name ohne Rechtsform');
pruefe($l->aehnliche('Ganz Anders', 'de111222333') === ['Holz Huber GmbH & Co. KG'], 'Gleiche USt-IdNr. trotz anderer Schreibweise');
pruefe($l->aehnliche('Ganz Anders', '') === [] && $l->aehnliche('', '') === [], 'Sonst kein Hinweis');
[$fremd] = testOrg($pdo, 'liefre-fremd', 'euer');
pruefe((new Lieferanten($pdo, $fremd))->aehnliche('Holz Huber', 'DE111222333') === [], 'Andere Organisation: kein Treffer');
