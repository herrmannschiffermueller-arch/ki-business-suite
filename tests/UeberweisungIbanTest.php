<?php
// IBAN an Eingangsrechnung und Lieferant: prüfen, speichern, auslesen, aus E-Rechnungen übernehmen
$pdo = Db::get();
[$org] = testOrg($pdo, 'ue-iban', 'euer', ['iban' => 'DE89370400440532013000']);
$lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Iban GmbH']);
$er = new Eingangsrechnungen($pdo, $org);
$d = ['kontakt_id' => $lid, 'datum' => '2026-11-12', 'netto' => '100,00', 'ust_satz' => '19'];
$meldung = function (callable $f): string {
    try {
        $f();
        return '';
    } catch (EingabeFehler $e) {
        return $e->getMessage();
    }
};

$id = $er->speichern(null, $d + ['iban' => 'de02 1203 0000 0000 2020 51']);
pruefe($er->nachId($id)['iban'] === 'DE02120300000000202051', 'IBAN wird normalisiert gespeichert und entschlüsselt gelesen');
pruefe(!str_contains((string)$pdo->query("SELECT HEX(iban) FROM kbs_einkauf_eingangsrechnungen WHERE id = $id")->fetchColumn(), strtoupper(bin2hex('DE02120300000000202051'))), 'IBAN der Rechnung liegt verschlüsselt in der Datenbank');
$er->speichern($id, $d);
pruefe($er->nachId($id)['iban'] === 'DE02120300000000202051', 'Speichern ohne IBAN-Feld behält sie');
$er->speichern($id, $d + ['iban' => '']);
pruefe((string)$er->nachId($id)['iban'] === '', 'Leeres IBAN-Feld entfernt sie');
pruefe(str_contains($meldung(fn() => $er->speichern($id, $d + ['iban' => 'DE02120300000000202052'])), 'IBAN'), 'Falsche Prüfziffer wird abgewiesen');

// Textmuster
$w = Eingangsrechnungen::auslesen("Rechnung Nr. A-1\nIBAN: DE02 1203 0000 0000 2020 51\n");
pruefe(($w['iban'] ?? '') === 'DE02120300000000202051', 'Textmuster liest die IBAN');
$w = Eingangsrechnungen::auslesen("Bank: IBAN DE02 1203 0000 0000 2020 51 BIC BYLADEM1001\n");
pruefe(($w['iban'] ?? '') === 'DE02120300000000202051', 'Ein nachfolgender BIC gehört nicht zur IBAN');
pruefe(!isset(Eingangsrechnungen::auslesen("IBAN: DE02 1203 0000 0000 2020 52\n")['iban']), 'Eine IBAN mit falscher Prüfziffer wird nicht gelesen');

// Eigene IBAN (z. B. beim Lastschrifteinzug auf der Rechnung) nie als Empfänger übernehmen
pruefe($er->fremdeIban('DE89 3704 0044 0532 0130 00') === '', 'Die IBAN der eigenen Organisation wird verworfen');
pruefe($er->fremdeIban('de02 1203 0000 0000 2020 51') === 'DE02120300000000202051' && $er->fremdeIban('Unsinn') === '', 'Fremde IBAN bleibt, Ungültiges fällt weg');

// E-Rechnung
$ueb = new ERechnungUebernahme($pdo, $org);
$euR = fn(array $x = []): array => array_replace(['nummer' => 'RE-77', 'datum' => '2026-12-01', 'faellig' => '2026-12-15', 'leistung' => '2026-11-30',
    'lieferant' => ['name' => 'Muster GmbH', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'land' => 'DE', 'ust_id' => '', 'steuernummer' => '', 'email' => ''],
    'steuer' => [['satz' => 19, 'netto' => 20000, 'ust' => 3800]], 'brutto' => 23800, 'iban' => 'DE02120300000000202051', 'zweck' => '',
    'skonto' => null, 'bedingungen' => '', 'positionen' => [], 'hinweise' => []], $x);
pruefe($ueb->formular($euR())['iban'] === 'DE02120300000000202051', 'E-Rechnung füllt das IBAN-Feld');
pruefe($ueb->formular($euR(['iban' => 'DE89370400440532013000']))['iban'] === '', 'E-Rechnung mit eigener IBAN füllt nichts');

// Lieferant
$kontakte = new Kontakte($pdo, $org);
(new Lieferanten($pdo, $org))->bearbeiten($lid, ['iban' => 'DE02 5001 0517 0137 0750 30']);
pruefe($kontakte->nachId($lid)['iban'] === 'DE02500105170137075030', 'Lieferant speichert die IBAN');
(new Lieferanten($pdo, $org))->bearbeiten($lid, ['firmenname' => 'Iban GmbH & Co']);
pruefe($kontakte->nachId($lid)['iban'] === 'DE02500105170137075030', 'Andere Änderungen behalten sie');
pruefe(str_contains($meldung(fn() => (new Lieferanten($pdo, $org))->bearbeiten($lid, ['iban' => 'DE00123'])), 'IBAN'), 'Lieferant: falsche IBAN wird abgewiesen');

// KI-Ausgabe: fremde IBAN wird normalisiert, die eigene fällt weg
$modell = new class implements KiModell {
    public string $iban = '';

    public function nachricht(array $anfrage): array
    {
        return ['content' => [['type' => 'tool_use', 'id' => 'i1', 'name' => 'rechnung_speichern', 'input' => ['rechnungsnummer' => 'K-1', 'iban' => $this->iban]]], 'stop_reason' => 'tool_use'];
    }
};
Agent::schluesselSpeichern($pdo, $org, 'anthropic', 'test-schluessel-123', 'claude-opus-5-5', bestaetigtVon: 1);
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
$agent = new EinkaufAgent($pdo, $org, $modell);
$modell->iban = 'de02 1203 0000 0000 2020 51';
pruefe(($agent->rechnungAuslesen('Text')['iban'] ?? '') === 'DE02120300000000202051', 'KI-IBAN wird normalisiert übernommen');
$modell->iban = 'DE89370400440532013000';
pruefe(!isset($agent->rechnungAuslesen('Text')['iban']), 'KI-IBAN, die die eigene ist, fällt weg');
