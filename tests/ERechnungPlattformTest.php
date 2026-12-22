<?php
// E-Rechnung in der Plattform-Abrechnung und im Workflow „Chance gewonnen“
$pdo = Db::get();
$orgs = new Organisationen($pdo);

// Organisationen und Betreiber anderer Testdateien aus dem Weg (am Ende zurückgesetzt)
$fremde = array_map('intval', $pdo->query('SELECT id FROM kbs_organisationen')->fetchAll(PDO::FETCH_COLUMN));
$pdo->exec("UPDATE kbs_organisationen SET abrechnung_ab = '2099-12-31'");
$pdo->exec("DELETE FROM kbs_plattform_abrechnungen");
$stmt = $pdo->prepare('SELECT id FROM kbs_organisationen WHERE kennung = ?');
$stmt->execute([KBS_EIGENE_ORG]);
$alterBetreiber = $stmt->fetchColumn();
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ERE-', KBS_EIGENE_ORG]);
$altePreise = $pdo->query('SELECT app, preis_cent FROM kbs_app_preise')->fetchAll(PDO::FETCH_KEY_PAIR);
$post = [];
Mail::$abfangen = function (string $an, array $m, array $anhaenge = []) use (&$post): void {
    $post[] = [$an, $m, $anhaenge];
};
$anAlle = function (string $adresse) use (&$post): array {
    return array_values(array_filter($post, fn($p) => $p[0] === $adresse));
};
$namen = fn(array $mail): array => array_column($mail[2], 'name');

[$betreiber] = testOrg($pdo, 'ep-betr', 'euer', ['steuernummer' => '203/999/11111', 'iban' => 'DE89370400440532013000']);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $betreiber]);
Apps::paketeSpeichern($pdo, $betreiber, ['komplett']);
Apps::preiseSpeichern($pdo, ['paket_komplett' => '30,00']);
$kunde = function (string $kuerzel) use ($pdo): int {
    [$org] = testOrg($pdo, $kuerzel, null);
    Apps::paketeSpeichern($pdo, $org, ['komplett']);
    Apps::zahlungsweiseSpeichern($pdo, $org, 'monatlich');
    $pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = '2027-01-01' WHERE id = ?")->execute([$org]);
    return $org;
};
$zeilen = function (int $org) use ($pdo): array {
    $s = $pdo->prepare('SELECT * FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ? ORDER BY zeitraum_von, id');
    $s->execute([$org]);
    return $s->fetchAll();
};
$a = new PlattformAbrechnung($pdo, '2027-01-01');

// Betreiber noch ohne Telefon: neuer Kunde (mit E-Rechnung) wartet, ein abgeschalteter Kunde wird versendet
$mitE = $kunde('ep-mit');
$ohneE = $kunde('ep-ohne');
$kon = new Kontakte($pdo, $betreiber);
$ohneKontakt = $kon->speichern(null, ['typ' => 'firma', 'firmenname' => 'Abgeschaltet', 'erechnung' => '0']);
$pdo->exec("UPDATE kbs_organisationen SET abrechnung_kontakt_id = $ohneKontakt WHERE id = $ohneE");
$a->lauf(null, '2027-02-01');
$a->lauf(null, '2027-02-02');
$zm = $zeilen($mitE)[0];
pruefe($zm['status'] === 'fehler' && $zm['rechnung_id'] === null && (int)$zm['versuche'] === 0 && str_contains((string)$zm['fehlermeldung'], 'Telefon'), 'Fehlende Betreiberangabe: E-Rechnungs-Kunde wartet ohne Fehlversuch');
pruefe($zeilen($ohneE)[0]['status'] === 'versendet' && count($namen($anAlle('admin@ep-ohne.test')[0])) === 1, 'Kunde ohne E-Rechnung wird trotzdem abgerechnet, nur PDF');
$meldungen = fn(): int => count(array_filter($anAlle(Freigabe::empfaenger()), fn($p) => str_contains($p[1]['betreff'], 'wartet')));
pruefe($meldungen() === 1, 'Genau eine Betreiber-Mail nach zwei Läufen');

$pdo->exec("UPDATE kbs_organisationen SET telefon = '09861 1' WHERE id = $betreiber");
$post = [];
$a->lauf(null, '2027-02-03');
$mail = $anAlle('admin@ep-mit.test');
pruefe(count($mail) === 2 && count($namen($mail[0])) === 2 && str_ends_with($namen($mail[0])[1], '.xml'), 'Neuer Plattform-Kunde erhält PDF und XML, auch für den nachgeholten Monat');
$rid = (int)$zeilen($mitE)[0]['rechnung_id'];
pruefe((new Rechnungen($pdo, $betreiber))->nachId($rid)['e_geladen_am'] !== null, 'Versand vermerkt die E-Rechnung als herausgegeben');

