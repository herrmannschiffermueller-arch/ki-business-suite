<?php
// Workflow-Auslöser „Probezeit oder Vertragsende rückt näher“: Fristen, Anlass, Läufe nur für Administratoren
$pdo = Db::get();

[$org, $adminId] = testOrg($pdo, 'wpe', 'euer');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$orgZeile = (new Organisationen($pdo))->nachId($org);
$wd = new WorkflowDefinitionen($pdo, $org);
$e = new WorkflowEngine($pdo, $org);
$pers = new Personal($pdo, $org);
$heute = date('Y-m-d');
$tag = fn(int $n) => date('Y-m-d', strtotime("$heute {$n} days"));
$de = fn(string $d) => date('d.m.Y', strtotime($d));
$person = fn(string $vorname, array $d) => $pers->mitarbeiterSpeichern(null, $d + ['vorname' => $vorname, 'nachname' => 'Muster', 'eintritt' => $tag(-200),
    'arbeitstage' => [1, 2, 3, 4, 5], 'urlaubstage' => '30', 'vertragsart' => 'unbefristet']);
$beide = $person('Alex', ['probezeit_bis' => $tag(20), 'vertrag_bis' => $tag(25), 'vertragsart' => 'befristet']);
$spaet = $person('Kim', ['probezeit_bis' => $tag(31)]);
$vorbei = $person('Toni', ['probezeit_bis' => $tag(-1)]);
$weg = $person('Sam', ['probezeit_bis' => $tag(10), 'austritt' => $tag(-1)]);

$defId = $wd->speichern(null, ['name' => 'Gespräch', 'bereich' => 'personal', 'ausloeser' => 'personal_frist', 'schritte' => [['typ' => 'hinweis', 'text' => '{frist} von {name} am {termin}']]], $admin);
$wd->aktivSetzen($defId, true, $admin);
pruefe(($wd->nachId($defId)['parameter']['tage'] ?? null) === 30, 'Personal: Standard 30 Tage vorher');
WorkflowAusloeser::zeit($pdo, $heute);
$laeufe = fn(int $m) => $pdo->query("SELECT anlass, id FROM kbs_workflow_laeufe WHERE org_id = $org AND bezug_typ = 'mitarbeiter' AND bezug_id = $m ORDER BY anlass")->fetchAll(PDO::FETCH_KEY_PAIR);
$a = $laeufe($beide);
pruefe(array_keys($a) === ['ende:' . $tag(25), 'probe:' . $tag(20)], 'Personal: Probezeit und Vertragsende ergeben je einen Lauf');
pruefe($laeufe($spaet) === [] && $laeufe($vorbei) === [] && $laeufe($weg) === [], 'Personal: zu spät, vergangen und ausgeschieden ohne Lauf');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Personal: zweiter Cron-Lauf ohne Dubletten');

$laufId = (int)$a['probe:' . $tag(20)];
$l = $e->lauf($laufId);
pruefe($l['bezug']['titel'] === 'Probezeit von Alex Muster' && $l['bezug']['kontakt_id'] === null && $l['schritte'][0]['vorschau'] === 'Probezeit von Alex Muster am ' . $de($tag(20)), 'Personal: Titel und Platzhalter');
pruefe($e->lauf((int)$a['ende:' . $tag(25)])['bezug']['werte']['{frist}'] === 'Vertragsende', 'Personal: Vertragsende');

$mitglied = ['rolle' => 'mitglied', 'apps_gesperrt' => '', 'apps_frei' => implode(',', Apps::NUR_FREIGABE)] + $admin;
$orgM = Apps::mitBenutzer($orgZeile, $mitglied);
$orgA = Apps::mitBenutzer($orgZeile, $admin);
pruefe(Apps::an($orgM, 'personal') && !$e->sichtbar($e->lauf($laufId), $orgM) && $e->sichtbar($e->lauf($laufId), $orgA), 'Personal-Lauf: nur Administratoren');
pruefe($e->anzahlOffen($orgM) === 0 && $e->anzahlOffen($orgA) === 2 && $e->liste($orgM) === [] && count($e->liste($orgA)) === 2, 'Zähler und Liste ohne Personal-Läufe für Mitglieder');
pruefe(!$e->sichtbar($e->lauf($laufId), $orgZeile), 'Ohne Rolle: unsichtbar');

erwarteFehler(fn() => $wd->pruefen(['name' => 'x', 'ausloeser' => 'personal_frist', 'bereich' => 'crm', 'schritte' => [['typ' => 'hinweis', 'text' => 'x']]]), 'Bereich', 'Bereich ist fest Personal');
erwarteFehler(fn() => $wd->pruefen(['name' => 'x', 'ausloeser' => 'personal_frist', 'bereich' => 'personal', 'schritte' => [['typ' => 'notiz_kontakt', 'text' => 'x']]]), 'Kontakt', 'Keine Notiz am Kontakt');
