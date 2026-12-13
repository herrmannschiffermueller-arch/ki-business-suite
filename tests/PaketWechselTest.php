<?php
// Vorgemerkte Paket- und Zahlungswechsel (PaketWechsel) und Zusatzrechnung (PlattformAbrechnung::zusatzPlanen):
// Dazugebuchtes gilt sofort (Jahreskunden bekommen eine anteilige Zusatzrechnung), Abbestelltes und ein Wechsel der
// Zahlungsweise erst zum Ende des Monats bzw. der Laufzeit.
$pdo = Db::get();
$orgs = new Organisationen($pdo);

// Wie PlattformAbrechnungTest: fremde Organisationen aus dem Weg, Preise und Betreiber-Organisation merken
$fremde = array_map('intval', $pdo->query('SELECT id FROM kbs_organisationen')->fetchAll(PDO::FETCH_COLUMN));
$pdo->exec("UPDATE kbs_organisationen SET abrechnung_ab = '2099-12-31'");
$altePreise = $pdo->query('SELECT app, preis_cent FROM kbs_app_preise')->fetchAll(PDO::FETCH_KEY_PAIR);
$stmt = $pdo->prepare('SELECT id FROM kbs_organisationen WHERE kennung = ?');
$stmt->execute([KBS_EIGENE_ORG]);
$alterBetreiber = $stmt->fetchColumn();
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);

$post = [];
Mail::$abfangen = function (string $an, array $m, array $anhaenge = []) use (&$post): void {
    $post[] = [$an, $m, $anhaenge];
};
$zeile = function (int $org, string $schluessel) use ($pdo): ?array {
    $stmt = $pdo->prepare('SELECT * FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ? AND schluessel = ?');
    $stmt->execute([$org, $schluessel]);
    return $stmt->fetch() ?: null;
};
$anzahl = function (int $org, string $art) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ? AND art = ?');
    $stmt->execute([$org, $art]);
    return (int)$stmt->fetchColumn();
};

[$betreiber] = testOrg($pdo, 'pw-betr', 'euer', ['steuernummer' => '203/999/22222', 'iban' => 'DE89370400440532013000']);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $betreiber]);
Apps::paketeSpeichern($pdo, $betreiber, ['finanzen']);
$rechnungen = new Rechnungen($pdo, $betreiber);

// Preise: Finanzen 30,00 €, Vertrieb 10,00 €, Arbeit kostet nichts (0 €)
$pdo->exec('DELETE FROM kbs_app_preise');
Apps::preiseSpeichern($pdo, ['paket_finanzen' => '30,00', 'paket_vertrieb' => '10,00', 'paket_verein' => '25,00']);
PlattformAbrechnung::$startFuerTests = '2027-01-01';
$a = new PlattformAbrechnung($pdo);
$eigene = [];

/** Freigeschaltete Kunden-Organisation mit Paketen, Zahlungsweise und Vertragsbeginn. */
$kunde = function (string $kuerzel, string $zahlungsweise, string $beginn, array $pakete) use ($pdo, &$eigene): int {
    [$org] = testOrg($pdo, $kuerzel, null);
    Apps::paketeSpeichern($pdo, $org, $pakete);
    Apps::zahlungsweiseSpeichern($pdo, $org, $zahlungsweise);
    $pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = ?, freigabe_status = 'freigegeben', testzeitraum = 0 WHERE id = ?")->execute([$beginn, $org]);
    $eigene[] = $org;
    return $org;
};

// ---------- Jahreskunde bucht dazu: sofort, Zusatzrechnung über die vollen Monate bis zum Laufzeitende ----------
$jahr = $kunde('pw-jahr', 'jaehrlich', '2027-01-12', ['finanzen']);
$a->lauf($jahr, '2027-01-12');
pruefe($zeile($jahr, 'jahr:2027-01-12') !== null, 'Jahresrechnung zum Vertragsbeginn');
$post = [];
$erg = PaketWechsel::aendern($pdo, $jahr, ['finanzen', 'vertrieb'], [], 'jaehrlich', '2027-03-15');
pruefe($erg['neu'] === ['paket_vertrieb'] && $erg['ab'] === null && $erg['zahlungsweiseAb'] === null, 'Vertrieb kommt sofort dazu');
$o = $orgs->nachId($jahr);
pruefe($o['paket'] === 'finanzen,vertrieb' && Apps::an($o, 'crm') && $o['paket_neu'] === null, 'Paket und Apps sofort gebucht, keine Vormerkung');
$z = $zeile($jahr, 'zusatz:paket_vertrieb:2027-04-01');
pruefe($z !== null && $z['art'] === 'zusatz' && $z['zeitraum_von'] === '2027-04-01' && $z['zeitraum_bis'] === '2028-01-11' && (int)$z['monate'] === 9
    && (int)$z['netto_cent'] === 8550, 'Zusatzrechnung: 01.04.2027 – 11.01.2028, 9 Monate, 85,50 € netto (5 % Rabatt)');
