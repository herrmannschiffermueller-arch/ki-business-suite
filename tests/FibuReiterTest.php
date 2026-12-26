<?php
// FIBU-Reiter: Neue Buchung, Kassenbuch und Dauerbuchungen stehen im Aufklappmenü „Buchen“
declare(strict_types=1);
$pdo = Db::get();
$rendern = function (int $org, int $benutzer, string $pfad): string {
    $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $benutzer, 'org' => $org, 'seite' => $pfad, 'get' => [], 'post' => [], 'belege' => sys_get_temp_dir()]));
    $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($p);
    unlink($auftrag);
    return explode("\n@@STATUS ", $aus)[0];
};
foreach (['euer' => 'fibu/buchen.php', 'doppik' => 'fibu/dp-buchen.php'] as $modus => $buchen) {
    [$org, $admin] = testOrg($pdo, 'reiter-' . $modus, $modus);
    $pdo->exec("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = $org");
    $pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0 WHERE org_id = $org");
    $html = $rendern($org, $admin, 'fibu/kassenbuch.php');
    preg_match('#<details class="reiter-klappe">(.*?)</details>#s', $html, $m);
    $klappe = $m[1] ?? '';
    pruefe(preg_match_all('/<a /', $klappe) === 3 && str_contains($klappe, $buchen) && str_contains($klappe, 'fibu/dauerbuchungen.php'), "$modus: „Buchen“ mit drei Einträgen");
    pruefe(str_contains($klappe, 'class="reiter-an"') && preg_match('#kassenbuch\.php" aria-current="page"#', $klappe) === 1, "$modus: Kassenbuch und „Buchen“ sind hervorgehoben");
    preg_match('#<nav class="reiter.*?</nav>#s', $html, $n);
    pruefe(substr_count($n[0] ?? '', 'fibu/kassenbuch.php') === 1 && !preg_match('/(Fatal error|Warning:|Uncaught)/', $html), "$modus: kein eigener Reiter mehr, Seite ohne Fehler");
    pruefe(!str_contains($rendern($org, $admin, 'fibu/index.php'), 'reiter-an'), "$modus: im Überblick nicht hervorgehoben");
}

// Doppelte Buchführung: Auswertungen gemeinsam in einem zweiten Aufklappmenü ($org, $admin aus dem letzten Durchlauf)
pruefe(preg_match('#Abschluss.*?abschluss\.php.*?jahre\.php.*?pdf\.php#s', $rendern($org, $admin, 'fibu/jahre.php')) === 1, 'doppik: „Abschluss“ mit Jahresabschluss, Geschäftsjahren und Steuer-Export');
$html = $rendern($org, $admin, 'fibu/bilanz.php');
preg_match_all('#<details class="reiter-klappe">(.*?)</details>#s', $html, $m);
$klappe = $m[1][1] ?? '';
pruefe(count($m[1]) === 3 && preg_match_all('/<a /', $klappe) === 5 && preg_match('#bilanz\.php" aria-current="page"#', $klappe) === 1, 'doppik: „Auswertungen“ mit fünf Einträgen, Bilanz markiert');
pruefe(str_contains($klappe, 'reiter-an') && !str_contains($m[1][0], 'reiter-an'), 'doppik: nur „Auswertungen“ ist hervorgehoben');
