<?php
// Kontakte, CRM, Projekte, Rechnungen – Fachlogik und Mandantentrennung
$pdo = Db::get();

[$a, $adminA] = testOrg($pdo, 'apps-a', 'euer', ['steuernummer' => '203/111/22222', 'iban' => 'DE89370400440532013000']);
[$b, $adminB] = testOrg($pdo, 'apps-b', 'doppik', ['steuernummer' => '203/333/44444']);
$kA = new Kontakte($pdo, $a);
$kB = new Kontakte($pdo, $b);

// Kontakte
$firma = $kA->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kunde AG', 'strasse' => 'Marktplatz 3', 'plz' => '91541', 'ort' => 'Rothenburg', 'kunde' => 1]);
$person = $kA->speichern(null, ['typ' => 'person', 'anrede' => 'Frau', 'vorname' => 'Eva', 'nachname' => 'Kundin', 'firma_id' => $firma, 'email' => 'eva@kunde.test']);
pruefe($kA->anschrift($kA->nachId($person)) === ['Kunde AG', 'Frau Eva Kundin', 'Marktplatz 3', '91541 Rothenburg'], 'Anschrift einer Person übernimmt die Firmenadresse');
erwarteFehler(fn() => $kA->speichern(null, ['typ' => 'person', 'vorname' => 'Ohne']), 'Nachnamen', 'Person ohne Nachname abgelehnt');
erwarteFehler(fn() => $kA->speichern(null, ['typ' => 'person', 'nachname' => 'X', 'email' => 'falsch']), 'E-Mail', 'Ungültige E-Mail abgelehnt');
pruefe($kB->nachId($firma) === null && $kB->liste() === [], 'Org B sieht die Kontakte von Org A nicht');
erwarteFehler(fn() => $kB->speichern(null, ['typ' => 'person', 'nachname' => 'Spion', 'firma_id' => $firma]), 'Firma', 'Org B kann keine Firma von Org A zuordnen');
erwarteFehler(fn() => $kB->loeschen($firma), 'nicht gefunden', 'Org B kann Kontakt von Org A nicht löschen');
pruefe(count($kA->liste('kundin')) === 1, 'Suche findet Personen');

// CRM
$crmA = new Crm($pdo, $a);
$crmB = new Crm($pdo, $b);
$ch = $crmA->speichern(null, ['titel' => 'Beratungsprojekt', 'kontakt_id' => $person, 'phase' => 'angebot', 'wert' => '5.000,00', 'naechster_schritt' => 'Nachfassen', 'naechster_schritt_am' => '2026-12-01']);
$c = $crmA->nachId($ch);
pruefe((int)$c['wahrscheinlichkeit'] === 50 && Crm::kontaktName($c) === 'Eva Kundin (Kunde AG)', 'Chance mit Vorgabe-Wahrscheinlichkeit und Kontaktname');
$crmA->setzePhase($ch, 'verhandlung');
pruefe($crmA->pipeline()['verhandlung']['summe'] === 500000 && $crmA->pipeline()['verhandlung']['gewichtet'] === 375000, 'Pipeline: Summe und gewichteter Wert');
erwarteFehler(fn() => $crmB->speichern(null, ['titel' => 'X', 'kontakt_id' => $person]), 'existiert nicht', 'Org B kann Kontakt von Org A nicht im CRM verwenden');
erwarteFehler(fn() => $crmB->setzePhase($ch, 'gewonnen'), 'nicht gefunden', 'Org B kann Chance von Org A nicht ändern');
pruefe($crmB->pipeline()['verhandlung']['anzahl'] === 0, 'Pipeline von Org B ist leer');
$crmA->aktivitaetAnlegen(['chance_id' => $ch, 'art' => 'anruf', 'text' => 'Telefonat geführt'], $adminA);
pruefe(count($crmA->aktivitaeten(null, $person)) === 1, 'Aktivität erscheint beim Kontakt der Chance');
erwarteFehler(fn() => $crmB->aktivitaetAnlegen(['kontakt_id' => $person, 'text' => 'x'], $adminB), 'Kontakt', 'Org B kann keine Aktivität an Kontakt von Org A hängen');