pruefe($z !== null && $z['status'] === 'versendet' && $z['rechnung_id'] !== null, 'Zusatzrechnung sofort gestellt und versendet');
$r = $z !== null ? $rechnungen->nachId((int)$z['rechnung_id']) : null;
$pos = $r['positionen'] ?? [];
pruefe($r !== null && Geld::ausDb($r['netto']) === 8550 && count($pos) === 2 && (float)$pos[0]['menge'] === 9.0 && Geld::ausDb($pos[0]['einzelpreis']) === 1000
    && $pos[1]['text'] === 'Rabatt jährliche Zahlung 5 %' && Geld::ausDb($pos[1]['einzelpreis']) === -450 && $r['leistungsdatum'] === '01.04.2027 – 11.01.2028',
    'Rechnung: Vertrieb 9 × 10,00 €, Rabatt −4,50 €, Leistungszeitraum');
pruefe(str_contains((string)$r['betreff'], 'Zusatz'), 'Betreff nennt die Zusatzbuchung: ' . ($r['betreff'] ?? ''));
pruefe(count(array_filter($post, fn($p) => str_starts_with($p[1]['betreff'], 'Rechnung '))) === 1, 'Rechnungsmail an den Administrator');

// Abbestellen: bleibt bis zum Laufzeitende, dann weg
$erg = PaketWechsel::aendern($pdo, $jahr, ['finanzen'], [], 'jaehrlich', '2027-05-01');
$o = $orgs->nachId($jahr);
pruefe($erg['ab'] === '2028-01-12' && $erg['neu'] === [], 'Abbestellung zum Folgetag des Laufzeitendes (12.01.2028)');
pruefe(Apps::an($o, 'crm') && $o['paket'] === 'finanzen,vertrieb' && $o['paket_neu'] === 'finanzen' && $o['pakete_ab'] === '2028-01-12', 'Apps weiter an, Vormerkung gespeichert');
pruefe(PaketWechsel::stand($o, '2028-01-11')['paket'] === 'finanzen,vertrieb' && PaketWechsel::stand($o, '2028-01-12')['paket'] === 'finanzen'
    && !Apps::an(PaketWechsel::stand($o, '2028-01-12'), 'crm'), 'stand(): bis 11.01.2028 mit Vertrieb, ab 12.01.2028 ohne');

// Zweiter Wechsel bei offener Vormerkung, am 1.: Arbeit (0 €) dazu, Vertrieb bleibt abbestellt
$erg = PaketWechsel::aendern($pdo, $jahr, ['finanzen', 'arbeit'], [], 'jaehrlich', '2027-05-01');
$o = $orgs->nachId($jahr);
pruefe($erg['neu'] === ['paket_arbeit'] && $erg['ab'] === '2028-01-12' && $o['paket'] === 'finanzen,vertrieb,arbeit' && $o['paket_neu'] === 'finanzen,arbeit',
    'Zweiter Wechsel: Arbeit sofort, Vertrieb weiter abbestellt zum 12.01.2028');
$z0 = $zeile($jahr, 'zusatz:paket_arbeit:2027-05-01');
pruefe($z0 !== null && $z0['status'] === 'entfaellt' && (int)$z0['monate'] === 8 && (int)$z0['netto_cent'] === 0 && $z0['rechnung_id'] === null,
    'Am 1. gebucht: Zusatz ab diesem Tag (8 Monate); 0 € → entfällt, keine Rechnung');

// Rücknahme vor dem Stichtag: Vormerkung weg, keine zweite Zusatzrechnung für Vertrieb
$erg = PaketWechsel::aendern($pdo, $jahr, ['finanzen', 'vertrieb', 'arbeit'], [], 'jaehrlich', '2027-06-01');
$o = $orgs->nachId($jahr);
pruefe($erg['neu'] === [] && $erg['ab'] === null && $o['paket_neu'] === null && $o['apps_aus_neu'] === null && $o['pakete_ab'] === null, 'Rücknahme löscht die Vormerkung');
pruefe($anzahl($jahr, 'zusatz') === 2, 'Rücknahme erzeugt keine weitere Zusatzrechnung');

