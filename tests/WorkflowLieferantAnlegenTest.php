<?php
// Workflow „Rechnung hochladen“: Ein unbekannter Lieferant wird aus den Angaben der KI per Bestätigungsknopf angelegt
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'wf-lief', 'euer');
[$fremd] = testOrg($pdo, 'wf-lief-fremd', 'euer');

$antworten = [];
$aufrufe = 0;
$beiStamm = [];
WorkflowRechnungHochladen::$testModell = new class ($antworten, $aufrufe, $pdo, $org, $beiStamm) implements KiModell {
    public function __construct(private array &$antworten, private int &$aufrufe, private PDO $pdo, private int $org, private array &$beiStamm)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->aufrufe++;
        // Stand der Datenbank in dem Moment, in dem die Stammdaten angefragt werden
        if ($anfrage['tools'][0]['name'] === 'lieferant_speichern') {
            $this->beiStamm = $this->pdo->query("SELECT status, eingabe FROM kbs_workflow_schritte WHERE org_id = {$this->org} AND schritt = 'auslesen' ORDER BY lauf_id DESC LIMIT 1")->fetch();
        }
        $werte = array_shift($this->antworten) ?? throw new RuntimeException('Modell nicht erreichbar');
        return ['content' => [['type' => 'tool_use', 'id' => 't' . $this->aufrufe, 'name' => $anfrage['tools'][0]['name'], 'input' => $werte]], 'stop_reason' => 'tool_use'];
    }
};
Agent::schluesselSpeichern($pdo, $org, 'anthropic', 'test-schluessel-123', 'claude-opus-5-5', bestaetigtVon: 1);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);

$dateien = new EingangsrechnungDateien($pdo, $org);
$wf = new WorkflowRechnungHochladen($pdo, $org);
$lieferanten = new Lieferanten($pdo, $org);
$kontakte = new Kontakte($pdo, $org);
$anzahl = fn(): int => count($kontakte->liste('', 'firma', '', 5000));
$rechnung = fn(string $name): array => ['rechnungsnummer' => 'N-1', 'datum' => '2026-11-05', 'netto' => '100,00', 'ust_satz' => '19', 'brutto' => '119,00', 'iban' => 'DE89370400440532013000', 'lieferant' => $name];
$stamm = ['firmenname' => 'Neu Holz GmbH', 'telefon' => '089 1234', 'strasse' => 'Sägeweg 3', 'plz' => '80331', 'ort' => 'München', 'ust_id' => 'DE123456789'];
$lauf = function (string $inhalt) use ($dateien, $wf, $admin): int {
    return $wf->ausloesen($dateien->speichern($admin, "%PDF-1.4\n$inhalt", "$inhalt.pdf"), $admin);
};

$antworten = [$rechnung('Neu Holz GmbH'), $stamm];
$l1 = $lauf('eins');
$l = $wf->lauf($l1);
pruefe(($l['werte']['lieferant_daten']['ort'] ?? '') === 'München' && $aufrufe === 2, 'Unbekannter Lieferant: Die KI liest auch die Stammdaten');
pruefe($anzahl() === 0, 'Vor dem Klick ist nichts angelegt');
pruefe(($beiStamm['status'] ?? '') === 'erledigt' && (string)($beiStamm['eingabe'] ?? '') !== '', 'Rechnungswerte sind schon gespeichert, wenn die Stammdaten angefragt werden');
pruefe(!str_contains($l['schritte']['auslesen']['meldung'], 'lieferant_daten'), 'Die Meldung nennt keinen internen Schlüssel');
erwarteFehler(fn() => (new WorkflowRechnungHochladen($pdo, $fremd))->lieferantAnlegen($l1, []), 'nicht gefunden', 'Fremde Organisation wird abgelehnt');

