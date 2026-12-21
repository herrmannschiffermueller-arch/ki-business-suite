<?php
// CRM: Verkaufschance mit Firma, Ansprechpartner und Vorbereitung (Unterlagen, Reise, Unterkunft); Rollen der Kontakte
$pdo = Db::get();
[$oa, $ua] = testOrg($pdo, 'crm-ap-a', 'euer');
[$ob] = testOrg($pdo, 'crm-ap-b', 'euer');
$kontakte = new Kontakte($pdo, $oa);
$crm = new Crm($pdo, $oa);

// Rollen der Kontakte
$firma = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Tomato Akademie GmbH', 'kontakt_rolle' => 'einkauf']);
$eva = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Eva', 'nachname' => 'Rot', 'firma_id' => $firma, 'kontakt_rolle' => 'geschaeftsfuehrer']);
$max = $kontakte->speichern(null, ['typ' => 'person', 'vorname' => 'Max', 'nachname' => 'Grün', 'firma_id' => $firma, 'kontakt_rolle' => 'rechnungskontakt']);
$andere = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Andere AG']);
$frei = $kontakte->speichern(null, ['typ' => 'person', 'nachname' => 'Frei']);
pruefe(Kontakte::rolleName($kontakte->nachId($eva)) === 'Geschäftsführung', 'Rolle der Person gespeichert');
pruefe(Kontakte::rolleName($kontakte->nachId($firma)) === '', 'Firmen haben keine Rolle');
erwarteFehler(fn() => $kontakte->speichern(null, ['typ' => 'person', 'nachname' => 'X', 'kontakt_rolle' => 'chef']), 'Rolle', 'Unbekannte Rolle abgelehnt');
pruefe(count(array_filter($kontakte->personen(), fn($p) => $p['firma_id'] === $firma)) === 2, 'Personen der Firma für die Auswahl');

// CRM-Auswahllisten: nur Kontakte mit dem Schalter „Kunde“, der schon gewählte bleibt
$kim = $kontakte->speichern(null, ['typ' => 'person', 'nachname' => 'Kim', 'kunde' => 1]);
$kundenFirma = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde GmbH', 'kunde' => 1]);
pruefe(array_keys($kontakte->auswahl('firma', true)) === [$kundenFirma], 'Auswahl Firma: nur Kunden');
pruefe(array_column($kontakte->personen(true), 'id') === [$kim], 'Auswahl Ansprechpartner: nur Kunden');
pruefe(isset($kontakte->auswahl('firma', true, $andere)[$andere]), 'Auswahl Firma: gespeicherte Firma bleibt wählbar');
pruefe(array_column($kontakte->personen(true, $eva), 'id') === [$eva, $kim], 'Auswahl Ansprechpartner: gespeicherte Person bleibt wählbar');
$partner = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Partner KG', 'partner' => 1]);
pruefe(array_column($kontakte->liste('', '', 'partner'), 'id') == [$partner], 'Schalter Partner gespeichert und filterbar');
$kontakte->loeschen($partner);
$kontakte->loeschen($kundenFirma);
$kontakte->loeschen($kim);

// Personen einer Firma übernehmen Anschrift und Website aus der Firma
$adrFirma = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Adress GmbH', 'strasse' => 'Hauptstr. 1', 'plz' => '91541', 'ort' => 'Rothenburg',
    'land' => 'Österreich', 'website' => 'adress.test']);
$adrPerson = $kontakte->speichern(null, ['typ' => 'person', 'nachname' => 'Adam', 'firma_id' => $adrFirma, 'strasse' => 'Alt 9', 'website' => 'x.test']);
$p = $kontakte->nachId($adrPerson);
pruefe($p['strasse'] === '' && $p['land'] === '' && $p['website'] === '', 'Person mit Firma speichert keine eigene Anschrift und Website');
pruefe($kontakte->anschrift($p) === ['Adress GmbH', 'Adam', 'Hauptstr. 1', '91541 Rothenburg', 'Österreich'], 'Anschrift der Person kommt aus der Firma');
$ohne = $kontakte->nachId($kontakte->speichern(null, ['typ' => 'person', 'nachname' => 'Solo', 'strasse' => 'Weg 2', 'ort' => 'Ansbach']));
pruefe($ohne['strasse'] === 'Weg 2' && $ohne['land'] === 'Deutschland', 'Person ohne Firma behält eigene Anschrift');

// Chance mit Firma, Ansprechpartner und Vorbereitung
$id = $crm->speichern(null, ['titel' => 'Seminar', 'kontakt_id' => $firma, 'ansprechpartner_id' => $eva, 'phase' => 'neu',
    'angebot_erstellt' => '1', 'unterlagen_erstellt' => '1', 'reise' => 'bahn', 'unterkunft_gebucht' => '1']);