// Erneut abbestellt; die Jahresrechnung am 12.01.2028 berechnet schon ohne Vertrieb (auch bevor anwenden() lief)
PaketWechsel::aendern($pdo, $jahr, ['finanzen', 'arbeit'], [], 'jaehrlich', '2027-06-01');
$a->lauf($jahr, '2028-01-12');
$j2 = $zeile($jahr, 'jahr:2028-01-12');
pruefe($j2 !== null && (int)$j2['netto_cent'] === 34200 && !str_contains((string)$j2['positionen'], 'paket_vertrieb'), 'Jahresrechnung 2028 nach dem Stand am Rechnungstag: ohne Vertrieb');
PaketWechsel::anwenden($pdo, '2028-01-11');
pruefe($orgs->nachId($jahr)['paket'] === 'finanzen,vertrieb,arbeit' && $orgs->nachId($jahr)['pakete_ab'] === '2028-01-12', 'Vor dem Stichtag wendet anwenden() nichts an');
pruefe(PaketWechsel::anwenden($pdo, '2028-01-12') >= 1, 'anwenden() am Stichtag');
$o = $orgs->nachId($jahr);
pruefe($o['paket'] === 'finanzen,arbeit' && !Apps::an($o, 'crm') && $o['paket_neu'] === null && $o['pakete_ab'] === null, 'Am Stichtag: Vertrieb weg, Vormerkung geleert');

// ---------- Monatskunde: Abbestellung zum nächsten 1., Dazubuchen ohne Zusatzrechnung ----------
$mon = $kunde('pw-mon', 'monatlich', '2027-01-12', ['finanzen', 'vertrieb']);
$erg = PaketWechsel::aendern($pdo, $mon, ['finanzen'], [], 'monatlich', '2027-03-15');
$o = $orgs->nachId($mon);
pruefe($erg['ab'] === '2027-04-01' && $o['pakete_ab'] === '2027-04-01' && $o['paket'] === 'finanzen,vertrieb', 'Monatskunde: abbestellt zum nächsten 1.');
$a->lauf($mon, '2027-04-01');
$m4 = $zeile($mon, 'monat:2027-04-01');
$m3 = $zeile($mon, 'monat:2027-03-01');
pruefe($m4 !== null && (int)$m4['netto_cent'] === 3000 && $m3 !== null && (int)$m3['netto_cent'] === 4000, 'März noch mit Vertrieb (40,00 €), April ohne (30,00 €)');
PaketWechsel::anwenden($pdo, '2027-04-01');
$o = $orgs->nachId($mon);
pruefe($o['paket'] === 'finanzen' && $o['paket_neu'] === null && $o['pakete_ab'] === null && !Apps::an($o, 'crm'), 'anwenden() am 1.: Paket gesetzt, Vormerkung geleert');
$erg = PaketWechsel::aendern($pdo, $mon, ['finanzen'], [], 'monatlich', '2027-05-01');
pruefe($erg['ab'] === null && $erg['neu'] === [], 'Unveränderte Auswahl ändert nichts');
pruefe(KundeWerden::wechselText($erg) === '', 'Ohne Änderung und ohne Vormerkung kein Satz (Betreiber ändert nur Preise)');
$erg = PaketWechsel::aendern($pdo, $mon, ['finanzen', 'vertrieb'], [], 'monatlich', '2027-05-01');
pruefe($erg['neu'] === ['paket_vertrieb'] && $anzahl($mon, 'zusatz') === 0 && $orgs->nachId($mon)['paket'] === 'finanzen,vertrieb', 'Monatskunde bucht dazu: sofort, ohne Zusatzrechnung');
$erg = PaketWechsel::aendern($pdo, $mon, ['finanzen'], [], 'monatlich', '2027-05-01');
pruefe($erg['ab'] === '2027-06-01', 'Abbestellt am 1.: zum 1. des Folgemonats (der laufende Monat ist schon berechnet)');

