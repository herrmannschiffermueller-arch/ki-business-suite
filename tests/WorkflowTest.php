<?php
// Workflows: Auslöser „Verkaufschance gewonnen“, Prüfung für die Kontrollansicht, Ausführung mit Forderungsbuchung,
// Mailversand mit PDF und Archiv, Fehler und Wiederholung, Mandantentrennung; Forderung bei Stellen, Zahlung und Storno.
$pdo = Db::get();
$mails = [];
$mailAbfangen = function (array $m) use (&$mails): void {
    $mails[] = $m;
};
MarketingMail::$abfangen = $mailAbfangen;

[$a, $adminA] = testOrg($pdo, 'wf-a', 'doppik', ['steuernummer' => '203/111/22222', 'iban' => 'DE89370400440532013000']);
[$b, $adminB] = testOrg($pdo, 'wf-b', 'euer', ['steuernummer' => '203/333/44444']);
$kA = new Kontakte($pdo, $a);
$firma = $kA->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Marktplatz 3', 'plz' => '91541', 'ort' => 'Rothenburg', 'kunde' => 1, 'email' => 'info@kunde.test']);
$eva = $kA->speichern(null, ['typ' => 'person', 'anrede' => 'Frau', 'vorname' => 'Eva', 'nachname' => 'Kundin', 'firma_id' => $firma, 'email' => 'eva@kunde.test']);
$crmA = new Crm($pdo, $a);
$ch = $crmA->speichern(null, ['titel' => 'Beratungsprojekt', 'kontakt_id' => $firma, 'ansprechpartner_id' => $eva, 'phase' => 'verhandlung', 'wert' => '5.000,00']);
$rech = new Rechnungen($pdo, $a);
$dp = new DpBuchungen($pdo, $a);
$wfA = new Workflows($pdo, $a);
$wfB = new Workflows($pdo, $b);

// ---------- Auslöser ----------
pruefe($crmA->setzePhase($ch, 'gewonnen') === true, 'Phase auf „Gewonnen“ meldet einen neuen Gewinn');
pruefe($crmA->setzePhase($ch, 'gewonnen') === false, 'Erneut „Gewonnen“ ist kein neuer Gewinn');
pruefe(Workflows::chanceGewonnenAktiv(['apps_aus' => '', 'testzeitraum' => 0, 'paket' => 'komplett'])
    && !Workflows::chanceGewonnenAktiv(['apps_aus' => 'rechnungen', 'testzeitraum' => 0, 'paket' => null])
    && !Workflows::chanceGewonnenAktiv(['apps_aus' => 'crm', 'testzeitraum' => 0, 'paket' => null]), 'Workflow braucht CRM und Rechnungen');
$lid = $wfA->ausloesen('chance_gewonnen', $ch, $adminA);
$l = $wfA->lauf($lid);
pruefe($l['status'] === 'zu_pruefen' && $l['schritte']['entwurf']['status'] === 'erledigt' && $l['schritte']['stellen']['status'] === 'geplant'
    && array_keys($l['schritte']) === ['entwurf', 'stellen', 'buchen', 'mail', 'archiv'], 'Auslöser legt den Lauf zur Prüfung an, Entwurf ist erstellt');
$rid = (int)$l['schritte']['entwurf']['verweis_id'];
pruefe($rech->nachId($rid)['status'] === 'entwurf' && (int)$crmA->nachId($ch)['rechnung_id'] === $rid, 'Rechnungsentwurf hängt an der Chance');
pruefe($wfA->ausloesen('chance_gewonnen', $ch, $adminA) === $lid && count($wfA->liste()) === 1, 'Erneutes Auslösen zeigt denselben Lauf');
pruefe($wfA->laufZuBezug('chance_gewonnen', $ch)['id'] == $lid && $wfA->anzahlOffen() === 1, 'Lauf zur Chance und Zahl offener Workflows');
pruefe($wfB->lauf($lid) === null && $wfB->liste() === [] && $wfB->anzahlOffen() === 0, 'Org B sieht den Lauf von Org A nicht');
erwarteFehler(fn() => $wfB->ausfuehren($lid, ['mit_mail' => false], $adminB, 'X'), 'nicht gefunden', 'Org B kann den Lauf nicht ausführen');
erwarteFehler(fn() => $wfB->verwerfen($lid), 'nicht gefunden', 'Org B kann den Lauf nicht verwerfen');

