<?php
// Löschen in der Plattform-Verwaltung: Registrierungen, abgelaufene Testkonten und Konten ohne Pakete mit „LÖSCHEN“,
// jede andere Organisation (außer der des Betreibers) mit Organisations-ID und Haken „Daten exportiert“
$pdo = Db::get();
$pl = new Plattform($pdo);
$protokoll = new Loeschprotokoll($pdo);
$pdo->exec('DELETE FROM kbs_loeschprotokoll');
$post = [];
$mailKaputt = false;
Mail::$abfangen = function (string $an, array $m) use (&$post, &$mailKaputt): void {
    if ($mailKaputt) {
        throw new RuntimeException('Postfach nicht erreichbar');
    }
    $post[] = [$an, $m];
};
$betreiberPost = function () use (&$post): array {
    return array_values(array_map(fn($p) => $p[1], array_filter($post, fn($p) => $p[0] === Freigabe::empfaenger())));
};
$jetzt = strtotime('2026-12-07 10:00:00');
$meine = [];
$neu = function (string $kuerzel, array $felder = [], array $pakete = []) use ($pdo, &$meine): int {
    [$org] = testOrg($pdo, $kuerzel);
    $meine[] = $org;
    if ($pakete !== []) {
        Apps::paketeSpeichern($pdo, $org, $pakete);
    }
    $felder += ['freigabe_status' => 'freigegeben', 'testzeitraum' => 0, 'freigegeben_am' => '2026-10-01 09:00:00'];
    foreach ($felder as $spalte => $wert) {
        $pdo->prepare("UPDATE kbs_organisationen SET `$spalte` = ? WHERE id = ?")->execute([$wert, $org]);
    }
    return $org;
};
$da = fn(int $org): bool => $pl->organisation($org) !== null;
$abgelehnt = function (int $org, string $teil, string $text) use ($pl, $jetzt, $da): void {
    erwarteFehler(fn() => $pl->sofortLoeschen($org, 'LÖSCHEN', 'betreiber.eins', $jetzt), $teil, $text);
    pruefe($da($org), $text . ' – nichts gelöscht');
};

$kennung = fn(int $org): string => (string)$pl->organisation($org)['kennung'];
$vertrag = $neu('sl-vertrag', [], ['komplett']);
$pdo->prepare('UPDATE kbs_organisationen SET kennung = CONCAT(?, id) WHERE kennung = ?')->execute(['ALT-', KBS_EIGENE_ORG]);
erwarteFehler(fn() => $pl->sofortLoeschen($vertrag, $kennung($vertrag), 'b', $jetzt, true), 'KBS_EIGENE_ORG', 'Ohne Betreiber-Organisation kein manuelles Löschen');
pruefe($da($vertrag), 'Ohne Betreiber-Organisation – nichts gelöscht');
$betreiberOrg = $neu('sl-betreiber');
$pdo->prepare('UPDATE kbs_organisationen SET kennung = ? WHERE id = ?')->execute([KBS_EIGENE_ORG, $betreiberOrg]);
$abgelehnt($betreiberOrg, 'Betreiber-Organisation', 'Betreiber-Organisation nie');

