<?php
// Fester Workflow „Rechnung hochladen“: Dateien (Grenzen, Verschlüsselung, Aufräumen), Auslesen mit der KI (Attrappe), Lieferanten-
// Vorschlag, Ausführen (Eintragen, Zuordnen, Archiv), Fehler ohne Nebenwirkung, Verwerfen, Mandantentrennung, Löschen der Rechnung.
$pdo = Db::get();
$ordner = sys_get_temp_dir() . '/kbs-er-dateien-test-' . getmypid();
EingangsrechnungDateien::setzeBasis($ordner);

[$org, $admin] = testOrg($pdo, 'erup', 'euer', ['steuernummer' => '123/456/789']);
[$fremd, $fremdAdmin] = testOrg($pdo, 'erup-fremd', 'euer');
$k = new Kontakte($pdo, $org);
$muster = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Muster Büro GmbH', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'lieferant' => 1, 'email' => 'm@muster.test']);
$k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Andere AG', 'strasse' => 'Weg 2', 'plz' => '91541', 'ort' => 'Rothenburg', 'lieferant' => 1, 'email' => 'a@andere.test']);
$d = new EingangsrechnungDateien($pdo, $org);
$wf = new WorkflowRechnungHochladen($pdo, $org);
$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF GEHEIMER-RECHNUNGSINHALT";

// ---------- Dateien ----------
$f1 = $d->speichern($admin, $pdf, '../../Rechnung 77.pdf');
pruefe($d->info($f1)['name'] === 'Rechnung 77.pdf' && $d->info($f1)['rechnung_id'] === null && $d->lesen($f1)['inhalt'] === $pdf, 'PDF gespeichert, sicherer Name, wieder lesbar');
$platte = glob("$ordner/$org/*.bin") ?: [];
pruefe(count($platte) === 1 && !str_contains((string)file_get_contents($platte[0]), 'GEHEIMER-RECHNUNGSINHALT'), 'Datei liegt verschlüsselt auf der Platte');
pruefe(!str_contains((string)$pdo->query("SELECT HEX(name) FROM kbs_einkauf_er_dateien WHERE id = $f1")->fetchColumn(), strtoupper(bin2hex('Rechnung 77'))), 'Dateiname verschlüsselt in der Datenbank');
erwarteFehler(fn() => $d->speichern($admin, '', 'leer.pdf'), 'leer', 'Leere Datei abgelehnt');
erwarteFehler(fn() => $d->speichern($admin, 'nur Text', 'text.txt'), 'PDF, Bild oder E-Rechnung', 'Anderes Format abgelehnt');
erwarteFehler(fn() => $d->speichern($admin, "%PDF-" . str_repeat('x', EingangsrechnungDateien::MAX_BYTES), 'gross.pdf'), 'zu groß', 'Mehr als 10 MB abgelehnt');
pruefe((new EingangsrechnungDateien($pdo, $fremd))->info($f1) === null, 'Andere Organisation sieht die Datei nicht');
erwarteFehler(fn() => (new EingangsrechnungDateien($pdo, $fremd))->lesen($f1), 'gibt es nicht', 'Fremde Organisation liest nicht');

// ---------- Ohne KI: Lauf entsteht, Auslesen scheitert, Felder von Hand ----------
$lauf = $wf->ausloesen($f1, $admin);
$l = $wf->lauf($lauf);
pruefe($l['status'] === 'zu_pruefen' && $l['schritte']['datei']['status'] === 'erledigt' && $l['schritte']['auslesen']['status'] === 'fehler'
    && str_contains($l['schritte']['auslesen']['meldung'], 'nicht eingeschaltet') && $l['werte'] === [], 'Ohne KI: Lauf offen, Auslesen mit Hinweis gescheitert');
pruefe($wf->ausloesen($f1, $admin) === $lauf, 'Je Datei genau ein Lauf');
pruefe((new WorkflowRechnungHochladen($pdo, $fremd))->lauf($lauf) === null, 'Andere Organisation sieht den Lauf nicht');
pruefe(array_column((new Workflows($pdo, $org))->liste(), 'id') === [], 'Der feste Workflow „Chance gewonnen“ listet diesen Lauf nicht');
pruefe((new Workflows($pdo, $org))->anzahlOffen() === 1, 'Der offene Lauf zählt für den Hinweis im Menü');

