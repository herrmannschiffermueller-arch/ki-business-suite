<?php
// FIBU-Auslöser „USt-Voranmeldung rückt näher“, „Monatsabschluss Buchhaltung“ und „Geschäftsjahr abschließen“ samt Vorlagen
$pdo = Db::get();
$orgs = new Organisationen($pdo);

foreach (['fibu_ustva', 'fibu_monat', 'fibu_jahr'] as $a) {
    $e = WorkflowKatalog::AUSLOESER[$a];
    pruefe($e['art'] === 'zeit' && $e['bezug'] === 'organisation' && $e['bereiche'] === ['fibu'] && !empty($e['bereich_fest']) && !empty($e['ohne_kontakt']) && empty($e['nur_admin']), "$a: Zeit, Bezug Organisation, Bereich fest, ohne Kontakt");
}
pruefe(WorkflowKatalog::parameterName('fibu_monat', 'tag') === 'Tag im Monat' && WorkflowKatalog::parameterName('fibu_jahr', 'tage') === 'Tage nach Jahresende'
    && WorkflowKatalog::parameterName('fibu_ustva', 'verschiebung') !== 'verschiebung', 'Parameterbeschriftungen');

// ---------- Fristen (reine Rechnung) ----------
$anl = fn(string $heute, int $tage, int $monate, int $versch) => array_column(Fibu::ustFristen($heute, $tage, $monate, $versch), 0);
pruefe($anl('2026-01-07', 5, 3, 0) === ['uq2025-4'] && $anl('2026-01-04', 5, 3, 0) === [] && $anl('2026-01-10', 5, 3, 0) === ['uq2025-4'] && $anl('2026-01-11', 5, 3, 0) === [],
    'Quartal: Meldung von fünf Tagen vor bis zur Frist am 10.');
pruefe($anl('2026-04-08', 5, 3, 0) === ['uq2026-1'] && $anl('2026-02-06', 5, 3, 0) === [], 'Quartal: erstes Quartal im April, im Februar nichts');
pruefe($anl('2026-02-06', 5, 1, 0) === ['um2026-01'] && $anl('2026-01-08', 5, 1, 0) === ['um2025-12'], 'Monatlich: Vormonat, Dezember im Januar');
pruefe($anl('2026-02-07', 5, 3, 1) === ['uq2025-4v1'] && $anl('2026-01-07', 5, 3, 1) === [], 'Dauerfristverlängerung: Frist erst am 10. des übernächsten Monats, Anlass mit „v1“');
pruefe($anl('2026-01-07', 5, 3, 0) === ['uq2025-4'] && Fibu::ustFristen('2026-01-07', 5, 3, 0)[0][3] === '2026-01-10', 'Frist 10.01.2026');

