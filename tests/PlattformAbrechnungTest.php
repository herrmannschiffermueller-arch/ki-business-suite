<?php
// Plattform-Abrechnung (PlattformAbrechnung): planen, ausführen, Wiederholung nach Fehlern, Sperre gegen parallele Läufe.
// Die Rechnungen sind normale Rechnungen der Betreiber-Organisation (KBS_EIGENE_ORG).
$pdo = Db::get();
$orgs = new Organisationen($pdo);

// Organisationen anderer Testdateien aus dem Weg (am Ende zurückgesetzt), Preise und Betreiber-Organisation merken
$fremde = array_map('intval', $pdo->query('SELECT id FROM kbs_organisationen')->fetchAll(PDO::FETCH_COLUMN));
$pdo->exec("UPDATE kbs_organisationen SET abrechnung_ab = '2099-12-31'");
$altePreise = $pdo->query('SELECT app, preis_cent FROM kbs_app_preise')->fetchAll(PDO::FETCH_KEY_PAIR);
$stmt = $pdo->prepare('SELECT id FROM kbs_organisationen WHERE kennung = ?');
$stmt->execute([KBS_EIGENE_ORG]);
$alterBetreiber = $stmt->fetchColumn();
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);

$post = [];
$scheitern = []; // Adressen, an die der Versand scheitern soll
Mail::$abfangen = function (string $an, array $m, array $anhaenge = []) use (&$post, &$scheitern): void {
    if (in_array($an, $scheitern, true)) {
        throw new RuntimeException('Postfach nicht erreichbar');
    }
    $post[] = [$an, $m, $anhaenge];
};
$an = function (string $adresse) use (&$post): array {
    return array_values(array_filter($post, fn($p) => $p[0] === $adresse));
};
$zeilen = function (int $org) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT * FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ? ORDER BY zeitraum_von, id');
    $stmt->execute([$org]);
    return $stmt->fetchAll();
};
$zeile = function (int $org, string $schluessel) use ($pdo): ?array {
    $stmt = $pdo->prepare('SELECT * FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ? AND schluessel = ?');
    $stmt->execute([$org, $schluessel]);
    return $stmt->fetch() ?: null;
};

// Betreiber-Organisation mit Anschrift, Steuernummer, EÜR und Paket Finanzen
[$betreiber] = testOrg($pdo, 'pa-betr', 'euer', ['steuernummer' => '203/999/11111', 'iban' => 'DE89370400440532013000']);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $betreiber]);
Apps::paketeSpeichern($pdo, $betreiber, ['finanzen']);
$rechnungen = new Rechnungen($pdo, $betreiber);
$anzahlRechnungen = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_rechnungen WHERE org_id = $betreiber")->fetchColumn();
$zaehler = fn(): int => (int)$pdo->query("SELECT COALESCE(SUM(letzte_nummer), 0) FROM kbs_zaehler WHERE org_id = $betreiber AND bereich = 'rechnung'")->fetchColumn();

Apps::preiseSpeichern($pdo, ['paket_finanzen' => '30,00']);

/** Kunden-Organisation mit Paketen, Zahlungsweise und Vertragsbeginn. */
$kunde = function (string $kuerzel, string $zahlungsweise, string $beginn, array $pakete = ['finanzen'], array $extra = []) use ($pdo): int {
    [$org] = testOrg($pdo, $kuerzel, null, $extra);
    Apps::paketeSpeichern($pdo, $org, $pakete);
    Apps::zahlungsweiseSpeichern($pdo, $org, $zahlungsweise);
    $pdo->prepare('UPDATE kbs_organisationen SET vertrag_beginn = ? WHERE id = ?')->execute([$beginn, $org]);
    return $org;
};
$monatlich = $kunde('pa-mon', 'monatlich', '2027-01-12');
$jaehrlich = $kunde('pa-jahr', 'jaehrlich', '2027-01-12');

$a = new PlattformAbrechnung($pdo, '2027-01-01');
pruefe($a->aktiv() && $a->voraussetzungen() === [], 'Aktiv, Betreiber-Organisation vollständig');

// ---------- Jahresrechnung am Vertragsbeginn ----------
$erg = $a->lauf(null, '2027-01-12');
pruefe($erg['versendet'] === 1 && $erg['fehler'] === 0, 'Nur die Jahresrechnung am Vertragsbeginn');
$j = $zeile($jaehrlich, 'jahr:2027-01-12');
pruefe($j !== null && $j['status'] === 'versendet' && $j['zeitraum_bis'] === '2028-01-11' && (int)$j['monate'] === 12 && (int)$j['netto_cent'] === 34200,
    'Protokoll: Jahr 12.01.2027 – 11.01.2028, 342,00 € netto, versendet');
pruefe($zeilen($monatlich) === [], 'Angebrochener Startmonat ist gratis');
$r = $rechnungen->nachId((int)$j['rechnung_id']);
pruefe(Geld::ausDb($r['netto']) === 34200 && Geld::ausDb($r['brutto']) === 40698, 'Jahresrechnung: netto 342,00 €, brutto 406,98 € (5 % Rabatt, 19 % USt)');
pruefe($r['datum'] === '2027-01-12' && $r['faellig_am'] === '2027-01-26' && $r['status'] === 'offen', 'Rechnungsdatum = Lauftag, fällig nach 14 Tagen');
pruefe(preg_match('/^RE-\d{4}-2027$/', (string)$r['nummer']) === 1, 'Nummer aus dem Rechnungskreis des Betreibers: ' . $r['nummer']);
pruefe($r['leistungsdatum'] === '12.01.2027 – 11.01.2028', 'Leistungszeitraum in leistungsdatum');
$pos = $r['positionen'];
pruefe(count($pos) === 2 && (float)$pos[0]['menge'] === 12.0 && Geld::ausDb($pos[0]['einzelpreis']) === 3000
    && $pos[1]['text'] === 'Rabatt jährliche Zahlung 5 %' && (float)$pos[1]['menge'] === 1.0 && Geld::ausDb($pos[1]['einzelpreis']) === -1800,
    'Positionen: Paket 12 × 30,00 €, Rabatt 1 × −18,00 €');
$adminJahr = KundeWerden::admin($pdo, $jaehrlich);
$mails = $an($adminJahr['email']);
pruefe(count($mails) === 1 && $mails[0][1]['von'] === Mail::noreply() && $mails[0][1]['cc'] === [Freigabe::empfaenger()],
    'Eine Mail an den Admin, von noreply, Kopie an den Betreiber');
pruefe(count($mails[0][2] ?? []) === 1 && str_starts_with((string)$mails[0][2][0]['inhalt'], '%PDF') && $mails[0][2][0]['name'] === $r['nummer'] . '.pdf',
    'Rechnungs-PDF im Anhang');
pruefe($r['versendet_am'] !== null && $r['versendet_an'] === $adminJahr['email'] && $j['versendet_am'] !== null, 'Versand an der Rechnung vermerkt');
$kontakt = (new Kontakte($pdo, $betreiber))->nachId((int)$r['kontakt_id']);
$kundenOrg = $orgs->nachId($jaehrlich);
pruefe($kontakt !== null && $kontakt['typ'] === 'firma' && $kontakt['firmenname'] === 'Test pa-jahr GmbH' && $kontakt['strasse'] === 'Weg 1'
    && $kontakt['email'] === $adminJahr['email'] && (int)$kundenOrg['abrechnung_kontakt_id'] === (int)$kontakt['id'],
    'Kontakt beim Betreiber: Firma mit Anschrift und E-Mail des Admins, an der Organisation vermerkt');

pruefe($a->lauf(null, '2027-01-31')['geplant'] === 0, 'Nichts doppelt');
pruefe($anzahlRechnungen() === 1, 'Weiterhin genau eine Rechnung');

