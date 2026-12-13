<?php
// Workflow-Schritte Paket 2: erweiterte Aufgabe, nächster Schritt, Rechnungsentwurf
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'ws-a', 'euer', ['steuernummer' => '203/111/22222']);
[$orgB, $adminBId] = testOrg($pdo, 'ws-b', 'euer');
$admin = (new Benutzer($pdo, $org))->nachId($adminId);
$mitId = (new Benutzer($pdo, $org))->einladen(['name' => 'Mia', 'email' => 'mia@ws.test', 'benutzername' => 'mia-ws'], 'mitglied', (new Organisationen($pdo))->nachId($org), 'u', fn() => null);
$wd = new WorkflowDefinitionen($pdo, $org);
$e = new WorkflowEngine($pdo, $org);
$pr = new Projekte($pdo, $org);
$pid = $pr->speichern(null, ['name' => 'P', 'status' => 'aktiv']);
$nr = 0;
$def = fn(array $schritte, string $ausloeser = 'manuell', string $bereich = 'crm') => $wd->nachId($wd->speichern(null, ['name' => 'T', 'bereich' => $bereich, 'ausloeser' => $ausloeser,
    'parameter' => $ausloeser === 'manuell' ? ['name' => 'Start'] : [], 'schritte' => $schritte], $admin));
$lauf = function (array $d, int $bezug, bool $ausfuehren = true) use ($e, $admin) {
    $id = $e->ausloesen($d, $bezug, null);
    if ($ausfuehren) {
        $e->ausfuehren($id, $admin, 'Admin');
    }
    return $e->lauf($id);
};
$pruefen = fn(array $s, string $ausloeser = 'manuell') => $wd->pruefen(['name' => 'T', 'bereich' => 'crm', 'ausloeser' => $ausloeser, 'parameter' => ['name' => 'Start'], 'schritte' => [$s]]);

// ---------- Aufgabe ----------
$basis = ['typ' => 'aufgabe', 'projekt_id' => (string)$pid, 'titel' => 'Nachfassen'];
pruefe($pruefen($basis + ['faellig_tage' => '', 'zustaendig_id' => '', 'prioritaet' => ''])['schritte'][0] === ['typ' => 'aufgabe', 'projekt_id' => $pid, 'titel' => 'Nachfassen'], 'Aufgabe: leere freiwillige Felder werden nicht gespeichert');
erwarteFehler(fn() => $pruefen($basis + ['faellig_tage' => '366']), '365', 'Aufgabe: Tage über 365');
erwarteFehler(fn() => $pruefen($basis + ['faellig_tage' => '-1']), '365', 'Aufgabe: negative Tage');
erwarteFehler(fn() => $pruefen($basis + ['prioritaet' => 'dringend']), 'Priorität', 'Aufgabe: unbekannte Priorität');
erwarteFehler(fn() => $pruefen($basis + ['zustaendig_id' => (string)$adminBId]), 'Zuständig', 'Aufgabe: fremder Benutzer');
$aufgabeVon = fn(array $l) => $pr->aufgabe((int)$l['schritte'][0]['verweis_id']);
$a = $aufgabeVon($lauf($def([$basis + ['faellig_tage' => '0', 'zustaendig_id' => (string)$mitId, 'prioritaet' => 'hoch']]), 1));
pruefe($a['faellig_am'] === date('Y-m-d') && (int)$a['zustaendig_id'] === $mitId && $a['prioritaet'] === 'hoch', 'Aufgabe: 0 Tage, Zuständige und Priorität');
$alt = $def([$basis]);
$a = $aufgabeVon($lauf($alt, 1));
pruefe($a['faellig_am'] === null && (int)$a['zustaendig_id'] === $adminId && $a['prioritaet'] === 'normal', 'Aufgabe: alte Definition läuft wie bisher');
$d = $def([$basis + ['faellig_tage' => '5', 'zustaendig_id' => (string)$mitId]]);
$offen = $lauf($d, 1, false);
pruefe(str_contains($offen['schritte'][0]['vorschau'], '5 Tage') && str_contains($offen['schritte'][0]['vorschau'], 'Mia'), 'Aufgabe: Vorschau nennt Fälligkeit und Zuständige');
(new Benutzer($pdo, $org))->setzeRolleUndStatus($mitId, 'mitglied', false);
$e->ausfuehren((int)$offen['id'], $admin, 'Admin');
$s = $e->lauf((int)$offen['id'])['schritte'][0];
pruefe($s['status'] === 'fehler' && str_contains($s['meldung'], 'nicht mehr aktiv'), 'Aufgabe: inaktive Person ergibt Fehler');
pruefe(isset($wd->benutzerOptionen($mitId, 'Wer ausführt')[$mitId]), 'Editor: gespeicherte inaktive Person bleibt sichtbar');

