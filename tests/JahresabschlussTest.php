<?php
// Jahresabschluss: Prüfliste, Reihenfolge, Sperre, Vortrag, Archivablage, Wiederöffnen und Rechte in Doppik und EÜR;
// EÜR-Sperre über alle Schreibwege; Seite in beiden Buchführungsarten.
declare(strict_types=1);
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$heute = '2026-02-10';
$titel = fn(Jahresabschluss $a, int $jahr, string $stufe, string $tag) => implode(' | ', array_column(array_filter($a->pruefliste($jahr, $tag), fn($p) => $p['stufe'] === $stufe), 'titel'));
$rendern = function (int $org, int $benutzer, string $pfad, array $get = [], array $post = []): array {
    $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $benutzer, 'org' => $org, 'seite' => $pfad, 'get' => (object)$get, 'post' => $post, 'belege' => sys_get_temp_dir()]));
    $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($p);
    unlink($auftrag);
    [$html, $status] = explode("\n@@STATUS ", $aus) + [1 => '{}'];
    return [$html, json_decode($status, true) ?? []];
};
$frei = function (int $org) use ($pdo): void {
    $pdo->exec("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = $org");
    $pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0 WHERE org_id = $org");
};
$mitarbeiter = function (int $org, string $name) use ($pdo): int {
    $pdo->prepare("INSERT INTO kbs_benutzer (org_id, name, email, benutzername, passwort_hash, rolle) SELECT org_id, name, email, ?, passwort_hash, 'mitglied' FROM kbs_benutzer WHERE org_id = ? LIMIT 1")->execute([$name, $org]);
    return (int)$pdo->lastInsertId();
};

