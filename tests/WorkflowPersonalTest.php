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

// ---------- Auslöser „Mitarbeiter angelegt“ und die Personal-Vorlagen ----------
pruefe(WorkflowKatalog::AUSLOESER['mitarbeiter_angelegt']['art'] === 'ereignis' && !empty(WorkflowKatalog::AUSLOESER['mitarbeiter_angelegt']['nur_admin'])
    && !empty(WorkflowKatalog::AUSLOESER['mitarbeiter_angelegt']['bereich_fest']), 'Mitarbeiter angelegt: Ereignis, nur Administratoren, Bereich fest');
$onb = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['mitarbeiter_angelegt'], $admin);
pruefe((int)$wd->nachId($onb)['aktiv'] === 0, 'Onboarding-Vorlage ist inaktiv');
$neuId = $person('Lena', ['eintritt' => $tag(14)]);
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'mitarbeiter_angelegt', $neuId, $adminId) === 0, 'Inaktive Vorlage löst nichts aus');
$wd->aktivSetzen($onb, true, $admin);
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'mitarbeiter_angelegt', $neuId, $adminId) === 1, 'Aktiv: ein Lauf beim Anlegen');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'mitarbeiter_angelegt', $neuId, $adminId) === 0, 'Je Mitarbeiter höchstens ein Lauf');
$lauf = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$onb' AND bezug_id = $neuId")->fetchColumn();
$l = $e->lauf($lauf);
pruefe($l['bezug']['titel'] === 'Neuer Mitarbeiter Lena Muster' && str_contains((string)$l['schritte'][0]['vorschau'], 'Lena Muster tritt am ' . $de($tag(14)) . ' ein.')
    && !str_contains((string)$l['schritte'][0]['vorschau'], '{'), 'Onboarding: Titel und Text mit Name und Eintrittsdatum');
pruefe($e->sichtbar($l, $orgA) && !$e->sichtbar($l, $orgM), 'Onboarding-Lauf nur für Administratoren');

$frist = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['personal_frist'], $admin);
$wd->aktivSetzen($frist, true, $admin);
pruefe(($wd->nachId($frist)['parameter']['tage'] ?? null) === 30, 'Frist-Vorlage: 30 Tage vorher');
WorkflowAusloeser::zeit($pdo, $heute);
$fl = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$frist' AND anlass = 'probe:" . $tag(20) . "'")->fetchColumn();
$t = (string)$e->lauf($fl)['schritte'][0]['vorschau'];
pruefe(str_starts_with($t, 'Probezeit von Alex Muster endet am ' . $de($tag(20)) . '.') && str_contains($t, 'Zeugnis vorbereiten'), 'Frist-Vorlage: Text mit Frist, Name und Termin');