// Projekte
$pA = new Projekte($pdo, $a);
$pB = new Projekte($pdo, $b);
$proj = $pA->speichern(null, ['name' => 'Website-Relaunch', 'kontakt_id' => $firma, 'status' => 'aktiv', 'stundensatz' => '100,00', 'budget' => '5.000']);
$auf = $pA->aufgabeSpeichern(null, ['projekt_id' => $proj, 'titel' => 'Entwurf', 'prioritaet' => 'hoch', 'zustaendig_id' => $adminA]);
$pA->aufgabeStatus($auf, 'erledigt');
$pA->zeitErfassen($proj, $adminA, '2026-11-02', '2,5', 'Konzept');
$pA->zeitErfassen($proj, $adminA, '2026-11-03', '1', 'Abstimmung');
$pr = $pA->nachId($proj);
pruefe((int)$pr['erledigt'] === 1 && (float)$pr['stunden'] === 3.5, 'Projekt zählt erledigte Aufgaben und Stunden');
erwarteFehler(fn() => $pA->zeitErfassen($proj, $adminA, '2026-11-03', '30', ''), 'Stunden', 'Mehr als 24 Stunden abgelehnt');
erwarteFehler(fn() => $pB->aufgabeSpeichern(null, ['projekt_id' => $proj, 'titel' => 'Fremd']), 'Projekt', 'Org B kann keine Aufgabe in Projekt von Org A anlegen');
erwarteFehler(fn() => $pB->aufgabeStatus($auf, 'offen'), 'nicht gefunden', 'Org B kann Aufgabe von Org A nicht ändern');
erwarteFehler(fn() => $pA->aufgabeSpeichern(null, ['projekt_id' => $proj, 'titel' => 'X', 'zustaendig_id' => $adminB]), 'Benutzer', 'Benutzer einer anderen Organisation nicht zuweisbar');
pruefe($pB->liste() === [], 'Org B sieht keine Projekte von Org A');

// Rechnungen (Org A, EÜR)
$rA = new Rechnungen($pdo, $a);
$rB = new Rechnungen($pdo, $b);
$rid = $rA->entwurfSpeichern(null, ['kontakt_id' => $person, 'datum' => '2026-11-10', 'faellig_tage' => 14], [
    ['text' => 'Beratung', 'menge' => '2,5', 'einheit' => 'Std.', 'einzelpreis' => '120,00', 'ust_satz' => 19],
    ['text' => 'Fachbuch', 'menge' => '1', 'einzelpreis' => '20,00', 'ust_satz' => 7],
    ['text' => '', 'menge' => '', 'einzelpreis' => '', 'ust_satz' => 19],
]);
$r = $rA->nachId($rid);
pruefe(count($r['positionen']) === 2 && Geld::ausDb($r['netto']) === 32000 && Geld::ausDb($r['ust']) === 5700 + 140 && Geld::ausDb($r['brutto']) === 37840, 'Summen je Steuersatz (300 € × 19 % + 20 € × 7 %)');
pruefe($r['faellig_am'] === '2026-11-24' && str_starts_with($r['empfaenger'], 'Kunde AG'), 'Fälligkeit und Empfängeranschrift');
erwarteFehler(fn() => $rB->entwurfSpeichern(null, ['kontakt_id' => $person, 'datum' => '2026-11-10'], [['text' => 'x', 'einzelpreis' => '1']]), 'Empfänger', 'Org B kann keinen Kontakt von Org A als Empfänger nehmen');
pruefe($rB->nachId($rid) === null, 'Org B sieht die Rechnung von Org A nicht');
erwarteFehler(fn() => $rB->stellen($rid), 'nicht gefunden', 'Org B kann Rechnung von Org A nicht stellen');
$nr = $rA->stellen($rid);
pruefe($nr === 'RE-0001-2026', 'Rechnungsnummer RE-0001-2026');
erwarteFehler(fn() => $rA->entwurfSpeichern($rid, ['kontakt_id' => $person, 'datum' => '2026-11-10'], [['text' => 'x', 'einzelpreis' => '1']]), 'nicht mehr geändert', 'Gestellte Rechnung ist unveränderlich');
$pdfText = $rA->pdf($rid);
pruefe(str_starts_with($pdfText, '%PDF-1.4') && str_contains($pdfText, 'RE-0001-2026'), 'PDF wird erzeugt');
$rA->bezahlt($rid, '2026-11-20');
$euerA = new Euer($pdo, $a);
$aus = $euerA->auswertung(2026);
pruefe($aus['summe_einnahmen'] === 32000 && $aus['umsatzsteuer'] === 5840, 'Zahlung als EÜR-Einnahmen gebucht (je Steuersatz)');
pruefe($rA->nachId($rid)['status'] === 'bezahlt', 'Status bezahlt');
erwarteFehler(fn() => $rA->bezahlt($rid, '2026-11-21'), 'offene', 'Doppelt bezahlt abgelehnt');
erwarteFehler(fn() => $rA->stornieren($rid), 'Bezahlte', 'Bezahlte Rechnung nicht stornierbar');