// ---------- Doppik ----------
foreach (['skr03' => ['1200', '1000', '8400', '0800', '0420', '4900'], 'skr04' => ['1800', '1600', '4400', '2900', '0650', '6300']] as $rahmen => [$bank, $kasse, $erloes, $kapital, $geraet, $aufwand]) {
    [$id, $admin] = testOrg($pdo, "ja-$rahmen", 'doppik', ['kontenrahmen' => $rahmen, 'rechtsform' => 'GmbH']);
    $frei($id);
    $org = $orgs->nachId($id);
    $jahre = new DpJahre($pdo, $id);
    $pdo->exec("DELETE FROM kbs_dp_jahre WHERE org_id = $id");
    $jahre->anlegen(2024);
    $jahre->anlegen(2025);
    $bu = new DpBuchungen($pdo, $id);
    $satz = fn(string $d, string $s, string $h, int $c) => $bu->buchen($d, 'Test', [['konto' => $s, 'soll' => $c], ['konto' => $h, 'haben' => $c]]);
    $satz('2024-01-01', $bank, $kapital, 1000000);
    $satz('2024-06-01', $bank, $erloes, 50000);
    $a = new Jahresabschluss($pdo, $org, $admin);
    pruefe(str_contains($titel($a, 2024, 'blockiert', '2024-12-31'), 'läuft noch') && $titel($a, 2024, 'blockiert', $heute) === '', "$rahmen: am 31.12. blockiert, danach frei");
    $b = $titel($a, 2025, 'blockiert', $heute);
    pruefe(str_contains($b, '2024 ist noch offen') && str_contains($b, 'Anfangsbestände aus 2024'), "$rahmen: Vorjahr offen und Anfangsbestände fehlen");
    erwarteFehler(fn() => $a->abschliessen(2025, $heute), 'noch nicht abschließen', "$rahmen: Reihenfolge wird erzwungen");
    pruefe(!$pdo->inTransaction() && $jahre->nachJahr(2025)['gesperrt'] == 0, "$rahmen: abgelehnter Abschluss ändert nichts");

    (new Anlagen($pdo, $id))->anlegen(['bezeichnung' => 'Regal', 'datum' => '2024-07-01', 'betrag' => 120000, 'methode' => 'linear', 'nd' => 10, 'anlage_konto' => $geraet, 'afa_konto' => '']);
    pruefe(str_contains($titel($a, 2024, 'blockiert', $heute), 'Abschreibung'), "$rahmen: offene AfA blockiert");
    $satz('2024-07-01', $geraet, $bank, 120000);
    (new Anlagen($pdo, $id))->buchen(2024);
    $schief = $satz('2024-08-01', $bank, '9000', 700);
    pruefe(str_contains($titel($a, 2024, 'blockiert', $heute), 'weichen um 7,00'), "$rahmen: Bilanzdifferenz blockiert");
    $bu->stornieren($schief);
    $satz('2024-09-01', $aufwand, $kasse, 500);
    pruefe(str_contains($titel($a, 2024, 'hinweis', $heute), 'im Minus') && $titel($a, 2024, 'blockiert', $heute) === '', "$rahmen: negative Kasse ist nur ein Hinweis");
    $pdo->prepare("INSERT INTO kbs_dauerbuchungen (org_id, bezeichnung, modus, buchungstext, brutto, soll_konto, haben_konto, intervall, start_am, anker_tag, naechster_termin, status, angelegt_am) VALUES (?, 'x', 'doppik', 'x', '1.00', ?, ?, 'monatlich', '2024-12-01', 1, '2024-12-01', 'aktiv', NOW())")->execute([$id, $aufwand, $bank]);
    pruefe(str_contains($titel($a, 2024, 'blockiert', $heute), 'Dauerbuchung'), "$rahmen: fällige Dauerbuchung blockiert");
    $pdo->exec("DELETE FROM kbs_dauerbuchungen WHERE org_id = $id");
    $kontakt = (new Lieferanten($pdo, $id))->anlegen(['firmenname' => 'Lieferant']);
    $er = $pdo->prepare("INSERT INTO kbs_einkauf_eingangsrechnungen (org_id, kontakt_id, rechnungsnummer, datum, netto_cent, brutto_cent, status, bezahlt_am) VALUES (?, ?, ?, ?, 10000, 11900, ?, ?)");
    $er->execute([$id, $kontakt, 'a', '2024-12-10', 'bezahlt', '2025-01-05']);
    $er->execute([$id, $kontakt, 'b', '2024-12-11', 'erfasst', null]);
    $er->execute([$id, $kontakt, 'c', '2024-12-12', 'bezahlt', '2024-12-30']);
    pruefe(str_contains($titel($a, 2024, 'hinweis', $heute), '2 Eingangsrechnungen waren am 31.12. unbezahlt (238,00'), "$rahmen: am Stichtag unbezahlte Eingangsrechnungen mit Summe");

    $ma = $mitarbeiter($id, "ma-$rahmen");
    erwarteFehler(fn() => (new Jahresabschluss($pdo, $org, $ma))->abschliessen(2024, $heute), 'Administrator', "$rahmen: Mitarbeiter darf nicht abschließen");
    $a->abschliessen(2024, $heute);
    $aus = new DpAuswertung($pdo, $id);
    pruefe($a->istAbgeschlossen(2024) && $aus->bilanz((int)$jahre->nachJahr(2025)['id'])['differenz'] === 0 && $aus->guv((int)$jahre->nachJahr(2025)['id'])['ergebnis'] === 0, "$rahmen: abgeschlossen, Folgejahr eröffnet");
    erwarteFehler(fn() => $satz('2024-12-31', $aufwand, $bank, 100), 'gesperrt', "$rahmen: abgeschlossenes Jahr nimmt nichts an");
    erwarteFehler(fn() => $a->abschliessen(2024, $heute), 'schon abgeschlossen', "$rahmen: zweimal abschließen geht nicht");
    pruefe($titel($a, 2025, 'blockiert', $heute) === 'Eine Abschreibung ist noch nicht gebucht', "$rahmen: 2025 braucht nur noch die AfA");

    // Ablage: gescheiterter Versuch lässt sich nachholen, ohne doppelt abzulegen
    $archiv = new Archiv($pdo, $id, $admin);
    $ids = $a->ablegen(2024, $archiv);
    $eintrag = $a->protokoll(2024)[0];
    pruefe(count($ids) === 2 && Jahresabschluss::abgelegt($eintrag) && $a->ablegen(2024, $archiv) === $ids, "$rahmen: zwei PDFs im Archiv, zweiter Aufruf legt nichts doppelt ab");
    $pdo->exec("UPDATE kbs_fibu_abschluesse SET archiv_ids = '{$ids[0]}' WHERE id = {$eintrag['id']}");
    $nach = $a->ablegen(2024, $archiv);
    pruefe($nach[0] === $ids[0] && count($nach) === 2 && $nach[1] > $ids[1], "$rahmen: nach einem Teilfehler wird nur das fehlende PDF abgelegt");
    pruefe(!(new FibuPdf($pdo, $org))->vorlaeufig(2024), "$rahmen: PDF nicht mehr vorläufig");

    // Wieder öffnen, nachbuchen, erneut abschließen: nur der Unterschied kommt dazu
    erwarteFehler(fn() => $a->oeffnen(2024, '  '), 'Grund', "$rahmen: Wiederöffnen braucht einen Grund");
    erwarteFehler(fn() => (new Jahresabschluss($pdo, $org, $ma))->oeffnen(2024, 'x'), 'Administrator', "$rahmen: Mitarbeiter darf nicht öffnen");
    $a->oeffnen(2024, 'Beleg vergessen');
    $satz('2024-12-31', $aufwand, $bank, 1000);
    pruefe(str_contains($titel($a, 2025, 'blockiert', $heute), 'Anfangsbestände aus 2024'), "$rahmen: Folgejahr meldet veraltete Anfangsbestände");
    $a->abschliessen(2024, $heute);
    pruefe($aus->bilanz((int)$jahre->nachJahr(2025)['id'])['differenz'] === 0 && array_column($a->protokoll(2024), 'aktion') === ['abgeschlossen', 'geoeffnet', 'abgeschlossen'] && $a->protokoll(2024)[1]['grund'] === 'Beleg vergessen', "$rahmen: erneut abgeschlossen, Verlauf vollständig");
    pruefe(str_starts_with((string)$pdo->query("SELECT HEX(grund) FROM kbs_fibu_abschluesse WHERE org_id = $id AND aktion = 'geoeffnet'")->fetchColumn(), strtoupper(bin2hex('kbs1:'))), "$rahmen: Grund liegt verschlüsselt in der Datenbank");
    (new Anlagen($pdo, $id))->buchen(2025);
    $a->abschliessen(2025, $heute);
    pruefe($jahre->nachJahr(2026) !== null, "$rahmen: fehlendes Folgejahr wird angelegt");
    erwarteFehler(fn() => $a->oeffnen(2024, 'zu spät'), '2025 ist auch abgeschlossen', "$rahmen: erst das spätere Jahr öffnen");

    foreach ([[2024, 'ist abgeschlossen'], [2026, 'Prüfliste 2026']] as [$j, $text]) {
        [$html] = $rendern($id, $admin, 'fibu/abschluss.php', ['jahr' => $j]);
        pruefe(str_contains($html, $text) && str_contains($html, 'Anfangsbestände ' . ($j + 1)) && !preg_match('/(Fatal error|Warning:|Deprecated:|Uncaught)/', $html), "$rahmen: Seite $j ohne Fehler");
    }
    [$html] = $rendern($id, $admin, 'fibu/abschluss.php', ['jahr' => 2024]);
    pruefe(str_contains($html, 'archiv/eintrag.php?id=' . $nach[0]) === false && str_contains($html, 'PDFs ablegen'), "$rahmen: neuer Abschluss verlinkt nicht die alten PDFs, sondern bietet die Ablage an");
    $ids = $a->ablegen(2024, $archiv);
    [$html] = $rendern($id, $admin, 'fibu/abschluss.php', ['jahr' => 2024]);
    pruefe(str_contains($html, 'archiv/eintrag.php?id=' . $ids[0]) && $archiv->finden($ids[0])['schlagwoerter'] === 'Jahresabschluss 2024, Finanzamt', "$rahmen: Seite verlinkt die abgelegten PDFs");
    [, $s] = $rendern($id, $ma, 'fibu/abschluss.php', [], ['jahr' => 2025, 'aktion' => 'oeffnen', 'grund' => 'x']);
    pruefe(str_contains(implode(' ', $s['flash'] ?? []), 'Administrator') && $a->istAbgeschlossen(2025), "$rahmen: Mitarbeiter kann auch per Formular nicht öffnen");
    [, $s] = $rendern($id, $admin, 'fibu/jahre.php', [], ['sperre' => $jahre->nachJahr(2025)['id']]);
    pruefe($a->istAbgeschlossen(2025), "$rahmen: der alte Sperrknopf wirkt nicht mehr");
    [, $s] = $rendern($id, $admin, 'fibu/abschluss.php', [], ['jahr' => 2025, 'aktion' => 'oeffnen', 'grund' => 'Test']);
    pruefe(!$a->istAbgeschlossen(2025), "$rahmen: Administrator öffnet per Formular");
    [, $s] = $rendern($id, $admin, 'fibu/abschluss.php', [], ['jahr' => 2025, 'aktion' => 'abschliessen']);
    pruefe($a->istAbgeschlossen(2025) && str_contains(implode(' ', $s['flash'] ?? []), 'abgeschlossen'), "$rahmen: Abschluss per Formular: " . implode(' ', $s['flash'] ?? []));
}

