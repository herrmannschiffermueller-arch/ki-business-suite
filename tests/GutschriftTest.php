<?php
// Gutschrift (nur Plattform-Abrechnung): Nummer aus dem Rechnungskreis, verrechnet bei unbezahlter, ausgezahlt bei
// bezahlter Ursprungsrechnung; Buchung in EÜR und Doppik, nie offene Forderung oder überfällig.
$pdo = Db::get();

/** Organisation mit Kunde und gestellter Rechnung über 100,00 € netto (19 %). @return array{0:int,1:Rechnungen,2:int,3:int} */
$aufbau = function (string $kuerzel, string $modus, string $datum = '2027-03-01') use ($pdo): array {
    [$org] = testOrg($pdo, $kuerzel, $modus, ['steuernummer' => '203/111/33333']);
    if ($modus === 'euer') {
        (new Euer($pdo, $org))->kontoSpeichern(null, 'Bank', 'bank', '0');
    }
    $kunde = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Klient AG', 'strasse' => 'Gasse 2', 'plz' => '91541', 'ort' => 'Rothenburg']);
    $r = new Rechnungen($pdo, $org);
    $rid = $r->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => $datum, 'betreff' => 'Plattform'], [['text' => 'Paket', 'menge' => '1', 'einzelpreis' => 10000, 'ust_satz' => 19]]);
    $r->stellen($rid);
    return [$org, $r, $rid, $kunde];
};
/** Summe der EÜR-Einnahmen (brutto) einer Organisation in Cent. */
$einnahmen = function (int $org) use ($pdo): int {
    $summe = 0;
    foreach ([2026, 2027] as $jahr) {
        foreach ((new Euer($pdo, $org))->liste($jahr, 'einnahme') as $b) {
            $summe += Geld::ausDb($b['brutto']);
        }
    }
    return $summe;
};
/** Salden (Soll − Haben) der Doppik-Konten 2027 nach Kontonummer. */
$salden = function (int $org) use ($pdo): array {
    $jahr = (new DpJahre($pdo, $org))->nachJahr(2027);
    return array_column((new DpAuswertung($pdo, $org))->susa((int)$jahr['id'])['zeilen'], 'saldo', 'nummer');
};

