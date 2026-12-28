<?php
// Monatliche Prüfung auf Bestandskunden ohne Auftrag: nur im Piloten, höchstens ein Lauf im Monat, nur mit Treffern
require_once __DIR__ . '/bestandskunden-hilfe.php';
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'bk-workflow');
$orgs = new Organisationen($pdo);
$plattform = new Plattform($pdo);
$wd = new WorkflowDefinitionen($pdo, $o);
$def = fn(): ?array => array_values(array_filter($wd->liste(), fn($d) => $d['ausloeser'] === 'marketing_bestandskunden'))[0] ?? null;
$laeufe = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_workflow_laeufe WHERE org_id = $o AND bezug_typ = 'organisation' AND anlass LIKE 'b%'")->fetchColumn();
$zeit = function (string $heute) use ($pdo, $laeufe): int {
    $vorher = $laeufe();
    $r = WorkflowAusloeser::zeit($pdo, $heute);
    pruefe($r['fehler'] === 0, "Zeitauslöser am $heute ohne Fehler");
    return $laeufe() - $vorher;
};
$admin = ['rolle' => 'admin'];

WorkflowVorlagen::nachlegen($pdo, $o);
pruefe(!isset(WorkflowKatalog::imPaket($orgs->nachId($o))['marketing_bestandskunden']) && $def() === null, 'Ohne Pilot: weder Auslöser noch Vorlage');
foreach (Agent::werkzeugeFuer($orgs->nachId($o)) as $w) {
    if ($w['name'] === 'workflow_vorschlagen') {
        pruefe(!str_contains(json_encode($w), 'marketing_bestandskunden'), 'KI-Assistent kennt den Auslöser nicht');
    }
}

$t = new BkTest($pdo, $o, $u); // schaltet den Piloten ein
$d = $def();
pruefe($d !== null && (int)$d['aktiv'] === 1 && $d['parameter'] == ['monate' => 12, 'tag' => 1], 'Pilot an: Workflow angelegt und eingeschaltet');
$ohne = $t->firma('Ohne Datum');
pruefe($zeit('2026-12-27') === 0, 'Nur Kunden ohne bekanntes Datum: kein Lauf');
$t->rechnung($t->firma('Alt eins'), '2025-01-15');
$t->rechnung($t->firma('Alt zwei', [], false), '2025-01-15');
$t->rechnung($t->firma('Alt drei', [], false), '2025-01-15');
$wd->speichern((int)$d['id'], ['parameter' => ['monate' => 12, 'tag' => 15]] + $d, $admin);
$wd->aktivSetzen((int)$d['id'], true, $admin);
pruefe($zeit('2026-12-10') === 0, 'Vor dem eingestellten Tag: kein Lauf');
pruefe($zeit('2026-12-27') === 1, 'Danach: ein Lauf');
pruefe($zeit('2026-12-28') === 0, 'Im selben Monat kein zweiter');
$anlass = (string)$pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $o AND anlass LIKE 'b%'")->fetchColumn();
pruefe($anlass === 'b2026-12:12' && strlen('b2026-12:36') <= 20, 'Anlass nennt Monat und Zeitraum');
$bezug = WorkflowKatalog::bezugDaten($pdo, $o, 'organisation', $o, $anlass);
pruefe($bezug['werte']['{anzahl}'] === '3' && $bezug['werte']['{erlaubt}'] === '1' && $bezug['werte']['{ungeklaert}'] === '2' && $bezug['werte']['{monate}'] === '12', 'Platzhalter zählen richtig');
pruefe(str_contains($bezug['link'], 'marketing/vorschlaege.php'), 'Der Lauf führt zu den Vorschlägen');
pruefe(WorkflowKatalog::einsetzen(WorkflowVorlagen::VORLAGEN['marketing_bestandskunden']['schritte'][0]['text'], $bezug['werte'])
    === '3 Kunden hatten seit 12 Monaten keinen Auftrag. 1 dürft ihr anschreiben, 2 sind noch zu klären.', 'Hinweistext');
pruefe($zeit('2027-01-15') === 1, 'Im nächsten Monat ein weiterer Lauf');

$wd->aktivSetzen((int)$def()['id'], false, $admin);
pruefe($zeit('2027-02-20') === 0, 'Vom Betrieb ausgeschaltet: kein Lauf');
$plattform->pilotSetzen($o, true);
pruefe((int)$def()['aktiv'] === 0, 'Erneutes Speichern ohne Änderung schaltet nichts wieder ein');
$wd->aktivSetzen((int)$def()['id'], true, $admin);
$plattform->pilotSetzen($o, false);
pruefe((int)$def()['aktiv'] === 0 && $zeit('2027-02-20') === 0, 'Pilot aus: Workflow ausgeschaltet, kein Lauf');
$plattform->pilotSetzen($o, true);
pruefe((int)$def()['aktiv'] === 1 && $zeit('2027-02-20') === 1, 'Pilot wieder an: Workflow läuft wieder');
$pdo->exec("UPDATE kbs_organisationen SET mkt_pilot = 0 WHERE id = $o");
pruefe($zeit('2027-03-20') === 0, 'Schalter aus, Workflow noch aktiv: trotzdem kein Lauf');
