<?php
// Fahrtenbuch-Auslöser „Fahrtenbuch lückenhaft“, „Monatsabschluss Fahrtenbuch“ und „Kilometerstand springt“ samt Vorlagen
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wf-fahrt', 'euer');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$wd = new WorkflowDefinitionen($pdo, $org);
$eng = new WorkflowEngine($pdo, $org);
$fb = new Fahrtenbuch($pdo, $org);
$heute = date('Y-m-d');
$tag = fn(int $n) => date('Y-m-d', strtotime("$heute {$n} days"));
$de = fn(string $d) => date('d.m.Y', strtotime($d));
$laeufe = fn(int $m, int $def) => $pdo->query("SELECT anlass FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $m ORDER BY anlass")->fetchAll(PDO::FETCH_COLUMN);
$lauf = fn(int $m, int $def, string $anlass = '') => $eng->lauf((int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND workflow = 'def_$def' AND bezug_id = $m"
    . ($anlass !== '' ? ' AND anlass = ' . $pdo->quote($anlass) : '') . ' ORDER BY id LIMIT 1')->fetchColumn());

foreach (['fahrt_luecke' => 'zeit', 'fahrt_monat' => 'zeit', 'fahrt_km_sprung' => 'ereignis'] as $a => $art) {
    $e = WorkflowKatalog::AUSLOESER[$a];
    pruefe($e['art'] === $art && $e['bezug'] === 'fahrzeug' && !empty($e['bereich_fest']) && !empty($e['ohne_kontakt']) && empty($e['nur_admin']), "$a: $art, Bezug Fahrzeug, Bereich fest, ohne Kontakt");
}
pruefe(WorkflowKatalog::parameterName('fahrt_luecke', 'tage') === 'Tage ohne Fahrt' && WorkflowKatalog::parameterName('fahrt_monat', 'tag') === 'Tag im Monat'
    && WorkflowKatalog::parameterName('fahrt_km_sprung', 'km') === 'Kilometer Abweichung', 'Parameterbeschriftungen');

$fahrer = $fb->fahrerSpeichern(null, ['name' => 'Fahri', 'art' => 'unternehmer']);
$neuFahrzeug = fn(string $kz, int $kmAnfang = 1000) => $fb->fahrzeugSpeichern(null, ['kennzeichen' => $kz, 'bezeichnung' => 'Testauto', 'halter' => 'privat', 'km_anfang' => (string)$kmAnfang]);
// Fahrt direkt anlegen (unabhängig von Wochenenden, Pauschalen und Buchung)
$fahrt = function (int $fz, string $datum, int $von, int $bis, string $art = 'dienst') use ($pdo, $org, $fahrer): int {
    $pdo->prepare("INSERT INTO kbs_fahrten (org_id, datum, fahrzeug_id, fahrer_id, art, km_start, km_ende, start_ort, ziel, zweck, partner, reisekosten) VALUES (?, ?, ?, ?, ?, ?, ?, '', '', '', '', 'keine')")
        ->execute([$org, $datum, $fz, $fahrer, $art, $von, $bis]);
    return (int)$pdo->lastInsertId();
};

