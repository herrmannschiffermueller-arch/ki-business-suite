<?php
// Werbestatus: wer für Werbung per Mail und Telefon angesprochen werden darf, Verlauf, Sperrliste, Datensicherung
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'werbestatus');
[$o2] = testOrg($pdo, 'werbestatus-b');
$k = new Kontakte($pdo, $o);
$mk = new Marketing($pdo, $o);
$w = new Werbestatus($pdo, $o);
$alleVier = array_keys(Werbestatus::VORAUSSETZUNGEN);
$bestand = fn(array $haken): array => ['status' => 'bestandskunde', 'quelle' => 'Auftrag Bad 2024', 'stand_am' => '2024-05-02', 'bestaetigt' => $haken];
$einwilligung = ['status' => 'einwilligung', 'quelle' => 'Formular auf der Messe', 'stand_am' => '2025-03-12'];
$mutmasslich = ['status' => 'mutmasslich', 'quelle' => 'Laufende Geschäftsbeziehung', 'stand_am' => '2025-03-12', 'begruendung' => 'Wartung der eigenen Anlage', 'nummern' => ['telefon']];

$firma = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Alpha Bau GmbH']);
$person = ['typ' => 'person', 'vorname' => 'Eva', 'nachname' => 'Alpha', 'email' => 'eva@a.test', 'telefon' => '+49 981 123', 'firma_id' => $firma];
$p = $k->speichern(null, $person);
$privat = $k->speichern(null, ['typ' => 'person', 'nachname' => 'Privat', 'email' => 'privat@a.test', 'telefon' => '0171 555']);

// Schreibweisen der Nummer
foreach (['+49 981 123', '0049981123', '+49 (0) 981 / 123', '0981-123'] as $n) {
    pruefe(Werbestatus::nummer($n) === '0981123', "Nummer vereinheitlicht: $n");
}
pruefe(Werbestatus::nummer('+43 1 234') === '00431234' && Werbestatus::nummer('') === '', 'Ausland und leer');

// Mail
pruefe($w->status('mail', 'eva@a.test') === 'ungeklaert' && !$w->mailErlaubt('eva@a.test'), 'Startwert ungeklärt, keine Erlaubnis');
pruefe($w->status('mail', '') === 'ungeklaert' && !$w->mailErlaubt(''), 'Leere Adresse: nie erlaubt');
erwarteFehler(fn() => $w->setzen($p, 'mail', ['status' => 'einwilligung', 'quelle' => ' ', 'stand_am' => '2025-03-12'], $u), 'Quelle', 'Quelle ist Pflicht');
erwarteFehler(fn() => $w->setzen($p, 'mail', ['stand_am' => ''] + $einwilligung, $u), 'Datum', 'Datum ist Pflicht');
erwarteFehler(fn() => $w->setzen($p, 'mail', ['stand_am' => date('Y-m-d', strtotime('+2 days'))] + $einwilligung, $u), 'Zukunft', 'Datum in der Zukunft abgelehnt');
erwarteFehler(fn() => $w->setzen($p, 'mail', ['status' => 'quatsch'] + $einwilligung, $u), 'Status', 'Unbekannter Status abgelehnt');
foreach ($alleVier as $fehlt) {
    erwarteFehler(fn() => $w->setzen($p, 'mail', $bestand(array_values(array_diff($alleVier, [$fehlt]))), $u), 'Voraussetzungen', "Bestandskunde ohne „{$fehlt}“ abgelehnt");
}
erwarteFehler(fn() => $w->setzen($p, 'mail', $mutmasslich, $u), 'Telefon', 'Mutmaßliche Einwilligung gibt es nicht für Mail');
erwarteFehler(fn() => $w->setzen($p, 'telefon', $bestand($alleVier) + ['nummern' => ['telefon']], $u), 'E-Mail', 'Bestandskunden-Ausnahme gibt es nicht fürs Telefon');
erwarteFehler(fn() => (new Werbestatus($pdo, $o2))->setzen($p, 'mail', $einwilligung, $u), 'nicht gefunden', 'Fremder Kontakt abgelehnt');
pruefe($w->status('mail', 'eva@a.test') === 'ungeklaert', 'Abgelehnte Eingaben haben nichts geändert');