// ---------- Nächster Schritt ----------
$kontakte = new Kontakte($pdo, $org);
$kid = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'email' => 'info@kunde.test', 'kunde' => 1]);
$crm = new Crm($pdo, $org);
$chance = fn(array $d = []) => $crm->speichern(null, $d + ['titel' => 'Beratung', 'phase' => 'angebot', 'wert' => '1.000,00', 'kontakt_id' => $kid, 'naechster_schritt' => 'Alt', 'naechster_schritt_am' => date('Y-m-d')]);
$schrittD = $def([['typ' => 'chance_schritt', 'text' => 'Nachfassen {firma}', 'tage' => '7']], 'chance_schritt_ueberfaellig');
$c = $chance();
$l = $lauf($schrittD, $c);
$neu = $crm->nachId($c);
pruefe($neu['naechster_schritt'] === 'Nachfassen Kunde AG' && $neu['naechster_schritt_am'] === date('Y-m-d', strtotime('+7 days')) && $crm->historie($c, 'schritt')[0]['text'] === 'Alt', 'Nächster Schritt: gesetzt, alter im Verlauf');
pruefe($l['schritte'][0]['verweis_typ'] === 'chance' && !str_contains($l['schritte'][0]['meldung'], 'offenen Listen'), 'Nächster Schritt: Verweis, kein Hinweis bei offener Chance');
pruefe(str_contains($lauf($schrittD, $chance(['phase' => 'gewonnen']))['schritte'][0]['meldung'], 'offenen Listen'), 'Nächster Schritt: Hinweis bei gewonnener Chance');
erwarteFehler(fn() => $pruefen(['typ' => 'chance_schritt', 'text' => 'x', 'tage' => '1'], 'rechnung_bezahlt'), 'passt nicht', 'Nächster Schritt nur bei Verkaufschancen');

// ---------- Rechnungsentwurf ----------
$rech = new Rechnungen($pdo, $org);
$entwurf = ['typ' => 'rechnung_entwurf', 'betreff' => 'Leistung {titel}', 'positionstext' => '{titel}', 'betrag' => '', 'ust_satz' => '19'];
$rd = $def([$entwurf], 'chance_gewonnen');
$c = $chance(['phase' => 'gewonnen']);
$l = $lauf($rd, $c);
$r = $rech->nachId((int)$l['schritte'][0]['verweis_id']);
pruefe($r['status'] === 'entwurf' && $r['betreff'] === 'Leistung Beratung' && Geld::ausDb($r['netto']) === 100000 && Geld::ausDb($r['brutto']) === 119000
    && (int)$crm->nachId($c)['rechnung_id'] === (int)$r['id'] && $r['faellig_am'] === date('Y-m-d', strtotime('+14 days')), 'Entwurf: Wert der Chance, verknüpft, 14 Tage');
