<?php
// Restpunkte aus Paket 2: unklarer Versand, veraltete Formulare, Hinweistexte, KI-Assistent-Freigabe, Randfälle
$pdo = Db::get();
[$org, $adminId] = testOrg($pdo, 'wr-a', 'euer', ['steuernummer' => '203/111/44444']);
$ben = new Benutzer($pdo, $org);
$admin = $ben->nachId($adminId);
$einladen = fn(string $name, string $rolle) => $ben->einladen(['name' => $name, 'email' => strtolower($name) . '@wr.test', 'benutzername' => strtolower($name) . '-wr'], $rolle,
    (new Organisationen($pdo))->nachId($org), 'u', fn() => null);
$zoeId = $einladen('Zora', 'admin');
$maxId = $einladen('Mats', 'mitglied');
$wd = new WorkflowDefinitionen($pdo, $org);
$e = new WorkflowEngine($pdo, $org);
$crm = new Crm($pdo, $org);
$pr = new Projekte($pdo, $org);
$rech = new Rechnungen($pdo, $org);
$kontakte = new Kontakte($pdo, $org);
$firma = str_repeat('F', 100);
$kid = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => $firma, 'email' => 'info@kunde.test', 'kunde' => 1]);
$ap = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Eva', 'nachname' => 'Ap', 'email' => 'eva@kunde.test', 'firma_id' => $kid]);
$pid = $pr->speichern(null, ['name' => 'P', 'status' => 'aktiv']);
$def = fn(array $schritte, string $ausloeser = 'manuell', string $bereich = 'crm') => $wd->nachId($wd->speichern(null, ['name' => 'R', 'bereich' => $bereich, 'ausloeser' => $ausloeser,
    'parameter' => $ausloeser === 'manuell' ? ['name' => 'Start'] : [], 'schritte' => $schritte], $admin));
$chance = fn(array $x = []) => $crm->speichern(null, $x + ['titel' => 'Beratung', 'phase' => 'angebot', 'wert' => '1.000,00', 'kontakt_id' => $kid, 'ansprechpartner_id' => $ap]);
$logAlt = ini_set('error_log', sys_get_temp_dir() . '/kbs-test-error.log');
$post = [];
$fange = function (array $m) use (&$post): void { $post[] = $m; };
MarketingMail::$abfangen = $fange;

// ---------- Unklarer Versand: Mail raus, „erledigt“ nicht gespeichert ----------
$md = $def([['typ' => 'mail_senden', 'betreff' => 'B', 'text' => 'T']], 'chance_gewonnen');
$haken = ['an' => 'a@x.test', 'betreff' => 'B', 'text' => 'T', 'senden' => true];
$stoerung = function () use ($pdo, $org, $e, $md, $chance, $admin, $haken): int {
    $id = $e->ausloesen($md, $chance(), null);
    $pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_erledigt');
    $pdo->exec("CREATE TRIGGER kbs_wf_test_erledigt BEFORE UPDATE ON kbs_workflow_schritte FOR EACH ROW IF NEW.org_id = $org AND NEW.status = 'erledigt' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test'; END IF");
    $e->ausfuehren($id, $admin, 'Admin', ['s1' => $haken]);
    $pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_erledigt');
    return $id;
};
$id = $stoerung();
$ein = $e->lauf($id)['schritte'][0]['eingabe'];
pruefe(count($post) === 1 && ($ein['unklar'] ?? '') !== '' && $ein['senden'] === false, 'Unklar: nach der Störung ist das Häkchen entfernt und der Ausgang als unklar vermerkt');
$stand = $e->lauf($id);
erwarteFehler(fn() => $e->ausfuehren($id, $admin, 'Admin', WorkflowEngine::eingabenAusFormular($stand, ['s1' => ['an' => 'a@x.test', 'betreff' => 'B', 'text' => 'T', 'senden' => '1']])),
    'unklar', 'Unklar: erneut abgeschicktes altes Formular wird abgelehnt');