$w->setzen($p, 'mail', $bestand($alleVier), $u);
pruefe($w->mailErlaubt('EVA@a.test '), 'Bestandskunde: Mail erlaubt, Großschreibung egal');
pruefe(!(new Werbestatus($pdo, $o2))->mailErlaubt('eva@a.test'), 'Andere Organisation: keine Erlaubnis');
$verlauf = $w->verlauf('mail', 'eva@a.test');
pruefe(count($verlauf) === 1 && $verlauf[0]['quelle'] === 'Auftrag Bad 2024' && $verlauf[0]['stand_am'] === '2024-05-02' && (int)$verlauf[0]['benutzer_id'] === $u, 'Verlauf nennt Quelle, Datum und Benutzer');
$roh = Db::verbinden(KBS_TEST_DB);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
$zeile = $roh->query("SELECT adresse, quelle FROM kbs_mkt_werbestatus WHERE org_id = $o ORDER BY id DESC LIMIT 1")->fetch();
pruefe(Tresor::istVerschluesselt($zeile['adresse']) && Tresor::istVerschluesselt($zeile['quelle']), 'Adresse und Quelle stehen verschlüsselt in der Datenbank');

// Abmeldung, Sperrliste, Aufheben
$mk->sperren('eva@a.test');
pruefe($w->status('mail', 'eva@a.test') === 'widersprochen' && !$w->mailErlaubt('eva@a.test'), 'Abmeldung gilt als Widerspruch');
erwarteFehler(fn() => $w->setzen($p, 'mail', $einwilligung, $u), 'Sperrliste', 'Gesperrte Adresse lässt sich nicht freigeben');
$mk->entsperren((int)$mk->sperrliste()[0]['id']);
pruefe($w->status('mail', 'eva@a.test') === 'ungeklaert', 'Aufgehobene Sperre: ungeklärt, nicht wieder erlaubt');
$w->setzen($p, 'mail', $einwilligung, $u);
$w->setzen($p, 'mail', ['status' => 'widersprochen', 'quelle' => 'Brief', 'stand_am' => '2026-01-05'], $u);
pruefe($mk->gesperrt('eva@a.test') && $mk->sperrliste()[0]['grund'] === 'manuell', 'Widerspruch von Hand steht auf der Sperrliste');
pruefe($w->verlauf('mail', 'eva@a.test')[0]['quelle'] === 'Brief' && $w->verlauf('mail', 'eva@a.test')[1]['status'] === 'einwilligung', 'Widerspruch von Hand steht genau einmal im Verlauf, mit Quelle');
$pdo->prepare('DELETE FROM kbs_mkt_werbestatus WHERE org_id = ?')->execute([$o]);
pruefe($w->status('mail', 'eva@a.test') === 'widersprochen', 'Sperrliste führt auch ohne eigenen Eintrag');
$k->speichern($p, ['email' => 'eva.neu@a.test'] + $person);
pruefe($w->status('mail', 'eva.neu@a.test') === 'ungeklaert', 'Neue Mailadresse ist ungeklärt');

// Telefon
erwarteFehler(fn() => $w->setzen($privat, 'telefon', $mutmasslich, $u), 'Verbraucher', 'Privatperson: keine mutmaßliche Einwilligung');
erwarteFehler(fn() => $w->setzen($p, 'telefon', ['begruendung' => ''] + $mutmasslich, $u), 'Begründung', 'Mutmaßliche Einwilligung braucht eine Begründung');
erwarteFehler(fn() => $w->setzen($p, 'telefon', $einwilligung, $u), 'Nummer', 'Erlaubnis nur mit genannter Nummer');
$w->setzen($p, 'telefon', $mutmasslich, $u);
pruefe($w->anrufErlaubt('0981/123'), 'Mutmaßliche Einwilligung bei einer Person mit Firma, Schreibweise egal');
$w->setzen($p, 'telefon', ['status' => 'widersprochen', 'quelle' => 'Anruf', 'stand_am' => '2026-12-01'], $u);
pruefe(!$w->anrufErlaubt('0981/123') && !$w->anrufErlaubt('+49981123'), 'Widerspruch gilt für jede Schreibweise der Nummer');
erwarteFehler(fn() => $w->setzen($p, 'telefon', $mutmasslich, $u), 'widersprochen', 'Nach einem Widerspruch zählt nur eine ausdrückliche Einwilligung');