$c = $crm->nachId($id);
pruefe((int)$c['kontakt_id'] === $firma && (int)$c['ansprechpartner_id'] === $eva, 'Firma und Ansprechpartner gespeichert');
pruefe((int)$c['angebot_erstellt'] === 1 && (int)$c['unterlagen_erstellt'] === 1 && $c['reise'] === 'bahn' && (int)$c['unterkunft_gebucht'] === 1, 'Unterlagen, Reise und Unterkunft gespeichert');
pruefe(Crm::kontaktName($c) === 'Tomato Akademie GmbH · Eva Rot', 'Anzeigename aus Firma und Ansprechpartner');
$crm->speichern($id, ['titel' => 'Seminar', 'kontakt_id' => $firma, 'ansprechpartner_id' => $max, 'phase' => 'neu']);
$c = $crm->nachId($id);
pruefe((int)$c['angebot_erstellt'] === 0 && (int)$c['unterlagen_erstellt'] === 0 && $c['reise'] === 'nein' && (int)$c['unterkunft_gebucht'] === 0, 'Vorbereitung lässt sich zurücksetzen');

// Phase „Bestätigt“ (90 %) und Start des Projekts
$bid = $crm->speichern(null, ['titel' => 'Bestätigt', 'phase' => 'bestaetigt', 'projektstart_am' => '2027-02-01']);
$b = $crm->nachId($bid);
pruefe($b['phase'] === 'bestaetigt' && (int)$b['wahrscheinlichkeit'] === 90 && $b['projektstart_am'] === '2027-02-01', 'Phase Bestätigt (90 %) und Projektstart gespeichert');
pruefe(in_array($bid, array_map(fn($x) => (int)$x['id'], $crm->liste('', 'offen')), true), 'Bestätigte Chance zählt zu den offenen');

// CSV-Export
$csv = Crm::csv($crm->liste());
pruefe(str_starts_with($csv, "\xEF\xBB\xBFTitel;Kontakt;Phase;") && str_contains($csv, ';Bestätigt;') && str_contains($csv, '01.02.2027'), 'CSV-Export enthält Kopf, Phase und Start');
// Historie: frühere Eingaben von „Nächster Schritt“/„Fällig am“ und „Notiz“ bleiben erhalten
$basis = ['titel' => 'Seminar', 'kontakt_id' => $firma, 'phase' => 'neu'];
$hid = $crm->speichern(null, $basis + ['naechster_schritt' => 'Erst mal drüber schlafen', 'naechster_schritt_am' => '2026-11-29', 'notiz' => 'Opportunity initial angelegt.']);
pruefe($crm->historie($hid, 'schritt') === [] && $crm->historie($hid, 'notiz') === [], 'Neue Chance hat noch keine Historie');
$crm->speichern($hid, $basis + ['naechster_schritt' => 'Erst mal drüber schlafen', 'naechster_schritt_am' => '2026-11-29', 'notiz' => 'Opportunity initial angelegt.'], $ua);
pruefe($crm->historie($hid, 'schritt') === [] && $crm->historie($hid, 'notiz') === [], 'Unverändert gespeichert: keine Historie');
$crm->speichern($hid, $basis + ['naechster_schritt' => 'Angebot schicken', 'naechster_schritt_am' => '2026-12-02', 'notiz' => 'Kunde will Angebot bis Mittwoch.'], $ua);
$crm->speichern($hid, $basis + ['naechster_schritt' => 'Angebot schicken', 'naechster_schritt_am' => '2026-12-04', 'notiz' => 'Kunde will Angebot bis Mittwoch.'], $ua);
$hs = $crm->historie($hid, 'schritt');
$hn = $crm->historie($hid, 'notiz');
pruefe(count($hs) === 2 && $hs[0]['text'] === 'Angebot schicken' && $hs[0]['faellig_am'] === '2026-12-02' && $hs[1]['text'] === 'Erst mal drüber schlafen'
    && $hs[1]['faellig_am'] === '2026-11-29' && (int)$hs[0]['benutzer_id'] === $ua && $hs[0]['benutzer'] !== null, 'Frühere Schritte samt Fälligkeit, neueste zuerst, mit Benutzer');