foreach (['euer', 'doppik'] as $modus) {
    $kurz = $modus === 'euer' ? 'gs-eu' : 'gs-dp';
    echo "  – $modus\n";

    // ---------- Gutschrift nach Zahlung: offen, dann ausgezahlt ----------
    [$org, $r, $rid] = $aufbau("$kurz-a", $modus);
    $r->bezahlt($rid, '2027-03-02');
    $gid = $r->gutschriftAnlegen($rid, 4000, 'Gutschrift Restmonate', '2027-03-04');
    $g = $r->nachId($gid);
    pruefe($g['art'] === 'gutschrift' && (int)$g['bezug_id'] === $rid && $g['status'] === 'entwurf' && Geld::ausDb($g['positionen'][0]['einzelpreis']) === -4000
        && (int)$g['positionen'][0]['ust_satz'] === 19 && Geld::ausDb($g['brutto']) === -4760, "$modus: Gutschrift als Entwurf mit negativer Position");
    $r->stellen($gid);
    $g = $r->nachId($gid);
    pruefe($g['status'] === 'offen' && (int)$g['verrechnet'] === 0 && str_starts_with($g['nummer'], 'RE-'), "$modus: Gutschrift nach Zahlung ist offen");
    pruefe(array_filter($r->liste('offen'), fn($z) => (int)$z['id'] === $gid) === [] && $r->kennzahlen()['offen_summe'] === 0 && $r->kennzahlen()['offen_anzahl'] === 0,
        "$modus: Offene Gutschrift ist keine offene Forderung");
    $r->bezahlt($gid, '2027-03-05');
    pruefe($r->nachId($gid)['status'] === 'bezahlt' && (int)$r->nachId($gid)['verrechnet'] === 0, "$modus: Gutschrift ausgezahlt");
    if ($modus === 'euer') {
        pruefe($einnahmen($org) === 11900 - 4760, 'EÜR: Einnahmen nach Auszahlung 7140 Cent');
        $a = (new Euer($pdo, $org))->auswertung(2027);
        pruefe($a['summe_einnahmen'] === 6000 && $a['umsatzsteuer'] === 1140 && $a['vorsteuer'] === 0, 'EÜR: Erlösminderung senkt Umsatzsteuer, keine Vorsteuer');
    } else {
        $rahmen = Kontenrahmen::fuerOrgId($pdo, $org);
        $s = $salden($org);
        pruefe(($s[Kontenrahmen::konto($rahmen, 'bank')] ?? null) === 7140 && ($s[Kontenrahmen::konto($rahmen, 'forderungen')] ?? 0) === 0, 'Doppik: Bank 7140, Forderungen 0 nach Auszahlung');
    }
    $umsatz = $r->kennzahlen()['umsatz_jahr'];
    pruefe(date('Y') !== '2027' || $umsatz === 6000, "$modus: Umsatz mit negativem Netto der Gutschrift");

    // Offene Gutschrift mit Fälligkeit in der Vergangenheit: nie überfällig
    $alt = $r->entwurfSpeichern(null, ['kontakt_id' => (int)$r->nachId($rid)['kontakt_id'], 'datum' => '2026-01-02', 'betreff' => 'Alt'], [['text' => 'Paket', 'menge' => '1', 'einzelpreis' => 10000, 'ust_satz' => 19]]);
    $r->stellen($alt);
    pruefe(in_array($alt, array_map('intval', array_column($r->liste('ueberfaellig'), 'id')), true) && $r->kennzahlen()['ueberfaellig_anzahl'] === 1, "$modus: Kontrolle – alte Rechnung ist überfällig");
    $r->bezahlt($alt, '2026-01-10');
    $gAlt = $r->gutschriftAnlegen($alt, 1000, 'Gutschrift alt', '2026-01-12');
    $r->stellen($gAlt);
    $gA = $r->nachId($gAlt);
    pruefe($gA['status'] === 'offen' && $gA['faellig_am'] < date('Y-m-d'), "$modus: Offene Gutschrift mit vergangener Fälligkeit");
    $ids = fn(string $st) => array_map('intval', array_column($r->liste($st), 'id'));
    pruefe(!in_array($gAlt, $ids('ueberfaellig'), true) && !in_array($gAlt, $ids('offen'), true) && $r->kennzahlen()['ueberfaellig_anzahl'] === 0,
        "$modus: Gutschrift weder in „offen“ noch „überfällig“, ueberfaellig_anzahl 0");
    $cf = new ControllingFinanz($pdo, (new Organisationen($pdo))->nachId($org));
    $op = $cf->offenePosten('2026-06-01');
    pruefe($op['summe'] === 0 && $op['kunden'] === [] && $cf->ausfallquote('2026-06-01')['n'] === 1, "$modus: Controlling lässt die Gutschrift aus");

    // ---------- Gutschrift vor Zahlung: verrechnet ----------
    [$org, $r, $rid] = $aufbau("$kurz-b", $modus);
    $gid = $r->gutschriftAnlegen($rid, 4000, 'Gutschrift Restmonate', '2027-03-04');
    $r->stellen($gid);
    $g = $r->nachId($gid);
    pruefe($g['status'] === 'bezahlt' && (int)$g['verrechnet'] === 1, "$modus: Unbezahlt: verrechnet");
    pruefe($r->verrechnet($rid) === -4760 && $r->kennzahlen()['offen_summe'] === 7140, "$modus: Offen nur der Rest");
    $zeile = array_values(array_filter($r->liste('offen'), fn($z) => (int)$z['id'] === $rid))[0] ?? [];
    pruefe(($zeile['offen_betrag'] ?? null) === 7140 && $r->nachId($rid)['status'] === 'offen', "$modus: liste() liefert offen_betrag 7140");
    $l = (new ControllingFinanz($pdo, (new Organisationen($pdo))->nachId($org)))->liquiditaet((new Organisationen($pdo))->nachId($org), '2027-03-05');
    pruefe(array_column(array_filter($l['posten'], fn($p) => $p['art'] === 'rechnung'), 'betrag') === [7140], "$modus: Liquiditätsvorschau mit dem Rest");
    pruefe((WorkflowKatalog::bezugDaten($pdo, $org, 'rechnung', $rid)['werte']['{betrag}'] ?? '') === Geld::format(7140, true), "$modus: Workflow-Platzhalter {betrag} nennt den Rest nach der Gutschrift");
    erwarteFehler(fn() => $r->stornieren($rid), 'Gutschrift', "$modus: Keine Stornierung mit verrechneter Gutschrift");
    erwarteFehler(fn() => $r->gutschriftAnlegen($rid, 6001, 'x', '2027-03-01'), 'höher', "$modus: Nicht mehr als der noch nicht gutgeschriebene Betrag");
    $r->bezahlt($rid, '2027-03-06');
    if ($modus === 'euer') {
        pruefe($einnahmen($org) === 7140, 'EÜR: Einnahmen 7140 (nur der Rest gebucht)');
        $a = (new Euer($pdo, $org))->auswertung(2027);
        pruefe($a['umsatzsteuer'] === 1140 && $a['vorsteuer'] === 0, 'EÜR: Umsatzsteuer 1140, Vorsteuer 0');
    } else {
        $rahmen = Kontenrahmen::fuerOrgId($pdo, $org);
        $s = $salden($org);
        pruefe(($s[Kontenrahmen::konto($rahmen, 'bank')] ?? null) === 7140 && ($s[Kontenrahmen::konto($rahmen, 'forderungen')] ?? 0) === 0
            && -($s[Kontenrahmen::konto($rahmen, 'erloese19')] ?? 0) === 6000, 'Doppik: Bank 7140, Forderungen 0, Erlöse 6000');
        $konten = new DpKonten($pdo, $org);
        $ust = $konten->nachUstSchluessel('ust19')['nummer'];
        $vst = $konten->nachUstSchluessel('vst19')['nummer'];
        pruefe(-($s[$ust] ?? 0) === 1140 && ($s[$vst] ?? 0) === 0, 'Doppik: Umsatzsteuerkonto 1900 - 760 = 1140 Cent, Vorsteuerkonto 0');
        $jahr = (new DpJahre($pdo, $org))->nachJahr(2027);
        $u = (new DpAuswertung($pdo, $org))->ustva((int)$jahr['id'], '2027-01-01', '2027-12-31');
        pruefe($u['ust_summe'] === 1140 && $u['vst_summe'] === 0 && $u['posten']['ust19']['bemessung'] === 6000, 'Doppik: UStVA zeigt Erlösminderung, keine Vorsteuer');
    }
    erwarteFehler(fn() => $r->gutschriftAnlegen($rid, 10001, 'x', '2027-03-01'), 'höher', "$modus: Nicht mehr als die Rechnung");
    erwarteFehler(fn() => $r->gutschriftAnlegen($gid, 100, 'x', '2027-03-01'), 'Gutschrift', "$modus: Keine Gutschrift zur Gutschrift");
    $entwurf = $r->entwurfSpeichern(null, ['kontakt_id' => (int)$r->nachId($rid)['kontakt_id'], 'datum' => '2027-03-01'], [['text' => 'x', 'einzelpreis' => 100, 'ust_satz' => 19]]);
    erwarteFehler(fn() => $r->gutschriftAnlegen($entwurf, 50, 'x', '2027-03-01'), 'gestellt', "$modus: Keine Gutschrift zum Entwurf");
    erwarteFehler(fn() => $r->gutschriftAnlegen($rid, 0, 'x', '2027-03-01'), 'größer als 0', "$modus: Betrag muss positiv sein");

    // ---------- Gutschrift über die volle unbezahlte Rechnung ----------
    [$org, $r, $rid] = $aufbau("$kurz-c", $modus);
    $gid = $r->gutschriftAnlegen($rid, 10000, 'Volle Gutschrift', '2027-03-04');
    $r->stellen($gid);
    pruefe($r->nachId($rid)['status'] === 'bezahlt' && $r->nachId($gid)['status'] === 'bezahlt' && $r->kennzahlen()['offen_summe'] === 0, "$modus: Volle Gutschrift: Ursprungsrechnung bezahlt");
    if ($modus === 'euer') {
        pruefe($einnahmen($org) === 0, 'EÜR: Volle Verrechnung bucht nichts');
    } else {
        $rahmen = Kontenrahmen::fuerOrgId($pdo, $org);
        $s = $salden($org);
        pruefe(($s[Kontenrahmen::konto($rahmen, 'forderungen')] ?? 0) === 0 && ($s[Kontenrahmen::konto($rahmen, 'erloese19')] ?? 0) === 0, 'Doppik: Forderung und Erlös ausgeglichen');
    }

    // Stornierte Ursprungsrechnung: Gutschrift-Entwurf lässt sich nicht stellen
    [$org, $r, $rid] = $aufbau("$kurz-d", $modus);
    $gid = $r->gutschriftAnlegen($rid, 1000, 'x', '2027-03-04');
    $r->stornieren($rid);
    erwarteFehler(fn() => $r->stellen($gid), 'storniert', "$modus: Gutschrift zu stornierter Rechnung nicht stellbar");
    erwarteFehler(fn() => $r->gutschriftAnlegen($rid, 1000, 'x', '2027-03-04'), 'storniert', "$modus: Keine Gutschrift zur stornierten Rechnung");
}

// PDF mit Gutschrift-Überschrift
[$org, $r, $rid] = $aufbau('gs-pdf', 'euer');
$gid = $r->gutschriftAnlegen($rid, 4000, 'Gutschrift Restmonate', '2027-03-04');
$r->stellen($gid);
pruefe(str_starts_with($r->pdf($gid), '%PDF-'), 'PDF der Gutschrift wird erzeugt');
pruefe(str_contains($r->nachId($gid)['betreff'], 'Gutschrift zur Rechnung ' . $r->nachId($rid)['nummer']), 'Betreff nennt die Ursprungsrechnung');