// ---------- Monatlich → jährlich ----------
$mj = $kunde('pw-mj', 'monatlich', '2027-01-12', ['finanzen']);
$a->lauf($mj, '2027-03-15');
$erg = PaketWechsel::aendern($pdo, $mj, ['finanzen'], [], 'jaehrlich', '2027-03-15');
$o = $orgs->nachId($mj);
pruefe($erg['zahlungsweiseAb'] === '2027-04-01' && $o['zahlungsweise'] === 'monatlich' && $o['zahlungsweise_neu'] === 'jaehrlich', 'Monatlich → jährlich ab dem nächsten 1.');
$st = PaketWechsel::stand($o, '2027-04-01');
pruefe($st['zahlungsweise'] === 'jaehrlich' && $st['laufzeit_beginn'] === '2027-04-01' && $st['abrechnung_ab'] === '2027-04-01'
    && PaketWechsel::stand($o, '2027-03-31')['zahlungsweise'] === 'monatlich', 'stand(): ab 01.04.2027 jährlich mit neuer Laufzeit');
$a->lauf($mj, '2027-04-01');
$jz = $zeile($mj, 'jahr:2027-04-01');
pruefe($anzahl($mj, 'jahr') === 1 && $jz !== null && $jz['zeitraum_bis'] === '2028-03-31' && (int)$jz['netto_cent'] === 34200 && $zeile($mj, 'monat:2027-04-01') === null,
    'Lauf am 01.04.2027: genau eine Jahreszeile (bis 31.03.2028), keine Monatszeile April');
PaketWechsel::anwenden($pdo, '2027-04-01');
$o = $orgs->nachId($mj);
pruefe($o['zahlungsweise'] === 'jaehrlich' && $o['laufzeit_beginn'] === '2027-04-01' && $o['abrechnung_ab'] === '2027-04-01' && $o['zahlungsweise_neu'] === null && $o['zahlungsweise_ab'] === null,
    'anwenden(): Zahlungsweise, Laufzeitbeginn und Abrechnungsbeginn gesetzt');
$a->lauf($mj, '2027-06-01');
pruefe($anzahl($mj, 'jahr') === 1 && $anzahl($mj, 'monat') === 2, 'Danach keine weiteren Zeilen (Februar, März monatlich, ab April jährlich)');

// ---------- Jährlich → monatlich ----------
$jm = $kunde('pw-jm', 'jaehrlich', '2027-01-12', ['finanzen']);
$a->lauf($jm, '2027-01-12');
$erg = PaketWechsel::aendern($pdo, $jm, ['finanzen'], [], 'monatlich', '2027-06-01');
pruefe($erg['zahlungsweiseAb'] === '2028-01-12' && $orgs->nachId($jm)['zahlungsweise'] === 'jaehrlich', 'Jährlich → monatlich zum Folgetag des Laufzeitendes');
$a->lauf($jm, '2028-02-01');
pruefe($zeile($jm, 'monat:2028-02-01') !== null && $zeile($jm, 'monat:2028-01-01') === null && $zeile($jm, 'jahr:2028-01-12') === null,
    'Lauf am 01.02.2028: Monatszeile Februar, keine für Januar, keine neue Jahreszeile');
PaketWechsel::anwenden($pdo, '2028-02-01');
$o = $orgs->nachId($jm);
pruefe($o['zahlungsweise'] === 'monatlich' && $o['abrechnung_ab'] === '2028-01-12' && $o['zahlungsweise_neu'] === null, 'anwenden(): monatlich ab 12.01.2028');
$a->lauf($jm, '2028-03-01');
pruefe($zeile($jm, 'monat:2028-03-01') !== null && $anzahl($jm, 'jahr') === 1, 'Nach anwenden() weiter monatlich');

// ---------- Wechsel zur Vereinsverwaltung: als Ganzes zum Ende, ohne Zusatzrechnung ----------
$ver = $kunde('pw-ver', 'jaehrlich', '2027-01-12', ['finanzen']);
$a->lauf($ver, '2027-01-12');
$erg = PaketWechsel::aendern($pdo, $ver, ['verein'], ['archiv'], 'jaehrlich', '2027-03-15');
$o = $orgs->nachId($ver);
pruefe($erg['ab'] === '2028-01-12' && $erg['neu'] === [] && $o['paket'] === 'finanzen' && $o['paket_neu'] === 'verein' && !Apps::an($o, 'mitglieder'),
    'Finanzen → Verein: vorgemerkt zum 12.01.2028, Paket unverändert');
pruefe($anzahl($ver, 'zusatz') === 0, 'Wechsel zur Vereinsverwaltung ohne Zusatzrechnung');
$st = PaketWechsel::stand($o, '2028-01-12');
pruefe($st['paket'] === 'verein' && Apps::an($st, 'mitglieder') && Apps::an($st, 'archiv') && !Apps::an($st, 'lieferanten'),'stand() am Stichtag: Vereinsverwaltung mit Archiv');