pruefe(count($hn) === 1 && $hn[0]['text'] === 'Opportunity initial angelegt.', 'Frühere Notiz aufbewahrt');
$roh = Db::verbinden(KBS_TEST_DB);
$roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
pruefe(str_starts_with((string)$roh->query("SELECT `text` FROM kbs_crm_historie WHERE chance_id = $hid LIMIT 1")->fetchColumn(), Tresor::PRAEFIX), 'Historie verschlüsselt gespeichert');
pruefe((new Crm($pdo, $ob))->historie($hid, 'schritt') === [], 'Andere Organisation sieht die Historie nicht');
$crm->loeschen($hid);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_crm_historie WHERE chance_id = $hid")->fetchColumn() === 0, 'Historie wird mit der Chance gelöscht');
erwarteFehler(fn() => $crm->speichern(null, ['titel' => 'X', 'kontakt_id' => $andere, 'ansprechpartner_id' => $eva]), 'gehört nicht', 'Ansprechpartner einer anderen Firma abgelehnt');
erwarteFehler(fn() => $crm->speichern(null, ['titel' => 'X', 'ansprechpartner_id' => $firma]), 'Ansprechpartner', 'Firma als Ansprechpartner abgelehnt');
erwarteFehler(fn() => $crm->speichern(null, ['titel' => 'X', 'reise' => 'schiff']), 'Reise', 'Unbekannte Reiseart abgelehnt');
$fremd = (new Kontakte($pdo, $ob))->speichern(null, ['typ' => 'person', 'nachname' => 'Fremd']);
erwarteFehler(fn() => $crm->speichern(null, ['titel' => 'X', 'ansprechpartner_id' => $fremd]), 'Ansprechpartner', 'Person einer anderen Organisation abgelehnt');
$nurAp = $crm->speichern(null, ['titel' => 'Nur Person', 'ansprechpartner_id' => $eva]);
pruefe((int)$crm->nachId($nurAp)['kontakt_id'] === $firma, 'Ohne Firma wird die Firma des Ansprechpartners übernommen');
$ohneFirma = $crm->speichern(null, ['titel' => 'Person ohne Firma', 'kontakt_id' => $andere, 'ansprechpartner_id' => $frei]);
pruefe((int)$crm->nachId($ohneFirma)['ansprechpartner_id'] === $frei, 'Person ohne Firma ist bei jeder Firma wählbar');
pruefe(count($crm->liste('', '', $max)) === 1 && count($crm->liste('', '', $firma)) === 2, 'Chancen beim Ansprechpartner und bei der Firma');
pruefe(count($crm->liste('Grün')) === 1, 'Suche findet den Ansprechpartner');

// Nachrüsten: Chance mit Person als Kontakt → Firma als Kontakt, Person als Ansprechpartner
$alt = $crm->speichern(null, ['titel' => 'Alt', 'kontakt_id' => $max]);
$pdo->exec('ALTER TABLE kbs_crm_chancen DROP FOREIGN KEY fk_kbs_chancen_ansprechpartner');
$pdo->exec('ALTER TABLE kbs_crm_chancen DROP COLUMN ansprechpartner_id');
Db::nachruesten($pdo);
$c = $crm->nachId($alt);
pruefe((int)$c['kontakt_id'] === $firma && (int)$c['ansprechpartner_id'] === $max, 'Nachrüsten: Person wird Ansprechpartner, ihre Firma Kontakt');
pruefe((int)$crm->nachId($id)['kontakt_id'] === $firma, 'Nachrüsten: Chance mit Firma bleibt unverändert');

// Rechnung aus der Chance geht an die Firma
$rid = (new Rechnungen($pdo, $oa))->ausChance($id);
pruefe((int)(new Rechnungen($pdo, $oa))->nachId($rid)['kontakt_id'] === $firma, 'Rechnung aus der Chance geht an die Firma');

// Nachrüsten: bisherige Rollen „Kunde“ und „Partner“ werden zu Schaltern
$pdo->prepare("UPDATE kbs_kontakte SET kunde = 0, kontakt_rolle = 'partner' WHERE id = ?")->execute([$andere]);
$pdo->prepare("UPDATE kbs_kontakte SET kunde = 0, kontakt_rolle = 'kunde' WHERE id = ?")->execute([$frei]);
Db::nachruesten($pdo);
$a = $kontakte->nachId($andere);
$f = $kontakte->nachId($frei);
pruefe($a['partner'] == 1 && $a['kunde'] == 0 && $a['kontakt_rolle'] === '' && $f['kunde'] == 1 && $f['kontakt_rolle'] === '', 'Nachrüsten: Rolle Kunde/Partner wird zum Schalter');

// Beziehung kommt aus der Firma, auch nachträglich; die Person bekommt keine eigene Lieferantennummer
$bf = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Beziehung AG', 'kunde' => 1]);
$bp = $kontakte->speichern(null, ['typ' => 'person', 'nachname' => 'Erbe', 'firma_id' => $bf, 'partner' => 1, 'kontakt_rolle' => 'fuhrpark']);
$p = $kontakte->nachId($bp);
pruefe($p['kunde'] == 1 && $p['partner'] == 0 && Kontakte::rolleName($p) === 'Fuhrpark', 'Person übernimmt die Beziehung ihrer Firma');
$kontakte->speichern($bf, ['typ' => 'firma', 'firmenname' => 'Beziehung AG', 'lieferant' => 1]);
$p = $kontakte->nachId($bp);
pruefe($p['kunde'] == 0 && $p['lieferant'] == 1 && (string)$p['lieferantennummer'] === '', 'Änderung der Firma gilt für ihre Personen, ohne eigene Lieferantennummer');
$pdo->prepare("UPDATE kbs_kontakte SET kunde = 1, lieferant = 0, kontakt_rolle = 'administrator' WHERE id = ?")->execute([$bp]);
Db::nachruesten($pdo);
$p = $kontakte->nachId($bp);
pruefe($p['lieferant'] == 1 && $p['kunde'] == 0 && $p['kontakt_rolle'] === 'andere', 'Nachrüsten: Beziehung aus der Firma, Administrator wird Andere');