pruefe(count($post) === 1 && ($e->lauf($id)['schritte'][0]['eingabe']['unklar'] ?? '') === $ein['unklar'], 'Unklar: dabei geht nichts raus, der Vermerk bleibt');
$e->ausfuehren($id, $admin, 'Admin');
$s = $e->lauf($id)['schritte'][0];
pruefe(count($post) === 1 && $s['status'] === 'uebersprungen' && str_contains($s['meldung'], 'Nicht erneut gesendet'), 'Unklar: Wiederholen ohne Bestätigung sendet nicht');
$id = $stoerung();
$post = [];
$token = $e->lauf($id)['schritte'][0]['eingabe']['unklar'];
$e->ausfuehren($id, $admin, 'Admin', WorkflowEngine::eingabenAusFormular($e->lauf($id), ['s1' => ['an' => 'a@x.test', 'betreff' => 'B', 'text' => 'T', 'senden' => '1', 'unklar_gesehen' => $token]]));
pruefe(count($post) === 1 && $e->lauf($id)['status'] === 'erledigt', 'Unklar: nach gesehenem Hinweis und gesetztem Häkchen wird gesendet');
// Abbruch mitten im Versand (kein gemeldeter Versandfehler)
MarketingMail::$abfangen = function (): void { throw new Error('Abbruch'); };
$id = $e->ausloesen($md, $chance(), null);
$e->ausfuehren($id, $admin, 'Admin');
pruefe(($e->lauf($id)['schritte'][0]['eingabe']['unklar'] ?? '') !== '', 'Unklar: Abbruch im Versand gilt als unklar');
// Gemeldeter Versandfehler ist eindeutig: Häkchen bleibt
MarketingMail::$abfangen = function (): void { throw new RuntimeException('SMTP weg'); };
$id = $e->ausloesen($md, $chance(), null);
$e->ausfuehren($id, $admin, 'Admin');
$ein = $e->lauf($id)['schritte'][0]['eingabe'];
pruefe($ein['senden'] === true && !isset($ein['unklar']), 'Unklar: nicht nach einem gemeldeten Versandfehler');
MarketingMail::$abfangen = $fange;

// ---------- Veraltetes Formular zu verworfenen Läufen ----------
$id = $e->ausloesen($md, $chance(), null);
$e->verwerfen($id);
erwarteFehler(fn() => $e->ausfuehren($id, $admin, 'Admin', WorkflowEngine::eingabenAusFormular($e->lauf($id), [])), 'bereits', 'Verworfen: passende Meldung statt „Angaben fehlen“');
$id = $e->ausloesen($md, $chance(), null);
erwarteFehler(fn() => WorkflowEngine::eingabenAusFormular($e->lauf($id), []), 'Angaben zu einer E-Mail fehlen', 'Offen: fehlende Mailangaben werden gemeldet');

// ---------- Nächster Schritt: Hinweistext ----------
$s = ['typ' => 'chance_schritt', 'text' => '{firma} {firma}', 'tage' => '7'];
$cd = $def([$s], 'chance_gewonnen');
$c = $chance(['phase' => 'gewonnen']);
$id = $e->ausloesen($cd, $c, null);
$vorschau = $e->lauf($id)['schritte'][0]['vorschau'];
pruefe(str_contains($vorschau, $firma) && str_contains($vorschau, 'in 7 Tagen'), 'Vorschau: nächster Schritt mit Text und Frist');
$e->ausfuehren($id, $admin, 'Admin');
$meldung = $e->lauf($id)['schritte'][0]['meldung'];
$hilfe = SuiteHilfe::THEMEN['Workflows'][1];
pruefe(str_contains($meldung, 'offenen Listen (Board') && !str_contains($meldung, 'nur in der Chance'), 'Nächster Schritt: Hinweis nennt nur die offenen Listen');
pruefe(str_contains($hilfe, 'offenen Listen (Board') && !str_contains($hilfe, 'nur in der Chance') && str_contains($hilfe, 'Automatisierung → Workflows') && !str_contains($hilfe, 'Vertrieb → Workflows'), 'Hilfe: Einschränkung und Menüpfad stimmen');
pruefe(mb_strlen($crm->nachId($c)['naechster_schritt']) === 190, 'Nächster Schritt: auf 190 Zeichen gekürzt');