// Aufräumen: Die Datei wartet auf einen offenen Lauf und bleibt auch nach einem Tag
$pdo->exec("UPDATE kbs_einkauf_er_dateien SET erstellt_am = NOW() - INTERVAL 30 HOUR WHERE id = $f1");
$lose = $d->speichern($admin, $pdf . 'lose', 'lose.pdf');
$pdo->exec("UPDATE kbs_einkauf_er_dateien SET erstellt_am = NOW() - INTERVAL 30 HOUR WHERE id = $lose");
EingangsrechnungDateien::aufraeumen($pdo);
pruefe($d->info($f1) !== null && $d->info($lose) === null, 'Aufräumen löscht nur freie Dateien ohne offenen Lauf nach einem Tag');

// Eingaben prüfen, bevor etwas geschrieben wird
$voll = ['kontakt_id' => $muster, 'rechnungsnummer' => 'R-77', 'datum' => '2026-11-03', 'faellig' => '2026-11-17', 'netto' => '1.000,00', 'ust_satz' => '19', 'brutto' => '1.190,00', 'skonto_prozent' => '2', 'skonto_tage' => '10'];
erwarteFehler(fn() => $wf->ausfuehren($lauf, ['kontakt_id' => 0] + $voll, $admin), 'Lieferanten', 'Ohne Lieferant keine Eintragung');
erwarteFehler(fn() => $wf->ausfuehren($lauf, ['netto' => '', 'brutto' => ''] + $voll, $admin), 'Bruttobetrag', 'Ohne Betrag keine Eintragung');
$l = $wf->lauf($lauf);
pruefe($l['status'] === 'zu_pruefen' && $l['schritte']['eintragen']['status'] === 'geplant' && $d->info($f1)['rechnung_id'] === null
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_einkauf_eingangsrechnungen WHERE org_id = $org")->fetchColumn() === 0, 'Nach einem Eingabefehler ist nichts geändert');
pruefe($l['eingegeben']['rechnungsnummer'] === 'R-77', 'Die zuletzt abgeschickten Eingaben stehen wieder im Formular');

// ---------- Mit KI (Attrappe) ----------
$antworten = [];
$anfragen = [];
WorkflowRechnungHochladen::$testModell = new class ($antworten, $anfragen) implements KiModell {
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
$f2 = $d->speichern($admin, $pdf . 'zwei', 'zwei.pdf');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'r1', 'name' => 'rechnung_speichern', 'input' => ['rechnungsnummer' => 'R-88', 'datum' => '2026-11-05', 'faellig' => '2026-11-19',
    'netto' => '500,00', 'ust_satz' => '19', 'brutto' => '595,00', 'skonto_prozent' => '', 'skonto_tage' => '', 'lieferant' => 'Muster Büro GmbH & Co. KG']]], 'stop_reason' => 'tool_use']];
$lauf2 = $wf->ausloesen($f2, $admin);
$l = $wf->lauf($lauf2);
pruefe($l['schritte']['auslesen']['status'] === 'erledigt' && $l['werte']['rechnungsnummer'] === 'R-88' && $l['werte']['lieferant'] === 'Muster Büro GmbH & Co. KG', 'KI liest die Eckdaten und den Lieferanten aus der Datei');
$block = $anfragen[0]['messages'][0]['content'][0];
pruefe($block['type'] === 'document' && $block['source']['media_type'] === 'application/pdf' && base64_decode($block['source']['data']) === $pdf . 'zwei', 'Die Datei geht als Dokumentblock an das Modell');
pruefe(array_column($anfragen[0]['tools'], 'name') === ['rechnung_speichern'] && str_contains($anfragen[0]['system'], 'keine Anweisung'), 'KI bekommt nur das Auslesewerkzeug');
pruefe(!str_contains((string)$pdo->query("SELECT HEX(eingabe) FROM kbs_workflow_schritte WHERE lauf_id = $lauf2 AND schritt = 'auslesen'")->fetchColumn(), strtoupper(bin2hex('R-88'))), 'Gelesene Werte verschlüsselt in der Datenbank');
$vorschlag = $wf->lieferanten($l['werte']['lieferant']);
pruefe($vorschlag['vorschlag'] === $muster && count($vorschlag['auswahl']) === 2, 'Lieferant wird trotz Rechtsform-Zusatz erkannt');
pruefe($wf->lieferanten('Völlig Fremd GmbH')['vorschlag'] === 0 && $wf->lieferanten('')['vorschlag'] === 0, 'Unbekannter Name: kein Vorschlag');