// ---------- Unterlagen im CRM (landen sofort im Archiv, nie doppelt) ----------
$archivA = Archiv::fuerOrg($pdo, $a);
$tmp = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($tmp, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n% Angebot Kunde AG\n");
$datei = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'name' => 'Angebot Kunde AG.pdf'];
$u = $crmA->unterlageHochladen($ch, $datei, 'geschaeftsbrief', $adminA, false);
pruefe($u['neu'] === true && $u['quelle'] === 'crm' && $u['bezug_typ'] === 'chance' && (int)$u['bezug_id'] === $ch && $u['dateiname'] === 'Angebot Kunde AG.pdf'
    && $u['dokumentart'] === 'geschaeftsbrief' && str_starts_with((string)$archivA->inhalt($u), '%PDF'), 'Unterlage aus dem CRM liegt sofort im Archiv (Bezug Verkaufschance)');
$u2 = $crmA->unterlageHochladen($ch, ['name' => 'Angebot Kopie.pdf'] + $datei, 'vertrag', $adminA, false);
pruefe($u2['neu'] === false && (int)$u2['id'] === (int)$u['id'] && count($crmA->unterlagen($ch)) === 1, 'Dieselbe Datei erneut hochgeladen: nicht doppelt archiviert');
pruefe(count(array_filter($crmA->aktivitaeten($ch), fn($x) => str_contains($x['text'], $u['archivnummer']))) === 1, 'Upload im Verlauf der Chance vermerkt (einmal)');
erwarteFehler(fn() => $crmA->unterlageHochladen($ch, $datei, 'personalunterlage', $adminA, false), 'Dokumentart', 'Nur Dokumentarten für Unterlagen');
erwarteFehler(fn() => (new Crm($pdo, $b))->unterlageHochladen($ch, $datei, 'vertrag', $adminB, false), 'nicht gefunden', 'Org B kann keine Unterlage an die Chance von Org A hängen');
erwarteFehler(fn() => $crmA->unterlageHochladen($ch, null, 'vertrag', $adminA, false), 'Datei auswählen', 'Ohne Datei abgelehnt');
pruefe($archivA->bezugPruefen('chance', $ch) && !Archiv::fuerOrg($pdo, $b)->bezugPruefen('chance', $ch), 'Bezug Verkaufschance gehört zur eigenen Organisation');
// Neue Verkaufschance gleich mit Unterlagen anlegen, später weitere ergänzen (mehrere Dateien auf einmal)
$tmpNeu = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($tmpNeu, "Anfrage der Neu GmbH vom " . date('d.m.Y'));
$tmpZwei = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($tmpZwei, "Gesprächsnotiz Neu GmbH " . uniqid());
$tmpDrei = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($tmpDrei, "Angebotsentwurf Neu GmbH " . uniqid());
$mehrfach = Crm::dateienAusUpload(['name' => ['Anfrage Neu GmbH.txt', ''], 'tmp_name' => [$tmpNeu, ''], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], 'size' => [1, 0], 'type' => ['', '']]);
pruefe(count($mehrfach) === 1 && $mehrfach[0]['name'] === 'Anfrage Neu GmbH.txt' && Crm::dateienAusUpload(null) === [], 'Mehrfach-Upload: leere Felder fallen weg');
$anzahlChancen = count($crmA->liste());
$e = $crmA->speichernMitUnterlagen(null, ['titel' => 'Chance mit Anfrage'], $mehrfach, 'sonstiges', $adminA, false);
pruefe(count($e['unterlagen']) === 1 && $e['unterlagen'][0]['neu'] === true && $e['unterlagen'][0]['bezug_typ'] === 'chance' && (int)$e['unterlagen'][0]['bezug_id'] === $e['id']
    && $e['unterlagen'][0]['dokumentart'] === 'sonstiges' && count($crmA->unterlagen($e['id'])) === 1, 'Neue Chance mit Unterlage: Datei liegt im Archiv an der neuen Chance');
$e1 = $crmA->speichernMitUnterlagen($e['id'], ['titel' => 'Chance mit Anfrage'], [['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmpZwei, 'name' => 'Notiz.txt'],
    ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmpDrei, 'name' => 'Angebot.txt']], 'geschaeftsbrief', $adminA, false);