// ---------- Rechnungsentwurf: Randfälle ----------
$re = ['typ' => 'rechnung_entwurf', 'betreff' => 'Abschlag', 'positionstext' => '{firma} {firma} {firma}', 'betrag' => '500', 'ust_satz' => '19', 'faellig_tage' => '0'];
$rd = $def([['positionstext' => 'Anzahlung'] + $re], 'chance_gewonnen'); // ohne Kontakt bliebe {firma} leer
$einzel = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Ole', 'nachname' => 'Solo']); // ohne Firma: Die Chance bekommt keinen Kontakt
$id = $e->ausloesen($rd, $chance(['phase' => 'gewonnen', 'kontakt_id' => '', 'ansprechpartner_id' => $einzel]), null);
$vorschau = $e->lauf($id)['schritte'][0]['vorschau'];
pruefe(str_contains($vorschau, 'Betreff: Abschlag') && str_contains($vorschau, 'Position: Anzahlung') && str_contains($vorschau, 'Betrag: 500,00 € netto') && str_contains($vorschau, 'Zahlbar in 0 Tagen'), 'Vorschau: Rechnungsentwurf nennt alle Festlegungen');
$e->ausfuehren($id, $admin, 'Admin');
$r = $rech->nachId((int)$e->lauf($id)['schritte'][0]['verweis_id']);
pruefe($r !== null && (int)$r['kontakt_id'] === $einzel && Geld::ausDb($r['netto']) === 50000 && $r['faellig_am'] === date('Y-m-d'), 'Entwurf: fester Betrag, zahlbar sofort, Ansprechpartner ersatzweise');
$kontaktProjekt = $pr->speichern(null, ['name' => 'K', 'status' => 'aktiv', 'kontakt_id' => $kid]);
$aufgabeId = $pr->aufgabeSpeichern(null, ['projekt_id' => $kontaktProjekt, 'titel' => 'Liefern']);
$ad = $def([['positionstext' => 'Leistung'] + $re], 'aufgabe_ueberfaellig', 'projekte');
$id = $e->ausloesen($ad, $aufgabeId, null);
$e->ausfuehren($id, $admin, 'Admin');
$r = $rech->nachId((int)$e->lauf($id)['schritte'][0]['verweis_id']);
pruefe($r !== null && (int)$r['kontakt_id'] === $kid && $r['chance_id'] === null, 'Entwurf: aus einer Aufgabe, ohne Chance');
$ld = $def([['betrag' => ''] + $re], 'chance_gewonnen');
$c = $chance(['phase' => 'gewonnen']);
$zahl = count($rech->liste());
$pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_chance');
$pdo->exec("CREATE TRIGGER kbs_wf_test_chance BEFORE UPDATE ON kbs_crm_chancen FOR EACH ROW IF NEW.org_id = $org THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test'; END IF");
$id = $e->ausloesen($ld, $c, null);
$e->ausfuehren($id, $admin, 'Admin');
$pdo->exec('DROP TRIGGER IF EXISTS kbs_wf_test_chance');
pruefe($e->lauf($id)['status'] === 'fehler' && count($rech->liste()) === $zahl && !$pdo->inTransaction(), 'Entwurf: scheitert die Verknüpfung, bleibt kein Entwurf liegen');
$e->ausfuehren($id, $admin, 'Admin');
pruefe(count($rech->liste()) === $zahl + 1 && (int)$crm->nachId($c)['rechnung_id'] > 0, 'Entwurf: Wiederholen legt genau einen an');
$r = $rech->nachId((int)$crm->nachId($c)['rechnung_id']);
pruefe(mb_strlen($r['positionen'][0]['text']) === 255, 'Entwurf: Positionstext auf 255 Zeichen gekürzt');

// ---------- Benachrichtigung: Vorschau warnt, kein zweiter Versand ----------
$mails = [];
Mail::$abfangen = function (string $an) use (&$mails): void { $mails[] = $an; };
$bs = ['typ' => 'benachrichtigung', 'empfaenger_id' => (string)$zoeId, 'betreff' => 'B', 'text' => 'T'];
$bd = $def([$bs]);
$id = $e->ausloesen($bd, 1, null);
pruefe(!str_contains($e->lauf($id)['schritte'][0]['vorschau'], 'Achtung'), 'Vorschau: aktive Person ohne Warnung');
$mid = (new Personal($pdo, $org))->mitarbeiterSpeichern(null, ['vorname' => 'A', 'nachname' => 'B', 'eintritt' => date('Y-m-d'), 'arbeitstage' => [1], 'urlaubstage' => '30', 'vertragsart' => 'unbefristet']);
$pd = $def([$bs], 'personal_frist', 'personal');
$pl = $e->ausloesen($pd, $mid, null, 'probe:' . date('Y-m-d'));
$ben->setzeRolleUndStatus($zoeId, 'mitglied', true);
pruefe(str_contains($e->lauf($pl)['schritte'][0]['vorschau'], 'Achtung: Zora ist kein Administrator mehr'), 'Vorschau: warnt bei verlorener Rolle');
$ben->setzeRolleUndStatus($zoeId, 'mitglied', false);
pruefe(str_contains($e->lauf($id)['schritte'][0]['vorschau'], 'Achtung: Der Empfänger Zora ist nicht mehr aktiv'), 'Vorschau: warnt bei inaktiver Person');
erwarteFehler(fn() => $wd->pruefen(['name' => 'R', 'bereich' => 'crm', 'ausloeser' => 'manuell', 'parameter' => ['name' => 'Start'], 'schritte' => [$bs]]), 'Empfänger', 'Speichern: inaktiver Empfänger derselben Organisation');
erwarteFehler(fn() => $wd->pruefen(['name' => 'R', 'bereich' => 'crm', 'ausloeser' => 'manuell', 'parameter' => ['name' => 'Start'],
    'schritte' => [['typ' => 'aufgabe', 'projekt_id' => (string)$pid, 'titel' => 'x', 'zustaendig_id' => (string)$zoeId]]]), 'Zuständig', 'Speichern: inaktive Zuständige derselben Organisation');
