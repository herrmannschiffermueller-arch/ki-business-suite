<?php
// Vorgemerkte Wechsel der Zahlungsweise (PaketWechsel): monatlich → jährlich ab dem nächsten 1., jährlich → monatlich
// zum Ende der Laufzeit; vor dem Vertragsbeginn gilt er sofort.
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
Apps::paketeSpeichern($pdo, $betreiber, ['komplett']);
$rechnungen = new Rechnungen($pdo, $betreiber);

// Preis: Komplettes Paket 30,00 €
$pdo->exec('DELETE FROM kbs_app_preise');
Apps::preiseSpeichern($pdo, ['paket_komplett' => '30,00']);
PlattformAbrechnung::$startFuerTests = '2027-01-01';
$a = new PlattformAbrechnung($pdo);
$eigene = [];

/** Freigeschaltete Kunden-Organisation mit Paketen, Zahlungsweise und Vertragsbeginn. */
$kunde = function (string $kuerzel, string $zahlungsweise, string $beginn) use ($pdo, &$eigene): int {
    [$org] = testOrg($pdo, $kuerzel, null);
    Apps::paketeSpeichern($pdo, $org, ['komplett']);
    Apps::zahlungsweiseSpeichern($pdo, $org, $zahlungsweise);
    $pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = ?, freigabe_status = 'freigegeben', testzeitraum = 0 WHERE id = ?")->execute([$beginn, $org]);
    $eigene[] = $org;
    return $org;
};

// ---------- Monatlich → jährlich: neue Laufzeit ab dem nächsten 1. ----------
$mj = $kunde('pw-mj', 'monatlich', '2027-01-12');
$erg = PaketWechsel::aendern($pdo, $mj, 'jaehrlich', '2027-03-15');
pruefe($erg['zahlungsweiseAb'] === '2027-04-01' && !$erg['sofort'], 'Monatlich → jährlich: vorgemerkt zum 01.04.');
pruefe(KundeWerden::wechselText($erg) === 'Die Zahlungsweise wechselt zum 01.04.2027.', 'Rückmeldung nennt den Stichtag');
$o = $orgs->nachId($mj);
pruefe($o['zahlungsweise'] === 'monatlich' && $o['zahlungsweise_neu'] === 'jaehrlich' && $o['zahlungsweise_ab'] === '2027-04-01'
    && PaketWechsel::stand($o, '2027-03-31')['zahlungsweise'] === 'monatlich' && PaketWechsel::stand($o, '2027-04-01')['zahlungsweise'] === 'jaehrlich',
    'stand(): ab 01.04.2027 jährlich');
// Rücknahme vor dem Stichtag
$erg = PaketWechsel::aendern($pdo, $mj, 'monatlich', '2027-03-20');
$o = $orgs->nachId($mj);
pruefe($erg['zahlungsweiseAb'] === null && $erg['entfaellt'] && $o['zahlungsweise_neu'] === null && $o['zahlungsweise_ab'] === null
    && KundeWerden::wechselText($erg) === 'Die vorgemerkte Änderung entfällt.', 'Zurück zur jetzigen Zahlungsweise: Vormerkung entfällt');
PaketWechsel::aendern($pdo, $mj, 'jaehrlich', '2027-03-20');
PaketWechsel::anwenden($pdo, '2027-04-01');
$o = $orgs->nachId($mj);
pruefe($o['zahlungsweise'] === 'jaehrlich' && $o['zahlungsweise_ab'] === null && $o['paket'] === 'komplett', 'anwenden() am Stichtag');
$a->lauf($mj, '2027-04-01');
$j = $zeile($mj, 'jahr:2027-04-01');
pruefe($j !== null && (int)$j['netto_cent'] === 34200, 'Jahresrechnung zum Stichtag: 342,00 € netto');

// ---------- Jährlich → monatlich: erst zum Ende der Laufzeit ----------
$jm = $kunde('pw-jm', 'jaehrlich', '2027-01-12');
$a->lauf($jm, '2027-01-12');
pruefe($zeile($jm, 'jahr:2027-01-12') !== null, 'Jahresrechnung zum Vertragsbeginn');
$erg = PaketWechsel::aendern($pdo, $jm, 'monatlich', '2027-06-01');
pruefe($erg['zahlungsweiseAb'] === '2028-01-12', 'Jährlich → monatlich zum 12.01.2028');
PaketWechsel::anwenden($pdo, '2028-01-11');
pruefe($orgs->nachId($jm)['zahlungsweise'] === 'jaehrlich', 'Vor dem Stichtag noch jährlich');
PaketWechsel::anwenden($pdo, '2028-01-12');
pruefe($orgs->nachId($jm)['zahlungsweise'] === 'monatlich', 'Am Stichtag monatlich');

// ---------- Kündigung: der vorgemerkte Wechsel entfällt ----------
$weg = $kunde('pw-kdg', 'monatlich', '2027-01-12');
PaketWechsel::aendern($pdo, $weg, 'jaehrlich', '2027-03-15');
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
pruefe($o['zahlungsweise_neu'] === null && $o['zahlungsweise_ab'] === null && PaketWechsel::stand($o, '2027-04-01')['zahlungsweise'] === 'monatlich',
    'Nach Kündigung und Rücknahme kommt der Wechsel nicht zurück');

// ---------- Vor dem Vertragsbeginn (wartend): sofort ----------
$wart = $kunde('pw-wart', 'monatlich', '2027-01-12');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'wartend' WHERE id = ?")->execute([$wart]);
$erg = PaketWechsel::aendern($pdo, $wart, 'jaehrlich', '2027-03-15');
pruefe($erg['sofort'] && $erg['zahlungsweiseAb'] === null && $orgs->nachId($wart)['zahlungsweise'] === 'jaehrlich'
    && KundeWerden::wechselText($erg) === 'Die Änderung gilt ab sofort.', 'Vor dem Vertragsbeginn gilt der Wechsel sofort');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = ?")->execute([$wart]);

// Aufräumen: Zeilen und Kündigung der eigenen Organisationen löschen (sonst führt der Lauf über alle in
// PlattformAbrechnungTest sie aus), eigene Organisationen geparkt, fremde und Preise zurücksetzen
$liste = implode(',', $eigene);
$pdo->exec("DELETE FROM kbs_plattform_abrechnungen WHERE kunde_org_id IN ($liste)");
$pdo->exec("DELETE FROM kbs_kuendigungen WHERE organisation_id IN ($liste)");
$pdo->exec("UPDATE kbs_organisationen SET zahlungsweise_neu = NULL, zahlungsweise_ab = NULL,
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