// ---------- Monate nachholen (Cron wochenlang aus) ----------
$erg = $a->lauf(null, '2027-04-03');
pruefe($erg['versendet'] === 3 && $erg['geplant'] === 3, 'Drei Monate nachgeholt (Feb, Mär, Apr)');
$m = $zeilen($monatlich);
pruefe(array_column($m, 'schluessel') === ['monat:2027-02-01', 'monat:2027-03-01', 'monat:2027-04-01']
    && $m[0]['zeitraum_bis'] === '2027-02-28' && (int)$m[0]['netto_cent'] === 3000 && (int)$m[0]['monate'] === 1, 'Monatszeilen: Kalendermonat, 30,00 € netto');
$feb = $rechnungen->nachId((int)$m[0]['rechnung_id']);
pruefe(count($feb['positionen']) === 1 && Geld::ausDb($feb['brutto']) === 3570 && $feb['leistungsdatum'] === '01.02.2027 – 28.02.2027', 'Monatsrechnung ohne Rabatt');
pruefe(count(array_unique(array_column($m, 'rechnung_id'))) === 3 && (int)$feb['kontakt_id'] === (int)$orgs->nachId($monatlich)['abrechnung_kontakt_id'],
    'Je Monat eine Rechnung, derselbe Kontakt');
$kontakteVorher = (int)$pdo->query("SELECT COUNT(*) FROM kbs_kontakte WHERE org_id = $betreiber")->fetchColumn();
pruefe($kontakteVorher === 2, 'Ein Kontakt je Kunden-Organisation');

// ---------- Gesperrt, wartend, Testzeitraum, Betreiber ----------
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'gesperrt' WHERE id = ?")->execute([$monatlich]);
$wartend = $kunde('pa-wart', 'monatlich', '2027-01-12');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'wartend' WHERE id = ?")->execute([$wartend]);
$test = $kunde('pa-test', 'monatlich', '2027-01-12');
$pdo->prepare('UPDATE kbs_organisationen SET testzeitraum = 1 WHERE id = ?')->execute([$test]);
$pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = '2027-01-12', zahlungsweise = 'monatlich' WHERE id = ?")->execute([$betreiber]);
$erg = $a->lauf(null, '2027-05-02');
pruefe($erg['versendet'] === 1 && $zeile($monatlich, 'monat:2027-05-01')['status'] === 'versendet', 'Gesperrt: Mai wird berechnet');
pruefe($zeilen($wartend) === [] && $zeilen($test) === [] && $zeilen($betreiber) === [], 'Wartend, Testzeitraum, Betreiber: keine Zeile');

// ---------- Preis 0 ----------
$null = $kunde('pa-null', 'monatlich', '2027-05-10', ['wissen']);
$erg = $a->lauf($null, '2027-06-01');
$z = $zeile($null, 'monat:2027-06-01');
pruefe($erg['geplant'] === 1 && $erg['versendet'] === 0 && $z['status'] === 'entfaellt' && $z['rechnung_id'] === null, 'Preis 0: Zeile „entfaellt“, keine Rechnung');
Apps::orgPreiseSpeichern($pdo, $null, ['paket_wissen' => '10,00']);
$erg = $a->lauf($null, '2027-06-02');
pruefe($erg['geplant'] === 0 && $erg['versendet'] === 0 && $zeile($null, 'monat:2027-06-01')['status'] === 'entfaellt', 'Preis nachträglich gesetzt: für Juni weiterhin keine Rechnung');

// ---------- Kündigung ----------
$kuendigung = new Kuendigung($pdo);
$kuendigung->erfassen($monatlich, '2027-06-10', null, '', strtotime('2027-06-10 10:00:00'));
pruefe($kuendigung->laufende($monatlich)['vertragsende'] === '2027-06-30', 'Kündigung zum 30.06.2027');
$a->lauf($monatlich, '2027-07-01');
pruefe($zeile($monatlich, 'monat:2027-06-01') !== null && $zeile($monatlich, 'monat:2027-07-01') === null, 'Offene Kündigung zum 30.06.: keine Zeile für Juli');
$kuendigung->zuruecknehmen($monatlich, null, '', strtotime('2027-07-01 10:00:00'));

// ---------- Startschalter ----------
$aus = new PlattformAbrechnung($pdo, '');
$vorher = (int)$pdo->query('SELECT COUNT(*) FROM kbs_plattform_abrechnungen')->fetchColumn();
pruefe(!$aus->aktiv() && $aus->lauf(null, '2027-08-05') === ['geplant' => 0, 'versendet' => 0, 'fehler' => 0]
    && (int)$pdo->query('SELECT COUNT(*) FROM kbs_plattform_abrechnungen')->fetchColumn() === $vorher, 'Ohne ABRECHNUNG_AB: nicht aktiv, nichts angelegt');
PlattformAbrechnung::$startFuerTests = '2027-01-01';
pruefe((new PlattformAbrechnung($pdo))->aktiv(), 'Start für Tests statt ABRECHNUNG_AB');
PlattformAbrechnung::$startFuerTests = null;

// ---------- Betreiber-Organisation unvollständig: Fehler, Wiederholung, Meldung ----------
$c = $kunde('pa-feh', 'monatlich', '2027-07-15');
$betreiberPost = count($an(Freigabe::empfaenger()));
$pdo->prepare('UPDATE kbs_organisationen SET fibu_modus = NULL WHERE id = ?')->execute([$betreiber]);
$erg = $a->lauf($c, '2027-08-01');
$f = $zeile($c, 'monat:2027-08-01');
pruefe($erg['fehler'] === 1 && $f['status'] === 'fehler' && str_contains((string)$f['fehlermeldung'], 'FIBU') && $f['rechnung_id'] === null && (int)$f['versuche'] === 1,
    'FIBU fehlt: Fehler mit Hinweis auf die FIBU, keine Rechnung');
$pdo->prepare("UPDATE kbs_organisationen SET fibu_modus = 'euer', steuernummer = '' WHERE id = ?")->execute([$betreiber]);
$rVorher = $anzahlRechnungen();
$zVorher = $zaehler();
$a->lauf($c, '2027-08-02');
$f = $zeile($c, 'monat:2027-08-01');
pruefe($f['status'] === 'fehler' && str_contains((string)$f['fehlermeldung'], 'Steuernummer') && $anzahlRechnungen() === $rVorher && $zaehler() === $zVorher,
    'Ohne Steuernummer: Fehler, keine Rechnung, Nummernkreis unverändert');
pruefe(count($an(Freigabe::empfaenger())) === $betreiberPost, 'Vor dem dritten Versuch keine Meldung an den Betreiber');
$a->lauf($c, '2027-08-03');
$f = $zeile($c, 'monat:2027-08-01');
pruefe((int)$f['versuche'] === 3 && count($an(Freigabe::empfaenger())) === $betreiberPost + 1, 'Drei Läufe: versuche = 3, genau eine Mail an den Betreiber');
$meldung = $an(Freigabe::empfaenger())[$betreiberPost][1];
pruefe(str_contains($meldung['betreff'], 'Test pa-feh GmbH') && str_contains($meldung['text'] . json_encode($meldung['angaben'] ?? []), 'Steuernummer'), 'Meldung nennt Organisation und Fehler');
$erg = $a->lauf($c, '2027-08-04');
$f2 = $zeile($c, 'monat:2027-08-01');
pruefe($erg === ['geplant' => 0, 'versendet' => 0, 'fehler' => 0] && (int)$f2['versuche'] === 3 && $f2['fehlermeldung'] === $f['fehlermeldung']
    && count($an(Freigabe::empfaenger())) === $betreiberPost + 1, 'Vierter Lauf ändert nichts');
$pdo->prepare('UPDATE kbs_organisationen SET steuernummer = ? WHERE id = ?')->execute([Tresor::zu($betreiber, '203/999/11111'), $betreiber]);
pruefe($a->ausfuehren((int)$f['id'], true, '2027-08-05') === true && $zeile($c, 'monat:2027-08-01')['status'] === 'versendet'
    && $zeile($c, 'monat:2027-08-01')['fehlermeldung'] === null, 'Steuernummer ergänzt, „Erneut versuchen“: versendet');