$zahl = fn() => count($rech->liste());
$vorher = $zahl();
$l2 = $lauf($def([$entwurf], 'chance_gewonnen'), $c);
pruefe($zahl() === $vorher && (int)$l2['schritte'][0]['verweis_id'] === (int)$r['id'] && str_contains($l2['schritte'][0]['meldung'], 'schon'), 'Entwurf: keine zweite Rechnung zur Chance');
$s = $lauf($rd, $chance(['wert' => '', 'phase' => 'gewonnen']))['schritte'][0];
pruefe($s['status'] === 'fehler' && str_contains($s['meldung'], 'Betrag'), 'Entwurf: ohne Wert Fehler');
$s = $lauf($rd, $chance(['kontakt_id' => '', 'phase' => 'gewonnen']))['schritte'][0];
pruefe($s['status'] === 'fehler' && str_contains($s['meldung'], 'Kontakt'), 'Entwurf: ohne Kontakt Fehler');
erwarteFehler(fn() => $pruefen($entwurf, 'rechnung_bezahlt'), 'Betrag', 'Entwurf: Betrag Pflicht außerhalb von Chancen');
erwarteFehler(fn() => $pruefen(['betrag' => '0'] + $entwurf, 'chance_gewonnen'), 'Betrag', 'Entwurf: Betrag 0');
erwarteFehler(fn() => $pruefen(['ust_satz' => '16'] + $entwurf, 'chance_gewonnen'), 'Umsatzsteuer', 'Entwurf: unbekannter Steuersatz');
erwarteFehler(fn() => $pruefen(['betrag' => '5'] + $entwurf, 'bestellung_lieferverzug'), 'passt nicht', 'Entwurf nicht bei Lieferantenvorgängen');
erwarteFehler(fn() => $pruefen(['betrag' => '5'] + $entwurf), 'Kontakt', 'Entwurf nicht beim eigenen Auslöser');

// ---------- Rechnungsentwurf bei Kleinunternehmern ----------
[$orgK, $adminKId] = testOrg($pdo, 'ws-ku', 'euer', ['steuernummer' => '203/111/33333']);
$pdo->prepare('UPDATE kbs_organisationen SET kleinunternehmer = 1 WHERE id = ?')->execute([$orgK]);
$adminK = (new Benutzer($pdo, $orgK))->nachId($adminKId);
$wdK = new WorkflowDefinitionen($pdo, $orgK);
$eK = new WorkflowEngine($pdo, $orgK);
$crmK = new Crm($pdo, $orgK);
$kidK = (new Kontakte($pdo, $orgK))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Klein KG', 'kunde' => 1]);
$dK = $wdK->nachId($wdK->speichern(null, ['name' => 'K', 'bereich' => 'crm', 'ausloeser' => 'chance_gewonnen', 'parameter' => [], 'schritte' => [$entwurf]], $adminK));
$laufK = $eK->ausloesen($dK, $crmK->speichern(null, ['titel' => 'Beratung', 'phase' => 'gewonnen', 'wert' => '1.000,00', 'kontakt_id' => $kidK]), null);
$vorschauK = $eK->lauf($laufK)['schritte'][0]['vorschau'];
pruefe(str_contains($vorschauK, 'Umsatzsteuer: 0 % (Kleinunternehmer)') && !str_contains($vorschauK, '19 %'), 'Kleinunternehmer: Vorschau nennt 0 %');
$eK->ausfuehren($laufK, $adminK, 'Admin');
$r = (new Rechnungen($pdo, $orgK))->nachId((int)$eK->lauf($laufK)['schritte'][0]['verweis_id']);
pruefe($r !== null && (int)$r['positionen'][0]['ust_satz'] === 0 && Geld::ausDb($r['ust']) === 0 && Geld::ausDb($r['brutto']) === 100000, 'Kleinunternehmer: Entwurf ohne Umsatzsteuer');
pruefe(str_contains($lauf($rd, $chance(['phase' => 'gewonnen']), false)['schritte'][0]['vorschau'], 'Umsatzsteuer: 19 %'), 'Regelbesteuert: Vorschau nennt den gewählten Satz');