// Abschaltung am neuen Kontakt bleibt beim nächsten Lauf bestehen
$kid = (int)$pdo->query("SELECT abrechnung_kontakt_id FROM kbs_organisationen WHERE id = $mitE")->fetchColumn();
pruefe((int)$kon->nachId($kid)['erechnung'] === 1, 'Neu angelegter Kontakt hat das Häkchen');
$kon->speichern($kid, ['erechnung' => '0'] + $kon->nachId($kid));
$post = [];
$a->lauf(null, '2027-03-01');
pruefe((int)$kon->nachId($kid)['erechnung'] === 0 && count($namen($anAlle('admin@ep-mit.test')[0])) === 1, 'Abgeschaltet bleibt abgeschaltet: nur PDF');

// Unbekanntes Land beim Kunden: keine Rechnung, andere laufen weiter
$fern = $kunde('ep-fern');
$pdo->prepare('UPDATE kbs_organisationen SET land = ? WHERE id = ?')->execute([Tresor::zu($fern, 'Atlantis'), $fern]);
$post = [];
$a->lauf(null, '2027-04-01');
$a->lauf(null, '2027-04-02');
$zf = $zeilen($fern)[0];
pruefe($zf['status'] === 'fehler' && $zf['rechnung_id'] === null && (int)$zf['versuche'] === 0 && str_contains((string)$zf['fehlermeldung'], 'Land'), 'Unbekanntes Land: keine Rechnung, kein Fehlversuch');
pruefe($meldungen() === 1 && $anAlle('admin@ep-ohne.test') !== [], 'Eine Betreiber-Mail, die anderen Kunden werden abgerechnet');

// Aufräumen: Zustand der anderen Testdateien wiederherstellen
Mail::$abfangen = null;
$pdo->exec("DELETE FROM kbs_plattform_abrechnungen");
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE id = ?')->execute(['ERB-', $betreiber]);
if ($alterBetreiber !== false) {
    $pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, (int)$alterBetreiber]);
}
$pdo->exec("UPDATE kbs_organisationen SET abrechnung_ab = '2099-12-31' WHERE id NOT IN (" . implode(',', $fremde ?: [0]) . ')');
$pdo->exec("UPDATE kbs_organisationen SET abrechnung_ab = NULL WHERE id IN (" . implode(',', $fremde ?: [0]) . ')');
$pdo->exec('DELETE FROM kbs_app_preise');
foreach ($altePreise as $app => $cent) {
    $pdo->prepare('INSERT INTO kbs_app_preise (app, preis_cent) VALUES (?, ?)')->execute([$app, $cent]);
}

// ---------- Workflow mit alter Rechnung (ohne Stammdatenstand) und E-Kontakt ----------
[$w, $wAdmin] = testOrg($pdo, 'ep-wf', 'euer', ['steuernummer' => '1/2/3']);
$crm = new Crm($pdo, $w);
$wk = new Kontakte($pdo, $w);
$firmaW = $wk->speichern(null, ['typ' => 'firma', 'firmenname' => 'WF AG', 'strasse' => 'Gasse 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'email' => 'wf@kunde.test', 'erechnung' => '0']);
$wf = new Workflows($pdo, $w);
$chance = $crm->speichern(null, ['titel' => 'Auftrag', 'kontakt_id' => $firmaW, 'phase' => 'gewonnen', 'wert' => '100,00']);
$lauf = $wf->ausloesen('chance_gewonnen', $chance, $wAdmin);
$mails = [];
$kaputt = true;
MarketingMail::$abfangen = function (array $m) use (&$mails, &$kaputt): void {
    if ($kaputt) {
        throw new RuntimeException('Postfach nicht erreichbar');
    }
    $mails[] = $m;
};
$eingabe = ['mit_mail' => true] + $wf->pruefen($wf->lauf($lauf))['mail'];
$wf->ausfuehren($lauf, $eingabe, $wAdmin, 'Admin');
$rid = (int)$wf->pruefen($wf->lauf($lauf))['rechnung']['id'];
$pdo->exec("UPDATE kbs_rechnungen SET e_stand = NULL, e_xml = NULL WHERE id = $rid");
$wk->speichern($firmaW, ['erechnung' => '1'] + $wk->nachId($firmaW));
$kaputt = false;
$wf->ausfuehren($lauf, $eingabe, $wAdmin, 'Admin');
$l = $wf->lauf($lauf);
pruefe($l['schritte']['mail']['status'] === 'fehler' && str_contains((string)$l['schritte']['mail']['meldung'], 'bestätigen') && $mails === [], 'Workflow sendet nicht ersatzweise nur das PDF');
$pdo->exec("UPDATE kbs_organisationen SET telefon = '09861 1', iban = 'DE89370400440532013000' WHERE id = $w");
(new ERechnung($pdo, $w))->bestaetigen($rid);
$wf->ausfuehren($lauf, $eingabe, $wAdmin, 'Admin');
pruefe(str_contains((string)$wf->lauf($lauf)['schritte']['mail']['meldung'], 'PDF und XRechnung') && count($mails[0]['anhaenge']) === 2, 'Nach der Bestätigung: beides gesendet, Meldung nennt es');
MarketingMail::$abfangen = null;