// zwei Nummern
$zwei = $k->speichern(null, ['typ' => 'person', 'nachname' => 'Zwei', 'telefon' => '0981 777', 'mobil' => '0171 777', 'firma_id' => $firma]);
$zeileZwei = fn(): array => $k->nachId($zwei);
pruefe($w->anrufNummer($zeileZwei()) === null, 'Ungeklärt: keine Nummer zum Anrufen');
$w->setzen($zwei, 'telefon', $einwilligung + ['nummern' => ['mobil']], $u);
pruefe($w->anrufNummer($zeileZwei()) === '0171 777', 'Nur Mobil erlaubt, Festnetz ungeklärt: Mobil');
$w->setzen($zwei, 'telefon', $einwilligung + ['nummern' => ['telefon', 'mobil']], $u);
pruefe($w->anrufNummer($zeileZwei()) === '0981 777', 'Beide erlaubt: Festnetz zuerst');
$w->setzen($zwei, 'telefon', ['status' => 'widersprochen', 'quelle' => 'Anruf', 'stand_am' => '2026-12-01', 'nummern' => ['telefon']], $u);
pruefe($w->anrufNummer($zeileZwei()) === null && !$w->anrufErlaubt('0171 777'), 'Widerspruch gilt immer für beide Nummern');
erwarteFehler(fn() => $w->setzen($zwei, 'telefon', ['stand_am' => '2026-12-02'] + $einwilligung + ['nummern' => ['mobil']], $u), 'andere Nummer', 'Neue Einwilligung nur für eine Nummer: Der Widerspruch der anderen bliebe stehen');
$w->setzen($zwei, 'telefon', ['stand_am' => '2026-12-02'] + $einwilligung + ['nummern' => ['telefon', 'mobil']], $u);
pruefe($w->anrufNummer($zeileZwei()) === '0981 777', 'Neue ausdrückliche Einwilligung hebt den Widerspruch auf');

// mehrere auf einmal
$ohne = $k->speichern(null, ['typ' => 'person', 'nachname' => 'Ohnemail']);
$r = $w->sammelSetzen([$privat, $ohne, $p], 'mail', $einwilligung, $u);
pruefe($r['gesetzt'] === 2 && count($r['uebersprungen']) === 1 && str_contains($r['uebersprungen'][0], 'Ohnemail'), 'Sammelbearbeitung meldet Kontakte ohne Adresse');
erwarteFehler(fn() => $w->sammelSetzen([$privat], 'mail', ['quelle' => ''] + $einwilligung, $u), 'Quelle', 'Sammelbearbeitung prüft die Angaben zuerst');
erwarteFehler(fn() => $w->sammelSetzen([], 'mail', $einwilligung, $u), 'Kontakt', 'Ohne Auswahl abgelehnt');
pruefe($w->statusListe('mail', ['privat@a.test', 'eva@a.test', 'x@y.test']) === ['privat@a.test' => 'einwilligung', 'eva@a.test' => 'widersprochen', 'x@y.test' => 'ungeklaert'], 'Status mehrerer Adressen auf einmal');

// Kontakt löschen
$w->setzen($zwei, 'telefon', ['status' => 'widersprochen', 'quelle' => 'Anruf von Herrn Zwei', 'stand_am' => '2026-12-02'], $u);
$k->loeschen($zwei);
$k->loeschen($privat);
pruefe($w->status('mail', 'privat@a.test') === 'ungeklaert' && $w->verlauf('mail', 'privat@a.test') === [], 'Kontakt gelöscht: Einwilligung ist weg');
pruefe($w->status('telefon', '0981 777') === 'widersprochen', 'Kontakt gelöscht: Widerspruch bleibt');
$rest = $roh->query("SELECT COUNT(*) FROM kbs_mkt_werbestatus WHERE org_id = $o AND (kontakt_id = $zwei OR (status = 'widersprochen' AND adresse_hash = '" . $w->hash('telefon', '0981777') . "' AND (adresse IS NOT NULL OR quelle <> '')))")->fetchColumn();
pruefe((int)$rest === 0, 'Vom Widerspruch bleibt nur der Hash, ohne Adresse, Quelle und Kontakt');

// Zurückspielen einer Datensicherung
$w->setzen($p, 'telefon', ['stand_am' => '2026-12-02'] + $einwilligung + ['nummern' => ['telefon']], $u);
$sicherung = new Datensicherung($pdo, $o);
$datei = $sicherung->sichern('Admin')['datei'];
$w->setzen($p, 'telefon', ['status' => 'widersprochen', 'quelle' => 'Anruf', 'stand_am' => '2026-12-03'], $u);
$mk->sperren('eva.neu@a.test');
$sicherung->zurueckspielen($datei, 'Admin', $u);
Datensicherung::fortsetzen($o);
pruefe($w->status('telefon', '0981 123') === 'widersprochen' && $w->status('mail', 'eva.neu@a.test') === 'widersprochen', 'Zurückspielen hebt keinen Widerspruch auf');