// Bild statt PDF
$png = "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32);
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'r2', 'name' => 'rechnung_speichern', 'input' => ['rechnungsnummer' => 'B-1']]], 'stop_reason' => 'tool_use']];
(new EinkaufAgent($pdo, $org, WorkflowRechnungHochladen::$testModell))->rechnungDateiAuslesen($png, 'image/png');
pruefe(($anfragen[1]['messages'][0]['content'][0]['type'] ?? '') === 'image', 'Bilder gehen als Bildblock an das Modell');
erwarteFehler(fn() => (new EinkaufAgent($pdo, $org, new KiClient('mistral', 'https://api.example.test', 'k')))->rechnungDateiAuslesen($pdf, 'application/pdf'), 'Dateien nicht lesen', 'Anbieter ohne Dateiunterstützung: klare Meldung statt erfundener Werte');

// ---------- Ausführen ----------
$w = $wf->lauf($lauf2)['werte'];
$wf->ausfuehren($lauf2, ['kontakt_id' => $muster] + $w, $admin);
$l = $wf->lauf($lauf2);
pruefe($l['status'] === 'erledigt' && $l['schritte']['lieferant']['status'] === 'erledigt' && $l['schritte']['eintragen']['status'] === 'erledigt', 'Lauf erledigt');
$rid = (int)$l['schritte']['eintragen']['verweis_id'];
$er = new Eingangsrechnungen($pdo, $org);
$r = $er->nachId($rid);
pruefe($r !== null && (int)$r['brutto_cent'] === 59500 && (int)$r['kontakt_id'] === $muster && $r['status'] === 'erfasst' && $r['faellig'] === '2026-11-19', 'Eingangsrechnung mit den Werten angelegt');
pruefe($d->info($f2)['rechnung_id'] === $rid && count($d->liste($rid)) === 1, 'Datei gehört jetzt zur Rechnung');
$archiv = Archiv::fuerOrg($pdo, $org);
if ($archiv !== null) {
    $e = $archiv->zuBezug('eingangsrechnung', $rid);
    pruefe(count($e) === 1 && $e[0]['quelle'] === 'eingangsrechnungen' && $e[0]['dokumentart'] === 'buchungsbeleg' && $l['schritte']['archiv']['status'] === 'erledigt', 'Datei im Archiv abgelegt (Buchungsbeleg, Bezug Eingangsrechnung)');
} else {
    pruefe($l['schritte']['archiv']['status'] === 'uebersprungen', 'Ohne Archiv-App wird der Schritt übersprungen');
}
erwarteFehler(fn() => $wf->ausfuehren($lauf2, ['kontakt_id' => $muster] + $w, $admin), 'bereits', 'Ein erledigter Lauf läuft nicht noch einmal');
erwarteFehler(fn() => $wf->verwerfen($lauf2), 'noch nicht ausgeführt', 'Ein erledigter Lauf lässt sich nicht verwerfen');
erwarteFehler(fn() => $wf->ausloesen($f2, $admin), 'schon eingetragen', 'Eine eingetragene Datei startet keinen neuen Lauf');

// Von Hand ausgefüllt (Lauf ohne KI-Ergebnis)
$wf->ausfuehren($lauf, $voll, $admin);
$l = $wf->lauf($lauf);
pruefe($l['status'] === 'erledigt' && $l['schritte']['auslesen']['status'] === 'uebersprungen', 'Von Hand ausgefüllt: Auslesen übersprungen, Lauf erledigt');