// ---------- Versand scheitert: dieselbe Rechnung beim nächsten Lauf ----------
$adminC = KundeWerden::admin($pdo, $c);
$scheitern = [$adminC['email']];
$erg = $a->lauf($c, '2027-09-01');
$s = $zeile($c, 'monat:2027-09-01');
pruefe($erg['fehler'] === 1 && $s['rechnung_id'] !== null && $s['status'] === 'fehler' && str_contains((string)$s['fehlermeldung'], 'Postfach'),
    'Versand wirft: Rechnung gestellt, Status „fehler“');
pruefe($rechnungen->nachId((int)$s['rechnung_id'])['versendet_am'] === null, 'Nicht versendete Rechnung ohne Versandvermerk');
$scheitern = [];
$rVorher = $anzahlRechnungen();
$erg = $a->lauf($c, '2027-09-02');
$s2 = $zeile($c, 'monat:2027-09-01');
pruefe($erg['versendet'] === 1 && $s2['status'] === 'versendet' && $s2['rechnung_id'] === $s['rechnung_id'] && $anzahlRechnungen() === $rVorher,
    'Nächster Lauf: dieselbe Rechnung verschickt, keine neue');

// ---------- Sperre gegen parallele Läufe ----------
$zweite = Db::verbinden(TEST_DB_NAME);
$sperre = $zweite->prepare('SELECT GET_LOCK(?, 0)');
$sperre->execute([PlattformAbrechnung::sperrName($pdo)]);
pruefe((int)$sperre->fetchColumn() === 1, 'Zweite Verbindung hält die Sperre');
$erg = $a->lauf($c, '2027-10-01');
pruefe($erg === ['geplant' => 0, 'versendet' => 0, 'fehler' => 0] && $zeile($c, 'monat:2027-10-01') === null, 'Paralleler Lauf: nichts geplant, nichts versendet');
$zweite->prepare('SELECT RELEASE_LOCK(?)')->execute([PlattformAbrechnung::sperrName($pdo)]);
$zweite = null;
pruefe($a->lauf($c, '2027-10-01')['versendet'] === 1, 'Nach Freigabe der Sperre läuft es');

// ---------- Scheitert das Stellen (Archiv), bleibt nichts zurück ----------
$roll = $kunde('pa-roll', 'monatlich', '2027-10-20');
$kVorher = (int)$pdo->query("SELECT COUNT(*) FROM kbs_kontakte WHERE org_id = $betreiber")->fetchColumn();
$rVorher = $anzahlRechnungen();
$zVorher = $zaehler();
$archivBasis = Archiv::basis();
$keinOrdner = tempnam(sys_get_temp_dir(), 'kbs');
Archiv::setzeBasis($keinOrdner); // eine Datei statt eines Ordners: Ablage scheitert
$erg = $a->lauf($roll, '2027-11-01');
Archiv::setzeBasis($archivBasis);
@unlink($keinOrdner);
$rz = $zeile($roll, 'monat:2027-11-01');
pruefe($erg['fehler'] === 1 && $rz['status'] === 'fehler' && $rz['rechnung_id'] === null && str_contains((string)$rz['fehlermeldung'], 'Archiv'),
    'Archiv scheitert beim Stellen: Fehler, keine Rechnung');
pruefe($anzahlRechnungen() === $rVorher && $zaehler() === $zVorher && (int)$pdo->query("SELECT COUNT(*) FROM kbs_kontakte WHERE org_id = $betreiber")->fetchColumn() === $kVorher
    && $orgs->nachId($roll)['abrechnung_kontakt_id'] === null, 'Alles zurückgerollt: kein Entwurf, keine Nummer, kein Kontakt');
pruefe($a->lauf($roll, '2027-11-02')['versendet'] === 1 && $zaehler() === $zVorher + 1, 'Nächster Lauf: Rechnung mit der nächsten freien Nummer');