// ---------- Lückenhaft ----------
$lid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['fahrt_luecke'], $admin);
pruefe(($wd->nachId($lid)['parameter']['tage'] ?? null) === 14 && (int)$wd->nachId($lid)['aktiv'] === 0, 'Lücken-Vorlage: 14 Tage, inaktiv');
$wd->aktivSetzen($lid, true, $admin);
$still = $neuFahrzeug('AN-ST 1');
$faehrt = $neuFahrzeug('AN-ST 2');
$neu = $neuFahrzeug('AN-ST 3');
$weg = $neuFahrzeug('AN-ST 4');
$fb->fahrzeugSpeichern($weg, ['kennzeichen' => 'AN-ST 4', 'bezeichnung' => 'Testauto', 'halter' => 'privat', 'km_anfang' => '1000', 'aktiv' => '']);
$fahrt($still, $tag(-20), 1000, 1050);
$fahrt($faehrt, $tag(-3), 1000, 1050);
$pdo->prepare('UPDATE kbs_fahrzeuge SET erstellt_am = ? WHERE id IN (?, ?)')->execute([date('Y-m-d H:i:s', strtotime('-40 days')), $weg, $still]);
$pdo->prepare('UPDATE kbs_fahrzeuge SET erstellt_am = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', strtotime('-30 days')), $neu]);
pruefe((int)$pdo->query("SELECT aktiv FROM kbs_fahrzeuge WHERE id = $weg")->fetchColumn() === 0, 'Testfahrzeug ist stillgelegt');
WorkflowAusloeser::zeit($pdo, $heute);
pruefe($laeufe($still, $lid) === [$tag(-20)], 'Fahrzeug ohne Fahrt seit 20 Tagen: Lauf, Anlass = Datum der letzten Fahrt');
pruefe($laeufe($faehrt, $lid) === [] && $laeufe($weg, $lid) === [], 'Fahrzeug mit jüngster Fahrt und inaktives Fahrzeug: kein Lauf');
pruefe(count($laeufe($neu, $lid)) === 1, 'Fahrzeug ohne jede Fahrt: Anlagedatum zählt');
pruefe(WorkflowAusloeser::zeit($pdo, $heute)['laeufe'] === 0, 'Lücke: zweiter Cron-Lauf ohne Dubletten');
$fahrt($still, $tag(-1), 1050, 1080);
pruefe(WorkflowAusloeser::zeit($pdo, date('Y-m-d', strtotime('+15 days')))['laeufe'] >= 1 && in_array($tag(-1), $laeufe($still, $lid), true), 'Neue Fahrt und neue Pause: neuer Lauf');
$t = (string)$lauf($still, $lid, $tag(-20))['schritte'][0]['vorschau'];
pruefe(str_starts_with($t, 'Für AN-ST 1') && str_contains($t, 'seit 20 Tagen keine Fahrt') && str_contains($t, '(letzte Fahrt: ' . $de($tag(-20)) . ')'), 'Lücke: Text ' . $t);

// ---------- Monatsabschluss ----------
$vormonat = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
pruefe(Personal::class !== '' && WorkflowVorlagen::VORLAGEN['fahrt_monat']['parameter'] === ['tag' => 1], 'Monats-Vorlage: Tag 1');
$mid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['fahrt_monat'], $admin);
$wd->aktivSetzen($mid, true, $admin);
$mon = $neuFahrzeug('AN-MO 1');
$leer = $neuFahrzeug('AN-MO 2');
$fahrt($mon, $vormonat . '-03', 1000, 1100, 'dienst');
$fahrt($mon, $vormonat . '-10', 1100, 1200, 'dienst');
$fahrt($mon, $vormonat . '-20', 1200, 1300, 'privat');
$fahrt($mon, date('Y-m-01'), 1300, 1400, 'dienst');   // laufender Monat zählt nicht
$s = $fb->monatsSumme($mon, $vormonat);
pruefe($s === ['fahrten' => 3, 'km' => 300, 'privat_km' => 100], 'monatsSumme: nur der Vormonat');
$mitte = date('Y-m-15');
WorkflowAusloeser::zeit($pdo, $mitte);
pruefe($laeufe($mon, $mid) === ['m' . $vormonat] && $laeufe($leer, $mid) === [], 'Nur Fahrzeuge mit Fahrt im Vormonat bekommen einen Lauf');
pruefe(WorkflowAusloeser::zeit($pdo, $mitte)['laeufe'] === 0, 'Monat: zweiter Cron-Lauf ohne Dubletten');
$t = (string)$lauf($mon, $mid)['schritte'][0]['vorschau'];
pruefe(str_contains($t, 'für AN-MO 1 · Testauto im ') && str_contains($t, '3 Fahrten, 300 Kilometer, davon 33 % privat'), 'Monat: Text ' . $t);
// Tag im Monat: vor dem eingestellten Tag kein Lauf
$wd->speichern($mid, ['parameter' => ['tag' => 20]] + $wd->nachId($mid), $admin);
$spaet = $neuFahrzeug('AN-MO 3');
$fahrt($spaet, $vormonat . '-05', 1000, 1010);
WorkflowAusloeser::zeit($pdo, date('Y-m-05'));
pruefe($laeufe($spaet, $mid) === [], 'Vor dem eingestellten Tag: kein Lauf');
WorkflowAusloeser::zeit($pdo, date('Y-m-21'));
pruefe($laeufe($spaet, $mid) === ['m' . $vormonat], 'Ab dem eingestellten Tag: Lauf');