pruefe($e1['id'] === $e['id'] && count($e1['unterlagen']) === 2 && count($crmA->unterlagen($e['id'])) === 3, 'Beim Bearbeiten weitere Dateien auf einmal archiviert');
$e2 = $crmA->speichernMitUnterlagen(null, ['titel' => 'Chance ohne Datei'], [], '', $adminA, false);
pruefe($e2['unterlagen'] === [] && $crmA->unterlagen($e2['id']) === [], 'Neue Chance ohne Datei: angelegt, nichts archiviert');
erwarteFehler(fn() => $crmA->speichernMitUnterlagen(null, ['titel' => 'Kaputt'], [['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmpNeu . '-fehlt', 'name' => 'x.pdf']], 'vertrag', $adminA, false), 'nicht hochgeladen', 'Ungültige Datei abgelehnt');
erwarteFehler(fn() => $crmA->speichernMitUnterlagen(null, ['titel' => 'Kaputt'], [['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmpNeu, 'name' => 'x.txt']], 'personalunterlage', $adminA, false), 'Dokumentart', 'Falsche Dokumentart abgelehnt');
pruefe(count($crmA->liste()) === $anzahlChancen + 2, 'Bei abgelehnter Datei entsteht keine Chance');
erwarteFehler(fn() => $crmA->speichernMitUnterlagen($e2['id'], ['titel' => 'Umbenannt'], [['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmpNeu . '-fehlt', 'name' => 'x.pdf']], 'vertrag', $adminA, false), 'nicht hochgeladen', 'Bearbeiten mit ungültiger Datei abgelehnt');
pruefe($crmA->nachId($e2['id'])['titel'] === 'Chance ohne Datei', 'Bei abgelehnter Datei bleibt die Chance unverändert');
@unlink($tmpNeu);
@unlink($tmpZwei);
@unlink($tmpDrei);
$archivVorher = (int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $a")->fetchColumn();

// ---------- Prüfung (Kontrollansicht) ----------
$p = $wfA->pruefen($l);
pruefe(count($p['unterlagen']) === 1 && (int)$p['unterlagen'][0]['id'] === (int)$u['id'], 'Kontrollansicht zeigt die Unterlage als bereits archiviert');
pruefe($p['sperren'] === [] && $p['fibu'] === 'doppik' && $p['archiv'] === true && $p['mail_hinweis'] === '', 'Prüfung: keine Sperren, doppelte Buchführung, Archiv an');
pruefe(array_column($p['buchung'], 'konto') === ['1200', '4400', '3806'] && $p['buchung'][0]['soll'] === 595000 && $p['buchung'][1]['haben'] === 500000
    && $p['buchung'][2]['haben'] === 95000 && str_contains($p['buchung'][0]['bezeichnung'], 'Forderungen'), 'Vorschau: Forderungen 1200 an Erlöse 4400 und USt 3806');
pruefe($p['mail']['an'] === 'eva@kunde.test' && str_starts_with($p['mail']['text'], 'Sehr geehrte Frau Kundin,') && str_contains($p['mail']['text'], 'DE89370400440532013000')
    && str_contains($p['mail']['betreff'], Rechnungen::PLATZHALTER_NUMMER) && str_contains($p['mail']['text'], '5.950,00 €'), 'Mailvorschlag an die Ansprechpartnerin mit Betrag, IBAN und Platzhalter');
erwarteFehler(fn() => $wfA->ausfuehren($lid, ['mit_mail' => true, 'an' => 'keine-adresse'], $adminA, 'Admin'), 'gültige E-Mail', 'Ungültige Adresse wird vorab abgelehnt');
pruefe($rech->nachId($rid)['status'] === 'entwurf' && $wfA->lauf($lid)['status'] === 'zu_pruefen', 'Nach abgelehnter Eingabe ist nichts gestellt');

// ---------- Ausführung: Versandfehler, dann erneut ----------
MarketingMail::$abfangen = function (): void {
    throw new RuntimeException('SMTP-Server nicht erreichbar');
};
$wfA->ausfuehren($lid, ['mit_mail' => true] + $p['mail'], $adminA, 'Admin wf-a');
$l = $wfA->lauf($lid);
$r = $rech->nachId($rid);
pruefe($l['status'] === 'fehler' && $l['schritte']['mail']['status'] === 'fehler' && str_contains((string)$l['schritte']['mail']['meldung'], 'SMTP'), 'Versandfehler hält den Lauf mit Meldung an');
pruefe($r['status'] === 'offen' && preg_match('/^RE-00001-\d{4}$/', (string)$r['nummer']) === 1 && $l['schritte']['stellen']['status'] === 'erledigt'
    && $l['schritte']['buchen']['status'] === 'erledigt' && $l['schritte']['archiv']['status'] === 'erledigt', 'Gestellt, gebucht und archiviert trotz Versandfehler');
$fb = $dp->buchung((int)$r['forderung_buchung_id']);
$nr = array_column($fb['zeilen'], 'nummer');
sort($nr);
pruefe($nr === ['1200', '3806', '4400'] && $fb['datum'] === $r['datum'] && (int)$fb['rechnung_id'] === $rid
    && $l['schritte']['buchen']['verweis_typ'] === 'dp_buchung', 'Forderungsbuchung zum Rechnungsdatum mit Verweis');
pruefe(count(Archiv::fuerOrg($pdo, $a)->zuBezug('rechnung', $rid)) === 1 && $l['schritte']['archiv']['verweis_typ'] === 'archiv', 'PDF liegt im Archiv');

MarketingMail::$abfangen = $mailAbfangen;
$mails = [];
$wfA->ausfuehren($lid, ['mit_mail' => true] + $p['mail'], $adminA, 'Admin wf-a');
$l = $wfA->lauf($lid);
$r = $rech->nachId($rid);
pruefe($l['status'] === 'erledigt' && count(array_filter($l['schritte'], fn($s) => $s['status'] === 'erledigt')) === 5 && $l['ausgefuehrt_von'] == $adminA,
    'Erneut versucht: alle fünf Schritte erledigt');
pruefe(count($mails) === 1 && $mails[0]['an'] === 'eva@kunde.test' && $mails[0]['an_name'] === 'Eva Kundin' && $mails[0]['betreff'] === 'Rechnung ' . $r['nummer'] . ' – Test wf-a GmbH'
    && str_contains($mails[0]['text'], 'Rechnung ' . $r['nummer'] . ' vom') && !str_contains($mails[0]['text'], 'abmelden') && $mails[0]['kopf'] === [],
    'Mail an die Ansprechpartnerin mit Nummer, ohne Abmeldelink');
pruefe(($mails[0]['anhaenge'][0]['name'] ?? '') === Rechnungen::dateiname($r) && str_starts_with((string)$mails[0]['anhaenge'][0]['inhalt'], '%PDF'), 'Rechnungs-PDF als Anhang');
pruefe($r['versendet_an'] === 'eva@kunde.test' && $r['versendet_am'] !== null, 'Versand an der Rechnung vermerkt');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_dp_buchungen WHERE org_id = $a")->fetchColumn() === 1 && $r['nummer'] === 'RE-00001-' . substr($r['datum'], 0, 4),
    'Wiederholung stellt und bucht nicht noch einmal');
pruefe(count(array_filter($crmA->aktivitaeten($ch), fn($x) => $x['art'] === 'mail')) === 1, 'CRM-Verlauf vermerkt den Versand');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $a")->fetchColumn() === $archivVorher + 1
    && str_contains((string)$l['schritte']['archiv']['meldung'], 'nicht erneut abgelegt'), 'Workflow legt nur das Rechnungs-PDF ab, die CRM-Unterlage nicht noch einmal');
$pdfDatei = tempnam(sys_get_temp_dir(), 'kbs');
file_put_contents($pdfDatei, $archivA->inhalt(Archiv::fuerOrg($pdo, $a)->zuBezug('rechnung', $rid)[0]));
$u3 = $crmA->unterlageHochladen($ch, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $pdfDatei, 'name' => 'Rechnung.pdf'], 'buchungsbeleg', $adminA, false);
pruefe($u3['neu'] === false && $u3['bezug_typ'] === 'rechnung', 'Das archivierte Rechnungs-PDF im CRM hochgeladen: nicht doppelt archiviert');
@unlink($pdfDatei);
@unlink($tmp);
erwarteFehler(fn() => $wfA->ausfuehren($lid, ['mit_mail' => false], $adminA, 'X'), 'bereits', 'Erledigter Lauf läuft nicht noch einmal');
erwarteFehler(fn() => $wfA->verwerfen($lid), 'noch nicht ausgeführt', 'Erledigter Lauf lässt sich nicht verwerfen');
pruefe($wfA->anzahlOffen() === 0, 'Kein offener Workflow mehr');
$crmA->setzePhase($ch, 'verhandlung');
pruefe($crmA->setzePhase($ch, 'gewonnen') && $wfA->ausloesen('chance_gewonnen', $ch, $adminA) === null && count($wfA->liste()) === 1,
    'Zurücksetzen und erneut gewinnen legt keinen zweiten Lauf an');
$roh = Db::verbinden(KBS_TEST_DB);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]); // liest ohne Entschlüsseln
pruefe(str_starts_with((string)$roh->query("SELECT meldung FROM kbs_workflow_schritte WHERE lauf_id = $lid AND schritt = 'mail'")->fetchColumn(), Tresor::PRAEFIX)
    && str_starts_with((string)$roh->query("SELECT versendet_an FROM kbs_rechnungen WHERE id = $rid")->fetchColumn(), Tresor::PRAEFIX), 'Meldung und Empfänger verschlüsselt');

// ---------- Forderung: Zahlung, Storno, Altbestand ----------
$rech->bezahlt($rid, $r['datum']);
$jahrId = (int)(new DpJahre($pdo, $a))->fuerDatum($r['datum'])['id'];
$nr = array_column($dp->journal($jahrId, 1)[0]['zeilen'], 'nummer');
sort($nr);
pruefe($nr === ['1200', '1800'], 'Zahlungseingang: Bank 1800 an Forderungen 1200');
$r2 = $rech->entwurfSpeichern(null, ['kontakt_id' => $firma, 'datum' => date('Y-m-d')], [['text' => 'Nachtrag', 'menge' => '1', 'einzelpreis' => '100,00', 'ust_satz' => 7]]);
$rech->stellen($r2);
$fid = (int)$rech->nachId($r2)['forderung_buchung_id'];
$nr = array_column($dp->buchung($fid)['zeilen'], 'nummer');
sort($nr);
pruefe($nr === ['1200', '3801', '4300'], 'Forderung mit 7 % USt: 1200 an 4300 und 3801');
$rech->stornieren($r2);
pruefe($rech->nachId($r2)['status'] === 'storniert' && $dp->buchung($fid)['storniert'] === true, 'Storno der Rechnung storniert die Forderung');
$r3 = $rech->entwurfSpeichern(null, ['kontakt_id' => $firma, 'datum' => date('Y-m-d')], [['text' => 'Altbestand', 'menge' => '1', 'einzelpreis' => '100,00', 'ust_satz' => 19]]);
$rech->stellen($r3);
$pdo->prepare('UPDATE kbs_rechnungen SET forderung_buchung_id = NULL WHERE id = ?')->execute([$r3]);
$rech->bezahlt($r3, date('Y-m-d'));
$nr = array_column($dp->journal($jahrId, 1)[0]['zeilen'], 'nummer');
sort($nr);
pruefe($nr === ['1800', '3806', '4400'], 'Rechnung ohne Forderungsbuchung bucht beim Zahlungseingang wie bisher Bank an Erlöse');

// ---------- EÜR, Chance ohne Kontakt, ohne E-Mail ----------
$kB = new Kontakte($pdo, $b);
$crmB = new Crm($pdo, $b);
$chB = $crmB->speichern(null, ['titel' => 'Wartungsvertrag', 'phase' => 'angebot', 'wert' => '1.000,00']);
$crmB->setzePhase($chB, 'gewonnen');
$lb = $wfB->ausloesen('chance_gewonnen', $chB, $adminB);
$l = $wfB->lauf($lb);
pruefe($l['status'] === 'fehler' && $l['schritte']['entwurf']['status'] === 'fehler' && str_contains((string)$l['schritte']['entwurf']['meldung'], 'keinen Kontakt'),
    'Chance ohne Kontakt: Lauf mit Fehler und Grund');
pruefe($wfB->pruefen($l)['sperren'] !== [] && $wfB->pruefen($l)['rechnung'] === null, 'Prüfung zeigt, dass der Entwurf fehlt');
$firmaB = $kB->speichern(null, ['typ' => 'firma', 'firmenname' => 'Ohne Mail GmbH', 'strasse' => 'Gasse 1', 'plz' => '91541', 'ort' => 'Rothenburg']);
$crmB->speichern($chB, ['titel' => 'Wartungsvertrag', 'kontakt_id' => $firmaB, 'phase' => 'gewonnen', 'wert' => '1.000,00']);
$wfB->ausfuehren($lb, ['mit_mail' => false], $adminB, 'Admin wf-b');
$l = $wfB->lauf($lb);
$pb = $wfB->pruefen($l);
pruefe($l['status'] === 'erledigt' && $l['schritte']['entwurf']['status'] === 'erledigt' && $l['schritte']['stellen']['status'] === 'erledigt', 'Nach Zuordnen des Kontakts: Entwurf nachgeholt, gestellt');
pruefe($l['schritte']['buchen']['status'] === 'uebersprungen' && str_contains((string)$l['schritte']['buchen']['meldung'], 'Zahlungseingang')
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_euer_buchungen WHERE org_id = $b")->fetchColumn() === 0, 'EÜR: beim Stellen keine Buchung, Schritt übersprungen');
pruefe($l['schritte']['mail']['status'] === 'uebersprungen' && $pb['rechnung']['versendet_am'] === null, 'Ohne E-Mail ausgeführt: Versand übersprungen');
$chB2 = $crmB->speichern(null, ['titel' => 'Zweiter Auftrag', 'kontakt_id' => $firmaB, 'phase' => 'gewonnen', 'wert' => '200,00']);
$lb2 = $wfB->ausloesen('chance_gewonnen', $chB2, $adminB);
$pb2 = $wfB->pruefen($wfB->lauf($lb2));
pruefe($pb2['mail']['an'] === '' && str_contains($pb2['mail_hinweis'], 'keine E-Mail-Adresse') && $pb2['buchung'] === [] && $pb2['fibu'] === 'euer', 'Kontakt ohne E-Mail: Hinweis, keine Buchungsvorschau bei EÜR');
$wfB->verwerfen($lb2);
pruefe($wfB->lauf($lb2)['status'] === 'verworfen' && (new Rechnungen($pdo, $b))->nachId((int)$wfB->lauf($lb2)['schritte']['entwurf']['verweis_id'])['status'] === 'entwurf',
    'Verwerfen lässt den Entwurf stehen');

// ---------- Rechnung direkt per E-Mail senden ----------
$rechB = new Rechnungen($pdo, $b);
$entwurfB = (int)$wfB->lauf($lb2)['schritte']['entwurf']['verweis_id'];
erwarteFehler(fn() => $rechB->perMailSenden($entwurfB, 'a@b.test', 'X', 'Y', $adminB, 'Admin'), 'gestellte', 'Entwurf lässt sich nicht versenden');
erwarteFehler(fn() => $rech->perMailSenden($entwurfB, 'a@b.test', 'X', 'Y', $adminA, 'Admin'), 'nicht gefunden', 'Org A kann Rechnung von Org B nicht versenden');
$mails = [];
$gestelltB = (int)$pb['rechnung']['id'];
$rechB->perMailSenden($gestelltB, 'buchhaltung@ohnemail.test', 'Ihre Rechnung ' . Rechnungen::PLATZHALTER_NUMMER, 'Anbei.', $adminB, 'Admin wf-b');
pruefe(count($mails) === 1 && $mails[0]['betreff'] === 'Ihre Rechnung ' . $pb['rechnung']['nummer'] && $rechB->nachId($gestelltB)['versendet_an'] === 'buchhaltung@ohnemail.test',
    'Gestellte Rechnung direkt versendet, Platzhalter ersetzt');

// ---------- Rechnungs-PDF: Kontakt der Organisation mit Beschriftung ----------
pruefe(Rechnungen::internetAdresse('hsc-sa.de') === 'https://hsc-sa.de' && Rechnungen::internetAdresse('http://www.HSC-SA.de/kontakt/') === 'https://www.hsc-sa.de'
    && Rechnungen::internetAdresse(' https://hsc-sa.de/ ') === 'https://hsc-sa.de' && Rechnungen::internetAdresse('') === '', 'Website im Format https://domainname');
$pdo->prepare('UPDATE kbs_organisationen SET website = ?, telefon = ? WHERE id = ?')->execute([Tresor::zu($b, 'www.wf-b.test/start'), Tresor::zu($b, '+49 9861 12345'), $b]);
// Am Entwurf geprüft: gestellte Rechnungen behalten die Fußzeile vom Zeitpunkt des Stellens
$pdfB = $rechB->pdf($rechB->entwurfSpeichern(null, ['kontakt_id' => $firmaB, 'datum' => date('Y-m-d')], [['text' => 'A', 'menge' => '1', 'einzelpreis' => '1', 'ust_satz' => 19]]));
pruefe(str_contains($pdfB, 'Telefon: +49 9861 12345') && !str_contains($pdfB, 'Tel. ') && str_contains($pdfB, 'E-Mail: info@wf-b.test') && str_contains($pdfB, 'Internet: https://www.wf-b.test') && !str_contains($pdfB, '/start'), 'Rechnungs-PDF: „E-Mail:“ und „Internet: https://…“ der Organisation');

MarketingMail::$abfangen = null;
