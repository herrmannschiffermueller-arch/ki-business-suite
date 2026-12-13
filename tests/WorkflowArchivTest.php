<?php
// Archiv-Auslöser „Aufbewahrungsfrist abgelaufen“, „Integritätsprüfung überfällig“ und „Integritätsprüfung fehlerhaft“ samt Vorlagen
$pdo = Db::get();
foreach ([['archiv_frei', 'zeit'], ['archiv_pruefung', 'zeit'], ['archiv_fehler', 'ereignis']] as [$a, $art]) {
    $e = WorkflowKatalog::AUSLOESER[$a];
    pruefe($e['art'] === $art && $e['bezug'] === 'organisation' && $e['bereiche'] === ['archiv'] && !empty($e['bereich_fest']) && !empty($e['ohne_kontakt']) && empty($e['nur_admin']), "$a: $art, Bezug Organisation, Bereich fest, ohne Kontakt");
}
pruefe(WorkflowKatalog::parameterName('archiv_frei', 'tag') === 'Tag im Monat' && WorkflowKatalog::parameterName('archiv_pruefung', 'tage') === 'Tage seit Prüfung', 'Parameterbeschriftungen');

[$org, $adminId] = testOrg($pdo, 'wf-archiv', 'euer', ['steuernummer' => '203/111/22222']);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$a = Archiv::fuerOrg($pdo, $org, $adminId);
$laeufe = fn(int $def) => $pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $org ORDER BY anlass")->fetchAll(PDO::FETCH_COLUMN);
$text = fn(int $def) => (string)$eng->lauf((int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $org ORDER BY id LIMIT 1")->fetchColumn())['schritte'][0]['vorschau'];
$heute = date('Y-m-d');
$spaeter = date('Y-m-d', strtotime('+100 days'));

// ---------- Vor dem ersten Eintrag ----------
$pid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['archiv_pruefung'], $admin);
pruefe(WorkflowVorlagen::VORLAGEN['archiv_pruefung']['parameter'] === ['tage' => 90] && (int)$wd->nachId($pid)['aktiv'] === 0, 'Prüfungs-Vorlage: 90 Tage, inaktiv');
$wd->aktivSetzen($pid, true, $admin);
$vid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['archiv_frei'], $admin);
pruefe(WorkflowVorlagen::VORLAGEN['archiv_frei']['parameter'] === ['tag' => 1], 'Frist-Vorlage: Tag 1');
$wd->aktivSetzen($vid, true, $admin);
WorkflowAusloeser::zeit($pdo, $spaeter);
pruefe($laeufe($pid) === [] && $laeufe($vid) === [], 'Leeres Archiv: weder Prüfung überfällig noch Fristablauf');

// ---------- Aufbewahrungsfrist ----------
$pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$e1 = $a->ablegen($pdf, 'Alt.pdf', 'manuell', 'buchungsbeleg', null, null, '2010-01-15');
$e2 = $a->ablegen($pdf . ' ', 'Neu.pdf', 'manuell', 'buchungsbeleg', null, null, $heute);
pruefe($a->freiZurVernichtung() === ['anzahl' => 1, 'bytes' => (int)$a->finden($e1)['groesse']], 'freiZurVernichtung: ein Eintrag mit Größe');
$tag15 = date('Y-m-15');
WorkflowAusloeser::zeit($pdo, $tag15);
pruefe($laeufe($vid) === ['v' . date('Y-m')], 'Frei zur Vernichtung: ein Lauf für den Monat');
pruefe(WorkflowAusloeser::zeit($pdo, $tag15)['laeufe'] === 0, 'Frist: zweiter Cron-Lauf ohne Dubletten');
$t = $text($vid);
pruefe(str_starts_with($t, 'Im Archiv sind 1 Einträge (' . Archiv::groesseText((int)$a->finden($e1)['groesse']) . ') nach Ablauf ihrer Aufbewahrungsfrist frei zur Vernichtung.'), 'Frist: Text ' . $t);
// Tag im Monat
$wd->speichern($vid, ['parameter' => ['tag' => 20]] + $wd->nachId($vid), $admin);
$pdo->prepare("DELETE FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow = ?")->execute([$org, 'def_' . $vid]);
WorkflowAusloeser::zeit($pdo, date('Y-m-19'));
pruefe($laeufe($vid) === [], 'Vor dem eingestellten Tag: kein Lauf');
WorkflowAusloeser::zeit($pdo, date('Y-m-20'));
pruefe($laeufe($vid) === ['v' . date('Y-m')], 'Ab dem eingestellten Tag: Lauf');
// Nichts frei
$a->vernichten($e1, 'Test', date('Y-m-d', strtotime('+1 day')));
$pdo->prepare("DELETE FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow = ?")->execute([$org, 'def_' . $vid]);
WorkflowAusloeser::zeit($pdo, date('Y-m-21'));
pruefe($laeufe($vid) === [], 'Nach der Vernichtung nichts mehr frei: kein Lauf');