pruefe(Plattform::sofortLoeschbar($pl->organisation($vertrag), null, $jetzt)['art'] === 'manuell', 'Vertragskunde ist manuell löschbar');
erwarteFehler(fn() => $pl->sofortLoeschen($vertrag, 'LÖSCHEN', 'b', $jetzt, true), 'Organisations-ID', 'Vertragskunde: „LÖSCHEN“ reicht nicht');
erwarteFehler(fn() => $pl->sofortLoeschen($vertrag, $kennung($vertrag), 'b', $jetzt), 'exportiert', 'Ohne Haken abgelehnt');
pruefe($da($vertrag), 'Ohne Bestätigung nichts gelöscht');
$zeile = $pdo->prepare("INSERT INTO kbs_plattform_abrechnungen (kunde_org_id, org_kennung, art, schluessel, zeitraum_von, zeitraum_bis, monate, netto_cent, status)
    VALUES (?, ?, 'monat', ?, '2026-12-01', '2026-12-31', 1, 1000, ?)");
$zeile->execute([$vertrag, $kennung($vertrag), 'monat:2026-12-01', 'offen']);
$zeile->execute([$vertrag, $kennung($vertrag), 'monat:2026-11-01', 'fehler']);
$vertragKennung = $kennung($vertrag);
$post = [];
$e = $pl->sofortLoeschen($vertrag, ' ' . $vertragKennung . ' ', 'betreiber.eins', $jetzt, true);
pruefe($e['art'] === 'manuell' && !$da($vertrag) && count($e['entfallen']) === 2, 'Vertragskunde gelöscht, zwei offene Abrechnungen gemeldet');
$rest = $pdo->prepare('SELECT COUNT(*) FROM kbs_plattform_abrechnungen WHERE kunde_org_id = ? AND status <> ?');
$rest->execute([$vertrag, 'entfaellt']);
pruefe((int)$rest->fetchColumn() === 0, 'Nicht gestellte Abrechnungen entfallen');
pruefe(array_values(array_filter($protokoll->liste(), fn($z) => $z['kennung'] === $vertragKennung))[0]['art'] === 'manuell' && count($betreiberPost()) === 1, 'Protokolliert und gemeldet');

$gekuendigt = $neu('sl-gekuendigt', [], ['komplett']);
$kdg = new Kuendigung($pdo);
$kdg->erfassen($gekuendigt, '2026-12-01', null, '', $jetzt);
$kid = (int)$kdg->laufende($gekuendigt)['id'];
$vorher = count($protokoll->liste());
pruefe($pl->sofortLoeschen($gekuendigt, $kennung($gekuendigt), 'betreiber.eins', $jetzt, true)['art'] === 'manuell' && !$da($gekuendigt), 'Gekündigte Organisation manuell gelöscht');
$k = $kdg->nachId($kid);
pruefe($k['status'] === 'geloescht' && $k['offen'] === null && count($protokoll->liste()) === $vorher, 'Kündigung abgeschlossen, kein zweiter Protokolleintrag');

$laufend = $neu('sl-testlaeuft', ['testzeitraum' => 1, 'freigegeben_am' => '2026-12-01 09:00:00']);
pruefe($pl->sofortLoeschen($laufend, $kennung($laufend), 'b', $jetzt, true)['art'] === 'manuell' && !$da($laufend), 'Laufender Test manuell löschbar');
$pdo->exec('DELETE FROM kbs_loeschprotokoll');
$pdo->exec('DELETE FROM kbs_plattform_abrechnungen');
$eigen = Plattform::sofortLoeschbar(['kennung' => KBS_EIGENE_ORG, 'freigabe_status' => 'freigegeben', 'testzeitraum' => 0, 'paket' => null], null, $jetzt);
pruefe($eigen['art'] === null && str_contains((string)$eigen['grund'], 'Betreiber-Organisation'), 'Betreiber-Organisation ohne Knopf');

$test = $neu('sl-test', ['testzeitraum' => 1]);
$o = $pl->organisation($test);
$testBis = (int)Apps::testBis($o);
pruefe(Plattform::sofortLoeschbar($o, null, $testBis - 1)['art'] === 'manuell'
    && Plattform::sofortLoeschbar($o, null, $testBis)['art'] === 'testkonto', 'Testende auf die Sekunde');
erwarteFehler(fn() => $pl->sofortLoeschen($test, 'löschen', 'b', $jetzt), 'LÖSCHEN', 'Ohne Bestätigung nichts gelöscht');
$post = [];
$e = $pl->sofortLoeschen($test, ' LÖSCHEN ', 'betreiber.eins', $jetzt);
pruefe($e !== null && $e['art'] === 'testkonto' && $e['org']['admin']['email'] === 'admin@sl-test.test' && !$da($test), 'Abgelaufenes Testkonto gelöscht');
pruefe(count($protokoll->liste()) === 1 && $protokoll->liste()[0]['geloescht_durch'] === 'betreiber.eins', 'Protokolliert');
$text = count($betreiberPost()) === 1 ? MailVorlage::text($betreiberPost()[0]) : '';
pruefe(str_contains($text, 'betreiber.eins') && str_contains($text, (string)$o['kennung']) && !str_contains($text, 'admin@sl-test.test')
    && !str_contains($text, 'Admin sl-test'), 'Betreiber-Mail ohne Angaben zum Kunden-Administrator');
pruefe($pl->sofortLoeschen($test, 'LÖSCHEN', 'b', $jetzt) === null && count($protokoll->liste()) === 1, 'Doppelklick: kein zweiter Eintrag');

$post = [];
$wartend = $neu('sl-wartend', ['freigabe_status' => 'wartend', 'testzeitraum' => 1, 'freigegeben_am' => null]);
pruefe($pl->sofortLoeschen($wartend, 'LÖSCHEN', 'b', $jetzt)['art'] === 'registrierung' && !$da($wartend)
    && count($protokoll->liste()) === 1 && $betreiberPost() === [], 'Abgelehnte Registrierung: weder Eintrag noch Betreiber-Mail');

$alt = $neu('sl-alt');
pruefe($pl->sofortLoeschen($alt, 'LÖSCHEN', 'b', $jetzt)['art'] === 'altbestand' && !$da($alt) && count($protokoll->liste()) === 2
    && count($betreiberPost()) === 1 && array_values(array_filter($protokoll->liste(), fn($z) => $z['art'] === 'altbestand'))[0]['test_bis'] === null,
    'Konto ohne Pakete gelöscht, protokolliert und gemeldet');

$mailKaputt = true;
$test3 = $neu('sl-test3', ['testzeitraum' => 1]);
pruefe($pl->sofortLoeschen($test3, 'LÖSCHEN', 'b', $jetzt) !== null && !$da($test3) && count($protokoll->liste()) === 3, 'Gescheiterte Mail: Löschung und Eintrag bleiben');
$mailKaputt = false;

// Der Testkunde bucht, während die Seite noch den Löschknopf zeigt
$gebucht = $neu('sl-gebucht', ['testzeitraum' => 1]);
Apps::testBeenden($pdo, $gebucht);
Apps::paketeSpeichern($pdo, $gebucht, ['komplett']);
$abgelehnt($gebucht, 'Organisations-ID', 'Inzwischen gebucht: „LÖSCHEN“ reicht nicht mehr');

$test2 = $neu('sl-test2', ['testzeitraum' => 1]);
$pdo->exec('RENAME TABLE kbs_loeschprotokoll TO kbs_loeschprotokoll_weg');
try {
    $pl->sofortLoeschen($test2, 'LÖSCHEN', 'b', $jetzt);
    pruefe(false, 'Ohne Protokoll wird nicht gelöscht (kein Fehler)');
} catch (PDOException) {
    pruefe($da($test2), 'Ohne Protokoll wird nicht gelöscht');
} finally {
    $pdo->exec('RENAME TABLE kbs_loeschprotokoll_weg TO kbs_loeschprotokoll');
}

Mail::$abfangen = null;
foreach ($meine as $id) {
    $pl->loeschen($id);
}
$pdo->exec('DELETE FROM kbs_loeschprotokoll');
