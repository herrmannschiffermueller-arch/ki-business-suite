<?php
// Personal-Auslöser „Austritt rückt näher“, „Lange Krankheit“ und „Antrag liegt unentschieden“ samt Vorlagen
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-pers2', 'euer');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$orgZeile = (new Organisationen($pdo))->nachId($org);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$pers = new Personal($pdo, $org);
$heute = date('Y-m-d');
$tag = fn(int $n) => date('Y-m-d', strtotime("$heute {$n} days"));
$de = fn(string $d) => date('d.m.Y', strtotime($d));
$person = fn(string $vorname, array $d = []) => $pers->mitarbeiterSpeichern(null, $d + ['vorname' => $vorname, 'nachname' => 'Muster', 'eintritt' => $tag(-900),
    'arbeitstage' => [1, 2, 3, 4, 5], 'urlaubstage' => '30', 'vertragsart' => 'unbefristet']);
$laeufe = fn(int $m, int $def) => $pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $m ORDER BY anlass")->fetchAll(PDO::FETCH_COLUMN);
$lauf = fn(int $m, int $def) => $eng->lauf((int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $m ORDER BY id LIMIT 1")->fetchColumn());

foreach (['personal_austritt', 'personal_krank', 'personal_antrag_offen'] as $a) {
    $e = WorkflowKatalog::AUSLOESER[$a];
    pruefe($e['art'] === 'zeit' && !empty($e['nur_admin']) && !empty($e['bereich_fest']) && !empty($e['ohne_kontakt']), "$a: Zeit, nur Administratoren, Bereich fest, ohne Kontakt");
}
pruefe(WorkflowKatalog::parameterName('personal_krank', 'tage') === 'Krankheitstage' && WorkflowKatalog::parameterName('personal_antrag_offen', 'tage') === 'Tage seit Antrag'
    && WorkflowKatalog::parameterName('personal_austritt', 'tage') === 'Tage vorher', 'Parameterbeschriftungen');

// ---------- Austritt ----------
$aid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['personal_austritt'], $admin);
pruefe(($wd->nachId($aid)['parameter']['tage'] ?? null) === 14 && (int)$wd->nachId($aid)['aktiv'] === 0, 'Austritt-Vorlage: 14 Tage, inaktiv');
$wd->aktivSetzen($aid, true, $admin);
$geht = $person('Gerda', ['austritt' => $tag(10)]);
$heuteWeg = $person('Heinz', ['austritt' => $heute]);
$spaet = $person('Ida', ['austritt' => $tag(20)]);
$schonWeg = $person('Jan', ['austritt' => $tag(-3)]);
$bleibt = $person('Kai');
WorkflowAusloeser::zeit($pdo, $heute);
pruefe($laeufe($geht, $aid) === ['aus:' . $tag(10)] && $laeufe($heuteWeg, $aid) === ['aus:' . $heute], 'Austritt in der Frist und heute: je ein Lauf');
pruefe($laeufe($spaet, $aid) === [] && $laeufe($schonWeg, $aid) === [] && $laeufe($bleibt, $aid) === [], 'Zu spät, schon ausgeschieden, ohne Austritt: kein Lauf');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Austritt: zweiter Cron-Lauf ohne Dubletten');
$l = $lauf($geht, $aid);
pruefe($l['bezug']['titel'] === 'Austritt von Gerda Muster' && str_starts_with((string)$l['schritte'][0]['vorschau'], 'Gerda Muster scheidet am ' . $de($tag(10)) . ' aus. Bitte vorbereiten:'), 'Austritt: Titel und Text');

// ---------- Lange Krankheit ----------
pruefe(Personal::krankUeberschreitungen([['von' => '2026-01-05', 'tage' => 10], ['von' => '2026-03-02', 'tage' => 12], ['von' => '2026-05-04', 'tage' => 9], ['von' => '2026-06-01', 'tage' => 3]], 30.0) === ['2026-05-04'],
    'krankUeberschreitungen: nur der Eintrag, der die Schwelle erreicht');
pruefe(Personal::krankUeberschreitungen([['von' => '2025-01-06', 'tage' => 20], ['von' => '2026-03-02', 'tage' => 20]], 30.0) === [], 'Alte Fehlzeiten außerhalb der zwölf Monate zählen nicht');
pruefe(Personal::krankUeberschreitungen([['von' => '2024-01-08', 'tage' => 35], ['von' => '2024-09-02', 'tage' => 1], ['von' => '2026-02-02', 'tage' => 31]], 30.0) === ['2024-01-08', '2026-02-02'],
    'Erneutes Überschreiten nach einer Pause: zweiter Zeitpunkt');
$kid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['personal_krank'], $admin);
pruefe(($wd->nachId($kid)['parameter']['tage'] ?? null) === 30, 'Krank-Vorlage: Schwelle 30');
$wd->aktivSetzen($kid, true, $admin);
$krank = $person('Lena');
$gesund = $person('Max');
$kind = $person('Nele');
$neuLeute = $person('Otto', ['austritt' => $tag(-5)]);
$eintrag = function (int $m, string $art, int $vonTage, int $tage, string $status = 'genehmigt') use ($pers, $pdo, $adminId, $tag) {
    // Gültig anlegen (fester Montag), dann auf das gewünschte Datum setzen: unabhängig von Wochenenden und Feiertagen
    $id = $pers->eintragen(['mitarbeiter_id' => $m, 'art' => $art, 'von' => '2026-03-02', 'bis' => '2026-03-02'], $adminId);
    $pdo->prepare('UPDATE kbs_abwesenheiten SET von = ?, bis = ?, tage = ?, status = ? WHERE id = ?')->execute([$tag($vonTage), $tag($vonTage), $tage, $status, $id]);
    return $id;
};
$eintrag($krank, 'krank', -200, 10);
$eintrag($krank, 'krank', -120, 12);
$eintrag($krank, 'krank', -40, 9);          // hier erreicht die Summe 31 (≥ 30)
$eintrag($krank, 'krank', -10, 3);
$eintrag($gesund, 'krank', -50, 8);
$eintrag($kind, 'kind_krank', -30, 40);     // Kind krank zählt nicht
$eintrag($neuLeute, 'krank', -30, 40);       // ausgeschieden
WorkflowAusloeser::zeit($pdo, $heute);
pruefe($laeufe($krank, $kid) === ['k30:' . $tag(-40)], 'Schwelle erreicht: ein Lauf am Überschreitungstermin');
pruefe($laeufe($gesund, $kid) === [] && $laeufe($kind, $kid) === [] && $laeufe($neuLeute, $kid) === [], 'Darunter, „Kind krank“ und ausgeschieden: kein Lauf');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Krank: zweiter Cron-Lauf ohne Dubletten');
$t = (string)$lauf($krank, $kid)['schritte'][0]['vorschau'];
pruefe($t === 'Lena Muster war in den letzten zwölf Monaten an 31 Arbeitstagen krank gemeldet (Schwelle: 30). Bitte prüfen, ob ein Angebot zum Betrieblichen Eingliederungsmanagement (BEM) nötig ist, und das Vorgehen dokumentieren.', 'Krank: ' . $t);