// ---------- EÜR ----------
[$id, $admin] = testOrg($pdo, 'ja-euer', 'euer');
$frei($id);
$org = $orgs->nachId($id);
$euer = new Euer($pdo, $id);
$konten = array_column($euer->konten(), 'id', 'name');
$kasse = (int)$konten['Kasse'];
$bank = (int)$konten['Geschäftskonto'];
$kat = fn(string $typ, string $name) => (int)array_column($euer->kategorien($typ), 'id', 'name')[$name];
$buche = fn(string $d, string $typ = 'einnahme', string $name = 'Umsatzerlöse', int $c = 11900) => $euer->buchen(['datum' => $d, 'typ' => $typ, 'konto_id' => $bank, 'kategorie_id' => $kat($typ, $name), 'text' => 'Test ' . $d . $c, 'brutto' => $c, 'ust_satz' => 19]);
$alt = $buche('2024-05-01');
$buche('2025-05-01');
$a = new Jahresabschluss($pdo, $org, $admin);
$an = new Anlagen($pdo, $id);
$anlage = $an->anlegen(['bezeichnung' => 'Kamera', 'datum' => '2024-06-01', 'betrag' => 300000, 'methode' => 'linear', 'nd' => 3]);
pruefe(str_contains($titel($a, 2024, 'blockiert', $heute), 'Anlagenkäufe') && str_contains($titel($a, 2024, 'hinweis', $heute), 'Umsatzsteuer-Zahlung'), 'EÜR: Anlagen blockieren, Umsatzsteuer ist ein Hinweis');
$buche('2024-06-01', 'ausgabe', Fibu::ANLAGE_KATEGORIE, 357000);
pruefe($titel($a, 2024, 'blockiert', $heute) === '' && str_contains($titel($a, 2025, 'blockiert', $heute), '2024 ist noch offen'), 'EÜR: 2024 frei, 2025 wartet auf 2024');
$a->abschliessen(2024, $heute);
pruefe($a->istAbgeschlossen(2024) && $an->festgeschrieben() === [2024], 'EÜR: abgeschlossen, AfA festgeschrieben');
$anzahl = fn() => (int)$pdo->query("SELECT COUNT(*) FROM kbs_euer_buchungen WHERE org_id = $id")->fetchColumn();
$n = $anzahl();
erwarteFehler(fn() => $buche('2024-12-31'), 'gesperrt', 'EÜR: Buchung');
erwarteFehler(fn() => $euer->umbuchen('2024-12-31', $bank, $kasse, 1000), 'gesperrt', 'EÜR: Umbuchung');
erwarteFehler(fn() => $euer->stornieren($alt, '2024-12-31'), 'gesperrt', 'EÜR: Storno mit Datum im alten Jahr');
erwarteFehler(fn() => $euer->erloesminderung(['datum' => '2024-12-31', 'konto_id' => $bank, 'kategorie_id' => $kat('einnahme', 'Umsatzerlöse'), 'text' => 'x', 'brutto' => 100], false, 1), 'gesperrt', 'EÜR: Gutschrift');
erwarteFehler(fn() => $an->abgang($anlage, '2024-12-01', 5000, (string)$bank), 'festgeschrieben', 'EÜR: Anlagenabgang');
erwarteFehler(fn() => $an->festschreibungAufheben(2024), 'gesperrt', 'EÜR: Festschreibung der AfA bleibt');
$zeile = ['datum' => '2024-03-01', 'typ' => 'einnahme', 'brutto' => 500, 'text' => 'Import', 'beleg' => '', 'kategorie' => 'Umsatzerlöse', 'sachkonto' => '', 'satz' => 0, 'konto' => '', 'geld_art' => null, 'fehler' => null, 'nr' => 1];
$gelesen = EuerImport::pruefen($pdo, $id, [$zeile, ['datum' => '2025-03-01', 'nr' => 2] + $zeile], 'skr04', $bank)['zeilen'];
pruefe($gelesen[0]['status'] === 'fehler' && str_contains($gelesen[0]['hinweis'], 'gesperrt') && $gelesen[1]['status'] === 'ok', 'EÜR: Import kennzeichnet nur die Zeile des gesperrten Jahres');
$kontakt = (new Lieferanten($pdo, $id))->anlegen(['firmenname' => 'Lieferant']);
$pdo->prepare("INSERT INTO kbs_einkauf_eingangsrechnungen (org_id, kontakt_id, rechnungsnummer, datum, netto_cent, brutto_cent, status) VALUES (?, ?, 'z', '2024-12-01', 10000, 11900, 'freigegeben')")->execute([$id, $kontakt]);
$erId = (int)$pdo->lastInsertId();
erwarteFehler(fn() => (new Eingangsrechnungen($pdo, $id))->bezahlen($erId, '2024-12-20', $bank, $kat('ausgabe', 'Bürobedarf'), true), 'gesperrt', 'EÜR: Zahlung einer Eingangsrechnung');
pruefe((new Eingangsrechnungen($pdo, $id))->nachId($erId)['status'] === 'freigegeben' && $anzahl() === $n && !$pdo->inTransaction(), 'EÜR: nichts halb gespeichert');
$pdo->prepare('UPDATE kbs_organisationen SET steuernummer = ? WHERE id = ?')->execute([Tresor::zu($id, '203/999/00000'), $id]);
$kunde = (new Kontakte($pdo, $id))->speichern(null, ['typ' => 'firma', 'kunde' => 1, 'firmenname' => 'Kunde AG', 'strasse' => 'Weg 1', 'plz' => '12345', 'ort' => 'Ort', 'email' => 'k@kunde.test']);
$ra = new Rechnungen($pdo, $id);
$re = $ra->entwurfSpeichern(null, ['kontakt_id' => $kunde, 'datum' => '2024-12-01', 'faellig_am' => '2024-12-15'], [['text' => 'Anstrich', 'menge' => '1', 'einzelpreis' => '100,00', 'ust_satz' => 19]]);
$ra->stellen($re);
erwarteFehler(fn() => $ra->bezahlt($re, '2024-12-20'), 'gesperrt', 'EÜR: Zahlungseingang einer Rechnung');
$offen = $ra->nachId($re);
pruefe($offen['status'] === 'offen' && $offen['bezahlt_am'] === null && $anzahl() === $n, 'EÜR: Rechnung bleibt offen');
$reisen = new Reisen($pdo, $id, $admin, true);
$ablauf = new ReiseAblauf($pdo, $id, $admin, true);
$reise = $reisen->speichern(null, ['anlass' => 'Messe', 'ziel' => 'Nürnberg', 'beginn' => '2024-12-02T07:00', 'ende' => '2024-12-04T18:00', 'land' => 'DE', 'personenart' => 'arbeitnehmer']);
$reisen->postenSpeichern($reise, null, ['betrag' => '190,00', 'datum' => '2024-12-02', 'art' => 'bahn']);
$ablauf->einreichen($reise);
$ablauf->freigeben($reise, $ablauf->stand($reise));
erwarteFehler(fn() => (new ReiseBuchung($pdo, $id))->erstattung($reise, '2024-12-20', 0), 'gesperrt', 'EÜR: Reisekosten-Erstattung weicht nicht auf heute aus');
pruefe($reisen->nachId($reise)['erstattet_am'] === null && $anzahl() === $n, 'EÜR: Erstattung bleibt offen');
$dauer = new Dauerbuchungen($pdo, $id);
$dauer->anlegen(['bezeichnung' => 'Miete', 'text' => 'Miete', 'brutto' => 1000, 'intervall' => 'jaehrlich', 'start_am' => '2024-11-01', 'ende_am' => '', 'typ' => 'ausgabe', 'konto_id' => $bank, 'kategorie_id' => $kat('ausgabe', 'Raumkosten'), 'ust_satz' => 0], true, $heute);
$erg = $dauer->nachholen($heute);
pruefe($erg['gebucht'] === 0 && str_contains($erg['fehler'][0]['grund'] ?? '', 'gesperrt'), 'EÜR: Dauerbuchung ins gesperrte Jahr meldet den Grund');
pruefe($euer->stornieren($alt) > 0, 'EÜR: Storno mit heutigem Datum bleibt möglich');
erwarteFehler(fn() => $a->oeffnen(2025, 'x'), 'nicht abgeschlossen', 'EÜR: offenes Jahr lässt sich nicht öffnen');
[$html] = $rendern($id, $admin, 'fibu/abschluss.php', ['jahr' => 2024]);
pruefe(str_contains($html, '2024 ist abgeschlossen') && !str_contains($html, 'Anfangsbestände') && !preg_match('/(Fatal error|Warning:|Deprecated:|Uncaught)/', $html), 'EÜR: Seite ohne Anfangsbestände und ohne Fehler');
$a->oeffnen(2024, 'Nachtrag');
pruefe($buche('2024-12-30') > 0, 'EÜR: nach dem Öffnen wieder buchbar');
$an->festschreibungAufheben(2024);
pruefe($an->festgeschrieben() === [], 'EÜR: danach lässt sich die AfA wieder freigeben');