// ---------- Teilweise Rücknahme: die entfallene Vormerkung wird genannt ----------
$teil = $kunde('pw-teil', 'monatlich', '2027-01-12', ['finanzen', 'vertrieb', 'arbeit']);
PaketWechsel::aendern($pdo, $teil, ['finanzen'], [], 'jaehrlich', '2027-03-15');
$text = KundeWerden::wechselText(PaketWechsel::aendern($pdo, $teil, ['finanzen', 'vertrieb'], [], 'jaehrlich', '2027-03-16'));
pruefe(str_contains($text, 'Die Vormerkung für ' . Apps::paketText('vertrieb') . ' entfällt.') && !str_contains($text, Apps::paketText('arbeit'))
    && !str_contains($text, 'Wechsel der Zahlungsweise entfällt'), 'Eine von zwei Abbestellungen zurückgenommen: sie wird genannt');
$text = KundeWerden::wechselText(PaketWechsel::aendern($pdo, $teil, ['finanzen', 'vertrieb'], [], 'monatlich', '2027-03-17'));
pruefe(str_contains($text, 'Der vorgemerkte Wechsel der Zahlungsweise entfällt.') && !str_contains($text, 'Die Vormerkung für'), 'Nur der Wechsel der Zahlungsweise zurückgenommen');

// ---------- Kündigung verfällt den Wechsel der Zahlungsweise endgültig ----------
$weg = $kunde('pw-kdg2', 'monatlich', '2027-01-12', ['finanzen', 'vertrieb']);
PaketWechsel::aendern($pdo, $weg, ['finanzen'], [], 'jaehrlich', '2027-03-15');
$adminWeg = KundeWerden::admin($pdo, $weg)['email'];
$entfallen = 'Der vorgemerkte Wechsel auf jährliche Zahlungsweise zum 01.04.2027 ist mit der Kündigung entfallen; bitte bei Bedarf neu vormerken.';
$post = [];
$kWeg = (new Kuendigung($pdo))->erfassen($weg, '2027-03-20', null, '', strtotime('2027-03-20 10:00:00'));
$mailWeg = array_values(array_filter($post, fn($p) => $p[0] === $adminWeg));
pruefe($kWeg['wechsel_entfallen'] === 'jaehrlich' && $kWeg['wechsel_entfallen_ab'] === '2027-04-01' && KuendigungMail::wechselEntfallen($kWeg) === $entfallen,
    'Kündigung merkt sich den entfallenen Wechsel – ' . KuendigungMail::wechselEntfallen($kWeg));
pruefe(count($mailWeg) === 1 && str_contains($mailWeg[0][1]['text'], $entfallen), 'Kündigungsbestätigung nennt den entfallenen Wechsel');
$post = [];
(new Kuendigung($pdo))->zuruecknehmen($weg, null, '', strtotime('2027-03-21 10:00:00'));
$mailWeg = array_values(array_filter($post, fn($p) => $p[0] === $adminWeg));
pruefe(count($mailWeg) === 1 && str_contains($mailWeg[0][1]['text'], $entfallen), 'Rücknahme-Mail nennt den entfallenen Wechsel erneut');
$o = $orgs->nachId($weg);
pruefe($o['zahlungsweise_neu'] === null && $o['zahlungsweise_ab'] === null && PaketWechsel::stand($o, '2027-04-01')['zahlungsweise'] === 'monatlich'
    && $o['pakete_ab'] === '2027-04-01', 'Nach Kündigung und Rücknahme kommt der Wechsel nicht zurück, die Abbestellung bleibt');
// Ohne vorgemerkten Wechsel: kein Satz
$post = [];
$kOhne = (new Kuendigung($pdo))->erfassen($weg, '2027-03-22', null, '', strtotime('2027-03-22 10:00:00'));
pruefe($kOhne['wechsel_entfallen'] === null && KuendigungMail::wechselEntfallen($kOhne) === ''
    && !str_contains(json_encode($post, JSON_UNESCAPED_UNICODE), 'entfallen'), 'Ohne vorgemerkten Wechsel: kein Hinweis');
(new Kuendigung($pdo))->zuruecknehmen($weg, null, '', strtotime('2027-03-22 11:00:00'));