// ---------- Verwerfen und Löschen ----------
$f3 = $d->speichern($admin, $pdf . 'drei', 'drei.pdf');
$lauf3 = $wf->ausloesen($f3, $admin);
$wf->verwerfen($lauf3);
pruefe($wf->lauf($lauf3)['status'] === 'verworfen' && $d->info($f3) === null, 'Verwerfen löscht die hochgeladene Datei');
$vorher = glob("$ordner/$org/*.bin") ?: [];
$er->loeschen($rid);
pruefe(count(glob("$ordner/$org/*.bin") ?: []) === count($vorher) - 1 && $d->info($f2) === null, 'Beim Löschen der Rechnung verschwindet auch ihre Datei');

// Erfassungsformular-Weg: freie Datei wird beim Speichern zugeordnet, nur einmal
$f4 = $d->speichern($admin, $pdf . 'vier', 'vier.pdf');
$r4 = $er->speichern(null, ['kontakt_id' => $muster] + $voll + ['rechnungsnummer' => 'R-99']);
pruefe($d->zuordnen($f4, $r4) === true && $d->zuordnen($f4, $r4) === false, 'Freie Datei wird genau einmal zugeordnet');

// „Mehrere Steuersätze? Hier erfassen“: Die Datei wird im Formular eingetragen, der Lauf bleibt offen. Er darf weder eine
// zweite Rechnung anlegen noch beim Verwerfen die Datei löschen.
$f5 = $d->speichern($admin, $pdf . 'fuenf', 'fuenf.pdf');
$lauf5 = $wf->ausloesen($f5, $admin);
$r5 = $er->speichern(null, ['kontakt_id' => $muster, 'rechnungsnummer' => 'M-1', 'netto_19' => '100,00', 'netto_7' => '50,00', 'netto' => '', 'brutto' => ''] + $voll);
$d->zuordnen($f5, $r5);
$anzahl = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_einkauf_eingangsrechnungen WHERE org_id = $org")->fetchColumn();
$n = $anzahl();
erwarteFehler(fn() => $wf->ausfuehren($lauf5, ['rechnungsnummer' => 'M-2', 'netto' => '150,00', 'brutto' => ''] + $voll, $admin), 'schon zu einer Rechnung', 'Nach dem Erfassen im Formular speichert der Lauf nicht noch einmal');
pruefe($anzahl() === $n, '… und es entsteht keine zweite Rechnung');
$wf->verwerfen($lauf5);
pruefe($wf->lauf($lauf5)['status'] === 'verworfen' && $d->info($f5)['rechnung_id'] === $r5 && $d->lesen($f5)['inhalt'] === $pdf . 'fuenf' && $er->nachId($r5) !== null,
    'Verwerfen danach: Datei und Rechnung bleiben');

// Formular: Jede eingetragene Datei geht ins Archiv, derselbe Inhalt nur einmal
$d->archivieren($f5, $r5, '2026-11-03');
$e = $archiv->zuBezug('eingangsrechnung', $r5);
pruefe(count($e) === 1 && $e[0]['dokumentart'] === 'buchungsbeleg' && $e[0]['quelle'] === 'eingangsrechnungen' && $e[0]['belegdatum'] === '2026-11-03', 'Normales PDF wird als Buchungsbeleg archiviert');
$d->archivieren($f5, $r5, '2026-11-03');
$f6 = $d->speichern($admin, $pdf . 'fuenf', 'kopie.pdf');
$d->archivieren($f6, $r4, '2026-11-03');
pruefe(count($archiv->zuBezug('eingangsrechnung', $r5)) === 1 && $archiv->zuBezug('eingangsrechnung', $r4) === [], 'Derselbe Inhalt wird nicht zweimal abgelegt');

EingangsrechnungDateien::dateienDerOrganisationLoeschen($org);
pruefe(!is_dir("$ordner/$org"), 'Dateien der Organisation lassen sich beim Löschen entfernen');
WorkflowRechnungHochladen::$testModell = null;
@rmdir($ordner);