pruefe(str_contains($titel($a, 2024, 'blockiert', $heute), 'Dauerbuchung') && $dauer->nachholen($heute)['gebucht'] === 2 && $titel($a, 2024, 'blockiert', $heute) === '', 'EÜR: liegengebliebene Dauerbuchung blockiert, bis sie nachgeholt ist');

// Umsteiger: Anlage aus dem Vorgängerprogramm, erste Buchung in der Suite erst 2025
[$um, $ua] = testOrg($pdo, 'ja-umstieg', 'euer');
(new Anlagen($pdo, $um))->anlegen(['bezeichnung' => 'Drehbank', 'datum' => '2023-03-01', 'betrag' => 500000, 'methode' => 'linear', 'nd' => 10]);
$ue = new Euer($pdo, $um);
$ue->buchen(['datum' => '2025-02-01', 'typ' => 'einnahme', 'konto_id' => (int)$ue->konten()[0]['id'], 'kategorie_id' => $ue->kategorieNachName('Umsatzerlöse', 'einnahme'), 'text' => 'Start', 'brutto' => 11900, 'ust_satz' => 19]);
$u = new Jahresabschluss($pdo, $orgs->nachId($um), $ua);
pruefe(in_array(2023, $u->jahre($heute), true) && $u->offeneJahre($heute) === [2025], 'Umstieg: Jahre nur mit alten Anlagen halten den Abschluss nicht auf');
$u->abschliessen(2025, $heute);
pruefe($u->istAbgeschlossen(2025), 'Umstieg: erstes Jahr in der Suite lässt sich abschließen');

// Mandantentrennung
[$fremd, $fa] = testOrg($pdo, 'ja-fremd', 'euer');
$a->abschliessen(2024, $heute);
pruefe(!Jahresabschluss::euerGesperrt($pdo, $fremd, 2024) && (new Jahresabschluss($pdo, $orgs->nachId($fremd), $fa))->protokoll(2024) === [], 'Abschluss gilt nur für die eigene Organisation');