$opt = $wd->benutzerOptionen($zoeId, 'x');
pruefe(str_contains($opt[$zoeId] ?? '', 'nicht mehr wählbar: Zora'), 'Editor: inaktive Person ist als nicht mehr wählbar markiert');
$nur = $wd->benutzerOptionen(null, 'x', true);
pruefe(isset($nur[$adminId]) && !isset($nur[$maxId]), 'Editor: Auswahl nur für Administratoren');
$vorschau = $e->lauf($e->ausloesen($def([['typ' => 'aufgabe', 'projekt_id' => (string)$pid, 'titel' => 'x', 'prioritaet' => 'hoch']]), 1, null))['schritte'][0]['vorschau'];
pruefe(str_contains($vorschau, 'Priorität: Hoch'), 'Vorschau: Priorität');
// Erledigte Benachrichtigung wird beim Wiederholen nicht erneut gesendet
$weg = $pr->speichern(null, ['name' => 'Weg', 'status' => 'aktiv']);
$zd = $def([['empfaenger_id' => (string)$maxId] + $bs, ['typ' => 'aufgabe', 'projekt_id' => (string)$weg, 'titel' => 'x']]);
$pr->loeschen($weg);
$id = $e->ausloesen($zd, 1, null);
$mails = [];
$e->ausfuehren($id, $admin, 'Admin');
$e->ausfuehren($id, $admin, 'Admin');
pruefe(count($mails) === 1 && $e->lauf($id)['status'] === 'fehler', 'Benachrichtigung: erledigter Schritt sendet beim Wiederholen nicht erneut');
$id = $e->ausloesen($zd, 2, null);
$pdo->prepare('DELETE FROM kbs_benutzer WHERE id = ? AND org_id = ?')->execute([$maxId, $org]);
$mails = [];
pruefe(str_contains($e->lauf($id)['schritte'][0]['vorschau'], 'Achtung: Der Empfänger ist nicht mehr aktiv (gelöscht)'), 'Vorschau: warnt bei gelöschter Person');
$e->ausfuehren($id, $admin, 'Admin');
pruefe($mails === [] && str_contains($e->lauf($id)['schritte'][0]['meldung'], 'gelöscht'), 'Benachrichtigung: gelöschte Person sendet nichts');
Mail::$abfangen = null;

// ---------- Laufliste: ohne Vorschauen, gelöschter Bezug ----------
$c = $chance();
$id = $e->ausloesen($md, $c, null);
$crm->loeschen($c);
$orgDaten = Apps::mitBenutzer((new Organisationen($pdo))->nachId($org), $admin);
$liste = array_column($e->liste($orgDaten), null, 'id');
pruefe(($liste[$id]['bezug_titel'] ?? '') === '(gelöscht)', 'Laufliste: gelöschter Bezug');
pruefe(($liste[$id]['schritte'][0]['vorschau'] ?? null) === '' && ($liste[$id]['schritte'][0]['eingabe'] ?? null) === null, 'Laufliste: berechnet keine Vorschauen und Mailvorschläge');
MarketingMail::$abfangen = null;
ini_set('error_log', (string)$logAlt);

// ---------- KI-Assistent: Freigabe ----------
$lang = 'Guten Tag, ' . str_repeat('sehr ', 60) . 'ENDE';
$v = ['name' => 'W', 'ausloeser' => 'chance_gewonnen', 'bereich' => 'crm', 'schritte' => [
    ['typ' => 'mail_senden', 'betreff' => 'B', 'text' => $lang],
    ['typ' => 'aufgabe', 'projekt_id' => $pid, 'titel' => 'T', 'zustaendig_id' => $adminId],
    ['typ' => 'rechnung_entwurf', 'betreff' => 'R', 'positionstext' => 'P', 'ust_satz' => '19'],
]];
$b = Agent::beschreibung('workflow_vorschlagen', $v);
pruefe(str_contains($b, 'ENDE'), 'KI-Assistent: Freigabe zeigt lange Texte vollständig');
pruefe(str_contains($b, 'zuständig ist, wer den Lauf ausführt'), 'KI-Assistent: Freigabe nennt die Zuständigkeit');
pruefe(str_contains($b, '19 %'), 'KI-Assistent: regelbesteuert mit gewähltem Satz');
$bk = Agent::beschreibung('workflow_vorschlagen', $v, true);
pruefe(str_contains($bk, '0 % (Kleinunternehmer)') && !str_contains($bk, '19 %'), 'KI-Assistent: Kleinunternehmer mit 0 %');