// ---------- Antrag liegt unentschieden ----------
$oid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['personal_antrag_offen'], $admin);
pruefe(($wd->nachId($oid)['parameter']['tage'] ?? null) === 3, 'Antrag-Vorlage: 3 Tage');
$wd->aktivSetzen($oid, true, $admin);
$bea = $person('Paula');
$antragAlt = $eintrag($bea, 'urlaub', 30, 5, 'beantragt');
$pdo->prepare('UPDATE kbs_abwesenheiten SET erstellt_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', strtotime('-5 days')), $antragAlt]);
$antragNeu = $eintrag($bea, 'sonderurlaub', 60, 1, 'beantragt');
$entschieden = $eintrag($bea, 'urlaub', 90, 2, 'genehmigt');
$pdo->prepare('UPDATE kbs_abwesenheiten SET erstellt_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', strtotime('-9 days')), $entschieden]);
WorkflowAusloeser::zeit($pdo, $heute);
pruefe($laeufe($bea, $oid) === ['a' . $antragAlt], 'Nur der alte offene Antrag löst aus');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Antrag: zweiter Cron-Lauf ohne Dubletten');
$t = (string)$lauf($bea, $oid)['schritte'][0]['vorschau'];
$von = $tag(30);
pruefe($t === "Paula Muster hat am " . $de(date('Y-m-d', strtotime('-5 days'))) . " Urlaub beantragt (" . $de($von) . "). Der Antrag ist noch nicht entschieden. Bitte in der App „Personal“ genehmigen oder ablehnen.", 'Antrag: ' . $t);

// Sichtbarkeit: nur Administratoren
$mitglied = ['rolle' => 'mitglied', 'apps_gesperrt' => '', 'apps_frei' => implode(',', Apps::NUR_FREIGABE)] + $admin;
$orgM = Apps::mitBenutzer($orgZeile, $mitglied);
$orgA = Apps::mitBenutzer($orgZeile, $admin);
$lk = $lauf($krank, $kid);
pruefe($eng->sichtbar($lk, $orgA) && !$eng->sichtbar($lk, $orgM), 'Krankheits-Lauf nur für Administratoren');
