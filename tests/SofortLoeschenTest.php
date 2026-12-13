<?php
// Sofort-Löschen in der Plattform-Verwaltung: nur Registrierungen, abgelaufene Testkonten und Konten ohne Pakete;
// Protokoll und Betreiber-Mail, alles andere wird auch bei direktem Aufruf abgelehnt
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

$vertrag = $neu('sl-vertrag', [], ['finanzen']);
$abgelehnt($vertrag, 'Kündigung erfassen', 'Vertragskunde abgelehnt');
$abgelehnt($neu('sl-vgesperrt', ['freigabe_status' => 'gesperrt'], ['finanzen']), 'Kündigung erfassen', 'Gesperrter Vertragskunde abgelehnt');
$laufend = $neu('sl-testlaeuft', ['testzeitraum' => 1, 'freigegeben_am' => '2026-12-01 09:00:00']);
$abgelehnt($laufend, 'nur sperren', 'Laufender Test abgelehnt');
$abgelehnt($neu('sl-testgesperrt', ['testzeitraum' => 1, 'freigegeben_am' => '2026-12-01 09:00:00', 'freigabe_status' => 'gesperrt']), 'nur sperren', 'Gesperrter laufender Test abgelehnt');
$gekuendigt = $neu('sl-gekuendigt', [], ['finanzen']);
(new Kuendigung($pdo))->erfassen($gekuendigt, '2026-12-01', null, '', $jetzt);
$abgelehnt($gekuendigt, 'Anstehende Löschungen', 'Laufende Kündigung: kein Ausweg mehr');
erwarteFehler(fn() => $pl->sofortLoeschen($gekuendigt, (string)$pl->organisation($gekuendigt)['kennung'], 'b', $jetzt), 'LÖSCHEN', 'Auch die Organisations-ID hilft nicht');
$eigen = Plattform::sofortLoeschbar(['kennung' => KBS_EIGENE_ORG, 'freigabe_status' => 'freigegeben', 'testzeitraum' => 0, 'paket' => null], null, $jetzt);
pruefe($eigen['art'] === null && str_contains((string)$eigen['grund'], 'Betreiber-Organisation'), 'Betreiber-Organisation nie');

$test = $neu('sl-test', ['testzeitraum' => 1]);
$o = $pl->organisation($test);
$testBis = (int)Apps::testBis($o);
pruefe(Plattform::sofortLoeschbar($o, null, $testBis - 1)['art'] === null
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
Apps::paketeSpeichern($pdo, $gebucht, ['finanzen']);
$abgelehnt($gebucht, 'Kündigung erfassen', 'Inzwischen gebucht');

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