$neu = $wf->lieferantAnlegen($l1, ['rechnungsnummer' => 'N-korrigiert', 'firmenname' => 'Aus dem POST']);
$k = $lieferanten->lieferant($neu);
pruefe($k !== null && $k['firmenname'] === 'Neu Holz GmbH' && $k['telefon'] === '089 1234' && $k['strasse'] === 'Sägeweg 3', 'Lieferant mit den gelesenen Stammdaten angelegt');
pruefe((string)($k['iban'] ?? '') === '', 'Die gelesene IBAN wandert nicht still in den Lieferantenstamm');
$l = $wf->lauf($l1);
pruefe((int)$l['eingegeben']['kontakt_id'] === $neu && $l['eingegeben']['rechnungsnummer'] === 'N-korrigiert', 'Vorgewählt, geänderte Rechnungsfelder bleiben');
pruefe($l['status'] === 'zu_pruefen' && $l['schritte']['eintragen']['status'] === 'geplant', 'Noch keine Rechnung eingetragen');
pruefe($wf->lieferantAnlegen($l1, []) === $neu && $anzahl() === 1, 'Zweiter Klick legt keine Dublette an');

// Ein Kunde gleichen Namens bekommt die Rolle
$kunde = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Beides AG', 'kunde' => 1, 'lieferant' => 0]);
$antworten = [$rechnung('Beides AG'), ['firmenname' => 'Beides AG']];
$vorher = $anzahl();
pruefe($wf->lieferantAnlegen($lauf('zwei'), []) === $kunde && $anzahl() === $vorher && $lieferanten->lieferant($kunde) !== null, 'Bestehender Kunde wird Lieferant, kein zweiter Kontakt');

// Bekannter Lieferant: kein zweiter Aufruf
$aufrufe = 0;
$antworten = [$rechnung('Neu Holz GmbH')];
$lauf('drei');
pruefe($aufrufe === 1, 'Bekannter Lieferant: kein zweiter KI-Aufruf');

// Zweiter Aufruf scheitert: Rechnungswerte bleiben, der gelesene Name reicht zum Anlegen
$antworten = [$rechnung('Nur Name KG')];
$l4 = $lauf('vier');
$l = $wf->lauf($l4);
pruefe($l['schritte']['auslesen']['status'] === 'erledigt' && $l['werte']['rechnungsnummer'] === 'N-1' && !isset($l['werte']['lieferant_daten']), 'Scheitern der Stammdaten lässt die Rechnungswerte stehen');
pruefe($lieferanten->lieferant($wf->lieferantAnlegen($l4, []))['firmenname'] === 'Nur Name KG', 'Ohne Stammdaten wird mit dem Namen angelegt');

$wf->ausfuehren($l1, ['kontakt_id' => $neu] + $wf->lauf($l1)['werte'], $admin);
erwarteFehler(fn() => $wf->lieferantAnlegen($l1, []), 'mehr anlegen', 'Erledigter Lauf wird abgelehnt');
// Mitglied mit gesperrter App „Lieferanten“: kein Knopf, und auch ein nachgebauter POST legt nichts an
$pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0, rolle = 'mitglied' WHERE id = $admin");
$antworten = [$rechnung('Gesperrt GmbH'), ['firmenname' => 'Gesperrt GmbH']];
$l5 = $lauf('fuenf');
$seite = function (array $post) use ($org, $admin, $l5): string {
    $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $admin, 'org' => $org, 'seite' => 'workflows/rechnung-hochladen.php', 'get' => ['id' => $l5], 'post' => $post, 'belege' => sys_get_temp_dir()]));
    $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($p);
    unlink($auftrag);
    pruefe(!preg_match('/(Fatal error|Warning:|Deprecated:|Notice:|Uncaught)/', $aus), 'Seite ohne Fehler');
    return $aus;
};
$knopf = 'value="lieferant_anlegen"';
pruefe(str_contains($seite([]), $knopf), 'Mitglied mit App „Lieferanten“ sieht den Knopf');
$pdo->exec("UPDATE kbs_benutzer SET apps_gesperrt = 'lieferanten' WHERE id = $admin");
$html = $seite([]);
pruefe(str_contains($html, 'name="kontakt_id"') && !str_contains($html, $knopf) && !str_contains($html, 'lieferanten/bearbeiten.php'), 'Gesperrt: weder Knopf noch Link zum Anlegen, die Auswahl bleibt');
$vorher = $anzahl();
$aus = $seite(['aktion' => 'lieferant_anlegen']);
pruefe($anzahl() === $vorher && str_contains($aus, 'nicht freigeschaltet'), 'Gesperrt: Ein abgeschicktes „Anlegen“ legt nichts an');
WorkflowRechnungHochladen::$testModell = null;
EingangsrechnungDateien::dateienDerOrganisationLoeschen($org);