// ---------- Monat in einer vorhandenen Jahreszeile, Beginn am 1. ----------
$wechsel = $kunde('pa-wech', 'monatlich', '2027-01-01', ['wissen']);
$pdo->prepare("INSERT INTO kbs_plattform_abrechnungen (kunde_org_id, org_kennung, art, schluessel, zeitraum_von, zeitraum_bis, monate, status)
    VALUES (?, '', 'jahr', 'jahr:2027-03-01', '2027-03-01', '2028-02-29', 12, 'entfaellt')")->execute([$wechsel]);
$a->lauf($wechsel, '2027-05-01');
pruefe(array_column($zeilen($wechsel), 'schluessel') === ['monat:2027-01-01', 'monat:2027-02-01', 'jahr:2027-03-01'],
    'Beginn am 1.: Januar berechnet; kein Monat in einer vorhandenen Jahreszeile');

// ---------- Planen scheitert bei einer Organisation: gemeldet, die anderen laufen weiter ----------
$kaputt = $kunde('pa-kaputt', 'monatlich', '2027-01-12');
$gut = $kunde('pa-gut', 'monatlich', '2027-10-20');
$modus = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("UPDATE kbs_organisationen SET vertrag_beginn = '0000-00-00' WHERE id = $kaputt"); // ungültiges Datum
$pdo->prepare('SET SESSION sql_mode = ?')->execute([$modus]);
$erg = $a->lauf(null, '2027-11-03');
pruefe($erg['fehler'] >= 1 && $zeilen($kaputt) === [] && $zeile($gut, 'monat:2027-11-01')['status'] === 'versendet',
    'Planen scheitert bei einer Organisation: als Fehler gezählt, andere geplant und versendet');
$pdo->exec("UPDATE kbs_organisationen SET vertrag_beginn = '2027-01-12', abrechnung_ab = '2099-12-31' WHERE id = $kaputt");

// ---------- Nie in einer Transaktion ausführen ----------
$pdo->beginTransaction();
try {
    $a->ausfuehren((int)$zeile($c, 'monat:2027-10-01')['id'], true, '2027-10-02');
    pruefe(false, 'ausfuehren() in einer Transaktion abgelehnt (kein Fehler)');
} catch (LogicException) {
    pruefe(true, 'ausfuehren() in einer Transaktion abgelehnt');
}
$pdo->rollBack();

// ---------- Liste für die Plattform-Verwaltung ----------
$liste = $a->liste();
$jz = array_values(array_filter($liste, fn($l) => (int)$l['id'] === (int)$j['id']))[0] ?? null;
pruefe($jz !== null && $jz['org_name'] === 'Test pa-jahr GmbH' && $jz['nummer'] === $r['nummer'] && $jz['brutto'] === 40698 && $jz['zahlstatus'] === 'offen',
    'Liste: Organisation, Nummer, Brutto, Zahlstatus');
$jz = array_values(array_filter($a->liste(0, false, '2027-01-27'), fn($l) => (int)$l['id'] === (int)$j['id']))[0] ?? null;
pruefe(($jz['zahlstatus'] ?? '') === 'ueberfaellig' && $jz['brutto'] === 40698, 'Liste: nach der Fälligkeit (26.01.2027) überfällig');
$rechnungen->bezahlt((int)$j['rechnung_id'], '2027-02-01', (new Euer($pdo, $betreiber))->kontoSpeichern(null, 'Bank', 'bank', '0'));
$jz = array_values(array_filter($a->liste(), fn($l) => (int)$l['id'] === (int)$j['id']))[0] ?? null;
pruefe($jz['zahlstatus'] === 'bezahlt', 'Zahlstatus aus der Rechnung: bezahlt');
$nz = array_values(array_filter($a->liste(0, true), fn($l) => $l['schluessel'] === 'monat:2027-06-01' && (int)$l['kunde_org_id'] === $null))[0] ?? null;
pruefe($nz !== null && $nz['nummer'] === null && $nz['zahlstatus'] === '', 'Entfallene Zeile ohne Rechnung (mit $entfallene)');
pruefe(array_filter($a->liste(), fn($l) => $l['status'] === 'entfaellt') === [], 'Liste für die Verwaltung: entfallene Zeilen ausgeblendet');

// ---------- Gutschrift nach Kündigung eines Jahresvertrags ----------
Apps::preiseSpeichern($pdo, ['paket_finanzen' => '30,00', 'paket_vertrieb' => '10,00']);
$gutschriften = fn(int $org): array => array_values(array_filter($zeilen($org), fn($z) => $z['art'] === 'gutschrift'));
$kuendigungen = new Kuendigung($pdo);
/** Jahreskunde ab 12.01.2027 mit Jahresrechnung, optional Zusatzrechnung „Vertrieb“ (gebucht am $zusatzAm), gekündigt am 20.05.2027 zum $ende. */
$gekuendigt = function (string $kuerzel, string $ende, ?string $zusatzAm = null) use ($pdo, $kunde, $a, $kuendigungen): int {
    $org = $kunde($kuerzel, 'jaehrlich', '2027-01-12');
    $a->lauf($org, '2027-01-12');
    $kuendigungen->erfassen($org, '2027-05-20', $ende, 'Sonderkündigung (Test)', strtotime('2027-05-20 10:00:00'));
    if ($zusatzAm !== null) {
        Apps::paketeSpeichern($pdo, $org, ['finanzen', 'vertrieb']);
        $a->zusatzPlanen($org, ['paket_vertrieb'], $zusatzAm);
    }
    return $org;
};

$g1 = $gekuendigt('pa-gut1', '2027-06-30');
$jahrG1 = $zeile($g1, 'jahr:2027-01-12');
pruefe($jahrG1['status'] === 'versendet' && (int)$jahrG1['netto_cent'] === 34200, 'Gutschrift: Jahresrechnung 12.01.2027 – 11.01.2028 gestellt');
$a->lauf($g1, '2027-06-30');
pruefe($gutschriften($g1) === [], 'Am Vertragsende selbst noch keine Gutschrift');
$post = [];
$erg = $a->lauf($g1, '2027-07-01');
$gs = $gutschriften($g1);
pruefe($erg['geplant'] === 1 && $erg['versendet'] === 1 && count($gs) === 1, 'Tag nach dem Vertragsende: eine Gutschrift');
$g = $gs[0] ?? [];
pruefe(($g['schluessel'] ?? '') === 'gutschrift:' . $jahrG1['id'] . ':k' . $kuendigungen->laufende($g1)['id'] && (int)$g['monate'] === 6 && (int)$g['netto_cent'] === 17100
    && $g['zeitraum_von'] === '2027-07-12' && $g['zeitraum_bis'] === '2028-01-11' && (int)$g['bezug_rechnung_id'] === (int)$jahrG1['rechnung_id']
    && $g['status'] === 'versendet', 'Gutschrift-Zeile: 6 Restmonate, 171,00 € netto, 12.07.2027 – 11.01.2028, Bezug auf die Jahresrechnung');
$gr = $rechnungen->nachId((int)($g['rechnung_id'] ?? 0));
pruefe($gr !== null && $gr['art'] === 'gutschrift' && (int)$gr['bezug_id'] === (int)$jahrG1['rechnung_id'] && Geld::ausDb($gr['netto']) === -17100
    && $gr['datum'] === '2027-07-01' && str_starts_with((string)$gr['positionen'][0]['text'], 'Anteilige Erstattung, 6 von 12 Monaten'),
    'Gutschrift in der Rechnungs-App: −171,00 € netto, Text „Anteilige Erstattung, 6 von 12 Monaten“');
pruefe($gr['status'] === 'bezahlt' && (int)$gr['verrechnet'] === 1, 'Ursprungsrechnung noch offen: Gutschrift verrechnet');
$mailG1 = $an(KundeWerden::admin($pdo, $g1)['email']);
pruefe(count($mailG1) === 1 && str_starts_with($mailG1[0][1]['betreff'], 'Gutschrift ' . $gr['nummer']) && $mailG1[0][1]['cc'] === [Freigabe::empfaenger()]
    && !str_contains($mailG1[0][1]['text'], 'Bitte überweisen') && str_contains($mailG1[0][1]['text'], 'verrechnet')
    && ($mailG1[0][2][0]['name'] ?? '') === $gr['nummer'] . '.pdf', 'Gutschrift per Mail mit PDF, ohne Zahlungsaufforderung, mit Hinweis auf die Verrechnung');
$erg = $a->lauf($g1, '2027-07-02');
pruefe($erg['geplant'] === 0 && count($gutschriften($g1)) === 1, 'Zweiter Lauf legt keine weitere Gutschrift an');

$g2 = $gekuendigt('pa-gut2', '2027-06-30');
$kuendigungen->zuruecknehmen($g2, null, '', strtotime('2027-06-01 10:00:00'));
$a->lauf($g2, '2027-07-01');
pruefe($gutschriften($g2) === [], 'Zurückgenommene Kündigung: keine Gutschrift');

$g3 = $gekuendigt('pa-gut3', '2027-06-30');
$rechnungen->stornieren((int)$zeile($g3, 'jahr:2027-01-12')['rechnung_id']);
$a->lauf($g3, '2027-07-01');
pruefe($gutschriften($g3) === [], 'Stornierte Ursprungsrechnung: keine Gutschrift');

$g4 = $gekuendigt('pa-gut4', '2027-06-30', '2027-03-15');
$zusG4 = $zeile($g4, 'zusatz:paket_vertrieb:2027-04-01');
pruefe($zusG4 !== null && $zusG4['status'] === 'versendet' && (int)$zusG4['monate'] === 9 && (int)$zusG4['netto_cent'] === 8550, 'Zusatzrechnung 9 Monate, 85,50 € netto');
$rechnungen->bezahlt((int)$zeile($g4, 'jahr:2027-01-12')['rechnung_id'], '2027-02-01', (new Euer($pdo, $betreiber))->kontoSpeichern(null, 'Bank Gutschrift', 'bank', '0'));
$post = [];
$a->lauf($g4, '2027-07-01');
$gs = array_column($gutschriften($g4), null, 'bezug_rechnung_id');
$gJahr = $gs[(int)$zeile($g4, 'jahr:2027-01-12')['rechnung_id']] ?? null;
$gZus = $gs[(int)$zusG4['rechnung_id']] ?? null;
pruefe(count($gs) === 2 && (int)$gJahr['netto_cent'] === 17100 && (int)$gZus['monate'] === 6 && (int)$gZus['netto_cent'] === 5700
    && $gZus['zeitraum_von'] === '2027-07-01' && $gZus['zeitraum_bis'] === '2027-12-31' && $gZus['schluessel'] === 'gutschrift:' . $zusG4['id'] . ':k' . $kuendigungen->laufende($g4)['id'],
    'Mit Zusatzrechnung: zweite Gutschrift über 6 von 9 Monaten, 57,00 € netto (01.07. – 31.12.2027)');
$grJahr = $rechnungen->nachId((int)$gJahr['rechnung_id']);
pruefe($grJahr['status'] === 'offen' && (int)$grJahr['verrechnet'] === 0 && $gJahr['status'] === 'versendet', 'Bezahlte Ursprungsrechnung: Gutschrift offen zur Auszahlung');
$mailG4 = array_values(array_filter($an(KundeWerden::admin($pdo, $g4)['email']), fn($p) => $p[1]['betreff'] === 'Gutschrift ' . $grJahr['nummer'] . ' – KI Business Suite'));
pruefe(count($mailG4) === 1 && str_contains($mailG4[0][1]['text'], 'überwiesen'), 'Mail zur bezahlten Rechnung: Betrag wird überwiesen');

$g5 = $gekuendigt('pa-gut5', '2028-01-11');
$a->lauf($g5, '2028-01-12');
pruefe($gutschriften($g5) === [] && $zeile($g5, 'jahr:2028-01-12') === null, 'Vertragsende = Laufzeitende: keine Gutschrift, keine neue Jahresrechnung');

$g6 = $gekuendigt('pa-gut6', '2027-06-05', '2027-03-15');
$a->lauf($g6, '2027-06-06');
$gs = array_column($gutschriften($g6), 'netto_cent', 'monate');
pruefe(count($gs) === 2 && (int)($gs[7] ?? 0) === 19950 && (int)($gs[6] ?? 0) === 5700, 'Vertragsende mitten im Monat: Jahr 7 Restmonate (199,50 €), Zusatz 6 von 9 (57,00 €)');

$g7 = $gekuendigt('pa-gut7', '2027-06-05', '2027-06-02');
$zusG7 = $zeile($g7, 'zusatz:paket_vertrieb:2027-07-01');
pruefe($zusG7 !== null && (int)$zusG7['monate'] === 6 && (int)$zusG7['netto_cent'] === 5700 && $zusG7['status'] === 'versendet', 'Zusatzrechnung ab 01.07.2027, 6 Monate');
$a->lauf($g7, '2027-06-06');
$gZus = $zeile($g7, 'gutschrift:' . $zusG7['id'] . ':k' . $kuendigungen->laufende($g7)['id']);
pruefe($gZus !== null && (int)$gZus['monate'] === 6 && (int)$gZus['netto_cent'] === 5700 && $gZus['status'] === 'versendet',
    'Vertragsende vor dem Beginn der Zusatzzeile: volle Gutschrift (6 von 6 Monaten), nicht mehr');

// ---------- Liste: Zahlstatus von Gutschriften, Fehler zuerst, höchstens $max Zeilen ----------
$listeZeile = fn(int $id, ?string $heute = null): ?array => array_values(array_filter($a->liste(0, false, $heute), fn($l) => (int)$l['id'] === $id))[0] ?? null;
$gsG1 = $gutschriften($g1)[0];
pruefe(($listeZeile((int)$gsG1['id'])['zahlstatus'] ?? '') === 'verrechnet', 'Liste: mit der offenen Rechnung verrechnete Gutschrift „verrechnet“');
$gsG4 = $zeile($g4, 'gutschrift:' . $zeile($g4, 'jahr:2027-01-12')['id'] . ':k' . $kuendigungen->laufende($g4)['id']);
pruefe(($listeZeile((int)$gsG4['id'], '2029-01-01')['zahlstatus'] ?? '') === 'auszuzahlen', 'Liste: offene Gutschrift „auszuzahlen“, nie überfällig');

$fa = $kunde('pa-fa', 'monatlich', '2027-11-10');
$fb = $kunde('pa-fb', 'monatlich', '2027-11-10');
$pdo->prepare('UPDATE kbs_organisationen SET fibu_modus = NULL WHERE id = ?')->execute([$betreiber]);
$a->lauf($fa, '2028-01-01');
$a->lauf($fb, '2028-01-01');
$fehlerIds = array_map(fn($z) => (int)$z['id'], array_merge($zeilen($fa), $zeilen($fb)));
pruefe(count($fehlerIds) === 4 && array_unique(array_column(array_merge($zeilen($fa), $zeilen($fb)), 'status')) === ['fehler'], 'Betreiber unvollständig: vier Fehlerzeilen');
pruefe($a->anzahlFehler() === (int)$pdo->query("SELECT COUNT(*) FROM kbs_plattform_abrechnungen WHERE status = 'fehler'")->fetchColumn() && $a->anzahlFehler() >= 4, 'anzahlFehler(): alle Fehlerzeilen gezählt');
$liste = $a->liste();
pruefe(($liste[0]['status'] ?? '') === 'fehler' && in_array((int)$liste[0]['id'], $fehlerIds, true), 'Liste: Fehlerzeilen stehen vorn');
$ersteNichtFehler = array_search(true, array_map(fn($l) => $l['status'] !== 'fehler', $liste), true);
pruefe($ersteNichtFehler !== false && array_filter(array_slice($liste, $ersteNichtFehler), fn($l) => $l['status'] === 'fehler') === [], 'Liste: nach den Fehlern keine Fehlerzeile mehr');
pruefe(($a->eintrag($fehlerIds[0])['org_name'] ?? '') === 'Test pa-fa GmbH' && $a->eintrag(999999) === null, 'eintrag(): Zeile mit Organisationsname');
pruefe(count($a->liste(2)) === 2 && count($a->liste()) <= 100, 'Liste: höchstens $max Zeilen (Standard 100)');
$pdo->prepare('UPDATE kbs_plattform_abrechnungen SET versuche = ? WHERE id = ?')->execute([PlattformAbrechnung::MAX_VERSUCHE, $fehlerIds[0]]);
$pdo->prepare("UPDATE kbs_organisationen SET fibu_modus = 'euer' WHERE id = ?")->execute([$betreiber]);
$scheitern = [KundeWerden::admin($pdo, $fb)['email']];
$erg = $a->alleErneut('2028-01-02');
$scheitern = [];
pruefe(array_unique(array_column($zeilen($fa), 'status')) === ['versendet'] && array_unique(array_column($zeilen($fb), 'status')) === ['fehler'],
    'Alle erneut versuchen: auch nach ' . PlattformAbrechnung::MAX_VERSUCHE . ' Versuchen; Versand an B scheitert weiter');
pruefe($erg['versendet'] >= 2 && $erg['fehler'] >= 2, 'Alle erneut versuchen: Zahl der versendeten und gescheiterten Zeilen');
pruefe($a->alleErneut('2028-01-03')['versendet'] >= 2 && array_unique(array_column($zeilen($fb), 'status')) === ['versendet'], 'Zweites Mal: auch B versendet');
$zweite = Db::verbinden(TEST_DB_NAME);
$zweite->prepare('SELECT GET_LOCK(?, 0)')->execute([PlattformAbrechnung::sperrName($pdo)]);
$pdo->prepare("UPDATE kbs_plattform_abrechnungen SET status = 'fehler' WHERE id = ?")->execute([$fehlerIds[3]]);
erwarteFehler(fn() => (new PlattformAbrechnung($pdo, '2027-01-01'))->alleErneut('2028-01-04', 0), 'läuft gerade', 'Alle erneut versuchen: Sperre gehalten → Meldung');
$zweite->prepare('SELECT RELEASE_LOCK(?)')->execute([PlattformAbrechnung::sperrName($pdo)]);
$zweite = null;
$pdo->prepare("UPDATE kbs_plattform_abrechnungen SET status = 'versendet' WHERE id = ?")->execute([$fehlerIds[3]]);

// ---------- Rücknahme bzw. „Löschung stoppen“ nach einer Gutschrift: Warnung ----------
$gsNummer = fn(array $g): string => (string)$rechnungen->nachId((int)$g['rechnung_id'])['nummer'];
$post = [];
$hinweis = $kuendigungen->zuruecknehmen($g1, null);
$erwartet = 'Zu dieser Kündigung wurde bereits eine Gutschrift (' . $gsNummer($gsG1) . ') erstellt. Bitte stornieren oder den Betrag nachberechnen.';
pruefe($hinweis === $erwartet, 'Rücknahme nach der Gutschrift: Warnung mit Nummer – ' . $hinweis);
$betreiberMail = $an(Freigabe::empfaenger());
pruefe(count($betreiberMail) === 1 && str_contains($betreiberMail[0][1]['text'], $erwartet), 'Warnung auch in der Nachricht an den Betreiber');
$post = [];
pruefe($kuendigungen->zuruecknehmen($g5, null) === '' && !str_contains($an(Freigabe::empfaenger())[0][1]['text'] ?? 'Gutschrift', 'Gutschrift'), 'Rücknahme ohne Gutschrift: keine Warnung');
$kG4 = $kuendigungen->laufende($g4);
$pdo->prepare("UPDATE kbs_kuendigungen SET status = 'beendet' WHERE id = ?")->execute([(int)$kG4['id']]);
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'beendet' WHERE id = ?")->execute([$g4]);
$post = [];
$hinweis = $kuendigungen->stoppen((int)$kG4['id']);
$nummernG4 = array_map($gsNummer, $gutschriften($g4));
sort($nummernG4);
pruefe(count($nummernG4) === 2 && str_starts_with($hinweis, 'Zu dieser Kündigung wurden bereits Gutschriften (' . implode(', ', $nummernG4) . ') erstellt.'),
    'Löschung stoppen nach zwei Gutschriften: Warnung nennt beide – ' . $hinweis);
pruefe(str_contains($an(Freigabe::empfaenger())[0][1]['text'] ?? '', $hinweis), 'Löschung stoppen: Warnung in der Nachricht an den Betreiber');
pruefe(!str_contains(json_encode($an(KundeWerden::admin($pdo, $g4)['email'])), 'stornieren'), 'Der Kunde bekommt die Warnung nicht');

// ---------- Stornierte Gutschrift: eine spätere Kündigung bekommt ihre Gutschrift, nie zwei gültige je Zeile ----------
// Gültige Gutschriften zu g4 stehen noch (Löschung gestoppt, nicht storniert): eine neue Kündigung bekommt keine weitere
$kuendigungen->erfassen($g4, '2027-09-05', '2027-09-30', 'Erneute Kündigung (Test)', strtotime('2027-09-05 10:00:00'));
$a->lauf($g4, '2027-10-01');
pruefe(count($gutschriften($g4)) === 2, 'Gültige Gutschriften zu den Zeilen: neue Kündigung erzeugt keine zweite Gutschrift');
pruefe($kuendigungen->zuruecknehmen($g4, null) === '', 'Rücknahme der neuen Kündigung: keine Warnung (die Gutschriften gehören zur früheren Kündigung)');

$g10 = $gekuendigt('pa-gut10', '2027-06-30');
$jahrG10 = $zeile($g10, 'jahr:2027-01-12');
$rechnungen->bezahlt((int)$jahrG10['rechnung_id'], '2027-02-01', (new Euer($pdo, $betreiber))->kontoSpeichern(null, 'Bank Gutschrift 2', 'bank', '0'));
$k1G10 = $kuendigungen->laufende($g10);
$a->lauf($g10, '2027-07-01');
$gs = $gutschriften($g10);
pruefe(count($gs) === 1 && $gs[0]['schluessel'] === 'gutschrift:' . $jahrG10['id'] . ':k' . $k1G10['id'] && $gs[0]['status'] === 'versendet' && (int)$gs[0]['monate'] === 6,
    'Erste Kündigung: Gutschrift über 6 Monate, Schlüssel je Kündigung');
$g1G10 = $gs[0];
pruefe($kuendigungen->zuruecknehmen($g10, null) !== '', 'Rücknahme nach der Gutschrift: Warnung');
$rechnungen->stornieren((int)$g1G10['rechnung_id']);
pruefe($rechnungen->nachId((int)$g1G10['rechnung_id'])['status'] === 'storniert', 'Betreiber storniert die Gutschrift');
$kuendigungen->erfassen($g10, '2027-07-05', '2027-08-31', 'Erneute Kündigung (Test)', strtotime('2027-07-05 10:00:00'));
$k2G10 = $kuendigungen->laufende($g10);
$a->lauf($g10, '2027-09-01');
$gs = $gutschriften($g10);
$g2G10 = $zeile($g10, 'gutschrift:' . $jahrG10['id'] . ':k' . $k2G10['id']);
pruefe(count($gs) === 2 && $g2G10 !== null && $g2G10['status'] === 'versendet' && (int)$g2G10['monate'] === 4 && (int)$g2G10['netto_cent'] === 11400
    && $g2G10['zeitraum_von'] === '2027-09-12' && (int)$g2G10['bezug_rechnung_id'] === (int)$jahrG10['rechnung_id'],
    'Zweite Kündigung nach dem Storno: Gutschrift über die 4 Restmonate (114,00 €)');
$a->lauf($g10, '2027-09-02');
pruefe(count($gutschriften($g10)) === 2, 'Weiterer Lauf: keine dritte Gutschrift');
$erwartet = 'Zu dieser Kündigung wurde bereits eine Gutschrift (' . $gsNummer($g2G10) . ') erstellt. Bitte stornieren oder den Betrag nachberechnen.';
pruefe($kuendigungen->zuruecknehmen($g10, null) === $erwartet, 'Rücknahme der zweiten Kündigung: Warnung nennt nur ihre Gutschrift');

// ---------- Rücknahme bzw. Stoppen vor dem Stellen der Gutschrift: nichts wird mehr gutgeschrieben ----------
/** Jahreskunde mit Kündigung zum 30.06.2027, dessen Gutschrift-Zeile wegen fehlender FIBU des Betreibers im Status „fehler“ steht. */
$gutschriftFehler = function (string $kuerzel) use ($pdo, $gekuendigt, $a, $betreiber, $gutschriften): int {
    $org = $gekuendigt($kuerzel, '2027-06-30');
    $pdo->prepare('UPDATE kbs_organisationen SET fibu_modus = NULL WHERE id = ?')->execute([$betreiber]);
    $a->lauf($org, '2027-07-01');
    $pdo->prepare("UPDATE kbs_organisationen SET fibu_modus = 'euer' WHERE id = ?")->execute([$betreiber]);
    return $org;
};
$g8 = $gutschriftFehler('pa-gut8');
$gs = $gutschriften($g8);
pruefe(count($gs) === 1 && $gs[0]['status'] === 'fehler' && $gs[0]['rechnung_id'] === null, 'Gutschrift-Zeile im Status „fehler“, noch ohne Gutschrift');
$kG8 = $kuendigungen->laufende($g8);
$pdo->prepare("UPDATE kbs_kuendigungen SET status = 'beendet' WHERE id = ?")->execute([(int)$kG8['id']]);
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'beendet' WHERE id = ?")->execute([$g8]);
$rVorher = $anzahlRechnungen();
pruefe($kuendigungen->stoppen((int)$kG8['id']) === '' && $gutschriften($g8) === [], 'Löschung stoppen: geplante Gutschrift-Zeile gelöscht, keine Warnung');
PlattformAbrechnung::$startFuerTests = '2027-01-01';
PlattformAbrechnung::vertragsstart($pdo, $g8);
PlattformAbrechnung::$startFuerTests = null;
$a->lauf($g8, '2027-07-02');
$a->alleErneut('2027-07-02');
pruefe($gutschriften($g8) === [] && $anzahlRechnungen() === $rVorher, 'Nach dem Stoppen: weder vertragsstart() noch lauf() noch alleErneut() erstellen eine Gutschrift');
// Rückhalt: eine trotzdem vorhandene Zeile zu einer zurückgenommenen Kündigung wird nicht gestellt
$jahrG8 = $zeile($g8, 'jahr:2027-01-12');
$pdo->prepare("INSERT INTO kbs_plattform_abrechnungen (kunde_org_id, org_kennung, art, schluessel, zeitraum_von, zeitraum_bis, monate, positionen, netto_cent, bezug_rechnung_id, status)
    VALUES (?, '', 'gutschrift', ?, '2027-07-12', '2028-01-11', 6, ?, 17100, ?, 'fehler')")
    ->execute([$g8, 'gutschrift:' . $jahrG8['id'] . ':k' . $kG8['id'], json_encode([['erstattung', 'Anteilige Erstattung (Test)', 17100]]), (int)$jahrG8['rechnung_id']]);
$post = [];
$andere = $a->anzahlFehler() - 1; // Fehlerzeilen außer der Gutschrift-Zeile
$erg = $a->alleErneut('2027-07-03');
pruefe($gutschriften($g8) === [] && $anzahlRechnungen() === $rVorher && $an(KundeWerden::admin($pdo, $g8)['email']) === [],
    'Rückhalt: Gutschrift ohne wirksame Kündigung wird nicht gestellt, die Zeile entfernt, nichts verschickt');
pruefe($erg['versendet'] + $erg['fehler'] === $andere,
    'Rückhalt: entfernte Zeile zählt weder als versendet noch als Fehler');
$pdo->prepare("INSERT INTO kbs_plattform_abrechnungen (kunde_org_id, org_kennung, art, schluessel, zeitraum_von, zeitraum_bis, monate, positionen, netto_cent, bezug_rechnung_id, status)
    VALUES (?, '', 'gutschrift', ?, '2027-07-12', '2028-01-11', 6, ?, 17100, ?, 'offen')")
    ->execute([$g8, 'gutschrift:' . $jahrG8['id'] . ':k' . $kG8['id'], json_encode([['erstattung', 'Anteilige Erstattung (Test)', 17100]]), (int)$jahrG8['rechnung_id']]);
$idRueck = (int)$pdo->lastInsertId();
pruefe($a->ausfuehren($idRueck, true, '2027-07-03') === null && $gutschriften($g8) === [], 'Rückhalt bei „Erneut versuchen“: ausfuehren() gibt null zurück, Zeile entfernt');
// Eine spätere neue Kündigung bekommt ihre Gutschrift (der Schlüssel ist frei)
$kuendigungen->erfassen($g8, '2027-07-05', '2027-08-31', 'Erneute Kündigung (Test)', strtotime('2027-07-05 10:00:00'));
$a->lauf($g8, '2027-09-01');
$gs = $gutschriften($g8);
pruefe(count($gs) === 1 && $gs[0]['rechnung_id'] !== null && $gs[0]['status'] === 'versendet' && (int)$gs[0]['monate'] === 4,
    'Neue Kündigung zum 31.08.2027: Gutschrift über 4 Restmonate erstellt');

$g9 = $gutschriftFehler('pa-gut9');
pruefe(count($gutschriften($g9)) === 1, 'Zweiter Kunde: Gutschrift-Zeile im Status „fehler“');
$kuendigungen->zuruecknehmen($g9, null);
$a->lauf($g9, '2027-07-02');
pruefe($gutschriften($g9) === [], 'Kündigung zurückgenommen: geplante Gutschrift-Zeile gelöscht, nichts erstellt');

// ---------- Vor dem Start registriert (alte Erstrechnung), erst danach freigeschaltet ----------
/** Organisation ohne vertrag_beginn, registriert am $erstellt, freigeschaltet am $frei (Start der Abrechnung: 01.01.2027). */
$altReg = function (string $kuerzel, string $zahlungsweise, string $frei, string $erstellt = '2026-12-20 09:00:00') use ($pdo): int {
    [$org] = testOrg($pdo, $kuerzel);
    Apps::paketeSpeichern($pdo, $org, ['finanzen']);
    Apps::zahlungsweiseSpeichern($pdo, $org, $zahlungsweise);
    $pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = NULL, freigabe_status = 'freigegeben', freigegeben_am = ?, erstellt_am = ? WHERE id = ?")
        ->execute([$frei . ' 10:00:00', $erstellt, $org]);
    return $org;
};
$schluessel = fn(int $org): array => array_column($zeilen($org), 'schluessel');

$v1 = $altReg('pa-alt1', 'jaehrlich', '2027-02-10');
$a->lauf($v1, '2027-02-10');
$a->lauf($v1, '2028-02-09');
pruefe($zeilen($v1) === [], 'Alt registriert, jährlich: das erste Jahr ist mit der Erstrechnung bezahlt, keine Rechnung bei der Freischaltung');
$a->lauf($v1, '2028-02-10');
pruefe($schluessel($v1) === ['jahr:2028-02-10'] && $zeile($v1, 'jahr:2028-02-10')['status'] === 'versendet', 'Alt registriert, jährlich: erste Rechnung am ersten Jahrestag');

$v2 = $altReg('pa-alt2', 'monatlich', '2027-02-15');
$a->lauf($v2, '2027-03-01');
pruefe($zeilen($v2) === [], 'Alt registriert, monatlich ab 15.02.: am 01.03. noch nichts (bezahlt bis 14.03.)');
$a->lauf($v2, '2027-04-01');
pruefe($schluessel($v2) === ['monat:2027-04-01'], 'Alt registriert, monatlich ab 15.02.: erste Rechnung am 01.04.');

$v3 = $altReg('pa-alt3', 'monatlich', '2027-02-01');
$a->lauf($v3, '2027-02-01');
pruefe($zeilen($v3) === [], 'Alt registriert, monatlich ab 01.02.: Februar bezahlt');
$a->lauf($v3, '2027-03-01');
pruefe($schluessel($v3) === ['monat:2027-03-01'], 'Alt registriert, monatlich ab 01.02.: erste Rechnung am 01.03.');

// Mit Testzeitraum: keine Erstrechnung bei der Registrierung, vertrag_beginn vom Ende des Tests – normal berechnet
$v4 = $altReg('pa-alt4', 'jaehrlich', '2027-01-10');
$pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = '2027-02-10' WHERE id = ?")->execute([$v4]);
$a->lauf($v4, '2027-02-10');
pruefe($schluessel($v4) === ['jahr:2027-02-10'], 'Registriert mit Testzeitraum: Jahresrechnung zum Vertragsbeginn, kein freier Zeitraum');

$v5 = $altReg('pa-alt5', 'jaehrlich', '2027-02-10', '2027-01-05 09:00:00');
$a->lauf($v5, '2027-02-10');
pruefe($schluessel($v5) === ['jahr:2027-02-10'], 'Registriert nach dem Start: Jahresrechnung bei der Freischaltung');

// Zusatzbuchung im bezahlten Jahr wird berechnet (wie bei Bestandskunden); Kündigung: Gutschrift nur zur Zusatzrechnung
$v6 = $altReg('pa-alt6', 'jaehrlich', '2027-02-10');
Apps::paketeSpeichern($pdo, $v6, ['finanzen', 'vertrieb']);
$a->zusatzPlanen($v6, ['paket_vertrieb'], '2027-05-15');
$zusV6 = $zeile($v6, 'zusatz:paket_vertrieb:2027-06-01');
pruefe($zusV6 !== null && $zusV6['status'] === 'versendet' && (int)$zusV6['monate'] === 8 && (int)$zusV6['netto_cent'] === 7600,
    'Alt registriert, Zusatzbuchung im bezahlten Jahr: Zusatzrechnung über 8 Monate (76,00 €)');
$kuendigungen->erfassen($v6, '2027-06-10', '2027-08-31', 'Sonderkündigung (Test)', strtotime('2027-06-10 10:00:00'));
$a->lauf($v6, '2027-09-01');
$gs = $gutschriften($v6);
pruefe(count($gs) === 1 && (int)$gs[0]['bezug_rechnung_id'] === (int)$zusV6['rechnung_id'] && (int)$gs[0]['monate'] === 5 && (int)$gs[0]['netto_cent'] === 4750,
    'Kündigung im bezahlten Jahr: Gutschrift nur zur Zusatzrechnung (5 von 8 Monaten), keine zum außerhalb bezahlten Jahr');
pruefe(array_filter($zeilen($v6), fn($z) => $z['art'] === 'jahr') === [], 'Kündigung im bezahlten Jahr: keine Jahreszeile');

// Wechsel monatlich → jährlich im bezahlten Monat: die Jahresrechnung zum Stichtag kommt (wie bei Bestandskunden)
$v7 = $altReg('pa-alt7', 'monatlich', '2027-02-15');
$pdo->prepare("UPDATE kbs_organisationen SET zahlungsweise_neu = 'jaehrlich', zahlungsweise_ab = '2027-03-01' WHERE id = ?")->execute([$v7]);
$a->lauf($v7, '2027-03-01');
pruefe($schluessel($v7) === ['jahr:2027-03-01'], 'Alt registriert, Wechsel auf jährlich zum 01.03.: Jahresrechnung zum Stichtag');

// ---------- „Löschung stoppen“: Die gesperrte Zeit wird nicht berechnet ----------
Apps::preiseSpeichern($pdo, ['paket_finanzen' => '30,00']);
/** Kündigt zum $ende, beendet den Vertrag, lässt den Cron laufen und stoppt am $stopp die Löschung. */
$gestoppt = function (int $org, string $ende, string $stopp) use ($pdo, $a, $kuendigungen): void {
    $kuendigungen->erfassen($org, substr($ende, 0, 8) . '01', $ende, 'Kündigung (Test)', strtotime(substr($ende, 0, 8) . '01 10:00:00'));
    $k = $kuendigungen->laufende($org);
    $pdo->prepare("UPDATE kbs_kuendigungen SET status = 'beendet' WHERE id = ?")->execute([(int)$k['id']]);
    $pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'beendet' WHERE id = ?")->execute([$org]);
    $a->lauf($org, $stopp);
    $kuendigungen->stoppen((int)$k['id'], strtotime($stopp . ' 10:00:00'));
};
$schluessel = fn(int $org): array => array_column($zeilen($org), 'schluessel');

$pm = $kunde('pa-stop-m', 'monatlich', '2027-01-12');
$a->lauf($pm, '2027-03-01');
$gestoppt($pm, '2027-03-31', '2027-05-15');
$a->lauf($pm, '2027-06-01');
pruefe($schluessel($pm) === ['monat:2027-02-01', 'monat:2027-03-01', 'monat:2027-06-01'],
    'Monatlich: April und Mai (gesperrt, angebrochener Monat) werden nicht berechnet – ' . implode(', ', $schluessel($pm)));

$pe = $kunde('pa-stop-e', 'monatlich', '2027-01-12');
$a->lauf($pe, '2027-03-01');
$gestoppt($pe, '2027-03-31', '2027-05-01');
$a->lauf($pe, '2027-05-01');
pruefe($schluessel($pe) === ['monat:2027-02-01', 'monat:2027-03-01', 'monat:2027-05-01'], 'Gestoppt am 1.: Dieser Monat wird berechnet');

$pj = $kunde('pa-stop-j', 'jaehrlich', '2027-01-12');
$a->lauf($pj, '2027-01-12');
$gestoppt($pj, '2028-01-11', '2028-03-05');
$a->lauf($pj, '2028-03-05');
$z = $zeile($pj, 'jahr:2028-01-12');
pruefe($z !== null && $z['zeitraum_von'] === '2028-04-01' && $z['zeitraum_bis'] === '2029-01-11' && (int)$z['monate'] === 9
    && (int)$z['netto_cent'] === 25650 && $z['status'] === 'versendet',
    'Jährlich: Rest der Laufzeit ab dem 1. nach dem Stoppen, 9 volle Monate, 256,50 € netto, sofort berechnet');
$a->lauf($pj, '2028-04-02');
pruefe(count($zeilen($pj)) === 2, 'Jährlich: am 01.04. nichts doppelt');
$a->lauf($pj, '2029-01-12');
pruefe((int)($zeile($pj, 'jahr:2029-01-12')['monate'] ?? 0) === 12, 'Jährlich: das nächste Jahr wieder voll');

$pv = $kunde('pa-stop-v', 'jaehrlich', '2027-01-12');
$a->lauf($pv, '2027-01-12');
$gestoppt($pv, '2028-01-11', '2028-01-12');
$a->lauf($pv, '2028-01-12');
pruefe((int)($zeile($pv, 'jahr:2028-01-12')['monate'] ?? 0) === 12, 'Gestoppt am ersten Tag der Laufzeit: volles Jahr');

// ---------- Schalter in der Plattform-Verwaltung ----------
$pdo->exec('DELETE FROM kbs_plattform_einstellungen');
$aus = new PlattformAbrechnung($pdo);
pruefe(!$aus->aktiv() && $aus->start() === '' && !$aus->ausschaltbar(), 'Ohne config und Einstellung: nicht eingeschaltet');
$aus->einschalten('2027-02-03');
pruefe((new PlattformAbrechnung($pdo))->start() === '2027-02-03', 'Eingeschaltet: Start gespeichert und gelesen');
$aus->einschalten('2027-05-01');
pruefe((new PlattformAbrechnung($pdo))->start() === '2027-02-03', 'Noch einmal einschalten ändert den Start nicht');
erwarteFehler(fn() => (new PlattformAbrechnung($pdo))->ausschalten(), 'nicht mehr ausschalten', 'Mit Abrechnungen nicht mehr ausschaltbar');
$pdo->exec('DELETE FROM kbs_plattform_abrechnungen');
(new PlattformAbrechnung($pdo))->ausschalten();
pruefe(!(new PlattformAbrechnung($pdo))->aktiv(), 'Ohne Abrechnungen wieder ausschaltbar');

// ---------- Kopf der Plattform-Rechnung ----------
$pa = new PlattformAbrechnung($pdo, '2027-01-01');
$gg = $kunde('pa-kopf', 'jaehrlich', '2027-01-12');
$pdo->prepare("UPDATE kbs_organisationen SET name = 'Kopf Akademie GmbH', rechtsform = 'GmbH' WHERE id = ?")->execute([$gg]);
$pa->lauf($gg, '2027-01-12');
$rg = $rechnungen->nachId((int)$zeile($gg, 'jahr:2027-01-12')['rechnung_id']);
$pdf = $rechnungen->pdf((int)$rg['id']);
pruefe(str_contains($pdf, '(KI Business Suite)') && str_contains($pdf, '/Width 456'), 'Abrechnung: Kopf „KI Business Suite“ mit KBS-Logo');
pruefe(str_contains($pdf, '(Test pa-betr GmbH)'), 'Abrechnung: rechtlicher Name des Betreibers bleibt in der Fußzeile');
pruefe(str_starts_with($rg['empfaenger'], "Kopf Akademie GmbH\n"), 'Rechtsform wird nicht verdoppelt');
$hand = $rechnungen->entwurfSpeichern(null, ['kontakt_id' => (int)$rg['kontakt_id'], 'datum' => '2027-01-12', 'faellig_tage' => 14,
    'leistungsdatum' => 'Januar', 'betreff' => 'Seminar'], [['text' => 'Seminar', 'menge' => '1', 'einheit' => 'pauschal', 'einzelpreis' => 1000, 'ust_satz' => 19]]);
$pdf = $rechnungen->pdf($hand);
pruefe(!str_contains($pdf, '(KI Business Suite)') && !str_contains($pdf, '/Width 456'), 'Eigene Rechnung des Betreibers: Kopf bleibt wie bisher');

// Aufräumen: fremde Organisationen und Preise zurücksetzen; die eigenen nicht wartend oder gesperrt zurücklassen
// (spätere Testdateien zählen wartende Organisationen bzw. ändern die Spalte freigabe_status)
Mail::$abfangen = null;
$pdo->exec("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id IN ($monatlich, $wartend)");
$pdo->exec("UPDATE kbs_organisationen SET abrechnung_ab = NULL WHERE id IN (" . implode(',', $fremde ?: [0]) . ')');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE id = ?')->execute(['ALT-', $betreiber]);
if ($alterBetreiber !== false) {
    $pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $alterBetreiber]);
}
$pdo->exec('DELETE FROM kbs_app_preise');
$stmt = $pdo->prepare('INSERT INTO kbs_app_preise (app, preis_cent) VALUES (?, ?)');
foreach ($altePreise as $app => $cent) {
    $stmt->execute([$app, $cent]);
}