// ---------- Kilometerstand springt ----------
$kid = $wd->speichern(null, WorkflowVorlagen::VORLAGEN['fahrt_km_sprung'], $admin);
pruefe(($wd->nachId($kid)['parameter']['km'] ?? null) === 5, 'Sprung-Vorlage: 5 km');
$wd->aktivSetzen($kid, true, $admin);
$sp = $neuFahrzeug('AN-KM 1', 1000);
$f1 = $fahrt($sp, $tag(-30), 1000, 1100);     // Start = Anfangsstand: keine Lücke
$f2 = $fahrt($sp, $tag(-29), 1103, 1150);     // Lücke 3 ≤ 5
$f3 = $fahrt($sp, $tag(-28), 1250, 1300);     // Lücke 100
foreach ([$f1, $f2, $f3] as $f) {
    WorkflowAusloeser::fahrtGespeichert($pdo, $org, $f, $adminId);
}
pruefe($laeufe($sp, $kid) === ['f' . $f3], 'Nur die Lücke über der Schwelle löst aus (Anlass = Fahrt)');
WorkflowAusloeser::fahrtGespeichert($pdo, $org, $f3, $adminId);
pruefe(count($laeufe($sp, $kid)) === 1, 'Erneutes Speichern derselben Fahrt: kein zweiter Lauf');
pruefe($fb->kmLuecke($fb->fahrt($f3)) === [1150, 100], 'kmLuecke: Stand davor und Lücke');
$t = (string)$lauf($sp, $kid)['schritte'][0]['vorschau'];
pruefe($t === 'Bei AN-KM 1 · Testauto fehlen 100 Kilometer im Fahrtenbuch: Die vorige Fahrt endete bei 1.150 km, die Fahrt am ' . $de($tag(-28)) . ' startet bei 1.250 km. Bitte fehlende Fahrten nachtragen.', 'Sprung: Text ' . $t);
// Nachtrag zwischen zwei Fahrten schließt die Lücke der späteren Fahrt (der Lauf bleibt offen)
$f4 = $fahrt($sp, $tag(-27), 1150, 1250);
pruefe($fb->kmLuecke($fb->fahrt($f4)) === [1150, 0] && $fb->kmLuecke($fb->fahrt($f3)) === [1250, 0], 'Nachgetragene Fahrt schließt die Lücke');
// Über die App: Fahrt speichern löst aus
$neuFb = $fb->speichern(null, ['datum' => '2026-03-02', 'fahrzeug_id' => $sp, 'fahrer_id' => $fahrer, 'art' => 'privat', 'km_start' => '2000', 'km_ende' => '2050', 'start_ort' => 'A', 'ziel' => 'B',
    'zweck' => 'Test', 'partner' => ''], $adminId);
WorkflowAusloeser::fahrtGespeichert($pdo, $org, $neuFb, $adminId);
pruefe(in_array('f' . $neuFb, $laeufe($sp, $kid), true), 'Über Fahrtenbuch::speichern angelegte Fahrt löst aus');
// Ohne eingeschalteten Workflow: nichts
$wd->aktivSetzen($kid, false, $admin);
pruefe(WorkflowAusloeser::fahrtGespeichert($pdo, $org, $f3, $adminId) === 0, 'Ausgeschalteter Workflow: kein Lauf');