// ---------- Prüfung überfällig ----------
pruefe($a->ersterEintragDatum() === $heute && $a->letztePruefung() === null, 'Erster Eintrag heute, noch keine Prüfung');
WorkflowAusloeser::zeit($pdo, date('Y-m-d', strtotime('+60 days')));
pruefe($laeufe($pid) === [], 'Nach 60 Tagen noch nicht überfällig');
WorkflowAusloeser::zeit($pdo, $spaeter);
pruefe($laeufe($pid) === ['p' . $heute], 'Nach 100 Tagen ohne Prüfung: Lauf, Anlass = Datum des ersten Eintrags');
pruefe(str_contains($text($pid), 'war am noch nie (') && str_contains($text($pid), 'Tage her'), 'Prüfung überfällig: „noch nie“ im Text: ' . $text($pid));
$pdo->prepare("DELETE FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow = ?")->execute([$org, 'def_' . $pid]);
$erg = $a->pruefen();
pruefe($erg['kette_ok'] && $erg['fehler'] === [], 'Prüfung ohne Befund');
WorkflowAusloeser::zeit($pdo, $spaeter);
pruefe($laeufe($pid) === ['p' . $heute], 'Mit Prüfung: Anlass = Datum der letzten Prüfung');
$t = $text($pid);
pruefe(str_contains($t, 'war am ' . date('d.m.Y') . ' (') && !str_contains($t, 'noch nie'), 'Prüfung überfällig: Datum im Text: ' . $t);

// ---------- Prüfung fehlerhaft ----------
$fid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['archiv_fehler'], $admin);
pruefe(WorkflowVorlagen::VORLAGEN['archiv_fehler']['parameter'] === [], 'Fehler-Vorlage ohne Parameter');
$wd->aktivSetzen($fid, true, $admin);
pruefe(WorkflowAusloeser::archivGeprueft($pdo, $org, $erg, $adminId) === 0 && $laeufe($fid) === [], 'Prüfung ohne Befund: kein Lauf');
$pdo->prepare('UPDATE kbs_archiv SET sha256 = ? WHERE id = ?')->execute([str_repeat('0', 64), $e2]);
$schlecht = $a->pruefen();
pruefe($schlecht['fehler'] !== [], 'Manipulation wird von der Prüfung gefunden');
pruefe(WorkflowAusloeser::archivGeprueft($pdo, $org, $schlecht, $adminId) === 1 && $laeufe($fid) === ['f' . $heute], 'Prüfung mit Fehlern: ein Lauf, Anlass = Tag');
pruefe(WorkflowAusloeser::archivGeprueft($pdo, $org, $schlecht, $adminId) === 0, 'Zweite fehlerhafte Prüfung am selben Tag: kein zweiter Lauf');
$t = $text($fid);
pruefe($t === 'Die Integritätsprüfung des Archivs hat ' . count($schlecht['fehler']) . ' Fehler gefunden (Protokollkette: in Ordnung). Bitte die Details unter „Prüfung“ im Archiv ansehen, die betroffenen Einträge klären und den Vorfall dokumentieren.',
    'Fehler: Text ' . $t);
pruefe(WorkflowAusloeser::archivGeprueft($pdo, $org, ['kette_ok' => false, 'fehler' => []], $adminId) === 0, 'Gleicher Tag: auch bei unterbrochener Kette kein zweiter Lauf');