// Rechnung aus CRM-Chance und aus Projektzeiten
$rc = $rA->ausChance($ch);
pruefe(Geld::ausDb($rA->nachId($rc)['netto']) === 500000 && (int)$crmA->nachId($ch)['rechnung_id'] === $rc, 'Rechnung aus Verkaufschance');
pruefe($rA->ausChance($ch) === $rc, 'Zweiter Aufruf liefert dieselbe Rechnung');
$rp = $rA->ausProjektzeiten($proj);
pruefe(Geld::ausDb($rA->nachId($rp)['netto']) === 35000 && $pA->offeneZeiten($proj) === [], 'Rechnung aus Projektzeiten (3,5 Std. × 100 €), Zeiten als abgerechnet markiert');
$rA->entwurfLoeschen($rp);
pruefe(count($pA->offeneZeiten($proj)) === 2, 'Gelöschter Entwurf gibt die Zeiten wieder frei');
pruefe($rA->kennzahlen()['entwuerfe'] === 1, 'Kennzahlen: ein Entwurf übrig');

// Rechnung bei Doppik (Org B)
$kundeB = $kB->speichern(null, ['typ' => 'firma', 'firmenname' => 'B-Kunde', 'strasse' => 'Weg 2', 'plz' => '12345', 'ort' => 'Berlin']);
$rb = $rB->entwurfSpeichern(null, ['kontakt_id' => $kundeB, 'datum' => date('Y') . '-01-15'], [['text' => 'Leistung', 'menge' => '1', 'einzelpreis' => '1.000,00', 'ust_satz' => 19]]);
$rB->stellen($rb);
$rB->bezahlt($rb, date('Y') . '-01-20');
$jahrB = (new DpJahre($pdo, $b))->nachJahr((int)date('Y'));
$ausB = new DpAuswertung($pdo, $b);
pruefe($ausB->guv((int)$jahrB['id'])['ertrag'] === 100000 && $ausB->liquiditaet() === 119000, 'Doppik: Bank an Erlöse 19 % gebucht');
pruefe($ausB->ustva((int)$jahrB['id'], date('Y') . '-01-01', date('Y') . '-12-31')['ust_summe'] === 19000, 'Doppik: Umsatzsteuer aus Rechnung');

// Kleinunternehmer
[$ku] = testOrg($pdo, 'apps-ku', 'euer', ['kleinunternehmer' => 1, 'steuernummer' => '1']);
$kuK = (new Kontakte($pdo, $ku))->speichern(null, ['typ' => 'firma', 'firmenname' => 'K']);
$kuR = (new Rechnungen($pdo, $ku))->entwurfSpeichern(null, ['kontakt_id' => $kuK, 'datum' => '2026-05-05'], [['text' => 'x', 'einzelpreis' => '100', 'ust_satz' => 19]]);
pruefe(Geld::ausDb((new Rechnungen($pdo, $ku))->nachId($kuR)['ust']) === 0, 'Kleinunternehmer: Rechnung ohne Umsatzsteuer');

// Angaben in Mails bei jährlicher Zahlung: Jahresbetrag nach Rabatt mit Hinweis
$jahresKosten = Apps::kosten(['paket_finanzen' => 2000, 'paket_vertrieb' => 1000], ['finanzen', 'vertrieb']) + ['zahlungsweise' => 'jaehrlich'];
$zahlZeile = array_column(Apps::kostenAngaben($jahresKosten), 1, 0)['Zahlungsweise'];
pruefe(str_contains($zahlZeile, '406,98') && str_contains($zahlZeile, 'inkl. 5 % Jahresrabatt'), 'kostenAngaben jährlich: 406,98 € inkl. 5 % Jahresrabatt');
pruefe(!str_contains(array_column(Apps::kostenAngaben(['zahlungsweise' => 'monatlich'] + $jahresKosten), 1, 0)['Zahlungsweise'], 'Jahresrabatt'), 'monatlich ohne Rabatthinweis');