// ---------- Kündigung nach vorgemerktem Wechsel: Zahlungsweise verfällt, Abbestellung gilt ----------
$kdg = $kunde('pw-kdg', 'monatlich', '2027-01-12', ['finanzen', 'vertrieb']);
PaketWechsel::aendern($pdo, $kdg, ['finanzen'], [], 'jaehrlich', '2027-03-15');
(new Kuendigung($pdo))->erfassen($kdg, '2027-03-20', null, '', strtotime('2027-03-20 10:00:00'));
$a->lauf($kdg, '2027-04-01');
$mk = $zeile($kdg, 'monat:2027-04-01');
pruefe($anzahl($kdg, 'jahr') === 0 && $mk !== null && (int)$mk['netto_cent'] === 3000, 'Gekündigt: am Stichtag keine Jahreszeile, Monat April ohne Vertrieb');
PaketWechsel::anwenden($pdo, '2027-04-01');
$o = $orgs->nachId($kdg);
pruefe($o['zahlungsweise'] === 'monatlich' && $o['zahlungsweise_neu'] === null && $o['zahlungsweise_ab'] === null && $o['paket'] === 'finanzen',
    'anwenden(): Wechsel der Zahlungsweise verfällt, Abbestellung angewendet');

// ---------- Vor dem Vertragsbeginn (wartend): alles sofort ----------
$wart = $kunde('pw-wart', 'monatlich', '2027-01-12', ['finanzen', 'vertrieb']);
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'wartend' WHERE id = ?")->execute([$wart]);
$erg = PaketWechsel::aendern($pdo, $wart, ['finanzen'], [], 'jaehrlich', '2027-03-15');
$o = $orgs->nachId($wart);
pruefe(KundeWerden::wechselText($erg) === 'Die Änderung gilt ab sofort.', 'Vor dem Vertragsbeginn gilt alles sofort');
pruefe($erg['ab'] === null && $erg['zahlungsweiseAb'] === null && $o['paket'] === 'finanzen' && $o['zahlungsweise'] === 'jaehrlich' && $o['paket_neu'] === null,
    'Vor dem Vertragsbeginn gilt jede Änderung sofort');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = ?")->execute([$wart]);

// ---------- Abrechnung ausgeschaltet: Wechsel wie sonst, nur ohne Rechnung ----------
PlattformAbrechnung::$startFuerTests = '';
$aus = $kunde('pw-aus', 'jaehrlich', '2027-01-12', ['finanzen']);
$erg = PaketWechsel::aendern($pdo, $aus, ['finanzen', 'vertrieb'], [], 'jaehrlich', '2027-03-15');
pruefe($erg['neu'] === ['paket_vertrieb'] && $orgs->nachId($aus)['paket'] === 'finanzen,vertrieb' && $anzahl($aus, 'zusatz') === 0, 'Ohne ABRECHNUNG_AB: Vertrieb sofort, keine Zusatzrechnung');
$erg = PaketWechsel::aendern($pdo, $aus, ['finanzen'], [], 'monatlich', '2027-03-15');
pruefe($erg['ab'] === '2028-01-12' && $erg['zahlungsweiseAb'] === '2028-01-12', 'Ohne ABRECHNUNG_AB: Abbestellung und Zahlungsweise vorgemerkt');
PaketWechsel::anwenden($pdo, '2028-01-12');
$o = $orgs->nachId($aus);
pruefe($o['paket'] === 'finanzen' && $o['zahlungsweise'] === 'monatlich', 'Ohne ABRECHNUNG_AB: anwenden() wirkt');
PlattformAbrechnung::$startFuerTests = '2027-01-01';

// Aufräumen: Zeilen und Kündigung der eigenen Organisationen löschen (sonst führt der Lauf über alle in
// PlattformAbrechnungTest sie aus), eigene Organisationen geparkt, fremde und Preise zurücksetzen
$liste = implode(',', $eigene);
$pdo->exec("DELETE FROM kbs_plattform_abrechnungen WHERE kunde_org_id IN ($liste)");
$pdo->exec("DELETE FROM kbs_kuendigungen WHERE organisation_id IN ($liste)");
$pdo->exec("UPDATE kbs_organisationen SET paket_neu = NULL, apps_aus_neu = NULL, pakete_ab = NULL, zahlungsweise_neu = NULL, zahlungsweise_ab = NULL,
    abrechnung_ab = '2099-12-31' WHERE id IN ($liste)");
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
Mail::$abfangen = null;
PlattformAbrechnung::$startFuerTests = null;