// ---------- EÜR: Voranmeldung und Monatsabschluss ----------
[$oe, $ae] = testOrg($pdo, 'wf-fibu-e', 'euer');
$wd = new WorkflowDefinitionen($pdo, $oe);
$eng = new WorkflowEngine($pdo, $oe);
$admin = (new Benutzer($pdo, $oe))->nachId($ae);
$euer = new Euer($pdo, $oe);
$konto = (int)$euer->konten()[0]['id'];
$kat = fn(string $typ) => (int)$euer->kategorien($typ, true)[0]['id'];
$laeufe = fn(int $org, int $def) => $pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $org ORDER BY anlass")->fetchAll(PDO::FETCH_COLUMN);
$text = fn(int $org, WorkflowEngine $e, int $def) => (string)$e->lauf((int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $org ORDER BY id LIMIT 1")->fetchColumn())['schritte'][0]['vorschau'];
$buchen = fn(string $datum, string $typ, int $brutto) => $euer->buchen(['datum' => $datum, 'typ' => $typ, 'konto_id' => $konto, 'kategorie_id' => $kat($typ), 'text' => 'Test', 'brutto' => $brutto, 'ust_satz' => 19]);

$uid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['fibu_ustva'], $admin);
pruefe(WorkflowVorlagen::VORLAGEN['fibu_ustva']['parameter'] === ['tage' => 5, 'monate' => 3, 'verschiebung' => 0] && (int)$wd->nachId($uid)['aktiv'] === 0, 'Voranmeldungs-Vorlage: Standardwerte, inaktiv');
$wd->aktivSetzen($uid, true, $admin);
$buchen('2025-11-10', 'einnahme', 119000);
$buchen('2025-12-05', 'ausgabe', 59500);
WorkflowAusloeser::zeit($pdo, '2026-01-04');
pruefe($laeufe($oe, $uid) === [], 'Vor dem Meldefenster: kein Lauf');
WorkflowAusloeser::zeit($pdo, '2026-01-07');
pruefe($laeufe($oe, $uid) === ['uq2025-4'], 'Im Meldefenster: ein Lauf für das 4. Quartal');
pruefe(WorkflowAusloeser::zeit($pdo, '2026-01-08')['laeufe'] === 0, 'Voranmeldung: zweiter Cron-Lauf ohne Dubletten');
$t = $text($oe, $eng, $uid);
pruefe(str_starts_with($t, 'Die Umsatzsteuer-Voranmeldung für 4. Quartal 2025 ist bis 10.01.2026 abzugeben (in 0 Tagen). Zahllast laut EÜR-Buchungen: ' . Geld::format(9500, true) . '.')
    && str_contains($t, 'kein Steuerrat'), 'Voranmeldung EÜR: Text ' . $t);
$lauf = $eng->lauf((int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $oe AND workflow = 'def_$uid' LIMIT 1")->fetchColumn());
pruefe($lauf['bezug']['titel'] === 'USt-Voranmeldung 4. Quartal 2025', 'Voranmeldung: Titel');

// Monatsabschluss
$mid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['fibu_monat'], $admin);
pruefe(WorkflowVorlagen::VORLAGEN['fibu_monat']['parameter'] === ['tag' => 5], 'Monats-Vorlage: Tag 5');
$wd->aktivSetzen($mid, true, $admin);
$vormonat = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
$buchen($vormonat . '-10', 'einnahme', 11900);
$buchen($vormonat . '-12', 'ausgabe', 5950);
$weg = $buchen($vormonat . '-14', 'einnahme', 2380);
$euer->stornieren($weg, $vormonat . '-15');
WorkflowAusloeser::zeit($pdo, date('Y-m-04'));
pruefe($laeufe($oe, $mid) === [], 'Vor dem eingestellten Tag: kein Monatsabschluss');
WorkflowAusloeser::zeit($pdo, date('Y-m-05'));
pruefe($laeufe($oe, $mid) === ['m' . $vormonat], 'Ab dem eingestellten Tag: ein Lauf für den Vormonat');
pruefe(WorkflowAusloeser::zeit($pdo, date('Y-m-06'))['laeufe'] === 0, 'Monat: zweiter Cron-Lauf ohne Dubletten');
$t = $text($oe, $eng, $mid);
pruefe(str_contains($t, '2 Buchungen, Einnahmen ' . Geld::format(10000, true) . ', Ausgaben ' . Geld::format(5000, true) . '.') && str_contains($t, 'Monatsabschluss der Buchhaltung für '),
    'Monatsabschluss: Stornobuchungen zählen nicht, netto: ' . $t);
// Jahr gibt es in der EÜR nicht
$jid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['fibu_jahr'], $admin);
$wd->aktivSetzen($jid, true, $admin);
WorkflowAusloeser::zeit($pdo, '2026-06-01');
pruefe($laeufe($oe, $jid) === [], 'EÜR: kein Geschäftsjahr-Lauf');

// ---------- Kleinunternehmer ----------
[$orgK, $ak] = testOrg($pdo, 'wf-fibu-k', 'euer', ['kleinunternehmer' => 1, 'steuernummer' => '1']);
$wdk = new WorkflowDefinitionen($pdo, $orgK);
$adk = (new Benutzer($pdo, $orgK))->nachId($ak);
$kid = $wdk->speichern(null, WorkflowVorlagen::VORLAGEN['fibu_ustva'], $adk);
$wdk->aktivSetzen($kid, true, $adk);
WorkflowAusloeser::zeit($pdo, '2026-01-07');
pruefe($laeufe($orgK, $kid) === [], 'Kleinunternehmer: keine Voranmeldung');

// ---------- Doppik ----------
[$od, $ad] = testOrg($pdo, 'wf-fibu-d', 'doppik');
$wdd = new WorkflowDefinitionen($pdo, $od);
$engd = new WorkflowEngine($pdo, $od);
$add = (new Benutzer($pdo, $od))->nachId($ad);
$dj = new DpJahre($pdo, $od);
foreach ([2024, 2025] as $j) {
    if ($dj->nachJahr($j) === null) {
        $dj->anlegen($j);
    }
}
$rahmen = Kontenrahmen::fuerOrgId($pdo, $od);
$bankNr = Kontenrahmen::liquide($rahmen)[1] === '1299' ? '1200' : '1800';
$erloesNr = Kontenrahmen::konto($rahmen, 'erloese');
(new DpBuchungen($pdo, $od))->buchen('2025-11-10', 'Erlös', [['konto' => $bankNr, 'soll' => 119000], ['konto' => $erloesNr, 'haben' => 119000, 'ust' => 'ust19']]);
$did = $wdd->speichern(null, WorkflowVorlagen::VORLAGEN['fibu_ustva'], $add);
$wdd->aktivSetzen($did, true, $add);
$yid = $wdd->speichern(null, WorkflowVorlagen::VORLAGEN['fibu_jahr'], $add);
pruefe(WorkflowVorlagen::VORLAGEN['fibu_jahr']['parameter'] === ['tage' => 60], 'Jahres-Vorlage: 60 Tage');
$wdd->aktivSetzen($yid, true, $add);
$dj->setzeSperre((int)$dj->nachJahr(2025)['id'], true);
WorkflowAusloeser::zeit($pdo, '2026-01-07');
pruefe($laeufe($od, $did) === ['uq2025-4'], 'Doppik: Voranmeldung gemeldet');
$t = $text($od, $engd, $did);
pruefe(str_contains($t, 'Zahllast laut FIBU: ' . Geld::format(19000, true) . '.'), 'Doppik: Zahllast aus der Auswertung: ' . $t);
pruefe($laeufe($od, $yid) === ['j2024'], 'Geschäftsjahr: nur das beendete, nicht gesperrte Jahr 2024 (2025 gesperrt, 2026 läuft noch)');
pruefe(WorkflowAusloeser::zeit($pdo, '2026-01-08')['laeufe'] === 0, 'Jahr: zweiter Cron-Lauf ohne Dubletten');
$t = $text($od, $engd, $yid);
pruefe(str_starts_with($t, 'Das Geschäftsjahr 2024 ist seit ') && str_contains($t, ' Tagen zu Ende, aber noch nicht gesperrt.'), 'Jahr: Text ' . $t);
// Frist noch nicht erreicht: Jahr 2025 entsperren, Frist 60 Tage nach dem 31.12.2025
$dj->setzeSperre((int)$dj->nachJahr(2025)['id'], false);
WorkflowAusloeser::zeit($pdo, '2026-02-15');
pruefe($laeufe($od, $yid) === ['j2024'], 'Vor Ablauf der Frist: noch kein Lauf für 2025');
WorkflowAusloeser::zeit($pdo, '2026-03-02');
pruefe($laeufe($od, $yid) === ['j2024', 'j2025'], 'Nach Ablauf der Frist: Lauf für 2025');
